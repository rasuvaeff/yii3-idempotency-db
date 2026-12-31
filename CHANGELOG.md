# Changelog

## 4.2.2 — 2026-12-31

- **Fixed:** an expired record that cannot be decoded no longer blocks its key. The row was decoded before its `expires_at` was looked at, so a record in a format this version does not know was an error on every request until `deleteExpired()` ran, however long ago it had expired (#58).
- Documentation: what a rollback to 4.2.0 needs.

## 4.2.1 — 2026-12-31

- **Fixed:** a response with a header value that is not UTF-8, such as a file name in Latin-1, was never stored, and once the claim expired a retry ran the handler again. Such headers are stored as base64 and replayed byte for byte. Rows with other headers look as before; a version older than this one cannot read the new ones (#56).
- **Fixed:** a locked database, a lock wait timeout and a lost connection were read as a key taken by another request, so a request whose handler had succeeded could be answered 409. Only a duplicate key is a taken key now; any other failure is thrown (#56).

## 4.2.0 — 2026-12-25

See UPGRADE.md. No migration.

- Needs `rasuvaeff/idempotency` ^1.0 and `rasuvaeff/yii3-idempotency` ^3.1. The storage contract and the table are unchanged.
- A row whose fingerprint is empty is reported as `InvalidRecordRowException`, like any other corrupted row; a claim row with an empty fingerprint reports no fingerprint.
- The contract suite is `rasuvaeff/idempotency-testing` ^0.3.

## 4.1.0 — 2026-12-25

See UPGRADE.md.

- Fixed: two claims of one key taken within the same second shared a token, so the receipt of a released claim could release or finish the claim taken after it. The token is still the `expires_at` the claim wrote, now with six random digits as its fraction (`2026-01-01 00:01:00.482163`); no schema change, and claims taken by 4.0 keep working (#48).
- Fixed: on MySQL, when several requests raced for a key whose claim had expired, the server could pick one of them as a deadlock victim and the request failed with error 1213. Outside a transaction `claim()` now answers `null` for it, as for any taken key, and the cleanup in `load()` ignores it; inside the caller's transaction the error is still passed on, because the database has rolled that transaction back (#49).
- Fixed: on MySQL and MariaDB the `claimed` column was created as `bit(1)` with a default of `b'1'` instead of false. The new migration `M261225000100ClaimedDefaultsToFalse` corrects the default; it rewrites no rows. Nothing the storage wrote was affected (#50).
- Fixed: on MySQL and MariaDB keys that differ only in case or accents (on MariaDB in trailing spaces too) were the same key, because a `VARCHAR` compares by the collation of the server: a request under `order-1` was answered with the response stored under `Order-1`. The new migration `M261225000000CompareIdempotencyKeysByBytes` turns `key` into `VARBINARY`; it skips a column that is no longer a `VARCHAR` and does nothing on PostgreSQL and SQLite. It rebuilds the table once (#51).
- The storage is now checked against the 37 contract scenarios of `rasuvaeff/idempotency-testing`, on SQLite in the build and on MySQL, MariaDB and PostgreSQL in CI, where a race of six processes over 150 keys runs as well. CI gained a MariaDB leg.


- **Breaking: built on `rasuvaeff/idempotency`.** The middleware and the storage contract moved from `rasuvaeff/yii3-idempotency` to the framework-agnostic `rasuvaeff/idempotency` (`Rasuvaeff\Idempotency`, was `Rasuvaeff\Yii3Idempotency`). This package requires it together with `rasuvaeff/yii3-idempotency` ^3.0, which keeps the Yii3 wiring. `Rasuvaeff\Yii3IdempotencyDb` keeps its name; the table, the migrations and the params are unchanged, and rows written by 3.x are read by 4.0. See `UPGRADE.md`.
- **Breaking: `DbIdempotencyStorage` follows the claim-receipt contract.** `claim()` returns `?IdempotencyClaim`, `store($claim, $record)` and `release($claim)` return `bool`. The ownership token — the claim deadline, as before — now travels in the claim instead of being remembered inside the storage object (`ClaimDeadlines` and its 1024-entry map are gone).
- **Fixed:** when one storage object served two requests under the same key — Swoole, ReactPHP, AMPHP, fibers — the second claim replaced the first one's remembered deadline, so a handler that outlived `claimTtlSeconds` could overwrite the claim that had taken its key over. PHP-FPM and RoadRunner were not affected. A fenced-out `store()` is now reported as `false`, and the middleware answers that request with `409 Conflict`.

## 3.2.0 — 2026-12-23

- Fixed: on MySQL and MariaDB a response over 65,535 bytes (about 48 KB of binary, stored as base64) was sent but not stored, so a retry after the claim TTL ran the handler again. The new migration `M261223000000WidenIdempotencyBody` widens `body` to `LONGTEXT` there; it skips a column already widened by hand and does nothing on PostgreSQL and SQLite. It rebuilds the table — see UPGRADE.md (#44).

## 3.1.3 — 2026-12-05

- Tests: a deterministic simulation of paying clients, worker processes and the database storage under `IdempotencyMiddleware` (rasuvaeff/property-testing-sim 0.2) is now a regression test: it found rasuvaeff/yii3-idempotency#46 in three steps and stays green with the fix.
- The minimum `rasuvaeff/yii3-idempotency` is now 2.3.3, the release that fixes #46.

## 3.1.2 — 2026-12-04

- Fixed: a fenced `UPDATE` in `store()` that threw (deadlock, lost connection) had already spent the claim's fence token, so a second `store()` of the same record fell through to an `INSERT` that lost to the claim row and stored nothing (#37). The token is now put back when the write fails. yii3-idempotency retries a failed `store()` once after a successful handler (rasuvaeff/yii3-idempotency#46), and that retry now completes the claim.

## 3.1.1 — 2026-11-25

- Fixed: a failed in-band sweep of expired rows no longer fails the `claim()` that
  already succeeded and leaves its key claimed until `claimTtlSeconds` passes. Inside
  a caller's transaction the failure is still passed on (#33).
- Fixed: the `UPDATE` in `store()` now also matches `claimed`, as documented (#33).
- CI: `release.yml` verifies that the tag points at validated master history.
- Mutation testing now counts code the tests execute without naming it in `#[Covers]`
  (`infection --with-uncovered`), with `PublicVisibility` off and default-parameter
  signature lines ignored; tests added for the `claimed` column flag reading (bool, int, string and other driver shapes) and for `claimedDeadline()` filtering by key. No `src/` changes.

## 3.1.0 — 2026-10-26

- `DbIdempotencyStorage` implements the `ClaimedDeadlineProvider` capability
  (rasuvaeff/yii3-idempotency#31, shipped in core 2.2.0):
  `claimedDeadline()` reads the `expires_at` column of an active claim
  (`claimed = 1`), letting the middleware add `Retry-After` with the remaining
  seconds to the in-flight 409. Requires `rasuvaeff/yii3-idempotency` ^2.2 —
  core 2.1 does not carry the interface.

## 3.0.0 — 2026-08-29

- **BREAKING.** Requires `rasuvaeff/yii3-idempotency` ^2.1: the storage now
  implements the `ClaimedFingerprintProvider` capability introduced there, and
  the core 1.x line does not carry the interface. Applications staying on
  core 1.x stay on 2.x of this package.
- `DbIdempotencyStorage::claimedFingerprint()` reads the `fingerprint` column
  of an active claim (`claimed = 1`), letting the middleware answer 422 instead
  of a retryable 409 when a key is reused with a different payload while the
  original request is still being processed
  (rasuvaeff/yii3-idempotency#21).

## 2.1.1 — 2026-08-22

- Allow `rasuvaeff/yii3-idempotency` 2.x: everything this package consumes
  (`IdempotencyStorage`, the key/record/response/fingerprint value objects) is
  unchanged in 2.0.0 — its breaking changes live in the middleware and scope
  resolvers, which this package does not touch. Widening the constraint lets an
  application install the scoped-keys core release next to this storage without
  a resolver conflict.

## 2.1.0 — 2026-08-22

### Fixed

- **Conditional deletes: the TTL boundary no longer allows a double execution.**
  `load()` used to delete a row it judged expired with an unconditional
  `DELETE ... WHERE key = :k`, which cannot tell that row from a fresh one a
  competitor created in between. Two concurrent retries could each delete the
  other's claim and both run the handler — the exact duplication this package
  exists to prevent. Expiration cleanup now also matches the `claimed` flag and
  an `expires_at <= now`; claim release matches only the exact `expires_at`
  this storage instance's own claim wrote — its ownership token, which a
  takeover necessarily replaces with a later one.
- **`store()` is fenced by the same ownership token.** The response used to be
  written with an unconditional upsert, so after a takeover the original
  handler's late store could overwrite the replacement claim — both responses
  delivered. The write is now a conditional `UPDATE` matching this instance's
  claim deadline; when that row is gone, the record is inserted only into an
  absent key, and losing the duplicate-key race to a competitor's newer claim
  leaves their row untouched.
- **The bundled migration no longer fails on MySQL.** `headers` and `body` were
  declared `text NOT NULL DEFAULT '…'`; MySQL rejects a literal DEFAULT on a
  TEXT column (error 1101), so `migrate:up` aborted having created nothing. The
  defaults are gone — every INSERT this package issues writes both columns
  explicitly, so nothing relied on them.
- **A binary response body no longer breaks `store()`.** A body that is not
  valid UTF-8 or holds a NUL byte (a PDF, a ZIP) is rejected by a PostgreSQL
  `text` column, and the failure landed after the handler's side effects were
  already committed — the client got a 500 and retried an operation that had in
  fact run. Such a body is now base64-encoded on write and decoded on read.

### Added

- `M260822000000AddBodyEncodingColumn`, **a required migration**: it adds the
  `body_encoding` column that every claim writes. Run `migrate:up` before
  deploying this version — see [UPGRADE.md](UPGRADE.md).
- `gcDivisor` constructor argument and param (default `1000`): roughly one
  successful claim in `gcDivisor` also runs `deleteExpired()`. Nothing else
  collected expired rows — an idempotency key is single-use, so the lazy cleanup
  in `load()` practically never fires for a given key and the table grew without
  bound unless the application wrote its own cron job. `gcDivisor: 0` keeps the
  old, purely manual behaviour.

## 2.0.2 — 2026-08-04

### Fixed

- Require `yiisoft/db-migration` ^2.1, which fixes `setSourceNamespaces()` matching a sibling namespace as a parent (upstream [yiisoft/db-migration#350](https://github.com/yiisoft/db-migration/pull/350)). Drop the manual `Injector::make()` migration workaround from both READMEs.

## 2.0.1 — 2026-08-01

- Docs: the documented `setSourceNamespaces()` migration registration does not
  find the bundled migration and never has — `yiisoft/db-migration` matches the
  PSR-4 map by string prefix and resolves into the core package, so
  `./yii migrate:up` exits 0 having created nothing. Both READMEs now say so and
  give a working `Injector`-based recipe until the upstream fix ships.

## 2.0.0 — 2026-07-25

**Breaking.** See [UPGRADE.md](UPGRADE.md) — an installation that already
applied the migration must rewrite one row in the `migration` table.

- The bundled migration moved to `Rasuvaeff\Yii3IdempotencyDb\Migration\M260611000000CreateIdempotencyKeysTable`
  (`src/Migration/`, PSR-4 autoloaded) from a global class in `migrations/`.
  Register it with `setSourceNamespaces()` instead of a `vendor/` path. Being
  autoloadable is what makes it safe to reference in DI at all: with the old
  global class, adding any container definition for it made
  `Yiisoft\Di\Container` fatal at build time in every request, because
  `new ReflectionClass()` ran before the migration runner had required the file.
- **The documented way to rename the table never worked.**
  `M...::class => ['__construct()' => ['table' => ...]]` is ignored:
  `yiisoft/db-migration` builds migrations through `Injector::make()`, which
  resolves arguments by name or type from the container and does not read
  definitions keyed by the migration's class — and a scalar `string $table` has
  no type to resolve. Users following the README silently got the default name.
- The table name is now a typed value object that `Injector` *can* resolve,
  built by `config/di.php` from params. One source of truth: the migration and
  `DbIdempotencyStorage` cannot disagree any more (in 1.x the runtime read params while the
  migration used its own default, so configuring params pointed the runtime at a
  table the migration had never created).
- New `table_prefix` param, prepended to `table` — a single place to keep
  package tables out of the way of an application's own.
- Index name is derived from the table name (`idx_<table>_expires_at`).
  Unchanged for the default table name; in PostgreSQL, where index names are
  unique per schema rather than per table, a hard-coded name collided between
  two installations sharing a schema.
- `DbIdempotencyStorage` validates the table name (through the same value
  object) — in 1.x it interpolated whatever string it was given straight into
  the query builder, with no identifier check at all.
- The row mapper's integer check is anchored with `\z` instead of `$`: PCRE's
  `$` also matches before a trailing newline.


## 1.0.1 — 2026-06-30

- Add `/benchmarks` and `/Makefile` to `.gitattributes` export-ignore.

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 1.0.1 — 2026-06-27

- Migrate test suite from PHPUnit to Testo. Internal change, no public API impact.

## 1.0.0 — 2026-06-12

- `DbIdempotencyStorage` — database-backed `IdempotencyStorage` for `rasuvaeff/yii3-idempotency`:
  atomic claim via `INSERT` (unique PK), in-flight claim deadline (`claimTtlSeconds`),
  stale-claim recovery, response replay, TTL expiration, `deleteExpired()` bulk cleanup.
- `RecordRowMapper` — strict row validation; invalid rows throw `InvalidRecordRowException`.
- Migration `M260611000000CreateIdempotencyKeysTable` for `yiisoft/db-migration`.
- Yii3 `config-plugin` wiring: binds `IdempotencyStorage` to `DbIdempotencyStorage`.
- All timestamps stored in UTC.

