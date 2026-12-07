# Upgrading

- **From 0.1.0 on**, a schema change comes as a new package migration (`*_upgrade_orrery_schema_to_v<N>.php`): run `php artisan migrate`, which runs it from the package's own directory. With `ORRERY_LOAD_MIGRATIONS=false`, first publish it with `php artisan vendor:publish --tag=orrery-migrations` and run it as you run the main migration. The SQLite sibling file upgrades itself. Until `migrate` runs, a feature of the newer schema answers `schema_outdated` and the rest keeps working.
- **A code rollback after `migrate`:** `/orrery/api/health` `schema` names both versions with the hint "deploy the release that matches the installed schema". A migration that is newer than the installed code refuses to run.
- `/orrery/api/health` `schema` and `orrery:install` show the installed and the expected version with the exact steps.
- **A schema dump** (`php artisan schema:dump`) keeps no row of the marker table `orrery_schema`. A `migrate` that loads the dump writes the marker, but only when it loads it on the connection of the package tables (your default connection, or `--database=<ORRERY_CONNECTION>`). If you load a dump in another way, run `php artisan orrery:install`: it writes the marker and keeps every table and row. When `ORRERY_CONNECTION` is another connection, a dump of your default connection holds no package table but records the package migration, so `/orrery/api/health` `schema` asks you to install: run `php artisan migrate:refresh --path=database/migrations/2026_09_23_000000_create_orrery_tables.php --realpath` once, which creates the package tables on that connection.

## Upgrading to schema version 11

- **Run `php artisan migrate` in the same deploy as `composer update`.** The release adds the migration `2026_12_06_000000_upgrade_orrery_schema_to_v11.php` (schema version 11). On MySQL and MariaDB it gives the column `orrery_signals.scope_value` a binary collation that compares byte for byte (`utf8mb4_0900_bin`, on MariaDB `utf8mb4_nopad_bin`), so a pause, continue or terminate of `database:Emails` no longer changes the signal of `database:emails`. The table holds one row per paused or terminated scope, so the change takes moments. Every row keeps its value. On Postgres and SQLite the migration only writes the schema version; the SQLite sibling file upgrades itself.
- **With `ORRERY_LOAD_MIGRATIONS=false`**, first run `php artisan vendor:publish --tag=orrery-migrations`: it adds the new migration to `database/migrations` and keeps your files. If you moved the main migration out of that path, the publish copies it back: delete that copy, move the new migration next to the main one (out of the tenants' path: on a database without the package tables it fails with "holds no Orrery tables"), and run it with `--path` on the database of `ORRERY_CONNECTION`, as you ran the main migration.
- **Until `migrate` runs**, the package keeps working with the old comparison, `/orrery/api/health` `schema` and `orrery:install` say "Run php artisan migrate." (with `ORRERY_LOAD_MIGRATIONS=false`: publish the migration and run it with `--path` on the database of `ORRERY_CONNECTION`), and `orrery:ping` and `GET /orrery/ping` fail with `schema: migrate_needed`, so an uptime monitor on the ping alerts.
- **The SQLite sibling file** (`<database>.orrery.sqlite`) needs no `migrate`: the new code writes schema version 11 into it when it first opens it. After that, a code rollback to 0.4.x is refused for that file until you deploy this release again or delete the file with its `-wal` and `-shm` files (its package data is then lost; the package rebuilds it).
- A MySQL server before 8.0.17 has no `utf8mb4_0900_bin` and gets `utf8mb4_bin`, which still ignores trailing spaces.

## From 0.1 to 0.2

- **Failure groups merge messages that differ only in an id.** The group key (`GroupKey` `v2`) replaces the variable parts of the first line (see [Known limits](known-limits.md)). The key is stored when a job fails and is never computed again, so the failures of 0.1 keep their old key: a group can show twice, once with the old failures and once with the new ones, until `trim.failed` removes the old rows. A bulk run that was started on an old group keeps its frozen selection.

**An install from a build before 0.1.0** takes this path once, because its schema cannot be told apart from the release's. **It drops every `orrery_*` table and its rows**: the job mirror, the history, the samples, the health events, the ledger with its audit rows, the fences, the bulk runs and the incidents. Only `jobs`, `failed_jobs` and `job_batches` keep their data. On MySQL and Postgres:

1. Run `php artisan vendor:publish --tag=orrery-migrations --force`: a copy published by an early build can hold an older schema.
2. Let the tick finish the open operations. Run `php artisan orrery:resolve --all` for those that wait for an operator, and `php artisan orrery:resolve <id>` for any other that stays open. The rollback refuses while an operation is open, and lists them.
3. Run exactly `php artisan migrate:refresh --path=database/migrations/2026_09_23_000000_create_orrery_tables.php --realpath`. Never a plain `migrate:rollback`, `--step` or `migrate:reset`: they roll back your application's migrations too. If it reports "Nothing to rollback", drop the remaining `orrery_*` tables, then run `php artisan migrate`.
4. Run `php artisan orrery:install --fence`, then `php artisan migrate`, then `php artisan orrery:install --indexes`.

On SQLite, stop the workers and delete every sibling file made by a build before 0.1.0, with its `-wal` and `-shm` files; the package rebuilds it. Delete it also when the package still opens it: it can lack a table of the release with the same schema version. The package refuses a sibling with a schema from before 0.1.0 or with package tables but no schema marker, and `/orrery/api/health` `schema` names the file and this step.

## Removing Orrery

In this order:

1. Stop the workers and the scheduler (a tick, a dashboard poll or a dispatch builds the SQLite sibling file again while the package is installed). Continue every paused queue (`php artisan orrery:continue` for each paused scope: Laravel keeps a queue pause until it is lifted), and finish or resolve the open operations (`php artisan orrery:resolve --all`). Both commands also run while Orrery is off (`ORRERY_ENABLED=false`). Remove `php artisan orrery:deployed` from your deploy script and the `orrery:tick` line from your schedule, if you added them: after the removal they fail.
2. Roll back the package migration:

   ```bash
   php artisan migrate:reset --path=vendor/justrau/laravel-orrery/database/migrations
   ```

   If you ran the package migration with `--path` on the database of `ORRERY_CONNECTION` (`ORRERY_LOAD_MIGRATIONS=false`, see [Installation](installation.md)), and that is not your default connection, add `--database=<that connection>`: without it the command reads the default connection's migrations table, rolls back nothing and still exits 0.

   Use `migrate:reset`, not `migrate:rollback`: with a later batch of your application, `migrate:rollback --path=…` drops nothing and still exits 0. On the SQLite sibling the rollback does nothing; step 6 deletes the file.
3. If you published the optional `jobs` index (`vendor:publish --tag=orrery-jobs-index`), roll it back and delete it: `php artisan migrate:reset --path=database/migrations/<date>_add_orrery_jobs_index.php`, where `<date>` is the time prefix of the published file (an index published before 0.1.0 has `2026_09_23_000100`). It calls package classes.
4. Delete the published package migrations: `database/migrations/2026_09_23_000000_create_orrery_tables.php` and every `database/migrations/*_upgrade_orrery_schema_to_v*.php`. They call package classes, so a kept copy breaks `migrate:fresh`, `RefreshDatabase` suites and the first `migrate` of a new environment. The fence migrations (`*_create_orrery_fences_on_<connection>.php`) use only Laravel classes and can stay. Their rollback drops nothing: to remove an `orrery_fences` table of another database, drop it by hand. On the default SQLite setup that table is in your application's own database file.
5. Remove `App\Providers\OrreryServiceProvider` from `bootstrap/providers.php` and delete `app/Providers/OrreryServiceProvider.php`: it extends a package class.
6. Delete `config/orrery.php`.
7. Run `composer remove justrau/laravel-orrery`.
8. Delete the files that the package wrote: the sibling file (`<database>.orrery.sqlite`) with its `-wal` and `-shm` files, the lock files next to it or to your SQLite file (`*.orrery.sqlite.create.lock`, `*.orrery-tick.lock`, `*.orrery-indexes.lock`), and `storage/framework/orrery-breaker-*`.
