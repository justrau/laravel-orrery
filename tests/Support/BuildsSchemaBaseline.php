<?php

declare(strict_types=1);

namespace Justrau\Orrery\Tests\Support;

use Illuminate\Database\Connection;
use Justrau\Orrery\Database\Schema\PackageSchema;

/**
 * The frozen schema of PackageSchema::BASELINE, built from the fixtures in
 * tests/Fixtures/schema-baseline/ (SchemaBaselineTest, SignalScopeUpgradeTest).
 * A test that uses it runs DDL, so it carries #[FreshSchema].
 */
trait BuildsSchemaBaseline
{
    /** The placeholder of the table prefix in the fixtures. */
    private const PREFIX = '{prefix}';

    /** The engine that the fixture of a driver was captured on. */
    private const ENGINES = ['sqlite' => 'sqlite', 'mysql' => 'mysql', 'pgsql' => 'pgsql', 'mariadb' => 'mariadb'];

    /**
     * Replaces every package table with the baseline of the connection's engine.
     */
    private function buildBaseline(Connection $mirror): void
    {
        PackageSchema::drop($mirror->getSchemaBuilder());
        self::assertSame([], array_values(array_filter(PackageSchema::TABLES, static fn (string $table): bool => $mirror->getSchemaBuilder()->hasTable($table))));

        foreach (self::statements($this->fixture($mirror), $mirror->getTablePrefix()) as $statement) {
            $mirror->statement($statement);
        }
    }

    /**
     * The fixture text of the connection's engine.
     */
    private function fixture(Connection $mirror): string
    {
        $path = $this->fixturePath($mirror);
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    private function fixturePath(Connection $mirror): string
    {
        $driver = $mirror->getDriverName();
        self::assertArrayHasKey($driver, self::ENGINES, "No baseline fixture for the driver {$driver}.");

        return dirname(__DIR__).'/Fixtures/schema-baseline/'.self::ENGINES[$driver].'.sql';
    }

    /**
     * The statements of a fixture with the prefix in place of the placeholder.
     *
     * @return list<string>
     */
    private static function statements(string $fixture, string $prefix): array
    {
        $statements = [];

        foreach (explode("\n", $fixture) as $line) {
            if ($line === '' || str_starts_with($line, '--')) {
                continue;
            }

            self::assertStringEndsWith(';', $line);
            $statements[] = str_replace(self::PREFIX, $prefix, substr($line, 0, -1));
        }

        self::assertNotSame([], $statements);

        return $statements;
    }
}
