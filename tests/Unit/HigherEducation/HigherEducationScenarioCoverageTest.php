<?php

namespace Tests\Unit\HigherEducation;

use App\Domain\HigherEducation\ComponentInput;
use App\Domain\HigherEducation\ExamAttemptInput;
use App\Domain\HigherEducation\HigherEducationCalculator;
use App\Domain\HigherEducation\RegimeInput;
use App\Domain\HigherEducation\ScoreInput;
use App\Domain\HigherEducation\StudentInput;
use App\Domain\HigherEducation\StudentResult;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Cenários de aceitação (T01–T30) reproduzidos com dados fictícios («UC A»,
 * «Elemento PE1»). Cada teste pertence a um ou mais grupos, e só o grupo diz o
 * que o teste vale:
 *
 * - `superior-aceitacao`: o resultado esperado vem das regras gerais do regime
 *   (limiar, mínimos, ausência, melhoria, exame) e o motor coincide com ele.
 * - `superior-regressao`: protege a aritmética do motor (média ponderada
 *   exata, fronteiras do limiar, arredondamento final único).
 * - `superior-caracterizacao`: fixa o comportamento ATUAL onde ele diverge do
 *   esperado ou onde a regra ainda não foi validada; o comentário diz o
 *   esperado. NÃO é uma validação pedagógica: muda quando a decisão for tomada.
 * - `superior-decisao-humana`: o resultado depende de uma decisão do
 *   responsável do produto ou do docente que ainda não existe.
 *
 * As regras de duas unidades curriculares concretas não se generalizam às
 * restantes. Os cenários que o motor não suporta, ou que são de infraestrutura
 * (contextos, permissões, identidade, restauro), não têm teste aqui.
 */
class HigherEducationScenarioCoverageTest extends TestCase
{
    #[Test]
    #[Group('superior-aceitacao')]
    public function t01_scores_on_different_scales_are_normalized_before_the_fifty_fifty_average(): void
    {
        $result = $this->twoTests('8.00', '75.00', secondMax: '100.00');

        $this->assertSame('8.00', $result->components[0]['normalized']);
        $this->assertSame('15.00', $result->components[1]['normalized']);
        $this->assertSame('11.50', $result->average);
        $this->assertSame(12, $result->periodicFinal);
    }

    #[Test]
    #[Group('superior-aceitacao')]
    public function t02_a_score_just_below_the_minimum_is_not_rounded_up_and_goes_to_exam(): void
    {
        $result = $this->twoTests('7.99', '16.00');

        $this->assertFalse($result->components[0]['meets_minimum']);
        $this->assertSame('11.995', $result->average);
        $this->assertSame('11.995', $result->adjusted);
        $this->assertSame('exam_required', $result->periodicState);
        $this->assertSame(['component_minimum'], $result->reasons);
        $this->assertNull($result->periodicFinal);
    }

    #[Test]
    #[Group('superior-aceitacao')]
    public function t03_a_score_still_to_be_entered_keeps_the_unit_open_and_is_not_an_absence(): void
    {
        $result = $this->twoTests('16.00', null);

        $this->assertSame('open', $result->periodicState);
        $this->assertSame([], $result->reasons);
        $this->assertNull($result->average);
        $this->assertNull($result->periodicFinal);
        $this->assertNull($result->simulatedFinal);
    }

    #[Test]
    #[Group('superior-aceitacao')]
    public function t04_an_effective_absence_goes_to_exam_and_the_other_score_is_not_a_result(): void
    {
        $result = $this->twoTests('16.00', null, secondStatus: 'absent');

        $this->assertSame('exam_required', $result->periodicState);
        $this->assertSame(['absent'], $result->reasons);
        $this->assertNull($result->average);
        $this->assertNull($result->periodicFinal);
        $this->assertNull($result->simulatedFinal);
    }

    #[Test]
    #[Group('superior-aceitacao')]
    public function t05_the_exact_global_threshold_approves_with_half_up_rounding(): void
    {
        $result = $this->twoTests('8.00', '11.00');

        $this->assertSame('9.50', $result->average);
        $this->assertSame('approved', $result->periodicState);
        $this->assertSame(10, $result->periodicFinal);
    }

    #[Test]
    #[Group('superior-caracterizacao')]
    public function t06_an_average_below_the_threshold_without_improvement_is_not_approved_and_is_preserved(): void
    {
        $result = $this->twoTests('8.00', '10.80');

        $this->assertSame('9.40', $result->average);
        $this->assertSame('9.40', $result->adjusted);
        // O dossiê pede apenas «não aprovado pela periódica»; o motor deixa-o em aberto (à espera de melhoria).
        $this->assertSame('open_below_global', $result->periodicState);
        $this->assertNull($result->periodicFinal);
        $this->assertNull($result->simulatedFinal);
    }

    #[Test]
    #[Group('superior-aceitacao')]
    public function t07_the_improvement_lifts_an_eligible_average_to_the_threshold(): void
    {
        $result = $this->twoTests('8.00', '8.00', improvement: '1.50');

        $this->assertSame('8.00', $result->average);
        $this->assertSame('9.50', $result->adjusted);
        $this->assertSame('approved', $result->periodicState);
        $this->assertSame(10, $result->periodicFinal);
    }

    #[Test]
    #[Group('superior-aceitacao')]
    public function t08_the_improvement_does_not_cure_a_failed_component_minimum(): void
    {
        $result = $this->twoTests('7.90', '18.00', improvement: '1.50');

        $this->assertSame('exam_required', $result->periodicState);
        $this->assertSame(['component_minimum'], $result->reasons);
        $this->assertSame('12.95', $result->average);
        $this->assertSame('12.95', $result->adjusted);
        $this->assertNull($result->periodicFinal);
    }

    #[Test]
    #[Group('superior-caracterizacao')]
    public function t09_the_improvement_is_capped_at_twenty_and_the_average_is_preserved(): void
    {
        $result = $this->twoTests('18.00', '20.00', improvement: '1.50');

        $this->assertSame('19.00', $result->average);
        $this->assertSame('20.00', $result->adjusted);
        $this->assertSame(20, $result->periodicFinal);
        // Divergência de apresentação: o motor não devolve o acréscimo efetivo (1,00) separado do solicitado (1,50);
        // o dossiê pede ambos. O pedido (1,50) guarda-se noutra tabela; o efetivo só se deduz de adjusted − average.
    }

    #[Test]
    #[Group('superior-aceitacao')]
    public function t10_a_portfolio_substituted_answer_is_inside_the_score_and_counted_once(): void
    {
        // Elemento PE1: 4,5 de carteira + 11 nas restantes perguntas = 15,5, lançado já como classificação da prova.
        $result = $this->twoTests('15.50', '12.00');

        $this->assertSame('15.50', $result->components[0]['score']);
        $this->assertSame('13.75', $result->average);
        $this->assertSame(14, $result->periodicFinal);
    }

    #[Test]
    #[Group('superior-aceitacao')]
    public function t11_an_exam_result_replaces_the_periodic_outcome_and_is_never_averaged(): void
    {
        $result = $this->twoTests('7.00', '11.00', exams: [new ExamAttemptInput('e1', 'normal', '12.00', 'recorded')]);

        $this->assertSame('exam_required', $result->periodicState);
        $this->assertSame('9.00', $result->average);
        $this->assertSame('approved', $result->examState);
        $this->assertSame(12, $result->simulatedFinal);
    }

    #[Test]
    #[Group('superior-caracterizacao')]
    #[Group('superior-decisao-humana')]
    public function t12_exam_attempts_are_kept_apart_and_differing_results_wait_for_the_teacher(): void
    {
        $attempts = [
            new ExamAttemptInput('e1', 'normal', '10.00', 'recorded'),
            new ExamAttemptInput('e2', 'appeal', '12.00', 'recorded'),
            new ExamAttemptInput('e3', 'special', '14.00', 'recorded'),
        ];
        $result = $this->twoTests('7.00', '11.00', exams: $attempts);

        $this->assertCount(3, $result->examAttempts);
        $this->assertSame(['normal', 'appeal', 'special'], array_column($result->examAttempts, 'season'));
        $this->assertSame('teacher_decision', $result->examState);
        $this->assertNull($result->simulatedFinal);
        // Lacuna: a decisão do docente (qual das tentativas vale) não tem onde ficar registada no motor.
    }

    #[Test]
    #[Group('superior-aceitacao')]
    public function t12_an_attempt_below_the_exam_minimum_never_counts_and_equal_rounded_results_collapse(): void
    {
        $failedThenPassed = $this->twoTests('7.00', '11.00', exams: [
            new ExamAttemptInput('e1', 'normal', '9.40', 'recorded'),
            new ExamAttemptInput('e2', 'appeal', '11.00', 'recorded'),
        ]);
        $this->assertNull($failedThenPassed->examAttempts[0]['rounded']);
        $this->assertSame('approved', $failedThenPassed->examState);
        $this->assertSame(11, $failedThenPassed->simulatedFinal);

        $sameRounded = $this->twoTests('7.00', '11.00', exams: [
            new ExamAttemptInput('e1', 'normal', '11.00', 'recorded'),
            new ExamAttemptInput('e2', 'appeal', '11.40', 'recorded'),
        ]);
        $this->assertSame('approved', $sameRounded->examState);
        $this->assertSame(11, $sameRounded->simulatedFinal);
    }

    #[Test]
    #[Group('superior-regressao')]
    public function t13_a_second_period_regime_with_set_minimums_gives_the_expected_final_and_average(): void
    {
        // UC A, 2.ª época: Elemento G (4/6, peso 30, mínimo 3/6) e Elemento T (9/14, peso 70, mínimo 7/14).
        $regime = new RegimeInput('9.50', '9.50', '20.00', [
            new ComponentInput('g', 'Elemento G', '30.00', '3.00', '6.00', '6.00'),
            new ComponentInput('t', 'Elemento T', '70.00', '7.00', '14.00', '14.00'),
        ]);
        $result = $this->calculate($regime, ['g' => '4.00', 't' => '9.00']);

        $this->assertTrue($result->components[0]['meets_minimum']);
        $this->assertTrue($result->components[1]['meets_minimum']);
        $this->assertSame('approved', $result->periodicState);
        $this->assertSame(13, $result->periodicFinal);
        // 0,3 × 4/6 × 20 + 0,7 × 9/14 × 20 = 4 + 9 = 13 exatos: a média já não sai truncada (12,999).
        $this->assertSame('13.00', $result->average);
        // Fora do motor: conservar o Elemento G entre épocas e não somar em duplicado os testes iniciais.
    }

    #[Test]
    #[Group('superior-caracterizacao')]
    #[Group('superior-decisao-humana')]
    public function t15_a_project_and_discussion_regime_without_exam_is_calculated_from_its_own_components(): void
    {
        $regime = new RegimeInput('9.50', '9.50', '20.00', [
            new ComponentInput('p', 'Elemento Projeto', '60.00', '7.50', '20.00', '20.00'),
            new ComponentInput('d', 'Elemento Discussão', '40.00', '7.50', '20.00', '20.00'),
        ]);

        $approved = $this->calculate($regime, ['p' => '10.00', 'd' => '9.00']);
        $this->assertSame('9.60', $approved->average);
        $this->assertSame('approved', $approved->periodicState);
        $this->assertSame(10, $approved->periodicFinal);

        $belowMinimum = $this->calculate($regime, ['p' => '7.40', 'd' => '16.00']);
        // Divergência de rótulo: o dossiê não prevê exame nesta UC; o motor devolve «exam_required» por mínimo.
        $this->assertSame('exam_required', $belowMinimum->periodicState);
        $this->assertSame(['component_minimum'], $belowMinimum->reasons);
        $this->assertNull($belowMinimum->periodicFinal);
        // Fora do motor: trocar de pesos/componentes por época dentro da mesma UC.
    }

    #[Test]
    #[Group('superior-caracterizacao')]
    #[Group('superior-decisao-humana')]
    public function t22_an_average_in_the_band_needing_a_complementary_test_is_never_given_a_grade(): void
    {
        $result = $this->twoTests('9.00', '9.00');

        // O dossiê pede estado pendente/decisão manual; o motor não atribui nota, mas não tem estado «prova complementar».
        $this->assertSame('9.00', $result->average);
        $this->assertSame('open_below_global', $result->periodicState);
        $this->assertNull($result->periodicFinal);
        $this->assertNull($result->simulatedFinal);
    }

    #[Test]
    #[Group('superior-caracterizacao')]
    public function t30_resubmitting_the_same_improvement_gives_one_increase_and_the_same_result(): void
    {
        $first = $this->twoTests('8.00', '8.00', improvement: '1.50');
        $second = $this->twoTests('8.00', '8.00', improvement: '1.50');

        $this->assertSame('9.50', $first->adjusted);
        $this->assertSame($first->adjusted, $second->adjusted);
        $this->assertSame($first->periodicFinal, $second->periodicFinal);
        $this->assertSame(10, $second->periodicFinal);
        // A unicidade por inscrição (uma única melhoria) está na tabela higher_education_improvements, não no motor.
    }

    #[Test]
    #[Group('superior-regressao')]
    public function an_exact_average_on_the_threshold_is_not_lost_to_truncating_each_normalization(): void
    {
        // UC A: duas provas de cotação 30, peso 50/50; 14/30 e 14,5/30 dão exatamente 9,50 de média
        // (antes da correção, cada normalização era truncada a 4 casas e a média saía 9,4999).
        $regime = new RegimeInput('9.50', '9.50', '20.00', [
            new ComponentInput('a', 'Elemento A', '50.00', '8.00', '20.00', '30.00'),
            new ComponentInput('b', 'Elemento B', '50.00', '8.00', '20.00', '30.00'),
        ]);
        $result = $this->calculate($regime, ['a' => '14.00', 'b' => '14.50']);

        $this->assertSame('9.50', $result->average);
        $this->assertSame('approved', $result->periodicState);
        $this->assertSame(10, $result->periodicFinal);
    }

    #[Test]
    #[Group('superior-regressao')]
    public function the_threshold_boundary_is_exact_on_both_sides(): void
    {
        $justBelow = $this->twoTests('9.49', '9.49');
        $this->assertSame('9.49', $justBelow->average);
        $this->assertSame('open_below_global', $justBelow->periodicState);
        $this->assertNull($justBelow->periodicFinal);

        $onTheThreshold = $this->twoTests('9.50', '9.50');
        $this->assertSame('9.50', $onTheThreshold->average);
        $this->assertSame('approved', $onTheThreshold->periodicState);
        $this->assertSame(10, $onTheThreshold->periodicFinal);

        // Abaixo por pouco numa escala que não divide certo: 14/30 e 14,49/30 dão 9,4966… — continua abaixo.
        $regime = new RegimeInput('9.50', '9.50', '20.00', [
            new ComponentInput('a', 'Elemento A', '50.00', '8.00', '20.00', '30.00'),
            new ComponentInput('b', 'Elemento B', '50.00', '8.00', '20.00', '30.00'),
        ]);
        $nearlyThere = $this->calculate($regime, ['a' => '14.00', 'b' => '14.49']);
        $this->assertSame('9.496', $nearlyThere->average);
        $this->assertSame('open_below_global', $nearlyThere->periodicState);
        $this->assertNull($nearlyThere->periodicFinal);
    }

    #[Test]
    #[Group('superior-regressao')]
    public function rounding_to_the_final_grade_happens_once_on_the_exact_average(): void
    {
        // 12,5 exatos por escalas que não dividem certo (12/30 e 25,5/30 → 8 e 17 → 12,5): arredonda para 13.
        $regime = new RegimeInput('9.50', '9.50', '20.00', [
            new ComponentInput('a', 'Elemento A', '50.00', '0.00', '20.00', '30.00'),
            new ComponentInput('b', 'Elemento B', '50.00', '0.00', '20.00', '30.00'),
        ]);
        $result = $this->calculate($regime, ['a' => '12.00', 'b' => '25.50']);

        $this->assertSame('12.50', $result->average);
        $this->assertSame(13, $result->periodicFinal);
    }

    /**
     * Duas provas de peso 50/50 com mínimo de 8 em 20 («Elemento PE1», «Elemento PE2»).
     *
     * @param  list<ExamAttemptInput>  $exams
     */
    private function twoTests(?string $first, ?string $second, string $secondStatus = 'recorded', ?string $improvement = null, string $secondMax = '20.00', array $exams = []): StudentResult
    {
        $regime = new RegimeInput('9.50', '9.50', '20.00', [
            new ComponentInput('pe1', 'Elemento PE1', '50.00', '8.00', '20.00', '20.00'),
            new ComponentInput('pe2', 'Elemento PE2', '50.00', '8.00', '20.00', $secondMax),
        ]);

        return (new HigherEducationCalculator)->calculate($regime, new StudentInput([
            'pe1' => new ScoreInput($first, 'recorded'),
            'pe2' => new ScoreInput($second, $secondStatus),
        ], $improvement, $exams));
    }

    /**
     * @param  array<string, numeric-string>  $scores  Indexadas pelo ulid do componente.
     */
    private function calculate(RegimeInput $regime, array $scores, ?string $improvement = null): StudentResult
    {
        return (new HigherEducationCalculator)->calculate($regime, new StudentInput(
            array_map(fn (string $score) => new ScoreInput($score, 'recorded'), $scores),
            $improvement,
            [],
        ));
    }
}
