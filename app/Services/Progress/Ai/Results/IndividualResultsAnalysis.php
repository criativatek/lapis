<?php

namespace App\Services\Progress\Ai\Results;

use App\Services\Assessment\BuildResultsProgression;

/**
 * One reading: claims the application has checked and will write itself, and
 * suggestions bound to facts.
 *
 * Evidence and limitations are not here: they are the application's own
 * (`ResultsEvidence`). A dimension with nothing to say is not shown.
 */
final readonly class IndividualResultsAnalysis
{
    /**
     * @param  array<string, list<array{subject: string, template: ClaimTemplate, facts: list<string>}>>  $sections  by `AnalysisSection` value
     * @param  list<array<string, mixed>>  $strategies
     * @param  int  $withheld  claims and suggestions removed because the facts or the rules did not allow them
     * @param  int  $overLimit  left out only because a section shows so many
     */
    public function __construct(
        public array $sections,
        public array $strategies,
        public int $withheld,
        public int $overLimit = 0,
    ) {}

    /**
     * The reading in the teacher's words.
     *
     * @return array{sections: list<array{key: string, title: string, lines: list<array{text: string, facts: list<string>}>}>, strategies: list<array<string, mixed>>, checks: list<string>, withheld: int, over_limit: int}
     */
    public function toScreen(ResultsEvidence $evidence): array
    {
        $sections = [];
        // What the synthesis already says is not said again under a dimension that only describes.
        // «O que consolidar» and «Em que progride» are where the teacher acts: they keep every line.
        $shown = [];

        foreach (AnalysisSection::cases() as $section) {
            $lines = [];

            foreach ($this->sections[$section->value] ?? [] as $line) {
                $key = $line['template']->value.'|'.$line['subject'];

                if (in_array($section, [AnalysisSection::Consolidate, AnalysisSection::Progress, AnalysisSection::Persisting], true) || ! isset($shown[$key])) {
                    $shown[$key] = true;
                    $lines[] = [
                        'subject' => $line['subject'],
                        'moved' => $line['template']->readsTheLine(),
                        'text' => $this->sentence($line, $evidence),
                        'facts' => $this->basis($line, $evidence),
                    ];
                }
            }

            if ($section === AnalysisSection::Consolidate) {
                $lines = $this->bySubject($lines, $evidence);
            }

            if ($lines !== []) {
                $sections[] = ['key' => $section->value, 'title' => $section->title(), 'lines' => array_map(
                    fn (array $line): array => ['text' => $evidence->reveal($line['text']), 'facts' => $line['facts']],
                    $lines,
                )];
            }
        }

        $reveal = fn (?string $text): ?string => $text === null ? null : $evidence->reveal($text);
        $strategies = array_map(fn (array $strategy): array => [
            'subject' => $evidence->reveal($strategy['subject']),
            'facts' => $strategy['facts'],
            'aim' => $reveal($strategy['aim']),
            'activity' => $reveal($strategy['activity']),
            'differentiation' => $reveal($strategy['differentiation']),
            'resources' => $reveal($strategy['resources']),
            'check' => $reveal($strategy['check']),
            'next' => $strategy['next'],
        ], $this->strategies);

        return [
            'sections' => $sections,
            'strategies' => $strategies,
            // «Como verificar o efeito»: what the suggestions themselves propose.
            'checks' => array_values(array_filter(array_map(
                fn (array $strategy): ?string => $strategy['check'] === null ? null
                    : $strategy['subject'].': '.rtrim($strategy['check'], ' .;:').'.'.($strategy['next'] === null ? '' : ' '.$strategy['next'].'.'),
                $strategies,
            ))),
            'withheld' => $this->withheld,
            'over_limit' => $this->overLimit,
        ];
    }

    /**
     * A reading of the line rests on every result and step of it, not only the one the engine cited:
     * what is said is the whole line's.
     *
     * @param  array{subject: string, template: ClaimTemplate, facts: list<string>}  $line
     * @return list<string>
     */
    private function basis(array $line, ResultsEvidence $evidence): array
    {
        return $line['template']->readsTheLine()
            ? array_values(array_unique([...$line['facts'], ...$evidence->valueFacts($line['subject']), ...$evidence->movementFacts($line['subject'])]))
            : $line['facts'];
    }

    /**
     * One line per subject: what moved and what to do about it, together.
     *
     * @param  list<array{subject: string, moved: bool, text: string, facts: list<string>}>  $lines
     * @return list<array{subject: string, moved: bool, text: string, facts: list<string>}>
     */
    private function bySubject(array $lines, ResultsEvidence $evidence): array
    {
        // The difficulties first; within them, and within the rest, what moved before what follows.
        usort($lines, fn (array $first, array $second): int => [$evidence->inDifficulty($second['subject']), $second['moved']]
            <=> [$evidence->inDifficulty($first['subject']), $first['moved']]);
        $joined = [];

        foreach ($lines as $line) {
            $subject = $line['subject'];

            if (! isset($joined[$subject])) {
                $joined[$subject] = $line;

                continue;
            }

            $joined[$subject]['text'] = rtrim($joined[$subject]['text'], '.').'; '.mb_substr($line['text'], mb_strlen($subject.': '));
            $joined[$subject]['facts'] = array_values(array_unique([...$joined[$subject]['facts'], ...$line['facts']]));
        }

        return array_values($joined);
    }

    /**
     * The sentence with the figures of the line, by the criteria of
     * `docs/analise-individual-criterios.md`: what happened, between which values, and no judgement
     * the application cannot back. When the elements go up and down that is said in the same
     * sentence of a direction, so the two do not read as a contradiction.
     *
     * @param  array{subject: string, template: ClaimTemplate, facts: list<string>}  $line
     */
    private function sentence(array $line, ResultsEvidence $evidence): string
    {
        $template = $line['template'];
        $subject = $line['subject'];
        $trajectory = $evidence->trajectory($subject);

        if ($template === ClaimTemplate::Stable && $evidence->latestSide($subject) === 'positive') {
            return $subject.': desempenho estável no nível positivo; a estabilidade num nível positivo não significa ausência de progresso.';
        }

        if ($template === ClaimTemplate::Current && $trajectory->stale) {
            return $subject.': o último resultado conhecido está abaixo do nível positivo; falta evidência recente.';
        }

        if (! $template->readsTheLine() || $trajectory->count() < 2) {
            return $template->sentence($subject);
        }

        $oscillation = $evidence->oscillatesFor($subject) ? ', com oscilações entre elementos' : '';
        $points = $trajectory->points;
        $last = $trajectory->count() - 1;

        $body = match ($template) {
            ClaimTemplate::Variation => $this->variation($trajectory).$oscillation,
            // The step that rose, not the whole line.
            ClaimTemplate::Indication => 'subiu no último momento'.$this->levelClause($points[$last - 1], $points[$last], ' e ').': '
                .$this->change($points[$last - 1], $points[$last]).$oscillation.'. Ainda é cedo para falar de progresso',
            ClaimTemplate::RepeatedSense => $this->repeatedSense($trajectory, $oscillation),
            ClaimTemplate::Progressed => $this->direction('progresso consistente: subiu', $trajectory, 'up').$oscillation,
            ClaimTemplate::Regression => $this->direction('regressão: desceu', $trajectory, 'down').$oscillation
                .($trajectory->stale ? '. Falta evidência recente' : ''),
            ClaimTemplate::Consolidated => sprintf('aprendizagem consolidada: o resultado está no nível positivo nos %d momentos mais recentes', $trajectory->positiveRun()),
            ClaimTemplate::Isolated => sprintf(
                'dificuldade pontual no Momento %d (%s), não observada nos %d momentos mais recentes',
                $points[(int) $trajectory->isolatedDifficulty()]['moment'],
                $this->percent($points[(int) $trajectory->isolatedDifficulty()]['value']),
                $trajectory->positiveRun(),
            ),
            ClaimTemplate::Recovery => $this->recovery($trajectory),
            default => null,
        };

        return $body === null ? $template->sentence($subject) : $subject.': '.$body.'.';
    }

    /**
     * The whole line, from the first moment to the last. A line that went one way says how much
     * more or less; one that went both ways shows every value, so that equal ends hide nothing.
     */
    private function variation(LearningTrajectory $trajectory): string
    {
        $points = $trajectory->points;
        $from = $points[0];
        $to = $points[$trajectory->count() - 1];
        $senses = [];

        for ($index = 1; $index < $trajectory->count(); $index++) {
            $senses[BuildResultsProgression::movement($points[$index - 1]['value'], $points[$index]['value'])['direction'] ?? 'flat'] = true;
        }

        $when = sprintf(', entre o Momento %d e o Momento %d', $from['moment'], $to['moment']);
        $level = $this->levelClause($from, $to, '; ');

        if (array_keys($senses) === ['flat']) {
            return 'sem alteração ('.$this->percent($to['value']).')'.$when;
        }

        if (isset($senses['up'], $senses['down'])) {
            $difference = BuildResultsProgression::movement($from['value'], $to['value']);

            return $this->chain(array_column($points, 'value')).' ('
                .(($difference['direction'] ?? 'flat') === 'flat' ? 'o mesmo valor no primeiro e no último momento' : $this->points($difference['points']).' do primeiro ao último momento')
                .')'.$level;
        }

        return $this->change($from, $to).$when.$level;
    }

    /**
     * «30,0 % → 27,7 % (menos 2,3 pontos)».
     *
     * @param  array{value: string}  $from
     * @param  array{value: string}  $to
     */
    private function change(array $from, array $to): string
    {
        $movement = BuildResultsProgression::movement($from['value'], $to['value']);

        return sprintf('%s → %s (%s)', $this->percent($from['value']), $this->percent($to['value']), $this->points($movement['points'] ?? '0'));
    }

    /**
     * «passou do nível 4 para o nível 3», when the scale has levels and they differ; the fact, with
     * no name for it.
     *
     * @param  array{level?: int|null, level_name?: string|null}  $from
     * @param  array{level?: int|null, level_name?: string|null}  $to
     */
    private function levelClause(array $from, array $to, string $before): string
    {
        $names = [$from['level_name'] ?? null, $to['level_name'] ?? null];

        return ($from['level'] ?? null) === ($to['level'] ?? null) || in_array(null, $names, true)
            ? ''
            : $before.'passou do '.$names[0].' para o '.$names[1];
    }

    private function direction(string $opening, LearningTrajectory $trajectory, string $direction): string
    {
        $steps = $trajectory->run($direction);
        $last = $trajectory->count() - 1;
        $from = $trajectory->points[$last - $steps];
        $to = $trajectory->points[$last];

        return sprintf('%s nos %d últimos momentos%s: %s', $opening, $steps, $this->levelClause($from, $to, ' e '), $this->change($from, $to));
    }

    /** «sem mudar de nível» only when there are levels to have stayed in. */
    private function repeatedSense(LearningTrajectory $trajectory, string $oscillation): ?string
    {
        $direction = $trajectory->repeatedSense();

        if ($direction === null) {
            return null;
        }

        $steps = $trajectory->run($direction);
        $run = array_slice($trajectory->points, -($steps + 1));
        $levels = array_map(fn (array $point): ?int => $point['level'] ?? null, $run);

        return sprintf(
            '%s nos %d últimos momentos%s: %s%s',
            $direction === 'up' ? 'subiu' : 'desceu',
            $steps,
            in_array(null, $levels, true) ? '' : ', sem mudar de nível',
            $this->change($run[0], $run[$steps]),
            $oscillation,
        );
    }

    private function recovery(LearningTrajectory $trajectory): ?string
    {
        $state = $trajectory->recovery();

        if ($state === null) {
            return null;
        }

        $points = $trajectory->points;
        $latest = $points[$trajectory->count() - 1];
        $fall = $trajectory->fallOnTheScale();
        $early = 'Ainda é cedo para confirmar a recuperação';
        $follow = 'Convém continuar a acompanhar';

        if ($fall !== null) {
            $before = $points[$fall['before']];
            $values = $this->chain([$before['value'], $points[$fall['lowest']]['value'], $latest['value']]);

            return match ($state) {
                LearningTrajectory::RECOVERY_BELOW => 'desceu e voltou a subir ('.$values.'), ainda abaixo do nível positivo',
                LearningTrajectory::RECOVERY_PROGRESSIVE => sprintf(
                    'desceu e recuperou nos %d momentos seguintes (%s), %s. %s',
                    $trajectory->run('up'),
                    $values,
                    match (BuildResultsProgression::movement($before['value'], $latest['value'])['direction'] ?? 'flat') {
                        'up' => 'acima do valor anterior à descida',
                        'down' => 'ainda abaixo do valor anterior à descida',
                        default => 'no valor anterior à descida',
                    },
                    $follow,
                ),
                default => 'desceu e voltou a subir ('.$values.'). '.$early,
            };
        }

        $values = $this->chain(array_column($points, 'value'));

        return match ($state) {
            LearningTrajectory::RECOVERY_BELOW => sprintf(
                'subiu nos %d últimos momentos, mas continua abaixo do nível positivo (%s)',
                $trajectory->run('up'),
                $values,
            ),
            LearningTrajectory::RECOVERY_OVERCOME => sprintf(
                'esteve abaixo do nível positivo e está nele nos %d momentos mais recentes (%s). %s',
                $trajectory->positiveRun(),
                $values,
                $follow,
            ),
            default => 'esteve abaixo do nível positivo e o resultado mais recente já está nele ('.$values.'). '.$early,
        };
    }

    /**
     * «80,0 → 45,0 → 61,6 %».
     *
     * @param  list<string>  $values
     */
    private function chain(array $values): string
    {
        return implode(' → ', array_map(fn (string $value): string => str_replace('.', ',', $value), $values)).' %';
    }

    private function percent(string $value): string
    {
        return str_replace('.', ',', $value).' %';
    }

    /** «mais 1,3 pontos», «menos 2 pontos». */
    private function points(string $points): string
    {
        $figure = str_replace('.', ',', (string) preg_replace('/\.0+$/', '', ltrim($points, '-')));

        return (str_starts_with($points, '-') ? 'menos ' : 'mais ').$figure.($figure === '1' ? ' ponto' : ' pontos');
    }
}
