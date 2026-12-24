<?php

namespace Tests\Unit\HigherEducation;

use App\Domain\HigherEducation\ComponentInput;
use App\Domain\HigherEducation\ExamAttemptInput;
use App\Domain\HigherEducation\HigherEducationCalculator;
use App\Domain\HigherEducation\RegimeInput;
use App\Domain\HigherEducation\ScoreInput;
use App\Domain\HigherEducation\StudentInput;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class HigherEducationCalculatorTest extends TestCase
{
    #[Test]
    public function exact_component_minimum_passes_and_a_lower_score_fails(): void
    {
        // 8 exato cumpre o mínimo da prova; a média 8 fica abaixo de 9,5, por isso em aberto (falta a melhoria).
        $exact = $this->calculate('8.00', minimum: '8.00');
        $this->assertTrue($exact->components[0]['meets_minimum']);
        $this->assertSame('open_below_global', $exact->periodicState);
        $failed = $this->calculate('7.99', minimum: '8.00');
        $this->assertSame('exam_required', $failed->periodicState);
        $this->assertSame(['component_minimum'], $failed->reasons);
    }

    #[Test]
    public function global_threshold_uses_exact_value_and_half_up_final_rounding(): void
    {
        $approved = $this->calculate('9.50');
        $this->assertSame(10, $approved->periodicFinal);
        $this->assertSame('9.50', $approved->average);
        $this->assertSame('open_below_global', $this->calculate('9.49')->periodicState);
        $this->assertSame('exam_required', $this->calculate('9.49', improvement: '0.00')->periodicState);
    }

    #[Test]
    public function improvement_can_approve_and_is_capped_at_twenty(): void
    {
        $this->assertSame(10, $this->calculate('9.00', improvement: '0.50')->periodicFinal);
        $capped = $this->calculate('19.50', improvement: '1.50');
        $this->assertSame('20.00', $capped->adjusted);
        $this->assertSame(20, $capped->periodicFinal);
    }

    #[Test]
    public function absence_wins_over_a_high_average_and_missing_scores_stay_open(): void
    {
        $this->assertSame('exam_required', $this->calculate(null, status: 'absent')->periodicState);
        $this->assertSame(['absent'], $this->calculate(null, status: 'absent')->reasons);
        $this->assertSame('open', $this->calculate(null)->periodicState);
        $this->assertSame('open', $this->calculate(null, status: 'alternative')->periodicState);
    }

    #[Test]
    public function scores_are_normalized_from_their_own_scale(): void
    {
        $result = $this->calculate('75.00', maxScore: '100.00');
        $this->assertSame('15.00', $result->average);
        $this->assertSame('15.00', $result->components[0]['normalized']);
    }

    #[Test]
    public function exam_threshold_and_teacher_decision_are_explicit(): void
    {
        $approved = $this->calculate('7.00', improvement: '0.00', exams: [new ExamAttemptInput('01', 'normal', '9.50', 'recorded')]);
        $this->assertSame('approved', $approved->examState);
        $this->assertSame(10, $approved->simulatedFinal);
        $failed = $this->calculate('7.00', improvement: '0.00', exams: [new ExamAttemptInput('01', 'normal', '9.40', 'recorded')]);
        $this->assertSame('not_approved', $failed->examState);
        $decision = $this->calculate('7.00', improvement: '0.00', exams: [new ExamAttemptInput('01', 'normal', '9.50', 'recorded'), new ExamAttemptInput('02', 'appeal', '11.00', 'recorded')]);
        $this->assertSame('teacher_decision', $decision->examState);
        $this->assertNull($decision->simulatedFinal);
    }

    #[Test]
    public function two_tests_at_fifty_percent_follow_the_case_rules_without_showing_a_rounded_up_average(): void
    {
        $regime = new RegimeInput('9.50', '9.50', '20.00', [
            new ComponentInput('pe1', 'PE1', '50.00', '8.00', '20.00', '20.00'),
            new ComponentInput('pe2', 'PE2', '50.00', '8.00', '20.00', '20.00'),
        ]);
        $calculator = new HigherEducationCalculator;

        // 9,49 e 9,50: média 9,495, abaixo de 9,5 — nunca se mostra «9,50».
        $below = $calculator->calculate($regime, new StudentInput(['pe1' => new ScoreInput('9.49', 'recorded'), 'pe2' => new ScoreInput('9.50', 'recorded')], null, []));
        $this->assertSame('9.495', $below->average);
        $this->assertSame('open_below_global', $below->periodicState);

        // 7,9 e 11,1: média 9,5, mas uma prova abaixo de 8 — exame, sem aplicar melhoria.
        $minimum = $calculator->calculate($regime, new StudentInput(['pe1' => new ScoreInput('7.90', 'recorded'), 'pe2' => new ScoreInput('11.10', 'recorded')], '1.50', []));
        $this->assertSame('exam_required', $minimum->periodicState);
        $this->assertSame(['component_minimum'], $minimum->reasons);
        $this->assertSame('9.50', $minimum->adjusted);
        $this->assertNull($minimum->periodicFinal);

        // 8 e 10,4: média 9,2; melhoria 0,3 leva a 9,5 → 10.
        $improved = $calculator->calculate($regime, new StudentInput(['pe1' => new ScoreInput('8.00', 'recorded'), 'pe2' => new ScoreInput('10.40', 'recorded')], '0.30', []));
        $this->assertSame('approved', $improved->periodicState);
        $this->assertSame(10, $improved->periodicFinal);

        // Falta à PE2, mesmo com 18 na PE1: exame.
        $absent = $calculator->calculate($regime, new StudentInput(['pe1' => new ScoreInput('18.00', 'recorded'), 'pe2' => new ScoreInput(null, 'absent')], null, []));
        $this->assertSame('exam_required', $absent->periodicState);
        $this->assertSame(['absent'], $absent->reasons);
    }

    private function calculate(?string $score, string $status = 'recorded', ?string $minimum = null, ?string $improvement = null, string $maxScore = '20.00', array $exams = []): object
    {
        return (new HigherEducationCalculator)->calculate(
            new RegimeInput('9.50', '9.50', '20.00', [new ComponentInput('component', 'Prova', '100.00', $minimum, '20.00', $maxScore)]),
            new StudentInput(['component' => new ScoreInput($score, $status)], $improvement, $exams),
        );
    }
}
