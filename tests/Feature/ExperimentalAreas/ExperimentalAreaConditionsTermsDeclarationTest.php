<?php

namespace Tests\Feature\ExperimentalAreas;

use App\Models\ExperimentalAccessRequest;
use App\Models\ExperimentalAccessRequestStatus;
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
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A TRANSIÇÃO DAS CONDIÇÕES DA EDUCAÇÃO ESPECIAL PARA A DECLARAÇÃO DOS TERMOS, sem reconfirmações sucessivas.
 *
 * Até à versão dos Termos com a Declaração de Responsabilidade do Utilizador, as condições da área têm uma declaração
 * própria (versão de base, simulada aqui como em `educacao-especial-experimental-3`: um item e uma secção com `id`
 * `responsibility_declaration`). A partir da data, a área passa à versão DERIVADA, que remete para os Termos em vez de
 * repetir a declaração — e as aceitações da versão de base CONTINUAM A VALER. Dados fictícios.
 */
class ExperimentalAreaConditionsTermsDeclarationTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private const DECLARATION = 'Declaro, de forma fictícia para o ensaio, que exerço a minha atividade no âmbito das minhas funções profissionais.';

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->at('2027-01-04 10:00:00');

        $base = (array) config('experimental_area_conditions.accompaniment');
        // Com ou sem a v3 já na configuração (depois da integração da Educação Especial): tira-se a declaração que lá
        // estiver e injeta-se a do ensaio, para o teste não depender da versão de base.
        $declarationFree = fn (array $elements): array => array_values(array_filter($elements, fn (array $element): bool => ($element['id'] ?? null) !== 'responsibility_declaration'));
        $base['items'] = $declarationFree($base['items']);
        $base['sections'] = $declarationFree($base['sections']);
        $base['version'] = 'educacao-especial-experimental-3';
        $base['items'][] = ['id' => 'responsibility_declaration', 'title' => 'Declaração de responsabilidade.', 'body' => self::DECLARATION];
        array_splice($base['sections'], 4, 0, [['id' => 'responsibility_declaration', 'heading' => 'Declaração de responsabilidade', 'body' => ['«'.self::DECLARATION.'»']]]);
        $base['acceptance'] = 'Li e aceito as condições específicas da experimentação da Educação Especial e Inclusão e a declaração de responsabilidade.';

        config([
            'experimental_area_conditions.accompaniment' => $base,
            'lapis.experimental_areas.accompaniment' => ['activation' => ExperimentalArea::REQUEST, 'until' => '2027-08-31', 'conditions_from' => '2027-01-01'],
            'lapis.legal.special_education_effective_from' => '2027-01-01',
            'lapis.legal.terms_responsibility_effective_from' => '2027-01-08',
        ]);

        $this->teacher = User::factory()->create(['name' => 'Professora Fictícia da Transição']);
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

    private function requestAccess(): void
    {
        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->organization->id])
            ->post('/areas-experimentais/educacao-especial/pedido', [
                'accept' => '1',
                'version' => ExperimentalAreaConditions::version($this->area()),
                'until' => ExperimentalAreaConditions::until($this->area(), $this->organization->timezone),
            ])->assertSessionHasNoErrors();
    }

    private function acceptTransversally(User $user): void
    {
        $this->actingAs($user)->post(route('legal-acceptance.store'), ['accept_conditions' => '1', 'conditions_text_hash' => TransversalAcceptance::hash()])->assertRedirect();
    }

    #[Test]
    public function before_the_date_the_area_keeps_its_own_declaration(): void
    {
        $text = ExperimentalAreaConditions::text($this->area(), 'Europe/Lisbon');

        $this->assertSame('educacao-especial-experimental-3', ExperimentalAreaConditions::version($this->area()));
        $this->assertContains(self::DECLARATION, array_column($text['items'], 'body'));
        $this->assertStringContainsString('declaração de responsabilidade', $text['acceptance']);
    }

    #[Test]
    public function from_the_date_the_conditions_remit_to_the_terms_and_do_not_repeat_the_declaration(): void
    {
        $this->at('2027-01-09 10:00:00');
        $text = ExperimentalAreaConditions::text($this->area(), 'Europe/Lisbon');

        $this->assertSame('educacao-especial-experimental-3'.config('legal_acceptance.version_suffix'), ExperimentalAreaConditions::version($this->area()));
        $everything = json_encode($text, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(self::DECLARATION, $everything);
        $this->assertSame('Li e aceito as condições específicas da experimentação da Educação Especial e Inclusão.', $text['acceptance']);
        $this->assertContains('Declaração de Responsabilidade do Utilizador.', array_column($text['items'], 'title'));
        $this->assertContains('Declaração de Responsabilidade do Utilizador', array_column($text['sections'], 'heading'));
        // A remissão fica no lugar da declaração, e o resto das condições particulares fica como estava.
        $this->assertSame(4, array_search('Declaração de Responsabilidade do Utilizador', array_column($text['sections'], 'heading'), true));
        $this->assertCount(count((array) config('experimental_area_conditions.accompaniment.items')), $text['items']);
        $this->assertStringContainsString('É gratuita durante a experimentação', $everything);
        $this->assertStringContainsString('30 dias', $everything);

        // A página pública mostra a versão que remete.
        $this->get('/condicoes-educacao-especial')->assertOk()->assertInertia(fn ($page) => $page
            ->where('document.version', ExperimentalAreaConditions::version($this->area())));
    }

    #[Test]
    public function an_acceptance_of_the_base_version_stays_valid_and_nobody_accepts_again(): void
    {
        $this->requestAccess();
        $acceptance = ExperimentalAreaConditionAcceptance::query()->withoutGlobalScope('organization')->sole();
        $this->assertSame('educacao-especial-experimental-3', $acceptance->version);

        $this->at('2027-01-09 10:00:00');

        $this->assertTrue(ExperimentalAreaConditions::isCurrent($this->organization, $acceptance->id, $this->area()));
        $this->assertSame($acceptance->id, ExperimentalAreaConditions::currentAcceptance($this->organization, $this->teacher, $this->area())?->id);
        $this->assertSame(
            ['educacao-especial-experimental-3'.config('legal_acceptance.version_suffix'), 'educacao-especial-experimental-3'],
            ExperimentalAreaConditions::acceptedVersions($this->area()),
        );

        // A plataforma aprova o pedido feito antes da data sem pedir outra aceitação.
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();
        $this->acceptTransversally($admin);
        $request = ExperimentalAccessRequest::query()->withoutGlobalScope('organization')->sole();
        $this->actingAs($admin)->post('/admin/experimental-access/'.$request->ulid.'/approve')->assertSessionHasNoErrors();

        $this->assertSame(ExperimentalAccessRequestStatus::Approved, $request->fresh()?->status);
        $this->assertSame(1, ExperimentalAreaConditionAcceptance::query()->withoutGlobalScope('organization')->count());
    }

    #[Test]
    public function an_acceptance_of_the_base_version_with_another_text_is_not_equivalent(): void
    {
        $this->requestAccess();
        $acceptance = ExperimentalAreaConditionAcceptance::query()->withoutGlobalScope('organization')->sole();

        // O texto de base muda sem mudar a versão: a aceitação deixa de corresponder, antes e depois da data.
        config(['experimental_area_conditions.accompaniment.items.0.body' => '(até :until). Texto fictício alterado.']);
        $this->assertFalse(ExperimentalAreaConditions::isCurrent($this->organization, $acceptance->id, $this->area()));
        $this->at('2027-01-09 10:00:00');
        $this->assertFalse(ExperimentalAreaConditions::isCurrent($this->organization, $acceptance->id, $this->area()));
    }

    #[Test]
    public function after_the_date_a_new_acceptance_records_the_derived_version_and_its_text(): void
    {
        $this->at('2027-01-09 10:00:00');
        $this->acceptTransversally($this->teacher);
        $this->requestAccess();

        $acceptance = ExperimentalAreaConditionAcceptance::query()->withoutGlobalScope('organization')->sole();
        $this->assertSame(ExperimentalAreaConditions::version($this->area()), $acceptance->version);
        $this->assertStringNotContainsString(self::DECLARATION, $acceptance->accepted_text);
        $this->assertTrue(ExperimentalAreaConditions::isCurrent($this->organization, $acceptance->id, $this->area()));
    }

    #[Test]
    public function the_remission_text_is_tied_to_its_version_suffix(): void
    {
        /** @var array<string, mixed> $config */
        $config = (array) config('legal_acceptance');
        $suffix = $config['version_suffix'];
        unset($config['version_suffix']);

        $this->assertSame(
            ['+declaracao-nos-termos-1' => '457c20ec9773af815655d5b9f6443cc5f7d734c58e8f874c99df219d0de546f1'],
            [$suffix => hash('sha256', (string) json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))],
            'O texto da remissão mudou: muda o `version_suffix` e atualiza aqui o hash.',
        );
    }
}
