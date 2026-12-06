<?php

declare(strict_types=1);

namespace Justrau\Orrery\Tests\Feature\Control;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Worker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Justrau\Orrery\Control\SignalState;
use Justrau\Orrery\Control\StopLatch;
use Justrau\Orrery\Control\WorkerControl;
use Justrau\Orrery\Database\Models\Signal;
use Justrau\Orrery\DatabaseQueue;
use Justrau\Orrery\Runtime\ProcessContext;
use Justrau\Orrery\Storage\Clock;
use Justrau\Orrery\Storage\DatabaseClock;
use Justrau\Orrery\Storage\PackageSession;
use Justrau\Orrery\Tests\Feature\Jobs\BasicJob;
use Justrau\Orrery\Tests\Feature\Workers\WorkerFixtures;
use Justrau\Orrery\Tests\Support\Barrier;
use Justrau\Orrery\Tests\Support\TestClock;
use Justrau\Orrery\Tests\Support\TestEnvironment;
use Justrau\Orrery\Tests\Support\WorkerProcess;
use Justrau\Orrery\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Terminate: the newest applicable, unexpired signal decides,
 * the stop latch stops every queue of the process, and posix_kill is only
 * the fallback without a bound Worker. The first test is the rewrite of the
 * probe ControlPlaneProbeTest.
 */
#[Group('process')]
final class TerminateTest extends TestCase
{
    use WorkerFixtures;

    /**
     * Rejects: specificity applied before freshness.
     */
    public function test_newer_global_terminate_beats_an_older_queue_terminate(): void
    {
        $workerStartedAt = Clock::now();

        // 10 minutes ago the operator terminated the "emails" workers; the
        // supervisor restarted them, so this worker started after that signal.
        $this->signal('queue', 'database:emails', $workerStartedAt - 600, Carbon::now()->addMinutes(20));
        // Now a deploy issues a global terminate.
        $this->signal('global', '', $workerStartedAt + 5, Carbon::now()->addMinutes(30));

        $signals = new SignalState;
        self::assertSame(Clock::toDecimal($workerStartedAt + 5), Clock::toDecimal((float) $signals->terminateIssuedAfter('database', 'emails', $workerStartedAt)), 'the older queue terminate hid the newer global terminate');

        // An expired signal is ignored at read time, however new it is.
        $this->mirror()->table('orrery_signals')->delete();
        $this->signal('queue', 'database:emails', $workerStartedAt - 600, Carbon::now()->addMinutes(20));
        $this->signal('global', '', $workerStartedAt + 5, Carbon::now()->subMinute());
        SignalState::flushCache();
        self::assertNull($signals->terminateIssuedAfter('database', 'emails', $workerStartedAt), 'an expired terminate stopped the worker');

        // A signal of another queue or connection never applies.
        $this->signal('connection', 'other', $workerStartedAt + 9, Carbon::now()->addMinutes(20));
        $this->signal('queue', 'database:reports', $workerStartedAt + 9, Carbon::now()->addMinutes(20));
        SignalState::flushCache();
        self::assertNull($signals->terminateIssuedAfter('database', 'emails', $workerStartedAt));
    }

    /**
     * Rejects: a terminate that stops only the queue of the current pop().
     */
    #[Group('shared-database')]
    public function test_multi_queue_terminate_latch_stops_every_queue(): void
    {
        $env = $this->sharedEnvironment();
        $barrier = Barrier::forTest();
        $hold = DatabaseQueue::BEFORE_CONTROL;

        // The worker holds before the control check of its first pop(), so the
        // terminate and the job on the second queue exist before that read.
        // The worker reads the signals at every check (cache 0 s): its Looping
        // read before the hold must not answer the read after the hold, so the
        // terminate is first seen inside pop('alpha'), and only the latch
        // stops pop('beta') in the same getNextJob().
        $worker = WorkerProcess::start(
            ['queue:work', 'database', '--queue=alpha,beta', '--sleep=0', '--tries=1'],
            $env,
            $barrier->holdEnvironment($hold) + ['ORRERY_HEARTBEAT_SECONDS' => '0', 'ORRERY_SIGNAL_CACHE_SECONDS' => '0'],
        );
        $barrier->await("{$hold}.reached", 60, $worker->abandonIfExited());

        (new SignalState)->terminate('queue', 'database:alpha');
        $id = Queue::connection('database')->push(new BasicJob, '', 'beta');
        $barrier->arrive("{$hold}.release");

        self::assertSame(0, $worker->waitForExit(60), $worker->describe());

        $job = DB::table('jobs')->where('id', $id)->first();
        self::assertNotNull($job, 'the worker reserved and ran the job of its second queue after the terminate: '.$worker->describe());
        self::assertNull($job->reserved_at, 'the worker reserved the job of its second queue after the terminate');
        self::assertSame(0, (int) $job->attempts);
    }

    /**
     * Rejects: posix_kill while a Worker instance is bound.
     */
    public function test_without_a_bound_worker_posix_kill_is_used(): void
    {
        $kills = [];
        StopLatch::useKillerForTesting(static function (int $pid, int $signal) use (&$kills): void {
            $kills[] = [$pid, $signal];
        });

        // No Worker instance: the latch sends SIGTERM to this process.
        self::assertFalse($this->app->resolved('queue.worker'), 'a Worker instance is bound already');
        StopLatch::stop();
        self::assertTrue(StopLatch::isSet());
        self::assertSame([[(int) getmypid(), defined('SIGTERM') ? SIGTERM : 15]], $kills);

        // A bound Worker gets shouldQuit, and no signal is sent.
        StopLatch::reset();
        $kills = [];
        $worker = $this->app->make('queue.worker');
        self::assertInstanceOf(Worker::class, $worker);
        self::assertFalse($worker->shouldQuit);
        StopLatch::stop();
        self::assertTrue(StopLatch::isSet());
        self::assertTrue($worker->shouldQuit, 'the bound Worker did not get shouldQuit');
        self::assertSame([], $kills, 'posix_kill was used while a Worker instance is bound');
    }

    /**
     * Rejects: a latch that pop() ignores, or a terminate issued before the worker started.
     */
    public function test_a_terminate_sets_the_latch_and_no_queue_reserves_after_it(): void
    {
        StopLatch::useKillerForTesting(static function (): void {});
        $worker = $this->app->make('queue.worker');
        $this->actAsWorker(startedAt: Clock::now() - 60);
        Queue::push(new BasicJob, '', 'alpha');
        Queue::push(new BasicJob, '', 'beta');

        // A terminate issued before the worker started does not apply.
        $this->signal('global', '', Clock::now() - 120, Carbon::now()->addMinutes(20));
        SignalState::flushCache();
        self::assertNotNull(Queue::connection('database')->pop('alpha'));
        self::assertFalse(StopLatch::isSet());

        (new SignalState)->terminate('queue', 'database:beta');
        self::assertNull(Queue::connection('database')->pop('beta'));
        self::assertTrue(StopLatch::isSet());
        self::assertTrue($worker->shouldQuit);

        // The latch holds every queue, also after the signal is gone.
        $this->mirror()->table('orrery_signals')->delete();
        SignalState::flushCache();
        self::assertNull(Queue::connection('database')->pop('beta'));
        self::assertSame(1, DB::table('jobs')->whereNull('reserved_at')->count());
    }

    /**
     * Rejects: a swap-on worker loop that leaves terminate to pop(), which Laravel never calls for a natively paused queue.
     */
    public function test_a_terminate_reaches_a_worker_whose_only_queue_is_natively_paused(): void
    {
        StopLatch::useKillerForTesting(static function (): void {});
        self::assertInstanceOf(DatabaseQueue::class, Queue::connection('database'), 'the connector swap is off');
        $worker = $this->app->make('queue.worker');
        $this->actAsWorker(startedAt: Clock::now() - 60);
        Queue::push(new BasicJob);

        $manager = $this->app['queue'];

        // Laravel's Worker::getNextJob() skips this queue and never calls pop().
        $manager->pause('database', 'default');
        self::assertTrue($manager->isPaused('database', 'default'));

        (new SignalState)->terminate('global', '');

        // The worker loop raises Looping before each getNextJob().
        Event::until(new Looping('database', 'default'));

        self::assertTrue(StopLatch::isSet(), 'the terminate did not set the stop latch');
        self::assertTrue($worker->shouldQuit, 'the terminate did not stop the worker loop');
        self::assertSame(1, DB::table('jobs')->whereNull('reserved_at')->count());
    }

    /**
     * Rejects: a terminate decision against the ps start in whole seconds, which stops a replacement worker that started after the signal in the same second.
     */
    public function test_the_precise_worker_start_decides_within_one_second(): void
    {
        StopLatch::useKillerForTesting(static function (): void {});
        $this->app->make('queue.worker');
        $second = floor(Clock::now()) - 30;

        // ps gives the whole second; the precise start is 0.5 s later.
        $this->actAsWorker(startedAt: $second, controlStartedAt: $second + 0.5);

        // A terminate 0.2 s before the precise start: the worker started after it.
        $this->signal('global', '', $second + 0.3, Carbon::now()->addMinutes(20));
        SignalState::flushCache();
        self::assertFalse(WorkerControl::popShouldSkip('database', 'default'), 'a terminate from before the start stopped the replacement worker');
        self::assertFalse(StopLatch::isSet());

        // A terminate 0.2 s after the precise start, in the same second.
        $this->mirror()->table('orrery_signals')->delete();
        $this->signal('global', '', $second + 0.7, Carbon::now()->addMinutes(20));
        SignalState::flushCache();
        self::assertTrue(WorkerControl::popShouldSkip('database', 'default'), 'a terminate from after the start did not stop the worker');
        self::assertTrue(StopLatch::isSet());
    }

    /**
     * Rejects: a listen child that compares a terminate with its listen parent's start, so every replacement child of a running parent stops until the signal expires.
     */
    public function test_a_listen_child_compares_with_its_own_start(): void
    {
        StopLatch::useKillerForTesting(static function (): void {});
        $this->app->make('queue.worker');
        $second = floor(Clock::now()) - 30;
        $this->signal('global', '', $second + 10, Carbon::now()->addMinutes(20));

        // The parent started before the signal; this child started after it.
        $this->actAsWorker(ppid: 4000, parentStartedAt: $second, parentCommand: 'php artisan queue:listen', startedAt: $second + 20, controlStartedAt: $second + 20.5);
        self::assertSame(ProcessContext::LISTEN_CHILD, ProcessContext::current()->mode());
        SignalState::flushCache();
        self::assertFalse(WorkerControl::popShouldSkip('database', 'default'), 'a replacement child stopped for a terminate from before its own start');

        // A child that started before the signal stops.
        $this->actAsWorker(ppid: 4000, parentStartedAt: $second, parentCommand: 'php artisan queue:listen', startedAt: $second + 5, controlStartedAt: $second + 5.5);
        SignalState::flushCache();
        self::assertTrue(WorkerControl::popShouldSkip('database', 'default'), 'a child that started before the terminate ignored it');
    }

    /**
     * Rejects: a listen child that compares a terminate with its parent's start (no replacement child works a job while the signal lives), or a held child that ignores a terminate issued after its own start and runs the job itself.
     * Still passes: a child that stops for a terminate from before its own start when no job waits (the test sees only the child that runs the job).
     */
    #[Group('shared-database')]
    public function test_a_real_listen_parent_works_on_after_a_terminate(): void
    {
        $env = $this->sharedEnvironment();
        $barrier = Barrier::forTest();
        $hold = DatabaseQueue::BEFORE_CONTROL;

        // Every child of the listener holds before its control check until the release. The
        // signal cache is 0 s, so the check after the release reads the signals again.
        $listener = WorkerProcess::start(
            ['queue:listen', 'database', '--queue=default', '--sleep=0', '--tries=1'],
            $env,
            $barrier->holdEnvironment($hold) + ['ORRERY_HEARTBEAT_SECONDS' => '0', 'ORRERY_SIGNAL_CACHE_SECONDS' => '0'],
        );
        $barrier->await("{$hold}.reached", 60, $listener->abandonIfExited());

        // The first child holds now. Its control start comes before its first pop(), so it is
        // earlier than the terminate below, and so is the start of the parent.
        $marker = json_decode((string) file_get_contents($barrier->directory()."/{$hold}.reached"), true, 512, JSON_THROW_ON_ERROR);
        $held = (int) $marker['pid'];
        self::assertNotSame($listener->pid(), $held, 'the listen parent itself held, not a child');

        (new SignalState)->terminate('global', '');
        $id = Queue::connection('database')->push(new BasicJob);
        $barrier->arrive("{$hold}.release");

        // The held child reads the terminate and stops without the job; a replacement child,
        // which starts after the terminate, works the job.
        // The job row goes before JobProcessed completes the mirror row, so the test waits for both.
        $listener->waitUntil(fn (): bool => DB::table('jobs')->where('id', $id)->doesntExist() && $this->mirror()->table('orrery_jobs')->value('status') === 'completed', 60, 'a child started after the terminate worked the job');
        $listener->waitUntil(static fn (): bool => ! posix_kill($held, 0), 30, 'the held child stopped');

        $reservedBy = (string) $this->mirror()->table('orrery_jobs')->value('reserved_by');
        self::assertSame(1, preg_match('/^.+:(\d+):[0-9.]+$/', $reservedBy, $match), "the mirror names the worker that reserved the job: {$reservedBy}");
        self::assertNotSame($held, (int) $match[1], 'the child that held across the terminate ran the job');
        self::assertNotSame($listener->pid(), (int) $match[1], 'the listen parent ran the job itself');
        self::assertSame('completed', $this->mirror()->table('orrery_jobs')->value('status'));
        self::assertTrue($listener->isRunning(), 'the terminate stopped the queue:listen parent. '.$listener->describe());
        $listener->stop();
    }

    /**
     * Rejects: a detected control start from ps in whole seconds, or from a time later than the first package registration.
     */
    public function test_the_detected_control_start_is_the_first_package_registration(): void
    {
        $context = ProcessContext::current();
        $start = $context->controlStartedAt();

        self::assertFalse(defined('LARAVEL_START'), 'this PHPUnit process defines LARAVEL_START');
        self::assertGreaterThanOrEqual($context->startedAt(), $start, 'the control start is earlier than the process start');
        self::assertLessThanOrEqual(Clock::now(), $start);
        self::assertSame($start, ProcessContext::current()->controlStartedAt(), 'the control start changed between two reads');
        self::assertNotSame(floor($start), $start, 'the control start has no sub-second part');
    }

    /**
     * Rejects: a read before the write (Eloquent updateOrCreate: when the tick deletes the expired row between the read and the UPDATE, no signal exists and the command reports success), and a refresh that adds a second row or keeps the old times.
     * Still passes: a write whose single statement is not atomic on its engine (the unique key and the upsert make it atomic on every supported engine; the race itself needs no hook).
     */
    public function test_a_terminate_refreshes_its_scope_with_one_upsert(): void
    {
        // Every time in the database clock's domain: a database container's clock may drift from the host.
        $issuedAt = DatabaseClock::now($this->app->make(PackageSession::class)->mirror());
        $this->signal('queue', 'database:emails', $issuedAt - 7200, SignalState::dateTime($issuedAt - 3600));
        $this->signal('global', '', $issuedAt - 7200, SignalState::dateTime($issuedAt - 3600));

        $statements = [];
        $this->app['events']->listen(QueryExecuted::class, static function (QueryExecuted $event) use (&$statements): void {
            if (str_contains($event->sql, 'orrery_signals')) {
                $statements[] = $event->sql;
            }
        });

        (new SignalState)->terminate('queue', 'database:emails', issuedBy: 'cli');

        self::assertCount(1, $statements, 'the terminate read the row before its write: '.implode(' | ', $statements));
        self::assertStringStartsWith('insert', strtolower(ltrim($statements[0])));

        $rows = Signal::query()->where('scope', 'queue')->get();
        self::assertCount(1, $rows, 'the refresh added a second row of the scope');
        self::assertGreaterThan($issuedAt - 60, $rows[0]->issued_at, 'the refresh kept the old issue time');
        self::assertInstanceOf(\DateTimeInterface::class, $rows[0]->expires_at);
        self::assertGreaterThan($issuedAt + 29 * 60, $rows[0]->expires_at->getTimestamp(), 'the refresh kept the old expiry');
        self::assertSame('cli', $rows[0]->issued_by);

        // Another scope's row stays as it was.
        self::assertLessThan($issuedAt - 3600, (float) Signal::query()->where('scope', 'global')->value('issued_at'));

        // The fresh row applies to a worker that started before it.
        SignalState::flushCache();
        self::assertNotNull((new SignalState)->terminateIssuedAfter('database', 'emails', $issuedAt - 60), 'the refreshed terminate does not apply');
    }

    /**
     * Rejects: a fixed 30-minute lifetime (a worker in a job of 45 minutes reads the signal only after it expired and keeps running old code), a lifetime from the shortest retry_after instead of the longest, one taken only from the default connection, and one that ignores the margin after retry_after.
     * Still passes: a lifetime that also counts the retry_after of a connection that is not a `database` queue connection (only longer, never shorter).
     */
    public function test_a_terminate_lives_as_long_as_the_longest_retry_after(): void
    {
        // The default connection has the shortest retry_after; another database connection has the longest.
        $this->app['config']->set('queue.connections.database.retry_after', 30);
        $this->app['config']->set('queue.connections.long', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 3600]);
        $mirror = $this->app->make(PackageSession::class)->mirror();
        $issuedAt = DatabaseClock::now($mirror);

        try {
            (new SignalState)->terminate('global', '');
            $expires = Signal::query()->value('expires_at');
            self::assertInstanceOf(\DateTimeInterface::class, $expires);
            self::assertEqualsWithDelta($issuedAt + 3600 + 300, $expires->getTimestamp(), 5, 'expires_at is not the longest retry_after plus 300 seconds');

            // 31 minutes later, a worker that started before the signal finishes its long job and reads it.
            $this->databaseAndHostClock(31 * 60);
            self::assertNotNull((new SignalState)->terminateIssuedAfter('database', 'default', $issuedAt - 60), 'the terminate expired before the longest job could end');

            // After its lifetime the signal is ignored.
            $this->databaseAndHostClock(3600 + 300 + 60);
            SignalState::flushCache();
            self::assertNull((new SignalState)->terminateIssuedAfter('database', 'default', $issuedAt - 60), 'an expired terminate stopped the worker');
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Rejects: a lifetime of retry_after + 300 seconds alone, which shortens the 30 minutes for a connection with a short retry_after.
     * Still passes: a lifetime longer than 30 minutes for the default configuration (only the stored expiry is checked here).
     */
    public function test_a_terminate_keeps_at_least_thirty_minutes(): void
    {
        $this->app['config']->set('queue.connections.database.retry_after', 90);
        $issuedAt = DatabaseClock::now($this->app->make(PackageSession::class)->mirror());

        (new SignalState)->terminate('global', '');

        $expires = Signal::query()->value('expires_at');
        self::assertInstanceOf(\DateTimeInterface::class, $expires);
        self::assertEqualsWithDelta($issuedAt + SignalState::TERMINATE_TTL_MINUTES * 60, $expires->getTimestamp(), 5, 'a short retry_after shortened the 30-minute lifetime');
    }

    /**
     * Rejects: a lifetime without a cap (a retry_after of PHP_INT_MAX plus the margin is a float, so the int return throws and every terminate fails; a far-future expiry does not fit a dateTime column), and a cap that a least lifetime above 7 days passes.
     * Still passes: a cap of another constant of 7 days (the test names the value, not the constant).
     */
    public function test_a_huge_retry_after_gives_a_lifetime_of_seven_days(): void
    {
        $this->app['config']->set('queue.connections.long', ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => PHP_INT_MAX]);
        $issuedAt = DatabaseClock::now($this->app->make(PackageSession::class)->mirror());

        (new SignalState)->terminate('global', '');

        $expires = Signal::query()->value('expires_at');
        self::assertInstanceOf(\DateTimeInterface::class, $expires);
        self::assertEqualsWithDelta($issuedAt + 7 * 86400, $expires->getTimestamp(), 5, 'a huge retry_after did not give the 7-day cap');

        // The cap also bounds a least lifetime longer than 7 days.
        self::assertSame(7 * 86400, SignalState::terminateLifetimeSeconds(8 * 24 * 60), 'a least lifetime of 8 days passed the 7-day cap');
    }

    /**
     * Moves the database clock $seconds from the real clock, and freezes this host's clock at that database time.
     */
    private function databaseAndHostClock(int $seconds): void
    {
        TestClock::shift(TestClock::EVERY, $seconds);
        Carbon::setTestNow(Carbon::createFromTimestamp(DatabaseClock::now($this->app->make(PackageSession::class)->mirror()), date_default_timezone_get()));
    }

    private function signal(string $scope, string $value, float $issuedAt, ?Carbon $expiresAt): void
    {
        $this->mirror()->table('orrery_signals')->insert([
            'signal' => 'terminate',
            'scope' => $scope,
            'scope_value' => $value,
            'issued_at' => Clock::toDecimal($issuedAt),
            'expires_at' => $expiresAt,
        ]);
    }

    private function sharedEnvironment(): TestEnvironment
    {
        $env = $this->testEnvironment();

        if ($env->inMemory()) {
            self::markTestSkipped('A worker process needs a database that two processes share: run it through bin/test sqlite --sqlite-file, mysql or pgsql.');
        }

        return $env;
    }
}
