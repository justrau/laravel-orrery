<?php

namespace Justrau\Orrery\Monitoring;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Justrau\Orrery\Control\PauseCauses;
use Justrau\Orrery\Control\SignalState;
use Justrau\Orrery\Database\Schema\PackageSchema;
use Justrau\Orrery\Database\Schema\SchemaStatus;
use Justrau\Orrery\Maintenance\TickOutcome;
use Justrau\Orrery\Runtime\HealthEvents;
use Justrau\Orrery\Runtime\OffSwitch;
use Justrau\Orrery\Runtime\ProcessContext;
use Justrau\Orrery\Runtime\Watcher;
use Justrau\Orrery\Storage\Clock;
use Justrau\Orrery\Storage\PackageSession;

/**
 * The checks of the monitoring ping (`GET {path}/ping`, `orrery:ping`),
 * each one cheap: no count over a table.
 *
 * - `package_database`: one `select 1` on the mirror's session (with its
 *   connect timeout and statement timeout). A failure, a refused mirror or
 *   an open breaker is `unreachable`; then every other check is `unknown`,
 *   so a dead server costs one connect.
 * - `schema`: SchemaStatus::read(): the marker equals this release's
 *   version, else `migrate_needed` with both versions.
 * - `tick`: the last tick started and finished within `ping.tick_max_age`
 *   seconds (else `late`), with no failed phase and no phase skipped by
 *   the deadline on 3 ticks in a row (else `phases_failed`): tick().
 * - `observations`: no dropped observation of a worker in the last
 *   `ping.tick_max_age` seconds (observations()), else `dropped` with the
 *   sum (`at_least` when more windows match than one read takes).
 * - `long_waits`, only with `ping.long_waits` on (PingLongWaits::read():
 *   an unknown value keeps it on and logs one warning per process): no
 *   stored long-wait incident whose last alerting tick is that recent and
 *   whose quiet count is 0,
 *   unless a pause certainly holds its queue; else `over_limit` with the
 *   connection and queue names. It needs a tick in time and a complete
 *   measurement of the long-wait phase within `ping.tick_max_age`
 *   (LongWaitMeasured): else it is `unknown`.
 *
 * A check that cannot be read fails with `unknown`: unknown is never ok.
 * Every read runs inside the watcher, so a failure is an answer, never an
 * exception. The result holds no job value, no process identity and no
 * configuration value: only versions, ages, counts and queue names.
 *
 * @phpstan-type Check array<string, mixed>
 * @phpstan-type Result array{status: 'ok'|'fail'|'disabled', checks?: array<string, Check>, as_of?: float}
 */
final class Ping
{
    public const DEFAULT_TICK_MAX_AGE = 300;

    /** The most windows that one observations read sums; more give `at_least`. */
    public const MAX_WINDOWS = 100;

    public function __construct(private readonly Application $app) {}

    /**
     * @return Result
     */
    public function run(): array
    {
        $config = $this->app->make('config');

        if (! OffSwitch::enabled()) {
            return ['status' => 'disabled'];
        }

        $now = Clock::now();
        $maxAge = self::tickMaxAge($config);
        $sessions = $this->app->make(PackageSession::class);
        $watcher = Watcher::instance();
        $checks = [];

        $reachable = $sessions->mirrorRefusal() === null && SchemaStatus::siblingRefusal($sessions) === null
            && $watcher->attempt('ping:package_database', static fn (): mixed => $sessions->bounded($sessions->mirror(), static fn (): mixed => $sessions->mirror()->selectOne('select 1 as one')))->succeeded();
        $checks['package_database'] = $reachable ? ['ok' => true] : self::fail('unreachable');

        $checks['schema'] = $reachable ? self::schema($watcher, $sessions) : self::fail('unknown');
        $checks['tick'] = $reachable ? self::tick($watcher, $sessions, $now, $maxAge) : self::fail('unknown');
        $checks['observations'] = $reachable ? self::observations($watcher, $sessions, $now, $maxAge) : self::fail('unknown');

        $longWaits = $config->get('orrery.ping.long_waits');
        $this->app->make(PingLongWaits::class)->warnOnce($longWaits);

        if (PingLongWaits::read($longWaits)['on']) {
            $checks['long_waits'] = $reachable && $checks['tick']['ok'] === true ? $this->longWaits($watcher, $now, $maxAge) : self::fail('unknown');
        }

        $ok = array_filter($checks, static fn (array $check): bool => $check['ok'] !== true) === [];

        return ['status' => $ok ? 'ok' : 'fail', 'checks' => $checks, 'as_of' => $now];
    }

    public static function tickMaxAge(Repository $config): int
    {
        $value = $config->get('orrery.ping.tick_max_age');

        return is_numeric($value) && (int) $value >= 1 ? (int) $value : self::DEFAULT_TICK_MAX_AGE;
    }

    /**
     * @return Check
     */
    private static function schema(Watcher $watcher, PackageSession $sessions): array
    {
        $read = $watcher->attempt('ping:schema', static fn (): array => SchemaStatus::read($sessions));

        if (! $read->succeeded()) {
            return self::fail('unknown');
        }

        /** @var array{installed: int|null, expected: int, hint: string|null} $status */
        $status = $read->value();

        if ($status['hint'] === null && $status['installed'] === $status['expected']) {
            return ['ok' => true, 'version' => $status['installed']];
        }

        return self::fail('migrate_needed') + ['installed' => $status['installed'], 'expected' => PackageSchema::currentVersion()];
    }

    /**
     * The tick: its last start (observer_tick_at) within $maxAge, else
     * `late`; the outcome of the last finished tick (TickOutcome) finished
     * within $maxAge, else `late` (a tick that never finishes); and no
     * failed phase in that outcome, and no phase that the deadline skipped
     * on TickOutcome::SKIP_STREAK ticks in a row, else `phases_failed` with
     * their names. A value that cannot be read, or no outcome yet, is
     * `unknown`.
     *
     * @return Check
     */
    private static function tick(Watcher $watcher, PackageSession $sessions, float $now, int $maxAge): array
    {
        $read = $watcher->attempt('ping:tick', static fn (): array => $sessions->mirror()->table('orrery_settings')
            ->whereIn('key', ['observer_tick_at', TickOutcome::KEY])->pluck('value', 'key')->all());

        if (! $read->succeeded()) {
            return self::fail('unknown');
        }

        /** @var array<string, mixed> $values */
        $values = $read->value();
        $started = $values['observer_tick_at'] ?? null;

        if ($started === null) {
            return self::fail('late') + ['age' => null];
        }

        if (! is_numeric($started)) {
            return self::fail('unknown');
        }

        $age = (int) round($now - Clock::stored($started));

        if ($age > $maxAge) {
            return self::fail('late') + ['age' => $age];
        }

        $outcome = is_string($values[TickOutcome::KEY] ?? null) ? TickOutcome::decode($values[TickOutcome::KEY]) : null;

        if ($outcome === null) {
            return self::fail('unknown');
        }

        $finishedAge = (int) round($now - $outcome['finished_at']);

        if ($finishedAge > $maxAge) {
            return self::fail('late') + ['age' => $age, 'finished_age' => $finishedAge];
        }

        $skipped = array_keys(array_filter($outcome['skip_streaks'], static fn (int $count): bool => $count >= TickOutcome::SKIP_STREAK));
        $phases = array_values(array_unique([...$outcome['failed'], ...$skipped]));

        return $phases === [] ? ['ok' => true, 'age' => $age] : self::fail('phases_failed') + ['phases' => $phases];
    }

    /**
     * The dropped observations of worker processes in the last $maxAge
     * seconds: the windows of context `worker` (every watched operation of a
     * worker is an observation, a heartbeat or a signal read) that ended in
     * that time, or that are open and started or had their last error in it.
     * An open window whose start and last error are both older belongs to a
     * worker that was killed (the retention phase deletes it later): it does
     * not count. Web, command and tick windows also count failed dashboard
     * reads and skipped tick phases, so they do not count either.
     *
     * The read scans orrery_health_events: only `started_at` has an index,
     * and a window that started before the range can still count (it ended,
     * or had its last error, in it), so no index range finds every match.
     * Health retention bounds the table (closed windows for
     * `health.retention_days`), and a window exists only while something
     * degraded.
     *
     * @return Check
     */
    private static function observations(Watcher $watcher, PackageSession $sessions, float $now, int $maxAge): array
    {
        $from = Clock::toDecimal($now - $maxAge);
        $read = $watcher->attempt('ping:observations', static fn (): array => $sessions->mirror()->table(HealthEvents::TABLE)
            ->where('context', ProcessContext::WORKER)
            ->where('dropped', '>', 0)
            ->where(static function ($query) use ($from): void {
                $query->where('ended_at', '>=', $from)->orWhere(static function ($open) use ($from): void {
                    $open->whereNull('ended_at')->where(static function ($recent) use ($from): void {
                        $recent->where('started_at', '>=', $from)->orWhere('last_error_at', '>=', $from);
                    });
                });
            })
            ->limit(self::MAX_WINDOWS + 1)
            ->pluck('dropped')
            ->all());

        if (! $read->succeeded()) {
            return self::fail('unknown');
        }

        /** @var list<int|string> $dropped */
        $dropped = $read->value();
        $truncated = count($dropped) > self::MAX_WINDOWS;
        $sum = array_sum(array_map('intval', array_slice($dropped, 0, self::MAX_WINDOWS)));

        return $sum === 0 ? ['ok' => true, 'dropped' => 0] : self::fail('dropped') + ['dropped' => $sum, 'at_least' => $truncated];
    }

    /**
     * @return Check
     */
    private function longWaits(Watcher $watcher, float $now, int $maxAge): array
    {
        $read = $watcher->attempt('ping:long_waits', function () use ($now, $maxAge): ?array {
            // The incidents are current only after a complete measurement in time: an unknown row never
            // refreshes an incident, so after a failed measurement it would read as recovered.
            $measured = $this->app->make(LongWaitMeasured::class)->read();

            if ($measured === null || ! $measured['complete'] || $measured['complete_at'] === null || $now - $measured['complete_at'] > $maxAge) {
                return null;
            }

            $over = [];

            foreach ($this->app->make(LongWaitIncidents::class)->all() as [, $record]) {
                if ($record['quiet'] === 0 && $now - $record['last_seen'] <= $maxAge) {
                    $over[] = [$record['connection'], $record['queue']];
                }
            }

            if ($over === []) {
                return ['over' => [], 'unknown' => false, 'unmeasured' => $measured['unmeasured']];
            }

            $signals = $this->app->make(SignalState::class)->pauseRows();
            $native = $this->app->make(NativePause::class)->read($over);
            $failing = [];
            $unknown = false;

            foreach ($over as [$connection, $queue]) {
                $causes = PauseCauses::of($signals, $native[NativePause::key($connection, $queue)], $connection, $queue);
                $certain = array_filter($causes['pauses'], static fn (array $cause): bool => $cause['possible'] !== true);

                if ($certain !== []) {
                    continue;
                }

                if ($causes['pauses'] !== [] || $causes['paused_unknown']) {
                    $unknown = true;

                    continue;
                }

                $failing[] = ['connection' => $connection, 'queue' => $queue];
            }

            return ['over' => $failing, 'unknown' => $unknown, 'unmeasured' => $measured['unmeasured']];
        });

        if (! $read->succeeded()) {
            return self::fail('unknown');
        }

        /** @var array{over: list<array{connection: string, queue: string}>, unknown: bool, unmeasured: list<array{connection: string, queue: string}>}|null $result */
        $result = $read->value();

        if ($result === null) {
            return self::fail('unknown');
        }

        if ($result['over'] !== []) {
            return self::fail('over_limit') + ['queues' => $result['over']];
        }

        if ($result['unmeasured'] !== []) {
            // Unknown by design (D18: a host SQLite file without automatic reads): never ok.
            return self::fail('unknown') + ['unmeasured' => $result['unmeasured']];
        }

        return $result['unknown'] ? self::fail('unknown') : ['ok' => true];
    }

    /**
     * @return array{ok: false, reason: string}
     */
    private static function fail(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason];
    }
}
