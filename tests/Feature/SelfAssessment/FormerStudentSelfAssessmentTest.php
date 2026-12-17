<?php

namespace Tests\Feature\SelfAssessment;

use App\Models\Enrollment;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\SelfAssessment;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\UsesSignedSelfAssessmentLinks;
use Tests\TestCase;

/**
 * E09 — a self-assessment is new assessment data: a student who no longer
 * attends receives none, through the teacher's form or the student's signed
 * link, until the exceptional authorization exists. Reading stays allowed.
 */
class FormerStudentSelfAssessmentTest extends TestCase
{
    use RefreshDatabase;
    use UsesSignedSelfAssessmentLinks;

    protected User $teacher;

    protected string $classUlid;

    protected string $periodUlid;

    protected string $enrollmentUlid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        $organization = $this->teacher->personalOrganization();

        OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $organization->getKey())->delete();
        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->getKey(),
            'plan_id' => Plan::where('key', 'pro')->firstOrFail()->getKey(),
            'status' => SubscriptionStatus::Active,
            'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
        ]);
        app(Entitlements::class)->flush();

        app(CurrentOrganization::class)->runFor($organization, function (): void {
            $class = SchoolClass::where('label', '7.º A')->firstOrFail();
            $enrollment = $class->enrollments()->orderBy('class_number')->firstOrFail();
            $enrollment->forceFill(['status' => 'left', 'status_reason' => 'moved_class', 'left_on' => '2026-11-02'])->save();

            $this->classUlid = $class->ulid;
            $this->periodUlid = $class->academicYear->periods()->where('sequence', 1)->firstOrFail()->ulid;
            $this->enrollmentUlid = $enrollment->ulid;
        });
    }

    protected function authorize(): void
    {
        $this->actingAs($this->teacher)->post(
            "/classes/{$this->classUlid}/students/{$this->enrollmentUlid}/late-assessment",
            ['reason' => 'Autoavaliação pedida antes da saída.', 'confirmed' => true],
        )->assertSessionHasNoErrors();
    }

    protected function selfAssessmentCount(): int
    {
        return app(CurrentOrganization::class)->runFor(
            $this->teacher->personalOrganization(),
            fn (): int => SelfAssessment::count(),
        );
    }

    protected function teacherUrl(): string
    {
        return "/classes/{$this->classUlid}/self-assessments/{$this->periodUlid}/{$this->enrollmentUlid}";
    }

    protected function signedUrl(): string
    {
        return URL::temporarySignedRoute('self-assessments.public.edit', Carbon::now()->addDays(7), [
            'classUlid' => $this->classUlid,
            'periodUlid' => $this->periodUlid,
            'enrollmentUlid' => $this->enrollmentUlid,
        ]);
    }

    #[Test]
    public function the_teacher_form_refuses_a_former_student_and_accepts_once_authorized(): void
    {
        $this->actingAs($this->teacher)->post($this->teacherUrl(), ['answers' => []])->assertSessionHasErrors('enrollment');
        $this->assertSame(0, $this->selfAssessmentCount());

        // Reading is untouched.
        $this->actingAs($this->teacher)->get($this->teacherUrl())->assertOk();

        $this->authorize();

        $this->actingAs($this->teacher)->post($this->teacherUrl(), ['answers' => []])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->selfAssessmentCount());
    }

    #[Test]
    public function the_public_link_is_not_available_for_a_former_student_until_authorized(): void
    {
        $url = $this->signedUrl();

        $this->submitThroughSignedLink($url, ['answers' => []])->assertNotFound();
        $this->assertSame(0, $this->selfAssessmentCount());

        // The student does not read either (0.285.0).
        $this->get($url)->assertNotFound();

        $this->authorize();

        // Authorized, the form opens again and what is sent is saved.
        $this->openSignedLink($url)->assertOk();
        $this->submitThroughSignedLink($url, ['answers' => []])->assertRedirect();
        $this->assertSame(1, $this->selfAssessmentCount());
    }

    #[Test]
    public function an_active_student_is_not_affected(): void
    {
        $otherEnrollmentUlid = app(CurrentOrganization::class)->runFor(
            $this->teacher->personalOrganization(),
            fn (): string => Enrollment::where('class_id', SchoolClass::where('ulid', $this->classUlid)->firstOrFail()->id)
                ->active()->orderBy('class_number')->firstOrFail()->ulid,
        );

        $this->actingAs($this->teacher)
            ->post("/classes/{$this->classUlid}/self-assessments/{$this->periodUlid}/{$otherEnrollmentUlid}", ['answers' => []])
            ->assertSessionDoesntHaveErrors('enrollment');
    }

    #[Test]
    public function the_list_shows_a_former_student_apart_only_when_there_is_a_self_assessment_in_the_period(): void
    {
        $listUrl = "/classes/{$this->classUlid}/self-assessments/{$this->periodUlid}";

        // Nothing to consult: the former student is not listed at all.
        $this->actingAs($this->teacher)->get($listUrl)
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('self-assessments/Show')
                ->has('formerRows', 0)
                ->where('rows', fn ($rows) => ! collect($rows)->contains('enrollment_ulid', $this->enrollmentUlid)));

        // A self-assessment recorded under an exceptional authorization that
        // was then revoked: the answer exists, the student still left.
        $this->authorize();
        $this->actingAs($this->teacher)->post($this->teacherUrl(), ['answers' => []])->assertSessionHasNoErrors();
        $this->actingAs($this->teacher)->delete("/classes/{$this->classUlid}/students/{$this->enrollmentUlid}/late-assessment")->assertSessionHasNoErrors();

        $this->actingAs($this->teacher)->get($listUrl)
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('formerRows', 1)
                ->where('formerRows.0.enrollment_ulid', $this->enrollmentUlid)
                ->where('formerRows.0.state_label', fn ($label) => is_string($label) && $label !== '')
                ->where('formerRows.0.status', fn ($status) => is_string($status))
                ->where('rows', fn ($rows) => ! collect($rows)->contains('enrollment_ulid', $this->enrollmentUlid)));
    }

    #[Test]
    public function the_signed_links_page_still_offers_only_active_students(): void
    {
        // Opening the form derives the template the post is checked against.
        $this->actingAs($this->teacher)->get($this->teacherUrl())->assertOk();
        $this->authorize();
        $this->actingAs($this->teacher)->post($this->teacherUrl(), ['answers' => []])->assertSessionHasNoErrors();

        $this->actingAs($this->teacher)->get("/classes/{$this->classUlid}/self-assessments/{$this->periodUlid}/links")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('rows', fn ($rows) => ! collect($rows)->contains('enrollment_ulid', $this->enrollmentUlid)));
    }

    #[Test]
    public function the_edit_page_of_a_former_student_says_it_is_consultation_only_until_authorized(): void
    {
        $this->actingAs($this->teacher)->get($this->teacherUrl())
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('self-assessments/Edit')
                ->where('acceptsNewAssessments', false)
                ->where('enrollmentStateLabel', fn ($label) => is_string($label) && $label !== ''));

        $this->authorize();

        $this->actingAs($this->teacher)->get($this->teacherUrl())
            ->assertInertia(fn (AssertableInertia $page) => $page->where('acceptsNewAssessments', true));
    }
}
