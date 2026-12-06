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
    public function a_common_name_is_matched_whole_word_and_with_its_capital(): void
    {
        $text = $this->guard()->forOneWayRequest('A rosa e a anabela; Anabelas; o saber.', Pseudonyms::none());

        $this->assertSame('A rosa e a anabela; Anabelas; o saber.', $text);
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
            'Apoio psicopedagógico e tutoria foram aplicados.',
            'Perturbou a aula e deu o seu juízo de valor.',
            'A tutelar de turma e o acolhedor espaço da sala.',
        ] as $sentence) {
            $this->assertNull($guard->firstSensitiveTerm($sentence), $sentence);
        }
    }
}
