<?php

namespace App\Services\Assessment;

use App\Models\AcademicPeriod;
use App\Models\InterimAssessment;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Assessment\AssessmentCutoff;
use App\Support\Assessment\InterimAssessmentException;
use Illuminate\Support\Carbon;

/**
 * Takes the photograph.
 *
 * NOTHING IS CALCULATED HERE. The state at the reference date comes from
 * BuildClassStatistics under a cutoff — the very same read model, the very same
 * numbers the teacher was looking at when they pressed the button. What this
 * adds is the act of keeping it, and the historical identity that makes it
 * still readable when the live configuration has moved on.
 *
 * WHY LABELS ARE COPIED ALONGSIDE IDS. A snapshot that stored only
 * `domain_id: 7` would render as a blank the day somebody renames domain 7, and
 * one that stored only «Leitura» could never be matched back to anything. Both
 * travel: the id is the canonical identity a later export maps from, the label
 * is what was on screen at the time (§15).
 *
 * The INOVAR code travels too. It is reference data and reference data changes —
 * so a grid produced from a November photograph in January must write the code
 * that November's band carried, not whatever the band carries now (§34).
 */
class CaptureInterimAssessment
{
    public function __construct(
        protected BuildClassStatistics $statistics,
        protected BuildStatisticsSnapshot $payloads,
    ) {}

    /**
     * @param  array{name?: string|null, note?: string|null}  $attributes
     */
    public function capture(
        SchoolClass $class,
        AcademicPeriod $period,
        Carbon $referenceDate,
        User $author,
        array $attributes = [],
    ): InterimAssessment {
        $this->guardTheDate($class, $period, $referenceDate);

        $cutoff = AssessmentCutoff::on($referenceDate);

        // ONE build, exactly as the screen does it.
        $statistics = $this->statistics->for($class, $period, $cutoff);
        $snapshot = $this->payloads->for($class, $period, $referenceDate, $statistics, $cutoff);

        return InterimAssessment::create([
            'class_id' => $class->id,
            'academic_period_id' => $period->id,
            'created_by' => $author->id,
            'name' => $this->nameFor($attributes['name'] ?? null, $class, $period),
            'reference_date' => $referenceDate->toDateString(),
            'note' => $attributes['note'] ?? null,
            'snapshot_version' => InterimAssessment::CURRENT_VERSION,
            'snapshot' => $snapshot,
            'snapshot_hash' => InterimAssessment::hashFor($snapshot),
            'created_at' => now(),
        ]);
    }

    /**
     * The date has to be a date this period actually contains.
     *
     * READ FROM THE PERIOD'S OWN starts_on/ends_on, never inferred from its
     * name: «1.º Semestre» says nothing about when it runs, and a school that
     * calls its periods something else would be silently mis-validated (§6).
     */
    protected function guardTheDate(SchoolClass $class, AcademicPeriod $period, Carbon $referenceDate): void
    {
        if ((int) $period->academic_year_id !== (int) $class->academic_year_id) {
            throw InterimAssessmentException::periodOutsideClass();
        }

        $date = $referenceDate->copy()->startOfDay();

        // Both are NOT NULL in the schema — a period without dates is not a
        // period, and the database says so.
        if ($date->lessThan($period->starts_on->copy()->startOfDay())) {
            throw InterimAssessmentException::beforePeriodStart($period);
        }

        if ($date->greaterThan($period->ends_on->copy()->endOfDay())) {
            throw InterimAssessmentException::afterPeriodEnd($period);
        }

        // A photograph of a moment that has not arrived would be a photograph of
        // nothing — and would look identical to today's, which is worse.
        if ($date->greaterThan(now()->endOfDay())) {
            throw InterimAssessmentException::inTheFuture();
        }
    }

    /**
     * The name to offer, which the teacher then confirms or replaces.
     *
     * «Avaliação intercalar — 1.º Semestre» the first time, «2.ª Avaliação
     * intercalar — 1.º Semestre» once there is already one in that period.
     * Counting what is already there rather than reading the date, because the
     * ordinal is about position among siblings and not about the calendar.
     *
     * A SUGGESTION AND NOTHING MORE. It is filled into an editable field and
     * saved only once somebody presses the button — a name generated behind a
     * teacher's back is one they never chose.
     */
    public function suggestedName(SchoolClass $class, AcademicPeriod $period): string
    {
        $existing = InterimAssessment::query()
            ->where('class_id', $class->id)
            ->where('academic_period_id', $period->id)
            ->count();

        return $existing === 0
            ? "Avaliação intercalar — {$period->label}"
            : ($existing + 1).".ª Avaliação intercalar — {$period->label}";
    }

    /** What the teacher typed, tidied — never silently replaced. */
    protected function nameFor(?string $given, SchoolClass $class, AcademicPeriod $period): string
    {
        $given = $given === null ? '' : trim(preg_replace('/\s+/u', ' ', $given) ?? '');

        // The form makes this required, so an empty name means the request did
        // not come through the form. Falling back to the suggestion is kinder
        // than refusing, and is exactly what the teacher was shown.
        return $given !== '' ? $given : $this->suggestedName($class, $period);
    }
}
