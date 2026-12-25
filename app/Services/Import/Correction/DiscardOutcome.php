<?php

namespace App\Services\Import\Correction;

/**
 * What discarding an import achieved. The students' data always goes; the
 * uploaded file may outlive the request if the disk refused, and then the
 * prune retries it — which is what the teacher is told.
 */
final readonly class DiscardOutcome
{
    /**
     * @param  bool  $discarded  false only when the file had to go first and
     *                           did not: the row was left exactly as it was
     */
    public function __construct(public bool $fileRemoved, public bool $discarded = true) {}
}
