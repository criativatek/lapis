<?php

namespace App\Services\Ai\Budget;

/**
 * A driver whose single `complete()` may be billed for more than one model or
 * more than one attempt.
 *
 * The budget reserves, BEFORE anything is sent, the most that one call could
 * cost. Each entry of the returned list is one attempt that may be charged, and
 * holds the models that could serve it; the reservation takes the dearest of
 * them per attempt and adds the attempts up. A driver that does not implement
 * this makes exactly one billable attempt with its configured model.
 */
interface DeclaresBillableAttempts
{
    /** @return non-empty-list<non-empty-list<string>> */
    public function billableAttempts(): array;
}
