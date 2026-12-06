<?php

namespace Justrau\Orrery\Http\Lists;

/**
 * A count that stops at a cap: `SELECT COUNT(*) FROM
 * (SELECT 1 … ORDER BY <the range's order> LIMIT cap + 1)` on the list's
 * access path, so a count reads at most cap + 1 index entries per range. The
 * ORDER BY is the index order: without it Postgres reads a large range with
 * a sequential scan until the LIMIT, past cap + 1 rows. A count above the
 * cap answers `{count: cap, at_least: true}`. Merged ranges are counted one
 * by one and summed, and the sum is capped again.
 *
 * With a locking clause (Storage\CommittedReads on MySQL and MariaDB), the
 * inner read takes it and runs alone, and PHP counts its cap + 1 rows: the
 * locking clause stays on a plain SELECT of the index range, never inside a
 * derived table.
 */
final class CappedCount
{
    /**
     * @param  list<ListRange>  $ranges
     * @param  string|null  $lock  a locking clause of the inner read
     * @return array{count: int, at_least: bool}
     */
    public static function of(array $ranges, int $cap, ?string $lock = null): array
    {
        $total = 0;

        foreach ($ranges as $range) {
            $inner = $range->query()->selectRaw('1');

            if ($range->nullOrder) {
                $inner->whereNull($range->order);
            }

            $range->bound($inner, null, true);

            $range->orderBy($inner, 'asc')->limit($cap + 1);
            $count = $lock === null
                ? (int) $inner->newQuery()->fromSub($inner, 'capped_rows')->count()
                : count($inner->lock($lock)->get()->all());
            $total += $count;

            if ($total > $cap) {
                break;
            }
        }

        return self::capped($total, $cap, false);
    }

    /**
     * @return array{count: int, at_least: bool}
     */
    public static function capped(int $count, int $cap, bool $atLeast): array
    {
        return $count > $cap ? ['count' => $cap, 'at_least' => true] : ['count' => $count, 'at_least' => $atLeast];
    }
}
