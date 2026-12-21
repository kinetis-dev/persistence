<?php

declare(strict_types=1);

namespace Kinetis\Persistence\Tests\Integration;

use Fiber;
use Kinetis\Async\Timer;
use Kinetis\Persistence\ConnectionOptions;
use Kinetis\Persistence\Contract\SqlInstrumentation;
use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Persistence\Exception\ConnectionException;
use Kinetis\Persistence\Driver\StaleConnectionException;
use Kinetis\Persistence\Exception\QueryException;
use Kinetis\Persistence\Exception\SqlException;
use Kinetis\Persistence\Exception\TransactionException;
use Kinetis\Persistence\Tests\Fixtures\RecordingSqlInstrumentation;
use Kinetis\Testing\LoopLiveness;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

use function Kinetis\Async\concurrently;
use function Kinetis\Persistence\executeAll;

/**
 * executeAll() on the two native async clients, which run a batch on
 * several pooled connections from the calling Fiber, against real
 * servers.
 */
final class ExecuteAllTest extends DriverCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function asyncDrivers(): iterable
    {
        yield 'mysqli-async' => ['mysqli-async'];
        yield 'pgsql-async' => ['pgsql-async'];
    }

    /** The slow statement comes first, so a result filed in completion order lands in the wrong slot. */
    #[DataProvider('asyncDrivers')]
    public function test_results_come_back_in_statement_order_not_completion_order(string $driver): void
    {
        $db = self::makeClient($driver);
        $sleep = self::isMysql($driver) ? 'SLEEP(0.1)' : 'pg_sleep(0.1)';

        $results = executeAll($db, [
            ["SELECT {$sleep} AS s, 0 AS i", []],
            ['SELECT 1 AS i', []],
            ['SELECT ? AS i', [2]],
        ]);

        self::assertCount(3, $results);

        foreach ($results as $index => $result) {
            $row = $result->fetchRow();
            self::assertIsArray($row);
            self::assertSame($index, (int) $row['i']);
        }

        $db->close();
    }

    #[DataProvider('asyncDrivers')]
    public function test_a_failure_lets_every_other_statement_run_and_is_rethrown_after_them(string $driver): void
    {
        $db = self::makeClient($driver);
        self::createTable($driver, $db, 'execute_all_failure');

        try {
            executeAll($db, [
                ['INSERT INTO execute_all_failure (n) VALUES (?)', [1]],
                ['INSERT INTO execute_all_failure (no_such_column) VALUES (?)', [2]],
                ['INSERT INTO execute_all_failure (n) VALUES (?)', [3]],
            ]);
            self::fail('the invalid statement is expected to surface');
        } catch (QueryException $e) {
            self::assertStringContainsString('no_such_column', $e->getQuery());
        }

        self::assertSame([1, 3], self::column($db, 'SELECT n FROM execute_all_failure ORDER BY n'));

        $db->query('DROP TABLE execute_all_failure');
        $db->close();
    }

    /**
     * Index 1 fails only after a sleep and index 2 at once, so the lower
     * index is the later failure: a batch rethrowing whichever failed
     * first would surface index 2.
     */
    #[DataProvider('asyncDrivers')]
    public function test_the_lowest_index_failure_wins_over_an_earlier_one(string $driver): void
    {
        $db = self::makeClient($driver);
        $slowFailure = self::isMysql($driver)
            ? 'SELECT IF(SLEEP(0.1) = 0, (SELECT 1 UNION ALL SELECT 2), 0) AS slow_failure'
            : 'SELECT 1 / (SELECT 0 FROM pg_sleep(0.1)) AS slow_failure';

        try {
            executeAll($db, [
                ['SELECT 1', []],
                [$slowFailure, []],
                ['SELECT no_such_column FROM (SELECT 1 AS n) AS fast_failure', []],
            ]);
            self::fail('both invalid statements are expected to fail');
        } catch (QueryException $e) {
            self::assertStringContainsString('slow_failure', $e->getQuery());
        }

        $db->close();
    }

    /**
     * Two batches of five on a pool of two, and a plain execute() queued
     * while they hold both connections. Neither batch holds an idle
     * connection while it waits, so both finish, and a finished
     * connection goes to the waiting caller before a batch reuses it, so
     * the plain call finishes before either batch does.
     */
    #[DataProvider('asyncDrivers')]
    public function test_batches_wider_than_the_pool_interleave_and_a_waiting_caller_is_served_next(string $driver): void
    {
        $db = self::makeClient($driver, new ConnectionOptions(maxConnections: 2));
        $sleep = self::isMysql($driver) ? 'SLEEP(0.05)' : 'pg_sleep(0.05)';
        $batch = [];

        for ($i = 0; $i < 5; $i++) {
            $batch[] = ["SELECT {$sleep} AS s, ? AS i", [$i]];
        }

        /** @var list<string> $finished */
        $finished = [];
        /** @var array<string, list<\Kinetis\Persistence\Contract\SqlResult>> $results */
        $results = [];

        $turned = LoopLiveness::turnedDuring(static function () use ($db, $batch, &$finished, &$results): void {
            concurrently([
                static function () use ($db, $batch, &$finished, &$results): void {
                    $results['a'] = executeAll($db, $batch);
                    $finished[] = 'batch';
                },
                static function () use ($db, $batch, &$finished, &$results): void {
                    $results['b'] = executeAll($db, $batch);
                    $finished[] = 'batch';
                },
                static function () use ($db, &$finished): void {
                    Timer::delay(0.01);
                    $db->execute('SELECT ? AS plain', [1]);
                    $finished[] = 'plain';
                },
            ]);
        });

        self::assertTrue($turned, 'the event loop stalled while the batches ran');
        self::assertSame(['plain', 'batch', 'batch'], $finished);

        foreach (['a', 'b'] as $name) {
            self::assertCount(5, $results[$name]);

            foreach ($results[$name] as $index => $result) {
                $row = $result->fetchRow();
                self::assertIsArray($row);
                self::assertSame($index, (int) $row['i']);
            }
        }

        $db->close();
    }

    /**
     * A connection killed while it sat idle is discovered when the batch
     * uses it. mysqli learns it while reading the result, after the
     * statement went out, so the statement fails and is never sent again.
     * Postgres answers that first statement with an error result instead
     * and keeps the connection; the next batch's dispatch then finds it
     * dead and retries once on a fresh connection, which the second
     * queryServerStarted marks.
     */
    #[DataProvider('asyncDrivers')]
    public function test_a_killed_idle_connection_is_retried_only_where_dispatch_found_it_dead(string $driver): void
    {
        $instrumentation = new RecordingSqlInstrumentation();
        $db = self::makeClient($driver, new ConnectionOptions(maxConnections: 1), $instrumentation);
        $admin = self::makeClient($driver, new ConnectionOptions(maxConnections: 1));

        $killed = self::serverSessionId($driver, $db);
        self::killServerSession($driver, $admin, $killed);
        \usleep(300_000);
        $instrumentation->moments = [];

        try {
            executeAll($db, [[self::sessionIdSql($driver), []]]);
            self::fail('the first statement after the kill is expected to surface the failure');
        } catch (ConnectionException|QueryException $e) {
            self::assertInstanceOf(self::isMysql($driver) ? ConnectionException::class : QueryException::class, $e);
        }

        self::assertSame(['queryDispatched', 'queryServerStarted', 'queryReaped'], $instrumentation->moments);
        $instrumentation->moments = [];

        $results = executeAll($db, [[self::sessionIdSql($driver), []]]);
        $row = $results[0]->fetchRow();
        self::assertIsArray($row);
        self::assertNotSame($killed, (int) $row['id']);

        self::assertSame(
            self::isMysql($driver)
                ? ['queryDispatched', 'queryServerStarted', 'queryReaped']
                : ['queryDispatched', 'queryServerStarted', 'queryServerStarted', 'queryReaped'],
            $instrumentation->moments,
        );

        $db->close();
        $admin->close();
    }

    /** A statement the server may have run is reported unknown-outcome and never sent again. */
    #[DataProvider('asyncDrivers')]
    public function test_a_connection_killed_mid_flight_fails_its_statement_without_a_resend(string $driver): void
    {
        $instrumentation = new RecordingSqlInstrumentation();
        $db = self::makeClient($driver, new ConnectionOptions(maxConnections: 1), $instrumentation);
        $admin = self::makeClient($driver, new ConnectionOptions(maxConnections: 1));
        self::createTable($driver, $admin, 'execute_all_kill');
        $session = self::serverSessionId($driver, $db);
        $insert = self::isMysql($driver)
            ? 'INSERT INTO execute_all_kill (n) SELECT 1 FROM (SELECT SLEEP(1)) AS slow'
            : 'INSERT INTO execute_all_kill (n) SELECT 1 FROM pg_sleep(1)';
        $instrumentation->moments = [];

        [$outcome] = self::concurrently([
            static function () use ($db, $insert): ?Throwable {
                try {
                    executeAll($db, [[$insert, []]]);
                } catch (Throwable $e) {
                    return $e;
                }

                return null;
            },
            static function () use ($driver, $admin, $session): void {
                Timer::delay(0.2);
                self::killServerSession($driver, $admin, $session);
            },
        ]);

        // mysqli reports the session gone; Postgres may answer with the
        // termination's error result first. Neither is a retry.
        self::assertInstanceOf(self::isMysql($driver) ? ConnectionException::class : SqlException::class, $outcome);
        self::assertNotInstanceOf(StaleConnectionException::class, $outcome);
        self::assertSame(['queryDispatched', 'queryServerStarted', 'queryReaped'], $instrumentation->moments);
        \usleep(300_000);
        self::assertSame([], self::column($admin, 'SELECT n FROM execute_all_kill'));

        $admin->query('DROP TABLE execute_all_kill');
        $db->close();
        $admin->close();
    }

    /**
     * Every statement's three moments fire on the calling Fiber, in order,
     * each reaped with its own outcome, and no other Fiber does any of the
     * batch's work.
     */
    #[DataProvider('asyncDrivers')]
    public function test_every_moment_fires_on_the_calling_fiber(string $driver): void
    {
        $instrumentation = new class implements SqlInstrumentation {
            /** @var list<array{string, Fiber<mixed, mixed, mixed, mixed>|null}> */
            public array $moments = [];

            /** @var array<string, ?Throwable> by token */
            public array $failures = [];

            /** @var array<string, string> by token */
            public array $sql = [];

            private int $tokens = 0;

            public function queryDispatched(string $system, string $sql): mixed
            {
                $this->moments[] = ['queryDispatched', Fiber::getCurrent()];
                $token = 'query-' . $this->tokens++;
                $this->sql[$token] = $sql;

                return $token;
            }

            public function queryServerStarted(mixed $token): void
            {
                $this->moments[] = ['queryServerStarted', Fiber::getCurrent()];
            }

            public function queryReaped(mixed $token, ?Throwable $failure): void
            {
                \assert(\is_string($token));
                $this->moments[] = ['queryReaped', Fiber::getCurrent()];
                $this->failures[$token] = $failure;
            }

            public function transactionStarted(string $system): mixed
            {
                return null;
            }

            public function transactionEnded(mixed $token, string $outcome): void {}
        };
        $db = self::makeClient($driver, new ConnectionOptions(maxConnections: 2), $instrumentation);
        $sleep = self::isMysql($driver) ? 'SLEEP(0.02)' : 'pg_sleep(0.02)';

        [[$caller, $failure]] = self::concurrently([
            static function () use ($db, $sleep): array {
                try {
                    executeAll($db, [
                        ["SELECT {$sleep}", []],
                        ['SELECT no_such_column FROM (SELECT 1 AS n) AS bad', []],
                        ["SELECT {$sleep}", []],
                    ]);
                } catch (QueryException $e) {
                    return [Fiber::getCurrent(), $e];
                }

                return [Fiber::getCurrent(), null];
            },
        ]);

        self::assertInstanceOf(QueryException::class, $failure);
        self::assertCount(9, $instrumentation->moments);

        foreach (['queryDispatched', 'queryServerStarted', 'queryReaped'] as $moment) {
            self::assertCount(3, \array_filter($instrumentation->moments, static fn (array $m): bool => $m[0] === $moment), $moment);
        }

        foreach ($instrumentation->moments as [$moment, $fiber]) {
            self::assertSame($caller, $fiber, "{$moment} fired on another Fiber");
        }

        foreach ($instrumentation->failures as $token => $reaped) {
            if (\str_contains($instrumentation->sql[$token], 'no_such_column')) {
                self::assertSame($failure, $reaped);
            } else {
                self::assertNull($reaped);
            }
        }

        $db->close();
    }

    /**
     * The root link refuses a batch from a Fiber holding a transaction;
     * on the transaction itself the statements run one after another,
     * with the same every-statement-runs, lowest-index-wins outcome.
     */
    #[DataProvider('asyncDrivers')]
    public function test_a_transaction_runs_the_batch_sequentially_and_the_root_link_refuses_it(string $driver): void
    {
        $db = self::makeClient($driver);
        self::createTable($driver, $db, 'execute_all_transaction');
        $transaction = $db->beginTransaction();

        try {
            executeAll($db, [['SELECT 1', []]]);
            self::fail('the root link is expected to refuse a Fiber holding a transaction');
        } catch (TransactionException) {
        }

        try {
            executeAll($transaction, [
                ['INSERT INTO execute_all_transaction (n) VALUES (?)', [1]],
                ['INSERT INTO execute_all_transaction (no_such_column) VALUES (?)', [2]],
                ['INSERT INTO execute_all_transaction (later_missing_column) VALUES (?)', [3]],
            ]);
            self::fail('the invalid statements are expected to surface');
        } catch (QueryException $e) {
            self::assertStringContainsString('no_such_column', $e->getQuery());
        }

        if (self::isMysql($driver)) {
            // MySQL keeps a transaction open past a failed statement;
            // Postgres aborts it, which is its own rule, not the batch's.
            $results = executeAll($transaction, [
                ['INSERT INTO execute_all_transaction (n) VALUES (?)', [4]],
                ['SELECT COUNT(*) AS c FROM execute_all_transaction', []],
            ]);
            $row = $results[1]->fetchRow();
            self::assertIsArray($row);
            self::assertSame(2, (int) $row['c']);
            $transaction->commit();
            self::assertSame([1, 4], self::column($db, 'SELECT n FROM execute_all_transaction ORDER BY n'));
        } else {
            $transaction->rollback();
        }

        $db->query('DROP TABLE execute_all_transaction');
        $db->close();
    }

    private static function createTable(string $driver, SqlLink $db, string $table): void
    {
        $db->query("DROP TABLE IF EXISTS {$table}");
        $db->query("CREATE TABLE {$table} (id " . self::autoIncrementColumn($driver) . ', n INT NOT NULL)');
    }

    /** @return list<int> */
    private static function column(SqlLink $db, string $sql): array
    {
        return \array_map(static fn (array $row): int => (int) $row['n'], \iterator_to_array($db->query($sql), false));
    }

    private static function sessionIdSql(string $driver): string
    {
        return self::isMysql($driver) ? 'SELECT CONNECTION_ID() AS id' : 'SELECT pg_backend_pid() AS id';
    }

    private static function killServerSession(string $driver, SqlLink $admin, int $id): void
    {
        if (self::isMysql($driver)) {
            // KILL takes no bound parameters; $id was read from the server.
            $admin->query("KILL {$id}");

            return;
        }

        $admin->execute('SELECT pg_terminate_backend(?)', [$id]);
    }
}
