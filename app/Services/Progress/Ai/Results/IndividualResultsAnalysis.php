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
     */
    public function __construct(
        public array $sections,
        public array $strategies,
        public int $withheld,
    ) {}

    /**
     * The reading in the teacher's words.
     *
     * @return array{sections: list<array{key: string, title: string, lines: list<array{text: string, facts: list<string>}>}>, strategies: list<array<string, mixed>>, checks: list<string>, withheld: int}
     */
    public function toScreen(ResultsEvidence $evidence): array
    {
        $sections = [];

        foreach (AnalysisSection::cases() as $section) {
            $lines = $this->sections[$section->value] ?? [];

            if ($lines === []) {
                continue;
            }

            $sections[] = [
                'key' => $section->value,
                'title' => $section->title(),
                'lines' => array_map(fn (array $line): array => [
                    'text' => $line['template']->sentence($evidence->reveal($line['subject'])),
                    'facts' => $line['facts'],
                ], $lines),
            ];
        }

        $reveal = fn (?string $text): ?string => $text === null ? null : $evidence->reveal($text);
        $strategies = array_map(fn (array $strategy): array => [
            'subject' => $evidence->reveal($strategy['subject']),
            'facts' => $strategy['facts'],
            'goal' => $reveal($strategy['goal']),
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
                    : $strategy['subject'].': '.$strategy['check'].($strategy['next'] === null ? '' : ' '.$strategy['next'].'.'),
                $strategies,
            ))),
            'withheld' => $this->withheld,
        ];
    }
}
