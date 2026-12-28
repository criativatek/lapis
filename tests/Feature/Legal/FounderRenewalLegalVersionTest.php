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
 * A VERSÃO DOS TERMOS SOBRE A RENOVAÇÃO DOS MEMBROS FUNDADORES (ADR-0023): os dois regimes, separados pela mesma data
 * que separa os preços.
 */
class FounderRenewalLegalVersionTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-12-28';

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.founder.legacy_until' => self::DATE.' 07:00:00']);
        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00:00', (string) config('app.timezone')));
    }

    private function terms(): string
    {
        return json_encode(LegalDocuments::terms(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function before_the_date_the_terms_are_the_previous_ones(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-28 06:59:59', (string) config('app.timezone')));

        $this->assertStringNotContainsString('Membro Fundador', $this->terms());
        $this->assertNotSame(self::DATE, LegalDocuments::termsVersion());
        $this->assertFalse(PrivacyVersion::pendingFounderRenewalNotice(null));
    }

    #[Test]
    public function from_the_date_the_terms_describe_both_regimes(): void
    {
        $terms = $this->terms();

        foreach ([
            'Lugares adquiridos antes das 07:00 de 28 de dezembro de 2026 (hora de Lisboa): a renovação anual mantém o valor de 29,90 €',
            'Lugares adquiridos a partir desse momento: 29,90 € nos primeiros 12 meses',
            '20 % de desconto sobre o preço regular em vigor',
            'Em nenhum dos casos a renovação é automática',
            'o benefício de renovação perde-se',
            'O reembolso do primeiro pagamento, incluindo o que resulte do exercício do direito de resolução, faz cessar a condição de Membro Fundador e liberta o lugar',
        ] as $expected) {
            $this->assertStringContainsString($expected, $terms);
        }

        $this->assertSame(self::DATE, LegalDocuments::terms()['effective_from']);
        $this->assertSame(self::DATE, LegalDocuments::termsVersion());
        // Só os Termos mudam.
        $this->assertNotSame(self::DATE, LegalDocuments::privacy()['effective_from']);
    }

    #[Test]
    public function the_notice_appears_once(): void
    {
        $user = User::factory()->create(['privacy_notice_dismissed_at' => '2026-12-27 18:00:00']);

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', true)
            ->where('auth.privacy_notice_topic', 'founder_renewal')
            ->where('auth.privacy_notice_founder_renewal', true));

        $this->actingAs($user)->post('/avisos/privacidade')->assertRedirect();
        $this->actingAs($user->fresh())->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', false)
            ->missing('auth.privacy_notice_founder_renewal'));
    }

    /** Os Termos dos Fundadores e a versão geral do Ensino Superior têm cada um a sua data, e convivem. */
    #[Test]
    public function the_founder_version_and_the_general_higher_education_version_coexist(): void
    {
        config(['lapis.legal.higher_education_effective_from' => '2027-01-10']);

        $this->assertSame(self::DATE, LegalDocuments::termsVersion());

        $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00:00', (string) config('app.timezone')));
        $terms = $this->terms();

        $this->assertSame('2027-01-10', LegalDocuments::termsVersion());
        $this->assertSame('2027-01-10', LegalDocuments::documentVersions()['processing_version']);
        $this->assertStringContainsString('Lugares adquiridos antes das 07:00', $terms);
        $this->assertStringContainsString('Ensino superior em fase experimental', $terms);
    }

    /** @return array<string, array{string, string}> */
    public static function higherEducationDates(): array
    {
        return [
            'o superior é a alteração mais recente' => ['2027-01-10', 'higher_education'],
            'os Fundadores são a alteração mais recente' => ['2027-01-02', 'founder_renewal'],
        ];
    }

    /** Nenhum dos avisos cala o outro, seja qual for o mais recente. */
    #[Test]
    #[DataProvider('higherEducationDates')]
    public function neither_notice_silences_the_other(string $higherEducationDate, string $topic): void
    {
        config(['lapis.legal.higher_education_effective_from' => $higherEducationDate]);
        $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00:00', (string) config('app.timezone')));
        $user = User::factory()->create(['privacy_notice_dismissed_at' => '2026-12-20 10:00:00']);

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.privacy_notice_topic', $topic)
            ->where('auth.privacy_notice_founder_renewal', true)
            ->where('auth.privacy_notice_higher_education_pending', true)
            ->where('auth.privacy_notice_higher_education.effective_from', $higherEducationDate));

        $this->actingAs($user)->post('/avisos/privacidade')->assertRedirect();
        $this->actingAs($user->fresh())->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', false)
            ->missing('auth.privacy_notice_higher_education_pending'));
    }
}
