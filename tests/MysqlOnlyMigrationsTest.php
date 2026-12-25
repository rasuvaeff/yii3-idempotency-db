<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3IdempotencyDb\Tests;

use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3IdempotencyDb\IdempotencyKeysTableName;
use Rasuvaeff\Yii3IdempotencyDb\Migration\M261225000000CompareIdempotencyKeysByBytes;
use Rasuvaeff\Yii3IdempotencyDb\Migration\M261225000100ClaimedDefaultsToFalse;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;
use Yiisoft\Db\Command\CommandInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;
use Yiisoft\Db\Schema\Column\StringColumn;
use Yiisoft\Db\Schema\TableSchema;

use function Rasuvaeff\Understudy\when;

/**
 * Which statements the two MySQL-only migrations issue, without a server.
 * What they do to a real table is checked by `CrossDatabaseMigrationTest`.
 */
#[Test]
#[Covers(M261225000000CompareIdempotencyKeysByBytes::class)]
#[Covers(M261225000100ClaimedDefaultsToFalse::class)]
final class MysqlOnlyMigrationsTest
{
    private const string KEY = 'key';
    private const string CLAIMED = 'claimed';

    #[DataProvider('statementProvider')]
    public function issuesOneStatementOnMysql(string $migration, string $table, string $expected): void
    {
        Assert::same($this->up($migration, 'mysql', self::schema(['key' => 'varchar', 'claimed' => 'bit']), $table), [$expected]);
    }

    public static function statementProvider(): iterable
    {
        yield 'key to varbinary' => [self::KEY, 'custom_tbl', 'ALTER TABLE `custom_tbl` MODIFY `key` varbinary(255) NOT NULL'];
        yield 'key, schema-qualified table' => [self::KEY, 'app.custom_tbl', 'ALTER TABLE `app`.`custom_tbl` MODIFY `key` varbinary(255) NOT NULL'];
        yield 'claimed default' => [self::CLAIMED, 'custom_tbl', 'ALTER TABLE `custom_tbl` ALTER COLUMN `claimed` SET DEFAULT 0'];
        yield 'claimed, schema-qualified table' => [self::CLAIMED, 'app.custom_tbl', 'ALTER TABLE `app`.`custom_tbl` ALTER COLUMN `claimed` SET DEFAULT 0'];
    }

    #[DataProvider('untouchedProvider')]
    public function leavesEverythingElseAlone(string $migration, string $driver, ?TableSchema $schema): void
    {
        Assert::same($this->up($migration, $driver, $schema), []);
    }

    public static function untouchedProvider(): iterable
    {
        $full = ['key' => 'varchar', 'claimed' => 'bit'];

        foreach ([self::KEY, self::CLAIMED] as $migration) {
            yield $migration . ': pgsql' => [$migration, 'pgsql', self::schema($full)];
            yield $migration . ': sqlite' => [$migration, 'sqlite', self::schema($full)];
            yield $migration . ': no such column' => [$migration, 'mysql', new TableSchema(name: 'custom_tbl')];
            yield $migration . ': no such table' => [$migration, 'mysql', null];
        }

        yield 'key already binary' => [self::KEY, 'mysql', self::schema(['key' => 'varbinary'])];
        yield 'key of another type is not ours to change' => [self::KEY, 'mysql', self::schema(['key' => 'char'])];
    }

    /**
     * Setting a default twice is harmless, so the migration does not ask what
     * the default is now.
     */
    public function theDefaultIsSetWhateverTheColumnTypeIs(): void
    {
        Assert::same(
            $this->up(self::CLAIMED, 'mysql', self::schema(['claimed' => 'tinyint'])),
            ['ALTER TABLE `custom_tbl` ALTER COLUMN `claimed` SET DEFAULT 0'],
        );
    }

    #[DataProvider('migrationProvider')]
    public function downChangesNothing(string $migration): void
    {
        $db = Understudy::for(ConnectionInterface::class);

        self::migration($migration, 'custom_tbl')->down(new MigrationBuilder(db: $db, informer: new NullMigrationInformer()));

        Assert::same(Understudy::calls(static fn() => $db->createCommand(Arg::any())), []);
    }

    public static function migrationProvider(): iterable
    {
        yield 'key' => [self::KEY];
        yield 'claimed' => [self::CLAIMED];
    }

    /**
     * @return list<string> the statements executed
     */
    private function up(string $migration, string $driver, ?TableSchema $schema, string $table = 'custom_tbl'): array
    {
        $executed = [];
        $command = Understudy::for(CommandInterface::class);
        when(static fn() => $command->bindValues(Arg::any()))->returns($command);
        when(static fn() => $command->getRawSql())->returns('');

        $db = Understudy::for(ConnectionInterface::class);
        when(static fn() => $db->getDriverName())->returns($driver);
        // refresh: true — a cached schema could still describe the old column
        when(static fn() => $db->getTableSchema($table, true))->returns($schema);
        when(static fn() => $db->createCommand(Arg::any()))->returns($command);

        self::migration($migration, $table)->up(new MigrationBuilder(db: $db, informer: new NullMigrationInformer()));

        foreach (Understudy::calls(static fn() => $db->createCommand(Arg::any())) as $call) {
            $executed[] = (string) $call->arg(0);
        }

        Assert::same(\count(Understudy::calls(static fn() => $command->execute())), \count($executed));

        return $executed;
    }

    private static function migration(string $migration, string $table): RevertibleMigrationInterface
    {
        $name = new IdempotencyKeysTableName($table);

        return $migration === self::KEY
            ? new M261225000000CompareIdempotencyKeysByBytes(table: $name)
            : new M261225000100ClaimedDefaultsToFalse(table: $name);
    }

    /**
     * @param array<string, string> $types column => database type
     */
    private static function schema(array $types): TableSchema
    {
        $schema = new TableSchema(name: 'custom_tbl');

        foreach ($types as $column => $type) {
            $schema->column($column, new StringColumn(dbType: $type));
        }

        return $schema;
    }
}
