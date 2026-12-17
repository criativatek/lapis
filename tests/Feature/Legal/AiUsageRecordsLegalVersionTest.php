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
 * A VERSÃO QUE DESCREVE OS REGISTOS DE UTILIZAÇÃO DA IA (0.250.0).
 *
 * Data própria (`lapis.legal.ai_usage_records_effective_from`), vazia por defeito, independente da do segundo
 * prestador e de qualquer prestador: as duas funcionam em qualquer combinação e ordem.
 */
class AiUsageRecordsLegalVersionTest extends TestCase
{
    use RefreshDatabase;

    private const BASIS = 'gerir o custo e a capacidade do serviço';

    private const SECOND = 'prestadores externos';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-22 10:00:00', (string) config('app.timezone')));
        config(['lapis.legal.ai_provider_effective_from' => '2026-12-07']);
        // A versão do acesso do aluno à autoavaliação tem a sua própria data (em vigor por omissão): estes testes são de outras.
        config(['lapis.legal.self_assessment_access_effective_from' => null]);
    }

    private function dates(?string $records, ?string $second): void
    {
        config([
            'lapis.legal.ai_usage_records_effective_from' => $records,
            'lapis.legal.ai_second_provider_effective_from' => $second,
        ]);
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

    private function section(string $heading): string
    {
        $section = collect(LegalDocuments::privacy()['sections'])->firstWhere('heading', $heading);

        $this->assertNotNull($section, "A Política perdeu a secção «{$heading}».");

        return implode(' ', $section['body']);
    }

    #[Test]
    public function no_date_is_configured_by_default(): void
    {
        $this->assertNull(config('lapis.legal.ai_usage_records_effective_from'));
    }

    /** @return array<string, array{string|null}> */
    public static function datesThatDoNotPublish(): array
    {
        return [
            'sem data' => [null],
            'data vazia' => [''],
            'data futura' => ['2026-12-23'],
            'data inválida' => ['2026-13-45'],
        ];
    }

    #[Test]
    #[DataProvider('datesThatDoNotPublish')]
    public function without_a_reached_date_nothing_changes(?string $date): void
    {
        $before = $this->publicDocuments();

        $this->dates($date, null);

        $this->assertSame($before, $this->publicDocuments());
        $this->assertNull(PrivacyVersion::pendingAiNotice(null));
        $this->assertNotSame('ai_usage_records', PrivacyVersion::latestChange());
    }

    #[Test]
    public function on_its_date_the_policy_describes_the_records_and_the_legal_basis_and_no_new_provider(): void
    {
        $this->dates('2026-12-22', null);

        $basis = $this->section('Com que fundamento tratamos os dados da sua conta');
        $this->assertStringContainsString(self::BASIS, $basis);
        $this->assertStringContainsString('alínea f)', $basis);
        $this->assertStringContainsString('Pode opor-se', $basis);

        $ai = $this->section('Inteligência artificial');
        $this->assertStringContainsString('pode consultá-los por pessoa', $ai);
        $this->assertStringContainsString('nunca o conteúdo', $ai);
        $this->assertStringContainsString('limite mensal', $ai);
        // O texto publicado sobre o fornecedor fica como estava.
        $this->assertStringContainsString('as integra, e não por nós.', $ai);
        $this->assertStringNotContainsString(self::SECOND, $this->encoded($this->publicDocuments()));
        $this->assertStringNotContainsString('Anthropic', $this->encoded($this->publicDocuments()));
        $this->assertStringContainsString('13 meses de calendário', $this->section('Durante quanto tempo'));
        $this->assertSame('2026-12-22', LegalDocuments::privacy()['effective_from']);
        $this->assertSame('2026-12-07', LegalDocuments::processing()['effective_from']);

        // O prazo escrito é o que a rotina cumpre.
        config(['retention.ai_usage_months' => 6]);
        $this->assertStringContainsString('6 meses de calendário', $this->section('Durante quanto tempo'));
    }

    #[Test]
    public function it_does_not_depend_on_any_provider(): void
    {
        config(['lapis.legal.ai_provider_effective_from' => null]);
        $this->dates('2026-12-22', null);

        $this->assertStringContainsString('pode consultá-los por pessoa', $this->section('Inteligência artificial'));
        $this->assertStringContainsString(self::BASIS, $this->section('Com que fundamento tratamos os dados da sua conta'));
        $this->assertSame('ai_usage_records', PrivacyVersion::latestChange());
    }

    /**
     * Hoje é 2026-12-22. Por ordem: data dos registos, data do segundo prestador, registos em vigor, segundo em
     * vigor, segundo anunciado.
     *
     * @return array<string, array{string|null, string|null, bool, bool, bool}>
     */
    public static function combinations(): array
    {
        return [
            'nenhuma' => [null, null, false, false, false],
            'só registos' => ['2026-12-20', null, true, false, false],
            'só segundo' => [null, '2026-12-20', false, true, false],
            'registos antes' => ['2026-12-18', '2026-12-20', true, true, false],
            'segundo antes' => ['2026-12-20', '2026-12-18', true, true, false],
            'no mesmo dia' => ['2026-12-20', '2026-12-20', true, true, false],
            'registos em vigor, segundo anunciado' => ['2026-12-20', '2026-12-28', true, false, true],
            'registos em vigor, segundo longe' => ['2026-12-20', '2027-01-20', true, false, false],
            'registos por vir, segundo em vigor' => ['2027-01-20', '2026-12-20', false, true, false],
            'ambas por vir, segundo anunciado' => ['2026-12-24', '2026-12-28', false, false, true],
        ];
    }

    #[Test]
    #[DataProvider('combinations')]
    public function the_two_dates_work_in_any_combination(?string $records, ?string $second, bool $hasRecords, bool $hasSecond, bool $announced): void
    {
        $this->dates($records, $second);

        $privacy = $this->encoded(LegalDocuments::privacy());
        $this->assertSame($hasRecords, str_contains($privacy, self::BASIS));
        $this->assertSame($hasRecords, str_contains($privacy, 'pode consultá-los por pessoa'));
        $this->assertSame($hasSecond, str_contains($privacy, self::SECOND));
        $this->assertSame($hasSecond, str_contains($this->encoded(LegalDocuments::subprocessors()), 'Anthropic'));
        $this->assertSame($announced, PrivacyVersion::announcesAiSecondProvider());
        $this->assertSame($announced, LegalDocuments::privacy()['upcoming'] !== null);

        $notice = PrivacyVersion::pendingAiNotice(null);
        $this->assertSame($hasRecords, $notice['usage_records'] ?? false);
        $this->assertSame($hasSecond || $announced, ($notice['second_provider'] ?? null) !== null);
    }

    #[Test]
    public function the_coming_version_includes_the_records_when_they_apply_by_then(): void
    {
        $this->dates('2026-12-24', '2026-12-28');
        $this->assertStringContainsString(self::BASIS, $this->encoded(LegalDocuments::privacy(upcoming: true)));

        $this->dates('2026-12-30', '2026-12-28');
        $this->assertStringNotContainsString(self::BASIS, $this->encoded(LegalDocuments::privacy(upcoming: true)));
    }

    #[Test]
    public function neither_notice_silences_the_other(): void
    {
        // Anunciado desde 2026-12-21; os registos entram depois, a 22.
        $this->dates('2026-12-22', '2026-12-28');
        $never = User::factory()->create(['privacy_notice_dismissed_at' => null]);
        $closedInBetween = User::factory()->create(['privacy_notice_dismissed_at' => '2026-12-21 12:00:00']);

        $this->actingAs($never)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.privacy_notice_topic', 'ai_usage_records')
            ->where('auth.privacy_notice_ai.usage_records', true)
            ->where('auth.privacy_notice_ai.second_provider.in_force', false));

        $this->actingAs($closedInBetween)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.privacy_notice_ai.usage_records', true)
            ->where('auth.privacy_notice_ai.second_provider', null));
    }

    #[Test]
    public function the_opt_out_is_only_mentioned_when_the_policy_offers_it(): void
    {
        $this->dates('2026-12-22', null);

        $this->assertFalse(PrivacyVersion::describesUsageMetrics());
        $this->assertStringNotContainsString('Não registar a minha utilização', $this->encoded(LegalDocuments::privacy()));

        DB::table('usage_collection_periods')->insert(['started_at' => '2026-10-16 09:00:00', 'ended_at' => null]);
        $this->app->forgetScopedInstances();

        $this->assertStringContainsString('não abrange estes registos', $this->section('Inteligência artificial'));
    }
}
