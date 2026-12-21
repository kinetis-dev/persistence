<?php

declare(strict_types=1);

namespace Kinetis\Persistence\Driver;

use ArrayIterator;
use IteratorAggregate;
use Kinetis\Persistence\Contract\SqlResult;
use Traversable;

/**
 * The one buffered result implementation every driver shares; see
 * {@see SqlResult} for why buffering is part of the contract.
 *
 * @implements IteratorAggregate<int, array<string, mixed>>
 */
final class BufferedSqlResult implements SqlResult, IteratorAggregate
{
    private int $cursor = 0;

    /**
     * @param list<array<string, mixed>> $rows
     * @param int|null $rowCount Affected rows for DML, row count for SELECT.
     */
    public function __construct(
        private readonly array $rows,
        private readonly ?int $rowCount,
        private readonly ?int $columnCount,
        private readonly int|string|null $lastInsertId = null,
    ) {}

    /**
     * Each call iterates the rows from the first, independently of
     * fetchRow()'s cursor and of any other iteration: an ArrayIterator
     * over the buffered list rather than a Generator stepping through it.
     */
    #[\Override]
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->rows);
    }

    #[\Override]
    public function fetchRow(): ?array
    {
        return $this->rows[$this->cursor++] ?? null;
    }

    #[\Override]
    public function getRowCount(): ?int
    {
        return $this->rowCount;
    }

    #[\Override]
    public function getColumnCount(): ?int
    {
        return $this->columnCount;
    }

    #[\Override]
    public function getLastInsertId(): int|string|null
    {
        return $this->lastInsertId;
    }
}
