<?php

declare(strict_types=1);

namespace Justrau\Orrery\Tests\Controller;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Justrau\Orrery\Events\LongWaitDetected;
use Justrau\Orrery\Monitoring\QueueLeases;
use Justrau\Orrery\Monitoring\StuckSignals;
use Justrau\Orrery\Monitoring\WaitTime;
use Justrau\Orrery\Runtime\Watcher;
use Justrau\Orrery\Tests\ControllerTest;
use Justrau\Orrery\Tests\Feature\Workers\WorkerFixtures;
use Justrau\Orrery\Tests\Support\TestEnvironment;

/**
 * Two queue connections on one jobs table with different retry_after
 * values: `archive` (300 s, its workers pop `exports`) and the harness's
 * `database` (90 s, its workers pop `default`). `archive` sorts first, so
 * an implementation that reads the first lease of the table reads 300 s.
 * The lease of a queue's backlog, oldest age and long-wait check is the
 * shortest retry_after of the connections whose workers pop that queue;
 * without a known popper it is the shortest of the table. A reservation
 * runs, and has no `reservation_expired` signal, for max(the row's own
 * connection's retry_after, the queue's lease).
 */
final class SharedTableQueueLeaseTest extends ControllerTest
{
    use WorkerFixtures;

    /** The request and tick time. */
    private const NOW = 1_790_000_052.5;

    private const ALIASES = ['archive', 'database'];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('queue.connections.archive', [
            'driver' => 'database',
            'connection' => TestEnvironment::PRIMARY,
            'table' => 'jobs',
            'queue' => 'exports',
            'retry_after' => 300,
            'after_commit' => false,
        ]);
        $app['config']->set('orrery.waits', ['*' => 60]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::createFromTimestamp(self::NOW, 'UTC'));
    }

    protected function tearDown(): void
    {
        Watcher::failOperationsForTesting([]);
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Rejects: the table's shortest lease (90 s) for a queue that only the
     * 300 s connection pops, which counts the job reserved 160 s ago as an
     * expired reservation in `length` and `oldest_age` and fires a false
     * long-wait alert (70 s past 90 s, over the 60 s threshold).
     * Still passes: a lease from the workers of every connection of the
     * table, not only the poppers of this queue, when that set is the same
     * (the third test rejects it).
     */
    public function test_a_queue_popped_only_by_the_longer_lease_keeps_a_running_job_out_of_the_backlog(): void
    {
        $this->poppers();
        $this->reservation('exports', self::NOW - 160, 'archive');

        $row = $this->measured('exports');
        self::assertSame([0, null, 300], [$row['backlog'], $row['oldest_age'], $row['lease']], 'a running job of the 300 s poppers is not backlog');

        Event::fake([LongWaitDetected::class]);
        $this->artisan('orrery:tick')->assertExitCode(0);
        Event::assertNotDispatched(LongWaitDetected::class);

        self::assertSame(
            ['length' => 0, 'oldest_age' => null, 'over_limit' => false, 'running' => 1],
            array_intersect_key($this->workload('exports'), array_flip(['length', 'oldest_age', 'over_limit', 'running'])),
        );
    }

    /**
     * Rejects: a running count by the row's own connection only (the mirror
     * row keeps the producer `database`, 90 s): the job pushed through
     * `database` onto `exports` and reserved 120 s ago by an `archive`
     * worker would be in neither `running` nor `length`; and a
     * `reservation_expired` signal by the own lease, which would send a
     * stuck notification for every long `exports` job after 90 s; a cached
     * measurement without the lease; a job list `lease_expires_at` by the
     * own lease.
     * Still passes: a running lease from 121 s to 300 s.
     */
    public function test_a_row_of_the_shorter_producer_runs_for_the_queues_lease(): void
    {
        $this->poppers();
        $this->reservation('exports', self::NOW - 120, 'database');

        $workload = $this->workload('exports');
        self::assertSame([1, 0], [$workload['running'], $workload['length']], 'running for max(90, the queue lease 300)');
        $cached = $this->workload('exports');
        self::assertSame([1, 0], [$cached['running'], $cached['length']], 'the cached measurement keeps the lease of its backlog');

        $running = (array) $this->getJson('/orrery/api/jobs?status=running')->assertOk()->json('jobs.0');
        self::assertEqualsWithDelta(floor(self::NOW - 120) + 300, $running['lease_expires_at'], 0.001, 'the job list shows the same lease');

        $this->artisan('orrery:tick')->assertExitCode(0);
        self::assertSame(0, $this->mirror()->table('orrery_incidents')->where('signal', StuckSignals::RESERVATION_EXPIRED)->count(), 'no stuck incident inside the queue lease');

        $job = $this->mirror()->table('orrery_jobs')->first();
        self::assertNotNull($job);
        $signals = $this->app->make(StuckSignals::class);
        $leases = $this->app->make(WaitTime::class)->queueLeases(true);
        self::assertNull($signals->facts(StuckSignals::RESERVATION_EXPIRED, $job, self::NOW, null, $leases));
        self::assertSame(
            ['lease_expires_at' => (float) floor(self::NOW - 120) + 300, 'retry_after' => 300],
            $signals->facts(StuckSignals::RESERVATION_EXPIRED, $job, self::NOW + 200, null, $leases),
            'expired after the queue lease',
        );
    }

    /**
     * Rejects: a job detail that reads the held heartbeat rows twice (once
     * for `lease_expires_at`, once for the signals), so the lease and the
     * `reservation_expired` signal of one response can come from two
     * snapshots; and a detail lease by the own connection's 90 s.
     * Still passes: two reads that happen to see the same rows (the count
     * rejects it).
     */
    public function test_the_job_detail_reads_the_queue_leases_once(): void
    {
        $this->poppers();
        $uuid = $this->reservation('exports', self::NOW - 120, 'database');
        $reads = 0;
        DB::listen(static function (QueryExecuted $query) use (&$reads): void {
            if (str_contains($query->sql, 'orrery_worker_heartbeats') && str_contains($query->sql, 'subscribed_queues')) {
                $reads++;
            }
        });

        $detail = $this->getJson('/orrery/api/jobs/'.$uuid)->assertOk();

        self::assertEqualsWithDelta(floor(self::NOW - 120) + 300, $detail->json('lease_expires_at'), 0.001);
        self::assertNotContains(StuckSignals::RESERVATION_EXPIRED, array_column((array) $detail->json('signals'), 'signal'));
        self::assertSame(1, $reads, 'one read of the held heartbeat rows for the lease and the signals');
    }

    /**
     * Rejects: a popper set from the listed live workers only: the
     * `archive` worker inside a long job wrote its last heartbeat 200 s ago
     * (past the 60 s listing window, before the sweep's 360 s), so the
     * queue would fall back to 90 s.
     * Still passes: a popper set that also keeps rows the sweep would
     * delete (the test has none).
     */
    public function test_a_popper_with_a_stale_heartbeat_keeps_its_lease(): void
    {
        $this->insertHeartbeats([$this->heartbeatRow('host-b', 201, ['connection' => 'archive', 'subscribed_queues' => 'exports', 'last_seen_at' => self::NOW - 200])]);
        $this->reservation('exports', self::NOW - 160, 'archive');

        self::assertSame([0, 300], [$this->measured('exports')['backlog'], $this->measured('exports')['lease']]);
    }

    /**
     * Rejects: a job that never comes back into the backlog (for example
     * the longest lease of every connection): the job reserved 310 s ago is
     * past its 300 s lease, so a worker of `archive` takes it again.
     * Still passes: a lease from 291 s to 309 s.
     */
    public function test_a_job_past_the_poppers_lease_is_backlog(): void
    {
        $this->insertHeartbeats([$this->heartbeatRow('host-b', 201, ['connection' => 'archive', 'subscribed_queues' => 'exports'])]);
        $this->reservation('exports', self::NOW - 310, 'archive');

        $row = $this->measured('exports');
        self::assertSame(1, $row['backlog']);
        self::assertEqualsWithDelta(10.5, (float) $row['oldest_age'], 0.001, 'now - (reserved_at + 300)');

        $workload = $this->workload('exports');
        self::assertSame([1, 0], [$workload['length'], $workload['running']]);

        $this->artisan('orrery:tick')->assertExitCode(0);
        self::assertSame(1, $this->mirror()->table('orrery_incidents')->where('signal', StuckSignals::RESERVATION_EXPIRED)->count(), 'the tick raises the incident past the lease');
    }

    /**
     * Rejects: a lease that takes the longest lease of the poppers, or the
     * lease of the connection whose default queue the queue is: a
     * `database` worker that also pops `exports` takes the job again after
     * 90 s, so the job reserved 120 s ago is backlog again.
     * Still passes: a lease from 81 s to 119 s.
     */
    public function test_a_shorter_lease_popper_of_the_queue_brings_back_its_lease(): void
    {
        $this->insertHeartbeats([
            $this->heartbeatRow('host-a', 101, ['connection' => 'database', 'subscribed_queues' => 'default,exports']),
            $this->heartbeatRow('host-b', 201, ['connection' => 'archive', 'subscribed_queues' => 'exports']),
        ]);
        $this->reservation('exports', self::NOW - 120, 'archive');

        $row = $this->measured('exports');
        self::assertSame([1, 90], [$row['backlog'], $row['lease']]);
        self::assertEqualsWithDelta(30.5, (float) $row['oldest_age'], 0.001, 'now - (reserved_at + 90)');
        self::assertSame(
            ['retry_after' => 90, 'lease' => QueueLeases::POPPING, 'popped_by' => ['archive', 'database']],
            $this->app->make(WaitTime::class)->queueLeases(true)->of(self::ALIASES, 'exports'),
        );
    }

    /**
     * Rejects: a popper lease without a known popper (no worker on the
     * queue, unreadable heartbeats, a worker without a queue list, or a
     * worker on a connection that this process cannot resolve, whose table
     * and lease are unknown): each must fall back to the table's shortest
     * lease, 90 s, never a longer one.
     * Still passes: a fallback to any value from 81 s to 119 s in measure().
     */
    public function test_a_queue_without_a_known_popper_keeps_the_tables_shortest_lease(): void
    {
        $this->insertHeartbeats([$this->heartbeatRow('host-a', 101, ['connection' => 'database', 'subscribed_queues' => 'default'])]);
        $this->reservation('exports', self::NOW - 120, 'archive');

        $row = $this->measured('exports');
        self::assertSame([1, 90], [$row['backlog'], $row['lease']], 'no worker pops exports: the table shortest, 90 s');
        self::assertEqualsWithDelta(30.5, (float) $row['oldest_age'], 0.001);

        $table = ['retry_after' => 90, 'lease' => QueueLeases::TABLE, 'popped_by' => []];
        $retryAfter = ['archive' => 300, 'database' => 90];
        $aliases = ['archive' => self::ALIASES, 'database' => self::ALIASES];
        $archive = (object) ['connection' => 'archive', 'subscribed_queues' => ['exports']];
        $of = static fn (?array $poppers): array => (new QueueLeases($retryAfter, $aliases, $poppers))->of(self::ALIASES, 'exports');
        self::assertSame($table, $of(null), 'the heartbeats could not be read');
        self::assertSame($table, $of([$archive, (object) ['connection' => 'database', 'subscribed_queues' => []]]), 'a worker of the table without a queue list');
        self::assertSame($table, $of([$archive, (object) ['connection' => 'not-configured', 'subscribed_queues' => ['exports']]]), 'a popper on a connection that this process cannot resolve');
        self::assertSame(
            ['retry_after' => 300, 'lease' => QueueLeases::POPPING, 'popped_by' => ['archive']],
            $of([$archive, (object) ['connection' => 'not-configured', 'subscribed_queues' => ['other']]]),
            'a worker of an unresolved connection on another queue changes nothing',
        );

        Watcher::failOperationsForTesting(['wait_time:workers']);
        self::assertSame([1, 90], [$this->measured('exports')['backlog'], $this->measured('exports')['lease']], 'a failed heartbeat read: the table shortest');
    }

    /**
     * Rejects: a change for a queue that only the 90 s connection pops (its
     * job reserved 120 s ago stays an expired reservation), and a running
     * count that reads the 300 s count of the table for it.
     * Still passes: a lease from 81 s to 119 s.
     */
    public function test_a_queue_popped_only_by_the_shorter_lease_is_unchanged(): void
    {
        $this->poppers();
        $this->reservation('default', self::NOW - 120, 'database');

        $row = $this->measured('default');
        self::assertSame([1, 90], [$row['backlog'], $row['lease']]);
        self::assertEqualsWithDelta(30.5, (float) $row['oldest_age'], 0.001);
        $workload = $this->workload('default');
        self::assertSame([1, 0], [$workload['length'], $workload['running']], 'expired for 90 s: waiting, not running');
    }

    /**
     * Rejects: a health field that drops the shared table, renames a key,
     * does not say per queue whose lease the backlog uses, or answers []
     * (no popped queue) when the heartbeats could not be read.
     * Still passes: a field that lists only the queues of the heartbeat
     * rows (every other queue of the table uses the table's shortest lease).
     */
    public function test_health_names_the_lease_of_each_popped_queue(): void
    {
        $this->poppers();
        $entry = [
            'connections' => self::ALIASES,
            'table' => 'jobs',
            'values' => [300, 90],
            'queues' => [
                ['queue' => 'default', 'retry_after' => 90, 'lease' => 'popping', 'popped_by' => ['database']],
                ['queue' => 'exports', 'retry_after' => 300, 'lease' => 'popping', 'popped_by' => ['archive']],
            ],
        ];

        self::assertSame([$entry], $this->getJson('/orrery/api/health')->assertOk()->json('shared_jobs_table_retry_after'));

        Watcher::failOperationsForTesting(['wait_time:poppers']);
        self::assertSame([[...$entry, 'queues' => null]], $this->getJson('/orrery/api/health')->assertOk()->json('shared_jobs_table_retry_after'));
    }

    /** A `database` worker on `default` and an `archive` worker on `exports`. */
    private function poppers(): void
    {
        $this->insertHeartbeats([
            $this->heartbeatRow('host-a', 101, ['connection' => 'database', 'subscribed_queues' => 'default']),
            $this->heartbeatRow('host-b', 201, ['connection' => 'archive', 'subscribed_queues' => 'exports']),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function measured(string $queue): array
    {
        $rows = array_values(array_filter($this->app->make(WaitTime::class)->measure(), static fn (array $row): bool => $row['queue'] === $queue));
        self::assertCount(1, $rows);
        self::assertSame(self::ALIASES, $rows[0]['connections']);

        return $rows[0];
    }

    /**
     * @return array<string, mixed>
     */
    private function workload(string $queue): array
    {
        $rows = array_values(array_filter(
            (array) $this->getJson('/orrery/api/workload')->assertOk()->json(),
            static fn (array $row): bool => $row['name'] === $queue,
        ));
        self::assertCount(1, $rows);

        return $rows[0];
    }

    /** A reserved job in the host's jobs table and its mirror row on $connection; the mirror row's uuid. */
    private function reservation(string $queue, float $reservedAt, string $connection): string
    {
        $this->app['db']->connection()->table('jobs')->insert([
            'queue' => $queue,
            'payload' => '{}',
            'attempts' => 1,
            'reserved_at' => (int) floor($reservedAt),
            'available_at' => (int) floor($reservedAt) - 5,
            'created_at' => (int) floor($reservedAt) - 5,
        ]);

        return $this->reservedJob(null, (float) floor($reservedAt), $connection, $queue);
    }
}
