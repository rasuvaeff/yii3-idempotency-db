<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3IdempotencyDb\Migration;

use Rasuvaeff\Yii3IdempotencyDb\IdempotencyKeysTableName;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;
use Yiisoft\Db\Migration\TransactionalMigrationInterface;

/**
 * Makes `key` compare byte for byte on MySQL and MariaDB, by turning it from
 * `VARCHAR` into `VARBINARY`.
 *
 * A `VARCHAR` there compares by the collation of the server, which ignores
 * case and accents — on MariaDB trailing spaces too. A request under the key
 * `order-1` was answered with the response stored under `Order-1` (#51).
 * PostgreSQL and SQLite always compared bytes.
 *
 * `VARBINARY` rather than a binary collation: no such collation has one name
 * on both servers, and `utf8mb4_bin` still ignores trailing spaces.
 *
 * The table is rebuilt once. A column that is not a `varchar` — already
 * changed by hand — is left alone. Keys that were distinct stay distinct, so
 * the change cannot fail on existing rows.
 *
 * `down()` keeps the column: back under a collation, keys that differ only in
 * case would collide on the primary key.
 *
 * @api
 */
final readonly class M261225000000CompareIdempotencyKeysByBytes implements RevertibleMigrationInterface, TransactionalMigrationInterface
{
    public function __construct(
        private IdempotencyKeysTableName $table = new IdempotencyKeysTableName(),
    ) {}

    #[\Override]
    public function up(MigrationBuilder $b): void
    {
        $db = $b->getDb();

        if ($db->getDriverName() !== 'mysql') {
            return;
        }

        // refresh: true — a cached schema could still describe the old column
        if ($db->getTableSchema($this->table->value, true)?->getColumn('key')?->getDbType() !== 'varchar') {
            return;
        }

        $b->execute(sprintf('ALTER TABLE `%s` MODIFY `key` varbinary(255) NOT NULL', str_replace('.', '`.`', $this->table->value)));
    }

    #[\Override]
    public function down(MigrationBuilder $b): void {}
}
