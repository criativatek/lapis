<?php

namespace Tests\Feature\Legal;

use App\Models\User;
use App\Support\Collaboration\ColleagueSearch;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\PrivacyVersion;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A VERSÃO QUE DESCREVE A PESQUISA DE COLEGAS PELO NOME (0.271.0).
 *
 * Data própria (`lapis.legal.colleague_search_effective_from`), vazia por defeito: sem ela (ou com uma data futura
 * ou inválida, ou sem a versão da colaboração entre contas) os documentos são byte a byte os de antes e a pesquisa
 * não existe. Com ela, os Termos e a Política dizem quem pode ser encontrado, o que se vê e que se pode desligar.
 */
class ColleagueSearchLegalVersionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // O relógio primeiro: tudo o que se cria a seguir nasce neste dia.
        $this->travelTo(CarbonImmutable::parse('2026-12-22 10:00:00', (string) config('app.timezone')));
        config([
            'lapis.personal_collaboration_enabled' => true,
            'lapis.legal.personal_collaboration_effective_from' => '2026-12-14',
        ]);
    }

    private function date(?string $date): void
    {
        config(['lapis.legal.colleague_search_effective_from' => $date]);
    }

    /** @return list<mixed> */
    private function everything(): array
    {
        return [
            LegalDocuments::terms(), LegalDocuments::privacy(), LegalDocuments::processing(), LegalDocuments::subprocessors(),
            PrivacyVersion::effectiveDate(), LegalDocuments::termsVersion(), PrivacyVersion::latestChange(),
        ];
    }

    /** @param  'terms'|'privacy'  $document */
    private function section(string $document): string
    {
        return implode(' ', collect(LegalDocuments::{$document}()['sections'])->firstWhere('heading', 'Colaboração entre contas')['body']);
    }

    /** @return array<string, array{string|null}> */
    public static function datesThatDoNotPublish(): array
    {
        return [
            'sem data' => [null],
            'data vazia' => [''],
            'data futura' => ['2026-12-23'],
            'data inválida' => ['2026-13-45'],
            'texto qualquer' => ['amanhã'],
        ];
    }

    #[Test]
    #[DataProvider('datesThatDoNotPublish')]
    public function without_a_reached_date_every_document_is_exactly_as_before_and_the_search_does_not_exist(?string $date): void
    {
        $this->assertNull(config('lapis.legal.colleague_search_effective_from'), 'Vazia por defeito.');
        $before = $this->everything();

        $this->date($date);

        $this->assertSame($before, $this->everything());
        $this->assertStringNotContainsString('pelo nome', json_encode($this->everything(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $this->assertFalse(ColleagueSearch::available());
        $this->assertFalse(PrivacyVersion::pendingColleagueSearchNotice(null));
    }

    #[Test]
    public function without_the_version_it_completes_the_date_publishes_nothing(): void
    {
        config(['lapis.legal.personal_collaboration_effective_from' => null]);
        $before = $this->everything();

        $this->date('2026-12-22');

        $this->assertSame($before, $this->everything());
        $this->assertFalse(ColleagueSearch::available());
    }

    #[Test]
    public function on_its_date_the_terms_and_the_policy_say_who_can_be_found_and_what_is_seen(): void
    {
        $processing = LegalDocuments::processing();
        $this->date('2026-12-22');

        foreach ([
            'Está desligada, a não ser que a ligue',
            'vê o nome da sua conta e, se a escrever, uma informação profissional curta',
            'nunca o seu endereço de email, contactos, nem qualquer dado das suas turmas ou dos seus alunos',
            'Pode desligá-la quando quiser, e deixa de aparecer de imediato',
            'depende da sua aceitação',
            'Não guardamos os nomes procurados nem quem foi encontrado',
        ] as $expected) {
            $this->assertStringContainsString($expected, $this->section('privacy'));
        }

        $this->assertStringContainsString('só o podem encontrar pelo nome se o permitir', $this->section('terms'));
        $this->assertStringContainsString('não deve ser usada para reunir, copiar ou divulgar nomes', $this->section('terms'));

        $this->assertSame('2026-12-22', LegalDocuments::terms()['effective_from']);
        $this->assertSame('2026-12-22', LegalDocuments::termsVersion());
        $this->assertSame('2026-12-22', LegalDocuments::privacy()['effective_from']);
        $this->assertSame($processing, LegalDocuments::processing(), 'O Acordo não muda: nada disto é de alunos.');
        $this->assertTrue(ColleagueSearch::available());
    }

    #[Test]
    public function the_notice_appears_from_the_date_once_and_only_then(): void
    {
        $user = User::factory()->create(['privacy_notice_dismissed_at' => '2026-12-21 18:00:00']);

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', false)
            ->missing('auth.privacy_notice_colleague_search'));

        $this->date('2026-12-22');
        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', true)
            ->where('auth.privacy_notice_topic', 'colleague_search')
            ->where('auth.privacy_notice_colleague_search', true)
            ->missing('auth.privacy_notice_personal_collaboration'));

        $this->actingAs($user)->post('/avisos/privacidade')->assertRedirect();
        $this->actingAs($user->fresh())->get('/dashboard')->assertInertia(fn ($page) => $page
            ->where('auth.should_see_privacy_notice', false)
            ->missing('auth.privacy_notice_colleague_search'));
    }
}
