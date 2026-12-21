<?php

declare(strict_types=1);

namespace Kinetis\Persistence;

use Kinetis\Persistence\Contract\ExecutesBatches;
use Kinetis\Persistence\Contract\MysqlLink;
use Kinetis\Persistence\Contract\PostgresLink;
use Kinetis\Persistence\Contract\SqlLink;
use Kinetis\Persistence\Contract\SqlResult;
use Kinetis\Persistence\Driver\SqlDialect;
use Kinetis\Persistence\Driver\SqlParamPreflight;
use Throwable;

/**
 * Runs $statements as {@see SqlLink::execute()} would and returns their
 * results in statement order.
 *
 * On a link that {@see ExecutesBatches} the link runs them: the native
 * mysqli and pgsql clients at once on several pooled connections from the
 * calling Fiber. On any other link, a PDO client or a transaction, they
 * run one after another on its one connection.
 *
 * Either way every statement runs, whatever happens to the others, and
 * once all of them have finished the lowest-index failure is rethrown.
 * On a {@see MysqlLink} or {@see PostgresLink}, which every client and
 * transaction in this package is, every statement is pre-flighted first,
 * and one refusal refuses the whole batch with nothing sent. A link that
 * is neither pre-flights each statement in its own execute(), so a
 * refusal there is that statement's failure, after the ones before it
 * have run.
 *
 * @param list<array{string, list<mixed>}> $statements [sql, params] pairs
 * @return list<SqlResult>
 */
function executeAll(SqlLink $link, array $statements): array
{
    if ($link instanceof ExecutesBatches) {
        return $link->executeAll($statements);
    }

    // A link without a dialect marker pre-flights each statement in its
    // own execute(), the one place that knows its dialect.
    $preflight = match (true) {
        $link instanceof MysqlLink => new SqlParamPreflight(SqlDialect::Mysql),
        $link instanceof PostgresLink => new SqlParamPreflight(SqlDialect::Postgres),
        default => null,
    };

    if ($preflight !== null) {
        foreach ($statements as [$sql, $params]) {
            $preflight->run($sql, $params);
        }
    }

    $results = [];
    $failure = null;

    foreach ($statements as [$sql, $params]) {
        try {
            $results[] = $link->execute($sql, $params);
        } catch (Throwable $e) {
            $failure ??= $e;
        }
    }

    if ($failure !== null) {
        throw $failure;
    }

    return $results;
}
