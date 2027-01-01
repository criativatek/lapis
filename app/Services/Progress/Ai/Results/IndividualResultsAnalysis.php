<?php

namespace App\Services\Progress\Ai\Results;

/**
 * One reading: a summary, progress, what to consolidate and suggestions.
 *
 * THE OTHER TWO BLOCKS ARE NOT THE ENGINE'S. «Evidências» and «Limitações» are
 * written by the application (`ResultsEvidence`), so what justifies a sentence
 * is never something a model composed.
 */
final readonly class IndividualResultsAnalysis
{
    /**
     * @param  list<array{text: string, facts: list<string>}>  $progress
     * @param  list<array{text: string, facts: list<string>}>  $toConsolidate
     * @param  list<string>  $strategies
     * @param  int  $withheld  sentences removed for breaking a rule
     */
    public function __construct(
        public string $summary,
        public array $progress,
        public array $toConsolidate,
        public array $strategies,
        public int $withheld,
        public bool $progressWithheld = false,
        public bool $consolidateWithheld = false,
    ) {}

    /**
     * The reading with the teacher's own names put back.
     *
     * @return array{summary: string, progress: list<array{text: string, facts: list<string>}>, to_consolidate: list<array{text: string, facts: list<string>}>, strategies: list<string>, withheld: int, progress_withheld: bool, consolidate_withheld: bool}
     */
    public function toScreen(ResultsEvidence $evidence): array
    {
        $reveal = fn (array $line): array => ['text' => $evidence->reveal($line['text']), 'facts' => $line['facts']];

        return [
            'summary' => $evidence->reveal($this->summary),
            'progress' => array_map($reveal, $this->progress),
            'to_consolidate' => array_map($reveal, $this->toConsolidate),
            'strategies' => array_map($evidence->reveal(...), $this->strategies),
            'withheld' => $this->withheld,
            'progress_withheld' => $this->progressWithheld,
            'consolidate_withheld' => $this->consolidateWithheld,
        ];
    }
}
