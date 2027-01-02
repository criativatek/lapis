<?php

namespace Tests\Unit\Ai;

use App\Services\Progress\Ai\Results\ClaimTemplate;
use App\Services\Progress\Ai\Results\LearningTrajectory;
use App\Services\Progress\Ai\Results\ResultsEvidence;
use App\Services\Progress\Ai\Results\StructuredAnswerParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The criteria of `docs/analise-individual-criterios.md`, case by case. Fictitious figures; the
 * positive level is at 50 here only because the fixture's scale says so.
 */
class LearningTrajectoryTest extends TestCase
{
    /** @return array{ResultsEvidence, list<string>} the evidence and the ids of the subject's facts */
    private function evidence(array $values, bool $partialLast = false, bool $stale = false): array
    {
        $facts = [];
        $meta = [];

        foreach ($values as $index => $value) {
            $id = 'F'.(count($facts) + 1);
            $facts[$id] = 'Álgebra no Momento '.($index + 1).': '.$value;
            $meta[$id] = [
                'kind' => 'value', 'subject' => 'Álgebra', 'side' => (float) $value < 50 ? 'negative' : 'positive',
                'direction' => null, 'moment' => $index + 1, 'value' => $value,
                // The bands of the «1 a 5» scale.
                'level' => match (true) {
                    (float) $value < 19.5 => 1, (float) $value < 49.5 => 2, (float) $value < 69.5 => 3, (float) $value < 89.5 => 4, default => 5,
                },
                'partial' => $partialLast && $index === count($values) - 1,
            ];

            if ($index > 0) {
                $id = 'F'.(count($facts) + 1);
                $facts[$id] = 'Álgebra: passo';
                $direction = match ((float) $value <=> (float) $values[$index - 1]) {
                    1 => 'up', -1 => 'down', default => 'flat',
                };
                $meta[$id] = ['kind' => 'movement', 'subject' => 'Álgebra', 'side' => null, 'direction' => $direction, 'moment' => $index + 1, 'from' => $index, 'points' => '0'];
            }
        }

        $negative = fn (string $value): bool => (float) $value < 50;

        if (count($values) >= 2 && $negative($values[count($values) - 1]) && $negative($values[count($values) - 2])) {
            $id = 'F'.(count($facts) + 1);
            $facts[$id] = 'Álgebra: abaixo em momentos seguidos.';
            $meta[$id] = ['kind' => 'persistent', 'subject' => 'Álgebra', 'side' => 'negative', 'direction' => null, 'moment' => null];
        }

        $evidence = new ResultsEvidence('Matemática', '8.º ano', $facts, [], [], [], count($values), count($values), meta: $meta, stale: $stale ? ['Álgebra'] : []);

        return [$evidence, array_keys($facts)];
    }

    /** The sentence of one template over these values, or null when the values do not bear it out. */
    private function said(string $section, string $template, array $values, bool $partialLast = false, bool $stale = false): ?string
    {
        [$evidence, $ids] = $this->evidence($values, $partialLast, $stale);
        $parsed = StructuredAnswerParser::parse((string) json_encode([$section => [['modelo' => $template, 'sujeito' => 'Álgebra', 'fact_ids' => $ids]]]), $evidence);

        return $parsed?->toScreen($evidence)['sections'][0]['lines'][0]['text'] ?? null;
    }

    /** @return array<string, array{list<string>, list<string>}> values, then the categories that hold */
    public static function lines(): array
    {
        return [
            'variação pequena não é progresso' => [['65.0', '66.3'], ['ponto_forte', 'variacao', 'convem_confirmar', 'pode_aprofundar']],
            'pequena descida não é regressão' => [['66.3', '65.0'], ['ponto_forte', 'variacao', 'convem_confirmar']],
            'dois passos no mesmo nível são tendência ligeira' => [['55.0', '60.0', '62.0'], ['ponto_forte', 'consolidada', 'variacao', 'tendencia_ligeira', 'convem_confirmar', 'pode_aprofundar']],
            'no nível 5, subir pouco é tendência ligeira' => [['90.0', '91.2', '92.5'], ['ponto_forte', 'consolidada', 'variacao', 'tendencia_ligeira', 'convem_confirmar', 'pode_aprofundar']],
            'abaixo e no mesmo nível, descer pouco não é regressão' => [['30.0', '28.3', '27.7'], ['variacao', 'tendencia_ligeira', 'convem_consolidar', 'convem_confirmar', 'dificuldade_mantida']],
            'dois passos com mudança de nível são progresso consistente' => [['62.0', '68.0', '74.0'], ['ponto_forte', 'consolidada', 'variacao', 'progresso_consistente', 'convem_confirmar', 'pode_aprofundar']],
            'dois passos com mudança de nível são regressão' => [['72.0', '66.0', '60.0'], ['ponto_forte', 'variacao', 'regressao', 'convem_confirmar']],
            'um passo que muda de nível é só indício' => [['65.0', '65.0', '71.0'], ['ponto_forte', 'consolidada', 'variacao', 'indicios_progresso', 'convem_confirmar', 'pode_aprofundar']],
            'subida depois de pausa, no mesmo nível, é só variação' => [['60.0', '60.0', '66.0'], ['ponto_forte', 'consolidada', 'variacao', 'convem_confirmar', 'pode_aprofundar']],
            'subidas e descidas não são indício de progresso' => [['65.0', '64.5', '65.3'], ['ponto_forte', 'consolidada', 'variacao', 'convem_confirmar', 'pode_aprofundar']],
            'primeira vez abaixo é dificuldade atual' => [['62.0', '45.0'], ['variacao', 'convem_consolidar', 'convem_confirmar', 'dificuldade_atual']],
            'duas vezes seguidas abaixo é persistente' => [['45.0', '44.0'], ['variacao', 'convem_consolidar', 'convem_confirmar', 'dificuldade_mantida']],
            'um resultado de volta não chega para confirmar' => [['40.0', '55.0'], ['ponto_forte', 'variacao', 'recuperacao', 'convem_confirmar']],
            'um só resultado abaixo, já para trás' => [['65.0', '40.0', '60.0', '75.0'], ['ponto_forte', 'variacao', 'recuperacao', 'dificuldade_pontual', 'convem_confirmar', 'pode_aprofundar']],
        ];
    }

    /**
     * @param  list<string>  $values
     * @param  list<string>  $expected
     */
    #[Test]
    #[DataProvider('lines')]
    public function each_line_supports_exactly_these_categories(array $values, array $expected): void
    {
        [$evidence, $ids] = $this->evidence($values);
        $holds = array_map(
            fn ($template): string => $template->value,
            array_values(array_filter(ClaimTemplate::cases(), fn ($template): bool => $template->holds('Álgebra', $ids, $evidence))),
        );

        $this->assertEqualsCanonicalizing($expected, $holds);
    }

    #[Test]
    public function a_small_variation_is_said_with_its_values_and_no_judgement(): void
    {
        $this->assertSame(
            'Álgebra: de 65,0 % no Momento 1 para 66,3 % no Momento 2 (variação de 1,3 pontos percentuais).',
            $this->said('sintese', 'variacao', ['65.0', '66.3']),
        );

        foreach (['progresso_consistente', 'indicios_progresso', 'tendencia_ligeira', 'recuperacao'] as $template) {
            $this->assertNull($this->said('progressos', $template, ['65.0', '66.3']), $template);
        }
    }

    /** The example of the decision: September 65, October 38, November 55, December 72. */
    #[Test]
    public function a_fall_recovered_from_is_said_as_a_recovery_and_is_not_a_current_difficulty(): void
    {
        $values = ['65.0', '38.0', '55.0', '72.0'];

        $this->assertSame(
            'Álgebra: após uma descida no Momento 2 (de 65,0 % para 38,0 %), houve uma recuperação progressiva nos 2 momentos seguintes, atingindo no Momento 4 um resultado superior ao registado no Momento 1 (65,0 %). Recomenda-se continuar a acompanhar para confirmar a consolidação da aprendizagem.',
            $this->said('progressos', 'recuperacao', $values),
        );

        foreach (['dificuldade_atual', 'dificuldade_mantida'] as $template) {
            $this->assertNull($this->said('mantem', $template, $values), $template);
        }

        $this->assertNull($this->said('consolidar', 'convem_consolidar', $values));
        $this->assertNull($this->said('consolidar', 'regressao', $values));
        $this->assertFalse($this->evidence($values)[0]->inDifficulty('Álgebra'));
    }

    #[Test]
    public function recovery_says_when_the_recent_evidence_is_not_enough(): void
    {
        $unconfirmed = 'As evidências recentes ainda não chegam para confirmar a recuperação.';

        $this->assertStringContainsString($unconfirmed, (string) $this->said('progressos', 'recuperacao', ['65.0', '38.0', '60.0']));
        // The same two rises with the latest result incomplete, or no result at the latest moment.
        $this->assertStringContainsString($unconfirmed, (string) $this->said('progressos', 'recuperacao', ['65.0', '38.0', '55.0', '72.0'], partialLast: true));
        $this->assertStringContainsString($unconfirmed, (string) $this->said('progressos', 'recuperacao', ['65.0', '38.0', '55.0', '72.0'], stale: true));
        $this->assertStringContainsString('ainda abaixo do nível positivo', (string) $this->said('progressos', 'recuperacao', ['15.0', '35.0', '45.0']));
        $this->assertStringContainsString('dificuldade aparentemente superada', (string) $this->said('progressos', 'recuperacao', ['40.0', '55.0', '60.0']));
        // One small rise after falling, all at the positive level, is not a recovery to tell.
        $this->assertNull($this->said('progressos', 'recuperacao', ['68.0', '63.0', '66.0']));
    }

    #[Test]
    public function stability_at_a_positive_level_is_not_called_absence_of_progress(): void
    {
        [$evidence, $ids] = $this->evidence(['90.0', '90.0', '90.0']);
        $trend = 'F'.(count($ids) + 1);
        $evidence = new ResultsEvidence('Matemática', '8.º ano', [...$evidence->facts, $trend => 'Álgebra: estabilidade'], [], [], [], 3, 3, meta: [
            ...$evidence->meta, $trend => ['kind' => 'trend', 'subject' => 'Álgebra', 'side' => null, 'direction' => 'stable', 'moment' => null],
        ]);
        $parsed = StructuredAnswerParser::parse((string) json_encode(['sabe_fazer' => [['modelo' => 'estavel', 'sujeito' => 'Álgebra', 'fact_ids' => [$trend]]]]), $evidence);

        $this->assertSame(
            'Álgebra: desempenho estável no nível positivo; a estabilidade num nível positivo não significa ausência de progresso.',
            $parsed?->toScreen($evidence)['sections'][0]['lines'][0]['text'],
        );
    }

    #[Test]
    public function the_other_categories_are_written_with_their_figures(): void
    {
        $this->assertSame('Álgebra: progresso consistente, com mudança de nível na escala: os resultados subiram em cada um dos 2 passos mais recentes, de 62,0 % no Momento 1 para 74,0 % no Momento 3 (variação de 12 pontos percentuais).', $this->said('progressos', 'progresso_consistente', ['62.0', '68.0', '74.0']));
        $this->assertSame('Álgebra: regressão, com mudança de nível na escala: os resultados desceram em cada um dos 2 passos mais recentes, de 72,0 % no Momento 1 para 60,0 % no Momento 3 (variação de 12 pontos percentuais).', $this->said('consolidar', 'regressao', ['72.0', '66.0', '60.0']));
        $this->assertSame('Álgebra: aprendizagem consolidada: o resultado está no nível positivo nos 3 momentos mais recentes.', $this->said('sabe_fazer', 'consolidada', ['60.0', '70.0', '65.0']));
        $this->assertSame('Álgebra: dificuldade pontual no Momento 2 (40,0 %), não observada nos 2 momentos mais recentes.', $this->said('sintese', 'dificuldade_pontual', ['65.0', '40.0', '60.0', '61.0']));
        $this->assertSame('Álgebra: dificuldade atual: o resultado mais recente está abaixo do nível positivo.', $this->said('mantem', 'dificuldade_atual', ['62.0', '45.0']));
    }

    /** The two cases of the review, and what the scale changes. */
    #[Test]
    public function a_repeated_sense_inside_one_level_is_a_slight_trend_and_nothing_more(): void
    {
        $this->assertSame(
            'Álgebra: tendência ligeira descendente, sem mudança de nível, em 3 momentos: de 30,0 % no Momento 1 para 27,7 % no Momento 3 (variação de 2,3 pontos percentuais).',
            $this->said('sintese', 'tendencia_ligeira', ['30.0', '28.3', '27.7']),
        );
        $this->assertSame(
            'Álgebra: tendência ligeira ascendente, sem mudança de nível, em 3 momentos: de 90,0 % no Momento 1 para 92,5 % no Momento 3 (variação de 2,5 pontos percentuais).',
            $this->said('sintese', 'tendencia_ligeira', ['90.0', '91.2', '92.5']),
        );
        $this->assertNull($this->said('consolidar', 'regressao', ['30.0', '28.3', '27.7']));
        $this->assertNull($this->said('progressos', 'progresso_consistente', ['90.0', '91.2', '92.5']));
        // The same size of step, across a level of the teacher's scale, is a regression.
        $this->assertNotNull($this->said('consolidar', 'regressao', ['70.8', '69.9', '68.5']));
    }

    #[Test]
    public function the_constants_are_amounts_of_evidence(): void
    {
        $this->assertSame([2, 2, 3], [LearningTrajectory::STEPS_FOR_A_DIRECTION, LearningTrajectory::MOMENTS_TO_CONFIRM_A_RECOVERY, LearningTrajectory::MOMENTS_FOR_CONSOLIDATION]);
    }
}
