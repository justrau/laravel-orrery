<?php

namespace Justrau\Orrery\Observation;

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

    /** Whether $generation has the form of new(): no other string that a collation takes for the same one has it. */
    public static function isOwn(string $generation): bool
    {
        return preg_match('/^[0-9a-f]{32}$/D', $generation) === 1;
    }
}
