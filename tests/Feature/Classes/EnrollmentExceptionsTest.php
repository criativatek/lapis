<?php

namespace Tests\Feature\Classes;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\User;
use App\Services\Enrollments\FormerStudentsPayload;
use App\Services\StudentEnrollmentService;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * E09 — a student who no longer attends keeps a readable history but receives
 * no NEW assessment, unless somebody with authority grants one of the two
 * exceptional authorizations (late assessment, reactivation).
 *
 * Enforced where the data is written (RecordScores), not where the input is
 * hidden: every case below goes through the real HTTP route.
 */
class EnrollmentExceptionsTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected Organization $organization;

    protected SchoolClass $class;

    protected Instrument $instrument;

    protected InstrumentItem $item;

    protected Enrollment $activeEnrollment;

    protected Enrollment $formerEnrollment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();

        $this->inTenant(function (): void {
            $year = AcademicYear::factory()->recycle($this->organization)->create();
            $period = AcademicPeriod::factory()->recycle($this->organization)->for($year)->create();
            $subject = Subject::factory()->recycle($this->organization)->create();

            $this->class = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $year->id,
                'subject_id' => $subject->id,
            ]);
            $this->class->teachers()->attach($this->teacher, ['role' => 'owner']);

            $this->instrument = Instrument::factory()->recycle($this->organization)->create([
                'class_id' => $this->class->id,
                'academic_period_id' => $period->id,
                'status' => 'prepared',
                // Applied AFTER the former student's exit (2026-11-02): the
                // cases below are about the exception, not about the rule that
                // an instrument older than the exit needs none (that one has
                // its own tests, ScoresBeforeExitTest).
                'applied_on' => '2026-11-20',
            ]);
            $this->item = InstrumentItem::factory()->recycle($this->organization)->create([
                'instrument_id' => $this->instrument->id,
                'points_possible' => 10,
            ]);

            $this->activeEnrollment = $this->enrollStudent();
            $this->formerEnrollment = $this->enrollStudent('left');
        });
    }

    protected function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    protected function enrollStudent(string $status = 'active'): Enrollment
    {
        return Enrollment::factory()->recycle($this->organization)->create([
            'class_id' => $this->class->id,
            'student_id' => Student::factory()->recycle($this->organization)->create()->id,
            'status' => $status,
            'status_reason' => $status === 'active' ? null : 'moved_class',
            'left_on' => $status === 'active' ? null : '2026-11-02',
        ]);
    }

    protected function lateUrl(?Enrollment $enrollment = null, ?SchoolClass $class = null): string
    {
        return '/classes/'.($class ?? $this->class)->ulid.'/students/'.($enrollment ?? $this->formerEnrollment)->ulid.'/late-assessment';
    }

    protected function reactivationUrl(?Enrollment $enrollment = null, ?SchoolClass $class = null): string
    {
        return '/classes/'.($class ?? $this->class)->ulid.'/students/'.($enrollment ?? $this->formerEnrollment)->ulid.'/reactivation';
    }

    /**
     * @return array<string, mixed>
     */
    protected function justification(): array
    {
        return ['reason' => 'Prova realizada antes da saída, classificada depois.', 'confirmed' => true];
    }

    protected function saveScoreFor(Enrollment $enrollment, float $points = 7.5, ?User $actingAs = null): TestResponse
    {
        return $this->actingAsMember($actingAs ?? $this->teacher)
            ->post("/instruments/{$this->instrument->ulid}/scores", [
                'cells' => [[
                    'enrollment_id' => $enrollment->id,
                    'instrument_item_id' => $this->item->id,
                    'result_state' => 'assessed',
                    'lock_version' => 0,
                    'points_earned' => $points,
                ]],
            ]);
    }

    /** A member of the organization other than its owner: the session picks the tenant. */
    protected function actingAsMember(User $user): static
    {
        return $this->actingAs($user)->withSession(['organization_id' => $this->organization->id]);
    }

    protected function scoreCount(): int
    {
        return $this->inTenant(fn (): int => StudentItemScore::count());
    }

    protected function turnIntoInstitution(): void
    {
        DB::table('organizations')->where('id', $this->organization->id)->update(['type' => OrganizationType::Institutional->value]);
    }

    // ------------------------------------------------------------ default

    /**
     * @return array<string, array{string}>
     */
    public static function nonCurrentStatuses(): array
    {
        return [
            'transferred_out' => ['transferred_out'],
            'left' => ['left'],
            'concluded' => ['concluded'],
        ];
    }

    #[Test]
    #[DataProvider('nonCurrentStatuses')]
    public function scores_for_a_non_current_enrollment_are_refused_by_default(string $status): void
    {
        $enrollment = $this->inTenant(fn (): Enrollment => $this->enrollStudent($status));

        $this->saveScoreFor($enrollment)->assertSessionHasErrors('cells');

        $this->assertSame(0, $this->scoreCount());
        $this->assertSame(0, AuditEvent::where('event', 'scores.recorded')->count());
    }

    #[Test]
    public function an_active_enrollment_still_saves(): void
    {
        $this->saveScoreFor($this->activeEnrollment)->assertSessionHasNoErrors();

        $this->assertSame(1, $this->scoreCount());
    }

    #[Test]
    public function a_mixed_batch_writes_nothing(): void
    {
        $this->actingAs($this->teacher)->post("/instruments/{$this->instrument->ulid}/scores", [
            'cells' => [
                ['enrollment_id' => $this->activeEnrollment->id, 'instrument_item_id' => $this->item->id, 'result_state' => 'assessed', 'lock_version' => 0, 'points_earned' => 5],
                ['enrollment_id' => $this->formerEnrollment->id, 'instrument_item_id' => $this->item->id, 'result_state' => 'assessed', 'lock_version' => 0, 'points_earned' => 6],
            ],
        ])->assertSessionHasErrors('cells');

        $this->assertSame(0, $this->scoreCount());
        $this->assertSame(0, AuditEvent::where('event', 'scores.recorded')->count());
    }

    #[Test]
    public function clearing_a_cell_of_a_former_student_is_refused_too(): void
    {
        $this->inTenant(fn () => StudentItemScore::create([
            'instrument_id' => $this->instrument->id,
            'instrument_item_id' => $this->item->id,
            'enrollment_id' => $this->formerEnrollment->id,
            'result_state' => 'assessed',
            'points_earned' => 8,
            'lock_version' => 1,
        ]));

        $this->actingAs($this->teacher)->post("/instruments/{$this->instrument->ulid}/scores", [
            'cells' => [['enrollment_id' => $this->formerEnrollment->id, 'instrument_item_id' => $this->item->id, 'result_state' => 'pending', 'lock_version' => 1]],
        ])->assertSessionHasErrors('cells');

        $this->assertSame(1, $this->scoreCount());
    }

    // ------------------------------------------------- late authorization

    #[Test]
    public function after_authorization_the_save_succeeds_and_the_enrollment_stays_as_it_left(): void
    {
        $this->actingAs($this->teacher)->post($this->lateUrl(), $this->justification())->assertSessionHasNoErrors();

        $this->saveScoreFor($this->formerEnrollment)->assertSessionHasNoErrors();

        $this->inTenant(function (): void {
            $score = StudentItemScore::sole();
            $this->assertSame($this->teacher->id, $score->assessed_by);

            $enrollment = $this->formerEnrollment->fresh();
            $this->assertSame(EnrollmentStatus::Left, $enrollment->status);
            $this->assertSame('2026-11-02', $enrollment->left_on->toDateString());
            $this->assertSame('moved_class', $enrollment->status_reason->value);
            $this->assertTrue($enrollment->acceptsNewAssessments());
        });
    }

    #[Test]
    public function revoking_refuses_new_scores_again_and_keeps_the_existing_ones_readable(): void
    {
        $this->actingAs($this->teacher)->post($this->lateUrl(), $this->justification());
        $this->saveScoreFor($this->formerEnrollment)->assertSessionHasNoErrors();

        $this->actingAs($this->teacher)->delete($this->lateUrl())->assertSessionHasNoErrors();

        $this->saveScoreFor($this->formerEnrollment, 9)->assertSessionHasErrors('cells');
        $this->assertSame(1, $this->scoreCount());
        $this->assertSame(1, AuditEvent::where('event', 'enrollment.late_assessment_revoked')->count());

        $this->actingAs($this->teacher)->get("/instruments/{$this->instrument->ulid}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('instruments/Grid')
                ->where('students', fn ($students) => collect($students)->contains(
                    fn ($row) => $row['enrollment_id'] === $this->formerEnrollment->id
                        && $row['accepts_scores'] === false
                        && $row['status_label'] !== null,
                ))
                ->where('scores', fn ($scores) => collect($scores)->contains(
                    fn ($score) => $score['enrollment_id'] === $this->formerEnrollment->id,
                )));
    }

    #[Test]
    public function the_authorization_needs_a_justification_and_an_express_confirmation(): void
    {
        $this->actingAs($this->teacher)->post($this->lateUrl(), ['reason' => 'curto', 'confirmed' => true])
            ->assertSessionHasErrors('reason');
        $this->actingAs($this->teacher)->post($this->lateUrl(), ['reason' => '          ', 'confirmed' => true])
            ->assertSessionHasErrors('reason');
        $this->actingAs($this->teacher)->post($this->lateUrl(), ['reason' => 'Justificação suficiente.', 'confirmed' => false])
            ->assertSessionHasErrors('confirmed');
        $this->actingAs($this->teacher)->post($this->lateUrl(), ['reason' => 'Justificação suficiente.'])
            ->assertSessionHasErrors('confirmed');

        $this->assertNull($this->formerEnrollment->fresh()->late_assessment_authorized_at);
        $this->assertSame(0, AuditEvent::where('event', 'enrollment.late_assessment_authorized')->count());
    }

    #[Test]
    public function the_authorization_is_audited_with_the_justification(): void
    {
        $this->actingAs($this->teacher)->post($this->lateUrl(), ['reason' => '  Prova feita antes da saída.  ', 'confirmed' => true]);

        $event = AuditEvent::where('event', 'enrollment.late_assessment_authorized')->sole();
        $this->assertSame($this->teacher->id, $event->causer_id);
        $this->assertSame('Prova feita antes da saída.', $event->properties['reason']);
        $this->assertSame($this->class->id, $event->properties['class_id']);
        $this->assertSame('left', $event->properties['status']);

        $enrollment = $this->formerEnrollment->fresh();
        $this->assertSame($this->teacher->id, $enrollment->late_assessment_authorized_by);
        $this->assertSame('Prova feita antes da saída.', $enrollment->late_assessment_reason);
    }

    #[Test]
    public function it_cannot_be_granted_for_an_active_enrollment_nor_twice(): void
    {
        $this->actingAs($this->teacher)->post($this->lateUrl($this->activeEnrollment), $this->justification())
            ->assertSessionHasErrors('enrollment');
        $this->assertNull($this->activeEnrollment->fresh()->late_assessment_authorized_at);

        $this->actingAs($this->teacher)->post($this->lateUrl(), $this->justification())->assertSessionHasNoErrors();
        $this->actingAs($this->teacher)->post($this->lateUrl(), $this->justification())->assertSessionHasErrors('enrollment');

        $this->assertSame(1, AuditEvent::where('event', 'enrollment.late_assessment_authorized')->count());
    }

    // ------------------------------------------------------- who may grant

    #[Test]
    public function an_observer_of_the_class_gets_403_on_all_three_routes(): void
    {
        $observer = User::factory()->create();
        $this->inTenant(fn () => $this->class->teachers()->attach($observer, ['role' => 'observer']));
        DB::table('organization_memberships')->insertOrIgnore([
            'organization_id' => $this->organization->id, 'user_id' => $observer->getKey(), 'joined_at' => now()->addDay(),
        ]);

        $this->actingAsMember($observer)->post($this->lateUrl(), $this->justification())->assertForbidden();
        $this->actingAsMember($observer)->delete($this->lateUrl())->assertForbidden();
        $this->actingAsMember($observer)->post($this->reactivationUrl(), $this->justification())->assertForbidden();
        // Not even a malformed payload turns the refusal into a validation error.
        $this->actingAsMember($observer)->post($this->lateUrl(), [])->assertForbidden();

        $this->assertSame('left', $this->formerEnrollment->fresh()->status->value);
    }

    #[Test]
    public function a_teacher_who_is_not_on_the_class_is_refused(): void
    {
        $outsider = User::factory()->create();
        DB::table('organization_memberships')->insertOrIgnore([
            'organization_id' => $this->organization->id, 'user_id' => $outsider->getKey(), 'joined_at' => now()->addDay(),
        ]);

        $this->actingAsMember($outsider)->post($this->lateUrl(), $this->justification())->assertForbidden();
        $this->actingAsMember($outsider)->delete($this->lateUrl())->assertForbidden();
        $this->actingAsMember($outsider)->post($this->reactivationUrl(), $this->justification())->assertForbidden();
    }

    #[Test]
    public function in_an_institution_the_owner_of_the_organization_grants_and_a_class_teacher_does_not(): void
    {
        $this->turnIntoInstitution();

        // The teacher teaches the class but is not the owner of the (now
        // institutional) organization: nothing is granted to them.
        $member = User::factory()->create();
        $this->inTenant(fn () => $this->class->teachers()->attach($member, ['role' => 'owner']));
        DB::table('organization_memberships')->insertOrIgnore([
            'organization_id' => $this->organization->id, 'user_id' => $member->getKey(), 'joined_at' => now()->addDay(),
        ]);
        DB::table('organizations')->where('id', $this->organization->id)->update(['owner_id' => $this->teacher->id]);

        $this->actingAsMember($member)->post($this->lateUrl(), $this->justification())->assertForbidden();
        $this->actingAsMember($member)->delete($this->lateUrl())->assertForbidden();
        $this->actingAsMember($member)->post($this->reactivationUrl(), $this->justification())->assertForbidden();
        $this->saveScoreFor($this->formerEnrollment, 7.5, $member)->assertSessionHasErrors('cells');
        $this->assertSame(0, $this->scoreCount());

        // The owner (who also teaches it here) can.
        $this->assertTrue($this->teacher->owns($this->organization->fresh()));
        $this->actingAs($this->teacher)->post($this->lateUrl(), $this->justification())->assertSessionHasNoErrors();
        $this->saveScoreFor($this->formerEnrollment, 7.5, $member)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->scoreCount());
    }

    #[Test]
    public function the_class_page_tells_who_can_grant_and_says_who_does_in_an_institution(): void
    {
        $this->actingAs($this->teacher)->get("/classes/{$this->class->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canGrantEnrollmentExceptions', true)
                ->where('exceptionsAreGrantedByOwner', false)
                ->where('former_students.0.late_assessment', null));

        $this->turnIntoInstitution();

        // A member who teaches the class but does not own the organization.
        $member = User::factory()->create();
        $this->inTenant(fn () => $this->class->teachers()->attach($member, ['role' => 'owner']));
        DB::table('organization_memberships')->insertOrIgnore([
            'organization_id' => $this->organization->id, 'user_id' => $member->getKey(), 'joined_at' => now()->addDay(),
        ]);
        DB::table('organizations')->where('id', $this->organization->id)->update(['owner_id' => $this->teacher->id]);

        $this->actingAsMember($member)->get("/classes/{$this->class->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canGrantEnrollmentExceptions', false)
                ->where('exceptionsAreGrantedByOwner', true));
    }

    #[Test]
    public function another_organizations_enrollment_is_not_found(): void
    {
        $stranger = User::factory()->create();
        $strangerOrganization = $stranger->personalOrganization();

        $foreign = app(CurrentOrganization::class)->runFor($strangerOrganization, function () use ($strangerOrganization): Enrollment {
            $class = SchoolClass::factory()->recycle($strangerOrganization)->create();
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            return Enrollment::factory()->recycle($strangerOrganization)->create(['class_id' => $class->id, 'status' => 'left']);
        });

        // Own class, foreign enrollment ulid: the tenant scope hides it.
        $this->actingAs($this->teacher)->post($this->lateUrl($foreign), $this->justification())->assertNotFound();
        $this->actingAs($this->teacher)->post($this->reactivationUrl($foreign), $this->justification())->assertNotFound();

        $this->assertNull(Enrollment::withoutGlobalScope('organization')->findOrFail($foreign->id)->late_assessment_authorized_at);
    }

    #[Test]
    public function an_enrollment_of_another_class_of_mine_is_not_found(): void
    {
        $otherClass = $this->inTenant(function (): SchoolClass {
            $class = SchoolClass::factory()->recycle($this->organization)->create();
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            return $class;
        });

        $this->actingAs($this->teacher)->post($this->lateUrl($this->formerEnrollment, $otherClass), $this->justification())->assertNotFound();
    }

    // ------------------------------------------------------- reactivation

    #[Test]
    public function reactivation_brings_the_same_enrollment_back_and_touches_nothing_else(): void
    {
        $this->actingAs($this->teacher)->post($this->lateUrl(), $this->justification());
        $this->saveScoreFor($this->formerEnrollment)->assertSessionHasNoErrors();

        $before = $this->formerEnrollment->fresh();
        $enrolledOn = $before->enrolled_on->toDateString();
        $classNumber = $before->class_number;

        $this->actingAs($this->teacher)->post($this->reactivationUrl(), ['reason' => 'Regressou à turma em janeiro.', 'confirmed' => true])
            ->assertSessionHasNoErrors();

        $after = $this->formerEnrollment->fresh();
        $this->assertSame('active', $after->status->value);
        $this->assertNull($after->status_reason);
        $this->assertNull($after->left_on);
        $this->assertNull($after->late_assessment_authorized_at);
        $this->assertNull($after->late_assessment_authorized_by);
        $this->assertNull($after->late_assessment_reason);
        $this->assertSame($enrolledOn, $after->enrolled_on->toDateString());
        $this->assertSame($classNumber, $after->class_number);
        $this->assertSame(1, $this->scoreCount());
        $this->assertSame(1, Enrollment::where('student_id', $after->student_id)->count());

        $event = AuditEvent::where('event', 'enrollment.reactivated')->sole();
        $this->assertSame('left', $event->properties['previous_status']);
        $this->assertSame('moved_class', $event->properties['previous_status_reason']);
        $this->assertSame('2026-11-02', $event->properties['previous_left_on']);
        $this->assertSame('Regressou à turma em janeiro.', $event->properties['reason']);

        // Back on the roll, scores flow without any exception.
        $this->saveScoreFor($this->formerEnrollment, 3)->assertSessionHasNoErrors();
    }

    #[Test]
    public function reactivation_is_refused_for_an_active_enrollment_and_needs_the_justification(): void
    {
        $this->actingAs($this->teacher)->post($this->reactivationUrl($this->activeEnrollment), $this->justification())
            ->assertSessionHasErrors('enrollment');
        $this->actingAs($this->teacher)->post($this->reactivationUrl(), ['reason' => 'x', 'confirmed' => true])
            ->assertSessionHasErrors('reason');
        $this->actingAs($this->teacher)->post($this->reactivationUrl(), ['reason' => 'Justificação suficiente.'])
            ->assertSessionHasErrors('confirmed');

        $this->assertSame('left', $this->formerEnrollment->fresh()->status->value);
        $this->assertSame(0, AuditEvent::where('event', 'enrollment.reactivated')->count());
    }

    #[Test]
    public function reactivation_respects_the_active_students_limit_with_a_readable_error(): void
    {
        $this->inTenant(fn () => Enrollment::factory()->recycle($this->organization)->count(300)->create([
            'class_id' => $this->class->id,
            'status' => 'active',
        ]));

        $this->actingAs($this->teacher)->post($this->reactivationUrl(), $this->justification())
            ->assertSessionHasErrors('limit');

        $this->assertStringContainsString('limite', app('session.store')->get('errors')->getBag('default')->first('limit'));
        $this->assertSame('left', $this->formerEnrollment->fresh()->status->value);
        $this->assertSame(0, AuditEvent::where('event', 'enrollment.reactivated')->count());
    }

    #[Test]
    public function a_roll_that_moves_the_enrollment_to_another_state_ends_the_authorization(): void
    {
        $this->actingAsMember($this->teacher)->post($this->lateUrl(), $this->justification())->assertSessionHasNoErrors();

        // The school's own roll brings the student back, and later takes them out again:
        // the exception given for the first departure must not survive either move.
        $this->inTenant(function (): void {
            $enrollments = app(StudentEnrollmentService::class);
            $enrollments->fillFromRoster($this->formerEnrollment->fresh(), ['situation' => ['status' => 'active', 'status_reason' => null]]);

            $this->assertNull($this->formerEnrollment->fresh()->late_assessment_authorized_at);

            $enrollments->fillFromRoster($this->formerEnrollment->fresh(), ['situation' => ['status' => 'transferred_out', 'status_reason' => 'transfer']]);
        });

        $this->assertFalse($this->formerEnrollment->fresh()->acceptsNewAssessments());
        $this->saveScoreFor($this->formerEnrollment->fresh())->assertSessionHasErrors('cells');
    }

    #[Test]
    public function a_roll_that_confirms_the_same_state_keeps_the_authorization(): void
    {
        $this->actingAsMember($this->teacher)->post($this->lateUrl(), $this->justification())->assertSessionHasNoErrors();

        $this->inTenant(fn () => app(StudentEnrollmentService::class)
            ->fillFromRoster($this->formerEnrollment->fresh(), ['situation' => ['status' => 'left', 'status_reason' => null]]));

        $this->assertTrue($this->formerEnrollment->fresh()->acceptsNewAssessments());
    }

    #[Test]
    public function the_history_never_names_the_technician_who_acted_through_technical_access(): void
    {
        $technician = User::factory()->create(['name' => 'Técnica Distintiva']);
        $technician->forceFill(['is_platform_admin' => true, 'is_support_technician' => true])->save();

        $this->actingAs($this->teacher)->withSession(['impersonator_id' => $technician->id])
            ->post($this->lateUrl(), $this->justification())
            ->assertSessionHasNoErrors();

        $history = $this->inTenant(fn (): array => app(FormerStudentsPayload::class)->history($this->class));

        $this->assertNotEmpty($history);
        $this->assertSame(['Suporte técnico Lapispro'], array_values(array_unique(array_column($history, 'by'))));
        $this->assertSame($technician->id, $this->inTenant(fn () => AuditEvent::where('event', 'enrollment.late_assessment_authorized')->sole()->causer_id));
    }
}
