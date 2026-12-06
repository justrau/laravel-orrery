<?php

declare(strict_types=1);

namespace Justrau\Orrery\Tests\Feature\Schema;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Justrau\Orrery\Control\SignalState;
use Justrau\Orrery\Database\Schema\PackageSchema;
use Justrau\Orrery\Database\Schema\SchemaStatus;
use Justrau\Orrery\Storage\PackageSession;
use Justrau\Orrery\Tests\Support\BuildsSchemaBaseline;
use Justrau\Orrery\Tests\Support\FreshSchema;
use Justrau\Orrery\Tests\TestCase;

/**
 * Schema step 11 on a mirror of the baseline (version 10) with signal rows:
 * orrery_signals.scope_value gets the byte-exact collation on MySQL and
 * MariaDB, every row keeps its exact value, a case variant can be stored
 * beside a row afterwards, and a second run changes nothing. Postgres and
 * SQLite (also the sibling file, which runs every step itself) compare bytes
 * already: there the step changes nothing. Before `migrate` the package keeps
 * working on version 10, and the schema status asks for `migrate`.
 *
 * It runs DDL, so it has its own schema (#[FreshSchema]).
 */
#[FreshSchema]
final class SignalScopeUpgradeTest extends TestCase
{
    use BuildsSchemaBaseline;

    /**
     * Rejects: a step that loses or changes a row (its scope value, its time
     * or its actor), a step that leaves the case-insensitive collation (the
     * case variants then overwrite the old rows), a step that MariaDB gets with
     * MySQL's collation, a step that alters the column again when it is
     * byte-exact already, a step that is not a no-op on Postgres and SQLite, and
     * a version 10 mirror on which a pause, terminate or worker read fails.
     * Still passes: a step that changes another column's collation as well
     * (SchemaBaselineTest compares the whole schema with a fresh create()).
     */
    public function test_the_step_keeps_every_signal_row_and_makes_the_scope_byte_exact(): void
    {
        $mirror = $this->mirror();
        $sibling = $this->app->make(PackageSession::class)->mirrorIsSibling();
        $this->buildBaseline($mirror);
        self::assertSame(PackageSchema::BASELINE, PackageSchema::installedVersion($mirror));

        if (! $sibling) {
            self::assertSame(
                ['installed' => PackageSchema::BASELINE, 'expected' => 11, 'hint' => PackageSchema::MIGRATE_HINT],
                SchemaStatus::read($this->app->make(PackageSession::class)),
            );
        }

        // Version 10 keeps working until `migrate`: the writes and the worker reads.
        $signals = new SignalState;
        $signals->terminate('queue', 'database:emails', issuedBy: 'cli');
        $signals->pause('queue', 'database:Reports', 'ops@example.test');
        $signals->pause('global', '');
        $signals->terminate('connection', 'database');
        SignalState::flushCache();
        self::assertTrue($signals->connectionPaused('database'));
        self::assertNotNull($signals->terminateIssuedAfter('database', 'emails', 0.0));

        $before = $this->rows($mirror);
        self::assertSame([
            ['pause', 'global', ''],
            ['pause', 'queue', 'database:Reports'],
            ['terminate', 'connection', 'database'],
            ['terminate', 'queue', 'database:emails'],
        ], array_map(static fn (array $row): array => array_slice($row, 0, 3), $before));

        PackageSchema::upgradeTo(PackageSchema::configuredConnection(), 11);

        self::assertSame(11, PackageSchema::installedVersion($mirror));
        self::assertSame($before, $this->rows($mirror), 'The step changed a signal row.');
        self::assertSame(PackageSchema::byteExactCollation($mirror), $this->scopeCollation($mirror), 'scope_value has the byte-exact collation of the engine.');

        // A case variant is now a scope of its own.
        $signals->terminate('queue', 'database:Emails');
        $signals->pause('queue', 'database:reports');
        $after = $this->rows($mirror);
        self::assertCount(6, $after);
        self::assertSame($before, array_values(array_filter($after, static fn (array $row): bool => ! in_array($row[2], ['database:Emails', 'database:reports'], true))), 'A case variant changed the row of the other case.');

        // A second run changes nothing: the step runs no DDL, and a rerun of the migration from
        // version 10 (an interrupted MySQL upgrade) keeps every row.
        $mirror->enableQueryLog();
        $mirror->flushQueryLog();
        PackageSchema::upgrades()[11]($mirror->getSchemaBuilder());
        $ddl = array_filter(array_column($mirror->getQueryLog(), 'query'), static fn (string $sql): bool => preg_match('/^\s*(alter|create|drop)\b/i', $sql) === 1);
        $mirror->disableQueryLog();
        self::assertSame([], array_values($ddl), 'The step altered a column that is byte-exact already.');

        $mirror->table(PackageSchema::MARKER)->update(['version' => PackageSchema::BASELINE]);
        PackageSchema::upgradeTo(PackageSchema::configuredConnection(), 11);
        PackageSchema::upgradeTo(PackageSchema::configuredConnection(), 11);
        self::assertSame(11, PackageSchema::installedVersion($mirror));
        self::assertSame($after, $this->rows($mirror));
        self::assertSame(PackageSchema::byteExactCollation($mirror), $this->scopeCollation($mirror));
    }

    /**
     * Rejects: an upgrade migration that `php artisan migrate` does not find or run (a wrong
     * file name, a connection other than the mirror's, an up() that does not call upgradeTo()),
     * and a migration run that leaves the marker at 10 or the case-insensitive collation.
     * Still passes: a migration that the package's provider would not load without `--path`
     * (MigrationLoadingTest covers the loading).
     */
    public function test_php_artisan_migrate_runs_the_upgrade_migration_from_the_baseline(): void
    {
        $mirror = $this->mirror();
        $name = $this->testEnvironment()->mirrorConnectionName();
        $migrations = $this->app['db']->connection($name)->table('migrations');
        $v11 = '2026_12_06_000000_upgrade_orrery_schema_to_v11';
        $batch = (int) (clone $migrations)->where('migration', '2026_09_23_000000_create_orrery_tables')->value('batch');
        self::assertGreaterThan(0, $batch, 'The harness recorded the main migration.');

        // A deploy of this release on a mirror of the baseline: the main migration is recorded, the upgrade is not.
        $this->buildBaseline($mirror);
        (clone $migrations)->where('migration', $v11)->delete();
        self::assertSame(PackageSchema::BASELINE, PackageSchema::installedVersion($mirror));

        $status = Artisan::call('migrate', ['--database' => $name, '--path' => (string) realpath(dirname(__DIR__, 3).'/database/migrations'), '--realpath' => true, '--force' => true]);
        $output = Artisan::output();
        // The harness's rollback after the test undoes one batch: keep the upgrade in the main migration's batch.
        (clone $migrations)->where('migration', $v11)->update(['batch' => $batch]);

        self::assertSame(0, $status, $output);
        self::assertStringContainsString($v11, $output, 'migrate ran the upgrade migration.');
        self::assertSame(1, (clone $migrations)->where('migration', $v11)->count());
        self::assertSame(11, PackageSchema::installedVersion($mirror));
        self::assertSame(PackageSchema::byteExactCollation($mirror), $this->scopeCollation($mirror), 'scope_value has the byte-exact collation of the engine.');
    }

    /**
     * The signal rows as (signal, scope, scope_value, issued_at, expires_at, issued_by), sorted
     * byte for byte.
     *
     * @return list<list<string|null>>
     */
    private function rows(Connection $mirror): array
    {
        $rows = array_map(static fn (object $row): array => [
            (string) $row->signal,
            (string) $row->scope,
            (string) $row->scope_value,
            (string) $row->issued_at,
            $row->expires_at === null ? null : (string) $row->expires_at,
            $row->issued_by === null ? null : (string) $row->issued_by,
        ], $mirror->table('orrery_signals')->get()->all());
        usort($rows, static fn (array $a, array $b): int => strcmp(implode("\0", array_map('strval', $a)), implode("\0", array_map('strval', $b))));

        return $rows;
    }

    /** The collation of orrery_signals.scope_value on MySQL and MariaDB, else null. */
    private function scopeCollation(Connection $mirror): ?string
    {
        if (! in_array($mirror->getDriverName(), ['mysql', 'mariadb'], true)) {
            return null;
        }

        foreach ($mirror->getSchemaBuilder()->getColumns('orrery_signals') as $column) {
            if ($column['name'] === 'scope_value') {
                return $column['collation'];
            }
        }

        self::fail('orrery_signals.scope_value is missing.');
    }
}
