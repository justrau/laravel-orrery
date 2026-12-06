<?php

declare(strict_types=1);

namespace Justrau\Orrery\Tests\Feature\Control;

use Justrau\Orrery\Control\SignalState;
use Justrau\Orrery\Tests\TestCase;

/**
 * The scope value of a signal compares byte for byte on every engine, as
 * the workers compare it (`===`): a pause, continue or terminate of one
 * scope never writes or deletes the row of a scope that differs only by
 * case or by trailing spaces. On MySQL and MariaDB this needs the byte-exact
 * collation of orrery_signals.scope_value (schema version 11); before it, the
 * case-insensitive PAD SPACE unique key matched the other scope's row.
 */
final class SignalScopeExactTest extends TestCase
{
    /**
     * Rejects: a terminate of `database:Emails` that refreshes the
     * `database:emails` row (the `Emails` workers never stop, and the `emails`
     * row gets the new time), a terminate that the workers of the other case
     * see, and a terminate that drops the trailing-space variant.
     * Still passes: a column that folds accents only (no accent variant here).
     */
    public function test_a_terminate_of_a_case_variant_writes_its_own_row(): void
    {
        $signals = new SignalState;
        $signals->terminate('queue', 'database:emails');
        $first = $this->issuedAt('terminate', 'database:emails');

        $signals->terminate('queue', 'database:Emails');
        $signals->terminate('queue', 'database:emails ');

        self::assertSame([
            ['terminate', 'queue', 'database:Emails'],
            ['terminate', 'queue', 'database:emails'],
            ['terminate', 'queue', 'database:emails '],
        ], $this->rows(), 'Each scope keeps its own terminate row.');
        self::assertSame($first, $this->issuedAt('terminate', 'database:emails'), 'The terminate of another scope refreshed the database:emails row.');

        SignalState::flushCache();
        self::assertNotNull($signals->terminateIssuedAfter('database', 'Emails', 0.0), 'The Emails workers do not see their terminate.');
        self::assertNotNull($signals->terminateIssuedAfter('database', 'emails', 0.0));

        // A terminate of only one case reaches only its own workers.
        $this->mirror()->table('orrery_signals')->delete();
        $signals->terminate('queue', 'database:Emails');
        SignalState::flushCache();
        self::assertNotNull($signals->terminateIssuedAfter('database', 'Emails', 0.0));
        self::assertNull($signals->terminateIssuedAfter('database', 'emails', 0.0), 'The terminate of Emails stopped the emails workers.');
    }

    /**
     * Rejects: a pause of `Reports` that writes onto the `reports` row, and a
     * continue of `Reports` (or of the queue `database:Emails`) that deletes
     * the pause of the other case.
     * Still passes: a continue that deletes a broader pause (the scopes are an
     * OR; PauseTest covers it).
     */
    public function test_a_pause_and_continue_of_a_case_variant_touch_only_their_own_row(): void
    {
        $signals = new SignalState;
        $signals->pause('connection', 'reports');
        $signals->pause('connection', 'Reports');
        $signals->pause('queue', 'database:emails');
        $signals->pause('queue', 'database:Emails');

        self::assertSame([
            ['pause', 'connection', 'Reports'],
            ['pause', 'connection', 'reports'],
            ['pause', 'queue', 'database:Emails'],
            ['pause', 'queue', 'database:emails'],
        ], $this->rows(), 'Each scope keeps its own pause row.');

        $signals->continue('connection', 'Reports');
        $signals->continue('queue', 'database:Emails');

        self::assertSame([
            ['pause', 'connection', 'reports'],
            ['pause', 'queue', 'database:emails'],
        ], $this->rows(), 'A continue deleted the pause of the other case.');

        SignalState::flushCache();
        self::assertTrue($signals->connectionPaused('reports'), 'The reports workers no longer see their pause.');
        self::assertFalse($signals->connectionPaused('Reports'));
    }

    /**
     * The signal rows as (signal, scope, scope_value), sorted byte for byte.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function rows(): array
    {
        $rows = array_map(
            static fn (object $row): array => [(string) $row->signal, (string) $row->scope, (string) $row->scope_value],
            $this->mirror()->table('orrery_signals')->get(['signal', 'scope', 'scope_value'])->all(),
        );
        usort($rows, static fn (array $a, array $b): int => strcmp(implode("\0", $a), implode("\0", $b)));

        return $rows;
    }

    private function issuedAt(string $signal, string $scopeValue): string
    {
        $rows = $this->mirror()->table('orrery_signals')->where('signal', $signal)->get(['scope_value', 'issued_at'])->all();
        $match = array_values(array_filter($rows, static fn (object $row): bool => (string) $row->scope_value === $scopeValue));
        self::assertCount(1, $match, "One {$signal} row of {$scopeValue}.");

        return (string) $match[0]->issued_at;
    }
}
