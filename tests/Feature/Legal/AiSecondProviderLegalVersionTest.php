<?php

namespace Tests\Feature\Legal;

use App\Models\User;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\PrivacyVersion;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A VERSÃO QUE ACRESCENTA O SEGUNDO PRESTADOR DE IA (0.250.0).
 *
 * Tem a sua própria data (`lapis.legal.ai_second_provider_effective_from`), vazia por defeito: sem ela, ou antes
 * dela, as páginas públicas ficam exatamente como estavam. A partir dela a lista de subcontratantes identifica os
 * dois prestadores e os restantes documentos continuam sem nomear nenhum.
 */
class AiSecondProviderLegalVersionTest extends TestCase
{
    use RefreshDatabase;

    private const PROVIDER_PUBLISHED_ON = '2026-12-07';

    private const PUBLISHED_ON = '2026-12-20';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-22 10:00:00', (string) config('app.timezone')));
        config(['lapis.legal.ai_provider_effective_from' => self::PROVIDER_PUBLISHED_ON]);
    }

    private function publish(): void
    {
        config(['lapis.legal.ai_second_provider_effective_from' => self::PUBLISHED_ON]);
    }

    /** @return list<array<string, mixed>> */
    private function publicDocuments(): array
    {
        return [LegalDocuments::terms(), LegalDocuments::privacy(), LegalDocuments::processing(), LegalDocuments::subprocessors()];
    }

    private function encoded(mixed $document): string
    {
        return json_encode($document, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @param  'privacy'|'processing'|'subprocessors'  $document */
    private function section(string $document, string $heading): string
    {
        $section = collect(LegalDocuments::{$document}()['sections'])->firstWhere('heading', $heading);

        $this->assertNotNull($section, "«{$document}» perdeu a secção «{$heading}».");

        return implode(' ', $section['body']);
    }

    #[Test]
    public function no_date_is_configured_by_default(): void
    {
        $this->assertNull(config('lapis.legal.ai_second_provider_effective_from'));
    }

    /** @return array<string, array{string|null}> */
    public static function datesThatDoNotPublish(): array
    {
        return [
            'sem data' => [null],
            'data vazia' => [''],
            'data futura' => ['2026-12-23'],
            'data inválida' => ['2026-13-45'],
            'texto qualquer' => ['em breve'],
        ];
    }

    #[Test]
    #[DataProvider('datesThatDoNotPublish')]
    public function without_a_reached_date_the_public_documents_stay_exactly_as_they_were(?string $date): void
    {
        $before = $this->publicDocuments();

        config(['lapis.legal.ai_second_provider_effective_from' => $date]);

        $this->assertFalse(PrivacyVersion::describesAiSecondProvider());
        $this->assertSame($before, $this->publicDocuments());
        $this->assertStringNotContainsString('Anthropic', $this->encoded($this->publicDocuments()));
        $this->assertNotSame('ai_second_provider', PrivacyVersion::latestChange());
    }

    #[Test]
    public function the_day_before_the_date_nothing_changes_and_on_the_day_it_does(): void
    {
        $this->publish();

        $this->travelTo(CarbonImmutable::parse('2026-12-19 23:59:59', (string) config('app.timezone')));
        $this->assertStringNotContainsString('Anthropic', $this->encoded($this->publicDocuments()));
        $this->assertSame(self::PROVIDER_PUBLISHED_ON, LegalDocuments::processing()['effective_from']);

        $this->travelTo(CarbonImmutable::parse('2026-12-20 00:00:00', (string) config('app.timezone')));
        $this->assertStringContainsString('Anthropic', $this->encoded(LegalDocuments::subprocessors()));
        $this->assertSame(self::PUBLISHED_ON, LegalDocuments::processing()['effective_from']);
        $this->assertSame(self::PUBLISHED_ON, LegalDocuments::privacy()['effective_from']);
        $this->assertSame(self::PUBLISHED_ON, LegalDocuments::subprocessors()['effective_from']);
    }

    #[Test]
    public function it_has_no_effect_while_the_provider_version_is_not_in_force(): void
    {
        config(['lapis.legal.ai_provider_effective_from' => null]);
        $before = $this->publicDocuments();

        $this->publish();

        $this->assertFalse(PrivacyVersion::describesAiSecondProvider());
        $this->assertSame($before, $this->publicDocuments());
    }

    #[Test]
    public function the_list_names_both_providers_with_the_facts_about_the_new_one(): void
    {
        $this->publish();

        $list = $this->section('subprocessors', 'Inteligência artificial');

        foreach ([
            'Google Cloud EMEA Limited',
            'Gemini API',
            'API Claude',
            'Anthropic Ireland, Limited',
            'Dublin',
            'não pode treinar modelos',
            'cláusulas contratuais-tipo',
            '30 dias',
            '2 anos',
            '7 anos',
            'Estados Unidos da América',
            'Cada pedido é enviado a um só deles',
        ] as $statement) {
            $this->assertStringContainsString($statement, $list);
        }
    }

    #[Test]
    public function the_policy_the_agreement_and_the_terms_name_neither_provider(): void
    {
        $this->publish();

        $neutral = $this->encoded([LegalDocuments::terms(), LegalDocuments::privacy(), LegalDocuments::processing()]);

        foreach (['Anthropic', 'Claude', 'Gemini', 'Google Cloud EMEA'] as $name) {
            $this->assertStringNotContainsString($name, $neutral);
        }

        $this->assertStringNotContainsString('um prestador externo', $neutral);
        $this->assertStringContainsString('prestadores externos', $this->section('privacy', 'Inteligência artificial'));
        $this->assertStringContainsString('Estados Unidos da América, sem opção de tratamento exclusivamente na União Europeia', $this->section('privacy', 'Transferências internacionais'));
        $this->assertStringContainsString('Os subcontratantes de IA estão identificados', $this->section('processing', 'Objeto, duração e natureza do tratamento'));
        $this->assertStringContainsString('Os prestadores das funcionalidades de inteligência artificial', $this->section('processing', 'Outros subcontratantes'));
    }

    #[Test]
    public function the_policy_describes_the_usage_records_the_retention_and_the_allowance(): void
    {
        $this->publish();

        $ai = $this->section('privacy', 'Inteligência artificial');
        $this->assertStringContainsString('pode consultá-los por pessoa', $ai);
        $this->assertStringContainsString('nunca o conteúdo', $ai);
        $this->assertStringContainsString('13 meses de calendário', $ai);
        $this->assertStringContainsString('limite mensal', $ai);
        $this->assertStringContainsString('13 meses de calendário', $this->section('privacy', 'Durante quanto tempo'));

        // O prazo escrito é o que a rotina cumpre.
        config(['retention.ai_usage_months' => 6]);
        $this->assertStringContainsString('6 meses de calendário', $this->section('privacy', 'Durante quanto tempo'));
    }

    #[Test]
    public function the_opt_out_is_only_mentioned_when_the_policy_offers_it(): void
    {
        $this->publish();

        $this->assertFalse(PrivacyVersion::describesUsageMetrics());
        $this->assertStringNotContainsString('Não registar a minha utilização', $this->encoded(LegalDocuments::privacy()));

        DB::table('usage_collection_periods')->insert(['started_at' => '2026-10-16 09:00:00', 'ended_at' => null]);
        $this->app->forgetScopedInstances();

        $this->assertStringContainsString('não abrange estes registos', $this->section('privacy', 'Inteligência artificial'));
    }

    #[Test]
    public function the_in_app_notice_takes_the_new_topic_from_the_date(): void
    {
        $user = User::factory()->create(['privacy_notice_dismissed_at' => CarbonImmutable::parse('2026-12-19 12:00:00')]);

        $this->publish();

        $this->assertSame('ai_second_provider', PrivacyVersion::latestChange());
        $this->actingAs($user)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('auth.should_see_privacy_notice', true)->where('auth.privacy_notice_topic', 'ai_second_provider'));
    }
}
