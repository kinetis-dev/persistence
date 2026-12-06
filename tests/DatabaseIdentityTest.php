<?php

declare(strict_types=1);

namespace Kinetis\Persistence\Tests;

use Kinetis\Persistence\Contract\ReportsDatabaseIdentity;
use Kinetis\Persistence\Driver\MysqliAsyncClient;
use Kinetis\Persistence\Driver\PdoMysqlClient;
use Kinetis\Persistence\Driver\PdoPgsqlClient;
use Kinetis\Persistence\Driver\PgsqlAsyncClient;
use Kinetis\Persistence\Tests\Fixtures\FakeDriverTransaction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A client's identity is dialect, host, port and database, built without
 * a connection and without its credentials. The real-backend
 * NativeDriversTest proves each driver's transaction reports its
 * client's identity.
 */
final class DatabaseIdentityTest extends TestCase
{
    /**
     * @return iterable<string, array{ReportsDatabaseIdentity, string}>
     */
    public static function clients(): iterable
    {
        yield 'mysqli' => [new MysqliAsyncClient('db.internal', 'app_user', 's3cret-pass', 'shop', 13306), 'mysql://db.internal:13306/shop'];
        yield 'pdo mysql' => [new PdoMysqlClient('db.internal', 'app_user', 's3cret-pass', 'shop'), 'mysql://db.internal:3306/shop'];
        yield 'pgsql' => [new PgsqlAsyncClient('pg.internal', 'app_user', 's3cret-pass', 'ledger'), 'postgresql://pg.internal:5432/ledger'];
        yield 'pdo pgsql' => [new PdoPgsqlClient('pg.internal', 'app_user', 's3cret-pass', 'ledger', 15432), 'postgresql://pg.internal:15432/ledger'];
    }

    #[DataProvider('clients')]
    public function test_a_client_names_dialect_host_port_and_database_and_no_credential(ReportsDatabaseIdentity $client, string $expected): void
    {
        $identity = $client->databaseIdentity();

        self::assertSame($expected, $identity);
        self::assertStringNotContainsString('app_user', $identity);
        self::assertStringNotContainsString('s3cret-pass', $identity);
    }

    public function test_a_transaction_reports_the_identity_its_client_gave_it(): void
    {
        self::assertSame('mysql://fake:3306/fake', new FakeDriverTransaction()->databaseIdentity());
    }
}
