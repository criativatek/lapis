<?php

namespace Tests\Feature\Classes;

use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Uma turma NOVA não nasce num ano encerrado ou arquivado (AcademicYearAcceptsNewClasses,
 * só na criação HTTP). Uma turma que já lá existe continua a editar-se como antes,
 * e a regra nunca deixa ver se um ano de outra organização está ou não encerrado.
 * Tudo fictício.
 */
class ClassInClosedYearTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    /**
     * @return array{year: AcademicYear, subject: Subject}
     */
    private function context(AcademicYearStatus $status, ?User $owner = null): array
    {
        $organization = ($owner ?? $this->user)->personalOrganization();

        return app(CurrentOrganization::class)->runFor($organization, fn () => [
            'year' => AcademicYear::factory()->recycle($organization)->create([
                'label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31', 'status' => $status,
            ]),
            'subject' => Subject::factory()->recycle($organization)->create(['name' => 'Matemática Fictícia']),
        ]);
    }

    private function classCount(?User $owner = null): int
    {
        return SchoolClass::withoutGlobalScope('organization')
            ->where('organization_id', ($owner ?? $this->user)->personalOrganization()->id)
            ->count();
    }

    /**
     * @return array<string, array{0: AcademicYearStatus, 1: string}>
     */
    public static function closedStatuses(): array
    {
        return [
            'encerrado' => [AcademicYearStatus::Closed, 'encerrado'],
            'arquivado' => [AcademicYearStatus::Archived, 'arquivado'],
        ];
    }

    /**
     * @return array<string, array{0: AcademicYearStatus}>
     */
    public static function closedStatusesOnly(): array
    {
        return ['encerrado' => [AcademicYearStatus::Closed], 'arquivado' => [AcademicYearStatus::Archived]];
    }

    /**
     * @return array<string, array{0: AcademicYearStatus}>
     */
    public static function openStatuses(): array
    {
        return ['rascunho' => [AcademicYearStatus::Draft], 'ativo' => [AcademicYearStatus::Active]];
    }

    #[Test]
    #[DataProvider('closedStatuses')]
    public function a_new_class_is_refused_in_a_closed_or_archived_year(AcademicYearStatus $status, string $word): void
    {
        $context = $this->context($status);

        $this->actingAs($this->user)
            ->postJson('/classes', ['label' => '7.º A', 'academic_year_id' => $context['year']->id, 'subject_id' => $context['subject']->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'academic_year_id' => "O ano letivo 2025/2026 já está {$word} e não recebe turmas novas. Escolha o ano letivo ativo (ou um em rascunho) para criar a turma.",
            ]);

        $this->assertSame(0, $this->classCount());
    }

    #[Test]
    #[DataProvider('openStatuses')]
    public function a_new_class_is_created_in_a_draft_or_active_year(AcademicYearStatus $status): void
    {
        $context = $this->context($status);

        $this->actingAs($this->user)
            ->post('/classes', ['label' => '7.º A', 'academic_year_id' => $context['year']->id, 'subject_id' => $context['subject']->id])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame(1, $this->classCount());
    }

    #[Test]
    public function the_creation_form_only_offers_open_years(): void
    {
        $organization = $this->user->personalOrganization();
        app(CurrentOrganization::class)->runFor($organization, function () use ($organization): void {
            AcademicYear::factory()->recycle($organization)->create(['label' => '2023/2024', 'starts_on' => '2023-09-01', 'ends_on' => '2024-08-31', 'status' => AcademicYearStatus::Archived]);
            AcademicYear::factory()->recycle($organization)->create(['label' => '2024/2025', 'starts_on' => '2024-09-01', 'ends_on' => '2025-08-31', 'status' => AcademicYearStatus::Closed]);
            AcademicYear::factory()->recycle($organization)->create(['label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31', 'status' => AcademicYearStatus::Active]);
            AcademicYear::factory()->recycle($organization)->create(['label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-08-31', 'status' => AcademicYearStatus::Draft]);
        });

        $this->actingAs($this->user)->get('/classes/create')->assertOk()->assertInertia(
            fn (Assert $page) => $page
                ->component('classes/Create')
                ->has('academicYears', 2)
                ->where('academicYears.0.label', '2026/2027')
                ->where('academicYears.1.label', '2025/2026'),
        );
    }

    #[Test]
    public function the_creation_form_says_when_every_year_is_closed(): void
    {
        $this->actingAs($this->user)->get('/classes/create')->assertInertia(
            fn (Assert $page) => $page->where('academicYears', [])->where('hasClosedYears', false),
        );

        $organization = $this->user->personalOrganization();
        app(CurrentOrganization::class)->runFor($organization, function () use ($organization): void {
            AcademicYear::factory()->recycle($organization)->create(['label' => '2023/2024', 'starts_on' => '2023-09-01', 'ends_on' => '2024-08-31', 'status' => AcademicYearStatus::Archived]);
            AcademicYear::factory()->recycle($organization)->create(['label' => '2024/2025', 'starts_on' => '2024-09-01', 'ends_on' => '2025-08-31', 'status' => AcademicYearStatus::Closed]);
        });

        $this->actingAs($this->user)->get('/classes/create')->assertInertia(
            fn (Assert $page) => $page->where('academicYears', [])->where('hasClosedYears', true),
        );
    }

    #[Test]
    #[DataProvider('closedStatusesOnly')]
    public function an_existing_class_in_a_closed_year_is_still_edited_as_before(AcademicYearStatus $status): void
    {
        $context = $this->context(AcademicYearStatus::Active);
        $this->actingAs($this->user)
            ->post('/classes', ['label' => '7.º A', 'academic_year_id' => $context['year']->id, 'subject_id' => $context['subject']->id])
            ->assertSessionHasNoErrors();
        $class = SchoolClass::withoutGlobalScope('organization')->firstOrFail();

        app(CurrentOrganization::class)->runFor($this->user->personalOrganization(), fn () => $context['year']->update(['status' => $status]));

        // Mesmo que o cliente envie o ano (o update nunca o lê), a regra da criação não corre aqui.
        $this->actingAs($this->user)
            ->put("/classes/{$class->ulid}", ['label' => '7.º A (corrigida)', 'academic_year_id' => $context['year']->id])
            ->assertSessionHasNoErrors()
            ->assertRedirect("/classes/{$class->ulid}");

        $this->assertSame('7.º A (corrigida)', SchoolClass::withoutGlobalScope('organization')->findOrFail($class->id)->label);
    }

    #[Test]
    public function another_organizations_closed_year_is_refused_without_revealing_its_state(): void
    {
        $other = User::factory()->create();
        $foreign = $this->context(AcademicYearStatus::Closed, $other);
        $own = $this->context(AcademicYearStatus::Active);

        $response = $this->actingAs($this->user)
            ->postJson('/classes', ['label' => '7.º A', 'academic_year_id' => $foreign['year']->id, 'subject_id' => $own['subject']->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['academic_year_id' => 'O registo selecionado é inválido.']);

        // Só a mensagem do isolamento: nada sobre o estado (nem a designação) do ano alheio.
        $this->assertSame(['O registo selecionado é inválido.'], $response->json('errors.academic_year_id'));
        $this->assertSame(0, $this->classCount());
        $this->assertSame(0, $this->classCount($other));
    }
}
