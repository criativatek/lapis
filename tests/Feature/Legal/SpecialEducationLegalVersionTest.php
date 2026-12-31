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
 * A VERSÃO QUE DESCREVE A ÁREA «EDUCAÇÃO ESPECIAL E INCLUSÃO».
 *
 * Uma data, vazia por defeito: `lapis.legal.special_education_effective_from`. Sem ela (ou com uma data futura ou
 * inválida) os documentos são byte a byte os de antes. Com ela, a Política ganha a secção «Educação Especial e
 * Inclusão», corrige «Categorias especiais de dados» e acrescenta uma frase a «Dados dos alunos» e a «Durante quanto
 * tempo»; o Acordo nomeia as categorias de dados e os titulares da área, a exclusão da IA, o acesso técnico só de
 * leitura e a assistência à avaliação de impacto. Os Termos não mudam. Vale no próprio dia, sem anúncio prévio, com
 * aviso próprio na faixa.
 */
class SpecialEducationLegalVersionTest extends TestCase
{
    use RefreshDatabase;

    private const HEADING = 'Educação Especial e Inclusão';

    private const SPECIAL_CATEGORIES = 'Categorias especiais de dados';

    /** Um parágrafo acrescentado por esta versão: nomeia a área, ou é o que diz o que os seus dados podem revelar. */
    private const NEW_PARAGRAPH = '/Educação Especial e Inclusão|^Em todas as organizações, a caracterização pedagógica|^A aplicação não pede, em nenhum destes dados/u';

    /** As três frases da versão anterior que deixam de ser verdadeiras com a área ativa. */
    private const UNTRUE_WITH_THE_AREA = [
        'O Lapispro não foi concebido para tratar categorias especiais de dados',
        'O modelo de dados do aluno não tem campos de saúde nem de necessidades educativas especiais',
        'Não afirmam nem inferem o estatuto formal do aluno',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-01-11 10:00:00', (string) config('app.timezone')));
        // As outras datas fixas, para que só esta varie: as de IA como em produção, a colaboração por definir, e a do
        // acesso do aluno à autoavaliação (em vigor por omissão) desligada.
        config([
            'lapis.legal.self_assessment_access_effective_from' => null,
            'lapis.legal.ai_provider_effective_from' => '2026-12-07',
            'lapis.legal.ai_usage_records_effective_from' => '2026-12-13',
            'lapis.legal.ai_second_provider_effective_from' => null,
            'lapis.legal.personal_collaboration_effective_from' => null,
            'lapis.legal.colleague_search_effective_from' => null,
        ]);
    }

    private function date(?string $date): void
    {
        config(['lapis.legal.special_education_effective_from' => $date]);
    }

    /** @return list<mixed> */
    private function everything(): array
    {
        return [
            LegalDocuments::terms(), LegalDocuments::privacy(), LegalDocuments::processing(), LegalDocuments::subprocessors(),
            LegalDocuments::privacy(upcoming: true), LegalDocuments::processing(upcoming: true),
            PrivacyVersion::effectiveDate(), LegalDocuments::termsVersion(), LegalDocuments::documentVersions(),
        ];
    }

    private function encoded(mixed $document): string
    {
        return json_encode($document, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @param  'terms'|'privacy'|'processing'  $document */
    private function section(string $document, string $heading): string
    {
        $section = collect(LegalDocuments::{$document}()['sections'])->firstWhere('heading', $heading);

        $this->assertNotNull($section, "«{$document}» não tem a secção «{$heading}».");

        return implode(' ', $section['body']);
    }

    /**
     * @param  'terms'|'privacy'|'processing'  $document
     * @return list<string>
     */
    private function headings(string $document): array
    {
        $sections = match ($document) {
            'terms' => LegalDocuments::terms()['sections'],
            'privacy' => LegalDocuments::privacy()['sections'],
            'processing' => LegalDocuments::processing()['sections'],
        };

        return array_column($sections, 'heading');
    }

    #[Test]
    public function no_date_is_configured_by_default(): void
    {
        $this->assertNull(config('lapis.legal.special_education_effective_from'));
    }

    /** @return array<string, array{string|null}> */
    public static function datesThatDoNotPublish(): array
    {
        return [
            'sem data' => [null],
            'data vazia' => [''],
            'data futura' => ['2027-01-12'],
            // Já chegaram, mas não são posteriores à última versão publicada antes destes textos: mudariam
            // retroativamente o texto de versões já publicadas (PrivacyVersion::SPECIAL_EDUCATION_FIRST_DATE).
            'data passada, retroativa' => ['2026-12-01'],
            'véspera da primeira data válida' => ['2026-12-30'],
            'data inválida' => ['2026-13-45'],
            'dia inexistente' => ['2026-02-30'],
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

        $this->assertFalse(PrivacyVersion::describesSpecialEducation());
        $this->assertNull(PrivacyVersion::specialEducationAt());
        $this->assertSame(hash('sha256', $before), hash('sha256', $this->encoded($this->everything())));
        $this->assertStringNotContainsString(self::HEADING, $this->encoded($this->everything()));
        $this->assertFalse(PrivacyVersion::pendingSpecialEducationNotice(null));
        $this->assertNotSame('special_education', PrivacyVersion::latestChange());
    }

    /**
     * Sem data, a secção «Categorias especiais de dados» é a de sempre, palavra por palavra — a mesma que a versão
     * anterior a esta alteração publicava. O hash dos documentos completos contra a `main` está em docs/legal.md.
     */
    #[Test]
    public function without_the_date_the_special_categories_section_is_the_one_published_before(): void
    {
        $this->date(null);

        $this->assertSame([
            'O Lapispro não foi concebido para tratar categorias especiais de dados — saúde, origem racial ou étnica, convicções, e as restantes categorias que o Regulamento protege de forma reforçada.',
            'Não existe na aplicação qualquer campo que peça esse tipo de informação. O modelo de dados do aluno não tem campos de saúde nem de necessidades educativas especiais, e isso é uma decisão deliberada, não uma omissão.',
            'Os campos de texto livre — registos de acompanhamento, observações, secções de relatório — aceitam o que o professor lá escrever. Pedimos que não escreva neles informação de saúde ou de outra categoria especial sem ter fundamento para a tratar, e que registe apenas o que é necessário à finalidade pedagógica.',
            'Quando pede a uma funcionalidade de inteligência artificial que trabalhe um texto escrito por si, a aplicação procura primeiro termos que indiquem este tipo de informação e, se os encontrar, não envia o pedido. A secção «Inteligência artificial» descreve esta verificação e os seus limites.',
            'As medidas de suporte à aprendizagem que o Lapispro permite registar descrevem a ação do professor e o seu enquadramento pedagógico. Não afirmam nem inferem o estatuto formal do aluno: essa é uma determinação que compete à escola, e a aplicação não a faz por si.',
        ], collect(LegalDocuments::privacy()['sections'])->firstWhere('heading', self::SPECIAL_CATEGORIES)['body']);
    }

    #[Test]
    public function with_the_date_the_policy_describes_the_area(): void
    {
        $this->date('2027-01-11');

        $this->assertTrue(PrivacyVersion::describesSpecialEducation());
        $this->assertSame('2027-01-11', LegalDocuments::privacy()['effective_from']);

        $text = $this->section('privacy', self::HEADING);

        foreach ([
            // O que regista, e o que isso pode revelar.
            'o acompanhamento (quem acompanha, o aluno, o tipo de responsabilidade, as datas, a finalidade e a informação partilhada)',
            'os objetivos individuais, organizados por áreas',
            'o diário de intervenção',
            'o perfil pedagógico (interesses, potencialidades e atividades fora da escola)',
            'a caderneta pedagógica',
            'as sínteses de avaliação',
            'as medidas de suporte ancoradas no aluno — incluindo as seletivas e adicionais —',
            'necessidades, barreiras à aprendizagem e participação',
            'não pedem diagnósticos, relatórios clínicos nem dados de saúde',
            'pode permitir inferir que tem necessidades educativas específicas, ou revelar informação relacionada com deficiência ou saúde',
            // Minimização e identificação.
            'o nome nunca é obrigatório',
            // Quem acede.
            'apenas os profissionais autorizados',
            'quem atribui os acompanhamentos vê a lista das atribuições que gere, e não o que nelas se escreve',
            'As anotações privadas nunca são partilhadas.',
            'sabem que ele é acompanhado, por quem e com que responsabilidade, e veem os apoios planeados',
            'O perfil pedagógico é um registo comum a quem trabalha hoje com o aluno',
            'Os professores das turmas não veem o diário nem as observações individuais e os próximos passos que não tenham sido marcados para partilha.',
            'quem escreveu continua a poder ler as suas próprias sessões do diário e os seus registos da caderneta enquanto pertencer à organização.',
            'salvo o perfil pedagógico e os registos da caderneta que partilhem com os professores do aluno',
            'em todas as organizações, e não só nas que têm esta área',
            // Cifra, IA, acesso técnico.
            'são guardados cifrados na base de dados',
            'os textos livres que o professor escreve sobre o aluno',
            'A designação e o local dos apoios, as etiquetas do diário e os dados estruturados',
            'não são cifrados',
            'nenhuma funcionalidade de inteligência artificial recebe os dados desta área',
            'das quais não é comunicada sequer a existência',
            'e recusa criar, alterar ou eliminar',
            // A sessão de suporte também não lê a área (EnforceSupportSessionReservedAreas).
            'não vê o conteúdo desta área nem o pode alterar',
            'não mostra, não exporta, não imprime nem descarrega o que a área regista',
            // Conservação, exportação e apagamento — remetidas para as secções existentes.
            '«Durante quanto tempo» e em «Os seus direitos»',
            'Um acompanhamento não se apaga',
            'A exportação dos seus dados inclui os acompanhamentos de que o próprio profissional é titular, com as medidas neles ancoradas e todas as revisões dessas medidas, e, do resto da área, apenas o que ele próprio registou.',
            // Papéis: os de sempre, e o fundamento é do responsável — sem o inventar.
            'trata-os como subcontratante, por conta dele',
            'artigo 9.º, n.º 2, do Regulamento',
            'O Lapispro não define esse fundamento nem o presume.',
        ] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }

        $this->assertStringContainsString('secção com esse nome', $this->section('privacy', 'Dados dos alunos'));
        $this->assertStringContainsString('Educação Especial e Inclusão: os acompanhamentos não são eliminados pela aplicação', $this->section('privacy', 'Durante quanto tempo'));

        // A secção vem a seguir a «Dados de menores».
        $headings = $this->headings('privacy');
        $this->assertSame(array_search('Dados de menores', $headings, true) + 1, array_search(self::HEADING, $headings, true));
    }

    #[Test]
    public function with_the_date_the_sentences_that_would_be_untrue_are_corrected(): void
    {
        $this->date('2027-01-11');
        $categories = $this->section('privacy', self::SPECIAL_CATEGORIES);

        foreach (self::UNTRUE_WITH_THE_AREA as $untrue) {
            $this->assertStringNotContainsString($untrue, $this->encoded(LegalDocuments::privacy()));
        }

        $this->assertStringContainsString('O Lapispro não pede categorias especiais de dados', $categories);
        $this->assertStringContainsString('Nenhum campo da aplicação pede um diagnóstico, um relatório clínico ou outra informação de saúde', $categories);
        $this->assertStringContainsString('podem, por isso, constituir categorias especiais de dados', $categories);
        $this->assertStringContainsString('Em todas as organizações, a caracterização pedagógica do aluno, feita na turma, inclui as suas necessidades e as barreiras à aprendizagem', $categories);
        $this->assertStringContainsString('nos termos e com os limites aí indicados', $categories);
        $this->assertStringContainsString('A aplicação não determina o estatuto formal do aluno nem o deduz por si', $categories);
        $this->assertStringContainsString('pode, por si só, revelar que o aluno dela beneficia', $categories);
        // O que continua verdadeiro fica.
        $this->assertStringContainsString('Os campos de texto livre — registos de acompanhamento, observações, secções de relatório — aceitam o que o professor lá escrever.', $categories);
        $this->assertStringContainsString('a aplicação procura primeiro termos que indiquem este tipo de informação', $categories);
    }

    #[Test]
    public function with_the_date_the_agreement_names_the_categories_and_the_data_subjects(): void
    {
        $this->date('2027-01-11');

        $this->assertSame('2027-01-11', LegalDocuments::processing()['effective_from']);

        $object = $this->section('processing', 'Objeto, duração e natureza do tratamento');
        $this->assertStringContainsString('titulares dos dados: os alunos acompanhados, na sua maioria menores, incluindo os que não estão inscritos numa turma de quem os acompanha', $object);
        $this->assertStringContainsString('Categorias de dados: a identificação do aluno acompanhado (pseudónimo, iniciais ou nome)', $object);
        // A caracterização existe em todas as organizações: fica fora da condição «quando disponível».
        $categories = collect(LegalDocuments::processing()['sections'])->firstWhere('heading', 'Objeto, duração e natureza do tratamento')['body'];
        $everywhere = collect($categories)->first(fn (string $paragraph): bool => str_starts_with($paragraph, 'Em todas as organizações'));
        $this->assertNotNull($everywhere);
        $this->assertStringContainsString('a caracterização pedagógica do aluno feita na turma (potencialidades, interesses, necessidades, barreiras à aprendizagem e participação)', $everywhere);
        $this->assertStringContainsString('constituir por isso categorias especiais de dados (artigo 9.º do Regulamento)', $everywhere);
        $this->assertStringNotContainsString('quando disponível', $everywhere);
        $this->assertStringContainsString('O fundamento para tratar uns e outros é assegurado pelo responsável pelo tratamento.', $object);
        $this->assertStringContainsString('Nenhum desses dados é transmitido a um subcontratante de inteligência artificial.', $object);

        $this->assertStringContainsString('nunca são transmitidos a um subcontratante de inteligência artificial', $this->section('processing', 'As suas instruções'));
        $this->assertStringContainsString('o acesso técnico não inclui o conteúdo da área', $this->section('processing', 'Confidencialidade'));
        $this->assertStringNotContainsString('o acesso técnico é só de leitura', $this->section('processing', 'Confidencialidade'));
        // Restrita às categorias que a Política enumera em «Acesso técnico»: a identificação de um aluno com turma
        // edita-se fora da área (`classes.students.update`), e o Acordo não pode prometer mais do que a guarda cobre.
        $this->assertStringContainsString('e recusa criar, alterar ou eliminar acompanhamentos, objetivos, apoios, sessões do diário, medidas, perfis pedagógicos, registos da caderneta e sínteses.', $this->section('processing', 'Confidencialidade'));
        $this->assertStringNotContainsString('recusa qualquer alteração aos dados dessa área', $this->section('processing', 'Confidencialidade'));
        $this->assertStringContainsString('para a avaliação de impacto que lhe caiba fazer', $this->section('processing', 'Apoio ao responsável pelo tratamento'));
    }

    #[Test]
    public function the_terms_do_not_change(): void
    {
        $this->date(null);
        $terms = $this->encoded(LegalDocuments::terms());
        $version = LegalDocuments::termsVersion();

        $this->date('2027-01-11');

        $this->assertSame($terms, $this->encoded(LegalDocuments::terms()));
        $this->assertSame($version, LegalDocuments::termsVersion());
    }

    /**
     * Nada do que existia perde texto: as secções novas são só as previstas, e em cada secção existente os parágrafos
     * antigos ficam pela mesma ordem — exceto «Categorias especiais de dados», que esta versão reescreve de propósito
     * (o teste acima diz exatamente o quê).
     */
    #[Test]
    public function nothing_else_that_existed_loses_text(): void
    {
        $this->date(null);
        $before = ['privacy' => LegalDocuments::privacy(), 'processing' => LegalDocuments::processing()];

        $this->date('2027-01-11');
        $after = ['privacy' => LegalDocuments::privacy(), 'processing' => LegalDocuments::processing()];

        $expectedNew = ['privacy' => [self::HEADING], 'processing' => []];

        foreach ($before as $name => $document) {
            foreach (['title', 'intro', 'related'] as $key) {
                $this->assertSame($document[$key], $after[$name][$key], "{$name}.{$key}");
            }

            $afterSections = collect($after[$name]['sections'])->keyBy('heading');
            $added = $afterSections->keys()->diff(collect($document['sections'])->pluck('heading'))->values()->all();
            $this->assertSame($expectedNew[$name], $added, "{$name}: secções novas");

            foreach ($document['sections'] as $section) {
                if ($section['heading'] === self::SPECIAL_CATEGORIES) {
                    continue;
                }

                $now = $afterSections[$section['heading']]['body'];
                $position = 0;

                foreach ($section['body'] as $paragraph) {
                    // Avança pelos parágrafos novos até encontrar o antigo, que tem de estar igual.
                    while ($position < count($now) && $now[$position] !== $paragraph) {
                        $this->assertMatchesRegularExpression(self::NEW_PARAGRAPH, $now[$position], "{$name}: «{$section['heading']}»");
                        $position++;
                    }
                    $this->assertLessThan(count($now), $position, "{$name}: «{$section['heading']}» perdeu «".mb_substr($paragraph, 0, 60).'»');
                    $position++;
                }

                for (; $position < count($now); $position++) {
                    $this->assertMatchesRegularExpression(self::NEW_PARAGRAPH, $now[$position], "{$name}: «{$section['heading']}»");
                }
            }
        }
    }

    #[Test]
    public function the_new_text_names_no_provider_and_makes_no_absolute_promise(): void
    {
        $this->date(null);
        $before = $this->encoded([LegalDocuments::terms(), LegalDocuments::privacy(), LegalDocuments::processing()]);
        $this->date('2027-01-11');
        $all = $this->encoded([LegalDocuments::terms(), LegalDocuments::privacy(), LegalDocuments::processing()]);

        foreach (['por confirmar', 'validação jurídica', 'experimental', 'campanha', 'concessão', 'Anthropic', 'Google', 'LAPIS_', 'TODO', 'consentimento dos pais', 'interesse público', 'alínea g)', 'alínea h)'] as $forbidden) {
            $this->assertSame(substr_count($before, $forbidden), substr_count($all, $forbidden), $forbidden);
        }
    }

    /** Independente das outras datas: uma mais recente ganha a faixa, mas não cala o aviso desta. */
    #[Test]
    public function it_is_independent_of_the_other_dates(): void
    {
        $this->date('2027-01-10');
        config(['lapis.legal.personal_collaboration_effective_from' => '2027-01-11']);

        $this->assertTrue(PrivacyVersion::describesSpecialEducation());
        $this->assertSame('personal_collaboration', PrivacyVersion::latestChange());
        $this->assertSame('2027-01-11', LegalDocuments::privacy()['effective_from']);
        $this->assertStringContainsString('apenas os profissionais autorizados', $this->section('privacy', self::HEADING));
        $this->assertTrue(PrivacyVersion::pendingSpecialEducationNotice(null));
        $this->assertTrue(PrivacyVersion::pendingPersonalCollaborationNotice(null));

        // E as outras datas não a ligam: sem a sua, nada desta versão aparece, com todas as outras em vigor.
        $this->date(null);
        config([
            'lapis.legal.self_assessment_access_effective_from' => '2026-12-17',
            'lapis.legal.commercial_effective_from' => '2026-12-01',
            'lapis.legal.colleague_search_effective_from' => '2027-01-11',
        ]);

        $this->assertFalse(PrivacyVersion::describesSpecialEducation());
        $this->assertNotContains(self::HEADING, $this->headings('privacy'));
        $this->assertStringNotContainsString(self::HEADING, $this->encoded([LegalDocuments::privacy(), LegalDocuments::processing()]));
    }

    /**
     * Definir a data muda as versões da Política e do Acordo (`LegalDocuments::documentVersions`), e é com elas que
     * `Conditions::currentAcceptance` procura a aceitação das condições do Ensino Superior: quem as aceitou tem de as
     * aceitar de novo (o teste ponta a ponta está em HigherEducationConditionsTest). Os Termos ficam com a sua versão.
     */
    #[Test]
    public function the_date_changes_the_policy_and_agreement_versions(): void
    {
        $this->date(null);
        $none = LegalDocuments::documentVersions();

        $this->date('2027-01-11');
        $published = LegalDocuments::documentVersions();

        $this->assertSame($none['terms_version'], $published['terms_version']);
        $this->assertSame('2027-01-11', $published['processing_version']);
        $this->assertSame('2027-01-11', $published['privacy_version']);
        $this->assertNotSame($none, $published);
        // A lista de subcontratantes segue a data da Política, como sempre.
        $this->assertSame(LegalDocuments::privacy()['effective_from'], LegalDocuments::subprocessors()['effective_from']);
    }

    #[Test]
    public function the_notice_appears_from_its_date_and_is_dismissed_like_the_others(): void
    {
        $this->date('2027-01-11');
        $never = User::factory()->create(['privacy_notice_dismissed_at' => null]);
        $before = User::factory()->create(['privacy_notice_dismissed_at' => '2027-01-10 18:00:00']);
        $after = User::factory()->create(['privacy_notice_dismissed_at' => '2027-01-11 09:00:00']);

        foreach ([$never, $before] as $user) {
            $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
                ->where('auth.should_see_privacy_notice', true)
                ->where('auth.privacy_notice_topic', 'special_education')
                ->where('auth.privacy_notice_special_education', true));
        }

        $this->actingAs($after)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', false)
            ->missing('auth.privacy_notice_special_education'));

        $this->actingAs($before)->post('/avisos/privacidade')->assertRedirect();
        $this->actingAs($before->fresh())->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', false)
            ->missing('auth.privacy_notice_special_education'));
    }

    /**
     * Quem fechou a faixa no próprio dia da data — por exemplo a de outro aviso, antes de a data ter sido aplicada no
     * servidor — volta a vê-la uma vez no dia seguinte, com o aviso da Educação Especial. A versão dos documentos não
     * muda por isso: continua a ser a da data.
     */
    #[Test]
    public function whoever_closed_the_notice_on_the_same_day_sees_it_again_the_next_day(): void
    {
        $this->date('2027-01-11');
        $sameDay = User::factory()->create(['privacy_notice_dismissed_at' => '2027-01-11 01:30:00']);

        $this->actingAs($sameDay)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', false));

        $this->travelTo(CarbonImmutable::parse('2027-01-12 08:00:00', (string) config('app.timezone')));

        $this->assertSame('2027-01-11', LegalDocuments::privacy()['effective_from']);
        $this->assertSame('2027-01-11', LegalDocuments::documentVersions()['privacy_version']);
        $this->actingAs($sameDay)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', true)
            ->where('auth.privacy_notice_topic', 'special_education')
            ->where('auth.privacy_notice_special_education', true));

        // Uma vez: fechada no dia seguinte, não volta.
        $this->actingAs($sameDay)->post('/avisos/privacidade')->assertRedirect();
        $this->actingAs($sameDay->fresh())->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', false)
            ->missing('auth.privacy_notice_special_education'));
    }

    /** Uma data retroativa não muda nada e fica no registo — uma vez por pedido, não por cada leitura. */
    #[Test]
    public function a_retroactive_date_is_ignored_and_logged(): void
    {
        Log::spy();
        $this->date('2026-12-01');

        LegalDocuments::privacy();
        LegalDocuments::processing();

        $this->assertFalse(PrivacyVersion::describesSpecialEducation());
        Log::shouldHaveReceived('warning')->once();
    }

    #[Test]
    public function the_first_valid_date_publishes(): void
    {
        $this->date(PrivacyVersion::SPECIAL_EDUCATION_FIRST_DATE);

        $this->assertTrue(PrivacyVersion::describesSpecialEducation());
        $this->assertContains(self::HEADING, $this->headings('privacy'));
    }

    #[Test]
    public function without_the_date_the_shared_props_have_no_new_key(): void
    {
        $this->date(null);
        $user = User::factory()->create(['privacy_notice_dismissed_at' => null]);

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->missing('auth.privacy_notice_special_education')
            ->where('auth.privacy_notice_topic', PrivacyVersion::latestChange()));
    }
}
