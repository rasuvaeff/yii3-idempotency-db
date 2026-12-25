<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3IdempotencyDb\Migration;

use Rasuvaeff\Yii3IdempotencyDb\IdempotencyKeysTableName;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;
use Yiisoft\Db\Migration\TransactionalMigrationInterface;

/**
 * Sets the default of `claimed` to false on MySQL and MariaDB.
 *
 * The first migration declares `boolean NOT NULL DEFAULT FALSE`, and on these
 * servers the column came out as `bit(1)` with a default of `b'1'`: a row
 * inserted without the column would count as a claim in flight (#50). The
 * storage always writes the column, so nothing it stored is affected; the
 * default matters to a row inserted by hand and to later migrations.
 *
 * Changing a default rewrites no rows. PostgreSQL and SQLite got `false` as
 * written and are left alone.
 *
 * `down()` does not bring the wrong default back.
 *
 * @api
 */
final readonly class M261225000100ClaimedDefaultsToFalse implements RevertibleMigrationInterface, TransactionalMigrationInterface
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

        if (!$db->getTableSchema($this->table->value, true)?->getColumn('claimed') instanceof \Yiisoft\Db\Schema\Column\ColumnInterface) {
            return;
        }

        $b->execute(sprintf('ALTER TABLE `%s` ALTER COLUMN `claimed` SET DEFAULT 0', str_replace('.', '`.`', $this->table->value)));
    }

    #[\Override]
    public function down(MigrationBuilder $b): void {}
}
