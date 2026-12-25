<?php

namespace Tests\Unit\Assessment;

use App\Services\Assessment\Progress\StudentProgressNarrative;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A1 (D-6, DEC-RESP-20261225-L): a frase do Acompanhamento do Aluno diz «faltou» ao lado do 0 % da regra
 * das faltas, e não diz «sem resultados» de quem faltou sem as faltas contarem. O número fica o mesmo.
 */
class StudentProgressNarrativeAbsenceTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $headline
     * @return array<string, mixed>
     */
    private function progress(array $headline, string $kind = 'period'): array
    {
        return [
            'reading' => ['kind' => $kind, 'label' => $kind === 'accumulated' ? 'Média Ponderada Acumulada' : 'Média Ponderada'],
            'headline' => $headline + ['value' => null, 'coverage' => 'none'],
            'domains' => ['highlights' => []],
            'sinceLast' => null,
        ];
    }

    #[Test]
    public function the_zero_of_the_absence_rule_is_said_beside_the_absence(): void
    {
        $text = (string) app(StudentProgressNarrative::class)->for($this->progress(['value' => '0.000000', 'full_absence' => 'absent', 'coverage' => 'complete']));

        $this->assertStringContainsString('O aluno apresenta atualmente uma Média Ponderada de 0', $text);
        $this->assertStringContainsString('O aluno faltou aos elementos de avaliação considerados; este resultado decorre da regra de avaliação aplicada às faltas', $text);
    }

    #[Test]
    public function an_absence_without_a_counted_zero_is_not_a_lack_of_results(): void
    {
        $text = (string) app(StudentProgressNarrative::class)->for($this->progress(['full_absence' => 'absent_justified']));

        $this->assertSame('O aluno faltou aos elementos de avaliação considerados no período analisado, pelo que não há classificação.', $text);
    }

    #[Test]
    public function without_an_absence_the_sentences_stay_as_they_were(): void
    {
        $narrative = app(StudentProgressNarrative::class);

        $this->assertSame('Não existem resultados apurados para este aluno no período analisado.', $narrative->for($this->progress([])));
        $this->assertStringNotContainsString('faltou', (string) $narrative->for($this->progress(['value' => '62.500000', 'coverage' => 'complete'])));
    }

    /**
     * O mesmo caso que a #478 corrigiu no relatório individual: o aviso de cobertura é o do período, e
     * sem valor no período (faltou a tudo, faltas excluídas) não há «este resultado» parcial.
     */
    #[Test]
    public function the_partial_coverage_reservation_needs_a_value_in_the_period(): void
    {
        $narrative = app(StudentProgressNarrative::class);
        $reservation = 'Este resultado assenta em parte dos instrumentos previstos';

        $periodEmpty = $this->progress(['value' => '71.000000', 'supplementary_value' => null, 'coverage' => 'partial'], 'accumulated');
        $periodPartial = $this->progress(['value' => '71.000000', 'supplementary_value' => '64.000000', 'coverage' => 'partial'], 'accumulated');

        $this->assertStringNotContainsString($reservation, (string) $narrative->for($periodEmpty));
        $this->assertStringContainsString($reservation, (string) $narrative->for($periodPartial));
        $this->assertStringContainsString($reservation, (string) $narrative->for($this->progress(['value' => '55.000000', 'coverage' => 'partial'])));
    }

    /** Validação B, N5: a frase corta o resultado como os cartões e a tabela (PercentageDisplay), não arredonda. */
    #[Test]
    public function the_sentence_cuts_the_result_like_the_cards_beside_it(): void
    {
        $text = (string) app(StudentProgressNarrative::class)->for($this->progress(['value' => '70.666667', 'coverage' => 'complete']));

        $this->assertStringContainsString('Média Ponderada de 70,6%', $text);
        $this->assertStringNotContainsString('70,7', $text);
    }
}
