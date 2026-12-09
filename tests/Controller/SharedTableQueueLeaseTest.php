<?php

declare(strict_types=1);

namespace Justrau\Orrery\Tests\Controller;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Justrau\Orrery\Events\LongWaitDetected;
use Justrau\Orrery\Monitoring\WaitTime;
use Justrau\Orrery\Tests\ControllerTest;
use Justrau\Orrery\Tests\Feature\Workers\WorkerFixtures;
use Justrau\Orrery\Tests\Support\TestEnvironment;
use Justrau\Orrery\Workers\LiveWorkers;

/**
 * Two queue connections on one jobs table with different retry_after
 * values: the harness's `database` (90 s, its workers pop `default`) and
 * `reports` (300 s, its workers pop `exports`). The lease of a queue's
 * backlog, oldest age and long-wait check is the shortest retry_after of
 * the connections whose live workers pop that queue; without a known
 * popper it is the shortest of the table.
 */
final class SharedTableQueueLeaseTest extends ControllerTest
{
    use WorkerFixtures;

    /** The request and tick time. */
    private const NOW = 1_790_000_052.5;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('queue.connections.reports', [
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
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * Rejects: the table's shortest lease (90 s) for a queue that only the
     * 300 s connection pops, which counts the job reserved 120 s ago as an
     * expired reservation in `length` and `oldest_age`, and fires a false
     * long-wait alert for the job reserved 160 s ago (70 s past 90 s, over
     * the 60 s threshold).
     * Still passes: a lease taken from the subscribed workers of every
     * connection of the table, not only the poppers of this queue (the
     * `database` worker here pops `default` only, and its lease would bring
     * back 90 s); the third test rejects that.
     */
    public function test_a_queue_popped_only_by_the_longer_lease_keeps_a_running_job_out_of_the_backlog(): void
    {
        $this->insertHeartbeats([
            $this->heartbeatRow('host-a', 101, ['connection' => 'database', 'subscribed_queues' => 'default']),
            $this->heartbeatRow('host-b', 201, ['connection' => 'reports', 'subscribed_queues' => 'exports']),
        ]);
        // Reserved 160 s ago: past the 90 s lease by 70 s (over the 60 s threshold), inside the 300 s lease.
        $this->reservation('exports', self::NOW - 160, 'reports');

        $row = $this->measured('exports');
        self::assertSame([0, null], [$row['backlog'], $row['oldest_age']], 'a running job of the 300 s poppers is not backlog');

        Event::fake([LongWaitDetected::class]);
        $this->artisan('orrery:tick')->assertExitCode(0);
        Event::assertNotDispatched(LongWaitDetected::class);

        $workload = $this->workload('exports');
        self::assertSame(
            ['length' => 0, 'oldest_age' => null, 'over_limit' => false, 'running' => 1],
            array_intersect_key($workload, array_flip(['length', 'oldest_age', 'over_limit', 'running'])),
        );
    }

    /**
     * Rejects: a lease that never lets the job back into the backlog (for
     * example the longest lease of every connection, or no expiry for a
     * queue with a popper): the job reserved 310 s ago is past its 300 s
     * lease, so a worker of `reports` takes it again.
     * Still passes: a lease anywhere from 291 s to 309 s.
     */
    public function test_a_job_past_the_poppers_lease_is_backlog(): void
    {
        $this->insertHeartbeats([$this->heartbeatRow('host-b', 201, ['connection' => 'reports', 'subscribed_queues' => 'exports'])]);
        $this->reservation('exports', self::NOW - 310, 'reports');

        $row = $this->measured('exports');
        self::assertSame(1, $row['backlog']);
        self::assertEqualsWithDelta(10.5, (float) $row['oldest_age'], 0.001, 'now - (reserved_at + 300)');

        $workload = $this->workload('exports');
        self::assertSame([1, 0], [$workload['length'], $workload['running']]);
    }

    /**
     * Rejects: a lease that takes the longest lease of the poppers, or the
     * lease of the queue connection whose default queue the queue is: a
     * live `database` worker that also pops `exports` takes the job again
     * after 90 s, so the job reserved 120 s ago is backlog again.
     * Still passes: a lease from 81 s to 119 s.
     */
    public function test_a_shorter_lease_popper_of_the_queue_brings_back_its_lease(): void
    {
        $this->insertHeartbeats([
            $this->heartbeatRow('host-a', 101, ['connection' => 'database', 'subscribed_queues' => 'default,exports']),
            $this->heartbeatRow('host-b', 201, ['connection' => 'reports', 'subscribed_queues' => 'exports']),
        ]);
        $this->reservation('exports', self::NOW - 120, 'reports');

        $row = $this->measured('exports');
        self::assertSame(1, $row['backlog']);
        self::assertEqualsWithDelta(30.5, (float) $row['oldest_age'], 0.001, 'now - (reserved_at + 90)');
        self::assertSame(['retry_after' => 90, 'lease' => WaitTime::LEASE_POPPING, 'popped_by' => ['database', 'reports']], $this->lease('exports'));
    }

    /**
     * Rejects: a popper lease without a known popper (no live worker on the
     * queue, an unreadable worker list, a worker without a queue list, or a
     * worker on a connection that this process cannot resolve, whose table
     * and lease are unknown): each must fall back to the table's shortest
     * lease, 90 s, never a longer one.
     * Still passes: a fallback to any value from 81 s to 119 s in measure().
     */
    public function test_a_queue_without_a_known_popper_keeps_the_tables_shortest_lease(): void
    {
        $this->insertHeartbeats([$this->heartbeatRow('host-a', 101, ['connection' => 'database', 'subscribed_queues' => 'default'])]);
        $this->reservation('exports', self::NOW - 120, 'reports');

        $row = $this->measured('exports');
        self::assertSame(1, $row['backlog'], 'no live worker pops exports: the table shortest, 90 s');
        self::assertEqualsWithDelta(30.5, (float) $row['oldest_age'], 0.001);

        $table = ['retry_after' => 90, 'lease' => WaitTime::LEASE_TABLE, 'popped_by' => []];
        $waits = $this->app->make(WaitTime::class);
        $connections = ['database', 'reports'];
        $reports = (object) ['connection' => 'reports', 'subscribed_queues' => ['exports']];
        self::assertSame($table, $waits->queueLease($connections, 'exports', null), 'the worker list could not be read');
        self::assertSame($table, $waits->queueLease($connections, 'exports', [$reports, (object) ['connection' => 'database', 'subscribed_queues' => []]]), 'a worker of the table without a queue list');
        self::assertSame($table, $waits->queueLease($connections, 'exports', [$reports, (object) ['connection' => 'not-configured', 'subscribed_queues' => ['exports']]]), 'a popper on a connection that this process cannot resolve');
        self::assertSame(
            ['retry_after' => 300, 'lease' => WaitTime::LEASE_POPPING, 'popped_by' => ['reports']],
            $waits->queueLease($connections, 'exports', [$reports, (object) ['connection' => 'not-configured', 'subscribed_queues' => ['other']]]),
            'a worker of an unresolved connection on another queue changes nothing',
        );
    }

    /**
     * Rejects: a change for a queue that only the 90 s connection pops (its
     * job reserved 120 s ago stays an expired reservation).
     * Still passes: a lease from 81 s to 119 s.
     */
    public function test_a_queue_popped_only_by_the_shorter_lease_is_unchanged(): void
    {
        $this->insertHeartbeats([
            $this->heartbeatRow('host-a', 101, ['connection' => 'database', 'subscribed_queues' => 'default']),
            $this->heartbeatRow('host-b', 201, ['connection' => 'reports', 'subscribed_queues' => 'exports']),
        ]);
        $this->reservation('default', self::NOW - 120, 'database');

        $row = $this->measured('default');
        self::assertSame(1, $row['backlog']);
        self::assertEqualsWithDelta(30.5, (float) $row['oldest_age'], 0.001);
        self::assertSame(1, $this->workload('default')['length']);
    }

    /**
     * Rejects: a health field that drops the shared table, renames a key,
     * or does not say per queue whose lease the backlog uses.
     * Still passes: a field that lists only the queues of the live workers
     * (every other queue of the table uses the table's shortest lease).
     */
    public function test_health_names_the_lease_of_each_popped_queue(): void
    {
        $this->insertHeartbeats([
            $this->heartbeatRow('host-a', 101, ['connection' => 'database', 'subscribed_queues' => 'default']),
            $this->heartbeatRow('host-b', 201, ['connection' => 'reports', 'subscribed_queues' => 'exports']),
        ]);

        self::assertSame([[
            'connections' => ['database', 'reports'],
            'table' => 'jobs',
            'values' => [90, 300],
            'queues' => [
                ['queue' => 'default', 'retry_after' => 90, 'lease' => 'popping', 'popped_by' => ['database']],
                ['queue' => 'exports', 'retry_after' => 300, 'lease' => 'popping', 'popped_by' => ['reports']],
            ],
        ]], $this->getJson('/orrery/api/health')->assertOk()->json('shared_jobs_table_retry_after'));
    }

    /**
     * @return array<string, mixed>
     */
    private function measured(string $queue): array
    {
        $rows = array_values(array_filter($this->app->make(WaitTime::class)->measure(), static fn (array $row): bool => $row['queue'] === $queue));
        self::assertCount(1, $rows);
        self::assertSame(['database', 'reports'], $rows[0]['connections']);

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

    /**
     * @return array{retry_after: int, lease: string, popped_by: list<string>}
     */
    private function lease(string $queue): array
    {
        $waits = $this->app->make(WaitTime::class);

        return $waits->queueLease(['database', 'reports'], $queue, $this->app->make(LiveWorkers::class)->list());
    }

    /** A reserved job in the host's jobs table and its mirror row on $connection. */
    private function reservation(string $queue, float $reservedAt, string $connection): void
    {
        $this->app['db']->connection()->table('jobs')->insert([
            'queue' => $queue,
            'payload' => '{}',
            'attempts' => 1,
            'reserved_at' => (int) floor($reservedAt),
            'available_at' => (int) floor($reservedAt) - 5,
            'created_at' => (int) floor($reservedAt) - 5,
        ]);
        $this->reservedJob(null, (float) floor($reservedAt), $connection, $queue);
    }
}
