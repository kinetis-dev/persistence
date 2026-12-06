<?php

declare(strict_types=1);

namespace Kinetis\Persistence\Tests\Integration;

use Kinetis\Persistence\Contract\SqlLink;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * afterCommit() on every real driver: a callback runs once the server
 * acknowledged COMMIT, so another connection and the transaction's own
 * root link already see the row, and a rollback runs nothing.
 */
final class AfterCommitTest extends DriverCase
{
    #[DataProvider('drivers')]
    public function test_a_callback_sees_the_committed_row_from_another_connection_and_the_root_link(string $driver): void
    {
        $db = self::makeClient($driver);
        $other = self::makeClient($driver);
        $db->query('DROP TABLE IF EXISTS drv_after_commit');
        $db->query('CREATE TABLE drv_after_commit (id ' . self::autoIncrementColumn($driver) . ', s VARCHAR(32) NOT NULL)');
        $seen = null;

        $tx = $db->beginTransaction();
        $tx->execute('INSERT INTO drv_after_commit (s) VALUES (?)', ['committed']);
        $tx->afterCommit(static function () use ($db, $other, &$seen): void {
            $seen = [self::rows($other), self::rows($db)];
        });

        self::assertSame(0, self::rows($other), 'nothing is visible before COMMIT');
        $tx->commit();

        self::assertSame([1, 1], $seen);

        $tx = $db->beginTransaction();
        $tx->execute('INSERT INTO drv_after_commit (s) VALUES (?)', ['rolled back']);
        $tx->afterCommit(static function (): never {
            self::fail('A rolled-back transaction ran its after-commit callback.');
        });
        $tx->rollback();

        self::assertSame(1, self::rows($other));

        $db->query('DROP TABLE drv_after_commit');
        $other->close();
        $db->close();
    }

    private static function rows(SqlLink $link): int
    {
        return (int) ($link->query('SELECT COUNT(*) AS c FROM drv_after_commit')->fetchRow()['c'] ?? -1);
    }
}
