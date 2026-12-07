<?php

namespace Tests\Feature\Legal;

use App\Models\User;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\PrivacyVersion;
use App\Support\Support\IssueConsent;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A VERSÃO DAS CONDIÇÕES COMERCIAIS (0.216.0).
 *
 * Os Termos passam a descrever a subscrição do Pro (transferência bancária, faturação pela entidade responsável,
 * livre resolução do consumidor, reclamações) e a Política passa a indicar os dados de faturação. Como a versão do
 * fornecedor de IA, só existe a partir da sua própria data (`lapis.legal.commercial_effective_from`): antes disso —
 * ou sem data — os documentos são byte a byte os de antes, com as datas de antes.
 */
class CommercialTermsLegalVersionTest extends TestCase
{
    use RefreshDatabase;

    private const PUBLISHED_ON = '2026-12-10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00', (string) config('app.timezone')));
    }

    /** @param  'terms'|'privacy'|'processing'  $document */
    private function section(string $document, string $heading): string
    {
        $section = collect(LegalDocuments::{$document}()['sections'])->firstWhere('heading', $heading);

        $this->assertNotNull($section, "«{$document}» perdeu a secção «{$heading}».");

        return implode(' ', $section['body']);
    }

    private function terms(): string
    {
        return json_encode(LegalDocuments::terms(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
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
    public function without_a_reached_date_every_document_is_exactly_as_before(?string $date): void
    {
        config(['lapis.legal.commercial_effective_from' => null]);
        $before = [
            LegalDocuments::terms(), LegalDocuments::privacy(), LegalDocuments::processing(),
            LegalDocuments::subprocessors(), PrivacyVersion::effectiveDate(), LegalDocuments::termsVersion(),
        ];

        config(['lapis.legal.commercial_effective_from' => $date]);

        $this->assertFalse(PrivacyVersion::describesCommercialTerms());
        $this->assertSame($before, [
            LegalDocuments::terms(), LegalDocuments::privacy(), LegalDocuments::processing(),
            LegalDocuments::subprocessors(), PrivacyVersion::effectiveDate(), LegalDocuments::termsVersion(),
        ]);
        $this->assertSame('2026-09-03', LegalDocuments::terms()['effective_from']);
        $this->assertSame('2026-09-15', LegalDocuments::privacy()['effective_from']);
        $this->assertNotSame('commercial_terms', PrivacyVersion::latestChange());
        $this->assertStringNotContainsString('transferência bancária', $this->terms());
        $this->assertStringNotContainsString('livroreclamacoes', $this->terms());
        $this->assertStringNotContainsString('faturação que indicar', json_encode(LegalDocuments::privacy(), JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function from_its_date_the_terms_describe_the_commercial_conditions(): void
    {
        config(['lapis.legal.commercial_effective_from' => self::PUBLISHED_ON]);

        $this->assertTrue(PrivacyVersion::describesCommercialTerms());
        $this->assertSame(self::PUBLISHED_ON, LegalDocuments::terms()['effective_from']);

        $plans = $this->section('terms', 'Planos e condições comerciais');
        $entity = (string) config('lapis.legal.controller_name');
        $support = (string) config('lapis.legal.support_email');

        $this->assertStringContainsString("Os planos pagos são contratados com a {$entity}, que recebe os pagamentos e emite as faturas.", $plans);
        $this->assertStringContainsString('O plano Pro é uma subscrição anual.', $plans);
        $this->assertStringContainsString('O pagamento é feito por transferência bancária', $plans);
        $this->assertStringContainsString('O plano é ativado depois de confirmarmos a entrada do pagamento; até lá, a conta mantém o plano que tinha.', $plans);
        $this->assertStringContainsString("A fatura é emitida pela {$entity}", $plans);
        $this->assertStringContainsString('A subscrição não é renovada automaticamente e não há cobranças recorrentes.', $plans);
        $this->assertStringContainsString('no prazo de 14 dias a contar da sua celebração, sem indicar o motivo', $plans);
        $this->assertStringContainsString("Basta comunicá-lo por escrito para {$support}.", $plans);
        $this->assertStringContainsString('os direitos que a lei reserva aos consumidores não se aplicam', $plans);
        $this->assertStringContainsString('não é renovado automaticamente e, no final, a conta regressa ao plano Base', $plans);
        $this->assertStringContainsString('nos termos da secção «Encerramento da conta»', $plans);

        $law = $this->section('terms', 'Lei aplicável e resolução de litígios');
        $this->assertStringContainsString("reclamação por escrito para {$support}", $law);
        $this->assertStringContainsString('Livro de Reclamações Eletrónico, em www.livroreclamacoes.pt', $law);
        $this->assertStringContainsString('www.consumidor.gov.pt', $law);
        $this->assertStringContainsString('Centro Nacional de Informação e Arbitragem de Conflitos de Consumo (www.cniacc.pt) tem âmbito nacional', $law);
        // Os três parágrafos de antes continuam lá.
        $this->assertStringContainsString('A estes Termos aplica-se a lei portuguesa.', $law);
        $this->assertStringContainsString('são competentes os tribunais territorialmente competentes nos termos da lei', $law);
    }

    /** O que os Termos deliberadamente não afirmam. */
    #[Test]
    public function the_terms_do_not_state_what_has_not_been_decided(): void
    {
        config(['lapis.legal.commercial_effective_from' => self::PUBLISHED_ON]);

        $terms = $this->terms();
        $lower = mb_strtolower($terms);

        $this->assertDoesNotMatchRegularExpression('/\bIVA\b/u', $terms);
        $this->assertDoesNotMatchRegularExpression('/\d+\s*(€|euros?)/u', $terms);
        foreach (['renovação automática', 'renova-se automaticamente', 'foro exclusivo', 'comarca', 'reembolso integral', 'aderimos', 'aderiu', 'adesão ao centro'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $lower, "Os Termos afirmam «{$forbidden}».");
        }
        // Não se promete um fim que o código não executa.
        $this->assertDoesNotMatchRegularExpression('/\btermina\b/u', mb_strtolower($this->section('terms', 'Planos e condições comerciais')));
        // Nem se qualifica o professor.
        $this->assertStringNotContainsString('o professor é consumidor', $lower);
        $this->assertStringNotContainsString('o professor é um profissional', $lower);
    }

    #[Test]
    public function the_policy_states_the_billing_data_and_how_long_it_is_kept(): void
    {
        $before = json_encode(LegalDocuments::privacy(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('NIF, morada e email de faturação', $before);

        config(['lapis.legal.commercial_effective_from' => self::PUBLISHED_ON]);

        $this->assertSame(self::PUBLISHED_ON, LegalDocuments::privacy()['effective_from']);
        $this->assertSame(self::PUBLISHED_ON, PrivacyVersion::effectiveDate());

        $data = $this->section('privacy', 'Dados do professor');
        $this->assertStringContainsString('nome ou designação, NIF, morada e email de faturação', $data);
        $this->assertStringContainsString('Não tratamos dados de cartões nem credenciais bancárias', $data);

        $kept = $this->section('privacy', 'Durante quanto tempo');
        $this->assertStringContainsString('Dados de faturação e registo de pedidos de subscrição e de pagamentos: conservados enquanto forem necessários ao cumprimento das obrigações fiscais e contabilísticas. Não está definido um prazo automático de eliminação, e por isso não indicamos um.', $kept);

        // A faturação já tinha finalidade e fundamento; não se mexe.
        $this->assertStringContainsString('incluindo faturação quando aplicável', $this->section('privacy', 'Para que usamos os dados'));
        $this->assertStringContainsString('obrigações fiscais e contabilísticas associadas a um plano pago', $this->section('privacy', 'Com que fundamento tratamos os dados da sua conta'));
    }

    #[Test]
    public function the_agreement_and_the_subprocessor_text_do_not_change_and_the_agreement_keeps_its_date(): void
    {
        $agreement = LegalDocuments::processing();
        $list = LegalDocuments::subprocessors();

        config(['lapis.legal.commercial_effective_from' => self::PUBLISHED_ON]);

        $this->assertSame($agreement, LegalDocuments::processing());
        $this->assertSame('2026-09-15', LegalDocuments::processing()['effective_from']);
        // A lista não muda de texto; a sua data segue a da Política (regra existente).
        $this->assertSame($list['sections'], LegalDocuments::subprocessors()['sections']);
        $this->assertSame(self::PUBLISHED_ON, LegalDocuments::subprocessors()['effective_from']);
    }

    #[Test]
    public function with_an_earlier_ai_provider_date_each_document_takes_its_own_date(): void
    {
        config([
            'lapis.legal.ai_provider_effective_from' => '2026-12-07',
            'lapis.legal.commercial_effective_from' => self::PUBLISHED_ON,
        ]);

        $this->assertSame(self::PUBLISHED_ON, LegalDocuments::terms()['effective_from']);
        $this->assertSame(self::PUBLISHED_ON, LegalDocuments::privacy()['effective_from']);
        $this->assertSame('2026-12-07', LegalDocuments::processing()['effective_from']);
        $this->assertSame('commercial_terms', PrivacyVersion::latestChange());
        // As duas versões estão em vigor ao mesmo tempo.
        $this->assertStringContainsString('prestador externo', $this->section('privacy', 'Inteligência artificial'));
        $this->assertStringContainsString('NIF, morada e email de faturação', $this->section('privacy', 'Dados do professor'));
    }

    #[Test]
    public function with_a_later_ai_provider_date_the_policy_follows_the_most_recent_and_the_terms_keep_theirs(): void
    {
        config([
            'lapis.legal.ai_provider_effective_from' => '2026-12-12',
            'lapis.legal.commercial_effective_from' => self::PUBLISHED_ON,
        ]);

        $this->assertSame(self::PUBLISHED_ON, LegalDocuments::terms()['effective_from']);
        $this->assertSame('2026-12-12', LegalDocuments::privacy()['effective_from']);
        $this->assertSame('2026-12-12', LegalDocuments::processing()['effective_from']);
        $this->assertSame('ai_provider', PrivacyVersion::latestChange());
    }

    #[Test]
    public function the_notice_comes_back_on_the_day_with_its_own_topic(): void
    {
        $closedBefore = User::factory()->create(['privacy_notice_dismissed_at' => '2026-12-01 09:00:00']);
        $closedAfter = User::factory()->create(['privacy_notice_dismissed_at' => '2026-12-12 09:00:00']);

        $this->assertFalse($closedBefore->shouldSeePrivacyNotice());

        config(['lapis.legal.commercial_effective_from' => self::PUBLISHED_ON]);

        $this->assertTrue($closedBefore->shouldSeePrivacyNotice());
        $this->assertFalse($closedAfter->shouldSeePrivacyNotice());
        $this->assertSame('commercial_terms', PrivacyVersion::latestChange());

        $this->actingAs($closedBefore)->get('/dashboard')->assertOk()
            ->assertInertia(fn ($page) => $page->where('auth.should_see_privacy_notice', true)->where('auth.privacy_notice_topic', 'commercial_terms'));
    }

    #[Test]
    public function a_future_date_changes_nothing_until_it_arrives(): void
    {
        $user = User::factory()->create(['privacy_notice_dismissed_at' => '2026-12-01 09:00:00']);

        config(['lapis.legal.commercial_effective_from' => '2026-12-18']);
        $this->assertFalse(PrivacyVersion::describesCommercialTerms());
        $this->assertFalse($user->shouldSeePrivacyNotice());
        $this->assertSame('2026-09-03', LegalDocuments::termsVersion());

        $this->travelTo(CarbonImmutable::parse('2026-12-18 00:30:00', (string) config('app.timezone')));
        $this->assertTrue(PrivacyVersion::describesCommercialTerms());
        $this->assertTrue($user->shouldSeePrivacyNotice());
    }

    #[Test]
    public function an_account_created_after_the_date_records_the_new_terms_version(): void
    {
        $register = function (string $email): User {
            $this->post(route('register.store'), [
                'name' => 'Professora Teste',
                'email' => $email,
                'password' => 'password',
                'password_confirmation' => 'password',
            ]);
            auth()->logout();

            return User::where('email', $email)->firstOrFail();
        };

        $this->assertSame('2026-09-03', $register('antes@escola.pt')->terms_version);

        config(['lapis.legal.commercial_effective_from' => self::PUBLISHED_ON]);

        $this->assertSame(self::PUBLISHED_ON, $register('depois@escola.pt')->terms_version);
        $this->assertSame(self::PUBLISHED_ON, IssueConsent::currentVersion());
    }
}
