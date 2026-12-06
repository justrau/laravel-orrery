<?php

namespace Justrau\Orrery\Monitoring;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The value of `orrery.ping.long_waits` (ORRERY_PING_LONG_WAITS), read by
 * the ping (route and `orrery:ping`) and by /api/health.
 *
 * read() is the one rule: `true`, `on`, `yes`, `1` (case-insensitive,
 * trimmed), bool true and int 1 are on; `false`, `off`, `no`, `0`, an empty
 * or blank string, null, bool false and int 0 are off. Any other value is
 * not understood: the check stays on (a typo such as `ture` or `flase` must
 * not turn the monitoring off in silence) and `invalid` is true.
 *
 * The instance is process state (a singleton): warnOnce() logs one warning
 * per process for a value that is not understood. The ping calls it, never
 * /api/health, which the dashboard polls. The warning names the variable and
 * the accepted words, never the value.
 */
final class PingLongWaits
{
    private const ON = ['true', 'on', 'yes', '1'];

    private const OFF = ['false', 'off', 'no', '0', ''];

    private bool $warned = false;

    /**
     * @return array{on: bool, invalid: bool}
     */
    public static function read(mixed $value): array
    {
        if ($value === null || $value === false || $value === 0) {
            return ['on' => false, 'invalid' => false];
        }

        if ($value === true || $value === 1) {
            return ['on' => true, 'invalid' => false];
        }

        if (is_string($value)) {
            $word = strtolower(trim($value));

            if (in_array($word, self::OFF, true)) {
                return ['on' => false, 'invalid' => false];
            }

            if (in_array($word, self::ON, true)) {
                return ['on' => true, 'invalid' => false];
            }
        }

        return ['on' => true, 'invalid' => true];
    }

    /**
     * Logs one warning per process when $value is not understood. It never
     * throws, and a failed log is not tried again.
     */
    public function warnOnce(mixed $value): void
    {
        if ($this->warned || ! self::read($value)['invalid']) {
            return;
        }

        $this->warned = true;

        try {
            Log::warning('Orrery did not understand the value of ORRERY_PING_LONG_WAITS (orrery.ping.long_waits), so the long_waits check of the ping stays on. Set it to true, on, yes or 1 (on), or to false, off, no, 0 or empty (off).');
        } catch (Throwable) {
            // A logger that fails must not reach the ping.
        }
    }
}
