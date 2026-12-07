<?php

namespace Tests\Feature\Legal;

use App\Models\User;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\PrivacyVersion;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A VERSÃO QUE IDENTIFICA O FORNECEDOR DE IA (0.215.0).
 *
 * A Política e o Acordo afirmaram, desde a 0.86.0, que não havia fornecedor de IA configurado — e deixaram de dizer a
 * verdade no dia em que um passou a ser utilizado. Esta versão identifica-o como subcontratante, descreve o que lhe é
 * enviado e como é protegido, e deixa de contar funcionalidades.
 *
 * Como a versão do serviço letivo, só existe a partir da sua própria data (`lapis.legal.ai_provider_effective_from`),
 * que é um ato deliberado de publicação: antes disso — ou sem data — os documentos mostram o texto anterior com a
 * data anterior. Ao contrário dela, não se anuncia com antecedência (ver `PrivacyVersion::describesAiProvider`).
 */
class AiProviderLegalVersionTest extends TestCase
{
    use RefreshDatabase;

    private const PUBLISHED_ON = '2026-12-10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00', (string) config('app.timezone')));
    }

    private function everything(): string
    {
        return json_encode(
            [LegalDocuments::terms(), LegalDocuments::privacy(), LegalDocuments::processing()],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    }

    private function subprocessorList(): string
    {
        return json_encode(LegalDocuments::subprocessors(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @param  'privacy'|'processing'  $document */
    private function section(string $document, string $heading): string
    {
        $section = collect(LegalDocuments::{$document}()['sections'])->firstWhere('heading', $heading);

        $this->assertNotNull($section, "«{$document}» perdeu a secção «{$heading}».");

        return implode(' ', $section['body']);
    }

    /** @return array<string, array{string|null}> */
    public static function datesThatDoNotPublish(): array
    {
        return [
            'sem data' => [null],
            'data vazia' => [''],
            'data futura' => ['2026-12-20'],
            'data inválida' => ['2026-13-45'],
            'texto qualquer' => ['em breve'],
            'dia inexistente' => ['2026-02-30'],
        ];
    }

    #[Test]
    #[DataProvider('datesThatDoNotPublish')]
    public function without_a_reached_date_the_documents_keep_the_previous_text_and_the_previous_date(?string $date): void
    {
        $before = [LegalDocuments::privacy(), LegalDocuments::processing()];

        config(['lapis.legal.ai_provider_effective_from' => $date]);

        $this->assertFalse(PrivacyVersion::describesAiProvider());
        $this->assertSame($before, [LegalDocuments::privacy(), LegalDocuments::processing()]);
        $this->assertStringNotContainsString('Gemini', $this->everything().$this->subprocessorList());
        $this->assertStringNotContainsString('Google Cloud EMEA', $this->everything().$this->subprocessorList());
        $this->assertNotSame($date, LegalDocuments::privacy()['effective_from']);
    }

    #[Test]
    public function from_its_date_no_document_denies_having_a_provider_and_the_list_names_it(): void
    {
        config(['lapis.legal.ai_provider_effective_from' => self::PUBLISHED_ON]);

        $this->assertTrue(PrivacyVersion::describesAiProvider());

        $everything = $this->everything().$this->subprocessorList();

        foreach ([
            'Não está atualmente identificado um fornecedor de IA',
            'Não está configurado qualquer fornecedor de inteligência artificial',
            'nenhum dado é enviado para um',
            'nenhum dado é transmitido por essa via',
            'não existe nenhum configurado',
            'antes de existir um',
        ] as $denial) {
            $this->assertStringNotContainsString($denial, $everything, "Um documento continua a dizer «{$denial}».");
        }

        // A lista autónoma é onde o fornecedor é identificado, pelo papel efetivo.
        $list = collect(LegalDocuments::subprocessors()['sections']);
        $ai = implode(' ', $list->firstWhere('heading', 'Inteligência artificial')['body']);
        $this->assertStringContainsString('Gemini API', $ai);
        $this->assertStringContainsString('Google Cloud EMEA Limited', $ai);
        $this->assertStringContainsString('Irlanda', $ai);
        $this->assertStringContainsString('subcontratante', $ai);

        // Os restantes continuam lá, e só os verificáveis.
        $this->assertStringContainsString('Contabo GmbH', $this->subprocessorList());
        $this->assertStringContainsString('Cloudflare, Inc.', $this->subprocessorList());
        $this->assertStringContainsString('GitHub, Inc.', $this->subprocessorList());
        $this->assertStringContainsString('Não nomeamos aqui o fornecedor', $this->subprocessorList());

        // O Acordo remete para a lista e cumpre o artigo 28.º, n.º 2, do RGPD: autorização geral, informação
        // da alteração e oportunidade de oposição.
        $nature = $this->section('processing', 'Objeto, duração e natureza do tratamento');
        $this->assertStringContainsString('pseudonimizado e minimizado', $nature);
        $this->assertStringContainsString('está identificado na lista de subcontratantes', $nature);

        $others = $this->section('processing', 'Outros subcontratantes');
        $this->assertStringContainsString('funcionalidades de inteligência artificial', $others);
        $this->assertStringContainsString('lista de subcontratantes', $others);
        $this->assertStringContainsString('autoriza-nos, de forma geral', $others);
        $this->assertStringContainsString('informamo-lo', $others);
        $this->assertStringContainsString('pode opor-se', $others);
    }

    /**
     * TECNOLOGICAMENTE NEUTROS. A Política, o Acordo e os Termos descrevem o tratamento sem dizer quem o presta:
     * a identificação concreta do fornecedor consta exclusivamente da lista de subcontratantes. Trocar de
     * fornecedor muda a lista, e não três documentos jurídicos.
     */
    #[Test]
    public function the_policy_the_agreement_and_the_terms_name_no_ai_provider_and_point_to_the_list(): void
    {
        config(['lapis.legal.ai_provider_effective_from' => self::PUBLISHED_ON]);

        foreach (['Gemini', 'Google Cloud', 'OpenAI', 'Anthropic', 'ChatGPT', 'Claude', 'Mistral', 'Vertex', 'Azure'] as $vendor) {
            $this->assertStringNotContainsString($vendor, $this->everything(), "Um documento jurídico nomeia {$vendor}.");
        }

        // «Google» sozinho aparece, desde sempre, na descrição do ditado feito pelo navegador («Contactos e
        // suporte»), que não tem relação com as funcionalidades de IA. Onde se fala de IA, de subcontratantes ou
        // de transferências, não aparece.
        foreach ([
            $this->section('privacy', 'Inteligência artificial'),
            $this->section('privacy', 'Subcontratantes'),
            $this->section('privacy', 'Transferências internacionais'),
            $this->section('privacy', 'Para que usamos os dados'),
            json_encode(LegalDocuments::processing(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ] as $text) {
            $this->assertStringNotContainsString('Google', $text);
        }

        $ai = $this->section('privacy', 'Inteligência artificial');
        $this->assertStringContainsString('prestador externo, na qualidade de subcontratante', $ai);
        $this->assertStringContainsString('lista de subcontratantes', $ai);

        $subprocessors = $this->section('privacy', 'Subcontratantes');
        $this->assertStringContainsString('funcionalidades de inteligência artificial', $subprocessors);
        $this->assertStringContainsString('lista de subcontratantes, publicada em página própria', $subprocessors);
        $this->assertStringContainsString('Não vendemos nem cedemos dados pessoais a terceiros.', $subprocessors);

        // E os dois documentos ligam à lista.
        foreach (['privacy', 'processing'] as $document) {
            $this->assertContains(
                ['label' => 'Lista de subcontratantes', 'href' => '/subcontratantes'],
                LegalDocuments::{$document}()['related'],
            );
        }
    }

    #[Test]
    public function the_list_is_a_public_page_of_its_own_and_carries_the_date_of_the_version(): void
    {
        $this->get('/subcontratantes')->assertOk()
            ->assertInertia(fn ($page) => $page->component('legal/Document')->where('document.title', 'Lista de subcontratantes'));

        // Antes da data diz o que a secção da Política sempre disse.
        $this->assertStringContainsString('Não está configurado qualquer fornecedor de inteligência artificial', $this->subprocessorList());
        $this->assertStringNotContainsString('Gemini', $this->subprocessorList());

        config(['lapis.legal.ai_provider_effective_from' => self::PUBLISHED_ON]);

        $this->assertSame(self::PUBLISHED_ON, LegalDocuments::subprocessors()['effective_from']);
        $this->get('/subcontratantes')->assertOk()->assertSee('Gemini API');
    }

    #[Test]
    public function both_documents_take_the_date_of_the_version(): void
    {
        config(['lapis.legal.ai_provider_effective_from' => self::PUBLISHED_ON]);

        $this->assertSame(self::PUBLISHED_ON, LegalDocuments::privacy()['effective_from']);
        $this->assertSame(self::PUBLISHED_ON, LegalDocuments::processing()['effective_from']);
        $this->assertSame(self::PUBLISHED_ON, PrivacyVersion::effectiveDate());
    }

    /**
     * «SEIS COISAS» FICOU ERRADO NO DIA EM QUE ENTROU A SÉTIMA. A secção descreve tipos de apoio; não conta
     * funcionalidades, e por isso não envelhece com cada uma que entra.
     */
    #[Test]
    public function the_ai_section_does_not_count_features(): void
    {
        config(['lapis.legal.ai_provider_effective_from' => self::PUBLISHED_ON]);

        $ai = mb_strtolower($this->section('privacy', 'Inteligência artificial'));

        $this->assertDoesNotMatchRegularExpression(
            '/\b(\d+|duas|tr[êe]s|quatro|cinco|seis|sete|oito|nove|dez)\s+(coisas|funcionalidades|casos|finalidades)\b/u',
            $ai,
            'A secção de IA voltou a contar funcionalidades.',
        );

        // Os tipos de apoio, pelo que fazem.
        foreach (['centro de ajuda', 'interpretar', 'estratégias', 'aperfeiçoar a redação', 'ocorrência'] as $purpose) {
            $this->assertStringContainsString($purpose, $ai);
        }
    }

    /**
     * O QUE A SECÇÃO PROMETE SOBRE TEXTO LIVRE TEM DE SER O QUE O CÓDIGO FAZ: os registos guardados e os títulos,
     * objetivos e descrições de intervenções não seguem; o rascunho de uma ocorrência segue, protegido, e isso é dito.
     */
    #[Test]
    public function the_ai_section_describes_free_text_as_the_code_treats_it(): void
    {
        config(['lapis.legal.ai_provider_effective_from' => self::PUBLISHED_ON]);

        $ai = $this->section('privacy', 'Inteligência artificial');

        $this->assertStringContainsString('o título, o objetivo e a descrição de uma estratégia ou intervenção', $ai);
        $this->assertStringContainsString('pela designação do catálogo', $ai);
        $this->assertStringContainsString('o rascunho que está a escrever, antes de ser guardado', $ai);
        $this->assertStringContainsString('as descrições de registos já guardados não são enviadas', $ai);
        $this->assertStringContainsString('incluindo os curtos', $ai);
        $this->assertStringContainsString('o pedido não é enviado', $ai);

        // Os limites continuam ditos às claras.
        $this->assertStringContainsString('REDUZ O RISCO E NÃO O ELIMINA', $ai);
        $this->assertStringContainsString('não é detetado', $ai);

        // E a secção das categorias especiais remete para a verificação.
        $this->assertStringContainsString('não envia o pedido', $this->section('privacy', 'Categorias especiais de dados'));
    }

    /**
     * SOBRE O FORNECEDOR SÓ SE AFIRMA O QUE AS CONDIÇÕES OFICIAIS DIZEM, e na lista: o que o Lapispro guarda é uma
     * coisa e fica na Política; o que o prestador faz é outra, vem das condições do serviço, e fica onde ele é
     * identificado.
     */
    #[Test]
    public function what_the_provider_does_is_stated_as_the_providers_terms_and_nothing_more(): void
    {
        config(['lapis.legal.ai_provider_effective_from' => self::PUBLISHED_ON]);

        $ai = $this->section('privacy', 'Inteligência artificial');

        $this->assertStringContainsString('O QUE O LAPISPRO GUARDA SOBRE UM PEDIDO DE IA', $ai);
        $this->assertStringContainsString('Os dados não são usados pelo Lapispro para treinar modelos.', $ai);
        $this->assertStringContainsString('é regulado pelas condições do serviço', $ai);

        $list = implode(' ', collect(LegalDocuments::subprocessors()['sections'])->firstWhere('heading', 'Inteligência artificial')['body']);
        $this->assertStringContainsString('não são utilizados para melhorar os produtos', $list);
        $this->assertStringContainsString('cinquenta e cinco dias', $list);
        // A lista descreve o que as condições dizem; não afirma factos da conta do fornecedor.
        $this->assertStringContainsString('na modalidade paga, com morada de faturação em Portugal', $list);
        $this->assertStringNotContainsString('Utilizamos a modalidade paga', $list);
        $this->assertStringContainsString('Espaço Económico Europeu', $list);

        // Nenhuma garantia que as condições lidas não dão.
        foreach (['não conserva', 'não guarda nada', 'elimina de imediato', 'retenção zero', 'treinar modelos', 'exclusivamente na união europeia'] as $overclaim) {
            $this->assertStringNotContainsString($overclaim, mb_strtolower($list));
        }

        // Transferências: prudentes, como as restantes, e sem nomear.
        $transfers = $this->section('privacy', 'Transferências internacionais');
        $this->assertStringContainsString('Os pedidos de inteligência artificial são tratados por um prestador externo', $transfers);
        $this->assertStringContainsString('não podemos afirmar que esse tratamento ocorre exclusivamente no Espaço Económico Europeu', $transfers);
        $this->assertStringNotContainsString('cláusulas contratuais-tipo', mb_strtolower($transfers));
    }

    /** «Pseudonimização», nunca «anonimização»; e nenhuma classificação regulamentar, nem menção a carácter experimental. */
    #[Test]
    public function the_vocabulary_stays_within_what_was_decided(): void
    {
        config(['lapis.legal.ai_provider_effective_from' => self::PUBLISHED_ON]);

        $ai = $this->section('privacy', 'Inteligência artificial');

        $this->assertStringContainsString('Isto é pseudonimização e minimização, não anonimização', $ai);

        foreach (['privacy', 'processing', 'terms'] as $document) {
            foreach (LegalDocuments::{$document}()['sections'] as $section) {
                foreach ($section['body'] as $paragraph) {
                    $this->assertDoesNotMatchRegularExpression('/(?<!não\s)\b(?:são|é|fica|ficam|serão)\s+anonimizad/iu', $paragraph);
                    $this->assertDoesNotMatchRegularExpression('/dados\s+an[óo]nimos/iu', $paragraph);
                }
            }
        }

        $lower = mb_strtolower($this->everything());

        foreach (['risco elevado', 'alto risco', 'risco limitado', 'risco mínimo', 'ai act'] as $classification) {
            $this->assertStringNotContainsString($classification, $lower);
        }

        // A IA é descrita como funcionalidade do produto, sem a qualificar de experimental.
        foreach (['experimental', 'fase de testes', 'versão beta', 'em testes'] as $qualifier) {
            $this->assertStringNotContainsString($qualifier, mb_strtolower($ai));
        }
    }

    /** Na lista, só o fornecedor de IA em utilização é nomeado; nenhum outro aparece por suposição. */
    #[Test]
    public function the_list_names_no_other_ai_vendor(): void
    {
        config(['lapis.legal.ai_provider_effective_from' => self::PUBLISHED_ON]);

        foreach (['OpenAI', 'Anthropic', 'ChatGPT', 'Claude', 'Mistral', 'Vertex', 'Azure'] as $vendor) {
            $this->assertStringNotContainsString($vendor, $this->subprocessorList());
        }
    }

    #[Test]
    public function the_privacy_notice_comes_back_on_the_day_the_version_applies_with_its_own_message(): void
    {
        $closedBefore = User::factory()->create(['privacy_notice_dismissed_at' => '2026-12-01 09:00:00']);
        $closedAfter = User::factory()->create(['privacy_notice_dismissed_at' => '2026-12-12 09:00:00']);
        $neverClosed = User::factory()->create(['privacy_notice_dismissed_at' => null]);

        config(['lapis.legal.ai_provider_effective_from' => null]);
        $this->assertFalse($closedBefore->shouldSeePrivacyNotice());
        $this->assertNotSame('ai_provider', PrivacyVersion::latestChange());

        config(['lapis.legal.ai_provider_effective_from' => self::PUBLISHED_ON]);
        $this->assertTrue($closedBefore->shouldSeePrivacyNotice());
        $this->assertFalse($closedAfter->shouldSeePrivacyNotice());
        $this->assertTrue($neverClosed->shouldSeePrivacyNotice());
        $this->assertSame('ai_provider', PrivacyVersion::latestChange());

        $this->actingAs($closedBefore)->get('/dashboard')->assertOk()
            ->assertInertia(fn ($page) => $page->where('auth.should_see_privacy_notice', true)->where('auth.privacy_notice_topic', 'ai_provider'));
    }

    /** Sem antecedência: uma data futura não mostra nada, nem o texto nem a faixa. */
    #[Test]
    public function a_future_date_changes_nothing_until_it_arrives(): void
    {
        $user = User::factory()->create(['privacy_notice_dismissed_at' => '2026-12-01 09:00:00']);

        config(['lapis.legal.ai_provider_effective_from' => '2026-12-18']);
        $this->assertFalse(PrivacyVersion::describesAiProvider());
        $this->assertFalse($user->shouldSeePrivacyNotice());

        $this->travelTo(CarbonImmutable::parse('2026-12-18 00:30:00', (string) config('app.timezone')));
        $this->assertTrue(PrivacyVersion::describesAiProvider());
        $this->assertTrue($user->shouldSeePrivacyNotice());
    }
}
