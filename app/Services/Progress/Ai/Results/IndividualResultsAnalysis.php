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

                if (in_array($section, [AnalysisSection::Consolidate, AnalysisSection::Progress], true) || ! isset($shown[$key])) {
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
     * `docs/analise-individual-criterios.md`. When the elements go up and down that is said in the
     * same sentence of a direction, so the two do not read as a contradiction.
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

        if (! $template->readsTheLine() || $trajectory->count() < 2) {
            return $template->sentence($subject);
        }

        $oscillation = $evidence->oscillatesFor($subject) ? ', com oscilações entre elementos' : '';
        $points = $trajectory->points;
        $last = $trajectory->count() - 1;

        $body = match ($template) {
            ClaimTemplate::Variation => $this->variation($points[0], $points[$last]),
            ClaimTemplate::Indication => 'há indícios de progresso, ainda não um progresso consistente: '.$this->variation($points[0], $points[$last]).$oscillation,
            ClaimTemplate::SlightTrend => $this->slightTrend($trajectory).$oscillation,
            ClaimTemplate::Progressed => $this->direction('progresso consistente, com mudança de nível na escala: os resultados subiram', $trajectory, 'up').$oscillation,
            ClaimTemplate::Regression => $this->direction('regressão, com mudança de nível na escala: os resultados desceram', $trajectory, 'down').$oscillation,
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

        return $body === null ? $template->sentence($subject) : $subject.': '.($template === ClaimTemplate::Variation ? $body.$oscillation : $body).'.';
    }

    /**
     * @param  array{moment: int, value: string, negative: bool|null, partial: bool}  $from
     * @param  array{moment: int, value: string, negative: bool|null, partial: bool}  $to
     */
    private function variation(array $from, array $to): string
    {
        $movement = BuildResultsProgression::movement($from['value'], $to['value']);

        return sprintf(
            'de %s no Momento %d para %s no Momento %d (%s)',
            $this->percent($from['value']),
            $from['moment'],
            $this->percent($to['value']),
            $to['moment'],
            ($movement['direction'] ?? 'flat') === 'flat' ? 'sem variação' : $this->points($movement['points']),
        );
    }

    private function direction(string $opening, LearningTrajectory $trajectory, string $direction): string
    {
        $steps = $trajectory->run($direction);
        $last = $trajectory->count() - 1;

        return sprintf('%s em cada um dos %d passos mais recentes, %s', $opening, $steps, $this->variation($trajectory->points[$last - $steps], $trajectory->points[$last]));
    }

    private function slightTrend(LearningTrajectory $trajectory): ?string
    {
        $direction = $trajectory->slightTrend();

        if ($direction === null) {
            return null;
        }

        $steps = $trajectory->run($direction);
        $last = $trajectory->count() - 1;

        return sprintf(
            'tendência ligeira %s, sem mudança de nível, em %d momentos: %s',
            $direction === 'up' ? 'ascendente' : 'descendente',
            $steps + 1,
            $this->variation($trajectory->points[$last - $steps], $trajectory->points[$last]),
        );
    }

    private function recovery(LearningTrajectory $trajectory): ?string
    {
        $state = $trajectory->recovery();
        $points = $trajectory->points;
        $latest = $points[$trajectory->count() - 1];
        $rises = $trajectory->run('up');
        $fall = $trajectory->fallOnTheScale();

        if ($state === LearningTrajectory::RECOVERY_BELOW) {
            return sprintf('em recuperação: os resultados subiram nos %d passos mais recentes, até %s no Momento %d, ainda abaixo do nível positivo', $rises, $this->percent($latest['value']), $latest['moment']);
        }

        if ($fall === null) {
            return match ($state) {
                LearningTrajectory::RECOVERY_OVERCOME => sprintf('dificuldade aparentemente superada: o resultado está no nível positivo nos %d momentos mais recentes, depois de ter estado abaixo. Recomenda-se continuar a acompanhar para confirmar a consolidação da aprendizagem', $trajectory->positiveRun()),
                LearningTrajectory::RECOVERY_UNCONFIRMED => sprintf('o resultado mais recente (%s no Momento %d) está no nível positivo, depois de ter estado abaixo; as evidências recentes ainda não chegam para confirmar a recuperação', $this->percent($latest['value']), $latest['moment']),
                default => null,
            };
        }

        $before = $points[$fall['before']];
        $lowest = $points[$fall['lowest']];
        $compared = BuildResultsProgression::movement($before['value'], $latest['value'])['direction'] ?? 'flat';

        return sprintf(
            'após uma descida no Momento %d (de %s para %s), %s, atingindo no Momento %d um resultado %s registado no Momento %d (%s). %s',
            $lowest['moment'],
            $this->percent($before['value']),
            $this->percent($lowest['value']),
            $rises > 1 ? sprintf('houve uma recuperação progressiva nos %d momentos seguintes', $rises) : 'o resultado subiu no momento seguinte',
            $latest['moment'],
            match ($compared) {
                'up' => 'superior ao',
                'down' => 'ainda inferior ao',
                default => 'igual ao',
            },
            $before['moment'],
            $this->percent($before['value']),
            $state === LearningTrajectory::RECOVERY_PROGRESSIVE
                ? 'Recomenda-se continuar a acompanhar para confirmar a consolidação da aprendizagem'
                : 'As evidências recentes ainda não chegam para confirmar a recuperação',
        );
    }

    private function percent(string $value): string
    {
        return str_replace('.', ',', $value).' %';
    }

    private function points(string $points): string
    {
        $figure = str_replace('.', ',', (string) preg_replace('/\.0+$/', '', ltrim($points, '-')));

        return 'variação de '.$figure.($figure === '1' ? ' ponto percentual' : ' pontos percentuais');
    }
}
