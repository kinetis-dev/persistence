<?php

declare(strict_types=1);

namespace Kinetis\Persistence\Driver;

use Closure;
use Kinetis\Persistence\ConnectionOptions;
use Kinetis\Persistence\Contract\ExecutesBatches;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\MysqlTransaction;
use Kinetis\Persistence\Contract\ReportsDatabaseIdentity;
use Kinetis\Persistence\Contract\ReportsJsonDepth;
use Kinetis\Persistence\Contract\SqlInstrumentation;
use Kinetis\Persistence\Contract\SqlResult;
use Kinetis\Persistence\Exception\ConnectionException;
use Kinetis\Persistence\Exception\QueryException;
use mysqli;
use mysqli_sql_exception;
use Revolt\EventLoop;
use SplQueue;
use Throwable;

/**
 * A MySQL client built on mysqli's native async mode (MYSQLI_ASYNC +
 * mysqli_poll + reap_async_query): the wire protocol and all waiting run
 * inside mysqlnd at C speed, while queries still overlap across
 * connections and suspend only their own Fiber; `concurrently()`
 * fan-out works at a fraction of a userland protocol client's CPU cost.
 *
 * Intended for persistent runtimes (FrankenPHP worker mode, or
 * RoadRunner), where one instance lives for the whole worker (a thread
 * under FrankenPHP, a separate process under RoadRunner), and its
 * connections are reused across requests. It works under PHP-FPM too,
 * but there {@see PdoMysqlClient} is the better fit; see
 * SqlConnectionFactory's driver selection.
 *
 * Event-loop integration: mysqli does not expose its socket file
 * descriptor, so its connections cannot be watched by Revolt directly.
 * While queries are in flight, this client instead runs a zero-interval
 * repeating callback that calls mysqli_poll() with a short blocking
 * window (POLL_BLOCK_MICROSECONDS). For a request whose only outstanding
 * work is database queries (the common case, since a worker thread
 * serves one request at a time), this behaves like a plain blocking
 * wait with no added latency. Other event-loop work scheduled
 * concurrently is delayed by at most one blocking window per loop turn.
 * The callback is disabled whenever no query is in flight, so an idle
 * client keeps the loop free to exit.
 *
 * One query is in flight per connection at a time (a protocol
 * constraint); {@see ConnectionOptions::$maxConnections} bounds the
 * fan-out width, and callers beyond it wait for a connection like any
 * pool.
 *
 * Opening a connection blocks the worker thread. mysqli has no async
 * connect primitive at all (MYSQLI_ASYNC applies to queries, and
 * real_connect() runs the whole handshake before it returns), so a
 * connection opened under load stalls every other Fiber on the thread
 * for the length of a TCP connect, a TLS handshake and an auth
 * exchange. Warm the whole pool at boot ({@see warmUp()}, which every
 * deployment on this driver should do anyway for the descriptor reason
 * below) and set `DB_CONNECT_TIMEOUT`, so an unreachable server bounds
 * the stall instead of leaving it to the platform.
 *
 * A dispatch-phase failure whose error indicates the pooled connection
 * itself died is retried once on a fresh connection, safe, because the
 * statement never reached the server. Reap-phase failures are never
 * retried, so a connection that dies while pooled costs the caller one
 * error first: a ConnectionException when the client reports the session
 * gone, a QueryException when the server answered. See
 * {@see StaleConnectionException} for the full sequence.
 *
 * execute() realizes parameter binding as escaped client-side
 * interpolation (mysqli has no async prepared-statement execution);
 * every value is escaped via real_escape_string or numeric by
 * construction, against the connection's actual charset, which this
 * client always sets explicitly (utf8mb4 unless configured otherwise).
 */
final class MysqliAsyncClient implements MysqlLink, ExecutesBatches, ReportsJsonDepth, ReportsDatabaseIdentity
{
    private const int POLL_BLOCK_MICROSECONDS = 1000;

    private const string CLOSED_MESSAGE = 'The client has been closed';

    /** Client-side errno values meaning "the connection is gone" (CR_CONNECTION_ERROR, CR_SERVER_GONE_ERROR, CR_SERVER_LOST). */
    private const array GONE_ERRNOS = [2002, 2006, 2013];

    private const string ONE_RESULT_MESSAGE = 'One statement per call: the query produced more than one result set';

    private const string ABORTED_MESSAGE = 'The MySQL connection was closed with a statement in flight; whether the server ran it is unknown';

    private readonly ConnectionOptions $options;

    /** @var array<int, mysqli> Every open connection, keyed by spl_object_id. */
    private array $connections = [];

    /** @var list<mysqli> */
    private array $idle = [];

    /**
     * In-flight queries, keyed by spl_object_id of the connection: the
     * callback that settles the statement's caller with its result or
     * failure, and the SQL, kept because reaping is where the server's
     * answer arrives, and a failure there has to carry the statement it
     * belongs to.
     *
     * @var array<int, array{Closure(SqlResult|Throwable): void, string}>
     */
    private array $pending = [];

    /**
     * The connection of each in-flight query, under the same key as its
     * `$pending` entry and added and removed with it: the list every
     * poll tick hands mysqli_poll(), kept here rather than rebuilt from
     * `$pending` on every tick.
     *
     * @var array<int, mysqli>
     */
    private array $polled = [];

    /**
     * @var array<int, true> Connections whose in-flight query failed at
     *     the connection level, keyed by spl_object_id. The owning
     *     Fiber's release() call consults this so a dead connection is
     *     aborted instead of returning to the idle pool.
     */
    private array $broken = [];

    /** @var SplQueue<EventLoop\Suspension<mysqli|null>> Fibers waiting for a free connection. */
    private SplQueue $waiters;

    private ?string $pollTimerId = null;

    private bool $closed = false;

    /** @var positive-int|null the JSON depth of the server behind the last connection opened, null until one is */
    private ?int $jsonDepth = null;

    /**
     * The pre-flight every execute() passes before this client touches
     * its pool. A transaction pinning one of these connections keeps
     * its own ({@see AbstractTransaction}).
     */
    private readonly SqlParamPreflight $preflight;

    /** Which Fibers hold a transaction on this client; see {@see FiberTransactions}. */
    private readonly FiberTransactions $transactions;

    private readonly ContainedSqlInstrumentation $instrumentation;

    public function __construct(
        private readonly string $host,
        private readonly string $user,
        #[\SensitiveParameter] private readonly string $password,
        private readonly string $database,
        private readonly int $port = 3306,
        ?ConnectionOptions $options = null,
        ?SqlInstrumentation $instrumentation = null,
    ) {
        $this->instrumentation = new ContainedSqlInstrumentation($instrumentation);
        $this->options = $options ?? new ConnectionOptions();
        // applicationName is a Postgres concept.
        $this->options->rejectUnsupported('native mysqli', ['applicationName']);
        $this->options->validateMysqlSsl('native mysqli');
        $this->preflight = new SqlParamPreflight(SqlDialect::Mysql);
        $this->transactions = new FiberTransactions();
        $this->waiters = new SplQueue();
    }

    /**
     * Opens pooled connections now instead of on first use, up to
     * $connections of them (the whole pool when null), never beyond
     * {@see ConnectionOptions::$maxConnections}.
     *
     * Load-bearing under a persistent worker, not just a latency
     * optimization: mysqli_poll() is select()-based in C, so it rejects
     * any connection whose file descriptor is numbered >= FD_SETSIZE
     * (1024), a ceiling no event-loop extension can lift, since it
     * lives inside ext-mysqli itself. Connections opened at worker boot,
     * before request traffic exists, claim low descriptor numbers and
     * keep them for the process's lifetime; connections opened lazily
     * under load are numbered after every open client socket and can
     * land past the ceiling. Keep the total mysqli connections per
     * process under ~1000 for the same reason: under FrankenPHP, where
     * several worker threads share one process's fd table, that's
     * worker threads x maxConnections; under RoadRunner, where each
     * worker is its own process with its own fd table, it's just
     * maxConnections.
     *
     * Throws {@see ConnectionException} if the server is unreachable;
     * a warmed pool is an explicit request, so failing to open it is an
     * error, not a silent fall-back to lazy connecting.
     */
    public function warmUp(?int $connections = null): void
    {
        if ($this->closed) {
            throw new ConnectionException(self::CLOSED_MESSAGE);
        }

        $target = \min($connections ?? $this->options->maxConnections, $this->options->maxConnections);

        while (\count($this->connections) < $target) {
            $this->idle[] = $this->connect();
        }
    }

    #[\Override]
    public function databaseIdentity(): string
    {
        return "mysql://{$this->host}:{$this->port}/{$this->database}";
    }

    /**
     * Read from the handshake of the last connection this client opened.
     * Before the first one, a connection is opened and pooled for that.
     */
    #[\Override]
    public function jsonDepth(): int
    {
        if ($this->jsonDepth === null) {
            $this->release($this->acquire());
        }

        /** @var positive-int connect() records it for every connection it opens */
        return $this->jsonDepth;
    }

    #[\Override]
    public function query(string $sql): SqlResult
    {
        $this->transactions->assertNone();

        return $this->runPooled($sql, null);
    }

    #[\Override]
    public function execute(string $sql, array $params = []): SqlResult
    {
        $this->transactions->assertNone();

        // Ahead of runPooled(), which opens the span and takes a
        // connection; see {@see SqlParamPreflight} for why that ordering is
        // the contract.
        $query = $this->preflight->run($sql, $params);

        return $this->runPooled($sql, $query);
    }

    /**
     * One Fiber keeps up to maxConnections statements in flight; see
     * {@see StatementBatch} for how the pool is shared while it does.
     */
    #[\Override]
    public function executeAll(array $statements): array
    {
        $this->transactions->assertNone();

        $queries = [];

        foreach ($statements as [$sql, $params]) {
            $queries[] = $this->preflight->run($sql, $params);
        }

        if ($queries === []) {
            return [];
        }

        /** @var StatementBatch<mysqli> $batch */
        $batch = new StatementBatch(
            $queries,
            $this->instrumentation,
            'mysql',
            'MySQL',
            $this->tryAcquire(...),
            $this->acquire(...),
            function (mysqli $connection, PreflightedQuery $query, Closure $settle): void {
                $this->send($connection, $this->render($connection, $query), $settle);
            },
            fn (mysqli $connection): bool => !$this->closed
                && !isset($this->broken[\spl_object_id($connection)])
                && $this->waiters->isEmpty(),
            function (mysqli $connection): void {
                $this->release($connection);
            },
            $this->abort(...),
        );

        return $batch->run();
    }

    #[\Override]
    public function beginTransaction(): MysqlTransaction
    {
        for ($attempt = 0; ; $attempt++) {
            $connection = $this->acquire();

            try {
                $this->queryOn($connection, 'START TRANSACTION');
            } catch (StaleConnectionException $e) {
                $this->release($connection);

                if ($attempt >= 1) {
                    throw new ConnectionException('MySQL connection lost during dispatch (after retry)', 0, $e);
                }

                continue;
            } catch (Throwable $e) {
                $this->release($connection);

                throw $e;
            }

            $owner = $this->transactions->open();

            return new MysqliAsyncTransaction($this, $connection, function (mysqli $connection, bool $discard) use ($owner): void {
                $this->transactions->close($owner);
                $this->release($connection, $discard);
            }, $this->instrumentation);
        }
    }

    #[\Override]
    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        foreach ($this->connections as $connection) {
            $this->abort($connection);
        }

        if ($this->pollTimerId !== null) {
            EventLoop::cancel($this->pollTimerId);
            $this->pollTimerId = null;
        }

        while (!$this->waiters->isEmpty()) {
            $this->waiters->dequeue()->resume(null);
        }
    }

    #[\Override]
    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * Acquire → run → release, with the one-retry policy for
     * dispatch-phase deaths of pooled connections. Runs $sql as it is,
     * or $query rendered on the acquired connection when execute()
     * passed one.
     */
    private function runPooled(string $sql, ?PreflightedQuery $query): SqlResult
    {
        $token = $this->instrumentation->queryDispatched('mysql', $sql);

        try {
            for ($attempt = 0; ; $attempt++) {
                $connection = $this->acquire();
                // The gap between queryDispatched and here is time spent
                // waiting for a free pooled connection. Fires again on a
                // stale-connection retry, marking the second attempt.
                $this->instrumentation->queryServerStarted($token);

                try {
                    $result = $this->queryOn($connection, $query === null ? $sql : $this->render($connection, $query));
                    $this->instrumentation->queryReaped($token, null);

                    return $result;
                } catch (StaleConnectionException $e) {
                    if ($attempt >= 1) {
                        throw new ConnectionException('MySQL connection lost during dispatch (after retry)', 0, $e);
                    }
                    // Marked broken already; release() discards it and the
                    // loop retries on a fresh connection.
                } finally {
                    $this->release($connection);
                }
            }
        } catch (Throwable $e) {
            $this->instrumentation->queryReaped($token, $e);

            throw $e;
        }
    }

    /**
     * Dispatches $sql on an already-acquired connection and suspends the
     * calling Fiber until mysqli_poll() reports the result.
     *
     * @internal Also used by {@see MysqliAsyncTransaction}, which pins one
     *     connection for the transaction's lifetime.
     */
    public function queryOn(mysqli $connection, string $sql): SqlResult
    {
        $suspension = EventLoop::getSuspension();
        $this->send($connection, $sql, static function (SqlResult|Throwable $outcome) use ($suspension): void {
            $outcome instanceof Throwable ? $suspension->throw($outcome) : $suspension->resume($outcome);
        });

        /** @var SqlResult */
        return $suspension->suspend();
    }

    /**
     * Dispatches $sql on an already-acquired connection without waiting:
     * $settle receives the result or the reap-phase failure once
     * mysqli_poll() reports it, from whichever callback reaps it. A
     * dispatch-phase failure throws here instead, before anything is
     * registered.
     *
     * @param Closure(SqlResult|Throwable): void $settle
     */
    private function send(mysqli $connection, string $sql, Closure $settle): void
    {
        if ($this->closed) {
            throw new ConnectionException(self::CLOSED_MESSAGE);
        }

        try {
            $dispatched = $connection->query($sql, \MYSQLI_ASYNC);
        } catch (mysqli_sql_exception $e) {
            throw $this->dispatchFailure($connection, $sql, $e);
        }

        if ($dispatched === false) {
            throw $this->dispatchFailure($connection, $sql, null);
        }

        $id = \spl_object_id($connection);
        $this->pending[$id] = [$settle, $sql];
        $this->polled[$id] = $connection;
        $this->enablePolling();
    }

    /**
     * @internal Also used by {@see MysqliAsyncTransaction}, whose own
     *     pre-flight has already settled $query.
     */
    public function executeOn(mysqli $connection, PreflightedQuery $query): SqlResult
    {
        return $this->queryOn($connection, $this->render($connection, $query));
    }

    private function dispatchFailure(mysqli $connection, string $sql, ?mysqli_sql_exception $e): Throwable
    {
        $errno = $connection->errno;
        $message = $connection->error !== '' ? $connection->error : ($e?->getMessage() ?? 'Failed to dispatch query');

        if (\in_array($errno, self::GONE_ERRNOS, true)) {
            $this->broken[\spl_object_id($connection)] = true;

            return new StaleConnectionException("MySQL connection lost during dispatch: {$message}", 0, $e);
        }

        return new QueryException($message, $sql, $e, $errno, self::sqlState($connection));
    }

    /**
     * Classifies a reap-phase failure. A gone errno means the session
     * died with the statement already on its way: the connection is
     * marked broken so {@see release()} discards it instead of pooling a
     * dead handle, and the caller gets a ConnectionException, which is
     * what ends and discards a transaction pinned to this connection,
     * where a QueryException would leave it believing it is still open.
     * Never a {@see StaleConnectionException}: that one means "retry",
     * and a statement the server may already have run must not be sent
     * twice. Anything the server itself answered stays a QueryException.
     */
    private function reapFailure(mysqli $connection, string $message, string $sql, ?mysqli_sql_exception $e): Throwable
    {
        if (\in_array($connection->errno, self::GONE_ERRNOS, true)) {
            $this->broken[\spl_object_id($connection)] = true;

            // No SQL on a connection failure: the statement is not what
            // went wrong, and the message travels into logs and traces.
            return new ConnectionException("MySQL connection lost while reading the result: {$message}", 0, $e);
        }

        return new QueryException($message, $sql, $e, $connection->errno, self::sqlState($connection));
    }

    /** The SQLSTATE of the connection's last error; mysqli reports 00000 when there is none. */
    private static function sqlState(mysqli $connection): ?string
    {
        return $connection->sqlstate !== '00000' ? $connection->sqlstate : null;
    }

    /**
     * Escapes the pre-flighted values into the query text; mysqli's
     * async mode has no server-side bind step, so this is where a value
     * meets the SQL. Escaping runs against the connection's actual
     * charset, which this client always sets explicitly.
     */
    private function render(mysqli $connection, PreflightedQuery $query): string
    {
        // SqlParamInterpolator::render()'s join, written out here so the
        // encoder needs no closure over $connection per call: one segment
        // more than there are values, each value between two of them.
        $segments = $query->segments;
        $sql = $segments[0] ?? '';

        foreach ($query->values as $index => $value) {
            // The pre-flight the caller already passed is why these arms
            // are the whole set and the last one is a string.
            $sql .= match (true) {
                $value === null => 'NULL',
                \is_bool($value) => $value ? '1' : '0',
                \is_int($value) => (string) $value,
                // Never a plain cast: how much of a float survives one
                // is decided by the "precision" INI setting rather than
                // by the value
                // ({@see SqlParamInterpolator::encodeFloat()}).
                \is_float($value) => SqlParamInterpolator::encodeFloat($value),
                default => "'" . $connection->real_escape_string($value) . "'",
            // @phpstan-ignore offsetAccess.notFound (the pre-flight gives one segment more than there are values)
            } . $segments[$index + 1];
        }

        return $sql;
    }

    /**
     * A connection without waiting for one: idle, or newly opened while
     * the pool has room. Null while another Fiber is already waiting, so
     * a batch never takes a connection ahead of it.
     */
    private function tryAcquire(): ?mysqli
    {
        if ($this->closed) {
            throw new ConnectionException(self::CLOSED_MESSAGE);
        }

        if (!$this->waiters->isEmpty()) {
            return null;
        }

        $connection = \array_pop($this->idle);

        if ($connection !== null) {
            return $connection;
        }

        return \count($this->connections) < $this->options->maxConnections ? $this->connect() : null;
    }

    private function acquire(): mysqli
    {
        while (true) {
            if ($this->closed) {
                throw new ConnectionException(self::CLOSED_MESSAGE);
            }

            $connection = \array_pop($this->idle);

            if ($connection !== null) {
                return $connection;
            }

            if (\count($this->connections) < $this->options->maxConnections) {
                return $this->connect();
            }

            $suspension = EventLoop::getSuspension();
            $this->waiters->enqueue($suspension);
            $connection = $suspension->suspend();

            if ($connection instanceof mysqli) {
                return $connection;
            }

            // A connection died instead of being handed over (or the
            // client closed); loop to retry or fail on the closed check.
        }
    }

    /** @internal Called back by {@see MysqliAsyncTransaction} when it finishes. */
    public function release(mysqli $connection, bool $discard = false): void
    {
        $id = \spl_object_id($connection);
        // Cleared here whatever happens next: spl_object_id is reused
        // once an object is freed, and a leftover entry would mark some
        // later connection broken for nothing.
        $broken = isset($this->broken[$id]);
        unset($this->broken[$id]);

        if ($discard || $broken || $this->closed) {
            $this->abort($connection);

            return;
        }

        if (!$this->waiters->isEmpty()) {
            $this->waiters->dequeue()->resume($connection);

            return;
        }

        $this->idle[] = $connection;
    }

    /**
     * Takes one connection out of service for good: the pool forgets it,
     * the transport is closed, whatever was in flight on it is settled,
     * and one Fiber waiting for a connection is woken to open a
     * replacement. The single way out for a connection that must not be
     * reused: discarded by a transaction closing from another Fiber,
     * broken under a statement, or held by a client being closed.
     *
     * A connection the pool has already forgotten passes through
     * untouched, so an owner resuming into its own terminal transition
     * settles nothing twice.
     */
    private function abort(mysqli $connection): void
    {
        $id = \spl_object_id($connection);

        if (!isset($this->connections[$id])) {
            return;
        }

        unset($this->connections[$id], $this->broken[$id]);
        $this->idle = \array_values(\array_filter($this->idle, static fn (mysqli $pooled): bool => $pooled !== $connection));

        $pending = $this->pending[$id] ?? null;
        unset($this->pending[$id], $this->polled[$id]);
        $this->disablePollTimerIfIdle();

        try {
            $connection->close();
        } catch (mysqli_sql_exception) {
            // Already gone server-side; closing is best-effort.
        }

        if ($pending !== null) {
            // Settled after the handle is gone, so the Fiber resuming
            // here can never reach one this method is about to close.
            // The statement may well have run, so what the server did
            // with it is reported unknown rather than failed.
            $pending[0](new ConnectionException(self::ABORTED_MESSAGE));
        }

        if (!$this->waiters->isEmpty()) {
            $this->waiters->dequeue()->resume(null);
        }
    }

    private function connect(): mysqli
    {
        $options = $this->options;

        try {
            $connection = \mysqli_init();

            if ($connection === false) {
                throw new ConnectionException('mysqli_init() failed');
            }

            $connection->options(\MYSQLI_OPT_INT_AND_FLOAT_NATIVE, 1);

            if ($options->connectTimeout !== null) {
                $connection->options(\MYSQLI_OPT_CONNECT_TIMEOUT, $options->connectTimeout);
            }

            $flags = $options->compression === true ? \MYSQLI_CLIENT_COMPRESS : 0;

            if ($options->wantsTls()) {
                // "require" encrypts without verifying the peer;
                // "verify-ca"/"verify-full" verify against the CA bundle.
                // mysqlnd's verification also checks the hostname, so
                // verify-ca behaves as verify-full here, stricter than
                // asked, never looser.
                // ssl_set() takes the private key first, then the
                // certificate, then the CA; client credentials are null
                // unless mutual TLS was configured.
                $connection->ssl_set($options->sslKey, $options->sslCert, $options->sslCa, null, null);
                $flags |= \MYSQLI_CLIENT_SSL;

                if ($options->sslMode === 'require') {
                    $flags |= \MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT;
                } else {
                    $connection->options(\MYSQLI_OPT_SSL_VERIFY_SERVER_CERT, 1);
                }
            }

            // The "@" mirrors pg_connect()'s treatment in the pgsql
            // driver: a refused handshake (a TLS certificate failure,
            // for one) otherwise emits a PHP warning alongside the
            // mysqli_sql_exception this catch converts; the
            // ConnectionException is the one voice for connect failures.
            @$connection->real_connect(
                $this->host,
                $this->user,
                $this->password,
                $this->database,
                $this->port,
                flags: $flags,
            );
        } catch (mysqli_sql_exception $e) {
            throw new ConnectionException('Failed to connect to MySQL: ' . $e->getMessage(), 0, $e);
        }

        if ($connection->connect_errno !== 0) {
            throw new ConnectionException('Failed to connect to MySQL: ' . $connection->connect_error);
        }

        $this->jsonDepth = JsonDepth::mysql($connection->server_info);

        try {
            // Always set explicitly: real_escape_string in interpolate()
            // is charset-dependent, so the connection charset must never
            // be whatever the server happens to default to.
            $connection->set_charset($options->charset ?? 'utf8mb4');

            if ($options->collation !== null) {
                // Both values are constrained to identifier characters by
                // ConnectionOptions' constructor.
                $connection->query(\sprintf(
                    "SET NAMES '%s' COLLATE '%s'",
                    $options->charset ?? 'utf8mb4',
                    $options->collation,
                ));
            }
        } catch (mysqli_sql_exception $e) {
            throw new ConnectionException('Failed to configure MySQL connection: ' . $e->getMessage(), 0, $e);
        }

        $this->connections[\spl_object_id($connection)] = $connection;

        return $connection;
    }

    private function enablePolling(): void
    {
        if ($this->pollTimerId === null) {
            $this->pollTimerId = EventLoop::repeat(0, function (): void {
                $this->poll();
            });

            return;
        }

        EventLoop::enable($this->pollTimerId);
    }

    private function poll(): void
    {
        if ($this->pending === []) {
            $this->disablePollTimerIfIdle();

            return;
        }

        $links = $this->polled;
        $read = $error = $reject = $links;

        try {
            $ready = \mysqli_poll($read, $error, $reject, 0, self::POLL_BLOCK_MICROSECONDS);
        } catch (mysqli_sql_exception $e) {
            $this->failAll($links, new ConnectionException('mysqli_poll() failed: ' . $e->getMessage(), 0, $e));

            return;
        }

        if ($ready === false) {
            // On failure mysqli_poll() leaves the by-ref arrays in an
            // unspecified state; acting on them could fail every
            // pending query against still-healthy connections. Fail
            // only what poll itself reported nothing about, loudly.
            $this->failAll($links, new ConnectionException('mysqli_poll() failed'));

            return;
        }

        if ($ready > 0) {
            foreach ($read as $connection) {
                $this->finishPending($connection);
            }
        }

        foreach ($error as $connection) {
            $this->failPending($connection, new ConnectionException(
                'MySQL connection error: ' . ($connection->error !== '' ? $connection->error : 'unknown'),
            ));
        }

        foreach ($reject as $connection) {
            $this->failPending($connection, new ConnectionException('mysqli_poll() rejected a connection with a pending query'));
        }

        $this->disablePollTimerIfIdle();
    }

    /** @param array<int, mysqli> $links */
    private function failAll(array $links, Throwable $exception): void
    {
        foreach ($links as $connection) {
            $this->failPending($connection, $exception);
        }
    }

    private function disablePollTimerIfIdle(): void
    {
        if ($this->pending === [] && $this->pollTimerId !== null) {
            EventLoop::disable($this->pollTimerId);
        }
    }

    private function finishPending(mysqli $connection): void
    {
        $id = \spl_object_id($connection);
        $entry = $this->pending[$id] ?? null;

        if ($entry === null) {
            return;
        }

        unset($this->pending[$id], $this->polled[$id]);
        [$settle, $sql] = $entry;

        try {
            /** @var \mysqli_result|bool $result reap_async_query() returns true for queries without result sets; some stubs type only mysqli_result|false. */
            $result = $connection->reap_async_query(); // @phpstan-ignore varTag.type (PHPStan's stub omits the true the extension returns)
        } catch (mysqli_sql_exception $e) {
            $settle($this->reapFailure($connection, $e->getMessage(), $sql, $e));

            return;
        }

        if ($result === false) {
            $settle($this->reapFailure(
                $connection,
                $connection->error !== '' ? $connection->error : 'Query failed',
                $sql,
                null,
            ));

            return;
        }

        if ($result === true) {
            $buffered = new BufferedSqlResult(
                [],
                $connection->affected_rows >= 0 ? (int) $connection->affected_rows : null,
                null,
                MysqlInsertId::normalize($connection->insert_id),
            );
        } else {
            /** @var list<array<string, mixed>> $rows */
            $rows = $result->fetch_all(\MYSQLI_ASSOC);
            $buffered = new BufferedSqlResult($rows, (int) $result->num_rows, $result->field_count);
            $result->free();
        }

        if ($connection->more_results()) {
            // A local status-flag read, not a round trip. Draining the
            // rest would mean next_result(), which blocks the whole event
            // loop, so the connection is discarded instead: an unread
            // result set left on it fails every later borrower with
            // "commands out of sync", and nothing ever clears that.
            $this->broken[$id] = true;
            $settle(new QueryException(self::ONE_RESULT_MESSAGE, $sql));

            return;
        }

        $settle($buffered);
    }

    private function failPending(mysqli $connection, Throwable $exception): void
    {
        $id = \spl_object_id($connection);
        $entry = $this->pending[$id] ?? null;

        if ($entry === null) {
            return;
        }

        unset($this->pending[$id], $this->polled[$id]);
        $this->broken[$id] = true;
        $entry[0]($exception);
    }
}
