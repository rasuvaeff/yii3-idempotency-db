# Upgrade guide

## 4.1 → 4.2

No migration and no code change in the application. The middleware now comes
from `rasuvaeff/idempotency` 1.0; `composer update` moves the family together.
What changed in its answers is in UPGRADE.md of `rasuvaeff/yii3-idempotency`.

### Rolling back to 4.2.0

4.2.1 and later store a response header that is not valid UTF-8 as
`["base64", …]`. 4.2.0 cannot read such a record: a request with its key fails
with `InvalidRecordRowException`, also after the record has expired.

- Run `deleteExpired()` after the rollback, and again when the TTL of the
  records 4.2.1 wrote is over. It removes the expired ones.
- Do not delete records that have not expired. A retry of such a request would
  run its handler a second time.

## 4.0 → 4.1

### MySQL and MariaDB: run the two new migrations

```bash
./yii migrate:up
```

`M261225000000CompareIdempotencyKeysByBytes` turns `key` from `VARCHAR` into
`VARBINARY`, so keys that differ only in case or accents stop being the same
key. `M261225000100ClaimedDefaultsToFalse` sets the default of `claimed` to false.
Neither does anything on PostgreSQL and SQLite. The order against the code
deploy does not matter.

The first one rebuilds the table and its primary key and blocks writes until it
is done; run `deleteExpired()` first, then migrate at a quiet time. The second
rewrites no rows.

Clients that show a `VARBINARY` as hex (some GUI tools) will show `key` that
way; the values are the same bytes.

### Nothing to do for the code changes

The token of a claim now ends in six random digits
(`2026-01-01 00:01:00.482163`). Claims taken by 4.0 keep working during a
rolling deploy: the comparisons accept both forms. If you parse
`IdempotencyClaim::$token` yourself, do not: it is opaque.

A request that loses a deadlock on MySQL while taking over an expired claim is
now answered like any request for a taken key instead of failing.

## 3.x → 4.0

1. Raise the family in one update: `rasuvaeff/yii3-idempotency` `^3.0` and
   `rasuvaeff/yii3-idempotency-db` `^4.0`.
2. Replace `Rasuvaeff\Yii3Idempotency\*` with `Rasuvaeff\Idempotency\*` in
   application code, configuration and tests. `Rasuvaeff\Yii3IdempotencyDb\*`
   keeps its name. There are no class aliases.

No schema change and no data migration: apply the migrations up to 3.2 first if
you have not; 4.0 adds none.

If you call `DbIdempotencyStorage` directly: `claim()` returns an
`IdempotencyClaim` or `null`; pass that object to `store()` and `release()`,
which return `bool`.

## 3.1 → 3.2

### MySQL and MariaDB: widen `body`

```bash
./yii migrate:up
```

`M261223000000WidenIdempotencyBody` changes `body` from `TEXT` to `LONGTEXT`. It
does nothing on PostgreSQL and SQLite, nor on a column you already widened. The
order against the code deploy does not matter.

The type change rebuilds the table and blocks writes until it is done. Delete
expired rows first (`DbIdempotencyStorage::deleteExpired()`), then run it at a
quiet time.

## → unreleased (the `body_encoding` column)

`DbIdempotencyStorage::claim()` writes a `body_encoding` column on every claim,
so the bundled `M260822000000AddBodyEncodingColumn` migration must be applied
**before** this version serves a request:

```bash
./yii migrate:up
```

Nothing else is needed — the column defaults to `plain`, which is what every row
written by an earlier version holds. If your deployment applies migrations by
namespace (`setSourceNamespaces()`, the documented registration), the new
migration is picked up with no configuration change.

Reverting it requires a driver that implements `DROP COLUMN`; `yiisoft/db-sqlite`
does not, and raises `NotSupportedException` on `migrate:down`.

## 1.x → 2.0

The bundled migration moved into the package namespace:

```
M260611000000CreateIdempotencyKeysTable
→ Rasuvaeff\Yii3IdempotencyDb\Migration\M260611000000CreateIdempotencyKeysTable
```

`yiisoft/db-migration` stores the applied migration's class name verbatim in the
`migration` table. Without the two steps below, `migrate:up` sees the namespaced
class as a *new* migration and fails with "table already exists".

### 1. Rewrite the applied migration's name

```sql
UPDATE migration
SET name = 'Rasuvaeff\\Yii3IdempotencyDb\\Migration\\M260611000000CreateIdempotencyKeysTable'
WHERE name = 'M260611000000CreateIdempotencyKeysTable';
```

Run this **before** the first `migrate:up` on 2.0. If you have never applied the
migration, skip it — there is nothing to rename.

### 2. Register by namespace instead of by path

```diff
 MigrationService::class => [
-    'setSourcePaths()' => [[__DIR__ . '/../vendor/rasuvaeff/yii3-idempotency-db/migrations']],
+    'setSourceNamespaces()' => [['Rasuvaeff\\Yii3IdempotencyDb\\Migration']],
 ],
```

The path form no longer resolves: `migrations/` is gone and the class lives
under `src/Migration/`, autoloaded via PSR-4.

### 3. Remove any DI definition of the migration

```diff
-M260611000000CreateIdempotencyKeysTable::class => [
-    '__construct()' => ['table' => 'my_table'],
-],
```

That recipe was documented in 1.x and **never worked** — the migration is built
by `Injector::make()`, which resolves arguments by type and ignores container
definitions keyed by the migration's class. It also makes the container fatal at
build time in every request, because the class is not autoloadable until the
migration runner requires it.

Set the table name in params instead; the same value now reaches the migration
and `DbIdempotencyStorage`:

```php
'rasuvaeff/yii3-idempotency-db' => [
    'table' => 'my_table',
    'table_prefix' => '',
],
```

### Defaults are unchanged

The default table and index names are exactly what 1.x produced, so this release
needs no schema migration — only the `migration` table row above.
