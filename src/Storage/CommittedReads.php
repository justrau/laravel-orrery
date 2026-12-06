<?php

namespace Justrau\Orrery\Storage;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Justrau\Orrery\Runtime\Hooks;
use stdClass;

/**
 * The count of an operator action that is bounded by an id (the global
 * MAX(occurrence_id) of a bulk run, the failed-record id of
 * `orrery:forget --all`): a read that sees every row whose id was
 * allocated before the bound was read.
 *
 * MySQL, MariaDB and Postgres allocate an id when its row is written, not
 * when it commits. A failure can hold an id below the bound, uncommitted,
 * while the count runs; without this class the count misses it and the run
 * that follows acts on it. Ids allocated after the bound was read are
 * above it (sequences and auto-increment only grow), so only the writers
 * that are open at the bound read matter. The worker side is unchanged:
 * every wait here is on the operator side, and no worker waits for it.
 *
 * - **Postgres**: after the bound read, the virtual transactions that hold a
 *   granted RowExclusiveLock on the allocating table (pg_locks, this
 *   database, not this backend). Every writer that allocated an id below
 *   the bound took that lock before its nextval() and keeps it to its end,
 *   so it is one of them. The read polls pg_locks until none of them holds
 *   the lock (2 to 20 ms apart), then reads. It takes no lock: a worker
 *   never queues behind it, and it holds nothing that the tick could wait
 *   for. Writers that start later are not waited for.
 * - **MySQL and MariaDB (InnoDB)**: the reads take the locking clause
 *   (`FOR SHARE NOWAIT`; MariaDB `LOCK IN SHARE MODE NOWAIT`) in one READ
 *   COMMITTED transaction. A failure updates its job row to `failed` before
 *   its history insert allocates the occurrence id, and a failed-record
 *   insert holds its new record: an index entry in the read range that a
 *   writer still holds refuses the shared lock, and NOWAIT fails the read
 *   at once (MySQL 3572, MariaDB 1205). The transaction rolls back, and the
 *   read runs again after 2 to 20 ms. READ COMMITTED takes record locks
 *   only, never gap locks, so no worker insert waits; a read that never
 *   waits is never part of a deadlock with the tick or a worker.
 * - **SQLite**: the read as it is. One writer holds the database, so an
 *   uncommitted id is above every committed one.
 *
 * When the writers are not done within DEADLINE_SECONDS, the read fails
 * with CommittedReadFailed: the caller acts on nothing.
 */
final class CommittedReads
{
    /** Before each pause of a read that waits for a writer (a test commits the writer here). */
    public const WAITING = 'committed_reads.waiting';

    /** The longest wait for the writers. */
    public const DEADLINE_SECONDS = 5;

    /** The pauses between two tries, in milliseconds (the last one repeats). */
    private const PAUSES_MS = [2, 5, 10, 20];

    /** The errors of a NOWAIT read that met a lock: MySQL ER_LOCK_NOWAIT, MariaDB ER_LOCK_WAIT_TIMEOUT. */
    private const LOCK_CONFLICTS = [3572, 1205];

    public function __construct(private readonly PackageTransaction $transactions) {}

    /**
     * Runs $read so that it sees every row of an id at or below a bound that
     * was read before this call. $allocating is the table whose inserts
     * allocate the ids (Postgres waits for its writers). $read gets the
     * locking clause to add to each read of the bounded rows (MySQL and
     * MariaDB), else null.
     *
     * @template T
     *
     * @param  Closure(?string): T  $read
     * @return T
     *
     * @throws CommittedReadFailed
     */
    public function run(Connection $session, string $allocating, Closure $read): mixed
    {
        return match ($session->getDriverName()) {
            'pgsql' => $this->afterWriters($session, $allocating, $read),
            'mysql', 'mariadb' => $this->locking($session, $read),
            default => $read(null),
        };
    }

    /**
     * @template T
     *
     * @param  Closure(?string): T  $read
     * @return T
     */
    private function afterWriters(Connection $session, string $table, Closure $read): mixed
    {
        $relation = $session->scalar('select to_regclass(?)::oid', [self::qualified($session, $table)]);

        if (! is_numeric($relation)) {
            throw new CommittedReadFailed("The table [{$table}] does not resolve, so the count cannot wait for its writers.");
        }

        $deadline = hrtime(true) + self::DEADLINE_SECONDS * 1_000_000_000;
        $writers = self::writers($session, (int) $relation);

        for ($try = 0; $writers !== []; $try++) {
            Hooks::reach(self::WAITING);

            if (hrtime(true) >= $deadline) {
                throw CommittedReadFailed::timedOut();
            }

            usleep(self::pause($try) * 1000);
            // Only the writers of the first read: a writer that started later allocates ids above the bound.
            $writers = array_intersect_key($writers, self::writers($session, (int) $relation));
        }

        return $read(null);
    }

    /**
     * The virtual transactions (other than this backend's) that hold a
     * granted RowExclusiveLock on the relation, as keys.
     *
     * @return array<string, true>
     */
    private static function writers(Connection $session, int $relation): array
    {
        $rows = $session->select(
            "select distinct virtualtransaction from pg_locks where locktype = 'relation'"
            .' and database = (select oid from pg_database where datname = current_database())'
            ." and relation = ? and mode = 'RowExclusiveLock' and granted and pid is distinct from pg_backend_pid()",
            [$relation],
        );
        $writers = [];

        foreach ($rows as $row) {
            if ($row instanceof stdClass && is_string($row->virtualtransaction ?? null)) {
                $writers[$row->virtualtransaction] = true;
            }
        }

        return $writers;
    }

    /**
     * The table as to_regclass() reads it: schema-qualified when the session
     * names a schema for it (a pooled session's map, a qualified name), else
     * resolved by the search path.
     */
    private static function qualified(Connection $session, string $table): string
    {
        [$schema, $name] = $session->getSchemaBuilder()->parseSchemaAndTable($table);
        $relation = self::quoted($session->getTablePrefix().$name);

        return is_string($schema) && $schema !== '' ? self::quoted($schema).'.'.$relation : $relation;
    }

    private static function quoted(string $name): string
    {
        return '"'.str_replace('"', '""', $name).'"';
    }

    /**
     * @template T
     *
     * @param  Closure(?string): T  $read
     * @return T
     */
    private function locking(Connection $session, Closure $read): mixed
    {
        $clause = $session instanceof MySqlConnection && $session->isMaria() ? 'lock in share mode nowait' : 'for share nowait';
        $deadline = hrtime(true) + self::DEADLINE_SECONDS * 1_000_000_000;

        for ($try = 0; ; $try++) {
            try {
                if ($this->transactions->active($session)) {
                    // Inside the caller's transaction: its isolation; a NOWAIT error ends the statement only.
                    return $read($clause);
                }

                // Record locks only, no gap locks; for the next transaction only.
                $session->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');

                return $this->transactions->run($session, static fn (): mixed => $read($clause));
            } catch (QueryException $error) {
                if (! in_array((int) ($error->errorInfo[1] ?? 0), self::LOCK_CONFLICTS, true)) {
                    throw $error;
                }

                Hooks::reach(self::WAITING);

                if (hrtime(true) >= $deadline) {
                    throw CommittedReadFailed::timedOut();
                }

                usleep(self::pause($try) * 1000);
            }
        }
    }

    private static function pause(int $try): int
    {
        return self::PAUSES_MS[min($try, count(self::PAUSES_MS) - 1)];
    }
}
