<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3IdempotencyDb\Migration;

use Rasuvaeff\Yii3IdempotencyDb\IdempotencyKeysTableName;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;
use Yiisoft\Db\Migration\TransactionalMigrationInterface;

/**
 * Widens `body` to `LONGTEXT` on MySQL and MariaDB, where `TEXT` ends at
 * 65,535 bytes.
 *
 * A longer response cannot be stored. The middleware sends it to the client
 * anyway and leaves the claim in place, so once the claim TTL ends a retry runs
 * the handler a second time. A base64-encoded binary body gets there at about
 * 48 KB.
 *
 * Only a `text` column on the MySQL driver is changed. A column already widened
 * by hand is left alone, so nobody pays for a second table rebuild and a
 * `longtext` is never narrowed. PostgreSQL and SQLite do not limit `text`.
 *
 * `down()` keeps the wider column: narrowing it could cut stored data.
 *
 * @api
 */
final readonly class M261223000000WidenIdempotencyBody implements RevertibleMigrationInterface, TransactionalMigrationInterface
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

        if ($db->getTableSchema($this->table->value, true)?->getColumn('body')?->getDbType() !== 'text') {
            return;
        }

        $b->alterColumn($this->table->value, 'body', 'longtext NOT NULL');
    }

    #[\Override]
    public function down(MigrationBuilder $b): void {}
}
