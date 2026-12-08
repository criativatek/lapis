<?php

namespace Tests\Feature\Classes;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\ScoreRefusal;
use App\Models\Student;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\CompleteCorrection;
use App\Services\Assessment\InstrumentCompleteness;
use App\Support\Assessment\CorrectionWorkflowException;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * E09 — recording the results of an assessment the student actually sat is not
 * a «new assessment». A former student's scores are accepted for an instrument
 * applied on or before the recorded exit date, and ONLY then: no exit date is
 * not provable, so the exceptional authorization is still required.
 */
class ScoresBeforeExitTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    private SchoolClass $class;

    private AcademicPeriod $period;

    private Enrollment $former;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();

        $this->inTenant(function (): void {
            $year = AcademicYear::factory()->recycle($this->organization)->create();
            $this->period = AcademicPeriod::factory()->recycle($this->organization)->for($year)->create();
            $subject = Subject::factory()->recycle($this->organization)->create();

            $this->class = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $year->id,
                'subject_id' => $subject->id,
            ]);
            $this->class->teachers()->attach($this->teacher, ['role' => 'owner']);

            $this->former = Enrollment::factory()->recycle($this->organization)->create([
                'class_id' => $this->class->id,
                'student_id' => Student::factory()->recycle($this->organization)->create()->id,
                'status' => 'left',
                'status_reason' => 'moved_class',
                'enrolled_on' => '2026-09-14',
                'left_on' => null,
            ]);
        });
    }

    private function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    /** @return array{0: Instrument, 1: InstrumentItem} */
    private function instrumentAppliedOn(string $date): array
    {
        return $this->inTenant(function () use ($date): array {
            $instrument = Instrument::factory()->recycle($this->organization)->create([
                'class_id' => $this->class->id,
                'academic_period_id' => $this->period->id,
                'status' => 'prepared',
                'applied_on' => $date,
            ]);

            return [$instrument, InstrumentItem::factory()->recycle($this->organization)->create([
                'instrument_id' => $instrument->id,
                'points_possible' => 10,
            ])];
        });
    }

    private function save(Instrument $instrument, InstrumentItem $item, float $points = 7.0): TestResponse
    {
        return $this->actingAs($this->teacher)->post("/instruments/{$instrument->ulid}/scores", ['cells' => [[
            'enrollment_id' => $this->former->id,
            'instrument_item_id' => $item->id,
            'result_state' => 'assessed',
            'lock_version' => 0,
            'points_earned' => $points,
        ]]]);
    }

    private function exitDateUrl(?Enrollment $enrollment = null): string
    {
        return "/classes/{$this->class->ulid}/students/".($enrollment ?? $this->former)->ulid.'/exit-date';
    }

    private function setExit(?string $date): void
    {
        $this->inTenant(fn () => $this->former->forceFill(['left_on' => $date])->save());
    }

    private function scoreCount(): int
    {
        return $this->inTenant(fn (): int => StudentItemScore::count());
    }

    // ------------------------------------------------------- the rule

    #[Test]
    public function without_an_exit_date_the_scores_are_refused_even_for_an_old_instrument(): void
    {
        [$instrument, $item] = $this->instrumentAppliedOn('2026-10-01');

        $this->save($instrument, $item)->assertSessionHasErrors('cells');

        $this->assertSame(0, $this->scoreCount());
        $this->inTenant(fn () => $this->assertSame(
            ScoreRefusal::NoExitDate,
            $this->former->fresh()->scoreRefusalFor($instrument->applied_on),
        ));
    }

    #[Test]
    public function an_instrument_applied_on_or_before_the_exit_date_needs_no_authorization(): void
    {
        $this->setExit('2026-11-02');
        [$before, $beforeItem] = $this->instrumentAppliedOn('2026-10-15');
        [$sameDay, $sameDayItem] = $this->instrumentAppliedOn('2026-11-02');

        $this->save($before, $beforeItem)->assertSessionHasNoErrors();
        $this->save($sameDay, $sameDayItem)->assertSessionHasNoErrors();

        $this->assertSame(2, $this->scoreCount());
        // Correcting a mark already there is a score write too, and follows the same rule.
        $this->actingAs($this->teacher)->post("/instruments/{$before->ulid}/scores", ['cells' => [[
            'enrollment_id' => $this->former->id, 'instrument_item_id' => $beforeItem->id,
            'result_state' => 'assessed', 'lock_version' => 1, 'points_earned' => 9,
        ]]])->assertSessionHasNoErrors();
        $this->inTenant(fn () => $this->assertSame('9.0000', (string) StudentItemScore::where('instrument_id', $before->id)->sole()->points_earned));
    }

    #[Test]
    public function an_instrument_applied_after_the_exit_is_refused_with_nothing_written(): void
    {
        $this->setExit('2026-11-02');
        [$instrument, $item] = $this->instrumentAppliedOn('2026-11-03');

        $this->save($instrument, $item)->assertSessionHasErrors('cells');

        $this->assertSame(0, $this->scoreCount());
        $this->assertSame(0, AuditEvent::where('event', 'scores.recorded')->count());
    }

    #[Test]
    public function the_refusal_message_claims_no_more_than_is_true(): void
    {
        [$instrument, $item] = $this->instrumentAppliedOn('2026-10-15');

        $this->save($instrument, $item)->assertSessionHasErrors('cells');
        $message = (string) app('session.store')->get('errors')->getBag('default')->first('cells');

        $this->assertStringContainsString('não tem data de saída registada', $message);
        $this->assertStringContainsString('indique a data de saída ou dê uma autorização excecional', $message);
    }

    #[Test]
    public function the_authorization_still_opens_any_instrument(): void
    {
        [$instrument, $item] = $this->instrumentAppliedOn('2026-12-01');
        $this->setExit('2026-11-02');

        $this->actingAs($this->teacher)->post("/classes/{$this->class->ulid}/students/{$this->former->ulid}/late-assessment", [
            'reason' => 'Prova feita antes da saída.', 'confirmed' => true,
        ])->assertSessionHasNoErrors();

        $this->save($instrument, $item)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->scoreCount());
    }

    // ------------------------------------------------------- the grid payload

    #[Test]
    public function the_grid_says_which_case_applies_to_each_former_student_row(): void
    {
        [$instrument] = $this->instrumentAppliedOn('2026-11-10');

        // 1. No exit date.
        $this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('students.0.accepts_scores', false)
                ->where('students.0.score_lock_reason', 'Sem data de saída registada: indique-a na página da turma, ou dê uma autorização excecional, para lançar avaliações a este aluno.')
                ->where('students.0.left_on_label', null));

        // 2. Applied after the exit.
        $this->setExit('2026-11-02');
        $this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('students.0.accepts_scores', false)
                ->where('students.0.score_lock_reason', 'Este elemento foi aplicado depois da saída do aluno (02/11/2026): exige uma autorização excecional.'));

        // 3. Applied before the exit: editable, with the discreet «Saiu a» date.
        $this->setExit('2026-11-20');
        $this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('students.0.accepts_scores', true)
                ->where('students.0.score_lock_reason', null)
                ->where('students.0.left_on_label', '20/11/2026')
                ->where('students.0.status_label', fn ($label) => is_string($label) && $label !== ''));
    }

    #[Test]
    public function the_grid_says_who_can_authorise_and_where_for_a_personal_organization(): void
    {
        [$instrument] = $this->instrumentAppliedOn('2026-11-10');

        $this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('enrollmentExceptions.can_grant', true)
                ->where('enrollmentExceptions.granted_by_owner', false)
                ->where('enrollmentExceptions.url', "/classes/{$this->class->ulid}"));
    }

    // ------------------------------------------------------- recording the exit date

    #[Test]
    public function the_exit_date_is_recorded_audited_with_previous_and_new_value_and_changes_nothing_else(): void
    {
        $this->actingAs($this->teacher)->put($this->exitDateUrl(), ['left_on' => '2026-11-02'])->assertSessionHasNoErrors();
        $this->actingAs($this->teacher)->put($this->exitDateUrl(), ['left_on' => '2026-11-05'])->assertSessionHasNoErrors();
        // The same value again changes nothing and writes no second event.
        $this->actingAs($this->teacher)->put($this->exitDateUrl(), ['left_on' => '2026-11-05'])->assertSessionHasNoErrors();

        $enrollment = $this->former->fresh();
        $this->assertSame('2026-11-05', $enrollment->left_on->toDateString());
        $this->assertSame('left', $enrollment->status->value);
        $this->assertNull($enrollment->late_assessment_authorized_at);

        $events = AuditEvent::where('event', 'enrollment.exit_date_recorded')->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertNull($events[0]->properties['previous_left_on']);
        $this->assertSame('2026-11-02', $events[0]->properties['left_on']);
        $this->assertSame('2026-11-02', $events[1]->properties['previous_left_on']);
        $this->assertSame('2026-11-05', $events[1]->properties['left_on']);
        $this->assertSame($this->teacher->id, $events[1]->causer_id);
        // A fact, not an exception: no justification stored.
        $this->assertArrayNotHasKey('reason', $events[1]->properties);
    }

    #[Test]
    public function the_exit_date_is_validated(): void
    {
        $this->actingAs($this->teacher)->put($this->exitDateUrl(), [])->assertSessionHasErrors('left_on');
        $this->actingAs($this->teacher)->put($this->exitDateUrl(), ['left_on' => 'ontem'])->assertSessionHasErrors('left_on');
        // Before the student joined (2026-09-14).
        $this->actingAs($this->teacher)->put($this->exitDateUrl(), ['left_on' => '2026-09-13'])->assertSessionHasErrors('left_on');
        // In the future.
        $this->actingAs($this->teacher)->put($this->exitDateUrl(), ['left_on' => now()->addDays(2)->toDateString()])->assertSessionHasErrors('left_on');

        // Today and the day of entry are fine.
        $this->actingAs($this->teacher)->put($this->exitDateUrl(), ['left_on' => '2026-09-14'])->assertSessionHasNoErrors();

        $this->assertSame(1, AuditEvent::where('event', 'enrollment.exit_date_recorded')->count());
    }

    #[Test]
    public function an_active_enrollment_has_no_exit_date_to_record(): void
    {
        $active = $this->inTenant(fn (): Enrollment => Enrollment::factory()->recycle($this->organization)->create([
            'class_id' => $this->class->id,
            'student_id' => Student::factory()->recycle($this->organization)->create()->id,
            'status' => 'active',
            'enrolled_on' => '2026-09-14',
        ]));

        $this->actingAs($this->teacher)->put($this->exitDateUrl($active), ['left_on' => '2026-11-02'])->assertSessionHasErrors('enrollment');

        $this->assertNull($active->fresh()->left_on);
        $this->assertSame(0, AuditEvent::where('event', 'enrollment.exit_date_recorded')->count());
    }

    #[Test]
    public function an_observer_may_not_record_the_exit_date(): void
    {
        $observer = User::factory()->create();
        $this->inTenant(fn () => $this->class->teachers()->attach($observer, ['role' => 'observer']));
        DB::table('organization_memberships')->insertOrIgnore([
            'organization_id' => $this->organization->id, 'user_id' => $observer->getKey(), 'joined_at' => now()->addDay(),
        ]);

        $this->actingAs($observer)->withSession(['organization_id' => $this->organization->id])
            ->put($this->exitDateUrl(), ['left_on' => '2026-11-02'])->assertForbidden();

        $this->assertNull($this->former->fresh()->left_on);
    }

    #[Test]
    public function recording_the_exit_date_then_opens_the_older_instrument(): void
    {
        [$instrument, $item] = $this->instrumentAppliedOn('2026-10-15');

        $this->save($instrument, $item)->assertSessionHasErrors('cells');

        $this->actingAs($this->teacher)->put($this->exitDateUrl(), ['left_on' => '2026-11-02'])->assertSessionHasNoErrors();

        $this->save($instrument, $item)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->scoreCount());
    }

    #[Test]
    public function reactivating_clears_the_exit_date(): void
    {
        $this->setExit('2026-11-02');

        $this->actingAs($this->teacher)->post("/classes/{$this->class->ulid}/students/{$this->former->ulid}/reactivation", [
            'reason' => 'Regressou à turma em janeiro.', 'confirmed' => true,
        ])->assertSessionHasNoErrors();

        $this->assertNull($this->former->fresh()->left_on);
    }

    // ------------------------------------------------------- concluding the correction

    /** An instrument in correction where the only ACTIVE student already has every mark. */
    private function instrumentInCorrection(string $appliedOn, bool $activeStudentMarked = true): Instrument
    {
        [$instrument, $item] = $this->instrumentAppliedOn($appliedOn);

        return $this->inTenant(function () use ($instrument, $item, $activeStudentMarked): Instrument {
            $instrument->update(['status' => 'in_correction']);

            $active = Enrollment::factory()->recycle($this->organization)->create([
                'class_id' => $this->class->id,
                'student_id' => Student::factory()->recycle($this->organization)->create()->id,
                'status' => 'active',
                'enrolled_on' => '2026-09-14',
            ]);

            if ($activeStudentMarked) {
                StudentItemScore::create([
                    'instrument_id' => $instrument->id,
                    'instrument_item_id' => $item->id,
                    'enrollment_id' => $active->id,
                    'result_state' => 'assessed',
                    'points_earned' => 5,
                    'lock_version' => 1,
                ]);
            }

            return $instrument->fresh();
        });
    }

    private function complete(Instrument $instrument): void
    {
        $this->inTenant(fn () => app(CompleteCorrection::class)->complete($instrument, $this->teacher));
    }

    #[Test]
    public function a_locked_former_student_with_pending_cells_does_not_block_concluding_the_correction(): void
    {
        // No exit date, no authorization: the row is locked and the teacher cannot mark it.
        $instrument = $this->instrumentInCorrection('2026-11-10');

        $this->complete($instrument);

        $this->assertSame('completed', $instrument->fresh()->status->value);
    }

    #[Test]
    public function the_grid_does_not_list_the_locked_former_student_as_pending(): void
    {
        $instrument = $this->instrumentInCorrection('2026-11-10');

        $this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('instrument.pending_count', 0)
                ->where('instrument.pending_students', []));
    }

    #[Test]
    public function an_active_student_who_is_pending_still_blocks_the_conclusion(): void
    {
        $instrument = $this->instrumentInCorrection('2026-11-10', activeStudentMarked: false);

        $this->expectException(CorrectionWorkflowException::class);

        $this->complete($instrument);
    }

    #[Test]
    public function a_former_student_whose_row_is_editable_still_counts(): void
    {
        // Left AFTER the instrument was applied: provable, the row is editable, so it is owed.
        $this->setExit('2026-11-20');
        $instrument = $this->instrumentInCorrection('2026-11-10');

        $this->assertSame(1, $this->inTenant(fn (): int => app(InstrumentCompleteness::class)->pendingCount($instrument)));

        try {
            $this->complete($instrument);
            $this->fail('A pending editable former student must block the conclusion.');
        } catch (CorrectionWorkflowException) {
            $this->assertSame('in_correction', $instrument->fresh()->status->value);
        }
    }

    #[Test]
    public function an_authorized_former_student_still_counts(): void
    {
        $this->inTenant(fn () => $this->former->forceFill([
            'late_assessment_authorized_at' => now(),
            'late_assessment_authorized_by' => $this->teacher->getKey(),
            'late_assessment_reason' => 'Prova feita antes da saída.',
        ])->save());
        $instrument = $this->instrumentInCorrection('2026-11-10');

        $this->assertSame(1, $this->inTenant(fn (): int => app(InstrumentCompleteness::class)->pendingCount($instrument)));
    }

    // ------------------------------------------------------- the refusal says the real case

    #[Test]
    public function the_refusal_names_the_case_that_applies(): void
    {
        [$instrument, $item] = $this->instrumentAppliedOn('2026-11-10');

        $this->save($instrument, $item)->assertSessionHasErrors('cells');
        $this->assertSame(
            'Este aluno já não frequenta a turma e não tem data de saída registada: indique a data de saída ou dê uma autorização excecional, na página da turma.',
            app('session.store')->get('errors')->getBag('default')->first('cells'),
        );

        $this->setExit('2026-11-02');
        $this->save($instrument, $item)->assertSessionHasErrors('cells');
        $this->assertSame(
            'Este elemento foi aplicado depois da saída do aluno: lançar estas avaliações exige uma autorização excecional, na página da turma.',
            app('session.store')->get('errors')->getBag('default')->first('cells'),
        );
    }
}
