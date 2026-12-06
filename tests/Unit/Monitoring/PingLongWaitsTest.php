<?php

declare(strict_types=1);

namespace Justrau\Orrery\Tests\Unit\Monitoring;

use Justrau\Orrery\Monitoring\PingLongWaits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The value of `orrery.ping.long_waits` (ORRERY_PING_LONG_WAITS): an on
 * word, an off word, or an unknown value, which keeps the check on.
 */
final class PingLongWaitsTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed}>
     */
    public static function offValues(): iterable
    {
        foreach (['false', 'off', 'no', '0', '', ' Off ', 'NO', 'False', "\toff\n", '   '] as $word) {
            yield var_export($word, true) => [$word];
        }

        yield 'null' => [null];
        yield 'bool false' => [false];
        yield 'int 0' => [0];
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function onValues(): iterable
    {
        foreach (['true', 'on', 'yes', '1', ' ON ', 'Yes', 'TRUE', "\ttrue\n"] as $word) {
            yield var_export($word, true) => [$word];
        }

        yield 'bool true' => [true];
        yield 'int 1' => [1];
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unknownValues(): iterable
    {
        foreach (['ture', 'flase', 'of', 'enabled', 'disabled', '2', '-1', 'o n'] as $word) {
            yield var_export($word, true) => [$word];
        }

        yield 'int 2' => [2];
        yield 'float 0.0' => [0.0];
        yield 'array' => [['off']];
    }

    /**
     * Rejects: an off word that turns the check on or is flagged as not understood.
     */
    #[DataProvider('offValues')]
    public function test_off_values_turn_the_check_off(mixed $value): void
    {
        self::assertSame(['on' => false, 'invalid' => false], PingLongWaits::read($value));
    }

    /**
     * Rejects: an on word (any case, with spaces around it) that leaves the check off or is flagged.
     */
    #[DataProvider('onValues')]
    public function test_on_values_turn_the_check_on(mixed $value): void
    {
        self::assertSame(['on' => true, 'invalid' => false], PingLongWaits::read($value));
    }

    /**
     * Rejects: an unknown value (a typo such as `ture` or `flase`) that turns the check off in silence, or that
     * keeps it on without the flag that names it.
     */
    #[DataProvider('unknownValues')]
    public function test_unknown_values_keep_the_check_on_and_are_flagged(mixed $value): void
    {
        self::assertSame(['on' => true, 'invalid' => true], PingLongWaits::read($value));
    }
}
