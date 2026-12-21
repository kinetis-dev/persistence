<?php

declare(strict_types=1);

namespace Kinetis\Persistence\Tests;

use Kinetis\Persistence\Driver\BufferedSqlResult;
use PHPUnit\Framework\TestCase;

final class BufferedSqlResultTest extends TestCase
{
    public function test_foreach_yields_the_full_set_and_fetch_row_advances_independently(): void
    {
        $result = new BufferedSqlResult([['n' => 1], ['n' => 2]], 2, 1);

        self::assertSame([['n' => 1], ['n' => 2]], \iterator_to_array($result));
        self::assertSame(['n' => 1], $result->fetchRow());
        // foreach above did not consume the fetchRow() cursor.
        self::assertSame(['n' => 2], $result->fetchRow());
        self::assertNull($result->fetchRow());
    }

    /**
     * Iterating twice, or interleaved, reads every row with its list key
     * each time.
     */
    public function test_every_iteration_reads_the_whole_set_from_the_first_row(): void
    {
        $result = new BufferedSqlResult([['n' => 1], ['n' => 2]], 2, 1);
        $outer = [];

        foreach ($result as $i => $row) {
            $outer[$i] = [$row, \iterator_to_array($result)];
        }

        self::assertSame([
            0 => [['n' => 1], [['n' => 1], ['n' => 2]]],
            1 => [['n' => 2], [['n' => 1], ['n' => 2]]],
        ], $outer);
        self::assertSame([['n' => 1], ['n' => 2]], \iterator_to_array($result));
    }

    public function test_metadata_accessors_return_what_was_captured(): void
    {
        $result = new BufferedSqlResult([], 3, null, 42);

        self::assertSame(3, $result->getRowCount());
        self::assertNull($result->getColumnCount());
        self::assertSame(42, $result->getLastInsertId());
    }

    public function test_last_insert_id_defaults_to_null(): void
    {
        self::assertNull(new BufferedSqlResult([], 0, 2)->getLastInsertId());
    }

    /**
     * MySQL's UNSIGNED BIGINT allows generated ids past PHP_INT_MAX;
     * the contract carries such a value as its own canonical decimal
     * string rather than forcing a lossy int cast, and this class must
     * store and return it unchanged.
     */
    public function test_last_insert_id_holds_a_string_beyond_php_int_max_unchanged(): void
    {
        $result = new BufferedSqlResult([], 1, null, '18446744073709551615');

        self::assertSame('18446744073709551615', $result->getLastInsertId());
    }
}
