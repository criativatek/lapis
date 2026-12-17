<?php

namespace Tests\Feature\Legal;

use App\Models\User;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\PrivacyVersion;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A VERSÃO QUE DESCREVE O ACESSO DO ALUNO À AUTOAVALIAÇÃO (0.285.0).
 *
 * A data vem escrita na configuração (publicar não pede nada ao `.env`). Antes dela os documentos são os de antes;
 * a partir dela deixam de dizer que o aluno não tem sessão nem acesso, sem afirmar nenhuma base jurídica nova.
 */
class SelfAssessmentAccessLegalVersionTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-12-17';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00:00', (string) config('app.timezone')));
    }

    private function encoded(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @return list<array<string, mixed>> */
    private function documents(): array
    {
        return [LegalDocuments::terms(), LegalDocuments::privacy(), LegalDocuments::processing()];
    }

    #[Test]
    public function the_publication_date_is_written_in_the_configuration(): void
    {
        $this->assertSame(self::DATE, config('lapis.legal.self_assessment_access_effective_from'));
    }

    #[Test]
    public function before_the_date_the_documents_say_what_they_said(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-16 23:59:59', (string) config('app.timezone')));

        $all = $this->encoded($this->documents());

        $this->assertStringContainsString('não existe registo, sessão ou acesso próprio para estes', $all);
        $this->assertStringContainsString('O aluno não tem conta, sessão nem acesso próprio', $all);
        $this->assertStringContainsString('não iniciam sessão e não acedem à aplicação', $all);
        $this->assertStringNotContainsString('sessão temporária', $all);
        $this->assertNotSame(self::DATE, LegalDocuments::termsVersion());
        $this->assertFalse(PrivacyVersion::pendingSelfAssessmentAccessNotice(null));
    }

    #[Test]
    public function from_the_date_the_three_documents_describe_the_temporary_access(): void
    {
        $all = $this->encoded($this->documents());

        foreach ([
            'não existe registo de conta nem acesso geral para estes',
            'numa sessão temporária limitada a essa autoavaliação',
            'numa sessão temporária de 45 minutos no máximo',
            'registo de sessão temporário, sem conta associada',
            'o próprio aluno preenche-a',
            'no armazenamento de sessão',
            'o código de acesso de cada aluno',
        ] as $expected) {
            $this->assertStringContainsString($expected, $all);
        }

        foreach ([
            'não existe registo, sessão ou acesso próprio',
            'O aluno não tem conta, sessão nem acesso próprio',
            'não iniciam sessão e não acedem à aplicação',
        ] as $gone) {
            $this->assertStringNotContainsString($gone, $all);
        }

        foreach ($this->documents() as $document) {
            $this->assertSame(self::DATE, $document['effective_from']);
        }

        $this->assertSame(self::DATE, LegalDocuments::termsVersion());
    }

    #[Test]
    public function the_announced_version_of_the_second_provider_carries_the_same_text(): void
    {
        config([
            'lapis.legal.ai_provider_effective_from' => '2026-12-07',
            'lapis.legal.ai_second_provider_effective_from' => '2026-12-24',
        ]);

        foreach ([LegalDocuments::privacy(upcoming: true), LegalDocuments::processing(upcoming: true)] as $preview) {
            $this->assertTrue($preview['preview']);
            $this->assertSame('2026-12-24', $preview['effective_from']);
            $this->assertStringContainsString('sessão temporária', $this->encoded($preview));
        }

        $current = LegalDocuments::privacy();
        $this->assertSame(self::DATE, $current['effective_from']);
        $this->assertSame('2026-12-24', $current['upcoming']['effective_from'] ?? null);
        $this->assertStringContainsString('sessão temporária', $this->encoded($current));
    }

    #[Test]
    public function the_notice_appears_once(): void
    {
        $user = User::factory()->create(['privacy_notice_dismissed_at' => '2026-12-16 18:00:00']);

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', true)
            ->where('auth.privacy_notice_topic', 'self_assessment_access')
            ->where('auth.privacy_notice_self_assessment_access', true));

        $this->actingAs($user)->post('/avisos/privacidade')->assertRedirect();
        $this->actingAs($user->fresh())->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', false)
            ->missing('auth.privacy_notice_self_assessment_access'));
    }
}
