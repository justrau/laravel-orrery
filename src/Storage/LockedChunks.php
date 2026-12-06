<?php

namespace Justrau\Orrery\Storage;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Justrau\Orrery\Runtime\Hooks;

/**
 * The locking reads of one CommittedReads::run() on MySQL and MariaDB: each
 * read is one chunk of at most ROWS rows with the NOWAIT shared-lock clause,
 * in a READ COMMITTED transaction of its own. A chunk that meets a row lock
 * (error 3572 on MySQL, 1205 on MariaDB) is rolled back and read again, the
 * same chunk only, after 2 to 20 ms, until the run's deadline. So the run
 * holds the shared locks of one chunk at a time, for that one read, and PHP
 * holds the rows of one chunk.
 */
final class LockedChunks
{
    /** The most rows of one locking read. */
    public const ROWS = 1000;

    /** The pauses between two tries, in milliseconds (the last one repeats). */
    private const PAUSES_MS = [2, 5, 10, 20];

    /** The errors of a NOWAIT read that met a lock: MySQL ER_LOCK_NOWAIT, MariaDB ER_LOCK_WAIT_TIMEOUT. */
    private const LOCK_CONFLICTS = [3572, 1205];

    /**
     * @param  string  $clause  the locking clause of the engine
     * @param  int  $deadline  hrtime(true) after which a conflict fails the run
     * @param  int  $rows  the most rows of one read (ROWS; fewer only in tests)
     */
    public function __construct(
        private readonly Connection $session,
        private readonly PackageTransaction $transactions,
        public readonly string $clause,
        private readonly int $deadline,
        public readonly int $rows = self::ROWS,
    ) {}

    /**
     * One chunk: $read gets the locking clause, adds it to its one read, and
     * returns what it read (it runs again on a conflict, so it builds its
     * query inside).
     *
     * @template T
     *
     * @param  Closure(string): T  $read
     * @return T
     *
     * @throws CommittedReadFailed
     */
    public function read(Closure $read): mixed
    {
        for ($try = 0; ; $try++) {
            try {
                if ($this->transactions->active($this->session)) {
                    // Inside the caller's transaction: its isolation; a NOWAIT error ends the statement only.
                    return $read($this->clause);
                }

                // Record locks only, no gap locks; for the next transaction only.
                $this->session->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');

                return $this->transactions->run($this->session, fn (): mixed => $read($this->clause));
            } catch (QueryException $error) {
                if (! in_array((int) ($error->errorInfo[1] ?? 0), self::LOCK_CONFLICTS, true)) {
                    throw $error;
                }

                Hooks::reach(CommittedReads::WAITING);

                if (hrtime(true) >= $this->deadline) {
                    throw CommittedReadFailed::timedOut();
                }

                usleep(self::PAUSES_MS[min($try, count(self::PAUSES_MS) - 1)] * 1000);
            }
        }
    }
}
