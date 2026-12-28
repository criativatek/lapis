<?php

namespace Tests\Feature\Legal;

use App\Support\Legal\LegalDocuments;
use App\Support\Legal\PrivacyVersion;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A AVALIAÇÃO DAS TRANSFERÊNCIAS CONCLUÍDA (27/12/2026) entra na Política com a versão geral do ensino superior,
 * já anunciada (`lapis.legal.higher_education_effective_from`). Não cria uma versão nova: antes dessa data a
 * secção, o documento e as versões que uma aceitação regista ficam exatamente como estavam; a pré-visualização
 * `?versao=proxima` e a versão a partir da data mostram o texto novo; as condições específicas do superior, com
 * data e versão próprias, não mudam.
 */
class InternationalTransfersLegalVersionTest extends TestCase
{
    use RefreshDatabase;

    private const HIGHER_EDUCATION_DATE = '2027-01-04';

    private const HEADING = 'Transferências internacionais';

    /** O texto em vigor até à versão do ensino superior, palavra por palavra, com os dois prestadores de IA. */
    private const CURRENT_BODY = [
        'A aplicação, a base de dados, os ficheiros e as cópias de segurança residem num único servidor, alojado por uma sociedade constituída na Alemanha.',
        'O tráfego passa pela rede da Cloudflare, uma sociedade constituída nos Estados Unidos da América, que opera pontos de presença em vários países. Não podemos, nesta data, afirmar que todo o tratamento por essa via ocorre exclusivamente no Espaço Económico Europeu.',
        'A parte técnica de um reporte de problema exportado pela nossa equipa reside no GitHub, uma sociedade constituída nos Estados Unidos da América. Não podemos afirmar que esse tratamento ocorre exclusivamente no Espaço Económico Europeu.',
        'Os pedidos de inteligência artificial são tratados por prestadores externos, identificados na lista de subcontratantes, cujas condições permitem o tratamento fora do Espaço Económico Europeu. Um pedido pode ser processado em qualquer região onde o prestador que o trata opere e, conforme o prestador, os dados que este conserva podem ficar armazenados nos Estados Unidos da América, sem opção de tratamento exclusivamente na União Europeia. Não afirmamos, por isso, que esse tratamento ocorre exclusivamente no Espaço Económico Europeu. As transferências que daí resultem regem-se pelas disposições sobre transferências de dados do acordo de tratamento de dados celebrado com cada prestador.',
        'A avaliação formal destas transferências, e a identificação dos mecanismos jurídicos que as enquadram, está em curso e será refletida nesta página. Enquanto não estiver concluída, preferimos dizê-lo a afirmar uma localização que não podemos comprovar.',
    ];

    /** O texto aprovado (TEXTOS-FINAIS-AJUSTADOS §5), com a frase da IA no singular: a Google já saiu da lista. */
    private const NEW_BODY = [
        'A aplicação, a base de dados, os ficheiros e as cópias de segurança residem num único servidor, alojado por uma sociedade constituída na Alemanha.',
        'O tráfego passa pela rede da Cloudflare, uma sociedade constituída nos Estados Unidos da América, que opera pontos de presença em vários países, pelo que esse tratamento pode ocorrer fora do Espaço Económico Europeu. A Cloudflare está certificada no quadro de privacidade de dados UE-EUA (Data Privacy Framework), que a Comissão Europeia reconheceu como garantindo um nível de proteção adequado.',
        'A parte técnica de um reporte de problema exportado pela nossa equipa reside no GitHub, uma sociedade constituída nos Estados Unidos da América, certificada no mesmo quadro.',
        'Os pedidos de inteligência artificial são tratados por um prestador externo cujas condições lhe permitem tratar os dados em qualquer país onde mantenha instalações, pelo que não podemos afirmar que esse tratamento ocorre exclusivamente no Espaço Económico Europeu. As transferências que daí resultem regem-se pelas disposições sobre transferências de dados do acordo de tratamento de dados celebrado com esse prestador, que está identificado na lista de subcontratantes.',
        'No caso da inteligência artificial, o mecanismo são as cláusulas contratuais-tipo do acordo de tratamento de dados da Anthropic, completadas pela nossa avaliação do impacto da transferência: os dados enviados são pseudonimizados (os nomes que a aplicação reconhece são substituídos e os números identificativos e os contactos que deteta são retirados, o que reduz mas não elimina a possibilidade de identificação), os dados que a Anthropic conserva ficam armazenados nos Estados Unidos da América, e aplicam-se as garantias que os Estados Unidos da América adotaram para o acesso das suas autoridades a dados vindos da União Europeia. Revemos esta avaliação pelo menos uma vez por ano e sempre que as condições do prestador mudem.',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // 28/12/2026: o primeiro dia do anúncio de 7 dias de uma versão a 04/01/2027.
        $this->travelTo(CarbonImmutable::parse('2026-12-28 10:00:00', (string) config('app.timezone')));
        config([
            'lapis.legal.ai_provider_effective_from' => '2026-12-07',
            'lapis.legal.ai_second_provider_effective_from' => '2026-12-16',
            'lapis.legal.higher_education_effective_from' => null,
            'lapis.legal.higher_education_conditions_published_on' => null,
            // Uma data de ambiente anterior a 04/01 mudaria a versão anunciada: fica isolada.
            'lapis.legal.lesson_service_effective_from' => null,
        ]);
    }

    /** @param  array{sections: list<array{heading: string, body: list<string>}>}  $document
     * @return list<string>
     */
    private function transfers(array $document): array
    {
        $section = collect($document['sections'])->firstWhere('heading', self::HEADING);
        $this->assertNotNull($section, 'A Política perdeu a secção das transferências.');

        return $section['body'];
    }

    #[Test]
    public function before_the_higher_education_date_the_policy_and_its_version_stay_exactly_as_they_were(): void
    {
        $withoutDate = LegalDocuments::privacy();
        $versionsWithoutDate = LegalDocuments::documentVersions();
        $this->assertSame(self::CURRENT_BODY, $this->transfers($withoutDate));

        config(['lapis.legal.higher_education_effective_from' => self::HIGHER_EDUCATION_DATE]);
        $this->assertTrue(PrivacyVersion::announcesHigherEducation());
        $this->assertFalse(PrivacyVersion::describesHigherEducation());
        $this->assertSame(7, PrivacyVersion::ADVANCE_NOTICE_DAYS);

        $announced = LegalDocuments::privacy();
        $this->assertSame(self::CURRENT_BODY, $this->transfers($announced));
        // Byte a byte: o documento em vigor só ganha a ligação para a versão anunciada.
        $this->assertSame(
            json_encode($withoutDate['sections'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            json_encode($announced['sections'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        );
        $this->assertSame($withoutDate['effective_from'], $announced['effective_from']);
        $this->assertNotSame(self::HIGHER_EDUCATION_DATE, $announced['effective_from']);
        $this->assertSame(self::HIGHER_EDUCATION_DATE, $announced['upcoming']['effective_from']);
        // O que uma aceitação regista não muda durante o anúncio.
        $this->assertSame($versionsWithoutDate, LegalDocuments::documentVersions());

        $this->get('/privacidade')->assertOk()->assertInertia(fn ($page) => $page
            ->where('document.preview', false)
            ->where('document.effective_from', $withoutDate['effective_from'])
            ->where('document.sections', fn ($sections) => $this->transfers(['sections' => collect($sections)->toArray()]) === self::CURRENT_BODY));
    }

    #[Test]
    public function the_announced_preview_and_the_version_from_the_date_show_the_new_text(): void
    {
        config(['lapis.legal.higher_education_effective_from' => self::HIGHER_EDUCATION_DATE]);

        $preview = LegalDocuments::privacy(upcoming: true);
        $this->assertTrue($preview['preview']);
        $this->assertSame(self::HIGHER_EDUCATION_DATE, $preview['effective_from']);
        $this->assertSame(self::NEW_BODY, $this->transfers($preview));
        // A pré-visualização não fica presa ao pedido seguinte.
        $this->assertSame(self::CURRENT_BODY, $this->transfers(LegalDocuments::privacy()));

        $this->get('/privacidade?versao=proxima')->assertOk()->assertInertia(fn ($page) => $page
            ->where('document.preview', true)
            ->where('document.effective_from', self::HIGHER_EDUCATION_DATE)
            ->where('document.sections', fn ($sections) => $this->transfers(['sections' => collect($sections)->toArray()]) === self::NEW_BODY));

        $this->travelTo(CarbonImmutable::parse(self::HIGHER_EDUCATION_DATE.' 00:00:01', (string) config('app.timezone')));
        $this->assertTrue(PrivacyVersion::describesHigherEducation());

        $inForce = LegalDocuments::privacy();
        $this->assertSame(self::NEW_BODY, $this->transfers($inForce));
        $this->assertSame(self::HIGHER_EDUCATION_DATE, $inForce['effective_from']);
        $this->assertSame(self::HIGHER_EDUCATION_DATE, LegalDocuments::documentVersions()['privacy_version']);
    }

    #[Test]
    public function the_new_text_relies_on_standard_contractual_clauses_and_never_puts_anthropic_in_the_dpf(): void
    {
        config(['lapis.legal.higher_education_effective_from' => self::HIGHER_EDUCATION_DATE]);
        $body = $this->transfers(LegalDocuments::privacy(upcoming: true));
        $text = implode(' ', $body);

        $this->assertStringContainsString('cláusulas contratuais-tipo', $text);
        $this->assertStringNotContainsString('em curso', $text);
        $this->assertStringNotContainsString('Não podemos, nesta data', $text);

        foreach ($body as $paragraph) {
            if (str_contains($paragraph, 'Anthropic')) {
                $this->assertStringNotContainsString('Data Privacy Framework', $paragraph);
                $this->assertStringNotContainsString('certificad', $paragraph);
                $this->assertStringNotContainsString('mesmo quadro', $paragraph);
            }
            if (str_contains($paragraph, 'Data Privacy Framework') || str_contains($paragraph, 'mesmo quadro')) {
                $this->assertStringNotContainsString('Anthropic', $paragraph);
                $this->assertStringNotContainsString('inteligência artificial', $paragraph);
            }
        }
    }

    #[Test]
    public function without_an_ai_provider_the_new_version_names_no_ai_mechanism(): void
    {
        config([
            'lapis.legal.ai_provider_effective_from' => null,
            'lapis.legal.ai_second_provider_effective_from' => null,
            'lapis.legal.higher_education_effective_from' => self::HIGHER_EDUCATION_DATE,
        ]);
        $text = implode(' ', $this->transfers(LegalDocuments::privacy(upcoming: true)));

        $this->assertStringContainsString('Data Privacy Framework', $text);
        $this->assertStringNotContainsString('Anthropic', $text);
        $this->assertStringNotContainsString('inteligência artificial', $text);
        $this->assertStringNotContainsString('em curso', $text);
    }

    #[Test]
    public function the_higher_education_conditions_keep_their_own_date_text_and_pinned_version(): void
    {
        config([
            'lapis.legal.higher_education_conditions_published_on' => '2026-12-28',
            'lapis.legal.controller_name' => 'Entidade Fictícia',
            'retention.personal_account_closure_days' => 30,
        ]);
        $alone = LegalDocuments::higherEducationConditions();

        config(['lapis.legal.higher_education_effective_from' => self::HIGHER_EDUCATION_DATE]);
        $this->assertSame($alone, LegalDocuments::higherEducationConditions());

        $this->travelTo(CarbonImmutable::parse(self::HIGHER_EDUCATION_DATE.' 00:00:01', (string) config('app.timezone')));
        $inForce = LegalDocuments::higherEducationConditions();
        $this->assertSame($alone, $inForce);
        $this->assertSame('2026-12-28', $inForce['effective_from']);
        $this->assertStringNotContainsString('Data Privacy Framework', json_encode($inForce, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        // O mesmo par versão ↔ texto que HigherEducationLegalVersionTest prende.
        $pinned = ['superior-experimental-dados-reais-2026-12-28' => '784d2a775799ad0dadf22ca77d2afa25cb463fac0015de23728e681bbebd428b'];
        $this->assertSame(
            $pinned[config('higher_education_conditions.real_data.version')] ?? null,
            hash('sha256', (string) json_encode([$inForce['title'], $inForce['intro'], $inForce['sections']], JSON_UNESCAPED_UNICODE)),
        );
    }
}
