<?php

declare(strict_types=1);

namespace Kinetis\Persistence\Contract;

/**
 * A link or transaction that names the database its statements reach, so
 * a caller can tell whether a transaction and a link write to the same
 * database.
 *
 * Every client and transaction in Kinetis\Persistence\Driver implements
 * it. The identity is `dialect://host:port/database`, the dialect being
 * `mysql` or `postgresql`, built from the configured connection values
 * as given: it carries no user or password, and two spellings of one
 * server (`localhost` and `127.0.0.1`) are two identities. Equal
 * identities mean the same database; unequal ones prove nothing. A link
 * or transaction without this interface has an unknown identity.
 */
interface ReportsDatabaseIdentity
{
    /** @return non-empty-string */
    public function databaseIdentity(): string;
}
