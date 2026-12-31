<?php

namespace Tests\Feature\Legal;

use App\Support\Legal\LegalDocuments;
use App\Support\Legal\LegalVersions;
use App\Support\Legal\PrivacyVersion;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * AS VERSÕES DOS DOCUMENTOS LEGAIS LEEM-SE POR DATA (`?versao=AAAA-MM-DD`): a que ainda não entrou em vigor, também
 * sem anúncio prévio, e a anterior, depois de uma versão nova. Cada versão é o que o código mostra no dia em que vigora
 * (`PrivacyVersion::asOf`). A versão em vigor fica byte a byte como estava, e a lista das versões viaja fora dela.
 */
class LegalVersionsByDateTest extends TestCase
{
    use RefreshDatabase;

    /** A frase reforçada do acesso técnico na Educação Especial (Política da versão de 01/01). */
    private const SUPPORT_SENTENCE = 'não vê o conteúdo desta área nem o pode alterar';

    protected function setUp(): void
    {
        parent::setUp();
        // Como em produção: a partilha e a Educação Especial a 01/01, o superior a 04/01, sem a declaração.
        config([
            'lapis.legal.ai_provider_effective_from' => '2026-12-07',
            'lapis.legal.ai_usage_records_effective_from' => '2026-12-13',
            'lapis.legal.ai_second_provider_effective_from' => '2026-12-24',
            'lapis.legal.material_sharing_effective_from' => '2027-01-01',
            'lapis.legal.special_education_effective_from' => '2027-01-01',
            'lapis.legal.higher_education_effective_from' => '2027-01-04',
            'lapis.legal.higher_education_conditions_published_on' => '2026-12-28',
            'lapis.legal.terms_responsibility_effective_from' => null,
        ]);
    }

    private function at(string $instant): void
    {
        $this->travelTo(CarbonImmutable::parse($instant, (string) config('app.timezone')));
    }

    /**
     * Os quatro documentos como a página em vigor os mostra, sem as chaves de navegação.
     *
     * @return array<string, array<string, mixed>>
     */
    private function inForce(): array
    {
        $strip = static function (array $document): array {
            unset($document['upcoming'], $document['preview']);

            return $document;
        };

        return [
            'terms' => $strip(LegalDocuments::terms()),
            'privacy' => $strip(LegalDocuments::privacy()),
            'processing' => $strip(LegalDocuments::processing()),
            'subprocessors' => $strip(LegalDocuments::subprocessors()),
        ];
    }

    /** @param  array<string, mixed>  $document */
    private function text(array $document): string
    {
        return json_encode($document['sections'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>|null  $document
     * @return array<string, mixed>
     */
    private function stripped(?array $document): array
    {
        $this->assertNotNull($document);
        unset($document['upcoming'], $document['preview'], $document['superseded']);

        return $document;
    }

    #[Test]
    public function before_the_first_of_january_the_versions_of_that_day_and_of_the_fourth_can_be_read(): void
    {
        $this->at('2027-01-01 00:00:00');
        $onTheFirst = $this->inForce();
        $this->at('2027-01-04 00:00:00');
        $onTheFourth = $this->inForce();

        $this->at('2026-12-31 18:00:00');

        $this->assertSame(['2026-12-24', '2027-01-01', '2027-01-04'], LegalVersions::dates('privacy'));
        $this->assertSame(['2026-12-24', '2027-01-01', '2027-01-04'], LegalVersions::dates('processing'));
        $this->assertStringNotContainsString(self::SUPPORT_SENTENCE, $this->text(LegalDocuments::privacy()));

        foreach (['terms', 'privacy', 'processing', 'subprocessors'] as $key) {
            $first = LegalVersions::document($key, '2027-01-01');

            // Exatamente o que a página vai mostrar nesse dia.
            $this->assertSame($onTheFirst[$key], $this->stripped($first), $key);
            $this->assertTrue($first['preview']);
            $this->assertNull($first['upcoming']);
            $this->assertNull($first['superseded']);
            $this->assertSame($onTheFourth[$key], $this->stripped(LegalVersions::document($key, '2027-01-04')), $key);
        }

        $this->assertStringContainsString(self::SUPPORT_SENTENCE, $this->text(LegalVersions::document('privacy', '2027-01-01') ?? []));
    }

    #[Test]
    public function the_announced_version_includes_what_enters_into_force_before_it_without_notice(): void
    {
        $this->at('2027-01-04 00:00:00');
        $onTheFourth = $this->inForce();

        $this->at('2026-12-31 18:00:00');
        $preview = LegalDocuments::privacy(upcoming: true);

        $this->assertTrue($preview['preview']);
        $this->assertSame('2027-01-04', $preview['effective_from']);
        // A pré-visualização do dia 4 inclui a versão do dia 1, que entra em vigor antes dela.
        $this->assertStringContainsString(self::SUPPORT_SENTENCE, $this->text($preview));
        $this->assertSame($onTheFourth['privacy'], $this->stripped($preview));
        $this->assertSame($onTheFourth['processing'], $this->stripped(LegalDocuments::processing(upcoming: true)));
        $this->assertSame($onTheFourth['subprocessors'], $this->stripped(LegalDocuments::subprocessors(upcoming: true)));
    }

    #[Test]
    public function after_a_new_version_the_previous_ones_can_still_be_read(): void
    {
        $this->at('2026-12-31 12:00:00');
        $onTheThirtyFirst = $this->inForce();
        $this->at('2027-01-01 09:00:00');
        $onTheFirst = $this->inForce();

        $this->at('2027-01-05 10:00:00');

        $this->assertSame(['2026-12-24', '2027-01-01', '2027-01-04'], LegalVersions::dates('privacy'));

        foreach (['terms', 'privacy', 'processing', 'subprocessors'] as $key) {
            $previous = LegalVersions::document($key, '2027-01-01');

            $this->assertSame($onTheFirst[$key], $this->stripped($previous), $key);
            $this->assertFalse($previous['preview']);
            $this->assertSame(['until' => '2027-01-03'], $previous['superseded']);
        }

        $older = LegalVersions::document('privacy', '2026-12-24');
        $this->assertSame($onTheThirtyFirst['privacy'], $this->stripped($older));
        $this->assertSame(['until' => '2026-12-31'], $older['superseded']);
    }

    #[Test]
    public function the_version_in_force_is_not_a_version_by_date_and_unknown_dates_are_not_versions(): void
    {
        $this->at('2026-12-31 18:00:00');

        $this->assertNull(LegalVersions::document('privacy', '2026-12-24'));
        $this->assertNull(LegalVersions::document('privacy', '2027-01-02'));
        $this->assertNull(LegalVersions::document('privacy', '2027-02-30'));
        $this->assertNull(LegalVersions::document('privacy', 'proxima'));
        // Antes do primeiro dia oferecido não se reconstrói nada.
        $this->assertNull(LegalVersions::document('privacy', '2026-12-13'));
    }

    #[Test]
    public function reading_a_version_by_date_leaves_the_clock_and_the_version_in_force_alone(): void
    {
        $this->at('2026-12-31 18:00:00');
        $before = [$this->inForce(), LegalDocuments::documentVersions(), PrivacyVersion::latestChange()];

        LegalVersions::document('privacy', '2027-01-04');
        LegalVersions::links('terms', null);

        try {
            PrivacyVersion::asOf(CarbonImmutable::parse('2027-01-04', (string) config('app.timezone')), function (): void {
                throw new \RuntimeException('falha a meio');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame($before, [$this->inForce(), LegalDocuments::documentVersions(), PrivacyVersion::latestChange()]);
    }

    #[Test]
    public function the_links_name_each_version_and_the_one_being_read(): void
    {
        $this->at('2026-12-31 18:00:00');

        $this->assertSame([
            ['effective_from' => '2026-12-24', 'href' => '/privacidade', 'kind' => 'current', 'viewing' => false],
            ['effective_from' => '2027-01-01', 'href' => '/privacidade?versao=2027-01-01', 'kind' => 'next', 'viewing' => true],
            ['effective_from' => '2027-01-04', 'href' => '/privacidade?versao=2027-01-04', 'kind' => 'next', 'viewing' => false],
        ], LegalVersions::links('privacy', '2027-01-01'));
    }

    #[Test]
    public function a_document_with_a_single_version_has_no_links(): void
    {
        config([
            'lapis.legal.material_sharing_effective_from' => null,
            'lapis.legal.special_education_effective_from' => null,
            'lapis.legal.higher_education_effective_from' => null,
        ]);
        $this->at('2026-12-31 18:00:00');

        $this->assertSame([], LegalVersions::links('privacy', null));
    }

    #[Test]
    public function the_declaration_version_is_listed_and_read_when_its_date_is_set(): void
    {
        config(['lapis.legal.terms_responsibility_effective_from' => '2027-01-08']);
        $this->at('2027-01-08 00:00:00');
        $onTheEighth = $this->inForce();

        $this->at('2027-01-02 10:00:00');

        $this->assertSame(['2027-01-01', '2027-01-04', '2027-01-08'], array_slice(LegalVersions::dates('terms'), -3));
        $this->assertSame($onTheEighth['terms'], $this->stripped(LegalVersions::document('terms', '2027-01-08')));
        // A pré-visualização anunciada dos Termos é a mesma versão.
        $this->assertSame($onTheEighth['terms'], $this->stripped(LegalDocuments::terms(upcoming: true)));
        // Na Política anuncia-se primeiro o dia 4, que é o que `?versao=proxima` mostra; o dia 8 lê-se pela data.
        $this->assertSame($onTheEighth['privacy'], $this->stripped(LegalVersions::document('privacy', '2027-01-08')));
    }

    /** @return array<string, array{string, key-of<LegalVersions::PATHS>}> */
    public static function pages(): array
    {
        return [
            'termos' => ['/termos', 'terms'],
            'privacidade' => ['/privacidade', 'privacy'],
            'acordo' => ['/tratamento-de-dados', 'processing'],
            'subcontratantes' => ['/subcontratantes', 'subprocessors'],
        ];
    }

    /** @param  key-of<LegalVersions::PATHS>  $key */
    #[Test]
    #[DataProvider('pages')]
    public function each_page_reads_a_version_by_date_and_lists_the_versions(string $path, string $key): void
    {
        $this->at('2026-12-31 18:00:00');
        $expected = LegalVersions::document($key, '2027-01-01');
        $current = LegalDocuments::{$key}();

        $this->get($path.'?versao=2027-01-01')->assertOk()->assertInertia(fn ($page) => $page
            ->component('legal/Document')
            ->where('document', $expected)
            ->where('document.preview', true)
            ->where('versions', LegalVersions::links($key, '2027-01-01'))
        );

        // Uma data que não é de nenhuma versão mostra a em vigor, como sempre.
        $this->get($path.'?versao=2030-01-01')->assertOk()->assertInertia(fn ($page) => $page
            ->where('document', $current)
        );
        $this->get($path)->assertOk()->assertInertia(fn ($page) => $page
            ->where('document', $current)
            ->where('versions', LegalVersions::links($key, $current['effective_from']))
        );
    }
}
