<?php

namespace Justrau\Orrery\Monitoring;

use Justrau\Orrery\Workers\LiveWorkers;

/**
 * The lease of each queue of a jobs table that several queue connections
 * share, for one read (WaitTime::queueLeases()): the time after which a
 * worker that pops the queue can take a reservation again.
 *
 * - of(): the smallest retry_after of the table's connections whose
 *   workers pop the queue (`lease` POPPING, `popped_by` those connections
 *   in name order). Laravel's pop() takes a reservation back after the
 *   popping connection's own retry_after, so a connection that never pops
 *   the queue cannot take its jobs again. The poppers are every heartbeat
 *   row that the table still holds (LiveWorkers::held()), not only the
 *   listed live workers: a worker inside a long job writes no heartbeat. A
 *   heartbeat stores the connection's default queue for a worker without
 *   --queue (Heartbeats::subscribed()).
 * - The fallback is the smallest retry_after of the table (`lease` TABLE,
 *   `popped_by` empty), so an unknown popper never makes a queue look
 *   healthier: when the heartbeats could not be read (poppers null), when
 *   no worker of the table pops the queue, when a worker of the table has
 *   no queue list, and when a worker that pops the queue (or has no queue
 *   list) is on a connection that this process cannot resolve (its table
 *   and lease are unknown). A worker on a resolved connection of another
 *   table changes nothing.
 * - effective(): a mirror row keeps the connection that pushed it, not
 *   the one whose worker reserved it, so a reservation lasts at least its
 *   own connection's retry_after and at least the queue's lease:
 *   max(own, queue lease). The running count of the workload and the
 *   `reservation_expired` signal use it.
 *
 * @phpstan-import-type PopperRow from LiveWorkers
 */
final class QueueLeases
{
    public const POPPING = 'popping';

    public const TABLE = 'table';

    /** Laravel's DatabaseConnector default. */
    private const DEFAULT_RETRY_AFTER = 60;

    /**
     * @param  array<string, int>  $retryAfter  the retry_after of each resolved database queue connection (its queue object)
     * @param  array<string, list<string>>  $aliases  the connections on the jobs table of each resolved connection, itself included, in name order
     * @param  list<PopperRow>|null  $poppers  null: the heartbeats could not be read
     */
    public function __construct(
        private readonly array $retryAfter,
        private readonly array $aliases,
        private readonly ?array $poppers,
    ) {}

    /**
     * The lease of $queue on the jobs table of $connections (its aliases).
     *
     * @param  list<string>  $connections
     * @return array{retry_after: int, lease: string, popped_by: list<string>}
     */
    public function of(array $connections, string $queue): array
    {
        $fallback = ['retry_after' => $this->shortest($connections), 'lease' => self::TABLE, 'popped_by' => []];

        if ($this->poppers === null) {
            return $fallback;
        }

        $popping = [];

        foreach ($this->poppers as $worker) {
            $known = $worker->subscribed_queues !== [];

            if ($known && ! in_array($queue, $worker->subscribed_queues, true)) {
                continue;
            }

            if (in_array($worker->connection, $connections, true)) {
                if (! $known) {
                    return $fallback;
                }

                $popping[$worker->connection] = true;
            } elseif (! isset($this->retryAfter[$worker->connection])) {
                return $fallback;
            }
        }

        if ($popping === []) {
            return $fallback;
        }

        $names = array_map('strval', array_keys($popping));
        sort($names);

        return ['retry_after' => $this->shortest($names), 'lease' => self::POPPING, 'popped_by' => $names];
    }

    /**
     * The lease of $queue on the jobs table of $connection, or null when
     * this process cannot resolve $connection (its table is unknown).
     */
    public function forConnection(string $connection, string $queue): ?int
    {
        $aliases = $this->aliases[$connection] ?? null;

        return $aliases === null ? null : $this->of($aliases, $queue)['retry_after'];
    }

    /**
     * max($own, $queueLease): how long a reservation of a row whose own
     * connection has the lease $own stays with its worker; $own when the
     * queue's lease is unknown (null).
     */
    public static function effective(int $own, ?int $queueLease): int
    {
        return max($own, $queueLease ?? $own);
    }

    /**
     * @param  list<string>  $connections
     */
    private function shortest(array $connections): int
    {
        $values = [];

        foreach ($connections as $connection) {
            if (isset($this->retryAfter[$connection])) {
                $values[] = $this->retryAfter[$connection];
            }
        }

        return $values === [] ? self::DEFAULT_RETRY_AFTER : min($values);
    }
}
