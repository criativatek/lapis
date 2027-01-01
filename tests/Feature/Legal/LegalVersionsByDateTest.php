<?php

namespace Tests\Feature\Legal;

use App\Models\UsageCollectionPeriod;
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
        // «Ver também» é navegação: numa versão por data leva às versões desse dia (ver o teste próprio).
        $strip = static function (array $document): array {
            unset($document['upcoming'], $document['preview'], $document['related']);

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
        unset($document['upcoming'], $document['preview'], $document['superseded'], $document['related']);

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

    /**
     * As datas de produção, as dos registos das publicações: as mesmas com que os guiões de publicação calculam o hash
     * dos textos em vigor (LEGAL_PHP), incluindo o início da recolha de métricas, que entra na Política.
     */
    private function production(): void
    {
        config([
            'lapis.legal.ai_provider_effective_from' => '2026-12-07',
            'lapis.legal.ai_second_provider_effective_from' => '2026-12-24',
            'lapis.legal.ai_usage_records_effective_from' => '2026-12-13',
            'lapis.legal.colleague_search_effective_from' => '2026-12-14',
            'lapis.legal.commercial_effective_from' => '2026-12-08',
            'lapis.legal.higher_education_conditions_published_on' => '2026-12-28',
            'lapis.legal.higher_education_effective_from' => '2027-01-04',
            'lapis.legal.lesson_service_effective_from' => '2026-12-07',
            'lapis.legal.personal_collaboration_effective_from' => '2026-12-14',
            'lapis.legal.special_education_effective_from' => '2027-01-01',
            'lapis.legal.material_sharing_effective_from' => '2027-01-01',
            'lapis.legal.terms_responsibility_effective_from' => null,
            'billing.founder.legacy_until' => '2026-12-28 10:19:43',
        ]);
        UsageCollectionPeriod::query()->insert(['started_at' => '2026-10-16 22:39:52']);
    }

    /** O hash dos textos em vigor, com a expressão dos guiões de publicação (LEGAL_PHP): sha256 e bytes. */
    private function legalPhp(): string
    {
        $json = json_encode([
            'terms' => LegalDocuments::terms(),
            'privacy' => LegalDocuments::privacy(),
            'processing' => LegalDocuments::processing(),
            'subprocessors' => LegalDocuments::subprocessors(),
            'controller' => LegalDocuments::controller(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return hash('sha256', $json).' '.strlen($json);
    }

    /** @param  array<string, mixed>  $document */
    private function fingerprint(array $document): string
    {
        return $document['effective_from'].' '.hash('sha256', json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * AS VERSÕES PUBLICADAS OU JÁ DEFINIDAS, FIXADAS, SEM A DATA DA DECLARAÇÃO. Por dia: o hash dos textos em vigor pela
     * expressão dos guiões de publicação (LEGAL_PHP) e, por documento, a data da versão e o sha256 do documento sem a
     * navegação. O de 31/12 (`84597808…`) é o verificado em produção. Os de 01/01 e 04/01 são calculados a partir do
     * código com as datas de produção, não verificados em produção: valem enquanto a data da declaração não estiver
     * definida. Com ela (ver DECLARATION) o hash do conjunto em vigor muda já a 31/12, pelo anúncio, e a partir de 01/01 os
     * Termos e a Política mudam de texto. Uma edição que mude uma versão já publicada ou já definida faz falhar este
     * teste. Cada versão nova acrescenta-se aqui quando a sua data é definida. Nunca se atualiza um valor.
     *
     * @var array<string, array{legal_php: string, documents: array<key-of<LegalVersions::PATHS>, string>}>
     */
    private const PUBLISHED = [
        '2026-12-31 12:00:00' => [
            'legal_php' => '84597808189b2551786b9b79f3a3c0767f606e8a74d13460c8c71695208a0aa2 86999',
            'documents' => [
                'terms' => '2026-12-28 a07bed62646fa6d780406885021e8459ba88ba4f42013dbdd439975fbc4bd3df',
                'privacy' => '2026-12-24 a226a12f98aee581e9e503704a037782eb56fd63397becac373d246fc4365775',
                'processing' => '2026-12-24 7400cad764fb382931e8370973479a53341e17af8f3da35d8a9324f90abbb8ed',
                'subprocessors' => '2026-12-24 906c92bf4d325af731a75d51eab47ed773aff27971b3d584b762775507e450e3',
            ],
        ],
        '2027-01-01 12:00:00' => [
            'legal_php' => 'a2718dae6fa657c062516a81a10e1df429d773c1fb0458e72f044a8c0ee02953 108373',
            'documents' => [
                'terms' => '2027-01-01 9cd5472d6e94c19917493a87ed8b71610f4735401e6870f64154314984f5cc9e',
                'privacy' => '2027-01-01 4289607f9b33db038f43a0348d260d64dbefe4ee08aee2e10172dcc7117af728',
                'processing' => '2027-01-01 271478f3e596542a191bf6a24661331d728042633d219dee85ee626b72a579f3',
                'subprocessors' => '2027-01-01 43362dce20d31754fe066936fa8e700cb342c5cb69a10761afa9a1b67173eb69',
            ],
        ],
        '2027-01-04 12:00:00' => [
            'legal_php' => '108676f07e935d7df502b2d1adb3f10c90a75ab48cf617c74864efd352c40c7e 117083',
            'documents' => [
                'terms' => '2027-01-04 c800d4d205c578c349a8030deabc4430ede326b830c9a69cfbb8ba1e42dc6b22',
                'privacy' => '2027-01-04 32cac8b1101d077f3d0c0966e3b3fa0ee045ec1e903456ab1d4a9cdb8bcc7bed',
                'processing' => '2027-01-04 cda5c53d856d007b4f377e17c3c3e692c6d2be010c595df911a3e195334af56c',
                'subprocessors' => '2027-01-04 d431d2434ab2285aec7e2ae936e648f3a51bc8e11fda52bad9db9e7335b95228',
            ],
        ],
    ];

    /**
     * AS MESMAS VERSÕES COM A DATA DA DECLARAÇÃO (`LAPIS_LEGAL_TERMS_RESPONSIBILITY_DATE=2027-01-01`, a primeira data
     * admissível), e as versões que ela cria. Fixadas antes de entrarem em vigor: uma edição não pode mudar em silêncio o
     * texto que o anúncio dá a ler. A declaração entra no mesmo dia que as versões de 01/01 sem ela, por isso não cria um
     * dia novo: muda o texto dos Termos e da Política a 01/01 e a 04/01. O Acordo e a lista de subcontratantes ficam iguais
     * aos de PUBLISHED. A 31/12 os documentos em vigor são os de PUBLISHED; o hash do conjunto muda (`3c0b8e35…`, e não
     * `84597808…`) só pelo anúncio. A partir do momento em que a data estiver escrita em produção, o hash do conjunto em
     * vigor a 01/01 é `74467d8a…` (e não `a2718dae…`, de PUBLISHED); nenhum destes três está ainda verificado em produção.
     *
     * @var array<string, array{legal_php: string, documents: array<key-of<LegalVersions::PATHS>, string>}>
     */
    private const DECLARATION = [
        '2026-12-31 12:00:00' => [
            'legal_php' => '3c0b8e35fdf4120654dab12e58121c5c9a9bea845ae0bbd5173c15729c924415 87090',
            'documents' => self::PUBLISHED['2026-12-31 12:00:00']['documents'],
        ],
        '2027-01-01 12:00:00' => [
            'legal_php' => '74467d8a1f1383295efc1fe17dcc590afc9591e9b8635046e89e97c22c9cf9f0 113502',
            'documents' => [
                'terms' => '2027-01-01 71efe030db430f4b8c250ccb80077dabfbcb49c693af306d6d71396a2fae2b3b',
                'privacy' => '2027-01-01 66114b42976b7d1daeb44f4b1d9777e22621d20710c0b40b73c33c4f7b4a26a4',
                'processing' => '2027-01-01 271478f3e596542a191bf6a24661331d728042633d219dee85ee626b72a579f3',
                'subprocessors' => '2027-01-01 43362dce20d31754fe066936fa8e700cb342c5cb69a10761afa9a1b67173eb69',
            ],
        ],
        '2027-01-04 12:00:00' => [
            'legal_php' => 'aac1c637e85ff8e45e8f3b5ab6a435afedb1246e22213c0b8f49298d1ff083b7 121862',
            'documents' => [
                'terms' => '2027-01-04 4cb29bbb78e33f1f61dfef444d2a5f51dc3ba5b14f216df4ad401df2ece3eb00',
                'privacy' => '2027-01-04 23baa9e05f3184bd7a912b7dcce67835fc460b6a2b2de87968ba3d0193206720',
                'processing' => '2027-01-04 cda5c53d856d007b4f377e17c3c3e692c6d2be010c595df911a3e195334af56c',
                'subprocessors' => '2027-01-04 d431d2434ab2285aec7e2ae936e648f3a51bc8e11fda52bad9db9e7335b95228',
            ],
        ],
    ];

    #[Test]
    public function the_published_versions_keep_their_text_in_force_and_read_by_date(): void
    {
        $this->production();
        $this->assertPublished(self::PUBLISHED, ['2026-12-31 18:00:00', '2027-01-02 09:00:00', '2027-01-20 10:00:00']);
    }

    #[Test]
    public function the_versions_of_the_declaration_date_are_fixed_before_they_enter_into_force(): void
    {
        $this->production();
        config(['lapis.legal.terms_responsibility_effective_from' => '2027-01-01']);
        $this->assertPublished(self::DECLARATION, ['2026-12-31 18:00:00', '2027-01-02 09:00:00', '2027-01-05 09:00:00', '2027-01-20 10:00:00']);
    }

    /**
     * Cada versão em vigor no seu dia, e lida por data nos instantes `$later` (antes de entrar em vigor e depois de
     * substituída).
     *
     * @param  array<string, array{legal_php: string, documents: array<key-of<LegalVersions::PATHS>, string>}>  $versions
     * @param  list<string>  $later
     */
    private function assertPublished(array $versions, array $later): void
    {
        foreach ($versions as $instant => $published) {
            $this->at($instant);
            $this->assertSame($published['legal_php'], $this->legalPhp(), $instant);

            foreach ($this->inForce() as $key => $document) {
                $this->assertSame($published['documents'][$key], $this->fingerprint($document), "{$key} em vigor a {$instant}");
            }
        }

        foreach ($later as $moment) {
            $this->at($moment);

            foreach ($versions as $published) {
                foreach ($published['documents'] as $key => $fingerprint) {
                    $date = strtok($fingerprint, ' ');
                    $document = LegalVersions::document($key, (string) $date) ?? (LegalDocuments::{$key}()['effective_from'] === $date ? LegalDocuments::{$key}() : null);

                    $this->assertSame($fingerprint, $this->fingerprint($this->stripped($document)), "{$key} {$date} lida a {$moment}");
                }
            }
        }
    }

    #[Test]
    public function a_version_that_starts_in_the_middle_of_a_day_is_read_as_it_was_at_the_end_of_that_day(): void
    {
        // A versão dos Termos de 28/12 nasceu às 10:19:43, no corte dos Membros Fundadores: lida às 00:00 perdia-a.
        $this->production();
        $this->at('2026-12-31 12:00:00');
        $terms = $this->inForce()['terms'];
        $this->assertStringContainsString('Membro Fundador', json_encode($terms['sections'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $this->at('2027-01-02 09:00:00');
        $this->assertSame($terms, $this->stripped(LegalVersions::document('terms', '2026-12-28')));

        // E um corte depois do primeiro dia oferecido: a versão desse dia lê-se antes e depois.
        config(['billing.founder.legacy_until' => '2027-01-02 15:00:00']);
        $this->at('2027-01-02 16:00:00');
        $afternoon = $this->inForce()['terms'];
        $this->assertSame('2027-01-02', $afternoon['effective_from']);

        $this->at('2027-01-02 09:00:00');
        $this->assertSame($afternoon, $this->stripped(LegalVersions::document('terms', '2027-01-02')));
        $this->at('2027-01-20 09:00:00');
        $this->assertSame($afternoon, $this->stripped(LegalVersions::document('terms', '2027-01-02')));
        $this->assertSame(['until' => '2027-01-03'], LegalVersions::document('terms', '2027-01-02')['superseded'] ?? null);
    }

    #[Test]
    public function the_written_dates_are_older_than_the_first_date_offered(): void
    {
        // Subir uma destas datas é rever um texto em vigor no próprio sítio: cada alteração tem a sua data própria
        // (docs/legal.md, «Quando o texto mudar»).
        foreach (['terms_effective_from', 'privacy_effective_from', 'processing_effective_from'] as $key) {
            $this->assertLessThan(LegalVersions::FIRST_DATE, config("lapis.legal.{$key}"), $key);
        }
    }

    #[Test]
    public function raising_a_written_date_hides_the_earlier_versions_instead_of_showing_them_wrong(): void
    {
        $this->at('2027-02-02 09:00:00');
        $this->assertSame(['2026-12-24', '2027-01-01', '2027-01-04'], LegalVersions::dates('privacy'));

        config(['lapis.legal.privacy_effective_from' => '2027-02-01', 'lapis.legal.terms_effective_from' => '2027-02-01']);

        foreach (['privacy', 'subprocessors', 'terms'] as $key) {
            $this->assertSame(['2027-02-01'], LegalVersions::dates($key), $key);
            $this->assertSame([], LegalVersions::links($key, null), $key);
            $this->assertNull(LegalVersions::document($key, '2027-01-01'), $key);
        }

        // O Acordo tem a sua própria data escrita, e continua a ler-se.
        $this->assertSame(['2026-12-24', '2027-01-01', '2027-01-04'], LegalVersions::dates('processing'));
    }

    #[Test]
    public function the_activation_of_the_usage_metrics_only_counts_from_when_it_happened(): void
    {
        UsageCollectionPeriod::query()->insert(['started_at' => '2027-01-02 10:00:00']);
        $this->at('2027-01-05 10:00:00');

        // A ativação a 02/01 cria uma versão da Política nesse dia; a de 01/01 não a descreve.
        $this->assertSame(['2026-12-24', '2027-01-01', '2027-01-02', '2027-01-04'], LegalVersions::dates('privacy'));
        $this->assertStringNotContainsString('métricas de utilização', mb_strtolower($this->text(LegalVersions::document('privacy', '2027-01-01') ?? [])));
    }

    #[Test]
    public function see_also_opens_the_other_documents_in_the_version_of_that_day(): void
    {
        $this->at('2026-12-31 18:00:00');

        $related = array_column(LegalVersions::document('privacy', '2027-01-01')['related'] ?? [], 'href', 'label');
        $this->assertContains('/termos?versao=2027-01-01', $related);
        $this->assertContains('/tratamento-de-dados?versao=2027-01-01', $related);

        // Na versão em vigor, como sempre.
        $this->assertNotContains('/termos?versao=2027-01-01', array_column(LegalDocuments::privacy()['related'], 'href'));
    }

    #[Test]
    public function the_links_mark_the_previous_versions(): void
    {
        $this->at('2027-01-05 10:00:00');

        $this->assertSame(['previous', 'previous', 'current'], array_column(LegalVersions::links('privacy', '2027-01-04'), 'kind'));
        $this->assertSame('/privacidade?versao=2026-12-24', LegalVersions::links('privacy', null)[0]['href']);
    }

    #[Test]
    public function an_array_or_odd_value_shows_the_version_in_force(): void
    {
        $this->at('2026-12-31 18:00:00');
        $current = LegalDocuments::privacy();

        foreach (['/privacidade?versao[]=2027-01-01', '/privacidade?versao=2027-1-1', '/privacidade?versao=2027-01-01T00:00', '/privacidade?versao=proxima2'] as $url) {
            $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('document', $current));
        }
    }

    #[Test]
    public function the_announced_version_is_the_same_page_as_its_date(): void
    {
        $this->at('2026-12-31 18:00:00');

        foreach (self::pages() as [$path, $key]) {
            $dated = LegalVersions::document($key, '2027-01-04');

            if ($key === 'terms') {
                // Os Termos só se anunciam com a declaração; sem ela, `proxima` não faz nada.
                $this->get($path.'?versao=proxima')->assertOk()->assertInertia(fn ($page) => $page->where('document', LegalDocuments::terms()));

                continue;
            }

            $this->get($path.'?versao=proxima')->assertOk()->assertInertia(fn ($page) => $page
                ->where('document', $dated)
                ->where('versions', LegalVersions::links($key, '2027-01-04'))
            );
        }
    }
}
