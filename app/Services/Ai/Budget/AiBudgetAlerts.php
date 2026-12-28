<?php

namespace App\Services\Ai\Budget;

/**
 * Where the budget tells the platform administrator something. An interface so
 * that the AI core depends on nothing outside itself. No amounts are passed.
 */
interface AiBudgetAlerts
{
    public function thresholdReached(string $month, int $threshold): void;

    public function refusing(string $month): void;

    /** The exempt accounts crossed `$multiple` times their warning step. */
    public function exemptThresholdReached(string $month, int $multiple): void;
}
