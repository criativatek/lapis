<?php

namespace Tests\Feature\ExperimentalAreas;

use App\Models\User;
use App\Support\ExperimentalAreas\PublicExperimentalAreas;
use App\Support\Help\HelpCenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A Educação Especial e Inclusão no site público (página inicial, /funcionalidades, /planos), o
 * botão que leva à área e o artigo do Centro de Ajuda — TUDO DEPENDENTE do estado da área.
 *
 * DESLIGADA, NADA MUDA: as páginas não recebem nenhuma chave nova, o botão não existe (404) e o
 * artigo não se lista nem se abre. As datas destes testes são FICTÍCIAS (2031): a data real vem
 * sempre da configuração, e um texto que a tivesse escrita falharia aqui.
 */
class ExperimentalAreaPublicPagesTest extends TestCase
{
    use RefreshDatabase;

    private const ARTICLE = 'accompaniment.experimentation';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2030-11-20 10:00:00', 'Europe/Lisbon'));
        $this->configureArea('off', null);
        config([
            'lapis.higher_education.self_service_enabled' => false,
            'lapis.higher_education.experimental_until' => null,
        ]);
    }

    private function configureArea(string $activation, ?string $until): void
    {
        config([
            'lapis.experimental_areas.accompaniment.activation' => $activation,
            'lapis.experimental_areas.accompaniment.until' => $until,
        ]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function publicPages(): array
    {
        return [
            'página inicial' => ['/', 'Welcome'],
            'funcionalidades' => ['/funcionalidades', 'marketing/Features'],
            'planos' => ['/planos', 'marketing/Plans'],
        ];
    }

    #[Test]
    #[DataProvider('publicPages')]
    public function with_the_area_off_the_public_pages_get_no_new_prop(string $path, string $component): void
    {
        $this->get($path)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component($component)->missing('experimentalAreas'));
    }

    #[Test]
    #[DataProvider('publicPages')]
    public function an_activation_without_a_date_or_with_a_past_date_shows_nothing(string $path, string $component): void
    {
        foreach ([null, '2030-11-19', 'amanhã'] as $until) {
            $this->configureArea('request', $until);

            $this->get($path)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component($component)->missing('experimentalAreas'));
        }
    }

    #[Test]
    #[DataProvider('publicPages')]
    public function in_request_mode_the_pages_carry_the_area_with_its_date_in_full(string $path, string $component): void
    {
        $this->configureArea('request', '2031-03-07');

        $this->get($path)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component($component)
                ->where('experimentalAreas.accompaniment.activation', 'request')
                ->where('experimentalAreas.accompaniment.until', '7 de março de 2031')
                ->where('experimentalAreas.accompaniment.href', '/experimentar/educacao-especial-e-inclusao')
                ->where('experimentalAreas.higherEducation', null)
                ->where('experimentalAreas.jointUntil', null));
    }

    #[Test]
    public function in_self_service_mode_the_page_says_so(): void
    {
        $this->configureArea('self_service', '2031-08-31');

        $this->get('/')
            ->assertInertia(fn (Assert $page) => $page
                ->where('experimentalAreas.accompaniment.activation', 'self_service')
                ->where('experimentalAreas.accompaniment.until', '31 de agosto de 2031'));
    }

    #[Test]
    public function the_last_day_counts_until_the_end_of_the_day_in_lisbon(): void
    {
        $this->configureArea('request', '2031-03-07');

        $this->travelTo(Carbon::parse('2031-03-07 23:59:00', 'Europe/Lisbon'));
        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('experimentalAreas.accompaniment.until', '7 de março de 2031'));

        $this->travelTo(Carbon::parse('2031-03-08 00:00:01', 'Europe/Lisbon'));
        $this->get('/')->assertInertia(fn (Assert $page) => $page->missing('experimentalAreas'));
        $this->get('/experimentar/educacao-especial-e-inclusao')->assertNotFound();
    }

    #[Test]
    public function the_date_is_written_in_full_in_portuguese(): void
    {
        $this->assertSame('1 de janeiro de 2032', PublicExperimentalAreas::longDate(Carbon::parse('2032-01-01 23:59:59', 'Europe/Lisbon')->toImmutable()));
        // Um instante em UTC que já é o dia seguinte em Lisboa (verão: UTC+1).
        $this->assertSame('1 de julho de 2031', PublicExperimentalAreas::longDate(Carbon::parse('2031-06-30 23:30:00', 'UTC')->toImmutable()));
    }

    #[Test]
    public function the_joint_block_needs_both_areas_open_to_the_public_with_the_same_date(): void
    {
        $this->configureArea('request', '2031-08-31');

        // O Superior só por concessão (sem ativação autónoma) não se anuncia como aberto.
        config(['lapis.higher_education.experimental_until' => '2031-08-31']);
        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('experimentalAreas.higherEducation', null)
            ->where('experimentalAreas.jointUntil', null));

        config(['lapis.higher_education.self_service_enabled' => true]);
        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('experimentalAreas.higherEducation.until', '31 de agosto de 2031')
            ->where('experimentalAreas.higherEducation.href', '/ensino-superior/ativar')
            ->where('experimentalAreas.jointUntil', '31 de agosto de 2031'));

        // Datas diferentes: uma frase com uma só data não fala das duas.
        config(['lapis.higher_education.experimental_until' => '2031-07-31']);
        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('experimentalAreas.higherEducation.until', '31 de julho de 2031')
            ->where('experimentalAreas.jointUntil', null));

        // O Superior aberto não faz aparecer nada com a Educação Especial desligada.
        $this->configureArea('off', '2031-08-31');
        config(['lapis.higher_education.experimental_until' => '2031-08-31']);
        $this->get('/')->assertInertia(fn (Assert $page) => $page->missing('experimentalAreas'));
    }

    #[Test]
    public function the_button_does_not_exist_with_the_area_off(): void
    {
        $this->get('/experimentar/educacao-especial-e-inclusao')->assertNotFound();

        $this->configureArea('self_service', null);
        $this->get('/experimentar/educacao-especial-e-inclusao')->assertNotFound();
    }

    #[Test]
    public function a_guest_goes_to_create_an_account_and_comes_back_to_the_area(): void
    {
        $this->configureArea('request', '2031-03-07');

        $this->get('/experimentar/educacao-especial-e-inclusao')
            ->assertRedirect(route('register'))
            ->assertSessionHas('url.intended', url('/experimentar/educacao-especial-e-inclusao'));
    }

    #[Test]
    public function a_signed_in_teacher_goes_to_the_area(): void
    {
        $this->configureArea('self_service', '2031-03-07');

        $this->actingAs(User::factory()->create())
            ->get('/experimentar/educacao-especial-e-inclusao')
            ->assertRedirect(route('accompaniment.index'));
    }

    #[Test]
    public function the_help_article_exists_only_while_the_area_is_not_off(): void
    {
        $user = User::factory()->create();

        $this->assertNull((new HelpCenter)->find(self::ARTICLE));
        $this->assertTrue((new HelpCenter)->search('experimentar educação especial')->every(fn ($article) => $article->id !== self::ARTICLE));
        $this->actingAs($user)->get('/help/'.self::ARTICLE)->assertNotFound();

        $this->configureArea('request', '2031-03-07');

        $article = (new HelpCenter)->find(self::ARTICLE);
        $this->assertNotNull($article);
        $this->assertSame('Experimentar a Educação Especial e Inclusão', $article->title);
        $text = implode("\n", $article->content);
        $this->assertStringContainsString('até 7 de março de 2031, inclusive', $text);
        $this->assertStringContainsString('«Pedir acesso experimental»', $text);
        $this->assertStringContainsString('Sem cartão de crédito. Sem compromisso de subscrição. Sem cobrança automática.', $text);
        $this->assertStringContainsString('consultar e exportar', $text);
        $this->assertStringNotContainsStringIgnoringCase('comunicação aumentativa', $text);
        $this->assertContains(self::ARTICLE, (new HelpCenter)->search('experimentar educação especial')->map(fn ($found) => $found->id)->all());

        $this->actingAs($user)->get('/help/'.self::ARTICLE)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('article.id', self::ARTICLE));

        $this->configureArea('self_service', '2031-03-07');
        $this->assertStringContainsString('«Experimentar Educação Especial»', implode("\n", (new HelpCenter)->find(self::ARTICLE)->content ?? []));
    }

    #[Test]
    public function the_help_article_does_not_invent_a_date_when_none_is_configured(): void
    {
        $this->configureArea('request', null);

        $article = (new HelpCenter)->find(self::ARTICLE);

        $this->assertNotNull($article);
        $this->assertDoesNotMatchRegularExpression('/\d{4}/', implode("\n", $article->content));
    }
}
