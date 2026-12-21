<?php

namespace App\Services\Evidence\Followup;

use App\Models\AcademicPeriod;
use Carbon\CarbonImmutable;

/**
 * What FollowupWindowResolver made of a query string: the mode asked for, the
 * year's period timeline, the period (and whether it is only the one in course
 * today), the dates, the window itself — `null` while nothing usable was
 * chosen — and the messages for values that could not be used.
 */
final class ResolvedFollowupWindow
{
    /**
     * @param  array<string, string|null>  $invalid  filter → message
     */
    public function __construct(
        public readonly string $mode,
        public readonly AssessmentPeriodTimeline $timeline,
        public readonly ?AcademicPeriod $period,
        public readonly bool $periodIsCurrent,
        public readonly ?CarbonImmutable $from,
        public readonly ?CarbonImmutable $to,
        public readonly ?FollowupWindow $window,
        public readonly array $invalid,
    ) {}
}
