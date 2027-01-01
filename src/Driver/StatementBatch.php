<?php

declare(strict_types=1);

namespace Kinetis\Persistence\Driver;

use Closure;
use Kinetis\Persistence\Contract\SqlResult;
use Kinetis\Persistence\Exception\ConnectionException;
use Revolt\EventLoop;
use Throwable;

/**
 * One executeAll() call on a pooled async client: its statements run on
 * as many pooled connections as the pool lends it, all driven from the
 * calling Fiber. Created per call and dropped when it returns, so no
 * state outlives the call.
 *
 * Every connection the batch holds has a statement in flight on it, or
 * has just finished one and is handed straight on: it never holds an idle
 * connection while waiting for another, so batches wider than the pool
 * interleave rather than deadlock. A finished connection goes to the
 * first Fiber waiting for one, if any, before this batch reuses it.
 *
 * Completions arrive from the driver's event-loop callbacks. They are
 * recorded there and acted on here, on the calling Fiber, which is where
 * every instrumentation moment fires. The caller is resumed only while it
 * is parked in {@see park()}: the Fiber's Suspension is one object shared
 * with the pool's acquire() and Postgres's connection opening, and
 * resuming it while nothing is suspended on it throws.
 *
 * @template TConnection of object
 *
 * @internal
 */
final class StatementBatch
{
    /** @var array<int, SqlResult> by statement index */
    private array $results = [];

    /** @var array<int, Throwable> by statement index */
    private array $failures = [];

    /** @var array<int, mixed> the instrumentation token of every statement not yet reaped, by index */
    private array $tokens = [];

    /** @var array<int, int> dispatch attempts by statement index */
    private array $attempts = [];

    /** @var list<int> statements to run next, a stale-connection retry ahead of the rest */
    private array $retries = [];

    private int $next = 0;

    /** @var array<int, array{TConnection, int}> connections with a statement in flight, by spl_object_id, with its index */
    private array $inFlight = [];

    /** @var list<array{TConnection, int, SqlResult|Throwable}> finished statements not yet acted on */
    private array $completed = [];

    private bool $awaiting = false;

    /** @var EventLoop\Suspension<mixed>|null */
    private ?EventLoop\Suspension $suspension = null;

    /**
     * @param list<PreflightedQuery> $queries
     * @param string $system the instrumentation's database system name
     * @param string $label the database's name in a failure message
     * @param Closure(): (TConnection|null) $tryAcquire a pooled connection
     *     when one is free or may be opened and no other Fiber is waiting
     *     for one, without waiting; null otherwise
     * @param Closure(): TConnection $acquire a pooled connection, waiting
     *     in the pool's queue for one
     * @param Closure(TConnection, PreflightedQuery, Closure(SqlResult|Throwable): void): void $send
     *     dispatches without waiting, or throws a dispatch-phase failure
     * @param Closure(TConnection): bool $retain whether a connection that
     *     finished a statement may take the next one: healthy, and no
     *     other Fiber waiting for a connection
     * @param Closure(TConnection): void $release
     * @param Closure(TConnection): void $abort takes a connection with a
     *     statement in flight out of service
     */
    public function __construct(
        private readonly array $queries,
        private readonly ContainedSqlInstrumentation $instrumentation,
        private readonly string $system,
        private readonly string $label,
        private readonly Closure $tryAcquire,
        private readonly Closure $acquire,
        private readonly Closure $send,
        private readonly Closure $retain,
        private readonly Closure $release,
        private readonly Closure $abort,
    ) {}

    /**
     * Runs every statement, whatever happens to the others.
     *
     * @return list<SqlResult> in statement order
     * @throws Throwable the lowest-index statement's failure, once every statement has finished
     */
    public function run(): array
    {
        foreach ($this->queries as $index => $query) {
            $this->tokens[$index] = $this->instrumentation->queryDispatched($this->system, $query->sql);
        }

        try {
            $this->drive();
        } catch (Throwable $e) {
            foreach ($this->tokens as $token) {
                $this->instrumentation->queryReaped($token, $e);
            }

            throw $e;
        } finally {
            foreach ($this->completed as [$connection]) {
                ($this->release)($connection);
            }

            $this->completed = [];

            foreach ($this->inFlight as [$connection]) {
                ($this->abort)($connection);
            }

            $this->inFlight = [];
        }

        $results = [];

        foreach (\array_keys($this->queries) as $index) {
            if (isset($this->failures[$index])) {
                throw $this->failures[$index];
            }

            // @phpstan-ignore offsetAccess.notFound (every statement has settled, and one without a failure has a result)
            $results[] = $this->results[$index];
        }

        return $results;
    }

    private function drive(): void
    {
        while (true) {
            if ($this->completed !== []) {
                $this->settleCompleted();

                continue;
            }

            if (!$this->hasNext()) {
                if ($this->inFlight === []) {
                    return;
                }

                $this->park();

                continue;
            }

            try {
                $connection = ($this->tryAcquire)();
            } catch (Throwable $e) {
                $this->fail($this->takeNext(), $e);

                continue;
            }

            if ($connection !== null) {
                $this->dispatch($connection);

                continue;
            }

            if ($this->inFlight !== []) {
                $this->park();

                continue;
            }

            // Nothing held and nothing in flight: wait in the pool's own
            // queue like any other caller.
            try {
                $connection = ($this->acquire)();
            } catch (Throwable $e) {
                $this->fail($this->takeNext(), $e);

                continue;
            }

            $this->dispatch($connection);
        }
    }

    /**
     * Records each finished statement and hands its connection on: to
     * the next statement while the connection may take it, otherwise
     * back to the pool, which gives it to a waiting Fiber first.
     */
    private function settleCompleted(): void
    {
        $completed = $this->completed;
        $this->completed = [];

        foreach ($completed as [$connection, $index, $outcome]) {
            if ($outcome instanceof Throwable) {
                $this->fail($index, $outcome);
            } else {
                // @phpstan-ignore offsetAccess.notFound (a statement keeps its token until it settles)
                $this->instrumentation->queryReaped($this->tokens[$index], null);
                unset($this->tokens[$index]);
                $this->results[$index] = $outcome;
            }

            if ($this->hasNext() && ($this->retain)($connection)) {
                $this->dispatch($connection);
            } else {
                ($this->release)($connection);
            }
        }
    }

    /**
     * Sends the next statement on $connection. A dispatch-phase failure on
     * a dead pooled connection puts the statement back for one more
     * attempt on another connection, which is safe because the server
     * never saw it; any other failure is the statement's own.
     *
     * @param TConnection $connection
     */
    private function dispatch(object $connection): void
    {
        $index = $this->takeNext();
        $attempt = ($this->attempts[$index] ?? 0) + 1;
        $this->attempts[$index] = $attempt;
        // Fires again on a stale-connection retry, marking the second attempt.
        // @phpstan-ignore offsetAccess.notFound (a statement keeps its token until it settles)
        $this->instrumentation->queryServerStarted($this->tokens[$index]);

        try {
            // @phpstan-ignore offsetAccess.notFound (takeNext() answers an index of $this->queries)
            ($this->send)($connection, $this->queries[$index], function (SqlResult|Throwable $outcome) use ($connection, $index): void {
                $this->complete($connection, $index, $outcome);
            });
        } catch (StaleConnectionException $e) {
            ($this->release)($connection);

            if ($attempt > 1) {
                $this->fail($index, new ConnectionException("{$this->label} connection lost during dispatch (after retry)", 0, $e));

                return;
            }

            \array_unshift($this->retries, $index);

            return;
        } catch (Throwable $e) {
            ($this->release)($connection);
            $this->fail($index, $e);

            return;
        }

        $this->inFlight[\spl_object_id($connection)] = [$connection, $index];
    }

    /**
     * The settle callback of one statement, called from whichever driver
     * callback finished it, or from an abort.
     *
     * @param TConnection $connection
     */
    private function complete(object $connection, int $index, SqlResult|Throwable $outcome): void
    {
        unset($this->inFlight[\spl_object_id($connection)]);
        $this->completed[] = [$connection, $index, $outcome];

        if ($this->awaiting) {
            $this->awaiting = false;
            \assert($this->suspension !== null);
            $this->suspension->resume();
        }
    }

    private function park(): void
    {
        $this->suspension ??= EventLoop::getSuspension();
        $this->awaiting = true;

        try {
            $this->suspension->suspend();
        } finally {
            $this->awaiting = false;
        }
    }

    private function fail(int $index, Throwable $failure): void
    {
        // @phpstan-ignore offsetAccess.notFound (a statement keeps its token until it settles)
        $this->instrumentation->queryReaped($this->tokens[$index], $failure);
        unset($this->tokens[$index]);
        $this->failures[$index] = $failure;
    }

    private function hasNext(): bool
    {
        return $this->retries !== [] || $this->next < \count($this->queries);
    }

    private function takeNext(): int
    {
        return \array_shift($this->retries) ?? $this->next++;
    }
}
