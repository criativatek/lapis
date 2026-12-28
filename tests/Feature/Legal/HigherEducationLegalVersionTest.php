<?php

namespace Tests\Feature\Legal;

use App\Support\Legal\HigherEducationLegalTexts;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\PrivacyVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A vigência própria dos textos do ensino superior. Os textos aqui são de ensaio: os reais aguardam aprovação. */
class HigherEducationLegalVersionTest extends TestCase
{
    use RefreshDatabase;

    private function texts(): void
    {
        $this->app->instance(HigherEducationLegalTexts::class, new class extends HigherEducationLegalTexts
        {
            public function privacySection(): array
            {
                return ['ENSAIO secção.'];
            }

            public function privacyRetention(): array
            {
                return ['ENSAIO conservação.'];
            }

            public function processingCategories(): array
            {
                return ['ENSAIO categorias.'];
            }

            public function processingSupport(): array
            {
                return ['ENSAIO apoio.'];
            }

            public function termsSection(): array
            {
                return ['ENSAIO termos.'];
            }
        });
    }

    /** @return array<string, mixed> */
    private function documents(): array
    {
        return [
            'terms' => LegalDocuments::terms(),
            'privacy' => LegalDocuments::privacy(),
            'processing' => LegalDocuments::processing(),
            'subprocessors' => LegalDocuments::subprocessors(),
        ];
    }

    private function date(?string $date): void
    {
        config(['lapis.legal.higher_education_effective_from' => $date]);
    }

    public function test_the_texts_ship_but_without_a_date_nothing_changes(): void
    {
        $this->assertTrue(app(HigherEducationLegalTexts::class)->available());
        $general = (string) json_encode($this->documents(), JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('unidades curriculares', $general);
        $this->assertNull(PrivacyVersion::higherEducationDate());
        $this->assertNull(PrivacyVersion::higherEducationConditionsDate());
        $this->assertNull(LegalDocuments::higherEducationConditions());
        $this->get('/condicoes-ensino-superior')->assertNotFound();
    }

    public function test_the_specific_conditions_are_readable_at_once_and_leave_the_general_documents_untouched(): void
    {
        $before = $this->documents();
        $today = now()->toDateString();
        config(['lapis.legal.higher_education_conditions_published_on' => $today]);

        $this->assertSame($before, $this->documents());
        $this->assertNull(PrivacyVersion::higherEducationNoticeAt());
        $this->assertSame(7, PrivacyVersion::ADVANCE_NOTICE_DAYS);

        $document = LegalDocuments::higherEducationConditions();
        $this->assertSame($today, $document['effective_from']);
        $text = (string) json_encode($document, JSON_UNESCAPED_UNICODE);

        foreach (['pelo menos 30 dias', '31 de agosto de 2027', 'número de estudante', 'não são usados em funcionalidades de inteligência artificial', 'Não há aceitação automática, pré-selecionada nem retroativa', 'contacte-nos e tratamos o pedido'] as $expected) {
            $this->assertStringContainsString($expected, $text, $expected);
        }
        // Não se promete o que o código ou o procedimento ainda não fazem.
        foreach (['15 dias', 'eliminamos também as classificações', 'Gemini', 'é a mesma nas duas áreas'] as $absent) {
            $this->assertStringNotContainsString($absent, $text, $absent);
        }
        foreach (['pontuações de cada questão', 'Objeto e finalidade do tratamento', 'reaplicamos, por procedimento nosso', 'por aceitar estas Condições'] as $expected) {
            $this->assertStringContainsString($expected, $text, $expected);
        }
        $this->assertStringNotContainsString('estes Termos não equivale', $text);

        $this->get('/condicoes-ensino-superior')->assertOk();
    }

    /**
     * A aceitação regista a versão das condições, não o texto do anexo: este teste prende um ao outro. Se
     * falhar, o texto mudou — suba as versões em `config/higher_education_conditions.php` e junte o novo par.
     */
    public function test_the_annex_text_cannot_change_without_a_new_conditions_version(): void
    {
        config([
            'lapis.legal.higher_education_conditions_published_on' => now()->toDateString(),
            'lapis.legal.controller_name' => 'Entidade Fictícia',
            'retention.personal_account_closure_days' => 30,
        ]);
        $annex = LegalDocuments::higherEducationConditions();
        $pinned = ['superior-experimental-dados-reais-2026-12-28' => '784d2a775799ad0dadf22ca77d2afa25cb463fac0015de23728e681bbebd428b'];

        $this->assertSame(
            $pinned[config('higher_education_conditions.real_data.version')] ?? null,
            hash('sha256', (string) json_encode([$annex['title'], $annex['intro'], $annex['sections']], JSON_UNESCAPED_UNICODE)),
        );
    }

    public function test_google_leaves_the_list_even_without_a_second_provider_date(): void
    {
        config([
            'lapis.legal.ai_provider_effective_from' => now()->subMonth()->toDateString(),
            'lapis.legal.ai_second_provider_effective_from' => null,
            'lapis.legal.higher_education_effective_from' => now()->toDateString(),
        ]);
        $active = collect(LegalDocuments::subprocessors()['sections'])->firstWhere('heading', 'Inteligência artificial');

        $this->assertStringNotContainsString('Google', implode(' ', $active['body']));
        $this->assertStringContainsString('Anthropic', implode(' ', $active['body']));
    }

    public function test_the_notice_knows_whether_anthropic_is_already_listed(): void
    {
        $this->date(now()->addDays(5)->toDateString());
        config(['lapis.legal.ai_provider_effective_from' => now()->subMonth()->toDateString()]);

        config(['lapis.legal.ai_second_provider_effective_from' => now()->subDays(20)->toDateString()]);
        $this->assertSame(['google_retired' => true, 'adds_anthropic' => false], LegalDocuments::higherEducationSubprocessorChange());

        config(['lapis.legal.ai_second_provider_effective_from' => null]);
        $this->assertSame(['google_retired' => true, 'adds_anthropic' => true], LegalDocuments::higherEducationSubprocessorChange());

        config(['lapis.legal.ai_provider_effective_from' => null]);
        $this->assertSame(['google_retired' => false, 'adds_anthropic' => false], LegalDocuments::higherEducationSubprocessorChange());
    }

    public function test_a_future_publication_date_publishes_nothing(): void
    {
        config(['lapis.legal.higher_education_conditions_published_on' => now()->addDay()->toDateString()]);

        $this->assertNull(LegalDocuments::higherEducationConditions());
    }

    public function test_the_general_documents_take_in_higher_education_and_retire_google_on_their_own_date(): void
    {
        config([
            'lapis.legal.ai_provider_effective_from' => now()->subMonth()->toDateString(),
            'lapis.legal.ai_second_provider_effective_from' => now()->subDays(20)->toDateString(),
        ]);
        $before = (string) json_encode(LegalDocuments::subprocessors(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Google, através do serviço Gemini API — funcionalidades', $before);

        config(['lapis.legal.higher_education_effective_from' => now()->toDateString()]);

        $list = LegalDocuments::subprocessors();
        $active = collect($list['sections'])->firstWhere('heading', 'Inteligência artificial');
        $this->assertStringNotContainsString('Google', implode(' ', $active['body']));
        $this->assertStringContainsString('Anthropic', implode(' ', $active['body']));
        $this->assertContains('Prestadores anteriores', array_column($list['sections'], 'heading'));
        $this->assertSame(now()->toDateString(), $list['effective_from']);

        $general = (string) json_encode($this->documents(), JSON_UNESCAPED_UNICODE);
        foreach (['os alunos e os estudantes do ensino superior', 'instituição de ensino superior', 'No ensino básico e secundário, a maioria', 'O que lhe cabe a si', 'número de processo ou número de estudante'] as $expected) {
            $this->assertStringContainsString($expected, $general, $expected);
        }
        $this->assertStringNotContainsString('OS PRESTADORES.', $general);
    }

    public function test_without_a_valid_date_the_texts_stay_out(): void
    {
        $before = $this->documents();
        $this->texts();

        foreach ([null, '', '06/01/2027', '2027-02-31'] as $date) {
            $this->date($date);
            $this->assertSame($before, $this->documents(), (string) $date);
        }
        // Longe da data: nem anúncio.
        $this->date(now()->addDays(8)->toDateString());
        $this->assertSame($before, $this->documents());
    }

    public function test_within_the_notice_period_the_current_text_stays_and_the_next_one_can_be_read(): void
    {
        // Só o ensino superior: a versão dos Termos dos Fundadores (28/12) tem os seus próprios testes, com a
        // coexistência das duas em FounderRenewalLegalVersionTest.
        config(['billing.founder.legacy_until' => null]);

        $before = $this->documents();
        $this->texts();
        $date = now()->addDays(5)->toDateString();
        $this->date($date);

        foreach (['privacy', 'processing'] as $document) {
            $current = LegalDocuments::$document();
            $this->assertSame($before[$document]['sections'], $current['sections']);
            $this->assertSame($before[$document]['effective_from'], $current['effective_from']);
            $this->assertSame($date, $current['upcoming']['effective_from']);

            $next = LegalDocuments::$document(true);
            $this->assertSame($date, $next['effective_from']);
            $this->assertStringContainsString('ENSAIO', (string) json_encode($next, JSON_UNESCAPED_UNICODE));
        }

        $this->assertSame($before['subprocessors'], LegalDocuments::subprocessors());
        $this->assertSame($before['terms'], LegalDocuments::terms());
        $this->assertNotNull(PrivacyVersion::noticeAt());
        $this->assertSame('higher_education', PrivacyVersion::latestChange());
    }

    public function test_from_the_date_the_three_documents_show_the_new_text_with_that_date(): void
    {
        $this->texts();
        $date = now()->toDateString();
        $this->date($date);

        foreach (['terms', 'privacy', 'processing'] as $document) {
            $current = LegalDocuments::$document();
            $this->assertSame($date, $current['effective_from'], $document);
            $this->assertStringContainsString('ENSAIO', (string) json_encode($current, JSON_UNESCAPED_UNICODE), $document);
        }
        $this->assertSame($date, LegalDocuments::termsVersion());
        $this->assertContains('Estudantes do ensino superior', array_column(LegalDocuments::privacy()['sections'], 'heading'));
        $this->assertContains('Ensino superior em fase experimental', array_column(LegalDocuments::terms()['sections'], 'heading'));
    }
}
