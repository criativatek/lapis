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
 * A VERSÃO QUE DESCREVE A PARTILHA DE MATERIAIS PEDAGÓGICOS ENTRE UTILIZADORES.
 *
 * Data própria (`lapis.legal.material_sharing_effective_from`), vazia por defeito e independente das outras: sem ela
 * (ou com uma data futura ou inválida) os Termos, a Política, o Acordo e a lista de subcontratantes são byte a byte os
 * de antes. Com ela, os três documentos descrevem a partilha e passam a ter essa data, sem que nenhum parágrafo
 * existente mude. Vale no próprio dia, sem anúncio prévio, e tem aviso próprio na faixa.
 */
class MaterialSharingLegalVersionTest extends TestCase
{
    use RefreshDatabase;

    private const HEADING = 'Partilha de materiais pedagógicos';

    private const NO_STUDENT_DATA = 'Nunca são partilhados dados de alunos';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00:00', (string) config('app.timezone')));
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
        config(['lapis.legal.material_sharing_effective_from' => $date]);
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

    #[Test]
    public function no_date_is_configured_by_default(): void
    {
        $this->assertNull(config('lapis.legal.material_sharing_effective_from'));
    }

    /** @return array<string, array{string|null}> */
    public static function datesThatDoNotPublish(): array
    {
        return [
            'sem data' => [null],
            'data vazia' => [''],
            'data futura' => ['2026-12-30'],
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

        $this->assertFalse(PrivacyVersion::describesMaterialSharing());
        $this->assertNull(PrivacyVersion::materialSharingAt());
        $this->assertSame(hash('sha256', $before), hash('sha256', $this->encoded($this->everything())));
        $this->assertStringNotContainsString(self::HEADING, $this->encoded($this->everything()));
        $this->assertStringNotContainsStringIgnoringCase('materiais pedagógicos', $this->encoded($this->everything()));
        $this->assertFalse(PrivacyVersion::pendingMaterialSharingNotice(null));
        $this->assertNotSame('material_sharing', PrivacyVersion::latestChange());
    }

    #[Test]
    public function on_its_date_the_three_documents_describe_the_sharing_and_take_that_date(): void
    {
        $this->date('2026-12-29');

        $privacy = $this->section('privacy', self::HEADING);
        foreach ([
            'só produz efeitos se quem a recebe a aceitar',
            'apenas a estrutura do material, tal como estava no momento do envio',
            self::NO_STUDENT_DATA,
            'não vê a escola de quem partilha nem tem acesso à sua conta, às suas turmas, aos seus alunos',
            'tratado apenas para fazer chegar a partilha a essa pessoa',
            'É guardado cifrado enquanto a partilha aguarda resposta e apagado quando deixa de ser necessário',
            'A aplicação não diz a quem partilha se o endereço corresponde a uma conta',
            'não inclui o conteúdo do material nem a mensagem',
            'um único email de convite, com a única finalidade de lhe entregar a partilha',
            'é a responsável por este tratamento',
            'que o seu endereço foi indicado por quem partilha e como pode recusar',
            'tem uma ligação para esta Política',
            'Não inclui a mensagem de quem partilha, o título do material nem qualquer conteúdo comercial',
            'Não criamos conta a ninguém',
            'interesse legítimo',
            'artigo 6.º, n.º 1, alínea f) do Regulamento',
            'Pode também opor-se a este tratamento a qualquer momento',
            'pedir para não voltar a receber convites do Lapispro',
            'não são afetadas pela revogação',
            'expira ao fim de 14 dias',
            '30 dias depois do fim da sua validade',
            'nunca o seu conteúdo',
        ] as $expected) {
            $this->assertStringContainsString($expected, $privacy);
        }
        $this->assertStringContainsString('Partilha de materiais pedagógicos entre utilizadores, por iniciativa de quem partilha e com aceitação de quem recebe', $this->section('privacy', 'Para que usamos os dados'));
        $this->assertStringContainsString('tem também fundamento próprio, indicado na secção «Partilha de materiais pedagógicos»', $this->section('privacy', 'Com que fundamento tratamos os dados da sua conta'));
        $this->assertStringContainsString('Partilhas de materiais pedagógicos e convites', $this->section('privacy', 'Durante quanto tempo'));

        $terms = $this->section('terms', self::HEADING);
        foreach ([
            'Quem partilha responde pelo conteúdo que partilha',
            'não contêm dados pessoais de alunos nem de terceiros',
            'Cada cópia é um material seu, independente do original',
            'Partilhar não dá a quem recebe acesso à conta, à organização, às turmas, aos alunos',
            'pode revogar a partilha a qualquer momento',
            'as cópias que essa pessoa já tiver feito são suas e não são apagadas',
        ] as $expected) {
            $this->assertStringContainsString($expected, $terms);
        }

        $this->assertStringContainsString(
            'Partilhar com outro utilizador a estrutura de um material pedagógico é uma instrução do professor que partilha; nessas partilhas, não transferimos dados pessoais de alunos.',
            $this->section('processing', 'As suas instruções'),
        );

        $this->assertSame('2026-12-29', LegalDocuments::terms()['effective_from']);
        $this->assertSame('2026-12-29', LegalDocuments::termsVersion(), 'Uma conta nova regista a versão nova.');
        $this->assertSame('2026-12-29', LegalDocuments::privacy()['effective_from']);
        $this->assertSame('2026-12-29', LegalDocuments::processing()['effective_from']);
        $this->assertSame('material_sharing', PrivacyVersion::latestChange());

        // Sem anúncio prévio: no dia anterior nada muda, e nenhuma página dá a ler «a versão que vem».
        $this->date('2026-12-30');
        $this->assertNull(LegalDocuments::privacy()['upcoming']);
        $this->assertStringNotContainsString(self::HEADING, $this->encoded(LegalDocuments::privacy(upcoming: true)));
    }

    /**
     * Nada do que já existia muda: com a data, cada documento é o de antes com parágrafos e secções acrescentados,
     * e cada acrescento é sobre a partilha. A lista de subcontratantes só muda na data, que é sempre a da Política.
     */
    #[Test]
    public function on_its_date_nothing_that_existed_changes(): void
    {
        $this->date(null);
        $before = ['terms' => LegalDocuments::terms(), 'privacy' => LegalDocuments::privacy(), 'processing' => LegalDocuments::processing()];
        $subprocessors = LegalDocuments::subprocessors();

        $this->date('2026-12-29');
        $after = ['terms' => LegalDocuments::terms(), 'privacy' => LegalDocuments::privacy(), 'processing' => LegalDocuments::processing()];

        $this->assertSame(array_replace($subprocessors, ['effective_from' => '2026-12-29']), LegalDocuments::subprocessors());
        $this->assertSame(LegalDocuments::privacy()['effective_from'], LegalDocuments::subprocessors()['effective_from']);

        foreach ($before as $name => $document) {
            foreach (['title', 'intro', 'related'] as $key) {
                $this->assertSame($document[$key], $after[$name][$key], "{$name}.{$key}");
            }

            $afterSections = collect($after[$name]['sections'])->keyBy('heading');
            $added = $afterSections->keys()->diff(collect($document['sections'])->pluck('heading'))->values()->all();
            $this->assertSame($name === 'processing' ? [] : [self::HEADING], $added, "{$name}: secções novas");

            foreach ($document['sections'] as $section) {
                $now = $afterSections[$section['heading']]['body'];
                $extra = array_values(array_diff($now, $section['body']));

                // A ordem e o texto do que existia ficam iguais.
                $this->assertSame($section['body'], array_values(array_intersect($now, $section['body'])), "{$name}: «{$section['heading']}»");
                foreach ($extra as $paragraph) {
                    $this->assertMatchesRegularExpression('/[Pp]artilha/u', $paragraph, "{$name}: «{$section['heading']}»");
                }
            }
        }
    }

    #[Test]
    public function the_prazos_in_the_text_are_the_ones_the_invitation_sweep_applies(): void
    {
        $this->date('2026-12-29');
        config(['lapis.personal_collaboration.invitation_days' => 10, 'lapis.personal_collaboration.purge_after_days' => 45]);

        $privacy = $this->section('privacy', self::HEADING);
        $this->assertStringContainsString('expira ao fim de 10 dias', $privacy);
        $this->assertStringContainsString('45 dias depois do fim da sua validade', $privacy);
    }

    #[Test]
    public function the_new_text_names_no_provider_school_or_internal_reservation(): void
    {
        $this->date(null);
        $before = $this->encoded([LegalDocuments::terms(), LegalDocuments::privacy(), LegalDocuments::processing()]);
        $this->date('2026-12-29');
        $all = $this->encoded([LegalDocuments::terms(), LegalDocuments::privacy(), LegalDocuments::processing()]);

        foreach (['por confirmar', 'validação jurídica', 'experimental', 'Anthropic', 'Google', 'LAPIS_', 'TODO'] as $forbidden) {
            $this->assertSame(substr_count($before, $forbidden), substr_count($all, $forbidden), $forbidden);
        }
    }

    #[Test]
    public function it_is_independent_of_the_personal_collaboration_date(): void
    {
        $this->date('2026-12-28');
        config(['lapis.legal.personal_collaboration_effective_from' => '2026-12-29']);

        $this->assertTrue(PrivacyVersion::describesMaterialSharing());
        $this->assertSame('personal_collaboration', PrivacyVersion::latestChange());
        $this->assertStringContainsString(self::NO_STUDENT_DATA, $this->section('privacy', self::HEADING));
        $this->assertSame('2026-12-29', LegalDocuments::privacy()['effective_from']);

        // As duas secções coexistem, pela ordem: colaboração e depois partilha.
        $headings = collect(LegalDocuments::privacy()['sections'])->pluck('heading')->all();
        $this->assertGreaterThan(array_search('Colaboração entre contas', $headings, true), array_search(self::HEADING, $headings, true));
        $this->assertTrue(PrivacyVersion::pendingMaterialSharingNotice(null));
        $this->assertTrue(PrivacyVersion::pendingPersonalCollaborationNotice(null));
    }

    #[Test]
    public function the_notice_appears_from_the_date_and_is_dismissed_like_the_others(): void
    {
        $this->date('2026-12-29');
        $never = User::factory()->create(['privacy_notice_dismissed_at' => null]);
        $before = User::factory()->create(['privacy_notice_dismissed_at' => '2026-12-28 18:00:00']);
        $after = User::factory()->create(['privacy_notice_dismissed_at' => '2026-12-29 09:00:00']);

        foreach ([$never, $before] as $user) {
            $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
                ->where('auth.should_see_privacy_notice', true)
                ->where('auth.privacy_notice_topic', 'material_sharing')
                ->where('auth.privacy_notice_material_sharing', true));
        }

        $this->actingAs($after)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', false)
            ->missing('auth.privacy_notice_material_sharing'));

        $this->actingAs($before)->post('/avisos/privacidade')->assertRedirect();
        $this->actingAs($before->fresh())->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', false)
            ->missing('auth.privacy_notice_material_sharing'));
    }

    #[Test]
    public function without_the_date_the_shared_props_have_no_new_key(): void
    {
        $this->date(null);
        $user = User::factory()->create(['privacy_notice_dismissed_at' => null]);

        $this->assertNotSame('material_sharing', PrivacyVersion::latestChange());
        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->missing('auth.privacy_notice_material_sharing')
            ->where('auth.privacy_notice_topic', PrivacyVersion::latestChange()));
    }
}
