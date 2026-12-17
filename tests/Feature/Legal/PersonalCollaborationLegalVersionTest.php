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
 * A VERSÃO QUE DESCREVE A COLABORAÇÃO ENTRE CONTAS (0.259.0).
 *
 * Data própria (`lapis.legal.personal_collaboration_effective_from`), vazia por defeito e independente das outras:
 * sem ela (ou com uma data futura ou inválida) os Termos, a Política, o Acordo e a lista de subcontratantes são byte
 * a byte os de antes. Com ela, os três documentos descrevem a troca de pedidos entre contas e passam a ter essa
 * data. Vale no próprio dia, sem anúncio prévio, e tem aviso próprio na faixa — ao lado dos da IA, sem os calar.
 */
class PersonalCollaborationLegalVersionTest extends TestCase
{
    use RefreshDatabase;

    private const HEADING = 'Colaboração entre contas';

    private const RESPONSIBILITY = 'nos termos das regras e instruções da organização escolar no âmbito da qual intervém';

    protected function setUp(): void
    {
        parent::setUp();
        // O relógio primeiro: tudo o que se cria a seguir nasce neste dia.
        $this->travelTo(CarbonImmutable::parse('2026-12-22 10:00:00', (string) config('app.timezone')));
        // As datas de IA como em produção a 2026-12-13; a do segundo prestador por definir.
        // A versão do acesso do aluno à autoavaliação tem a sua própria data (em vigor por omissão): estes testes são de outras.
        config(['lapis.legal.self_assessment_access_effective_from' => null]);
        config([
            'lapis.legal.ai_provider_effective_from' => '2026-12-07',
            'lapis.legal.ai_usage_records_effective_from' => '2026-12-13',
            'lapis.legal.ai_second_provider_effective_from' => null,
        ]);
    }

    private function date(?string $date): void
    {
        config(['lapis.legal.personal_collaboration_effective_from' => $date]);
    }

    /** @return list<mixed> */
    private function everything(): array
    {
        return [
            LegalDocuments::terms(), LegalDocuments::privacy(), LegalDocuments::processing(), LegalDocuments::subprocessors(),
            PrivacyVersion::effectiveDate(), LegalDocuments::termsVersion(),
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
        $this->assertNull(config('lapis.legal.personal_collaboration_effective_from'));
        $this->assertFalse(config('lapis.personal_collaboration_enabled'));
    }

    /** @return array<string, array{string|null}> */
    public static function datesThatDoNotPublish(): array
    {
        return [
            'sem data' => [null],
            'data vazia' => [''],
            'data futura' => ['2026-12-23'],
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
        $before = $this->everything();

        $this->date($date);

        $this->assertFalse(PrivacyVersion::describesPersonalCollaboration());
        $this->assertSame($before, $this->everything());
        $this->assertStringNotContainsString(self::HEADING, $this->encoded($this->everything()));
        $this->assertFalse(PrivacyVersion::pendingPersonalCollaborationNotice(null));
        $this->assertNotSame('personal_collaboration', PrivacyVersion::latestChange());
    }

    #[Test]
    public function on_its_date_the_three_documents_describe_the_collaboration_and_take_that_date(): void
    {
        $this->date('2026-12-22');

        $privacy = $this->section('privacy', self::HEADING);
        foreach ([
            'por iniciativa de ambos',
            'identificação mínima do aluno, opcional, escrita por quem pede',
            'É quem pede que escolhe o que escreve e o que envia',
            'cada profissional é responsável pelos dados que comunica',
            self::RESPONSIBILITY,
            'enquanto responsável pelo tratamento dos dados dos alunos, define as condições',
            'guarda o pedido e transmite-o entre as duas contas, por conta de quem o utiliza, aplicando minimização, isolamento e cifra',
            'Quem recebe lê apenas o que lhe foi enviado',
            'terminar a relação a qualquer momento',
            'bloquear outra pessoa',
            '«Conta encerrada»',
            'não recria relações nem pedidos',
            'não inclui o conteúdo do pedido, dados de alunos nem qualquer conteúdo pedagógico',
            'expira ao fim de 14 dias',
            '30 dias depois do fim da sua validade',
            'denunciá-lo a partir da própria página',
            'nunca o seu conteúdo',
        ] as $expected) {
            $this->assertStringContainsString($expected, $privacy);
        }
        $this->assertStringContainsString('Colaboração entre contas, quando a utiliza', $this->section('privacy', 'Para que usamos os dados'));
        $this->assertStringContainsString('Convites e pedidos da colaboração entre contas', $this->section('privacy', 'Durante quanto tempo'));

        $terms = $this->section('terms', self::HEADING);
        $this->assertStringContainsString('não exige a adesão da escola', $terms);
        $this->assertStringContainsString('é responsável pelos dados que comunica e pela legitimidade dessa comunicação', $terms);
        $this->assertStringContainsString('Comunique apenas os dados necessários', $terms);
        $this->assertStringContainsString('denunciar uma utilização abusiva', $terms);

        $processing = $this->section('processing', 'Objeto, duração e natureza do tratamento');
        $this->assertStringContainsString('por instrução de quem envia', $processing);
        $this->assertStringContainsString('É transmitido apenas o que quem envia escreveu', $processing);
        $this->assertStringContainsString('transmitir a essa conta, e só a ela', $this->section('processing', 'As suas instruções'));

        $this->assertSame('2026-12-22', LegalDocuments::terms()['effective_from']);
        $this->assertSame('2026-12-22', LegalDocuments::termsVersion(), 'Uma conta nova regista a versão nova.');
        $this->assertSame('2026-12-22', LegalDocuments::privacy()['effective_from']);
        $this->assertSame('2026-12-22', LegalDocuments::processing()['effective_from']);
        $this->assertSame('personal_collaboration', PrivacyVersion::latestChange());

        // Sem anúncio prévio: no dia anterior nada muda, e nenhuma página dá a ler «a versão que vem».
        $this->date('2026-12-23');
        $this->assertNull(LegalDocuments::privacy()['upcoming']);
        $this->assertStringNotContainsString(self::HEADING, $this->encoded(LegalDocuments::privacy(upcoming: true)));
    }

    #[Test]
    public function the_prazos_in_the_text_are_the_ones_the_sweep_applies(): void
    {
        $this->date('2026-12-22');
        config(['lapis.personal_collaboration.invitation_days' => 10, 'lapis.personal_collaboration.purge_after_days' => 45]);

        $privacy = $this->section('privacy', self::HEADING);
        $this->assertStringContainsString('expira ao fim de 10 dias', $privacy);
        $this->assertStringContainsString('45 dias depois do fim da sua validade', $privacy);
    }

    #[Test]
    public function the_text_names_no_provider_and_makes_no_internal_reservation(): void
    {
        $this->date('2026-12-22');
        $this->date(null);
        $before = $this->encoded([LegalDocuments::terms(), LegalDocuments::privacy(), LegalDocuments::processing()]);
        $this->date('2026-12-22');
        $all = $this->encoded([LegalDocuments::terms(), LegalDocuments::privacy(), LegalDocuments::processing()]);

        // Só conta o que a versão nova acrescenta: o texto anterior já fala, por exemplo, do período experimental do Pro.
        foreach (['por confirmar', 'validação jurídica', 'experimental', 'Anthropic', 'LAPIS_'] as $forbidden) {
            $this->assertSame(substr_count($before, $forbidden), substr_count($all, $forbidden), $forbidden);
        }
    }

    /**
     * Hoje é 2026-12-22. Por ordem: data da colaboração, data do segundo prestador de IA, data dos registos de IA;
     * e o que se espera: colaboração em vigor, segundo prestador em vigor, segundo prestador anunciado.
     *
     * @return array<string, array{string|null, string|null, string|null, bool, bool, bool}>
     */
    public static function combinations(): array
    {
        return [
            'só a colaboração' => ['2026-12-20', null, null, true, false, false],
            'colaboração e registos de IA' => ['2026-12-20', null, '2026-12-13', true, false, false],
            'colaboração e segundo prestador em vigor' => ['2026-12-20', '2026-12-18', '2026-12-13', true, true, false],
            'colaboração em vigor, segundo prestador anunciado' => ['2026-12-20', '2026-12-28', '2026-12-13', true, false, true],
            'colaboração por vir, segundo prestador anunciado' => ['2026-12-30', '2026-12-28', '2026-12-13', false, false, true],
            'colaboração por vir, registos por vir' => ['2026-12-30', null, '2027-01-05', false, false, false],
            'tudo no mesmo dia' => ['2026-12-22', '2026-12-22', '2026-12-22', true, true, false],
        ];
    }

    #[Test]
    #[DataProvider('combinations')]
    public function the_dates_work_in_any_combination(?string $collaboration, ?string $second, ?string $records, bool $hasCollaboration, bool $hasSecond, bool $announced): void
    {
        $this->date($collaboration);
        config([
            'lapis.legal.ai_second_provider_effective_from' => $second,
            'lapis.legal.ai_usage_records_effective_from' => $records,
        ]);

        $privacy = $this->encoded(LegalDocuments::privacy());
        $this->assertSame($hasCollaboration, str_contains($privacy, self::RESPONSIBILITY));
        $this->assertSame($hasSecond, str_contains($privacy, 'prestadores externos'));
        $this->assertSame($announced, LegalDocuments::privacy()['upcoming'] !== null);
        // A pré-visualização do segundo prestador inclui a colaboração quando já está em vigor, e nunca antes.
        $this->assertSame($hasCollaboration, str_contains($this->encoded(LegalDocuments::privacy(upcoming: true)), self::RESPONSIBILITY));
        $this->assertSame($hasCollaboration, PrivacyVersion::pendingPersonalCollaborationNotice(null));
        $this->assertSame($hasSecond || $announced, (PrivacyVersion::pendingAiNotice(null)['second_provider'] ?? null) !== null);
    }

    #[Test]
    public function the_notice_appears_from_the_date_and_is_dismissed_like_the_others(): void
    {
        $this->date('2026-12-22');
        $never = User::factory()->create(['privacy_notice_dismissed_at' => null]);
        $before = User::factory()->create(['privacy_notice_dismissed_at' => '2026-12-21 18:00:00']);
        $after = User::factory()->create(['privacy_notice_dismissed_at' => '2026-12-22 09:00:00']);

        foreach ([$never, $before] as $user) {
            $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
                ->where('auth.should_see_privacy_notice', true)
                ->where('auth.privacy_notice_topic', 'personal_collaboration')
                ->where('auth.privacy_notice_personal_collaboration', true));
        }

        $this->actingAs($after)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', false)
            ->missing('auth.privacy_notice_personal_collaboration'));

        // Fechar a faixa é o mesmo gesto de sempre.
        $this->actingAs($before)->post('/avisos/privacidade')->assertRedirect();
        $this->actingAs($before->fresh())->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', false)
            ->missing('auth.privacy_notice_personal_collaboration'));
    }

    #[Test]
    public function without_the_date_the_shared_props_have_no_new_key(): void
    {
        $this->date(null);
        $user = User::factory()->create(['privacy_notice_dismissed_at' => null]);

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->missing('auth.privacy_notice_personal_collaboration')
            ->where('auth.privacy_notice_topic', 'ai_usage_records'));
    }

    #[Test]
    public function neither_the_collaboration_notice_nor_the_ai_notices_silence_each_other(): void
    {
        // Registos de IA a 13, colaboração a 20, segundo prestador anunciado (28 − 7 = 21, depois da colaboração).
        $this->date('2026-12-20');
        config(['lapis.legal.ai_second_provider_effective_from' => '2026-12-28']);
        $never = User::factory()->create(['privacy_notice_dismissed_at' => null]);
        $closedBetween = User::factory()->create(['privacy_notice_dismissed_at' => '2026-12-20 12:00:00']);

        $this->actingAs($never)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.privacy_notice_topic', 'ai_second_provider')
            ->where('auth.privacy_notice_personal_collaboration', true)
            ->where('auth.privacy_notice_ai.usage_records', true)
            ->where('auth.privacy_notice_ai.second_provider.in_force', false));

        // Fechou depois da colaboração e antes do anúncio: só o anúncio é novo.
        $this->actingAs($closedBetween)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->missing('auth.privacy_notice_personal_collaboration')
            ->where('auth.privacy_notice_ai.usage_records', false)
            ->where('auth.privacy_notice_ai.second_provider.in_force', false));

        // A colaboração depois dos dois: é o assunto, e os da IA continuam lá.
        $this->date('2026-12-22');
        $this->actingAs($never)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.privacy_notice_topic', 'personal_collaboration')
            ->where('auth.privacy_notice_personal_collaboration', true)
            ->where('auth.privacy_notice_ai.usage_records', true));
    }
}
