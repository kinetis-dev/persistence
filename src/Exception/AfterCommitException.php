<?php

declare(strict_types=1);

namespace Kinetis\Persistence\Exception;

use RuntimeException;
use Throwable;

/**
 * The transaction committed, and at least one of its after-commit
 * callbacks threw. Every callback was attempted; getPrevious() is the
 * first failure.
 *
 * It is not a {@see SqlException}: the committed work stands, so code that
 * retries or reports a failed transaction on SqlException must not
 * treat this as one.
 */
final class AfterCommitException extends RuntimeException
{
    public function __construct(Throwable $first, int $failures)
    {
        parent::__construct(
            "The transaction committed, but {$failures} of its after-commit callbacks threw. Every callback "
            . 'was attempted; the previous exception is the first failure.',
            0,
            $first,
        );
    }
}
