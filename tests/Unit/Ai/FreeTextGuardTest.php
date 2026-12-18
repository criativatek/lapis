<?php

namespace Tests\Unit\Ai;

use App\Support\Privacy\FreeTextGuard;
use App\Support\Privacy\Pseudonyms;
use App\Support\Privacy\SensitiveFreeTextRefused;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The central protection of text a teacher wrote by hand.
 */
class FreeTextGuardTest extends TestCase
{
    private function guard(): FreeTextGuard
    {
        return new FreeTextGuard;
    }

    #[Test]
    public function a_one_way_request_pseudonymises_the_roster_and_removes_other_common_names(): void
    {
        $text = $this->guard()->forOneWayRequest(
            'Ana Sá falou com a Beatriz e com o Tiago; a Ana também.',
            Pseudonyms::of(['Ana Sá']),
        );

        // The full name is a pseudonym; the bare «Ana» is removed, not attributed.
        $this->assertSame('Aluno A falou com a [nome removido] e com o [nome removido]; a [nome removido] também.', $text);
    }

    #[Test]
    public function a_common_name_is_matched_whole_word_and_not_inside_another_word(): void
    {
        $text = $this->guard()->forOneWayRequest('A rosa e a explicação clara; Anabelas; o saber; tome nota.', Pseudonyms::none());

        // «rosa», «clara» and «tome» are ordinary words that look like names.
        $this->assertSame('A rosa e a explicação clara; Anabelas; o saber; tome nota.', $text);
    }

    #[Test]
    public function a_name_written_in_lower_case_is_still_a_name(): void
    {
        $text = $this->guard()->forOneWayRequest('Hoje a ana falou com o rui e a inês sobre a leitura.', Pseudonyms::none());

        $this->assertSame('Hoje a [nome removido] falou com o [nome removido] e a [nome removido] sobre a leitura.', $text);
    }

    #[Test]
    public function a_surname_alone_is_a_name(): void
    {
        $text = $this->guard()->forOneWayRequest('Falei com o Almeida e com a professora Teixeira sobre o Ferreira.', Pseudonyms::none());

        $this->assertSame('Falei com o [nome removido] e com a professora [nome removido] sobre o [nome removido].', $text);
        $this->assertContains('Almeida', $this->guard()->forRewrite('Falei com o Almeida.'));
    }

    #[Test]
    public function an_unknown_capitalised_word_in_the_middle_of_a_sentence_is_taken_out_where_nothing_comes_back(): void
    {
        $text = $this->guard()->forOneWayRequest('Como exporto a Pauta de Matemática em Março? O Brandão pediu. PDF e Excel também.', Pseudonyms::none());

        // School and product vocabulary, acronyms and sentence openers stay; a stranger goes.
        $this->assertSame('Como exporto a Pauta de Matemática em Março? O [nome removido] pediu. PDF e Excel também.', $text);
    }

    #[Test]
    public function a_label_is_cleaned_without_taking_out_its_capitals_and_is_dropped_when_it_names_a_special_category(): void
    {
        $guard = $this->guard();

        $this->assertSame('Comunicação Oral', $guard->cleanLabel('Comunicação Oral', Pseudonyms::none()));
        $this->assertSame('Leitura da [nome removido]', $guard->cleanLabel('Leitura da Carla', Pseudonyms::none()));
        $this->assertNull($guard->cleanLabel('Dificuldades por dislexia', Pseudonyms::none()));
        $this->assertNull($guard->cleanLabel('Apoio psicopedagógico', Pseudonyms::none()));
    }

    #[Test]
    public function capitalised_words_inside_a_sentence_are_carried_for_a_rewrite_but_not_sentence_openers(): void
    {
        $nouns = $this->guard()->forRewrite("Hoje houve uma discussão com o Rodrigues e com a Sra. Teixeira. Depois a turma saiu.\nMais tarde falámos.");

        $this->assertContains('Rodrigues', $nouns);
        $this->assertContains('Teixeira', $nouns);
        $this->assertNotContains('Hoje', $nouns);
        $this->assertNotContains('Depois', $nouns);
        $this->assertNotContains('Mais', $nouns);
        $this->assertNotContains('Aluno', $nouns);
    }

    #[Test]
    public function a_pseudonym_is_never_mistaken_for_a_name_to_carry(): void
    {
        $this->assertSame([], $this->guard()->forRewrite('O Aluno A empurrou o Aluno B.'));
    }

    #[Test]
    public function common_given_names_are_carried_even_at_the_start_of_a_sentence(): void
    {
        $this->assertContains('Beatriz', $this->guard()->forRewrite('Beatriz chegou atrasada.'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function sensitiveSentences(): array
    {
        return [
            'diagnosis' => ['O aluno foi diagnosticado com PHDA.'],
            'medication' => ['Toma medicação desde o ano passado.'],
            'psychologist' => ['Está a ser seguida por uma psicóloga.'],
            'autism' => ['Tem autismo.'],
            'dyslexia' => ['Dislexia confirmada.'],
            'cpcj' => ['Foi sinalizado à CPCJ.'],
            'court' => ['Há um processo no tribunal.'],
            'bereavement' => ['Faleceu o avô.'],
            'divorce' => ['Os pais estão em processo de divórcio.'],
            'religion' => ['Por motivos religiosos não participa.'],
            'ethnicity' => ['Pertence à etnia cigana.'],
            'orientation' => ['Falou da sua orientação sexual.'],
            'accents folded' => ['DEPRESSÃO diagnosticada'],
            'domestic violence' => ['Situação de violência doméstica.'],
            'pregnancy' => ['Está grávida.'],
            'special education' => ['Aluno com educação especial.'],
            'special teaching' => ['Está no ensino especial.'],
            'educational needs' => ['Tem necessidades educativas.'],
            'specific needs' => ['Tem necessidades específicas.'],
            'special needs' => ['Tem necessidades especiais.'],
            'death' => ['O pai morreu em março.'],
            'death noun' => ['Houve uma morte na família.'],
            'cancer' => ['Tem cancro.'],
            'cancer stem' => ['Doença: cancros raros.'],
            'orphan' => ['É órfão de mãe.'],
            'orphan feminine' => ['Ficou órfã.'],
            'withheld designation' => ['Apoio psicopedagógico e tutoria foram aplicados.'],
            'withheld designation in lower case' => ['teve tempo suplementar na prova'],
            'additional measure' => ['Está abrangido por medidas adicionais.'],
            'curricular adaptation' => ['Tem adaptações curriculares significativas.'],
            'described without a diagnosis word' => ['Sofre de problemas emocionais há anos.'],
            'followed by someone' => ['A aluna está a ser seguida desde Janeiro.'],
            'flagged' => ['O aluno foi sinalizado pela escola anterior.'],
            'family situation' => ['O pai está preso e a mãe passa fome.'],
            'living with a relative' => ['Vive com a avó desde setembro.'],
            'hearing' => ['Usa aparelho auditivo na sala.'],
            'wheelchair' => ['Desloca-se em cadeira de rodas.'],
        ];
    }

    #[Test]
    #[DataProvider('sensitiveSentences')]
    public function special_category_wording_is_refused(string $sentence): void
    {
        $this->expectException(SensitiveFreeTextRefused::class);

        $this->guard()->forOneWayRequest($sentence, Pseudonyms::none());
    }

    #[Test]
    public function the_refusal_names_the_term_for_the_screen_but_never_for_the_log(): void
    {
        try {
            $this->guard()->assertNothingSensitive('O aluno foi diagnosticado com PHDA.');
            $this->fail('Expected a refusal.');
        } catch (SensitiveFreeTextRefused $exception) {
            $this->assertStringNotContainsString('diagnosticado', $exception->getMessage());
            $this->assertStringNotContainsString('PHDA', $exception->getMessage());
            $this->assertStringContainsString('«diagnosticado»', $exception->publicMessage());
            $this->assertStringContainsString('Essa informação não é enviada à IA', $exception->publicMessage());
        }
    }

    #[Test]
    public function ordinary_school_vocabulary_is_not_refused(): void
    {
        $guard = $this->guard();

        foreach ([
            'A turma tem pouca participação e a gravidade do caso é média.',
            'Houve uma agressão verbal e um caso de bullying no recreio.',
            'Utiliza um vocabulário pobre e o absoluto valor do resultado.',
            'O álcool etílico foi usado na aula de Química.',
            'Apoio individualizado e tutoria foram aplicados; a cadeia alimentar foi revista.',
            'O seguimento da aula foi bom e o abandono do tema foi decidido pelo grupo.',
            'Perturbou a aula e deu o seu juízo de valor.',
            'A tutelar de turma e o acolhedor espaço da sala.',
        ] as $sentence) {
            $this->assertNull($guard->firstSensitiveTerm($sentence), $sentence);
        }
    }

    #[Test]
    public function a_conceptual_reference_to_support_or_inclusive_education_is_not_refused(): void
    {
        $guard = $this->guard();

        foreach ([
            'Foram adotadas medidas de suporte à aprendizagem.',
            'A escola promove a educação inclusiva e a diferenciação pedagógica.',
            'Os apoios de suporte à aprendizagem e à inclusão estão previstos para toda a turma.',
            'As medidas de suporte à aprendizagem são universais e dirigidas a todos os alunos.',
        ] as $sentence) {
            $this->assertNull($guard->firstSensitiveTerm($sentence), $sentence);
        }
    }

    #[Test]
    public function the_same_concept_tied_to_a_student_s_specific_measure_is_still_refused(): void
    {
        $guard = $this->guard();

        foreach ([
            'O aluno tem medidas seletivas e medidas adicionais de suporte à aprendizagem.',
            'Beneficia de adaptação curricular significativa e de apoio psicopedagógico.',
            'Tem programa educativo individual e relatório técnico-pedagógico.',
            'Tem dislexia e usufrui de medidas de suporte à aprendizagem.',
        ] as $sentence) {
            $this->assertNotNull($guard->firstSensitiveTerm($sentence), $sentence);
        }
    }
}
