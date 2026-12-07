<?php

declare(strict_types=1);

namespace Kinetis\Persistence\Contract;

/**
 * A MySQL transaction. It carries the dialect marker so `new Query($tx)`
 * detects the dialect the same way it does for a plain link.
 *
 * @extends SqlTransaction<MysqlTransaction>
 */
interface MysqlTransaction extends SqlTransaction, MysqlLink
{
}
