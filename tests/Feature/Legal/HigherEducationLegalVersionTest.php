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

    public function test_no_approved_text_is_shipped_and_a_date_alone_changes_nothing(): void
    {
        $this->assertFalse(app(HigherEducationLegalTexts::class)->available());
        $before = $this->documents();

        $this->date(now()->subDay()->toDateString());

        $this->assertSame($before, $this->documents());
        $this->assertNull(PrivacyVersion::higherEducationDate());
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
