<?php

namespace Justrau\Orrery\Monitoring\Phases;

use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Justrau\Orrery\Events\LongWaitDetected;
use Justrau\Orrery\Events\LongWaitRecovered;
use Justrau\Orrery\Listeners\SendRecoveredNotification;
use Justrau\Orrery\Maintenance\RunsPastDeadline;
use Justrau\Orrery\Maintenance\TickBudget;
use Justrau\Orrery\Monitoring\FailureSpikes;
use Justrau\Orrery\Monitoring\LongWaitIncidents;
use Justrau\Orrery\Monitoring\LongWaitMeasured;
use Justrau\Orrery\Monitoring\MeasurementIncomplete;
use Justrau\Orrery\Monitoring\TickMeasurement;
use Justrau\Orrery\Monitoring\WaitTime;
use Justrau\Orrery\Runtime\Watcher;
use Justrau\Orrery\Storage\Clock;
use Justrau\Orrery\Storage\HostFiles;
use Justrau\Orrery\Storage\PackageSession;

/**
 * The long-wait check of tick. It dispatches LongWaitDetected
 * for each queue whose oldest executable age or estimated time to clear
 * reaches its threshold (WaitTime::alerts()). The event's seconds are the
 * larger of the two. Each dispatch runs inside its own watched operation
 * (DISPATCH_OPERATION), so an application listener that throws ends only
 * its own alert; SendNotification sends each channel inside its own
 * watched operation too, so a notification error never stops tick.
 *
 * The rows come from the run-scoped measurement (TickMeasurement),
 * which the queue-sample phase of the same run shares.
 *
 * It is the last phase of the tick: the sends of the notification (mail,
 * Slack, SMS) run inside it, and a channel that does not answer holds the
 * phase for its client's timeout. So a slow channel can delay only this
 * phase. It runs also after the tick's deadline, with SHARE_SECONDS of its
 * own (RunsPastDeadline): a slow tick never ends the alerts.
 *
 * While it dispatches, its budget is the container instance BUDGET, so
 * SendNotification sends no channel after the budget ended.
 *
 * The incident record (LongWaitIncidents): before the dispatches, the
 * phase applies the rows to the stored incidents (watched,
 * LongWaitIncidents::OPERATION; when that fails, the alerts still go out
 * and no incident changes). After the start alerts, each incident that
 * ended is deleted, guarded, and LongWaitRecovered is dispatched for it
 * once (watched, RECOVERED_OPERATION), with the duration last_seen −
 * started_at. Before them, the pending recoveries are sent again
 * (SendRecoveredNotification::retry()). An incident left when the budget
 * ran out ends on a later tick. Then the failure-spike check
 * (FailureSpikes, watched, SPIKE_OPERATION) runs in the same share.
 *
 * Unknown rows never alert (WaitTime::undecided(): an unknown backlog, or
 * a known backlog whose estimated wait is unknown while its oldest age is
 * below the threshold). After the readable rows, the
 * phase throws MeasurementIncomplete with the connections of the unknown
 * rows, so the tick records the phase as failed; also when the budget ran
 * out before every alert was sent, so the unknown targets are still named.
 */
final class LongWaitPhase implements RunsPastDeadline
{
    /** The watched operation of one dispatch of LongWaitDetected. */
    public const DISPATCH_OPERATION = 'long_wait:dispatch';

    /** The write of the measurement state (Monitoring\LongWaitMeasured). */
    public const MEASURED_OPERATION = 'long_wait:measured';

    /** The watched operation of one dispatch of LongWaitRecovered. */
    public const RECOVERED_OPERATION = 'long_wait:recovered';

    /** The watched operation of the failure-spike check. */
    public const SPIKE_OPERATION = 'long_wait:failure_spike';

    /**
     * The container key of the phase's budget while it dispatches: the
     * listener SendNotification checks it before each send.
     */
    public const BUDGET = 'orrery.long_wait.budget';

    /** The least seconds of the phase, also after the tick's deadline. */
    public const SHARE_SECONDS = 10.0;

    public function __construct(
        private readonly TickMeasurement $measurement,
        private readonly Dispatcher $events,
        private readonly LongWaitIncidents $incidents,
        private readonly FailureSpikes $spikes,
    ) {}

    public function name(): string
    {
        return 'long_wait';
    }

    public function priority(): int
    {
        // Last, after stuck_notifications: a send that hangs (the event's listeners run here) delays no other phase.
        return 960;
    }

    public function shareSeconds(): float
    {
        return self::SHARE_SECONDS;
    }

    public function run(TickBudget $budget): void
    {
        $rows = $this->measurement->forRun($budget)['rows'];
        $unknown = [];
        $unmeasured = [];
        $container = Container::getInstance();
        $sessions = $container->make(PackageSession::class);
        $files = $container->make(HostFiles::class);

        foreach ($rows as $row) {
            // An unknown backlog, or a known backlog whose wait is unknown below the threshold.
            if (! WaitTime::undecided($row)) {
                continue;
            }

            // D18: a queue on an application SQLite file without automatic
            // reads is unknown by design, not an incomplete measurement.
            if ($files->allowsReads($sessions->databaseConnectionFor($row['connection']))) {
                $unknown[$row['connection']] = true;
            } else {
                $unmeasured[] = ['connection' => $row['connection'], 'queue' => $row['queue']];
            }
        }

        $now = Clock::now();
        $advanced = Watcher::instance()->attempt(LongWaitIncidents::OPERATION, fn (): array => $this->incidents->advance($rows, $now));
        /** @var list<array{key: string, stored: string, record: array{connection: string, queue: string, started_at: float, channels: list<string>, quiet: int, quiet_minute: ?int, last_seen: float}}> $ended */
        $ended = $advanced->succeeded() ? $advanced->value() : [];
        // Before a MeasurementIncomplete can end the run: the ping reads whether the incidents are current.
        // Complete only when every readable queue was measured and the incidents were updated.
        $complete = $advanced->succeeded() && $unknown === [];
        Watcher::instance()->run(self::MEASURED_OPERATION, static fn () => $container->make(LongWaitMeasured::class)->record($complete, $now, $unmeasured));
        $container->instance(self::BUDGET, $budget);

        try {
            foreach (WaitTime::alerting($rows) as $row) {
                if ($budget->exhausted()) {
                    break;
                }

                $seconds = max($row['wait'] ?? 0, (int) floor($row['oldest_age'] ?? 0.0));
                // Watched: an application listener that throws ends only its own alert.
                Watcher::instance()->attempt(self::DISPATCH_OPERATION, fn () => $this->events->dispatch(new LongWaitDetected($row['connection'], $row['queue'], $seconds)));
            }

            // The recoveries that some channels did not get yet, before the new ones.
            if (! $budget->exhausted()) {
                Watcher::instance()->attempt(self::RECOVERED_OPERATION, static fn () => Container::getInstance()->make(SendRecoveredNotification::class)->retry($now));
            }

            foreach ($ended as $incident) {
                if ($budget->exhausted()) {
                    break;
                }

                $record = $incident['record'];

                // The guarded delete first: a recovery is dispatched once, by the run that deleted the incident.
                if (Watcher::instance()->run(LongWaitIncidents::OPERATION, fn (): bool => $this->incidents->close($incident['key'], $incident['stored']), false) !== true) {
                    continue;
                }

                $event = new LongWaitRecovered($record['connection'], $record['queue'], max(0, (int) floor($record['last_seen'] - $record['started_at'])), $record['started_at'], $record['channels']);
                Watcher::instance()->attempt(self::RECOVERED_OPERATION, fn () => $this->events->dispatch($event));
            }

            if (! $budget->exhausted()) {
                Watcher::instance()->attempt(self::SPIKE_OPERATION, fn () => $this->spikes->run($now));
            }
        } finally {
            $container->forgetInstance(self::BUDGET);
        }

        if ($unknown !== []) {
            $targets = array_keys($unknown);
            sort($targets);

            throw new MeasurementIncomplete($targets);
        }
    }
}
