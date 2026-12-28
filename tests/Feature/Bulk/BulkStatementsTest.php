<?php

declare(strict_types=1);

namespace Justrau\Orrery\Tests\Feature\Bulk;

use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Justrau\Orrery\Lifecycle\JobStore;
use Justrau\Orrery\Lifecycle\Observation;
use Justrau\Orrery\Queue\BulkResolver;
use Justrau\Orrery\Storage\PackageSession;
use Justrau\Orrery\Tests\Feature\Jobs\BasicJob;
use Justrau\Orrery\Tests\Support\Fixtures\Performance\TaggedBudgetJob;
use Justrau\Orrery\Tests\Support\FreshSchema;
use Justrau\Orrery\Tests\Support\PackageStatements;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/**
 * The statements of one bulk() call on the mirror: they grow with the
 * batches of the bulk, never with its jobs. SQLite takes more inserts, of at
 * most 999 values each (JobStore::observeBulk()).
 */
#[FreshSchema]
final class BulkStatementsTest extends BulkTestCase
{
    /** One more than two full batches. */
    private const JOBS = 2 * BulkResolver::BATCH_ROWS + 1;

    /** @var list<string> */
    private array $statements = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Warm: the sessions are open and the monitored tags are cached.
        $this->bulk([new TaggedBudgetJob, new TaggedBudgetJob], 'warm');
        $this->q()->table('jobs')->delete();
        $this->mirror()->table('orrery_job_tags')->delete();
        $this->mirror()->table('orrery_jobs')->delete();

        PackageStatements::listen($this->app, function (string $kind, string $sql): void {
            preg_match('/^\s*(insert|update|delete|select)\b.*?(orrery_\w+)/is', $sql, $match);
            $this->statements[] = $kind === PackageSession::STATEMENT ? strtolower($match[1] ?? $sql).' '.($match[2] ?? '') : $kind;
        });
    }

    /**
     * Rejects: an insert or a resolving update per job.
     */
    public function test_an_untagged_bulk_costs_two_statements_per_batch(): void
    {
        $this->bulk(array_fill(0, self::JOBS, new BasicJob));

        $counts = array_count_values($this->statements);

        if (! $this->onSqlite()) {
            self::assertSame(3, $counts['insert orrery_jobs']);
        }

        self::assertLessThan(self::JOBS / 10, $counts['insert orrery_jobs']);
        self::assertSame(3, $counts['update orrery_jobs']);
        self::assertSame(['insert orrery_jobs', 'update orrery_jobs'], $this->kinds());
        self::assertCount(self::JOBS, $this->assertPendingParity());
    }

    /**
     * Rejects: a transaction or a tag insert per job, and tag rows that a batch leaves out.
     */
    public function test_a_tagged_bulk_costs_one_transaction_per_batch(): void
    {
        $this->bulk(array_fill(0, self::JOBS, new TaggedBudgetJob));

        $counts = array_count_values($this->statements);

        self::assertSame(3, $counts['begin']);
        self::assertSame(3, $counts['commit']);
        self::assertSame(3, $counts['update orrery_jobs']);

        if (! $this->onSqlite()) {
            self::assertSame(3, $counts['insert orrery_jobs']);
            self::assertSame(3, $counts['insert orrery_job_tags']);
        }

        self::assertLessThan(self::JOBS / 10, $counts['insert orrery_job_tags']);

        $rows = $this->assertPendingParity();
        $tags = $this->mirror()->table('orrery_job_tags')->get(['job_uuid', 'tag', 'pushed_at'])->groupBy('job_uuid');
        self::assertCount(self::JOBS, $tags);

        foreach ($rows as $row) {
            self::assertSame(TaggedBudgetJob::TAGS, $tags[$row->uuid]->pluck('tag')->sort()->values()->all());
            self::assertSame([$row->pushed_at], $tags[$row->uuid]->pluck('pushed_at')->unique()->all());
            self::assertNotNull($row->monitor_version, 'The monitoring version of the snapshot is stored.');
        }
    }

    /**
     * A worker reserves two jobs of the bulk before their mirror rows exist.
     *
     * Rejects: a batch that overwrites the reserved rows, leaves out the
     * others, or goes back to one statement per job.
     */
    public function test_rows_that_a_worker_created_first_stay_and_the_batch_is_stored(): void
    {
        $floor = (int) $this->q()->table('jobs')->max('id');
        $payloads = [];

        foreach (range(1, 40) as $n) {
            $payloads[$n] = self::rawPayload(strtolower((string) Str::uuid()), ['orreryGen' => sprintf('%032d', $n), 'tags' => ["tag:{$n}"]]);
            $ids[$n] = (int) $this->q()->table('jobs')->insertGetId(['queue' => 'default', 'payload' => $payloads[$n], 'attempts' => 0, 'reserved_at' => null, 'available_at' => time(), 'created_at' => time()]);
        }

        $before = [];

        foreach ([1, 23] as $n) {
            $reserved = Observation::fromPayload(Observation::RESERVE, $payloads[$n], self::QUEUE, 'default', ['jobId' => $ids[$n], 'attempt' => 1, 'instrumented' => true]);
            self::assertNotNull($reserved);
            self::assertTrue($this->app->make(JobStore::class)->observe($reserved)->applied);
            $before[$n] = (array) $this->rowOrFail(self::uuidOf($payloads[$n]));
        }

        $this->statements = [];
        $work = $this->app->make(BulkResolver::class)->observe(self::QUEUE, 'default', array_values($payloads), $floor);
        self::assertNotNull($work);
        $work();

        self::assertSame(40, $this->mirrorCount());
        self::assertSame(40, $this->mirror()->table('orrery_job_tags')->count());
        self::assertLessThan(40, count($this->statements), 'Row by row, 40 jobs with a tag take about 200.');

        foreach ($payloads as $n => $payload) {
            $row = $this->rowOrFail(self::uuidOf($payload));
            self::assertSame($ids[$n], (int) $row->job_id);

            if (isset($before[$n])) {
                self::assertSame('reserved', $row->status);
                self::assertSame([$before[$n]['reserved_at'], $before[$n]['attempts']], [$row->reserved_at, $row->attempts]);
                self::assertSame([$before[$n]['pushed_at']], $this->mirror()->table('orrery_job_tags')->where('job_uuid', $row->uuid)->pluck('pushed_at')->all());
            } else {
                self::assertSame('pending', $row->status);
                self::assertFalse((bool) $row->job_id_unresolved);
            }
        }
    }

    /**
     * Rejects: a failed tag insert that leaves jobs without tags, or loses the batch.
     */
    #[DataProvider('tagInsertErrors')]
    public function test_a_failed_tag_insert_stores_the_batch_row_by_row(Throwable $error, bool $reported): void
    {
        $failed = false;
        $this->app->make(PackageSession::class)->mirror()->beforeExecuting(static function (string $sql) use (&$failed, $error): void {
            if (! $failed && str_contains($sql, 'orrery_job_tags')) {
                $failed = true;

                throw $error;
            }
        });

        Exceptions::fake();
        $this->bulk(array_fill(0, 5, new TaggedBudgetJob));

        self::assertTrue($failed);
        $reported ? Exceptions::assertReportedCount(1) : Exceptions::assertNothingReported();
        self::assertSame($reported ? 1 : 0, self::dropped(), 'An error that one row can cause is that row\'s to report.');
        self::assertCount(5, $this->assertPendingParity());
        self::assertSame(5 * count(TaggedBudgetJob::TAGS), $this->mirror()->table('orrery_job_tags')->count());
    }

    /**
     * @return array<string, array{Throwable, bool}>
     */
    public static function tagInsertErrors(): array
    {
        $deadlock = new PDOException('SQLSTATE[40001]: Serialization failure');
        (new ReflectionProperty(Exception::class, 'code'))->setValue($deadlock, '40001');

        return [
            'a deadlock' => [new QueryException('testing', 'insert into orrery_job_tags', [], $deadlock), false],
            'an unexpected error' => [new RuntimeException('tag insert refused'), true],
        ];
    }

    /**
     * Two publications of one uuid whose generations differ only by case; the
     * row is of the second one.
     *
     * Rejects: a resolution that tries only the first publication, or takes one generation for the other.
     */
    public function test_the_row_of_a_later_publication_gets_its_own_job(): void
    {
        $uuid = strtolower((string) Str::uuid());
        $floor = (int) $this->q()->table('jobs')->max('id');
        $payloads = [];

        foreach (['UP', 'up'] as $n) {
            $payloads[] = $payload = self::rawPayload($uuid, ['orreryGen' => $n]);
            $ids[] = (int) $this->q()->table('jobs')->insertGetId(['queue' => 'default', 'payload' => $payload, 'attempts' => 0, 'reserved_at' => null, 'available_at' => time(), 'created_at' => time()]);
        }

        $push = Observation::fromPayload(Observation::BULK_PUSH, $payloads[1], self::QUEUE, 'default', ['instrumented' => true, 'bulkFloor' => $floor]);
        self::assertNotNull($push);
        self::assertTrue($this->app->make(JobStore::class)->observe($push)->applied);

        $work = $this->app->make(BulkResolver::class)->observe(self::QUEUE, 'default', $payloads, $floor);
        self::assertNotNull($work);
        $work();

        self::assertSame(['up', $ids[1]], [$this->rowOrFail($uuid)->cycle_gen, (int) $this->rowOrFail($uuid)->job_id]);
    }

    /**
     * Rejects: tag rows of an ignored insert, written to the job of the insert before it.
     */
    public function test_an_ignored_insert_adds_no_tags_to_the_row_that_exists(): void
    {
        [$repeated, $other] = [strtolower((string) Str::uuid()), strtolower((string) Str::uuid())];
        $generation = str_repeat('a', 32);
        $payloads = [
            self::rawPayload($repeated, ['orreryGen' => $generation]),
            self::rawPayload($repeated, ['orreryGen' => $generation, 'tags' => ['watched']]),
            self::rawPayload($other, ['orreryGen' => str_repeat('b', 32), 'tags' => ['mine']]),
        ];

        $work = $this->app->make(BulkResolver::class)->observe(self::QUEUE, 'default', $payloads, 0);
        self::assertNotNull($work);
        $work();

        self::assertSame([[$other, 'mine']], $this->mirror()->table('orrery_job_tags')->get(['job_uuid', 'tag'])->map(static fn (object $row): array => [$row->job_uuid, $row->tag])->all());
        self::assertNull($this->rowOrFail($repeated)->monitor_version);
    }

    /**
     * Rejects: jobs without tags that a worker waits for behind the tag rows of other jobs.
     */
    public function test_jobs_without_tags_are_stored_before_the_transaction_of_the_tagged_ones(): void
    {
        $this->bulk([new TaggedBudgetJob, new BasicJob, new TaggedBudgetJob, new BasicJob]);

        self::assertSame(
            ['insert orrery_jobs', 'begin', 'insert orrery_jobs', 'insert orrery_job_tags', 'commit', 'update orrery_jobs'],
            array_values(array_filter($this->statements, static fn (string $statement): bool => ! str_starts_with($statement, 'select'))),
        );
        $this->assertPendingParity();
    }

    /**
     * Rejects: a generation of another producer in the SQL text, which a failure report shows.
     */
    public function test_the_resolving_update_binds_the_generations(): void
    {
        $uuid = strtolower((string) Str::uuid());
        $payload = self::rawPayload($uuid, ['orreryGen' => 'leak-1']);
        $floor = (int) $this->q()->table('jobs')->max('id');
        $id = (int) $this->q()->table('jobs')->insertGetId(['queue' => 'default', 'payload' => $payload, 'attempts' => 0, 'reserved_at' => null, 'available_at' => time(), 'created_at' => time()]);
        $sql = [];
        PackageStatements::listen($this->app, static function (string $kind, string $statement) use (&$sql): void {
            $sql[] = $statement;
        });

        $work = $this->app->make(BulkResolver::class)->observe(self::QUEUE, 'default', [$payload], $floor);
        self::assertNotNull($work);
        $work();

        self::assertSame($id, (int) $this->rowOrFail($uuid)->job_id);
        self::assertStringNotContainsString('leak-1', implode("\n", $sql));
    }

    /**
     * Rejects: a resolution that uses the generation of a later, ignored insert of the same uuid.
     */
    public function test_a_repeated_uuid_resolves_the_row_of_its_first_insert(): void
    {
        $uuid = strtolower((string) Str::uuid());
        $floor = (int) $this->q()->table('jobs')->max('id');
        $payloads = [];

        foreach (['a', 'b'] as $n) {
            $payloads[] = $payload = self::rawPayload($uuid, ['orreryGen' => str_repeat($n, 32)]);
            $ids[] = (int) $this->q()->table('jobs')->insertGetId(['queue' => 'default', 'payload' => $payload, 'attempts' => 0, 'reserved_at' => null, 'available_at' => time(), 'created_at' => time()]);
        }

        $work = $this->app->make(BulkResolver::class)->observe(self::QUEUE, 'default', $payloads, $floor);
        self::assertNotNull($work);
        $work();

        $row = $this->rowOrFail($uuid);
        self::assertSame([str_repeat('a', 32), $ids[0]], [$row->cycle_gen, (int) $row->job_id]);
        self::assertFalse((bool) $row->job_id_unresolved);
    }

    /**
     * Rejects: a batch without a bound on its payload bytes, which passes a server's packet limit.
     */
    public function test_large_payloads_split_the_batches(): void
    {
        $payloads = [];

        foreach (range(1, 5) as $n) {
            $payloads[] = self::rawPayload(strtolower((string) Str::uuid()), ['orreryGen' => sprintf('%032d', $n), 'fill' => str_repeat('x', intdiv(BulkResolver::BATCH_BYTES, 2) - 1_000)]);
        }

        $this->statements = [];
        $work = $this->app->make(BulkResolver::class)->observe(self::QUEUE, 'default', $payloads, 0);
        self::assertNotNull($work);
        $work();

        self::assertSame(5, $this->mirrorCount());
        self::assertSame(3, array_count_values($this->statements)['insert orrery_jobs'], 'Two payloads of half the limit share an insert.');
    }

    /**
     * @return list<string>
     */
    private function kinds(): array
    {
        $kinds = array_values(array_unique($this->statements));
        sort($kinds);

        return $kinds;
    }

    private function onSqlite(): bool
    {
        return $this->testEnvironment()->driver === 'sqlite';
    }
}
