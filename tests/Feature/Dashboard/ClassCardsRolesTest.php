<?php

namespace Tests\Feature\Dashboard;

use App\Models\AssessmentProfileVersion;
use App\Models\InstrumentStatus;
use App\Models\Intervention;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Dashboard\Concerns\BuildsDashboardFixtures;
use Tests\TestCase;

/**
 * Os cartões «As minhas turmas» pelo papel do professor e pelo tipo de turma (E20): titular, cotitular,
 * observador, grupo de apoio, turma sem perfil, plano Base.
 * SÓ DADOS FICTÍCIOS; o relógio já está parado ANTES de se criarem dados.
 */
class ClassCardsRolesTest extends TestCase
{
    use BuildsDashboardFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDashboardFixtures();
    }

    private function giveProfile(SchoolClass $class): void
    {
        $this->inTenant($this->organization, function () use ($class): void {
            $version = AssessmentProfileVersion::query()->first()
                ?? AssessmentProfileVersion::factory()->recycle([$this->organization, $this->schoolClass->academicYear, $this->schoolClass->subject])->create();
            $class->update(['assessment_profile_version_id' => $version->id]);
        });
    }

    private function otherTeacher(string $role, ?SchoolClass $class = null): User
    {
        $teacher = User::factory()->withoutOrganization()->create();
        $this->inTenant($this->organization, fn () => ($class ?? $this->schoolClass)->teachers()->attach($teacher, ['role' => $role]));

        return $teacher;
    }

    /** @return array<string, mixed> */
    private function card(?User $viewer = null, string $label = '7.º A'): array
    {
        $cards = $this->compose($viewer)['classes'];

        return collect($cards)->firstWhere('label', $label);
    }

    private function supportClass(string $label = 'Apoio 7.º'): SchoolClass
    {
        $class = $this->anotherClass($label);
        $this->inTenant($this->organization, fn () => $class->update(['is_support_class' => true]));

        return $class;
    }

    #[Test]
    public function the_owner_reads_titular_with_the_profile_choice_when_the_class_has_none(): void
    {
        $card = $this->card();

        $this->assertSame('owner', $card['role']);
        $this->assertFalse($card['is_support_class']);
        $this->assertFalse($card['has_profile']);
        $this->assertTrue($card['can_choose_profile']);
        $this->assertSame(route('classes.show', $this->schoolClass), $card['hrefs']['class']);
    }

    #[Test]
    public function a_co_teacher_reads_cotitular_and_is_only_told_that_the_profile_is_missing(): void
    {
        $co = $this->otherTeacher('co_teacher');

        $card = $this->card($co);

        $this->assertSame('co_teacher', $card['role']);
        $this->assertFalse($card['can_choose_profile']);
        $this->assertFalse($card['has_profile']);
        // Quem leciona (sem ser observador) tem pendências.
        $this->assertIsArray($card['pending']);
    }

    #[Test]
    public function an_observer_only_reads_and_has_no_pending_work(): void
    {
        $this->giveProfile($this->schoolClass);
        $this->instrumentFor($this->schoolClass, 'Ficha', '2026-10-20', InstrumentStatus::InCorrection);
        $observer = $this->otherTeacher('observer');

        $card = $this->card($observer);

        $this->assertSame('observer', $card['role']);
        $this->assertNull($card['pending']);
        $this->assertFalse($card['can_choose_profile']);
        // O progresso do período continua a ser consulta.
        $this->assertSame(1, $card['instruments']['in_correction']);
    }

    #[Test]
    public function a_support_group_has_no_progress_no_profile_choice_and_no_indicator(): void
    {
        $support = $this->supportClass();
        $this->instrumentFor($support, 'Ficha', '2026-10-20', InstrumentStatus::InCorrection);

        $card = $this->card(null, 'Apoio 7.º');

        $this->assertTrue($card['is_support_class']);
        $this->assertNull($card['instruments']);
        $this->assertFalse($card['can_choose_profile']);
        $this->assertSame('owner', $card['role']);
    }

    #[Test]
    public function a_pro_owner_with_a_profile_gets_the_per_class_destinations(): void
    {
        $this->giveProfile($this->schoolClass);
        $this->enroll('Ana Costa');
        $this->instrumentFor($this->schoolClass, 'Ficha de leitura', '2026-10-20', InstrumentStatus::InCorrection);

        $card = $this->card();

        $this->assertTrue($card['has_profile']);
        $this->assertFalse($card['can_choose_profile']);
        $this->assertSame(route('assessments.index', ['turma' => $this->schoolClass->ulid]), $card['hrefs']['assessments']);
        $this->assertSame(route('assessments.index', ['turma' => $this->schoolClass->ulid, 'status' => 'in_correction']), $card['hrefs']['corrections']);
        $this->assertSame(route('interventions.show', [$this->schoolClass, 'needs_review' => 1]), $card['hrefs']['reviews']);
        $this->assertSame(1, $card['pending']['corrections'], 'os elementos por corrigir contam também no Pro');
        $this->assertArrayNotHasKey('absences_this_week', $card);
        $this->assertArrayNotHasKey('open_interventions', $card);
    }

    #[Test]
    public function a_review_due_measure_counts_in_the_card_pending_work(): void
    {
        $enrollment = $this->enroll('Ana Costa');
        $this->inTenant($this->organization, fn () => Intervention::create([
            'class_id' => $this->schoolClass->id, 'enrollment_id' => $enrollment->id, 'academic_period_id' => $this->firstPeriod->id,
            'target_type' => InterventionTargetType::Student, 'domain_relation' => InterventionDomainRelation::None, 'intervention_type' => 'other',
            'purpose' => 'recovery', 'description' => 'Apoio.', 'started_on' => '2026-10-01', 'review_on' => '2026-10-20',
            'title' => 'Em curso', 'status' => InterventionStatus::InProgress,
        ]));

        $this->assertSame(1, $this->card()['pending']['reviews']);
    }

    #[Test]
    public function the_base_plan_keeps_the_roles_and_the_pending_work_without_the_timetable(): void
    {
        $this->giveProfile($this->schoolClass);
        $this->downgradeToBase();

        $card = $this->card();

        $this->assertSame('owner', $card['role']);
        $this->assertNull($card['next_lesson']);
        $this->assertIsArray($card['pending']);
    }
}
