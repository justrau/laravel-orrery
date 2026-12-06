<?php

namespace Justrau\Orrery\Storage;

use RuntimeException;

/**
 * A count of CommittedReads that could not see every row below its bound:
 * rows of the selection stayed locked (Postgres: writers of the allocating
 * table stayed open) for the deadline, or the allocating table did not
 * resolve. The operator action acts on nothing.
 */
final class CommittedReadFailed extends RuntimeException
{
    public static function timedOut(): self
    {
        return new self('The count could not be taken: rows of the selection stayed locked for '.CommittedReads::DEADLINE_SECONDS.' seconds. Try again.');
    }
}
