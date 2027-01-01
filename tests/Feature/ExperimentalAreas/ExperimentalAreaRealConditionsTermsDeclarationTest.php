<?php

namespace Tests\Feature\ExperimentalAreas;

use App\Models\ExperimentalAreaConditionAcceptance;
use App\Models\Organization;
use App\Models\User;
use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreaConditions;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use App\Support\Legal\TransversalAcceptance;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * As condições REAIS da Educação Especial (a configuração tal como está, sem injeção), com a declaração de
 * responsabilidade própria, ao lado da aceitação transversal: antes da data dos Termos com a declaração, a área tem a
 * sua; a partir dela, remete para a dos Termos, e quem aceitou a versão de base não aceita outra vez. Dados fictícios.
 */
class ExperimentalAreaRealConditionsTermsDeclarationTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->at('2027-01-04 10:00:00');
        config([
            'lapis.experimental_areas.accompaniment' => ['activation' => ExperimentalArea::REQUEST, 'until' => '2027-08-31', 'conditions_from' => '2027-01-01'],
            'lapis.legal.special_education_effective_from' => '2027-01-01',
            'lapis.legal.terms_responsibility_effective_from' => '2027-01-08',
        ]);

        $this->teacher = User::factory()->create(['name' => 'Professora Fictícia das Condições Reais']);
        $this->organization = $this->teacher->personalOrganization();
    }

    private function at(string $instant): void
    {
        $this->travelTo(CarbonImmutable::parse($instant, 'Europe/Lisbon'));
    }

    private function area(): ExperimentalArea
    {
        return ExperimentalAreas::for(ExperimentalAreas::ACCOMPANIMENT);
    }

    private function declaration(): string
    {
        return (string) config('experimental_area_conditions.accompaniment.responsibility_declaration');
    }

    private function requestAccess(): void
    {
        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->organization->id])
            ->post('/areas-experimentais/educacao-especial/pedido', [
                'accept' => '1',
                'version' => ExperimentalAreaConditions::version($this->area()),
                'until' => ExperimentalAreaConditions::until($this->area(), $this->organization->timezone),
            ])->assertSessionHasNoErrors();
    }

    #[Test]
    public function the_real_conditions_carry_their_own_declaration_until_the_terms_take_it_over(): void
    {
        $this->assertNotSame('', $this->declaration(), 'A configuração real tem a declaração de responsabilidade.');
        $base = (string) config('experimental_area_conditions.accompaniment.version');

        $before = ExperimentalAreaConditions::text($this->area(), 'Europe/Lisbon');
        $this->assertSame($base, $before['version']);
        $this->assertSame(['title' => 'Declaração de responsabilidade', 'body' => $this->declaration()], $before['declaration'] ?? null);

        $this->at('2027-01-09 10:00:00');
        $after = ExperimentalAreaConditions::text($this->area(), 'Europe/Lisbon');
        $encoded = json_encode($after, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $this->assertSame($base.config('legal_acceptance.version_suffix'), $after['version']);
        $this->assertStringNotContainsString($this->declaration(), $encoded);
        $this->assertSame('Declaração de Responsabilidade do Utilizador', $after['declaration']['title'] ?? null);
        $this->assertSame((string) config('legal_acceptance.experimental_areas.item.body'), $after['declaration']['body'] ?? null);
        // O resumo não ganha um ponto novo; a secção da declaração dá lugar à da remissão, no mesmo sítio.
        $this->assertSame($before['items'], $after['items']);
        $this->assertSame(
            array_search('Declaração de responsabilidade', array_column($before['sections'], 'heading'), true),
            array_search('Declaração de Responsabilidade do Utilizador', array_column($after['sections'], 'heading'), true),
        );
        $this->assertSame('Li e aceito as condições específicas da experimentação da Educação Especial e Inclusão.', $after['acceptance']);
        $this->assertSame($after['declaration'], ExperimentalAreaConditions::summary($this->area(), 'Europe/Lisbon')['declaration']);
    }

    #[Test]
    public function an_acceptance_of_the_real_base_version_stays_valid_alongside_the_transversal_acceptance(): void
    {
        $this->requestAccess();
        $acceptance = ExperimentalAreaConditionAcceptance::query()->withoutGlobalScope('organization')->sole();
        $this->assertStringContainsString($this->declaration(), $acceptance->accepted_text);

        $this->at('2027-01-09 10:00:00');

        // A aceitação transversal (uma vez) e a da área (a de base) valem juntas: ninguém aceita a área outra vez.
        $this->actingAs($this->teacher)->post(route('legal-acceptance.store'), ['accept_conditions' => '1', 'conditions_text_hash' => TransversalAcceptance::hash()])->assertRedirect();
        $this->assertTrue(TransversalAcceptance::isCurrent($this->teacher));
        $this->assertTrue(ExperimentalAreaConditions::isCurrent($this->organization, $acceptance->id, $this->area()));
        $this->assertSame($acceptance->id, ExperimentalAreaConditions::currentAcceptance($this->organization, $this->teacher, $this->area())?->id);
        $this->assertSame(1, ExperimentalAreaConditionAcceptance::query()->withoutGlobalScope('organization')->count());
    }

    #[Test]
    public function after_the_date_a_new_acceptance_of_the_real_conditions_records_the_remission(): void
    {
        $this->at('2027-01-09 10:00:00');
        $this->actingAs($this->teacher)->post(route('legal-acceptance.store'), ['accept_conditions' => '1', 'conditions_text_hash' => TransversalAcceptance::hash()])->assertRedirect();
        $this->requestAccess();

        $acceptance = ExperimentalAreaConditionAcceptance::query()->withoutGlobalScope('organization')->sole();
        $this->assertSame(ExperimentalAreaConditions::version($this->area()), $acceptance->version);
        $this->assertStringNotContainsString($this->declaration(), $acceptance->accepted_text);
        $this->assertStringContainsString('Declaração de Responsabilidade do Utilizador', $acceptance->accepted_text);
        $this->assertTrue(ExperimentalAreaConditions::isCurrent($this->organization, $acceptance->id, $this->area()));
    }
}
