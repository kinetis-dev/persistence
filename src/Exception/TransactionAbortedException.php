<?php

declare(strict_types=1);

namespace Kinetis\Persistence\Exception;

/**
 * commit() rolled the transaction back, because a statement in it had
 * failed: PostgreSQL aborts a transaction on any statement error. The
 * outcome is known — nothing the transaction wrote was committed.
 * getPrevious() is the first statement failure.
 */
final class TransactionAbortedException extends TransactionException
{
    public function __construct(QueryException $firstFailure)
    {
        parent::__construct(
            'Commit refused: a statement in this transaction failed, so the server had already aborted it. The '
            . 'transaction was rolled back; the previous exception is the first statement failure.',
            0,
            $firstFailure,
        );
    }
}
