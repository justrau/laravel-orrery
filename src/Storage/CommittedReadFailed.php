<?php

namespace Justrau\Orrery\Storage;

use RuntimeException;

/**
 * A count of CommittedReads that could not see every row below its bound:
 * the writers did not end within the deadline, or the allocating table did
 * not resolve. The operator action acts on nothing.
 */
final class CommittedReadFailed extends RuntimeException
{
    public static function timedOut(): self
    {
        return new self('Failures were still being written to the counted rows after '.CommittedReads::DEADLINE_SECONDS.' seconds, so the count could not be taken. Try again.');
    }
}
