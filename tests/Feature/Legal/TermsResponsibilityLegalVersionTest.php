<?php

namespace Tests\Feature\Legal;

use App\Models\User;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\PrivacyVersion;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A VERSÃO DOS TERMOS COM A «DECLARAÇÃO DE RESPONSABILIDADE DO UTILIZADOR» (modelo transversal de aceitação).
 *
 * Uma data, vazia por defeito: `lapis.legal.terms_responsibility_effective_from`. Sem ela — ou com uma data futura,
 * inválida ou anterior à primeira admissível — os documentos ficam byte a byte como estavam. Anuncia-se 7 dias antes
 * (faixa e `?versao=proxima`). Em vigor, os Termos ganham a secção da declaração, com âncora permanente, a Política
 * descreve o registo da aceitação, o Acordo não muda.
 */
class TermsResponsibilityLegalVersionTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2027-01-08';

    private const HEADING = 'Declaração de Responsabilidade do Utilizador';

    protected function setUp(): void
    {
        parent::setUp();
        // Como em produção a partir de 01/01/2027: a partilha e a Educação Especial em vigor, o superior a 04/01.
        config([
            'lapis.legal.ai_provider_effective_from' => '2026-12-07',
            'lapis.legal.ai_usage_records_effective_from' => '2026-12-13',
            'lapis.legal.ai_second_provider_effective_from' => '2026-12-24',
            'lapis.legal.material_sharing_effective_from' => '2027-01-01',
            'lapis.legal.special_education_effective_from' => '2027-01-01',
            'lapis.legal.higher_education_effective_from' => '2027-01-04',
            'lapis.legal.higher_education_conditions_published_on' => '2026-12-28',
        ]);
    }

    private function at(string $instant): void
    {
        $this->travelTo(CarbonImmutable::parse($instant, (string) config('app.timezone')));
    }

    private function date(?string $date): void
    {
        config(['lapis.legal.terms_responsibility_effective_from' => $date]);
    }

    /** @return list<mixed> */
    private function everything(): array
    {
        return [
            LegalDocuments::terms(), LegalDocuments::terms(upcoming: true),
            LegalDocuments::privacy(), LegalDocuments::processing(), LegalDocuments::subprocessors(),
            LegalDocuments::privacy(upcoming: true), LegalDocuments::processing(upcoming: true),
            PrivacyVersion::effectiveDate(), LegalDocuments::termsVersion(), LegalDocuments::documentVersions(),
            LegalDocuments::acceptableDocumentVersions(), LegalDocuments::declarationVersion(), PrivacyVersion::latestChange(),
        ];
    }

    /** @return array{heading: string, body: list<string>, id?: string}|null */
    private function declarationSection(array $document): ?array
    {
        return collect($document['sections'])->firstWhere('heading', self::HEADING);
    }

    #[Test]
    public function no_date_is_configured_by_default(): void
    {
        $this->assertNull(config('lapis.legal.terms_responsibility_effective_from'));
    }

    /** @return array<string, array{string|null}> */
    public static function datesThatDoNotPublish(): array
    {
        return [
            'sem data' => [null],
            'data vazia' => [''],
            'data futura, fora do anúncio' => ['2027-02-20'],
            'data inválida' => ['2027-02-30'],
            // Já chegou, mas é anterior à primeira data admissível.
            'véspera da primeira data admissível' => ['2026-12-31'],
            'data retroativa' => ['2026-12-01'],
        ];
    }

    #[Test]
    #[DataProvider('datesThatDoNotPublish')]
    public function without_a_date_in_force_everything_stays_byte_for_byte_as_it_was(?string $date): void
    {
        $this->at('2027-01-09 10:00:00');
        $this->date(null);
        $before = json_encode($this->everything(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $this->date($date);
        $after = json_encode($this->everything(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $this->assertSame(hash('sha256', $before), hash('sha256', $after));
        $this->assertArrayNotHasKey('upcoming', LegalDocuments::terms(), 'Sem a data, os Termos nem ganham as chaves do anúncio.');
        $this->assertNull(LegalDocuments::declarationVersion());
    }

    #[Test]
    public function a_date_before_the_first_admissible_one_is_refused_and_logged_once(): void
    {
        $this->at('2027-01-09 10:00:00');
        Log::spy();
        $this->date('2026-12-31');

        $this->assertFalse(PrivacyVersion::describesTermsResponsibility());
        $this->assertNull(PrivacyVersion::termsResponsibilityDate());
        PrivacyVersion::termsResponsibilityDate();

        Log::shouldHaveReceived('warning')->once();
    }

    /**
     * A PRIMEIRA DATA ADMISSÍVEL VALE. Com a data a 2027-01-01, como a partilha e a Educação Especial: na véspera nada
     * muda nos documentos em vigor; a partir das 00:00 a declaração está nos Termos e é a versão que se regista.
     */
    #[Test]
    public function the_first_admissible_date_is_accepted_and_in_force_that_day(): void
    {
        $this->assertSame('2027-01-01', PrivacyVersion::TERMS_RESPONSIBILITY_FIRST_DATE);
        Log::spy();
        $this->date('2027-01-01');

        $this->at('2026-12-31 23:59:59');
        $this->assertFalse(PrivacyVersion::describesTermsResponsibility());
        $this->assertTrue(PrivacyVersion::announcesTermsResponsibility());
        $this->assertNull($this->declarationSection(LegalDocuments::terms()));
        $this->assertNull(LegalDocuments::declarationVersion());

        $this->at('2027-01-01 00:00:01');
        $this->assertTrue(PrivacyVersion::describesTermsResponsibility());
        $this->assertFalse(PrivacyVersion::announcesTermsResponsibility());
        $terms = LegalDocuments::terms();
        $this->assertNotNull($this->declarationSection($terms));
        $this->assertSame('2027-01-01', $terms['effective_from']);
        $this->assertSame('2027-01-01', LegalDocuments::termsVersion());
        $this->assertSame('2027-01-01', LegalDocuments::declarationVersion());

        // A versão geral do superior, a 04/01, muda a data dos Termos; a declaração continua a mesma versão.
        $this->at('2027-01-04 12:00:00');
        $this->assertSame('2027-01-04', LegalDocuments::termsVersion());
        $this->assertSame('2027-01-01', LegalDocuments::declarationVersion());
        $this->assertNotNull($this->declarationSection(LegalDocuments::terms()));

        Log::shouldNotHaveReceived('warning');
    }

    /**
     * OS TERMOS COM A DECLARAÇÃO NÃO FIXAM UM PRAZO DE AVISO: falam de uma antecedência adequada e razoável. O anúncio
     * na aplicação (ADVANCE_NOTICE_DAYS) é prática interna e não aparece no texto.
     */
    #[Test]
    public function the_terms_with_the_declaration_do_not_fix_a_notice_period(): void
    {
        $this->date('2027-01-01');
        $this->at('2027-01-01 00:00:01');

        $changes = implode(' ', collect(LegalDocuments::terms()['sections'])->firstWhere('heading', 'Alterações a estes Termos')['body']);
        $this->assertStringContainsString('Quando uma alteração exigir uma nova aceitação, avisamos através da aplicação com uma antecedência adequada e razoável, respeitando os prazos legalmente aplicáveis, e damos a ler a nova versão antes de produzir efeitos', $changes);
        $this->assertDoesNotMatchRegularExpression('/\d+\s+dias/u', $changes);
    }

    #[Test]
    public function the_version_is_announced_seven_days_before_with_a_preview(): void
    {
        $this->date(self::DATE);
        $this->at('2027-01-01 00:00:00');

        // Anunciada: os Termos em vigor não mudam, dizem que vem uma versão nova e dão-na a ler.
        $this->assertTrue(PrivacyVersion::announcesTermsResponsibility());
        $terms = LegalDocuments::terms();
        $this->assertNull($this->declarationSection($terms));
        $this->assertSame(['effective_from' => self::DATE, 'href' => '/termos?versao=proxima'], $terms['upcoming']);
        $this->assertFalse($terms['preview']);
        $this->assertNotSame(self::DATE, LegalDocuments::termsVersion());

        $preview = LegalDocuments::terms(upcoming: true);
        $this->assertTrue($preview['preview']);
        $this->assertSame(self::DATE, $preview['effective_from']);
        $this->assertNotNull($this->declarationSection($preview));
        // A pré-visualização não muda a versão que se regista.
        $this->assertNotSame(self::DATE, LegalDocuments::termsVersion());

        // Aviso próprio na faixa: nenhuma outra versão o cala (a partilha e a Educação Especial entram no mesmo dia).
        $this->assertTrue(PrivacyVersion::pendingTermsResponsibilityNotice(now()->subDay()));
        $this->assertSame(PrivacyVersion::termsResponsibilityNoticeAt()?->toIso8601String(), PrivacyVersion::termsResponsibilityAnnouncementAt()?->toIso8601String());
        $this->assertFalse(PrivacyVersion::pendingTermsResponsibilityNotice(now()));

        // A Política também se anuncia (muda uma frase) — depois do superior, que se anuncia antes e entra primeiro;
        // o Acordo não muda e não anuncia esta versão.
        $this->at('2027-01-05 09:00:00');
        $this->assertSame(self::DATE, LegalDocuments::privacy()['upcoming']['effective_from'] ?? null);
        $this->assertNull(LegalDocuments::processing()['upcoming']);

        // Um dia antes do anúncio, nada.
        $this->at('2026-12-31 23:59:00');
        $this->assertFalse(PrivacyVersion::announcesTermsResponsibility());
        $this->assertArrayNotHasKey('upcoming', LegalDocuments::terms());
    }

    #[Test]
    public function in_force_the_terms_carry_the_declaration_with_a_permanent_anchor(): void
    {
        $this->date(self::DATE);
        $this->at('2027-01-08 00:00:00');

        $terms = LegalDocuments::terms();
        $section = $this->declarationSection($terms);

        $this->assertNotNull($section);
        $this->assertSame('declaracao-de-responsabilidade', $section['id'] ?? null);
        $this->assertSame(LegalDocuments::DECLARATION_ANCHOR, $section['id']);
        $this->assertSame(self::DATE, $terms['effective_from']);
        $this->assertSame(self::DATE, LegalDocuments::termsVersion());
        $this->assertSame(self::DATE, LegalDocuments::declarationVersion());
        $this->assertNull($terms['upcoming']);

        $text = implode(' ', $section['body']);
        // O sentido da redação base do responsável, revisto.
        $this->assertStringContainsString('no exercício da sua atividade profissional', $text);
        $this->assertStringContainsString('por conta própria ou ao serviço de uma escola, agrupamento, instituição de ensino superior, entidade formadora ou outra entidade', $text);
        $this->assertStringContainsString('legitimidade e das autorizações necessárias', $text);
        $this->assertStringContainsString('adequados, pertinentes e limitados ao que é necessário', $text);
        $this->assertStringContainsString('introduz, consulta, importa, exporta ou partilha', $text);
        $this->assertStringContainsString('deveres de confidencialidade', $text);
        // Poderes de representação: só quem os tem; quem não os tem não vincula a entidade e não tem de os declarar.
        $this->assertStringContainsString('Não lhe é pedido que declare poderes que não tem', $text);
        $this->assertStringContainsString('a sua aceitação do Acordo não vincula essa entidade', $text);
        $this->assertStringContainsString('Um acordo já celebrado com a entidade prevalece e não é substituído nem duplicado', $text);
        // Não exclui responsabilidades da Horizonlevel nem substitui o fundamento do tratamento.
        $this->assertStringContainsString('que esta declaração não exclui nem transfere', $text);
        $this->assertStringContainsString('não substitui o fundamento jurídico do tratamento', $text);
        $this->assertStringContainsString('nem equivale ao consentimento dos titulares', $text);
        // Transversal e uma só vez.
        $this->assertStringContainsString('incluindo os que venham a existir', $text);
        $this->assertStringContainsString('não volta a ser pedida em cada ação nem em cada área', $text);
        $this->assertDoesNotMatchRegularExpression('/\b(você|tu)\b/iu', $text);

        // A secção vem logo a seguir a «Proteção de dados: quem responde pelo quê».
        $headings = array_column($terms['sections'], 'heading');
        $this->assertSame(array_search('Proteção de dados: quem responde pelo quê', $headings, true) + 1, array_search(self::HEADING, $headings, true));

        // A aceitação diz a caixa única, o registo e o que acontece a quem não aceita.
        $acceptance = implode(' ', collect($terms['sections'])->firstWhere('heading', 'Aceitação e versões destes Termos')['body']);
        $this->assertStringContainsString('numa única caixa de aceitação', $acceptance);
        $this->assertStringContainsString('Não precisa de abrir cada documento para aceitar', $acceptance);
        $this->assertStringContainsString('consultar, guardar e imprimir', $acceptance);
        $this->assertStringContainsString('impressão digital (hash) do texto apresentado', $acceptance);
        $this->assertStringContainsString('Não guardamos o endereço IP nem o identificador do navegador', $acceptance);
        $this->assertStringContainsString('ficam suspensas a criação e a alteração de informação, incluindo a exportação das pautas para o INOVAR, que as confirma. Consultar, exportar e apagar os seus dados', $acceptance);
        $this->assertStringContainsString('as opções de privacidade', $acceptance);
        $this->assertStringContainsString('Nada é apagado por esse motivo', $acceptance);

        // Só os Termos e a Política mudam de data; o Acordo fica.
        $versions = LegalDocuments::documentVersions();
        $this->assertSame(self::DATE, $versions['terms_version']);
        $this->assertSame(self::DATE, $versions['privacy_version']);
        $this->assertNotSame(self::DATE, $versions['processing_version']);

        $privacy = json_encode(LegalDocuments::privacy(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('O registo das aceitações das condições de utilização', $privacy);
        $this->assertStringNotContainsString('A versão dos Termos que aceitou e a data em que o fez.', $privacy);
    }

    /**
     * A VERSÃO DA DECLARAÇÃO É A DATA EM QUE O SEU TEXTO ENTROU EM VIGOR. Mudar o texto sem uma data nova afirmaria
     * que quem aceitou aceitou um texto que nunca viu: muda-se a data (nova aceitação de todos) e atualiza-se aqui.
     */
    #[Test]
    public function the_declaration_text_is_tied_to_its_version(): void
    {
        $this->date('2027-01-01');
        $this->at('2027-01-01 09:00:00');

        $section = $this->declarationSection(LegalDocuments::terms());

        $this->assertSame(
            ['2027-01-01' => 'aef79cb74a134e25501674897e36210c014e70ed83a9061ee5df5553645cdf95'],
            [LegalDocuments::declarationVersion() => hash('sha256', (string) json_encode($section['body'] ?? [], JSON_UNESCAPED_UNICODE))],
            'O texto da Declaração de Responsabilidade mudou: é uma versão nova, com data nova e nova aceitação (docs/legal.md).',
        );
    }

    #[Test]
    public function the_processing_agreement_text_does_not_change(): void
    {
        $this->at('2027-01-09 10:00:00');
        $this->date(null);
        $before = LegalDocuments::processing();
        $this->date(self::DATE);

        $this->assertSame($before, LegalDocuments::processing());
    }

    #[Test]
    public function the_declaration_is_not_repeated_by_the_duties_of_the_higher_education_version(): void
    {
        $this->at('2027-01-09 10:00:00');
        $this->date(null);
        $duties = implode(' ', collect(LegalDocuments::terms()['sections'])->firstWhere('heading', 'Proteção de dados: quem responde pelo quê')['body']);
        $this->assertStringContainsString('— usar o Lapispro no âmbito das suas funções', $duties, 'Ponto de partida: a versão do superior em vigor tem a lista de deveres.');

        $this->date(self::DATE);
        $terms = LegalDocuments::terms();
        $duties = implode(' ', collect($terms['sections'])->firstWhere('heading', 'Proteção de dados: quem responde pelo quê')['body']);

        $this->assertStringContainsString('além do que declara na Declaração de Responsabilidade do Utilizador', $duties);
        $this->assertStringNotContainsString('— usar o Lapispro no âmbito das suas funções', $duties);
        $this->assertStringNotContainsString('— introduzir apenas dados que possa legitimamente tratar', $duties);
        $this->assertStringContainsString('— proteger as suas credenciais', $duties);
        $this->assertStringContainsString('O que nos cabe a nós', $duties);

        // «Não equivale ao consentimento» diz-se uma vez, na declaração.
        $everything = json_encode($terms['sections'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->assertSame(1, substr_count($everything, 'consentimento dos'));
    }

    #[Test]
    public function the_terms_page_renders_the_anchor_and_the_preview(): void
    {
        $this->date(self::DATE);
        $this->at('2027-01-03 12:00:00');

        $this->get('/termos?versao=proxima')->assertOk()->assertInertia(fn ($page) => $page
            ->component('legal/Document')
            ->where('document.preview', true)
            ->where('document.effective_from', self::DATE));

        $this->at('2027-01-08 09:00:00');
        $response = $this->get('/termos')->assertOk();
        $sections = $response->viewData('page')['props']['document']['sections'];
        $this->assertContains('declaracao-de-responsabilidade', array_column($sections, 'id'));
    }

    #[Test]
    public function the_announcement_reaches_the_notice_once_and_then_stops(): void
    {
        $this->date(self::DATE);
        $this->at('2027-01-02 12:00:00');
        $user = User::factory()->create(['privacy_notice_dismissed_at' => now()->subDays(5)]);

        $this->actingAs($user)->get('/settings/profile')->assertInertia(fn ($page) => $page
            ->where('auth.privacy_notice_terms_responsibility', ['effective_from' => self::DATE, 'in_force' => false]));

        $user->forceFill(['privacy_notice_dismissed_at' => now()])->save();

        $this->actingAs($user->fresh())->get('/settings/profile')->assertInertia(fn ($page) => $page
            ->missing('auth.privacy_notice_terms_responsibility'));

        // Na data, a faixa deixa de falar desta versão (é o ecrã de reconfirmação que a pede), mesmo a quem nunca a
        // fechou, e nenhuma faixa vazia fica para trás.
        $this->at('2027-01-08 09:00:00');
        $this->assertFalse(PrivacyVersion::pendingTermsResponsibilityNotice(null));
        $this->assertNotSame('terms_responsibility', PrivacyVersion::latestChange());
    }
}
