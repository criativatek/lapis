<?php

namespace App\Services\Evidence\Followup;

use App\Models\AcademicYear;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * THE rule that turns «período / ano letivo / intervalo» in a query string
 * into a FollowupWindow — shared by the Registos consultation and by the
 * student's Evolução, so the two never read the same words differently.
 *
 * The period is the one in course when today falls inside one; otherwise none
 * is picked and the screen asks for a choice — never a wrong period chosen
 * silently, never the whole year. A period ULID that is not in the year's
 * timeline is a 404.
 *
 * `$keys` names the four query parameters (a page that already uses `period`
 * for something else passes its own).
 */
final class FollowupWindowResolver
{
    public const array DEFAULT_KEYS = ['mode' => 'mode', 'period' => 'period', 'from' => 'from', 'to' => 'to'];

    /**
     * @param  array{mode: string, period: string, from: string, to: string}  $keys
     */
    public static function resolve(Request $request, ?AcademicYear $year, array $keys = self::DEFAULT_KEYS): ResolvedFollowupWindow
    {
        $asked = self::text($request, $keys['mode']);
        $mode = in_array($asked, [RecordConsultationScope::MODE_RANGE, RecordConsultationScope::MODE_YEAR], true) ? $asked : RecordConsultationScope::MODE_PERIOD;
        $timeline = $year === null ? AssessmentPeriodTimeline::fromPeriods(collect()) : AssessmentPeriodTimeline::forYear($year->id);

        $invalid = [];
        $period = null;
        $periodIsCurrent = false;
        $from = null;
        $to = null;
        $window = null;

        if ($mode === RecordConsultationScope::MODE_PERIOD) {
            $periodUlid = self::text($request, $keys['period']);

            if ($periodUlid !== null) {
                $period = $timeline->findByUlid($periodUlid);
                abort_if($period === null, 404);
            } else {
                $period = $timeline->periodOn(CarbonImmutable::today());
                $periodIsCurrent = $period !== null;
            }

            $window = $period === null ? null : FollowupWindow::forPeriod($period, $timeline);
        } elseif ($mode === RecordConsultationScope::MODE_YEAR) {
            // The whole academic year selected — asked for, never assumed.
            $window = $year === null ? null : FollowupWindow::forYear($year, $timeline);
        } else {
            $from = self::date($request, $keys['from']);
            $to = self::date($request, $keys['to']);

            if ($from === null || $to === null) {
                $invalid['range'] = __('Indique a data inicial e a data final.');
            } elseif ($from->gt($to)) {
                $invalid['range'] = __('A data inicial não pode ser posterior à data final.');
            } else {
                $window = FollowupWindow::forRange($from, $to);
            }
        }

        return new ResolvedFollowupWindow($mode, $timeline, $period, $periodIsCurrent, $from, $to, $window, $invalid);
    }

    private static function text(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function date(Request $request, string $key): ?CarbonImmutable
    {
        $value = self::text($request, $key);

        if ($value === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);
        } catch (\Throwable) {
            return null;
        }

        return $date instanceof CarbonImmutable && $date->format('Y-m-d') === $value ? $date : null;
    }
}
