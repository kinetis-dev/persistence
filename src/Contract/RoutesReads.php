<?php

declare(strict_types=1);

namespace Kinetis\Persistence\Contract;

use Kinetis\Persistence\Exception\ConnectionException;

/**
 * A link that can send a lock-free read to another link, a read replica,
 * rather than run it itself.
 *
 * reader() names the link for the read about to run. A caller sends it
 * a statement only when that statement writes nothing, takes no lock,
 * and tolerates data older than the link's own: a replica can lag its
 * primary. Everything else goes through the link itself.
 * Kinetis\QueryBuilder\Query is the caller that does, for its select
 * terminals.
 *
 * The reader speaks the link's dialect and is never a transaction. It
 * may be the server the link's own statements reach, which is the answer
 * whenever the link decides a read must see its writes.
 */
interface RoutesReads
{
    public function reader(): MysqlLink|PostgresLink;

    /**
     * Reports that a read on $reader, which reader() returned, failed
     * with $failure before it produced a result.
     *
     * Throws $failure when the failure stands. Returning means the link
     * has moved the read elsewhere: the caller runs the same read once
     * more, on what reader() returns now, which is never $reader, and a
     * failure there is final.
     *
     * @throws ConnectionException
     */
    public function readerFailed(MysqlLink|PostgresLink $reader, ConnectionException $failure): void;
}
