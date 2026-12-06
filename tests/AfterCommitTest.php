<?php

declare(strict_types=1);

namespace Kinetis\Persistence\Tests;

use Closure;
use DomainException;
use Fiber;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Persistence\Exception\AfterCommitException;
use Kinetis\Persistence\Exception\QueryException;
use Kinetis\Persistence\Exception\TransactionAbortedException;
use Kinetis\Persistence\Exception\TransactionException;
use Kinetis\Persistence\Tests\Fixtures\FakeDriverTransaction;
use Kinetis\Persistence\Tests\Fixtures\FakePooledClient;
use Kinetis\Persistence\Tests\Fixtures\FakePostgresDriverTransaction;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Throwable;
use WeakReference;

/**
 * SqlTransaction::afterCommit() on the shared driver state machine: the
 * callbacks run only once COMMIT is acknowledged and the connection is
 * released, every other ending drops them, and settling never keeps them.
 */
final class AfterCommitTest extends TestCase
{
    public function test_callbacks_run_in_order_once_the_commit_is_acknowledged_and_the_connection_released(): void
    {
        $client = new FakePooledClient();
        $transaction = $client->beginTransaction();
        $seen = [];

        $transaction->afterCommit(static function () use ($client, $transaction, &$seen): void {
            $seen[] = ['first', $client->finished, $client->released, $transaction->isActive()];
            // The root link refuses a Fiber that still holds a transaction
            // on it, so this proves the Fiber entry is gone.
            $client->query('SELECT after_commit');
        });
        $transaction->afterCommit(static function () use (&$seen): void {
            $seen[] = 'second';
        });

        self::assertSame([], $seen, 'registering runs nothing');

        $transaction->commit();

        self::assertSame([['first', [true], [false], false], 'second'], $seen);
        self::assertSame(['SELECT after_commit'], $client->served);
    }

    public function test_a_callback_may_suspend_the_owner_fiber(): void
    {
        $transaction = null;
        $order = [];

        $fiber = new Fiber(static function () use (&$transaction, &$order): void {
            $transaction = new FakeDriverTransaction();
            $transaction->afterCommit(static function () use (&$order): void {
                $order[] = 'before suspend';
                Fiber::suspend();
                $order[] = 'after resume';
            });
            $transaction->afterCommit(static function () use (&$order): void {
                $order[] = 'next callback';
            });
            $transaction->commit();
            $order[] = 'commit returned';
        });

        $fiber->start();
        self::assertSame(['before suspend'], $order);

        $fiber->resume();
        self::assertSame(['before suspend', 'after resume', 'next callback', 'commit returned'], $order);
    }

    /**
     * @return iterable<string, array{Closure(): SqlTransaction, Closure(SqlTransaction): void}>
     */
    public static function endingsThatDropTheCallbacks(): iterable
    {
        $plain = static fn (): SqlTransaction => new FakeDriverTransaction();

        yield 'rollback' => [$plain, static fn (SqlTransaction $tx): mixed => $tx->rollback()];
        yield 'close() on the owner' => [$plain, static fn (SqlTransaction $tx): mixed => $tx->close()];
        yield 'close() from another Fiber' => [$plain, static fn (SqlTransaction $tx): mixed => self::inNewFiber(static fn (): mixed => $tx->close())];
        yield 'a COMMIT the server did not acknowledge' => [
            static function (): SqlTransaction {
                $transaction = new FakeDriverTransaction();
                $transaction->failFinish = new RuntimeException('connection lost during COMMIT');

                return $transaction;
            },
            static fn (SqlTransaction $tx): mixed => self::expectFailure(static fn (): mixed => $tx->commit(), RuntimeException::class),
        ];
        yield 'a COMMIT interrupted by a foreign close()' => [
            static function (): SqlTransaction {
                $transaction = new FakeDriverTransaction();
                $transaction->duringFinish = static function () use ($transaction): void {
                    self::inNewFiber(static fn (): mixed => $transaction->close());
                };

                return $transaction;
            },
            static fn (SqlTransaction $tx): mixed => self::expectFailure(static fn (): mixed => $tx->commit(), Throwable::class),
        ];
        yield 'a COMMIT refused after a failed Postgres statement' => [
            static function (): SqlTransaction {
                $transaction = new FakePostgresDriverTransaction();
                $transaction->failNextDispatch = new QueryException('relation does not exist');
                self::expectFailure(static fn (): mixed => $transaction->query('SELECT * FROM missing'), QueryException::class);

                return $transaction;
            },
            static fn (SqlTransaction $tx): mixed => self::expectFailure(static fn (): mixed => $tx->commit(), TransactionAbortedException::class),
        ];
        yield 'the server ending the transaction' => [
            $plain,
            static function (SqlTransaction $tx): void {
                \assert($tx instanceof FakeDriverTransaction);
                $tx->onConnection = false;
                $tx->isActive();
            },
        ];
    }

    /**
     * @param Closure(): SqlTransaction $begin
     * @param Closure(SqlTransaction): void $end
     */
    #[DataProvider('endingsThatDropTheCallbacks')]
    public function test_every_other_ending_drops_the_callbacks_unrun_and_releases_them(Closure $begin, Closure $end): void
    {
        $transaction = $begin();
        $ran = false;
        $captured = new stdClass();
        $held = WeakReference::create($captured);

        $transaction->afterCommit(static function () use (&$ran, $captured): void {
            $ran = true;
        });

        unset($captured);
        $end($transaction);

        self::assertFalse($ran);
        self::assertFalse($transaction->isActive());
        self::assertNull($held->get(), 'the ended transaction no longer holds what its callbacks captured');
    }

    public function test_the_destructor_drops_the_callbacks_unrun(): void
    {
        $transaction = new FakeDriverTransaction();
        $ran = false;
        $transaction->afterCommit(static function () use (&$ran): void {
            $ran = true;
        });

        unset($transaction);

        self::assertFalse($ran);
    }

    public function test_a_committed_transaction_keeps_nothing_its_callbacks_captured(): void
    {
        $transaction = new FakeDriverTransaction();
        $captured = new stdClass();
        $held = WeakReference::create($captured);
        $transaction->afterCommit(static function () use ($captured): void {
        });
        unset($captured);

        $transaction->commit();

        self::assertNull($held->get());
    }

    public function test_registration_is_refused_once_the_transaction_ended(): void
    {
        $transaction = new FakeDriverTransaction();
        $transaction->commit();

        $this->expectException(TransactionException::class);
        $this->expectExceptionMessage('no longer open');

        $transaction->afterCommit(static fn (): null => null);
    }

    public function test_registration_from_a_callback_is_refused(): void
    {
        $transaction = new FakeDriverTransaction();
        $refusal = null;
        $transaction->afterCommit(static function () use ($transaction, &$refusal): void {
            $refusal = self::expectFailure(static fn (): mixed => $transaction->afterCommit(static fn (): null => null), TransactionException::class);
        });

        $transaction->commit();

        self::assertInstanceOf(TransactionException::class, $refusal);
    }

    public function test_registration_from_another_fiber_is_refused(): void
    {
        $transaction = new FakeDriverTransaction();
        $ran = false;

        $failure = self::inNewFiber(static fn (): mixed => $transaction->afterCommit(static function () use (&$ran): void {
            $ran = true;
        }));
        $transaction->commit();

        self::assertInstanceOf(TransactionException::class, $failure);
        self::assertStringContainsString('only be used from the Fiber that began it', $failure->getMessage());
        self::assertFalse($ran);
    }

    public function test_every_callback_runs_and_the_first_failure_is_reported_after_the_commit(): void
    {
        $transaction = new FakeDriverTransaction();
        $first = new DomainException('first');
        $ran = [];

        $transaction->afterCommit(static function () use ($first, &$ran): never {
            $ran[] = 1;

            throw $first;
        });
        $transaction->afterCommit(static function () use (&$ran): void {
            $ran[] = 2;
        });
        $transaction->afterCommit(static function () use (&$ran): never {
            $ran[] = 3;

            throw new LogicException('second');
        });

        try {
            $transaction->commit();
            self::fail('Expected AfterCommitException.');
        } catch (AfterCommitException $e) {
            self::assertSame($first, $e->getPrevious());
            self::assertStringContainsString('The transaction committed, but 2 of its after-commit callbacks threw', $e->getMessage());
        }

        self::assertSame([1, 2, 3], $ran);
        self::assertSame([true], $transaction->finished);
        self::assertSame([false], $transaction->released);
        self::assertFalse($transaction->isActive());
    }

    /** @param class-string<Throwable> $expected */
    private static function expectFailure(Closure $call, string $expected): Throwable
    {
        try {
            $call();
        } catch (Throwable $e) {
            self::assertInstanceOf($expected, $e);

            return $e;
        }

        self::fail("Expected {$expected}.");
    }

    private static function inNewFiber(Closure $call): ?Throwable
    {
        $fiber = new Fiber(static function () use ($call): ?Throwable {
            try {
                $call();
            } catch (Throwable $e) {
                return $e;
            }

            return null;
        });
        $fiber->start();

        return $fiber->getReturn();
    }
}
