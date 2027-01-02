<?php

namespace App\Services\Progress\Ai\Results;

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
                        'moved' => in_array($line['template'], [ClaimTemplate::Progressed, ClaimTemplate::Declined], true),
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
     * A movement rests on every step of the subject's line, not only the one the engine cited: the
     * figure said is the whole line's.
     *
     * @param  array{subject: string, template: ClaimTemplate, facts: list<string>}  $line
     * @return list<string>
     */
    private function basis(array $line, ResultsEvidence $evidence): array
    {
        return in_array($line['template'], [ClaimTemplate::Progressed, ClaimTemplate::Declined], true)
            ? array_values(array_unique([...$line['facts'], ...$evidence->movementFacts($line['subject'])]))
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
     * A movement is said with how far and between which moments; when the elements go up and down
     * that is said in the same sentence, so the two do not read as a contradiction.
     *
     * @param  array{subject: string, template: ClaimTemplate, facts: list<string>}  $line
     */
    private function sentence(array $line, ResultsEvidence $evidence): string
    {
        $template = $line['template'];
        $movement = in_array($template, [ClaimTemplate::Progressed, ClaimTemplate::Declined], true)
            ? $evidence->movementOver($line['subject'])
            : null;

        if ($movement === null) {
            return $template->sentence($line['subject']);
        }

        return sprintf(
            '%s: os resultados %s %s %s entre o Momento %d e o Momento %d%s.',
            $line['subject'],
            $template === ClaimTemplate::Progressed ? 'subiram' : 'desceram',
            str_replace('.', ',', preg_replace('/\.0+$/', '', $movement['points'])),
            $movement['points'] === '1' || $movement['points'] === '1.0' ? 'ponto' : 'pontos',
            $movement['from'],
            $movement['to'],
            $evidence->oscillatesFor($line['subject']) ? ', com oscilações entre elementos' : '',
        );
    }
}
