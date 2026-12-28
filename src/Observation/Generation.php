<?php

namespace Justrau\Orrery\Observation;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\MySqlGrammar;

/**
 * The publication generation `orreryGen`: one random 128-bit
 * id per publication, as 32 lower-case hex characters.
 */
final class Generation
{
    public static function new(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Whether $generation has the form of new(). */
    public static function isOwn(string $generation): bool
    {
        return preg_match('/^[0-9a-f]{32}$/D', $generation) === 1;
    }

    /**
     * Guards a statement by the row's generation, byte for byte: on MySQL and
     * MariaDB the collation of the column folds case, and a generation can
     * come from another producer.
     */
    public static function guard(Builder $query, string $generation): Builder
    {
        $query->where('cycle_gen', $generation);

        return self::foldsCase($query)
            ? $query->whereRaw('CAST(cycle_gen AS BINARY) = CAST(? AS BINARY)', [$generation])
            : $query;
    }

    public static function foldsCase(Builder $query): bool
    {
        return $query->getGrammar() instanceof MySqlGrammar;
    }
}
