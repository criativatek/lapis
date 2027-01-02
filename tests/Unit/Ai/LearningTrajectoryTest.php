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
    private function evidence(array $values, bool $partialLast = false, bool $stale = false, bool $levels = true): array
    {
        $facts = [];
        $meta = [];

        foreach ($values as $index => $value) {
            $id = 'F'.(count($facts) + 1);
            $facts[$id] = 'Álgebra no Momento '.($index + 1).': '.$value;
            $meta[$id] = [
                // A scale without bands knows no side either.
                'kind' => 'value', 'subject' => 'Álgebra', 'side' => $levels ? ((float) $value < 50 ? 'negative' : 'positive') : null,
                'direction' => null, 'moment' => $index + 1, 'value' => $value,
                // The bands of the «1 a 5» scale.
                'level' => $levels ? $this->level($value) : null,
                'level_name' => $levels ? 'nível '.$this->level($value) : null,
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

        if ($levels && count($values) >= 2 && $negative($values[count($values) - 1]) && $negative($values[count($values) - 2])) {
            $id = 'F'.(count($facts) + 1);
            $facts[$id] = 'Álgebra: abaixo em momentos seguidos.';
            $meta[$id] = ['kind' => 'persistent', 'subject' => 'Álgebra', 'side' => 'negative', 'direction' => null, 'moment' => null];
        }

        $evidence = new ResultsEvidence('Matemática', '8.º ano', $facts, [], [], [], count($values), count($values), meta: $meta, stale: $stale ? ['Álgebra'] : []);

        return [$evidence, array_keys($facts)];
    }

    private function level(string $value): int
    {
        return match (true) {
            (float) $value < 19.5 => 1, (float) $value < 49.5 => 2, (float) $value < 69.5 => 3, (float) $value < 89.5 => 4, default => 5,
        };
    }

    /** The sentence of one template over these values, or null when the values do not bear it out. */
    private function said(string $section, string $template, array $values, bool $partialLast = false, bool $stale = false, bool $levels = true): ?string
    {
        [$evidence, $ids] = $this->evidence($values, $partialLast, $stale, $levels);
        $parsed = StructuredAnswerParser::parse((string) json_encode([$section => [['modelo' => $template, 'sujeito' => 'Álgebra', 'fact_ids' => $ids]]]), $evidence);

        return $parsed?->toScreen($evidence)['sections'][0]['lines'][0]['text'] ?? null;
    }

    /** @return array<string, array{list<string>, list<string>}> values, then the categories that hold */
    public static function lines(): array
    {
        return [
            'variação pequena não é progresso' => [['65.0', '66.3'], ['ponto_forte', 'variacao', 'convem_confirmar', 'pode_aprofundar']],
            'pequena descida não é regressão' => [['66.3', '65.0'], ['ponto_forte', 'variacao', 'convem_confirmar']],
            'dois passos no mesmo nível são só sentido repetido' => [['55.0', '60.0', '62.0'], ['ponto_forte', 'consolidada', 'variacao', 'sentido_repetido', 'convem_confirmar', 'pode_aprofundar']],
            'no nível 5, subir pouco é só sentido repetido' => [['90.0', '91.2', '92.5'], ['ponto_forte', 'consolidada', 'variacao', 'sentido_repetido', 'convem_confirmar', 'pode_aprofundar']],
            'abaixo e no mesmo nível, descer pouco não é regressão' => [['30.0', '28.3', '27.7'], ['variacao', 'sentido_repetido', 'convem_consolidar', 'convem_confirmar', 'dificuldade_mantida']],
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
            'Álgebra: 65,0 % → 66,3 % (mais 1,3 pontos), entre o Momento 1 e o Momento 2.',
            $this->said('sintese', 'variacao', ['65.0', '66.3']),
        );

        foreach (['progresso_consistente', 'indicios_progresso', 'sentido_repetido', 'recuperacao'] as $template) {
            $this->assertNull($this->said('progressos', $template, ['65.0', '66.3']), $template);
        }
    }

    /** The example of the decision: September 65, October 38, November 55, December 72. */
    #[Test]
    public function a_fall_recovered_from_is_said_as_a_recovery_and_is_not_a_current_difficulty(): void
    {
        $values = require base_path('tests/Fixtures/ai/recovery-pattern-set-out-nov-dez.php');

        $this->assertSame(
            'Álgebra: desceu e recuperou nos 2 momentos seguintes (65,0 → 38,0 → 72,0 %), acima do valor anterior à descida. Convém continuar a acompanhar.',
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
        $early = 'Ainda é cedo para confirmar a recuperação.';

        $this->assertSame('Álgebra: desceu e voltou a subir (65,0 → 38,0 → 60,0 %). '.$early, $this->said('sintese', 'recuperacao', ['65.0', '38.0', '60.0']));

        // The latest result incomplete, or none at the latest moment: it is not affirmed and denied at once.
        foreach ([['partialLast' => true], ['stale' => true]] as $given) {
            $sentence = (string) $this->said('sintese', 'recuperacao', ['65.0', '38.0', '55.0', '72.0'], ...$given);
            $this->assertStringContainsString($early, $sentence);
            $this->assertStringNotContainsString('recuperou', $sentence);
        }

        $this->assertStringContainsString('continua abaixo do nível positivo', (string) $this->said('sintese', 'recuperacao', ['15.0', '35.0', '45.0']));
        $this->assertStringContainsString('está nele nos 2 momentos mais recentes (40,0 → 55,0 → 60,0 %)', (string) $this->said('progressos', 'recuperacao', ['40.0', '55.0', '60.0']));
        // One small rise after falling, all at the positive level, is not a recovery to tell.
        $this->assertNull($this->said('sintese', 'recuperacao', ['68.0', '63.0', '66.0']));
    }

    #[Test]
    public function a_recovery_still_to_be_confirmed_is_not_listed_as_progress(): void
    {
        foreach ([['65.0', '38.0', '60.0'], ['40.0', '55.0'], ['15.0', '35.0', '45.0']] as $values) {
            $this->assertNull($this->said('progressos', 'recuperacao', $values), implode(' ', $values));
            $this->assertNotNull($this->said('sintese', 'recuperacao', $values), implode(' ', $values));
        }

        // Nor does it get there through the synthesis.
        [$evidence, $ids] = $this->evidence(['40.0', '55.0']);
        $parsed = StructuredAnswerParser::parse((string) json_encode(['sintese' => [['modelo' => 'recuperacao', 'sujeito' => 'Álgebra', 'fact_ids' => $ids]]]), $evidence);
        $this->assertSame([], $parsed?->sections['progressos']);
    }

    /** Scales without bands (0 to 20, percentage): no level to have stayed in, and nothing «ligeiro». */
    #[Test]
    public function without_levels_nothing_is_said_about_levels_or_size(): void
    {
        $values = ['70.0', '60.0', '50.0'];
        $this->assertSame(
            'Álgebra: desceu nos 2 últimos momentos: 70,0 % → 50,0 % (menos 20 pontos).',
            $this->said('sintese', 'sentido_repetido', $values, levels: false),
        );

        foreach (['regressao', 'dificuldade_atual', 'convem_consolidar'] as $template) {
            $this->assertNull($this->said('sintese', $template, $values, levels: false), $template);
        }
    }

    /** «O que consolidar» is for difficulties only. */
    #[Test]
    public function consolidate_takes_difficulties_only(): void
    {
        $this->assertNull($this->said('consolidar', 'convem_confirmar', ['65.0', '66.0']));
        $this->assertNotNull($this->said('consolidar', 'convem_confirmar', ['45.0', '44.0']));

        [$evidence, $ids] = $this->evidence(['65.0', '80.0', '70.0']);
        $trend = 'F'.(count($ids) + 1);
        $evidence = new ResultsEvidence('Matemática', '8.º ano', [...$evidence->facts, $trend => 'Álgebra: variável'], [], [], [], 3, 3, meta: [
            ...$evidence->meta, $trend => ['kind' => 'trend', 'subject' => 'Álgebra', 'side' => null, 'direction' => 'variable', 'moment' => null],
        ]);
        $parsed = StructuredAnswerParser::parse((string) json_encode(['consolidar' => [['modelo' => 'percurso_irregular', 'sujeito' => 'Álgebra', 'fact_ids' => [$trend]]]]), $evidence);
        $this->assertNull($parsed);
    }

    #[Test]
    public function an_indication_speaks_of_the_step_that_rose(): void
    {
        $this->assertSame(
            'Álgebra: subiu no último momento e passou do nível 3 para o nível 4: 65,0 % → 71,0 % (mais 6 pontos). Ainda é cedo para falar de progresso.',
            $this->said('sintese', 'indicios_progresso', ['68.0', '65.0', '71.0']) ?? $this->said('sintese', 'indicios_progresso', ['65.0', '65.0', '71.0']),
        );
        // A step up to another level is a fact about that step, not yet «progress».
        $this->assertNull($this->said('progressos', 'indicios_progresso', ['65.0', '65.0', '71.0']));
    }

    #[Test]
    public function a_missing_recent_result_is_said_of_a_difficulty_and_of_a_regression(): void
    {
        $this->assertSame(
            'Álgebra: o último resultado conhecido está abaixo do nível positivo; falta evidência recente.',
            $this->said('mantem', 'dificuldade_atual', ['62.0', '45.0'], stale: true),
        );
        $this->assertStringEndsWith('Falta evidência recente.', (string) $this->said('consolidar', 'regressao', ['72.0', '66.0', '60.0'], stale: true));
    }

    #[Test]
    public function nothing_is_consolidated_after_a_step_down_a_level(): void
    {
        $this->assertNull($this->said('sabe_fazer', 'consolidada', ['60.0', '75.0', '65.0']));
        $this->assertNotNull($this->said('sabe_fazer', 'consolidada', ['60.0', '65.0', '62.0']));
    }

    #[Test]
    public function a_fall_inside_one_level_is_not_something_to_recover_from(): void
    {
        [$evidence] = $this->evidence(['40.0', '38.0', '45.0', '52.0']);

        $this->assertNull($evidence->trajectory('Álgebra')->fallOnTheScale());
        $this->assertStringNotContainsString('desceu', (string) $this->said('sintese', 'recuperacao', ['40.0', '38.0', '45.0', '52.0']));
    }

    #[Test]
    public function nothing_is_apparently_overcome_while_the_latest_step_goes_down(): void
    {
        $sentence = (string) $this->said('sintese', 'recuperacao', ['40.0', '75.0', '60.0']);

        $this->assertStringContainsString('Ainda é cedo para confirmar a recuperação', $sentence);
        $this->assertNull($this->said('progressos', 'recuperacao', ['40.0', '75.0', '60.0']));
    }

    #[Test]
    public function equal_ends_do_not_hide_what_happened_between_them(): void
    {
        $this->assertSame(
            'Álgebra: 70,0 → 40,0 → 70,0 % (o mesmo valor no primeiro e no último momento).',
            preg_replace('/; passou[^.]*/u', '', (string) $this->said('sintese', 'variacao', ['70.0', '40.0', '70.0'])),
        );
    }

    #[Test]
    public function a_step_across_a_level_says_the_fact_and_not_a_label(): void
    {
        $this->assertSame(
            'Álgebra: 72,0 % → 66,0 % (menos 6 pontos), entre o Momento 1 e o Momento 2; passou do nível 4 para o nível 3.',
            $this->said('sintese', 'variacao', ['72.0', '66.0']),
        );
        $this->assertNull($this->said('sintese', 'regressao', ['72.0', '66.0']));
    }

    #[Test]
    public function a_difficulty_said_only_in_the_synthesis_reaches_its_section(): void
    {
        [$evidence, $ids] = $this->evidence(['62.0', '45.0']);
        $screen = StructuredAnswerParser::parse((string) json_encode(['sintese' => [['modelo' => 'dificuldade_atual', 'sujeito' => 'Álgebra', 'fact_ids' => $ids]]]), $evidence)?->toScreen($evidence);

        $this->assertSame(['sintese', 'mantem'], array_column($screen['sections'], 'key'));
        $this->assertSame('Dificuldades atuais', $screen['sections'][1]['title']);
    }

    /** An element of an earlier moment is the past: it is never a current difficulty. */
    #[Test]
    public function an_element_or_learning_of_an_earlier_moment_is_not_a_current_difficulty(): void
    {
        [$line] = $this->evidence(['43.0', '51.0', '60.6']);

        foreach (['element', 'learning'] as $kind) {
            foreach ([1 => false, 3 => true] as $moment => $current) {
                $single = ['kind' => 'value', 'subject' => 'Elemento 1', 'side' => 'negative', 'direction' => null, 'moment' => $moment, 'single' => $kind];
                $evidence = new ResultsEvidence('Matemática', '8.º ano', [...$line->facts, 'F99' => 'Elemento 1'], [], [], [], 3, 3, meta: [...$line->meta, 'F99' => $single]);
                $parsed = StructuredAnswerParser::parse((string) json_encode(['mantem' => [['modelo' => 'dificuldade_atual', 'sujeito' => 'Elemento 1', 'fact_ids' => ['F99']]]]), $evidence);

                $this->assertSame($current, $parsed !== null, $kind.' '.$moment);
            }
        }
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
        $this->assertSame('Álgebra: progresso consistente: subiu nos 2 últimos momentos e passou do nível 3 para o nível 4: 62,0 % → 74,0 % (mais 12 pontos).', $this->said('progressos', 'progresso_consistente', ['62.0', '68.0', '74.0']));
        $this->assertSame('Álgebra: regressão: desceu nos 2 últimos momentos e passou do nível 4 para o nível 3: 72,0 % → 60,0 % (menos 12 pontos).', $this->said('consolidar', 'regressao', ['72.0', '66.0', '60.0']));
        $this->assertSame('Álgebra: aprendizagem consolidada: o resultado está no nível positivo nos 3 momentos mais recentes.', $this->said('sabe_fazer', 'consolidada', ['60.0', '70.0', '72.0']));
        $this->assertSame('Álgebra: dificuldade pontual no Momento 2 (40,0 %), não observada nos 2 momentos mais recentes.', $this->said('sintese', 'dificuldade_pontual', ['65.0', '40.0', '60.0', '61.0']));
        $this->assertSame('Álgebra: o resultado mais recente está abaixo do nível positivo.', $this->said('mantem', 'dificuldade_atual', ['62.0', '45.0']));
    }

    /** The two cases of the review, and what the scale changes. */
    #[Test]
    public function a_repeated_sense_inside_one_level_says_what_happened_and_nothing_more(): void
    {
        $this->assertSame(
            'Álgebra: desceu nos 2 últimos momentos, sem mudar de nível: 30,0 % → 27,7 % (menos 2,3 pontos).',
            $this->said('sintese', 'sentido_repetido', ['30.0', '28.3', '27.7']),
        );
        $this->assertSame(
            'Álgebra: subiu nos 2 últimos momentos, sem mudar de nível: 90,0 % → 92,5 % (mais 2,5 pontos).',
            $this->said('sintese', 'sentido_repetido', ['90.0', '91.2', '92.5']),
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
