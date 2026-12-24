<?php

namespace Tests\Feature\AcademicYears;

use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Um ano letivo só NASCE em rascunho ou ativo. «Encerrado» e «Arquivado» saíram
 * da criação (o seletor e a validação), mas a edição e a mudança de estado de um
 * ano que já existe ficam exatamente como estavam. Tudo fictício.
 */
class AcademicYearCreationStatusTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'label' => '2026/2027',
            'starts_on' => '2026-09-01',
            'ends_on' => '2027-08-31',
            'status' => 'draft',
            'country_code' => 'PT',
            'region_code' => null,
            'periods' => [
                ['label' => '1.º Semestre', 'kind' => 'semester', 'sequence' => 1, 'starts_on' => '2026-09-14', 'ends_on' => '2027-01-29'],
                ['label' => '2.º Semestre', 'kind' => 'semester', 'sequence' => 2, 'starts_on' => '2027-02-01', 'ends_on' => '2027-06-16'],
            ],
        ], $overrides);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function closedStatuses(): array
    {
        return ['encerrado' => ['closed'], 'arquivado' => ['archived']];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function openStatuses(): array
    {
        return ['rascunho' => ['draft'], 'ativo' => ['active']];
    }

    #[Test]
    #[DataProvider('closedStatuses')]
    public function a_year_cannot_be_created_closed_or_archived(string $status): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson('/academic-years', $this->payload(['status' => $status]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'status' => 'Um ano letivo novo só pode ser criado como rascunho ou ativo. Encerre-o mais tarde, a partir da página do ano, quando terminar.',
            ]);

        $this->assertDatabaseCount('academic_years', 0);
        $this->assertDatabaseCount('academic_periods', 0);
    }

    #[Test]
    #[DataProvider('openStatuses')]
    public function a_year_is_created_as_draft_or_active(string $status): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/academic-years', $this->payload(['status' => $status]))
            ->assertSessionHasNoErrors()
            ->assertRedirect('/academic-years');

        $year = app(CurrentOrganization::class)->runFor($user->personalOrganization(), fn () => AcademicYear::query()->firstOrFail());
        $this->assertSame($status, $year->status->value);
    }

    #[Test]
    public function an_unknown_status_is_still_refused_on_creation(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson('/academic-years', $this->payload(['status' => 'reaberto']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
    }

    #[Test]
    public function the_creation_form_only_offers_draft_and_active(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/academic-years/create')->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page
                ->component('academic-years/Create')
                ->where('statuses', [
                    ['value' => 'draft', 'label' => 'Rascunho'],
                    ['value' => 'active', 'label' => 'Ativo'],
                ]),
        );
    }

    #[Test]
    public function the_edit_form_still_offers_every_status(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post('/academic-years', $this->payload(['status' => 'active']));
        $year = app(CurrentOrganization::class)->runFor($user->personalOrganization(), fn () => AcademicYear::query()->firstOrFail());

        $this->actingAs($user)->get("/academic-years/{$year->ulid}/edit")->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page
                ->where('statuses', array_map(
                    fn (AcademicYearStatus $status) => ['value' => $status->value, 'label' => $status->label()],
                    AcademicYearStatus::cases(),
                )),
        );
    }

    #[Test]
    #[DataProvider('closedStatuses')]
    public function an_existing_year_can_still_be_updated_to_closed_or_archived(string $status): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post('/academic-years', $this->payload(['status' => 'active']))->assertSessionHasNoErrors();
        $year = app(CurrentOrganization::class)->runFor($user->personalOrganization(), fn () => AcademicYear::query()->with('periods')->firstOrFail());

        $payload = $this->payload([
            'status' => $status,
            'periods' => $year->periods->map(fn ($period) => [
                'ulid' => $period->ulid,
                'label' => $period->label,
                'kind' => $period->kind->value,
                'sequence' => $period->sequence,
                'starts_on' => $period->starts_on->toDateString(),
                'ends_on' => $period->ends_on->toDateString(),
            ])->all(),
        ]);

        $this->actingAs($user)->put("/academic-years/{$year->ulid}", $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect('/academic-years');

        $this->assertSame($status, app(CurrentOrganization::class)->runFor($user->personalOrganization(), fn () => AcademicYear::query()->findOrFail($year->id))->status->value);
    }
}
