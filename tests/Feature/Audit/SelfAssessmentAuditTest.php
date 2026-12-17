<?php

namespace Tests\Feature\Audit;

use App\Models\AuditEvent;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\SelfAssessmentQuestionRole;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Assessment\SelfAssessmentTemplateProvider;
use App\Services\Audit\AuditLog;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\UsesSignedSelfAssessmentLinks;
use Tests\Feature\Audit\Concerns\ReadsAuditTrail;
use Tests\TestCase;

/**
 * O aluno que submete a autoavaliação na ligação pública não tem conta: o evento
 * fica na organização da turma, SEM causador, e nunca guarda respostas nem o URL.
 */
class SelfAssessmentAuditTest extends TestCase
{
    use ReadsAuditTrail, RefreshDatabase;
    use UsesSignedSelfAssessmentLinks;

    private User $teacher;

    /** @var array{0: string, 1: string, 2: string} */
    private array $context;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        $this->context = app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), function (): array {
            $class = SchoolClass::where('label', '7.º A')->firstOrFail();
            $period = $class->academicYear->periods()->where('sequence', 1)->firstOrFail();

            return [$class->ulid, $period->ulid, $class->enrollments()->orderBy('class_number')->firstOrFail()->ulid];
        });

        OrganizationSubscription::withoutGlobalScope('organization')
            ->where('organization_id', $this->teacher->personalOrganization()->getKey())
            ->delete();
        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $this->teacher->personalOrganization()->getKey(),
            'plan_id' => Plan::where('key', 'pro')->firstOrFail()->getKey(),
            'status' => SubscriptionStatus::Active,
            'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
        ]);
        app(Entitlements::class)->flush();
    }

    private function signedUrl(?Carbon $expiration = null): string
    {
        return URL::temporarySignedRoute('self-assessments.public.edit', $expiration ?? Carbon::now()->addDays(7), [
            'classUlid' => $this->context[0],
            'periodUlid' => $this->context[1],
            'enrollmentUlid' => $this->context[2],
        ]);
    }

    private function rationaleId(): int
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), function (): int {
            $class = SchoolClass::where('ulid', $this->context[0])->firstOrFail();

            return app(SelfAssessmentTemplateProvider::class)->forClass($class)
                ->questions->firstWhere('role', SelfAssessmentQuestionRole::Rationale)->id;
        });
    }

    #[Test]
    public function a_student_submission_leaves_one_event_without_causer_in_the_class_organization(): void
    {
        $url = $this->signedUrl();

        $this->submitThroughSignedLink($url, ['answers' => [], 'texts' => [$this->rationaleId() => 'Resposta secreta do aluno.']])->assertRedirect();

        $row = $this->auditEvent('self_assessment.submitted_by_student');

        $this->assertNull($row->causer_id);
        $this->assertSame($this->teacher->personalOrganization()->getKey(), $row->organization_id);
        $this->assertSame('Enrollment', $row->subject_type);
        $this->assertSame($this->context[2], $row->subject_ulid);
        $this->assertSame('student_public_link', $row->properties['origin']);
        $this->assertEqualsCanonicalizing(
            ['class_id', 'academic_period_id', 'enrollment_id', 'origin'],
            array_keys($row->properties),
        );
        // Sem respostas, sem URL, sem assinatura.
        $this->assertAuditRowHasNone($row, ['Resposta secreta', 'signature', 'expires', 'self-assessments', 'http']);
    }

    #[Test]
    public function a_logged_in_teacher_in_the_same_browser_is_never_the_causer(): void
    {
        $url = $this->signedUrl();

        $this->actingAs($this->teacher)
            ->submitThroughSignedLink($url, ['answers' => [], 'texts' => [$this->rationaleId() => 'Texto.']])
            ->assertRedirect();

        $this->assertNull($this->auditEvent('self_assessment.submitted_by_student')->causer_id);
    }

    #[Test]
    public function an_impersonation_session_does_not_become_the_causer_either(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();

        $this->actingAs($this->teacher)
            ->withSession(['impersonator_id' => $admin->getKey()])
            ->submitThroughSignedLink($this->signedUrl(), ['answers' => [], 'texts' => [$this->rationaleId() => 'Texto.']])
            ->assertRedirect();

        $row = $this->auditEvent('self_assessment.submitted_by_student');
        $this->assertNull($row->causer_id);
        $this->assertArrayNotHasKey('acting_as_user_id', $row->properties);
    }

    #[Test]
    public function one_submission_is_exactly_one_event_and_a_refused_link_writes_none(): void
    {
        // Validação falhada: sem evento.
        $this->submitThroughSignedLink($this->signedUrl(), ['answers' => 'não é uma lista'])->assertSessionHasErrors('answers');
        $this->assertCount(0, $this->auditEvents('self_assessment.submitted_by_student'));

        $this->submitThroughSignedLink($this->signedUrl(), ['answers' => [], 'texts' => [$this->rationaleId() => 'Texto.']])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->auditEvents('self_assessment.submitted_by_student'));

        // Ligação expirada: 403, sem evento novo.
        $this->submitThroughSignedLink($this->signedUrl(Carbon::now()->subMinute()), ['answers' => [], 'texts' => [$this->rationaleId() => 'Texto.']])->assertForbidden();
        // Já entregue: a ligação só o diz, sem evento novo.
        $this->submitThroughSignedLink($this->signedUrl(), ['answers' => [], 'texts' => [$this->rationaleId() => 'Outra.']])->assertRedirect('/auto/entregue');

        $this->assertCount(1, $this->auditEvents('self_assessment.submitted_by_student'));
    }

    #[Test]
    public function the_event_is_not_visible_to_another_organization(): void
    {
        $this->submitThroughSignedLink($this->signedUrl(), ['answers' => [], 'texts' => [$this->rationaleId() => 'Texto.']])->assertSessionHasNoErrors();

        $stranger = User::factory()->create();

        $visible = app(CurrentOrganization::class)->runFor(
            $stranger->personalOrganization(),
            fn () => AuditEvent::where('event', 'self_assessment.submitted_by_student')->count(),
        );

        $this->assertSame(0, $visible);
    }

    #[Test]
    public function record_without_causer_never_consults_the_session(): void
    {
        $this->actingAs($this->teacher);

        $row = app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), fn () => app(AuditLog::class)
            ->recordWithoutCauser('test.without_causer', null, 'Sem causador.', ['k' => 1]));

        $this->assertNull($row->causer_id);
        $this->assertSame($this->teacher->personalOrganization()->getKey(), $row->organization_id);
    }
}
