<p align="center">
  <img src="logo.svg" alt="Kinetis" width="420">
</p>

<p align="center">
  <strong>kinetis/persistence</strong>
  <br>
  <strong>Runtime-matched MySQL and Postgres clients with a transaction safety net</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/kinetis/persistence"><img src="https://img.shields.io/packagist/v/kinetis/persistence?label=version" alt="Packagist Version"></a>
  <a href="https://packagist.org/packages/kinetis/persistence"><img src="https://img.shields.io/packagist/dt/kinetis/persistence" alt="Packagist Downloads"></a>
  <a href="https://packagist.org/packages/kinetis/persistence"><img src="https://img.shields.io/packagist/php-v/kinetis/persistence" alt="PHP Version"></a>
  <a href="https://packagist.org/packages/kinetis/persistence"><img src="https://img.shields.io/packagist/l/kinetis/persistence" alt="License"></a>
  <a href="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml"><img src="https://github.com/kinetis-dev/kinetis/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
</p>

---

Part of [Kinetis](https://kinetis.dev/), a non-blocking PHP framework for
API-first applications, developed in the
[kinetis-dev/kinetis](https://github.com/kinetis-dev/kinetis) monorepo.
Usable standalone: it depends on no Kinetis package.

MySQL and Postgres through runtime-matched drivers: native
`ext-mysqli`/`ext-pgsql` async clients under a persistent worker, PDO
under boot-and-die. All of them present this package's own
`Contract\SqlLink`/`Contract\SqlTransaction` abstraction, so nothing
above the driver needs to know which one it's talking to.

```php
use Kinetis\Persistence\ConnectionDefinition;
use Kinetis\Persistence\Contract\SqlTransaction;
use Kinetis\Persistence\SqlConnectionFactory;
use Kinetis\Persistence\TransactionGuard;

$db = SqlConnectionFactory::create(new ConnectionDefinition(
    dialect: 'mysql',
    host: 'db.internal',
    database: 'shop',
    user: 'shop',
    password: $password,
));

// One guard per unit of work: a request, a job, a command.
$guard = new TransactionGuard($logger);

try {
    $guard->transaction($db, static function (SqlTransaction $tx): void {
        $tx->execute('UPDATE inventory SET stock = stock - 1 WHERE sku = ?', ['SKU-1']);
    });
} finally {
    $guard->rollbackDangling();
}
```

`ConnectionDefinition` holds the dialect (`mysql` or `pgsql`), the
driver selection, host, port (the dialect's own by default), database,
credentials, `ConnectionOptions` (charset, TLS, connect timeout, pool
width) and how many connections to open at construction.
`SqlConnectionFactory::create()` builds the client its driver selection
names: `native` (mysqli or ext-pgsql async), `pdo`, or `auto`, which
picks native under the Kinetis HTTP server and the AMPHP runtime
(`KINETIS_RUNTIME=resident-event-loop`),
FrankenPHP worker mode or RoadRunner, PDO everywhere else.
`SqlConnectionFactory::singleSession()` builds a PDO client pinned to
the first session it opens, which never opens a replacement: the client
for work that lives in the session, such as a session-scoped advisory
lock. An ordinary PDO client gives up its session after a failed
statement or `beginTransaction()` and opens a fresh one on its next
call, without sending the failed statement again.

## Several statements at once

`executeAll()` runs a batch of independent statements and returns their
results in statement order:

```php
use function Kinetis\Persistence\executeAll;

[$order, $items] = executeAll($db, [
    ['SELECT * FROM orders WHERE id = ?', [$id]],
    ['SELECT COUNT(*) AS n FROM order_items WHERE order_id = ?', [$id]],
]);
```

The native clients implement `Contract\ExecutesBatches`: the statements
run at once, each on its own pooled connection, and the calling Fiber
waits for all of them, with no Fiber per statement. On any other link, a
PDO client or a transaction, they run one after another. On every client
and transaction of this package, one statement refused by the parameter
check refuses the batch with nothing sent; a link of another package
that is neither a `MysqlLink` nor a `PostgresLink` checks each statement
as it runs it. Every other statement runs whatever happens to the rest,
and the lowest-index failure is rethrown once all of them have finished. A
Fiber holding a transaction passes the transaction; the native client
refuses the batch, as it refuses `execute()`.

## Reads on another link

`Contract\RoutesReads` is the interface of a link that sends lock-free
reads elsewhere, typically to a read replica: `reader()` returns the
link the next such read runs on, of the same dialect and never a
transaction. The caller decides what counts as such a read, and sends
every other statement through the link itself. A read whose reader
throws `Exception\ConnectionException` is reported to `readerFailed()`,
which rethrows the failure or moves the read, and the caller then runs
it once more on what `reader()` returns. No client of this package
implements it; `kinetis/database-bridge` builds the read-replica link
that does, and `kinetis/query-builder` sends its select terminals to
`reader()`.

## What the host owns

- **A guard per unit of work.** `TransactionGuard::transaction()`
  commits on success and rolls back on any throw. A transaction begun
  with the guard's own `beginTransaction()` and held open across calls is
  tracked until the unit of work ends, where the host calls
  `rollbackDangling()` from a `finally`, so it runs whether the work
  returned or threw. It closes every tracked transaction still open,
  logs a warning for each, and rethrows the first cleanup failure once
  all have been attempted. A guard is never shared between units of
  work.
- **A client per connection for the process's lifetime.** The async
  clients are connection pools: build each once at startup and reuse it
  across units of work. Under a persistent worker, warm the mysqli pool
  at startup (`warmConnections`); see the documentation for why.
- **Closing clients at shutdown.** `close()` takes a client out of
  service and ends the connections it holds; every later call throws
  `Exception\ConnectionException`. Call it when the process stops using
  the client.

## Work after the commit

```php
$guard->transaction($db, static function (SqlTransaction $tx) use ($orderId, $mailer): void {
    $tx->execute('UPDATE orders SET status = ? WHERE id = ?', ['paid', $orderId]);
    $tx->afterCommit(static fn () => $mailer->sendReceipt($orderId));
});
```

`$mailer` is an application service. `SqlTransaction::afterCommit()`
registers a callback to run once the server acknowledged the `COMMIT`
and the transaction released its connection, so the callback sees the
committed rows from any connection, the client it began on included.
Callbacks run in registration order on the transaction's Fiber, inside
`commit()`, and may suspend it. Registration is accepted from that Fiber
while the transaction is active; otherwise it throws
`Exception\TransactionException`. A rollback, a refused or
unacknowledged `COMMIT`, `close()` and a transaction dropped without
ending drop the callbacks unrun, and every ending clears the list. Every
callback is attempted; when any throws, `commit()` throws
`Exception\AfterCommitException` once they all ran, with the first
failure as `getPrevious()`.

Every client and transaction implements
`Contract\ReportsDatabaseIdentity`: `databaseIdentity()` names the
database it reaches as `dialect://host:port/database` (`mysql` or
`postgresql`), from the configured values and without credentials. Equal
identities are the same database; a link or transaction without the
interface has an unknown identity.

## Failures

Every persistence failure is an `Exception\SqlException`:

- **`Exception\ConnectionException`**: connecting failed, or an
  established connection died.
- **`Exception\QueryException`**: a statement was rejected or failed.
  `getQuery()` is its SQL text, `getCode()` the server's own error number
  (`0` where none was reported), and `getSqlState()` the SQLSTATE the
  server or driver reported, or `null`.
- **`Exception\TransactionException`**: transaction misuse, meaning a statement
  on a transaction the server or the application already ended, nesting
  the driver refuses, or a failed `COMMIT`/`ROLLBACK`.
  - **`Exception\TransactionAbortedException`**: `commit()` on a
    PostgreSQL transaction in which a statement failed. PostgreSQL aborts
    the transaction at the first failed statement, so `commit()` rolls it
    back: the outcome is known, and nothing was committed. `getPrevious()`
    is the first statement's `QueryException`.

`Exception\AfterCommitException` is not one of them: it reports a
transaction that committed and an after-commit callback that threw, so
retry or rollback handling for `SqlException` must not apply to it.

`QueryException::isUniqueViolation()` is the portable unique-conflict
classifier, true on every driver for PostgreSQL's SQLSTATE `23505` and
for the MySQL family's error 1062, `ER_DUP_ENTRY`. MySQL and MariaDB
report SQLSTATE `23000` for every integrity violation, a `NOT NULL` one
included, so there the error number decides and the SQLSTATE cannot.
Classifying a failure changes nothing about it: the statement is not
retried and the error is not suppressed.

Let a unique key settle a race instead of reading before the write, since
two requests can both find a value free, and catch the violation outside
`TransactionGuard::transaction()`, which has already rolled the
transaction back by then. On PostgreSQL, a violation caught inside the
transaction does not let the work go on: the server has aborted the
transaction, and `commit()` throws `TransactionAbortedException`.

## Instrumentation

Pass a `Contract\SqlInstrumentation` as either factory method's second
argument to receive what every client and transaction reports: a query
dispatched, sent to the server, and reaped; a transaction started, and
ended as `commit`, `rollback` or `unknown`. A transaction's own `BEGIN`,
`COMMIT` and `ROLLBACK` are not query moments, since the started/ended pair
reports them, while every statement run through the transaction
reports all three. A client contains any failure its instrumentation
throws, so instrumentation cannot change a query result, a transaction
outcome or the release of a connection.

Every moment runs inline on the query's Fiber: an implementation must not
suspend, must stay bounded, and must perform no blocking I/O. Anything
it exports goes to separately owned, bounded infrastructure. A client
keeps its instrumentation for its whole lifetime, so the implementation
holds no mutable request or unit-of-work state. `queryDispatched()`
receives the complete SQL text; bound parameter values are never passed,
but the text can carry literals, so never log or export it verbatim.

## With Kinetis

```sh
composer require kinetis/database-bridge
```

[`kinetis/database-bridge`](https://github.com/kinetis-dev/database-bridge)
builds the clients from `DB_*` configuration, binds the default
connection, provides lazy request-scoped `TransactionGuard` cleanup, and
reports through Kinetis telemetry.

## Installation

```sh
composer require kinetis/persistence
```

Requires PHP 8.5 or 8.6, plus the extension for the driver you use:
`ext-mysqli`, `ext-pgsql` (with `ext-sockets`), `ext-pdo_mysql` or
`ext-pdo_pgsql`. Full documentation:
[kinetis.dev/docs/persistence.html](https://kinetis.dev/docs/persistence.html).

## License

MIT. See [LICENSE](LICENSE).
