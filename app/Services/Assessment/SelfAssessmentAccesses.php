<?php

namespace App\Services\Assessment;

use App\Models\AcademicPeriod;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\SelfAssessment;
use App\Models\SelfAssessmentAccess;
use App\Models\SelfAssessmentStatus;
use App\Models\User;
use App\Support\Assessment\SelfAssessmentAccessCode;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The rules of the student's access to a self-assessment (§15), in one place for both sides:
 * the teacher who issues, revokes and reopens, and the public pages that let the student in.
 *
 * ONE ROW PER ENROLLMENT AND PERIOD (self_assessment_accesses), so there is at most one code in
 * use. Once that row exists the signed link handed out before it stops working, whatever state
 * the row is in.
 *
 * ANSWERED IS CLOSED. Once the current self-assessment has been saved — by the student or by the
 * teacher — the public side neither shows nor changes it, until the teacher reopens it.
 */
class SelfAssessmentAccesses
{
    /** How long a code stays valid from the moment it is issued. */
    public const LIFETIME_DAYS = 7;

    /**
     * How long after it expires a code is still kept (self-assessment-codes:prune erases it
     * then). The row stays either way.
     */
    public const EXPIRED_CODE_RETENTION_DAYS = 1;

    public function find(Enrollment $enrollment, AcademicPeriod $period): ?SelfAssessmentAccess
    {
        return SelfAssessmentAccess::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('academic_period_id', $period->id)
            ->first();
    }

    /**
     * The row behind a typed code, whichever organization it belongs to: the code is what
     * identifies the tenant, so none is resolved yet.
     */
    public function findByCode(string $code): ?SelfAssessmentAccess
    {
        return SelfAssessmentAccess::withoutGlobalScope('organization')
            ->where('code_hash', SelfAssessmentAccessCode::hash($code))
            ->first();
    }

    /**
     * When each of these students last saved the CURRENT self-assessment of the period — the one
     * of the class's active template. An answer under earlier criteria does not close the new one.
     * A missing key means «not answered».
     *
     * @param  iterable<int>  $enrollmentIds
     * @return array<int, CarbonInterface|null> by enrollment id
     */
    public function submissions(SchoolClass $class, AcademicPeriod $period, iterable $enrollmentIds): array
    {
        $answered = SelfAssessment::query()
            ->where('academic_period_id', $period->id)
            ->whereIn('enrollment_id', $enrollmentIds)
            ->where('status', '!=', SelfAssessmentStatus::Draft)
            ->whereHas('template', fn ($query) => $query->where('class_id', $class->id)->where('is_active', true))
            ->get(['enrollment_id', 'submitted_at']);

        $submissions = [];

        foreach ($answered as $selfAssessment) {
            $submissions[(int) $selfAssessment->enrollment_id] = $selfAssessment->submitted_at;
        }

        return $submissions;
    }

    /**
     * Whether the public side is closed for this student: answered, and not reopened since.
     */
    public function isClosed(SchoolClass $class, AcademicPeriod $period, Enrollment $enrollment, ?SelfAssessmentAccess $access): bool
    {
        $submissions = $this->submissions($class, $period, [$enrollment->id]);

        return array_key_exists($enrollment->id, $submissions)
            && ! ($access?->isReopenedAfter($submissions[$enrollment->id]) ?? false);
    }

    /**
     * Whether this student may use the public pages at all: the class is not archived and the
     * enrollment accepts new assessments (E09: the student attends it, or has the exceptional
     * authorization). Otherwise nothing is shown, not even what was saved.
     */
    public function acceptsStudent(SchoolClass $class, Enrollment $enrollment): bool
    {
        return ! $class->isArchived() && $enrollment->acceptsNewAssessments();
    }

    /**
     * A new code for this student, replacing whatever there was. A reopening that nobody has
     * answered yet stays open: replacing a lost card does not close it.
     */
    public function issue(SchoolClass $class, AcademicPeriod $period, Enrollment $enrollment, User $actor): SelfAssessmentAccess
    {
        return $this->locked($class, fn (): SelfAssessmentAccess => $this->write($period, $enrollment, $actor, []));
    }

    /**
     * The teacher reopens an answered self-assessment. Nothing that was saved is touched: only
     * the access says it may be seen and changed again, with a new code.
     */
    public function reopen(SchoolClass $class, AcademicPeriod $period, Enrollment $enrollment, User $actor): SelfAssessmentAccess
    {
        return $this->locked($class, fn (): SelfAssessmentAccess => $this->write($period, $enrollment, $actor, ['reopened_at' => now()]));
    }

    /** The code stops working and is erased; the row stays, so the old signed link stays dead. */
    public function revoke(SchoolClass $class, AcademicPeriod $period, Enrollment $enrollment, User $actor): void
    {
        $this->locked($class, function () use ($period, $enrollment, $actor): void {
            SelfAssessmentAccess::query()->updateOrCreate(
                ['enrollment_id' => $enrollment->id, 'academic_period_id' => $period->id],
                [
                    'code_encrypted' => null,
                    'code_hash' => null,
                    'expires_at' => null,
                    'revoked_at' => now(),
                    'reopened_at' => null,
                    'created_by' => $actor->getKey(),
                ],
            );
        });
    }

    /** A save closes a reopening, whoever made it. */
    public function closeReopening(Enrollment $enrollment, AcademicPeriod $period): void
    {
        SelfAssessmentAccess::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('academic_period_id', $period->id)
            ->update(['reopened_at' => null]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function write(AcademicPeriod $period, Enrollment $enrollment, User $actor, array $attributes): SelfAssessmentAccess
    {
        do {
            $code = SelfAssessmentAccessCode::generate();
        } while ($this->findByCode($code) !== null);

        return SelfAssessmentAccess::query()->updateOrCreate(
            ['enrollment_id' => $enrollment->id, 'academic_period_id' => $period->id],
            [
                'code_encrypted' => $code,
                'code_hash' => SelfAssessmentAccessCode::hash($code),
                'expires_at' => now()->addDays(self::LIFETIME_DAYS),
                'revoked_at' => null,
                'created_by' => $actor->getKey(),
                ...$attributes,
            ],
        );
    }

    /**
     * Under the class's lock, the one a self-assessment is saved under: a code cannot be
     * replaced or reopened in the middle of a save.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function locked(SchoolClass $class, callable $callback): mixed
    {
        return DB::transaction(function () use ($class, $callback): mixed {
            SchoolClass::query()->whereKey($class->getKey())->lockForUpdate()->first();

            return $callback();
        });
    }
}
