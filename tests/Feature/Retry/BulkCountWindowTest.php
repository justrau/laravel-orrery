<?php

declare(strict_types=1);

namespace Justrau\Orrery\Tests\Feature\Retry;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Testing\TestResponse;
use Justrau\Orrery\Failures\GroupKey;
use Justrau\Orrery\Http\Bulk\BulkMembers;
use Justrau\Orrery\Http\Bulk\BulkRun;
use Justrau\Orrery\Http\Lists\CappedCount;
use Justrau\Orrery\Orrery;
use Justrau\Orrery\Storage\Clock;
use Justrau\Orrery\Storage\CommittedReads;
use Justrau\Orrery\Storage\LockedChunks;
use Justrau\Orrery\Tests\Controller\Fakes\User;

/**
 * The count window of a bulk run: a failure whose occurrence id is
 * allocated before the freeze reads MAX(occurrence_id), but which commits
 * only after the freeze counted, is either counted or left out of the run,
 * never acted on uncounted.
 *
 * On MySQL, MariaDB and Postgres the failure is written in an open
 * transaction of the test's own mirror connection (another session than the
 * package's), and that transaction commits only when the freeze waits for
 * it (the hook point `committed_reads.waiting`), else right after the
 * freeze. On SQLite (one writer, so no window) it commits before the freeze,
 * and the freeze sends no statement of the other engines.
 */
final class BulkCountWindowTest extends RetryTestCase
{
    private const APP_KEY = 'base64:UTyp33UhGolgzCK5CJmT+hNHcA+dJyp3+oINtX+VoPI=';

    private const WAITING = CommittedReads::WAITING;

    private const CLASS_NAME = 'App\\Jobs\\RaceJob';

    private int $seeded = 0;

    private ?Connection $open = null;

    private bool $waited = false;

    /** @var list<string> */
    private array $statements = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['config']->set('app.key', self::APP_KEY);
        Orrery::auth(static fn (): bool => true);
        Orrery::operateUsing(static fn (): bool => true);
        $this->useNullFailer();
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
     * Rejects: a freeze whose count misses a failure that commits during the count (the global MAX read first,
     * then the count): the run retries that failure too, so the run acts on one more member than the total and the
     * preview showed. The retry of a list with a queue counts on the index ranges (CappedCount).
     * Would still pass: a run that acts on the members in another order.
     */
    public function test_a_bulk_retry_acts_on_exactly_the_counted_members(): void
    {
        $at = Clock::now() - 3600;
        $counted = $this->seedFailures(3, ['queue' => 'race'], $at);
        $late = $this->seedPending(['queue' => 'race']);
        $this->beginFailure($late, $at + 1.5);

        $frozen = $this->frozen('retry', ['kind' => 'list', 'connection' => 'database', 'queue' => 'race']);
        $preview = array_column((array) $frozen->json('preview'), 'id');
        $pages = $this->runAll((string) $frozen->json('frozen.token'), null);
        $acted = $this->acted($pages);

        self::assertSame($frozen->json('frozen.total.count'), count($acted), 'the run acts on as many members as the freeze counted');
        self::assertSame(['count' => 4, 'at_least' => false], $frozen->json('frozen.total'), 'the failure that committed during the count is counted');
        self::assertSame($this->sorted([...$counted, $late]), $this->sorted($acted), 'the run acts on exactly the counted members');
        self::assertSame($this->sorted($acted), $this->sorted($preview), 'the preview showed every member the run acts on');
        $this->assertEngineReads();
    }

    /**
     * Rejects: the freeze of `orrery:retry --all` (no preview) whose count misses a failure that commits during
     * the count: with no preview read, only the count (CappedCount on the index ranges) can meet the late failure,
     * so a count without the locking read on MySQL and MariaDB, or without the wait on Postgres, leaves it out and
     * the run retries it anyway. The late failure sits between older and newer members.
     * Would still pass: a count that meets the late failure but answers "at least" (the total is exact here).
     */
    public function test_the_command_freeze_without_a_preview_counts_the_late_failure(): void
    {
        $at = Clock::now() - 3600;
        $older = $this->seedFailures(3, ['queue' => 'race'], $at);
        $newer = $this->seedFailures(30, ['queue' => 'race'], $at + 3);
        $late = $this->seedPending(['queue' => 'race']);
        $this->beginFailure($late, $at + 2.5);
        $runs = $this->app->make(BulkRun::class);

        try {
            $frozen = $this->recorded(static fn (): array => $runs->freeze(BulkRun::RETRY, ['kind' => 'list', 'connection' => 'database', 'queue' => 'race'], null, false));
        } finally {
            $this->commitFailure();
        }

        $acted = [];
        $after = null;

        for ($page = 0; $page < 10; $page++) {
            $result = $runs->run($frozen['frozen']['token'], $after, null, 'cli', 'cli');
            $acted = [...$acted, ...array_column(array_filter($result['results'], static fn (array $item): bool => $item['outcome'] === BulkRun::ACCEPTED), 'id')];
            $after = $result['next_after'];

            if ($result['done']) {
                break;
            }
        }

        self::assertSame($frozen['frozen']['total']['count'], count($acted), 'the run acts on as many members as the freeze counted');
        self::assertSame(['count' => 34, 'at_least' => false], $frozen['frozen']['total'], 'the failure that committed during the count is counted');
        self::assertSame([], $frozen['preview']);
        self::assertSame($this->sorted([...$older, $late, ...$newer]), $this->sorted($acted));
        $this->assertEngineReads();
    }

    /**
     * Rejects: a forget freeze whose exact total misses a failure that commits during the count: the run reaches
     * that failure first (it is the newest), takes one of the confirmed slots for it, and the oldest counted member
     * ends not_confirmed. The forget of a list with a class counts by a scan within the candidates (residual).
     * Would still pass: a run that forgets the late failure in a later run (it is then counted there).
     */
    public function test_a_bulk_forget_deletes_exactly_the_confirmed_members(): void
    {
        $at = Clock::now() - 3600;
        $counted = $this->seedFailures(3, ['name' => self::CLASS_NAME], $at);
        $late = $this->seedPending(['name' => self::CLASS_NAME]);
        $this->beginFailure($late, $at + 10);

        $frozen = $this->frozen('forget', ['kind' => 'list', 'class' => self::CLASS_NAME]);
        $total = (int) $frozen->json('frozen.total.count');
        $pages = $this->runAll((string) $frozen->json('frozen.token'), $total);
        $outcomes = array_count_values(array_merge(...array_map(static fn (array $page): array => array_column($page['results'], 'outcome'), $pages)));

        self::assertSame(['accepted' => $total], $outcomes, 'no counted member ends not_confirmed');
        self::assertSame(['count' => 4, 'at_least' => false], $frozen->json('frozen.total'), 'the failure that committed during the count is counted');
        self::assertSame($this->sorted([...$counted, $late]), $this->sorted($this->acted($pages)));
        self::assertSame(0, $this->mirror()->table('orrery_jobs')->where('name', self::CLASS_NAME)->count());
        $this->assertEngineReads();
    }

    /**
     * Rejects, on MySQL and MariaDB: a chunked count whose next chunk starts at (not after) the last row of the
     * one before (counted twice), or that ends its range after a chunk read again on a conflict (the late failure
     * sits in the second chunk of two rows, so its conflict is that chunk's), or that reads the range in one
     * chunk. On every engine: a count that misses the late failure.
     * Would still pass: chunks that take their locks in one transaction (the statements test checks that each
     * chunk has its own READ COMMITTED transaction).
     */
    public function test_a_count_of_several_chunks_counts_each_member_once_and_the_late_failure(): void
    {
        $this->app->make(CommittedReads::class)->useChunkRowsForTesting(2);
        $at = Clock::now() - 3600;
        // Newest first: newer (3), the late failure, older (2): chunks [n3, n2], [n1, late], [o2, o1].
        $older = $this->seedFailures(2, ['queue' => 'race'], $at);
        $newer = $this->seedFailures(3, ['queue' => 'race'], $at + 3);
        $late = $this->seedPending(['queue' => 'race']);
        $this->beginFailure($late, $at + 2.5);
        $runs = $this->app->make(BulkRun::class);

        try {
            $frozen = $this->recorded(static fn (): array => $runs->freeze(BulkRun::RETRY, ['kind' => 'list', 'connection' => 'database', 'queue' => 'race'], null, false));
        } finally {
            $this->commitFailure();
        }

        self::assertSame(['count' => 6, 'at_least' => false], $frozen['frozen']['total']);
        self::assertCount(6, [...$older, $late, ...$newer]);
        $this->assertEngineReads();

        if ($this->locks()) {
            self::assertGreaterThanOrEqual(4, count($this->lockingReads()), 'the count reads the range in chunks of two rows');
        }
    }

    /**
     * Rejects, on MySQL and MariaDB: a conflict deadline that bounds the whole chunked count. The count reads 26
     * chunks of two rows, each 0.5 s on the monotonic clock, so it outlasts the 5 s deadline (and stays below the
     * 20 s ceiling); nothing holds a lock, and the count still succeeds.
     * Would still pass: a whole-count deadline that is checked only on a conflict (the next test has one).
     */
    public function test_a_count_longer_than_the_deadline_succeeds_without_locks(): void
    {
        $this->slowChunks(0.5);
        $this->seedFailures(50, ['queue' => 'race'], Clock::now() - 3600);

        $frozen = $this->app->make(BulkRun::class)->freeze(BulkRun::RETRY, ['kind' => 'list', 'connection' => 'database', 'queue' => 'race'], null, false);

        self::assertSame(['count' => 50, 'at_least' => false], $frozen['frozen']['total']);
    }

    /**
     * Rejects, on MySQL and MariaDB: a deadline that starts with the count, not with a chunk's first conflict.
     * The clock moves 6 s at the first chunk read, so every conflict of the count comes more than the 5 s
     * deadline after its start (on MariaDB the first chunk can already meet the open failure); its writer
     * commits at the first conflict, so a per-chunk deadline reads the chunk again and counts it, and a
     * whole-count deadline answers 503.
     * Would still pass: a per-chunk deadline that never fails (the read_failed tests below reject that).
     */
    public function test_a_late_conflict_after_the_deadline_of_the_count_is_read_again(): void
    {
        $this->app->make(CommittedReads::class)->useChunkRowsForTesting(2);
        $this->onHook(static function (string $point): void {
            static $started = false;

            if ($point === LockedChunks::CHUNK && ! $started) {
                $started = true;
                Clock::advanceMonotonicForTesting(CommittedReads::DEADLINE_SECONDS + 1);
            }
        });
        $at = Clock::now() - 3600;
        $this->seedFailures(50, ['queue' => 'race'], $at);
        $late = $this->seedPending(['queue' => 'race']);
        $this->beginFailure($late, $at - 10);
        $runs = $this->app->make(BulkRun::class);

        try {
            $frozen = $runs->freeze(BulkRun::RETRY, ['kind' => 'list', 'connection' => 'database', 'queue' => 'race'], null, false);
        } finally {
            $this->commitFailure();
        }

        self::assertSame(['count' => 51, 'at_least' => false], $frozen['frozen']['total']);
        self::assertSame($this->races(), $this->waited);
    }

    /**
     * Rejects, on MySQL and MariaDB: a chunked count without a ceiling, or one that gives a raw 500. Each chunk
     * read is 10 s later on the monotonic clock and nothing holds a lock, so the second chunk passes the 20 s
     * ceiling: 503 `read_failed` with the reason.
     * Would still pass: a ceiling of 10 to 20 s (the clock moves 10 s per chunk).
     */
    public function test_a_count_that_passes_the_ceiling_answers_read_failed(): void
    {
        if (! $this->locks()) {
            self::markTestSkipped('Only MySQL and MariaDB count in chunks.');
        }

        $this->slowChunks(10);
        $this->seedFailures(6, ['queue' => 'race'], Clock::now() - 3600);

        $this->actingAs(new User)->postJson('/orrery/api/bulk/freeze', ['action' => 'retry', 'source' => ['kind' => 'list', 'connection' => 'database', 'queue' => 'race']])
            ->assertStatus(503)
            ->assertJsonPath('error', 'read_failed')
            ->assertJsonPath('message', 'The count could not be taken within 20 seconds. Narrow the selection, or try again.');
    }

    /**
     * Rejects, on MySQL and MariaDB: a whole-count limit on a command. `orrery:retry --all` has no PHP time
     * limit; its count moves the clock 10 s per chunk, past the 20 s of a request, and still succeeds.
     * Would still pass: a command limit above 40 s (the count reads four chunks).
     */
    public function test_the_retry_command_counts_past_the_request_limit(): void
    {
        if (! $this->locks()) {
            self::markTestSkipped('Only MySQL and MariaDB count in chunks.');
        }

        $this->slowChunks(10);
        $this->seedFailures(6, ['queue' => 'race'], Clock::now() - 3600);

        $this->artisan('orrery:retry', ['--all' => true, '--connection' => 'database', '--queue' => 'race', '--force' => true])
            ->assertExitCode(0);

        self::assertSame(0, $this->mirror()->table('orrery_jobs')->where('status', 'failed')->count(), 'every counted failure is retried');
    }

    /**
     * Rejects: a residual count (a class source: one scan) that reads `retrying` and `failed` side by side. The
     * retrying rows are dense and newer, so the scan reads the failed range (two rows) before the retrying range
     * reaches the oldest row; a retry of that row aborts there (retrying to failed, keys kept), and that count
     * sees it in neither range. With one scan per status, `retrying` first, the abort comes between them and the
     * row is counted. The run acts only on failed members: total minus held must cover them.
     * Would still pass: a count that reads the ranges side by side but counts a row twice anyway.
     */
    public function test_a_retry_aborted_during_a_residual_count_is_counted(): void
    {
        // A scan budget of 30: chunks of 10 rows when two ranges share a scan, 15 for one range.
        $this->app['config']->set('orrery.dashboard.search_candidates', 30);
        $at = Clock::now() - 3600;
        $operation = '0000000000000000000000000000abce';
        [$aborted] = $this->seedFailures(1, ['status' => 'retrying', 'operation_id' => $operation], $at);
        $failed = $this->seedFailures(2, [], $at + 50);
        $this->seedFailures(12, ['status' => 'retrying', 'operation_id' => $operation], $at + 100);
        $mirror = $this->mirror();
        $fetches = 0;
        $this->onHook(static function (string $point) use ($mirror, $aborted, &$fetches): void {
            static $done = false;
            $fetches += $point === BulkMembers::FETCH ? 1 : 0;

            // The third read (one scan: the second chunk of the retrying range), or between the two scans.
            if (! $done && ($fetches === 3 || $point === CappedCount::NEXT_RANGE)) {
                $done = true;
                $mirror->table('orrery_jobs')->where('uuid', $aborted)->update(['status' => 'failed', 'operation_id' => null]);
            }
        });
        $runs = $this->app->make(BulkRun::class);

        $frozen = $runs->freeze(BulkRun::RETRY, ['kind' => 'list', 'class' => self::CLASS_NAME], null, false);
        $acted = $this->runToEnd($runs, $frozen['frozen']['token']);

        self::assertSame($this->sorted([...$failed, $aborted]), $this->sorted($acted), 'the run retries the aborted row too');
        self::assertGreaterThanOrEqual(count($acted), $frozen['frozen']['total']['count'] - $frozen['held']['count'], 'the count includes every row the run acts on');
    }

    /**
     * Rejects: a count that reads the `failed` range before the `retrying` one. A retry aborts between the two
     * ranges (RetryFinalizer: retrying to failed, keys kept), so that count sees the row in neither range, and
     * the run then retries it uncounted. Read retrying first, the row is counted (twice: a harmless over-count).
     * The source of every failure has one range per status, on every engine.
     * Would still pass: a count that reads the ranges in the other order but counts a row twice anyway.
     */
    public function test_a_retry_aborted_between_the_ranges_of_the_count_is_counted(): void
    {
        $at = Clock::now() - 3600;
        $failed = $this->seedFailures(2, [], $at);
        [$aborted] = $this->seedFailures(1, ['status' => 'retrying', 'operation_id' => '0000000000000000000000000000abcd'], $at + 5);
        $mirror = $this->mirror();
        $this->onHook(static function (string $point) use ($mirror, $aborted): void {
            static $done = false;

            if ($point === CappedCount::NEXT_RANGE && ! $done) {
                $done = true;
                $mirror->table('orrery_jobs')->where('uuid', $aborted)->update(['status' => 'failed', 'operation_id' => null]);
            }
        });
        $runs = $this->app->make(BulkRun::class);

        $frozen = $runs->freeze(BulkRun::RETRY, ['kind' => 'list'], null, false);
        $acted = [];
        $after = null;

        for ($page = 0; $page < 10; $page++) {
            $result = $runs->run($frozen['frozen']['token'], $after, null, 'cli', 'cli');
            $acted = [...$acted, ...array_column(array_filter($result['results'], static fn (array $item): bool => $item['outcome'] === BulkRun::ACCEPTED), 'id')];
            $after = $result['next_after'];

            if ($result['done']) {
                break;
            }
        }

        self::assertSame($this->sorted([...$failed, $aborted]), $this->sorted($acted), 'the run retries the aborted row too');
        self::assertGreaterThanOrEqual(count($acted), $frozen['frozen']['total']['count'], 'the count includes every row the run acts on');
    }

    /**
     * Rejects: a freeze that acts (or answers 200) while a failure below its bound stays uncommitted past the
     * deadline, or that gives a raw 500 instead of 503 `read_failed` with the reason.
     * Would still pass: a deadline shorter than 5 s (the clock moves by exactly 5 s at the first wait).
     */
    public function test_a_freeze_whose_rows_stay_locked_answers_read_failed(): void
    {
        if (! $this->races()) {
            self::markTestSkipped('SQLite has one writer: nothing below the bound stays uncommitted.');
        }

        $this->expireAtFirstWait();
        $at = Clock::now() - 3600;
        $this->seedFailures(2, ['queue' => 'race'], $at);
        $late = $this->seedPending(['queue' => 'race']);
        $this->beginFailure($late, $at + 0.5, false);

        $this->actingAs(new User)->postJson('/orrery/api/bulk/freeze', ['action' => 'retry', 'source' => ['kind' => 'list', 'connection' => 'database', 'queue' => 'race']])
            ->assertStatus(503)
            ->assertJsonPath('error', 'read_failed')
            ->assertJsonPath('message', 'The count could not be taken: rows of the selection stayed locked for 5 seconds. Try again.');
    }

    /**
     * Rejects: `orrery:retry --all` that lets the failed count reach Laravel's renderer, or exits 0, while a
     * failure below the bound stays uncommitted past the deadline.
     * Would still pass: a command that prints another one-line error and exits 1 (the text is checked loosely).
     */
    public function test_the_retry_command_exits_1_when_rows_stay_locked(): void
    {
        if (! $this->races()) {
            self::markTestSkipped('SQLite has one writer: nothing below the bound stays uncommitted.');
        }

        $this->expireAtFirstWait();
        $at = Clock::now() - 3600;
        $this->seedFailures(2, ['queue' => 'race'], $at);
        $late = $this->seedPending(['queue' => 'race']);
        $this->beginFailure($late, $at + 0.5, false);

        $this->artisan('orrery:retry', ['--all' => true, '--connection' => 'database', '--queue' => 'race', '--force' => true])
            ->expectsOutputToContain('stayed locked')
            ->assertExitCode(1);
    }

    /**
     * The accepted member ids of a run to its end, in-process (as the command runs it).
     *
     * @return list<string>
     */
    private function runToEnd(BulkRun $runs, string $token): array
    {
        $acted = [];
        $after = null;

        for ($page = 0; $page < 10; $page++) {
            $result = $runs->run($token, $after, null, 'cli', 'cli');
            $acted = [...$acted, ...array_column(array_filter($result['results'], static fn (array $item): bool => $item['outcome'] === BulkRun::ACCEPTED), 'id')];
            $after = $result['next_after'];

            if ($result['done']) {
                break;
            }
        }

        return array_map('strval', $acted);
    }

    /**
     * Chunks of two rows, each read $seconds later on the monotonic clock
     * (MySQL and MariaDB).
     */
    private function slowChunks(float $seconds): void
    {
        $this->app->make(CommittedReads::class)->useChunkRowsForTesting(2);
        $this->onHook(static function (string $point) use ($seconds): void {
            if ($point === LockedChunks::CHUNK) {
                Clock::advanceMonotonicForTesting($seconds);
            }
        });
    }

    /**
     * The conflict deadline passes at the first wait (the monotonic clock
     * moves by DEADLINE_SECONDS).
     */
    private function expireAtFirstWait(): void
    {
        $this->onHook(static function (string $point): void {
            if ($point === self::WAITING) {
                Clock::advanceMonotonicForTesting(CommittedReads::DEADLINE_SECONDS);
            }
        });
    }

    /**
     * The freeze, recording the package statements and committing the open
     * failure after it when the freeze did not wait for it.
     *
     * @param  array<string, mixed>  $source
     */
    private function frozen(string $action, array $source): TestResponse
    {
        try {
            $frozen = $this->recorded(fn (): TestResponse => $this->actingAs(new User)->postJson('/orrery/api/bulk/freeze', ['action' => $action, 'source' => $source]));
        } finally {
            $this->commitFailure();
        }

        return $frozen->assertOk();
    }

    /**
     * Runs $work and records the statements that reach QueryExecuted (TestCase
     * bridges the package statements; in-memory SQLite runs them on the
     * connection).
     *
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    private function recorded(\Closure $work): mixed
    {
        $this->statements = [];
        $recording = true;
        $this->app['events']->listen(QueryExecuted::class, function (QueryExecuted $query) use (&$recording): void {
            if ($recording) {
                $this->statements[] = strtolower($query->sql);
            }
        });

        try {
            return $work();
        } finally {
            $recording = false;
        }
    }

    /**
     * On a server engine the freeze waited for the open failure; on SQLite it
     * sent no statement of the server engines' waits.
     */
    private function assertEngineReads(): void
    {
        if ($this->races()) {
            self::assertTrue($this->waited, 'the freeze waited for the open failure');

            if ($this->locks()) {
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
     * MySQL and MariaDB: every member read of the freeze (a select of
     * orrery_jobs after the MAX(occurrence_id) read, other than the preview's
     * projection by ids) carries the engine's
     * NOWAIT shared lock, and each one runs in a READ COMMITTED transaction
     * of its own (the isolation statement comes right before it).
     */
    private function assertLockingReads(): void
    {
        $clause = $this->testEnvironment()->driver === 'mariadb' ? 'lock in share mode nowait' : 'for share nowait';
        $reads = 0;

        foreach ($this->statements as $index => $sql) {
            // Not the bound read, nor the preview's projection of members already read (by their ids).
            if (! str_starts_with($sql, 'select') || ! str_contains($sql, 'orrery_jobs') || str_contains($sql, 'max(') || str_contains($sql, '`id` in (')) {
                continue;
            }

            self::assertStringEndsWith($clause, $sql, 'a member read carries the NOWAIT shared lock');
            self::assertSame('set transaction isolation level read committed', $this->statements[$index - 1] ?? null, 'each member read has its own READ COMMITTED transaction');
            $reads++;
        }

        self::assertGreaterThan(0, $reads);
    }

    /**
     * @return list<string>
     */
    private function lockingReads(): array
    {
        return array_values(array_filter($this->statements, static fn (string $sql): bool => str_contains($sql, 'nowait')));
    }

    private function locks(): bool
    {
        return in_array($this->testEnvironment()->driver, ['mysql', 'mariadb'], true);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function runAll(string $token, ?int $confirmed): array
    {
        $pages = [];
        $after = null;

        do {
            $page = $this->actingAs(new User)->postJson('/orrery/api/bulk/run', ['token' => $token, 'after' => $after, 'confirmed_total' => $confirmed])->assertOk()->json();
            self::assertIsArray($page);
            $pages[] = $page;
            $after = $page['next_after'];
            self::assertLessThan(10, count($pages), 'the run ends');
        } while (! $page['done']);

        return $pages;
    }

    /**
     * The ids of the accepted members of every page.
     *
     * @param  list<array<string, mixed>>  $pages
     * @return list<string>
     */
    private function acted(array $pages): array
    {
        $ids = [];

        foreach ($pages as $page) {
            foreach ($page['results'] as $result) {
                if ($result['outcome'] === 'accepted') {
                    $ids[] = (string) $result['id'];
                }
            }
        }

        return $ids;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    private function races(): bool
    {
        return $this->testEnvironment()->driver !== 'sqlite';
    }

    /**
     * A failure of $uuid as JobStore writes it: the row turns failed, then
     * the history insert allocates the occurrence id, then the row takes it.
     * On a server engine it stays in an open transaction of the test's
     * mirror connection until the freeze waits for it (with $commit; else
     * until tearDown rolls it back).
     */
    private function beginFailure(string $uuid, float $at, bool $commit = true): void
    {
        $writer = $this->mirror();
        $time = Clock::toDecimal($at);
        $race = $this->races();

        if ($race) {
            $writer->beginTransaction();
            $this->open = $writer;
        }

        $writer->table('orrery_jobs')->where('uuid', $uuid)->update([
            'status' => 'failed', 'failed_at' => $time, 'finished_at' => $time, 'updated_at' => $time,
            'exception_class' => 'RuntimeException', 'exception_message' => 'late failure',
            'failure_key' => GroupKey::of('RuntimeException', 'late failure', self::CLASS_NAME),
        ]);
        $occurrence = (int) $writer->table('orrery_job_history')->insertGetId([
            'job_uuid' => $uuid, 'cycle' => 1, 'attempt' => 1, 'event' => 'failed', 'occurred_at' => $time,
            'exception_class' => 'RuntimeException', 'exception_message' => 'late failure',
        ]);
        $writer->table('orrery_jobs')->where('uuid', $uuid)->update(['occurrence_id' => $occurrence]);
        self::assertLessThan(10_000, $occurrence, 'the late occurrence id is below the bound of the seeded failures');

        if ($race && $commit) {
            $this->onHook(function (string $point): void {
                if ($point === self::WAITING && $this->open !== null) {
                    $this->waited = true;
                    $this->commitFailure();
                }
            });
        }
    }

    private function commitFailure(): void
    {
        if ($this->open !== null) {
            $open = $this->open;
            $this->open = null;
            $open->commit();
        }
    }

    /**
     * Seeds failed rows (the null failer's failures) one second apart,
     * occurrence ids from 10,001 up; returns their uuids.
     *
     * @param  array<string, mixed>  $columns
     * @return list<string>
     */
    private function seedFailures(int $count, array $columns, float $at): array
    {
        $uuids = [];

        for ($index = 0; $index < $count; $index++) {
            $time = Clock::toDecimal($at + $index);
            $uuid = $this->insertRow(array_merge([
                'status' => 'failed', 'occurrence_id' => 10_000 + $this->seeded + 1,
                'exception_class' => 'RuntimeException', 'exception_message' => 'seeded failure',
                'failure_key' => GroupKey::of('RuntimeException', 'seeded failure', self::CLASS_NAME),
                'failed_at' => $time, 'finished_at' => $time, 'updated_at' => $time,
            ], $columns));
            $uuids[] = $uuid;
        }

        return $uuids;
    }

    /**
     * A reserved row of the same source, before its failure.
     *
     * @param  array<string, mixed>  $columns
     */
    private function seedPending(array $columns): string
    {
        return $this->insertRow(['status' => 'reserved', 'occurrence_id' => null] + $columns);
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function insertRow(array $columns): string
    {
        $this->seeded++;
        $uuid = sprintf('00000000-0000-4000-8000-%012d', $this->seeded);
        $name = (string) ($columns['name'] ?? self::CLASS_NAME);
        $time = Clock::toDecimal(Clock::now() - 7200);
        $this->mirror()->table('orrery_jobs')->insert(array_merge([
            'uuid' => $uuid, 'connection' => 'database', 'queue' => 'default', 'name' => $name, 'type' => 'job',
            'payload' => json_encode(['uuid' => $uuid, 'displayName' => $name, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'attempts' => 1, 'data' => ['commandName' => $name]]),
            'payload_bytes' => 100, 'pushed_at' => $time, 'updated_at' => $time,
        ], $columns));

        return $uuid;
    }
}
