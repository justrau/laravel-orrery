<?php

declare(strict_types=1);

namespace Justrau\Orrery\Tests\Feature\Operations;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Justrau\Orrery\Failures\GroupKey;
use Justrau\Orrery\Retry\ForgetAllRecords;
use Justrau\Orrery\Runtime\Hooks;
use Justrau\Orrery\Storage\Clock;
use Justrau\Orrery\Storage\CommittedReads;
use Justrau\Orrery\Storage\LockedChunks;
use Justrau\Orrery\Storage\PackageSession;
use Justrau\Orrery\Tests\Support\FreshSchema;
use Justrau\Orrery\Tests\Support\TestEnvironment;
use Justrau\Orrery\Tests\TestCase;

/**
 * The count window of orrery:forget --all: a failure whose id is allocated
 * before the preview reads its bound, but which commits only after the
 * preview counted, is either counted or left out of the walk, never
 * deleted uncounted.
 *
 * On MySQL, MariaDB and Postgres the failure is written in an open
 * transaction of a connection of the test (another session than the
 * package's), and that transaction commits only when the preview waits for
 * it (the hook point `committed_reads.waiting`), else right after the
 * preview. On SQLite (one writer, so no window) it commits before the
 * preview, and the preview sends no statement of the other engines.
 */
#[FreshSchema]
final class ForgetAllCountWindowTest extends TestCase
{
    use ForgetFixtures;

    private const WAITING = CommittedReads::WAITING;

    private ?Connection $open = null;

    private bool $waited = false;

    /** @var list<string> */
    private array $statements = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpForgets();
        // Two rows per locking read on MySQL and MariaDB: the open record or failure is in the second chunk.
        $this->app->make(CommittedReads::class)->useChunkRowsForTesting(2);
    }

    protected function tearDown(): void
    {
        if ($this->open !== null) {
            $this->open->rollBack();
            $this->open = null;
        }

        parent::tearDown();
    }

    /**
     * Rejects: a preview that counts the failed table up to its MAX(id) while a record with a smaller id is still
     * uncommitted: the walk deletes that record (provider-only, by its exact id and uuid) although the count left
     * it out. On MySQL and MariaDB the count reads chunks of two records, and the open record is the first of
     * the second chunk: a next chunk that starts at (not after) the last record of the one before counts it twice,
     * and a chunk that is left out after its conflict misses the open record and the newest one.
     * Would still pass: a walk that skipped records the count did not see by some other means (the count
     * and the deletes would then agree without the preview waiting); the assertion that it waited rejects that.
     */
    public function test_forget_all_of_a_failed_table_deletes_only_counted_records(): void
    {
        $counted = [$this->providerOnly(), $this->providerOnly()];
        $late = $this->beginRecord();
        // A later record commits through another session (on a server engine): the bound (MAX(id)) is above the
        // open one. On SQLite the package session of a host file is read-only, and nothing is open.
        $counted[] = $this->providerOnly($this->races() ? $this->packageSession() : null);
        self::assertGreaterThan($late[0], max(array_column($counted, 0)));

        $preview = $this->preview();
        $report = $this->forgetAll()->run(null, null, $preview['bound']);

        self::assertSame([ForgetAllRecords::DONE, 0, $preview['count'], []], [$report['result'], $report['deleted'], $report['provider_only'], $report['skipped']], 'the walk deletes as many records as the preview counted');
        self::assertSame(4, $preview['count'], 'the record that committed during the count is counted');
        self::assertNull($this->record($late[0], $late[1]));
        $this->assertEngineReads();
    }

    /**
     * Rejects: a null-failer preview that counts the failed mirror rows while a failure with an occurrence id below
     * the bound is still uncommitted: the walk deletes that row (the only copy of its payload) although the count
     * left it out. On MySQL and MariaDB the count reads chunks of two rows by (failed_at, id); the open failure
     * is the second row of the first chunk, and the third row is a chunk of its own.
     * Would still pass: an occurrence bound read after the count (the late row is then inside it and
     * counted only because the commit came first); the assertion that the preview waited rejects that.
     */
    public function test_null_failer_forget_all_deletes_only_counted_rows(): void
    {
        $this->useNullFailerFor();
        $at = Clock::now() - 3600;
        $counted = [$this->seedFailure($at, 10_001), $this->seedFailure($at + 2, 10_002)];
        $late = $this->seedPending();
        $this->beginRowFailure($late, $at + 1);

        $preview = $this->preview();
        $report = $this->forgetAll()->run(null, null, $preview['bound']);

        self::assertSame([ForgetAllRecords::DONE, $preview['count'], []], [$report['result'], $report['deleted'], $report['skipped']], 'the walk deletes as many rows as the preview counted');
        self::assertSame(3, $preview['count'], 'the failure that committed during the count is counted');

        foreach ([...$counted, $late] as $uuid) {
            self::assertNull($this->row($uuid));
        }

        $this->assertEngineReads();
    }

    /**
     * Rejects, on MySQL and MariaDB: a whole-count limit on `orrery:forget --all` (no PHP time limit, an uncapped
     * count). The count of six records in chunks of two moves the clock 10 s per chunk, past the 20 s of a
     * request, and still counts them all.
     * Would still pass: a limit above 40 s (the count reads four chunks).
     */
    public function test_forget_all_counts_past_the_request_limit(): void
    {
        if (! in_array($this->testEnvironment()->driver, ['mysql', 'mariadb'], true)) {
            self::markTestSkipped('Only MySQL and MariaDB count in chunks.');
        }

        for ($index = 0; $index < 6; $index++) {
            $this->providerOnly();
        }

        Hooks::$callback = static function (string $point): void {
            if ($point === LockedChunks::CHUNK) {
                Clock::advanceMonotonicForTesting(10);
            }
        };

        self::assertSame(6, $this->preview()['count']);
    }

    /**
     * Rejects: `orrery:forget --all` that lets the failed count reach Laravel's renderer, or exits 0 (or deletes),
     * while a record below the bound stays uncommitted past the deadline.
     * Would still pass: a command that prints another one-line error and exits 1 (the text is checked loosely).
     */
    public function test_forget_all_exits_1_when_records_stay_locked(): void
    {
        if (! $this->races()) {
            self::markTestSkipped('SQLite has one writer: nothing below the bound stays uncommitted.');
        }

        // The deadline passes at the first wait (the monotonic clock moves, no sleep).
        Hooks::$callback = static function (string $point): void {
            if ($point === self::WAITING) {
                Clock::advanceMonotonicForTesting(CommittedReads::DEADLINE_SECONDS);
            }
        };
        $counted = $this->providerOnly();
        $this->primary()->beginTransaction();
        $this->open = $this->primary();
        $this->providerOnly($this->primary());
        $this->providerOnly($this->packageSession());

        $this->artisan('orrery:forget', ['--all' => true, '--force' => true])
            ->expectsOutputToContain('stayed locked')
            ->assertExitCode(1);

        self::assertNotNull($this->record($counted[0], $counted[1]), 'nothing is forgotten');
    }

    /**
     * The preview, recording the statements and committing the open failure
     * after it when the preview did not wait for it.
     *
     * @return array{result: string, code: ?string, message: ?string, count: int, bound: array{kind: string, id: int, at: ?string, occurrence: ?int}|null}
     */
    private function preview(): array
    {
        $this->statements = [];
        $recording = true;
        $this->app['events']->listen(QueryExecuted::class, function (QueryExecuted $query) use (&$recording): void {
            if ($recording) {
                $this->statements[] = strtolower($query->sql);
            }
        });

        try {
            $preview = $this->forgetAll()->preview();
        } finally {
            $recording = false;
            $this->commitFailure();
        }

        self::assertSame(ForgetAllRecords::DONE, $preview['result']);

        return $preview;
    }

    private function assertEngineReads(): void
    {
        if ($this->races()) {
            self::assertTrue($this->waited, 'the preview waited for the open failure');

            if (in_array($this->testEnvironment()->driver, ['mysql', 'mariadb'], true)) {
                $this->assertLockingReads();
            }

            return;
        }

        $sql = implode("\n", $this->statements);
        self::assertNotSame('', $sql);

        foreach (['pg_locks', 'for share', 'lock in share mode', 'set transaction'] as $fragment) {
            self::assertStringNotContainsString($fragment, $sql);
        }
    }

    /**
     * MySQL and MariaDB: the count reads in chunks (at least two here), each
     * with the engine's NOWAIT shared lock in a READ COMMITTED transaction of
     * its own (the isolation statement comes right before it).
     */
    private function assertLockingReads(): void
    {
        $clause = $this->testEnvironment()->driver === 'mariadb' ? 'lock in share mode nowait' : 'for share nowait';
        $reads = 0;

        foreach ($this->statements as $index => $sql) {
            if (! str_contains($sql, 'nowait')) {
                continue;
            }

            self::assertStringEndsWith($clause, $sql);
            self::assertSame('set transaction isolation level read committed', $this->statements[$index - 1] ?? null, 'each chunk has its own READ COMMITTED transaction');
            $reads++;
        }

        self::assertGreaterThanOrEqual(2, $reads, 'the count reads in chunks of two rows');
    }

    private function races(): bool
    {
        return $this->testEnvironment()->driver !== 'sqlite';
    }

    /**
     * The package session of the failed-record connection: a session of its
     * own on a server engine (autocommit), the connection itself on SQLite.
     */
    private function packageSession(): Connection
    {
        return $this->app->make(PackageSession::class)->for(TestEnvironment::PRIMARY);
    }

    /**
     * A provider-only failed record (no mirror row names it): id and uuid.
     *
     * @return array{0: int, 1: string}
     */
    private function providerOnly(?Connection $connection = null): array
    {
        $uuid = (string) Str::uuid();
        $id = (int) ($connection ?? $this->primary())->table('failed_jobs')->insertGetId([
            'uuid' => $uuid, 'connection' => 'database', 'queue' => 'default',
            'payload' => (string) json_encode(['uuid' => $uuid, 'job' => 'x', 'data' => []]), 'exception' => 'provider-only', 'failed_at' => Carbon::now(),
        ]);

        return [$id, $uuid];
    }

    /**
     * A provider-only record inserted in an open transaction of the test's
     * primary connection (committed at once on SQLite).
     *
     * @return array{0: int, 1: string}
     */
    private function beginRecord(): array
    {
        $writer = $this->primary();
        $this->begin($writer);

        return $this->providerOnly($writer);
    }

    /**
     * A failure of $uuid as JobStore writes it: the row turns failed, then
     * the history insert allocates the occurrence id, then the row takes it;
     * in an open transaction of the test's mirror connection.
     */
    private function beginRowFailure(string $uuid, float $at): void
    {
        $writer = $this->mirror();
        $this->begin($writer);
        $time = Clock::toDecimal($at);
        $writer->table('orrery_jobs')->where('uuid', $uuid)->update([
            'status' => 'failed', 'failed_at' => $time, 'finished_at' => $time, 'updated_at' => $time,
            'exception_class' => 'RuntimeException', 'exception_message' => 'late failure',
            'failure_key' => GroupKey::of('RuntimeException', 'late failure', 'App\\Jobs\\Seeded'),
        ]);
        $occurrence = (int) $writer->table('orrery_job_history')->insertGetId([
            'job_uuid' => $uuid, 'cycle' => 1, 'attempt' => 1, 'event' => 'failed', 'occurred_at' => $time,
            'exception_class' => 'RuntimeException', 'exception_message' => 'late failure',
        ]);
        $writer->table('orrery_jobs')->where('uuid', $uuid)->update(['occurrence_id' => $occurrence]);
        self::assertLessThan(10_001, $occurrence, 'the late occurrence id is below the bound of the seeded failures');
    }

    private function begin(Connection $writer): void
    {
        if (! $this->races()) {
            return;
        }

        $writer->beginTransaction();
        $this->open = $writer;
        Hooks::$callback = function (string $point): void {
            if ($point === self::WAITING && $this->open !== null) {
                $this->waited = true;
                $this->commitFailure();
            }
        };
    }

    private function commitFailure(): void
    {
        if ($this->open !== null) {
            $open = $this->open;
            $this->open = null;
            $open->commit();
        }
    }

    private function seedFailure(float $at, int $occurrence): string
    {
        $time = Clock::toDecimal($at);

        return $this->insertRow([
            'status' => 'failed', 'occurrence_id' => $occurrence,
            'exception_class' => 'RuntimeException', 'exception_message' => 'seeded failure',
            'failure_key' => GroupKey::of('RuntimeException', 'seeded failure', 'App\\Jobs\\Seeded'),
            'failed_at' => $time, 'finished_at' => $time, 'updated_at' => $time,
        ]);
    }

    private function seedPending(): string
    {
        return $this->insertRow(['status' => 'reserved', 'occurrence_id' => null]);
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function insertRow(array $columns): string
    {
        $uuid = (string) Str::uuid();
        $time = Clock::toDecimal(Clock::now() - 7200);
        $this->mirror()->table('orrery_jobs')->insert(array_merge([
            'uuid' => $uuid, 'connection' => 'database', 'queue' => 'default', 'name' => 'App\\Jobs\\Seeded', 'type' => 'job',
            'payload' => json_encode(['uuid' => $uuid, 'displayName' => 'App\\Jobs\\Seeded', 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'attempts' => 1, 'data' => []]),
            'payload_bytes' => 100, 'pushed_at' => $time, 'updated_at' => $time,
        ], $columns));

        return $uuid;
    }
}
