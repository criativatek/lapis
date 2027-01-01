<?php

namespace Tests\Feature\Legal;

use App\Models\LegalAcceptance;
use App\Models\User;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\LegalVersions;
use App\Support\Legal\PrivacyVersion;
use App\Support\Legal\TransversalAcceptance;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A VERSÃO QUE ACERTA OS TEXTOS DA INTELIGÊNCIA ARTIFICIAL COM A ATIVAÇÃO POR FUNCIONALIDADE.
 *
 * Uma data, vazia por defeito: `lapis.legal.ai_texts_effective_from`. Sem ela (ou com uma data futura, inválida ou
 * anterior à primeira admissível) os documentos são byte a byte os de antes. Com ela, e só com a versão que identifica
 * o fornecedor também em vigor:
 *   - a Política muda cinco parágrafos da secção «Inteligência artificial» e acrescenta dois;
 *   - o Acordo acrescenta um parágrafo ao objeto e outro aos subcontratantes;
 *   - os Termos acrescentam os limites de utilização da IA;
 *   - a lista de subcontratantes completa a entrada da Anthropic.
 * Nada mais muda. Vale no próprio dia, sem anúncio prévio, com aviso próprio na faixa, e não pede nova aceitação.
 */
class AiTextsLegalVersionTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2027-01-12';

    /** Cada parágrafo que a versão troca, pelo parágrafo que o substitui, por documento e secção. */
    private const REPLACED = [
        'privacy' => [
            'Inteligência artificial' => [
                'Quando disponível, a IA é usada, sempre a pedido do professor, para: responder a perguntas sobre a utilização da aplicação a partir dos artigos do Centro de Ajuda; interpretar em palavras resultados que o Lapispro já calculou, como a estatística de uma turma, os resultados de um período ou o percurso de um aluno; propor estratégias pedagógicas; e aperfeiçoar a redação de textos que o professor está a escrever ou que a aplicação compôs, como uma secção de relatório ou a descrição de uma ocorrência. As funcionalidades concretas são as que a aplicação apresenta em cada momento, e o que cada uma devolve é apresentado como sugestão.' => [
                    'Quando disponível, a IA é usada, sempre a pedido do professor, para: responder a perguntas sobre a utilização da aplicação a partir dos artigos do Centro de Ajuda; interpretar em palavras resultados que o Lapispro já calculou, como a estatística de uma turma ou os resultados de um período; propor estratégias pedagógicas; e aperfeiçoar a redação de uma secção de relatório já composta. As funcionalidades concretas são as que a aplicação apresenta em cada momento, e o que cada uma devolve é apresentado como sugestão.',
                    'Cada funcionalidade é ativada separadamente e pode não estar disponível. A inteligência artificial não é usada com dados do ensino superior nem de turmas de apoio, e não é usada na síntese de acompanhamento de um aluno nem para reescrever a descrição de uma ocorrência.',
                ],
                'A) NO CONTEXTO QUE O LAPISPRO MONTA, informação pedagógica pode ser enviada ao fornecedor de IA. Conforme a funcionalidade, isso pode incluir resultados já calculados pelo Lapispro, classificações e outros resultados estruturados quando são o objeto da análise, os nomes dos domínios e critérios de avaliação, indicadores de evolução e de tendência, a autoavaliação registada por um aluno em forma estruturada, contagens de registos por tipo, e o tipo, o estado e outras características estruturadas das estratégias e intervenções, pela designação do catálogo. Sem esses dados, estas funcionalidades não teriam objeto.' => [
                    'A) NO CONTEXTO QUE O LAPISPRO MONTA, informação pedagógica pode ser enviada ao fornecedor de IA. Conforme a funcionalidade, isso pode incluir resultados já calculados pelo Lapispro, classificações e outros resultados estruturados quando são o objeto da análise, os domínios de avaliação — pelo nome, quando é uma designação curricular habitual, e como «Domínio 1», «Domínio 2» nos restantes casos —, indicadores de evolução e de tendência, a autoavaliação registada por um aluno em forma estruturada e a família genérica das estratégias já aplicadas, como «Apoio pedagógico». As medidas que revelam uma necessidade específica — por exemplo, as seletivas e adicionais, as de natureza psicológica ou psicopedagógica e as adaptações ao processo de avaliação — não são enviadas nem contadas, e o pedido não indica que existem. Sem esses dados, estas funcionalidades não teriam objeto.',
                    'Na análise da estatística da turma são enviados apenas valores agregados da turma, sem qualquer linha por aluno; quando uma contagem é pequena, o grupo a que pertence não é enviado ou segue apenas como «menos de 3».',
                ],
                'TAMBÉM NÃO É INCLUÍDO NESSE CONTEXTO o texto livre que o professor escreveu sobre um aluno em registos já guardados: a descrição de um registo de acompanhamento, o título, o objetivo e a descrição de uma estratégia ou intervenção, e observações equivalentes. É nesses campos que, na prática, pode aparecer informação sensível — saúde, acompanhamento clínico, necessidades específicas, contexto familiar ou social — e por isso a síntese de acompanhamento e a sugestão de estratégias recebem em vez disso categorias, estados e contagens. É uma limitação deliberada destas funcionalidades.' => [
                    'TAMBÉM NÃO É INCLUÍDO NESSE CONTEXTO o texto livre que o professor escreveu sobre um aluno em registos já guardados: a descrição de um registo de acompanhamento, o título, o objetivo e a descrição de uma estratégia ou intervenção, e observações equivalentes. É nesses campos que, na prática, pode aparecer informação sensível — saúde, acompanhamento clínico, necessidades específicas, contexto familiar ou social — e por isso a sugestão de estratégias recebe em vez disso apenas a família genérica das estratégias já aplicadas. É uma limitação deliberada desta funcionalidade.',
                ],
                'B) NO TEXTO QUE O PROFESSOR ESCREVE À MÃO — por exemplo, a pergunta ao assistente, o objetivo de uma sugestão de estratégia, o corpo de uma secção de relatório ou o rascunho da descrição de uma ocorrência — o Lapispro não pode garantir o mesmo, porque não controla o que lá é escrito. Nesses campos mostramos um aviso a pedir que não sejam introduzidos nomes, contactos nem outros dados pessoais dos alunos.' => [
                    'B) NO TEXTO QUE O PROFESSOR ESCREVE À MÃO — por exemplo, a pergunta ao assistente, o objetivo de uma sugestão de estratégia ou o corpo de uma secção de relatório — o Lapispro não pode garantir o mesmo, porque não controla o que lá é escrito. Na pergunta ao assistente e no objetivo de uma estratégia mostramos um aviso a pedir que não sejam introduzidos nomes, contactos nem outros dados pessoais dos alunos. Numa secção de relatório, que fala de alunos pelo nome, não lhe pedimos que os retire: os nomes que a aplicação conhece são substituídos antes do envio, como se descreve a seguir.',
                ],
                'O aperfeiçoamento da redação — de uma secção de relatório ou da descrição de uma ocorrência — tem, além do descrito acima, uma proteção própria e mais restritiva, porque aí a IA não precisa de saber número nenhum: o que sai é apenas o texto que está a ser reescrito, com os números, as datas e as horas desse texto substituídos por marcadores, e sem os restantes dados do relatório ou do registo. O que volta é comparado com o que saiu e é recusado se algum valor tiver sido alterado. No caso de uma ocorrência, o que é enviado é o rascunho que está a escrever, antes de ser guardado; as descrições de registos já guardados não são enviadas. Esta proteção é destas funcionalidades e não descreve as restantes.' => [
                    'O aperfeiçoamento da redação de uma secção de relatório tem, além do descrito acima, uma proteção própria e mais restritiva, porque aí a IA não precisa de saber número nenhum: o que sai é apenas o texto da secção que está a ser reescrita, com os números, as datas e as horas desse texto substituídos por marcadores, e sem os restantes dados do relatório. O que volta é comparado com o que saiu e é recusado se algum valor tiver sido alterado. Esta proteção é desta funcionalidade e não descreve as restantes.',
                ],
            ],
        ],
        'subprocessors' => [
            'Inteligência artificial' => [
                'Segundo os termos comerciais e o acordo de tratamento de dados da Anthropic, na versão em vigor à data desta lista: a Anthropic atua como subcontratante; não pode treinar modelos com os pedidos nem com as respostas; e o acordo incorpora, para as transferências para países terceiros e na medida em que a legislação de proteção de dados o exija, as cláusulas contratuais-tipo aprovadas pela Comissão Europeia.' => [
                    'Segundo os termos comerciais e o acordo de tratamento de dados da Anthropic, na versão em vigor à data desta lista: a Anthropic atua como subcontratante; não pode treinar modelos com os pedidos nem com as respostas; e o acordo incorpora, para as transferências para países terceiros, as cláusulas contratuais-tipo aprovadas pela Comissão Europeia. A Anthropic não está certificada no quadro de privacidade de dados UE-EUA (Data Privacy Framework); a transferência assenta nessas cláusulas, completadas por uma avaliação feita por nós, que tem em conta a pseudonimização dos dados enviados e as garantias aplicáveis nos Estados Unidos da América.',
                ],
                'A lista dos subcontratantes da própria Anthropic é publicada por ela em anthropic.com/subprocessors.' => [
                    'A lista dos subcontratantes da própria Anthropic é publicada por ela em trust.anthropic.com/subprocessors.',
                ],
            ],
        ],
    ];

    /** Cada parágrafo acrescentado, a seguir ao parágrafo que já existia, por documento e secção. */
    private const ADDED_AFTER = [
        'terms' => [
            'Dados pedagógicos e decisões' => [
                'Quando as funcionalidades de inteligência artificial estão disponíveis, sugerem — nunca decidem, nunca atribuem ou alteram uma classificação, e nunca aplicam sozinhas uma estratégia. Cada sugestão é aceite, adaptada ou descartada por si.' => 'As funcionalidades de inteligência artificial incluídas no seu plano estão sujeitas a limites de utilização e à disponibilidade do serviço: não são ilimitadas. Quando um limite é atingido, a funcionalidade fica temporariamente indisponível e o resto do Lapispro continua a funcionar normalmente.',
            ],
        ],
        'processing' => [
            'Objeto, duração e natureza do tratamento' => [
                'Quando as funcionalidades assistidas por inteligência artificial estiverem ativas e forem utilizadas, isso inclui ainda transmitir a um subcontratante de IA um subconjunto pseudonimizado e minimizado desses dados, apenas o necessário ao pedido feito e apenas no momento em que o professor o faz. O que pode e não pode integrar esse subconjunto está descrito na secção «Inteligência artificial» da Política de Privacidade, que faz parte deste enquadramento. O subcontratante de IA em utilização está identificado na lista de subcontratantes.' => 'As funcionalidades de inteligência artificial são ativadas uma a uma pelo operador da plataforma e estão desligadas por omissão. Não tratam dados do ensino superior nem de turmas de apoio.',
            ],
            'Outros subcontratantes' => [
                'Ao aceitar este acordo autoriza-nos, de forma geral, a recorrer a esses prestadores e a substituí-los. Quando um for acrescentado ou substituído, a lista é atualizada e informamo-lo através da aplicação ou por email; pode opor-se, cessando a utilização do serviço se a alteração não lhe convier.' => 'Se se opuser a um prestador de inteligência artificial, pode também pedir-nos, escrevendo para privacidade@lapispro.com, que as funcionalidades de inteligência artificial fiquem desligadas na sua organização, sem deixar de usar o resto do serviço.',
            ],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-01-12 10:00:00', (string) config('app.timezone')));
        // As datas de produção, para que só esta varie (a declaração fica fora: o painel não pede a aceitação).
        config([
            'lapis.legal.ai_provider_effective_from' => '2026-12-07',
            'lapis.legal.ai_usage_records_effective_from' => '2026-12-13',
            'lapis.legal.ai_second_provider_effective_from' => '2026-12-24',
            'lapis.legal.lesson_service_effective_from' => '2026-12-07',
            'lapis.legal.commercial_effective_from' => '2026-12-08',
            'lapis.legal.personal_collaboration_effective_from' => '2026-12-14',
            'lapis.legal.colleague_search_effective_from' => '2026-12-14',
            'lapis.legal.higher_education_effective_from' => '2027-01-04',
            'lapis.legal.higher_education_conditions_published_on' => '2026-12-28',
            'lapis.legal.special_education_effective_from' => '2027-01-01',
            'lapis.legal.material_sharing_effective_from' => '2027-01-01',
            'lapis.legal.terms_responsibility_effective_from' => null,
        ]);
    }

    private function date(?string $date): void
    {
        config(['lapis.legal.ai_texts_effective_from' => $date]);
    }

    /** @return array{terms: array<string, mixed>, privacy: array<string, mixed>, processing: array<string, mixed>, subprocessors: array<string, mixed>} */
    private function documents(): array
    {
        return [
            'terms' => LegalDocuments::terms(),
            'privacy' => LegalDocuments::privacy(),
            'processing' => LegalDocuments::processing(),
            'subprocessors' => LegalDocuments::subprocessors(),
        ];
    }

    /** @return list<mixed> */
    private function everything(): array
    {
        return [
            ...array_values($this->documents()),
            LegalDocuments::privacy(upcoming: true), LegalDocuments::processing(upcoming: true),
            LegalDocuments::subprocessors(upcoming: true), LegalDocuments::terms(upcoming: true),
            PrivacyVersion::effectiveDate(), LegalDocuments::termsVersion(), LegalDocuments::documentVersions(),
            PrivacyVersion::latestChange(),
        ];
    }

    private function encoded(mixed $document): string
    {
        return json_encode($document, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * As secções de um documento, como título => parágrafos.
     *
     * @param  array<string, mixed>  $document
     * @return array<string, list<string>>
     */
    private function sections(array $document): array
    {
        return collect($document['sections'])->mapWithKeys(fn (array $section): array => [$section['heading'] => $section['body']])->all();
    }

    #[Test]
    public function no_date_is_configured_by_default(): void
    {
        $this->assertNull(config('lapis.legal.ai_texts_effective_from'));
    }

    /** @return array<string, array{string|null}> */
    public static function datesThatDoNotPublish(): array
    {
        return [
            'sem data' => [null],
            'data vazia' => [''],
            'data futura' => ['2027-01-13'],
            // Já chegaram, mas são anteriores à primeira data admissível: mudariam versões publicadas ou anunciadas, ou
            // juntariam textos que se contradizem (PrivacyVersion::AI_TEXTS_FIRST_DATE).
            'dia da versão geral do ensino superior' => ['2027-01-04'],
            'antes da versão geral do ensino superior' => ['2027-01-02'],
            'dia da declaração' => ['2027-01-01'],
            'data passada, retroativa' => ['2026-12-20'],
            'data inválida' => ['2027-13-45'],
            'dia inexistente' => ['2027-02-30'],
            'texto qualquer' => ['amanhã'],
        ];
    }

    #[Test]
    #[DataProvider('datesThatDoNotPublish')]
    public function without_a_reached_date_every_document_is_exactly_as_before(?string $date): void
    {
        $this->date(null);
        $before = $this->encoded($this->everything());

        $this->date($date);

        $this->assertFalse(PrivacyVersion::describesAiTexts());
        $this->assertNull(PrivacyVersion::aiTextsAt());
        $this->assertSame(hash('sha256', $before), hash('sha256', $this->encoded($this->everything())));
        $this->assertFalse(PrivacyVersion::pendingAiTextsNotice(null));
        $this->assertNotSame('ai_texts', PrivacyVersion::latestChange());
    }

    #[Test]
    public function the_first_admissible_date_publishes(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-05 00:00:01', (string) config('app.timezone')));
        $this->date(PrivacyVersion::AI_TEXTS_FIRST_DATE);

        $this->assertTrue(PrivacyVersion::describesAiTexts());
        $this->assertSame('2027-01-05', LegalDocuments::privacy()['effective_from']);
    }

    /** Estes textos completam a versão geral do ensino superior: sem ela em vigor, a data não publica nada. */
    #[Test]
    public function without_the_higher_education_version_the_date_publishes_nothing(): void
    {
        config(['lapis.legal.higher_education_effective_from' => null]);
        $this->date(null);
        $before = $this->encoded($this->everything());

        $this->date(self::DATE);

        $this->assertFalse(PrivacyVersion::describesAiTexts());
        $this->assertSame(hash('sha256', $before), hash('sha256', $this->encoded($this->everything())));
    }

    #[Test]
    public function without_the_version_that_names_the_provider_the_date_publishes_nothing(): void
    {
        config(['lapis.legal.ai_provider_effective_from' => null, 'lapis.legal.ai_second_provider_effective_from' => null]);
        $this->date(null);
        $before = $this->encoded($this->everything());

        $this->date(self::DATE);

        $this->assertFalse(PrivacyVersion::describesAiTexts());
        $this->assertSame(hash('sha256', $before), hash('sha256', $this->encoded($this->everything())));
    }

    /** @return array<string, array{string|null}> */
    public static function declarationDates(): array
    {
        return ['sem a declaração' => [null], 'com a declaração em vigor' => ['2027-01-01']];
    }

    /**
     * O TEXTO É EXATAMENTE O APROVADO, E NADA MAIS MUDA: cada documento, com a data, é o de antes com os parágrafos
     * trocados e acrescentados acima — nem mais um, nem menos um, em nenhuma outra secção.
     */
    #[Test]
    #[DataProvider('declarationDates')]
    public function with_the_date_the_documents_change_exactly_the_approved_paragraphs(?string $declaration): void
    {
        config(['lapis.legal.terms_responsibility_effective_from' => $declaration]);
        $this->date(null);
        $before = $this->documents();

        $this->date(self::DATE);
        $after = $this->documents();

        $this->assertTrue(PrivacyVersion::describesAiTexts());

        foreach ($before as $document => $built) {
            $expected = $this->sections($built);

            foreach (self::REPLACED[$document] ?? [] as $heading => $replacements) {
                $this->assertArrayHasKey($heading, $expected);
                $body = [];

                foreach ($expected[$heading] as $paragraph) {
                    array_push($body, ...($replacements[$paragraph] ?? [$paragraph]));
                }

                $this->assertCount(count($replacements), array_intersect(array_keys($replacements), $expected[$heading]), "Um parágrafo a trocar não existe em «{$heading}».");
                $expected[$heading] = $body;
            }

            foreach (self::ADDED_AFTER[$document] ?? [] as $heading => $additions) {
                $body = [];

                foreach ($expected[$heading] as $paragraph) {
                    $body[] = $paragraph;

                    if (isset($additions[$paragraph])) {
                        $body[] = $additions[$paragraph];
                    }
                }

                $this->assertCount(count($expected[$heading]) + count($additions), $body, "Um parágrafo de referência não existe em «{$heading}».");
                $expected[$heading] = $body;
            }

            $this->assertSame($expected, $this->sections($after[$document]), "«{$document}» mudou mais (ou menos) do que o aprovado.");
            $this->assertSame(array_diff_key($built, ['sections' => true, 'effective_from' => true]), array_diff_key($after[$document], ['sections' => true, 'effective_from' => true]));
        }
    }

    /** A frase do modo só agregado é da análise da estatística da turma e de mais nenhuma funcionalidade. */
    #[Test]
    public function the_aggregate_only_sentence_is_scoped_to_the_class_statistics_analysis(): void
    {
        $this->date(self::DATE);

        $ai = implode(' ', $this->sections(LegalDocuments::privacy())['Inteligência artificial']);

        $this->assertSame(1, substr_count($ai, 'apenas valores agregados'));
        $this->assertSame(1, substr_count($ai, 'Na análise da estatística da turma são enviados apenas valores agregados da turma'));

        $this->date(null);
        $this->assertStringNotContainsString('apenas valores agregados', implode(' ', $this->sections(LegalDocuments::privacy())['Inteligência artificial']));
    }

    #[Test]
    public function the_ai_section_no_longer_describes_what_is_closed_or_not_sent(): void
    {
        $this->date(self::DATE);

        $ai = implode(' ', $this->sections(LegalDocuments::privacy())['Inteligência artificial']);

        $this->assertStringNotContainsString('percurso de um aluno', $ai);
        $this->assertStringNotContainsString('rascunho da descrição de uma ocorrência', $ai);
        $this->assertStringNotContainsString('pela designação do catálogo', $ai);
        $this->assertStringNotContainsString('contagens de registos por tipo', $ai);
        $this->assertStringNotContainsString('critérios de avaliação', $ai);
        // A única menção às ocorrências é a que diz que não são reescritas.
        $this->assertSame(1, substr_count($ai, 'ocorrência'));
        $this->assertStringContainsString('nem para reescrever a descrição de uma ocorrência', $ai);
        // Os limites de utilização da IA não têm montantes públicos.
        $limits = implode(' ', $this->sections(LegalDocuments::terms())['Dados pedagógicos e decisões']);
        $this->assertDoesNotMatchRegularExpression('/€|euros|USD/u', $ai);
        $this->assertDoesNotMatchRegularExpression('/€|euros|USD|[0-9]/u', $limits);
    }

    #[Test]
    public function the_version_is_the_date_of_the_terms_the_policy_the_agreement_and_the_list(): void
    {
        $this->date(null);
        $none = LegalDocuments::documentVersions();

        $this->date(self::DATE);

        $this->assertSame(['terms_version' => self::DATE, 'processing_version' => self::DATE, 'privacy_version' => self::DATE], LegalDocuments::documentVersions());
        $this->assertNotSame($none, LegalDocuments::documentVersions());

        foreach ($this->documents() as $document) {
            $this->assertSame(self::DATE, $document['effective_from']);
        }
    }

    /**
     * A VERSÃO GERAL DO ENSINO SUPERIOR, ANUNCIADA ANTES DE 04/01, NÃO MUDA durante o anúncio por se escrever a primeira
     * data admissível destes textos: nem a página em vigor, nem `?versao=proxima`, nem a versão de 04/01 lida por data.
     */
    #[Test]
    public function the_first_admissible_date_leaves_the_announced_higher_education_version_as_it_was(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-02 10:00:00', (string) config('app.timezone')));
        $read = fn (): string => $this->encoded([
            ...$this->everything(),
            ...array_map(fn (string $document): ?array => LegalVersions::document($document, '2027-01-04'), array_keys(LegalVersions::PATHS)),
        ]);

        $this->date(null);
        $before = $read();

        $this->date(PrivacyVersion::AI_TEXTS_FIRST_DATE);

        $this->assertSame(hash('sha256', $before), hash('sha256', $read()));
    }

    /** Uma data futura não muda o que está em vigor, mas a versão que vem já se lê por data, para ser apreciada. */
    #[Test]
    public function a_future_date_can_be_read_by_date_before_it_comes_into_force(): void
    {
        $this->date(null);
        $current = $this->encoded($this->documents());

        $this->date('2027-01-20');

        $this->assertSame($current, $this->encoded($this->documents()));

        foreach (['terms', 'privacy', 'processing', 'subprocessors'] as $document) {
            $this->assertContains('2027-01-20', LegalVersions::dates($document));
            $future = LegalVersions::document($document, '2027-01-20');
            $this->assertNotNull($future);
            $this->assertTrue($future['preview']);
        }

        $privacy = LegalVersions::document('privacy', '2027-01-20');
        $this->assertNotNull($privacy);
        $this->assertContains(self::REPLACED['privacy']['Inteligência artificial'][array_key_first(self::REPLACED['privacy']['Inteligência artificial'])][1], $this->sections($privacy)['Inteligência artificial']);
    }

    #[Test]
    public function the_notice_appears_from_its_date_and_is_dismissed_like_the_others(): void
    {
        $this->date(self::DATE);
        $never = User::factory()->create(['privacy_notice_dismissed_at' => null]);
        $before = User::factory()->create(['privacy_notice_dismissed_at' => '2027-01-11 18:00:00']);
        $after = User::factory()->create(['privacy_notice_dismissed_at' => '2027-01-12 09:00:00']);

        $this->assertSame('ai_texts', PrivacyVersion::latestChange());

        foreach ([$never, $before] as $user) {
            $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
                ->where('auth.should_see_privacy_notice', true)
                ->where('auth.privacy_notice_topic', 'ai_texts')
                ->where('auth.privacy_notice_ai_texts', true));
        }

        $this->actingAs($after)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', false)
            ->missing('auth.privacy_notice_ai_texts'));

        $this->actingAs($before)->post('/avisos/privacidade')->assertRedirect();
        $this->actingAs($before->fresh())->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', false)
            ->missing('auth.privacy_notice_ai_texts'));
    }

    #[Test]
    public function without_the_date_the_shared_props_have_no_new_key(): void
    {
        $this->date(null);
        $user = User::factory()->create(['privacy_notice_dismissed_at' => null]);

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->missing('auth.privacy_notice_ai_texts'));
    }

    /** Uma data retroativa não muda nada e fica no registo — uma vez por pedido, não por cada leitura. */
    #[Test]
    public function a_retroactive_date_is_ignored_and_logged_once(): void
    {
        Log::spy();
        $this->date('2027-01-01');

        $this->everything();
        $this->everything();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => str_contains($message, 'ai_texts_effective_from'))
            ->once();
    }

    /**
     * NÃO PEDE NOVA ACEITAÇÃO: com a declaração em vigor, quem já aceitou continua com a aceitação válida depois da
     * data, e nenhuma das exigências de nova aceitação é definida por esta versão.
     */
    #[Test]
    public function the_version_asks_no_one_to_accept_again(): void
    {
        config(['lapis.legal.terms_responsibility_effective_from' => '2027-01-01']);
        $this->travelTo(CarbonImmutable::parse('2027-01-11 10:00:00', (string) config('app.timezone')));
        $this->date(self::DATE);
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('legal-acceptance.store'), ['accept_conditions' => '1', 'conditions_text_hash' => TransversalAcceptance::hash()])
            ->assertRedirect();
        $this->assertTrue(TransversalAcceptance::isCurrent($user));
        $accepted = LegalAcceptance::query()->sole();

        $this->travelTo(CarbonImmutable::parse('2027-01-12 10:00:00', (string) config('app.timezone')));

        $this->assertTrue(PrivacyVersion::describesAiTexts());
        $this->assertNotSame($accepted->terms_version, LegalDocuments::termsVersion());
        $this->assertNull(config('lapis.legal.terms_acceptance_required_from'));
        $this->assertNull(config('lapis.legal.processing_acceptance_required_from'));
        $this->assertTrue(TransversalAcceptance::isCurrent($user));
        $this->flushHeaders()->get('/dashboard')->assertOk();
        $this->assertSame(1, LegalAcceptance::query()->count());
    }
}
