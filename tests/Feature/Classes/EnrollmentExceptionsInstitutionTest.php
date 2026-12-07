<?php

namespace Tests\Feature\Classes;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\OrganizationType;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * E09 — in an institution the exceptional authorizations belong to the owner of
 * the ORGANIZATION (`SchoolClassPolicy::grantEnrollmentExceptions`), whether or
 * not they teach the class; class teachers and observers never grant. The owner
 * gains no access to the class itself: they decide from a page of their own that
 * shows nothing about the assessment.
 *
 * Also the consultable history of those decisions (justifications included) and
 * the guarantee that the generic activity pages never carry the justification.
 */
class EnrollmentExceptionsInstitutionTest extends TestCase
{
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private Organization $organization;

    private SchoolClass $class;

    private Instrument $instrument;

    private InstrumentItem $item;

    private Enrollment $former;

    private const REASON = 'Prova realizada antes da saída, classificada depois.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(EntitlementsSeeder::class);

        // The school: the head owns it and does not teach; the teacher is a member who owns the class.
        $this->head = User::factory()->create(['name' => 'Direção Teste']);
        $this->teacher = User::factory()->create(['name' => 'Professora Teste']);
        $this->organization = Organization::factory()->institutional()->create(['owner_id' => $this->head->getKey()]);

        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $this->organization->id,
            'plan_id' => Plan::where('key', 'institutional')->firstOrFail()->getKey(),
            'status' => SubscriptionStatus::Active,
            'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
        ]);
        app(Entitlements::class)->flush();

        foreach ([$this->head, $this->teacher] as $user) {
            DB::table('organization_memberships')->insertOrIgnore([
                'organization_id' => $this->organization->id, 'user_id' => $user->getKey(), 'joined_at' => now()->subDay(),
            ]);
        }

        $this->inTenant(function (): void {
            $year = AcademicYear::factory()->recycle($this->organization)->create();
            $period = AcademicPeriod::factory()->recycle($this->organization)->for($year)->create();
            $subject = Subject::factory()->recycle($this->organization)->create();

            $this->class = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $year->id,
                'subject_id' => $subject->id,
            ]);
            $this->class->teachers()->attach($this->teacher, ['role' => 'owner']);

            // Applied after the exit, so the score rule needs the authorization.
            $this->instrument = Instrument::factory()->recycle($this->organization)->create([
                'class_id' => $this->class->id,
                'academic_period_id' => $period->id,
                'status' => 'prepared',
                'applied_on' => '2026-11-20',
            ]);
            $this->item = InstrumentItem::factory()->recycle($this->organization)->create([
                'instrument_id' => $this->instrument->id,
                'points_possible' => 10,
            ]);

            $this->former = Enrollment::factory()->recycle($this->organization)->create([
                'class_id' => $this->class->id,
                'student_id' => Student::factory()->recycle($this->organization)->create()->id,
                'status' => 'left',
                'status_reason' => 'moved_class',
                'enrolled_on' => '2026-09-14',
                'left_on' => '2026-11-02',
            ]);
        });
    }

    private function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession(['organization_id' => $this->organization->id]);
    }

    private function base(): string
    {
        return "/classes/{$this->class->ulid}/students/{$this->former->ulid}";
    }

    /** @return array<string, mixed> */
    private function justification(): array
    {
        return ['reason' => self::REASON, 'confirmed' => true];
    }

    private function saveScore(User $user): TestResponse
    {
        return $this->as($user)->post("/instruments/{$this->instrument->ulid}/scores", ['cells' => [[
            'enrollment_id' => $this->former->id,
            'instrument_item_id' => $this->item->id,
            'result_state' => 'assessed',
            'lock_version' => 0,
            'points_earned' => 6,
        ]]]);
    }

    private function scoreCount(): int
    {
        return $this->inTenant(fn (): int => StudentItemScore::count());
    }

    // ------------------------------------------------ the owner decides

    #[Test]
    public function the_owner_who_does_not_teach_the_class_grants_revokes_reactivates_and_records_the_exit_date(): void
    {
        $this->as($this->head)->put("{$this->base()}/exit-date", ['left_on' => '2026-11-05'])->assertSessionHasNoErrors();
        $this->as($this->head)->post("{$this->base()}/late-assessment", $this->justification())->assertSessionHasNoErrors();
        $this->assertNotNull($this->former->fresh()->late_assessment_authorized_at);
        $this->as($this->head)->delete("{$this->base()}/late-assessment")->assertSessionHasNoErrors();
        $this->assertNull($this->former->fresh()->late_assessment_authorized_at);
        $this->as($this->head)->post("{$this->base()}/reactivation", $this->justification())->assertSessionHasNoErrors();

        $this->assertSame('active', $this->former->fresh()->status->value);

        foreach (['enrollment.exit_date_recorded', 'enrollment.late_assessment_authorized', 'enrollment.late_assessment_revoked', 'enrollment.reactivated'] as $event) {
            $this->assertSame($this->head->id, AuditEvent::where('event', $event)->sole()->causer_id, $event);
        }
    }

    #[Test]
    public function the_justification_and_the_express_confirmation_are_still_required_of_the_owner(): void
    {
        $this->as($this->head)->post("{$this->base()}/late-assessment", ['reason' => 'curto', 'confirmed' => true])->assertSessionHasErrors('reason');
        $this->as($this->head)->post("{$this->base()}/late-assessment", ['reason' => self::REASON])->assertSessionHasErrors('confirmed');
        $this->as($this->head)->post("{$this->base()}/reactivation", ['reason' => self::REASON, 'confirmed' => false])->assertSessionHasErrors('confirmed');

        $this->assertNull($this->former->fresh()->late_assessment_authorized_at);
    }

    #[Test]
    public function the_class_teacher_who_is_not_the_owner_gets_403_on_all_of_them_and_scores_stay_refused_until_the_owner_authorizes(): void
    {
        $this->as($this->teacher)->post("{$this->base()}/late-assessment", $this->justification())->assertForbidden();
        $this->as($this->teacher)->delete("{$this->base()}/late-assessment")->assertForbidden();
        $this->as($this->teacher)->post("{$this->base()}/reactivation", $this->justification())->assertForbidden();
        $this->as($this->teacher)->put("{$this->base()}/exit-date", ['left_on' => '2026-11-05'])->assertForbidden();
        $this->as($this->teacher)->get("/classes/{$this->class->ulid}/enrollment-exceptions")->assertForbidden();

        $this->saveScore($this->teacher)->assertSessionHasErrors('cells');
        $this->assertSame(0, $this->scoreCount());

        $this->as($this->head)->post("{$this->base()}/late-assessment", $this->justification())->assertSessionHasNoErrors();

        $this->saveScore($this->teacher)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->scoreCount());
    }

    #[Test]
    public function an_observer_of_the_class_still_gets_403(): void
    {
        $observer = User::factory()->create();
        DB::table('organization_memberships')->insertOrIgnore([
            'organization_id' => $this->organization->id, 'user_id' => $observer->getKey(), 'joined_at' => now()->subDay(),
        ]);
        $this->inTenant(fn () => $this->class->teachers()->attach($observer, ['role' => 'observer']));

        $this->as($observer)->post("{$this->base()}/late-assessment", $this->justification())->assertForbidden();
        $this->as($observer)->post("{$this->base()}/reactivation", $this->justification())->assertForbidden();
        $this->as($observer)->put("{$this->base()}/exit-date", ['left_on' => '2026-11-05'])->assertForbidden();
        $this->as($observer)->get("/classes/{$this->class->ulid}/enrollment-exceptions")->assertForbidden();
    }

    #[Test]
    public function the_owner_gains_no_access_to_the_class_the_grid_or_the_scores(): void
    {
        $this->as($this->head)->get("/classes/{$this->class->ulid}")->assertForbidden();
        $this->as($this->head)->get("/instruments/{$this->instrument->ulid}")->assertForbidden();
        $this->saveScore($this->head)->assertForbidden();

        $this->assertSame(0, $this->scoreCount());
    }

    // ------------------------------------------------ the owner's page

    #[Test]
    public function the_owners_page_shows_only_what_is_needed_to_decide(): void
    {
        $this->as($this->head)->post("{$this->base()}/late-assessment", $this->justification())->assertSessionHasNoErrors();
        $this->as($this->head)->put("{$this->base()}/exit-date", ['left_on' => '2026-11-05'])->assertSessionHasNoErrors();

        $props = [];

        $this->as($this->head)->get("/classes/{$this->class->ulid}/enrollment-exceptions")
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$props): void {
                $page->component('classes/EnrollmentExceptions')
                    ->where('schoolClass.ulid', $this->class->ulid)
                    ->has('formerStudents', 1)
                    ->where('formerStudents.0.ulid', $this->former->ulid)
                    ->where('formerStudents.0.left_on', '2026-11-05')
                    ->where('formerStudents.0.late_assessment.reason', self::REASON)
                    ->has('history', 2);
                $props = $page->toArray()['props'];
            });

        // The page-specific props, exactly: nothing about scores, classifications, records or notes.
        $this->assertCount(3, array_intersect(array_keys($props), ['formerStudents', 'history', 'schoolClass']));
        $this->assertSame([], preg_grep('/score|classif|record|note|comment|instrument/i', array_keys($props)));
        $this->assertSame(['class_number', 'enrolled_on', 'late_assessment', 'left_on', 'name', 'state_label', 'status_label', 'ulid'], $this->sortedKeys($props['formerStudents'][0]));
        $this->assertSame(['academic_year', 'label', 'subject', 'ulid'], $this->sortedKeys($props['schoolClass']));
        $this->assertSame(['at', 'by', 'event', 'label', 'left_on', 'reason', 'student', 'ulid'], $this->sortedKeys($props['history'][0]));

        $text = (string) json_encode($props['formerStudents']).(string) json_encode($props['history']);
        foreach (['score', 'points', 'classification', 'comment', 'note'] as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $text);
        }
    }

    /** @param array<string, mixed> $row @return list<string> */
    private function sortedKeys(array $row): array
    {
        $keys = array_keys($row);
        sort($keys);

        return $keys;
    }

    #[Test]
    public function the_page_is_not_found_for_a_personal_organization(): void
    {
        $personal = User::factory()->create();
        $personalOrganization = $personal->personalOrganization();

        $class = app(CurrentOrganization::class)->runFor($personalOrganization, function () use ($personal, $personalOrganization): SchoolClass {
            $class = SchoolClass::factory()->recycle($personalOrganization)->create();
            $class->teachers()->attach($personal, ['role' => 'owner']);

            return $class;
        });

        $this->actingAs($personal)->get("/classes/{$class->ulid}/enrollment-exceptions")->assertNotFound();
    }

    #[Test]
    public function the_rectifications_page_links_to_the_exceptions_of_every_class(): void
    {
        $this->as($this->head)->get('/retificacoes')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('classifications/rectifications/Index')
                ->where('lessonClasses', fn ($classes) => collect($classes)->contains('ulid', $this->class->ulid)));
    }

    // ------------------------------------------------ the class page

    #[Test]
    public function the_class_page_of_the_teacher_says_who_grants_and_offers_no_actions(): void
    {
        $this->as($this->teacher)->get("/classes/{$this->class->ulid}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canGrantEnrollmentExceptions', false)
                ->where('exceptionsAreGrantedByOwner', true)
                // A non-observer class teacher may consult the history.
                ->has('enrollment_exception_history'));
    }

    #[Test]
    public function an_owner_who_also_teaches_the_class_gets_the_actions_on_the_class_page(): void
    {
        $this->inTenant(fn () => $this->class->teachers()->attach($this->head, ['role' => 'co_teacher']));

        $this->as($this->head)->get("/classes/{$this->class->ulid}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canGrantEnrollmentExceptions', true)
                ->where('exceptionsAreGrantedByOwner', false));
    }

    // ------------------------------------------------ the history

    #[Test]
    public function the_history_lists_every_decision_newest_first_with_its_justification(): void
    {
        $this->as($this->head)->put("{$this->base()}/exit-date", ['left_on' => '2026-11-05'])->assertSessionHasNoErrors();
        $this->as($this->head)->post("{$this->base()}/late-assessment", $this->justification())->assertSessionHasNoErrors();
        $this->as($this->head)->delete("{$this->base()}/late-assessment")->assertSessionHasNoErrors();
        $this->as($this->head)->post("{$this->base()}/reactivation", ['reason' => 'Regressou à turma em janeiro.', 'confirmed' => true])->assertSessionHasNoErrors();

        // The reactivated enrollment is no longer in the former list, and its history is still readable.
        $this->as($this->head)->get("/classes/{$this->class->ulid}/enrollment-exceptions")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('formerStudents', 0)
                ->has('history', 4)
                ->where('history.0.event', 'enrollment.reactivated')
                ->where('history.0.reason', 'Regressou à turma em janeiro.')
                ->where('history.0.by', 'Direção Teste')
                ->where('history.1.event', 'enrollment.late_assessment_revoked')
                ->where('history.1.reason', null)
                ->where('history.2.event', 'enrollment.late_assessment_authorized')
                ->where('history.2.reason', self::REASON)
                ->where('history.3.event', 'enrollment.exit_date_recorded')
                ->where('history.3.left_on', '2026-11-05')
                ->where('history.0.student', fn ($name) => is_string($name) && $name !== ''));
    }

    #[Test]
    public function the_history_reaches_the_class_teacher_but_not_an_observer_and_never_another_class(): void
    {
        $this->as($this->head)->post("{$this->base()}/late-assessment", $this->justification())->assertSessionHasNoErrors();

        $this->as($this->teacher)->get("/classes/{$this->class->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('enrollment_exception_history', 1)
                ->where('enrollment_exception_history.0.reason', self::REASON));

        $observer = User::factory()->create();
        DB::table('organization_memberships')->insertOrIgnore([
            'organization_id' => $this->organization->id, 'user_id' => $observer->getKey(), 'joined_at' => now()->subDay(),
        ]);
        $this->inTenant(fn () => $this->class->teachers()->attach($observer, ['role' => 'observer']));

        $this->as($observer)->get("/classes/{$this->class->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('enrollment_exception_history', null));

        // Another class of the same school with its own decision: not in this class's history.
        $otherClass = $this->inTenant(function (): SchoolClass {
            $class = SchoolClass::factory()->recycle($this->organization)->create();
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);
            Enrollment::factory()->recycle($this->organization)->create(['class_id' => $class->id, 'status' => 'left', 'left_on' => '2026-11-02']);

            return $class;
        });
        $otherEnrollment = $this->inTenant(fn (): Enrollment => Enrollment::where('class_id', $otherClass->id)->firstOrFail());
        $this->as($this->head)->post("/classes/{$otherClass->ulid}/students/{$otherEnrollment->ulid}/late-assessment", ['reason' => 'Outra turma, outra justificação.', 'confirmed' => true])->assertSessionHasNoErrors();

        $this->as($this->teacher)->get("/classes/{$this->class->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page->has('enrollment_exception_history', 1));
    }

    #[Test]
    public function an_observer_sees_that_an_authorization_is_in_force_but_not_its_justification(): void
    {
        $this->as($this->head)->post("{$this->base()}/late-assessment", $this->justification())->assertSessionHasNoErrors();

        $observer = User::factory()->create();
        DB::table('organization_memberships')->insertOrIgnore([
            'organization_id' => $this->organization->id, 'user_id' => $observer->getKey(), 'joined_at' => now()->subDay(),
        ]);
        $this->inTenant(fn () => $this->class->teachers()->attach($observer, ['role' => 'observer']));

        $this->as($observer)->get("/classes/{$this->class->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('former_students.0.late_assessment.authorized_at', fn ($at) => is_string($at))
                ->where('former_students.0.late_assessment.reason', null)
                ->where('enrollment_exception_history', null));

        // The class teacher who may consult the history does read it.
        $this->as($this->teacher)->get("/classes/{$this->class->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('former_students.0.late_assessment.reason', self::REASON));
    }

    #[Test]
    public function the_activity_pages_never_carry_the_justification(): void
    {
        $this->as($this->head)->post("{$this->base()}/late-assessment", $this->justification())->assertSessionHasNoErrors();

        $event = AuditEvent::where('event', 'enrollment.late_assessment_authorized')->sole();
        // Only in the properties, never in the summary the generic pages print.
        $this->assertSame(self::REASON, $event->properties['reason']);
        $this->assertStringNotContainsString(self::REASON, (string) $event->summary);

        // The head is the author of the event and owns the organization: both pages list it, by label.
        foreach (['/activity', '/activity/organization'] as $url) {
            $this->as($this->head)->get($url)->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('events', fn ($events) => collect($events)->contains('event', 'enrollment.late_assessment_authorized')
                    && ! str_contains((string) json_encode($events), self::REASON)));
        }
    }

    #[Test]
    public function an_institution_is_what_the_policy_reads_from_the_class_organization(): void
    {
        // Sanity: the fixture really is institutional and owned by the head.
        $organization = Organization::query()->findOrFail($this->organization->id);
        $this->assertSame(OrganizationType::Institutional, $organization->type);
        $this->assertTrue($this->head->owns($organization));
        $this->assertFalse($this->teacher->owns($organization));
    }
}
