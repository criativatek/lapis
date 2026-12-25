<?php

namespace App\Services\Assessment;

use App\Domain\Assessment\Bc;
use App\Domain\Import\Correction\CorrectionGridSource;
use App\Domain\Import\Correction\ImportMapping;
use App\Models\CorrectionImport;
use App\Models\CorrectionImportStatus;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\ResultState;
use App\Models\StudentItemScore;

/**
 * «Respostas no Plickers» — which alternative each student chose, per question, as
 * the file said it. READ-ONLY and descriptive: counts and percentages, nothing else.
 * No names, no identifiers, no cause («distrator», «confusão») and no colour of alarm.
 *
 * WHERE THE DATA LIVES. On confirming an import, `ImportCorrectionGrid::provenance()`
 * keeps in `correction_imports.canonical_snapshot` the questions (with the answer key)
 * and, per ENROLMENT × question, what was answered (`raw_response`) and whether it was
 * right — the file's own names are dropped. The prune of temporary files keeps it. This
 * class only READS that, and only from an import that was CONFIRMED (`imported`): an
 * unconfirmed, failed or cancelled one holds a working snapshot (with names) that is
 * never read here.
 *
 * THE APPLICABLE IMPORT. The most recent confirmed Plickers import of this instrument
 * that was made question by question (an «overall» or «per group» import carries no
 * answers by question). None → no block.
 *
 * THE LINK TO THE QUESTIONS. The snapshot's questions point at the instrument's by
 * the import's own decision: «associar a um elemento existente» keeps it in
 * `mapping_snapshot.items`; «criar novo» wrote the questions in the file's order, so
 * the Nth snapshot question is the Nth of the instrument — checked against the code,
 * and when it no longer fits the questions are matched by code or left out, and the
 * note says the instrument changed.
 *
 * THE DENOMINATOR. The students of the analysis' roster (`InstrumentItemAnalysis::
 * rosterFor`) that were in the file. Roster students who were not in the file are
 * counted apart; students in the file who are outside the roster (late entrants…) are
 * ignored. «Sem resposta» («-» or blank) is a count of its own: neither wrong nor zero.
 * A question without an answer key shows the distribution only — nothing is marked
 * correct or wrong.
 *
 * INTEGRITY. If the questions, the quotas or the marks no longer say what the file
 * said, the block is still shown, with a neutral note.
 */
final class PlickersResponseDistribution
{
    public function __construct(protected InstrumentItemAnalysis $analysis) {}

    /**
     * @return array<string, mixed>|null
     */
    public function forInstrument(Instrument $instrument): ?array
    {
        $instrument->loadMissing(['items', 'schoolClass']);

        $import = $this->applicableImport($instrument);

        if ($import === null) {
            return null;
        }

        /** @var array<string, mixed> $snapshot */
        $snapshot = $import->canonical_snapshot;
        $snapshotItems = array_values(array_filter((array) $snapshot['items'], 'is_array'));
        $results = array_values(array_filter((array) $snapshot['results'], 'is_array'));

        $roster = $this->analysis->rosterFor($instrument);
        $rosterIds = array_map(fn (Enrollment $enrollment): int => (int) $enrollment->getKey(), $roster);

        $inFile = $this->enrollmentsInFile($snapshot, $results);
        $rosterInFile = array_values(array_intersect($rosterIds, $inFile));

        [$links, $structureChanged] = $this->link($import, $instrument, $snapshotItems);

        $byItem = [];
        foreach ($results as $result) {
            $byItem[(string) ($result['item_source_key'] ?? '')][(int) ($result['enrollment_id'] ?? 0)] = $result;
        }

        $questions = [];
        $quotaChanged = false;

        foreach ($snapshotItems as $position => $snapshotItem) {
            $sourceKey = (string) ($snapshotItem['source_key'] ?? '');
            $item = $links[$position] ?? null;

            if ($item === null) {
                continue;
            }

            if ($this->quotaChanged($import, $snapshotItem, $item)) {
                $quotaChanged = true;
            }

            $questions[] = $this->question($snapshotItem, $item, $rosterInFile, $byItem[$sourceKey] ?? []);
        }

        usort($questions, fn (array $a, array $b): int => $a['_sequence'] <=> $b['_sequence']);
        $questions = array_map(function (array $question): array {
            unset($question['_sequence']);

            return $question;
        }, $questions);

        $scoresChanged = $this->scoresChanged($import, $instrument, $snapshotItems, $links, $byItem, $rosterInFile);

        $notes = [];
        if ($structureChanged || $quotaChanged) {
            $notes[] = __('As questões ou as cotações foram alteradas depois da importação; a distribuição mostra as respostas do ficheiro.');
        }
        if ($scoresChanged) {
            $notes[] = __('As notas foram alteradas depois da importação; a distribuição mostra as respostas do ficheiro.');
        }

        return [
            'imported_on' => $import->confirmed_at?->toDateString(),
            'in_file' => count($rosterInFile),
            'not_in_file' => count($rosterIds) - count($rosterInFile),
            'notes' => $notes,
            'questions' => $questions,
        ];
    }

    /**
     * The most recent confirmed Plickers import of this instrument whose snapshot
     * carries the answers by question.
     */
    protected function applicableImport(Instrument $instrument): ?CorrectionImport
    {
        $candidates = CorrectionImport::query()
            ->where('instrument_id', $instrument->getKey())
            ->where('class_id', $instrument->class_id)
            ->where('source', CorrectionGridSource::Plickers->value)
            ->where('status', CorrectionImportStatus::Imported->value)
            ->whereNotNull('confirmed_at')
            ->orderByDesc('confirmed_at')
            ->orderByDesc('id')
            ->get();

        foreach ($candidates as $candidate) {
            if ($this->carriesAnswers($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    protected function carriesAnswers(CorrectionImport $import): bool
    {
        $snapshot = $import->canonical_snapshot;

        if (! is_array($snapshot) || ($snapshot['result_mode'] ?? null) !== ImportMapping::RESULT_PER_QUESTION) {
            return false;
        }

        if (! is_array($snapshot['items'] ?? null) || $snapshot['items'] === [] || ! is_array($snapshot['results'] ?? null)) {
            return false;
        }

        // Old formats kept no answers: without a single `raw_response` there is
        // nothing to distribute, and nothing to break on.
        foreach ($snapshot['results'] as $result) {
            if (is_array($result) && array_key_exists('raw_response', $result) && array_key_exists('item_source_key', $result)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every enrolment the file had a row for.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  list<array<string, mixed>>  $results
     * @return list<int>
     */
    protected function enrollmentsInFile(array $snapshot, array $results): array
    {
        $ids = [];

        foreach ($results as $result) {
            $ids[(int) ($result['enrollment_id'] ?? 0)] = true;
        }

        foreach ((array) ($snapshot['student_results'] ?? []) as $row) {
            if (is_array($row)) {
                $ids[(int) ($row['enrollment_id'] ?? 0)] = true;
            }
        }

        unset($ids[0]);

        return array_keys($ids);
    }

    /**
     * Snapshot question (by position) => the instrument's question, or null.
     *
     * @param  list<array<string, mixed>>  $snapshotItems
     * @return array{0: array<int, InstrumentItem|null>, 1: bool}
     */
    protected function link(CorrectionImport $import, Instrument $instrument, array $snapshotItems): array
    {
        $current = $instrument->items->sortBy('sequence')->values();
        $mapping = ImportMapping::fromArray($import->mapping_snapshot);
        $links = [];

        if (! $mapping->createsInstrument()) {
            foreach ($snapshotItems as $position => $snapshotItem) {
                $id = $mapping->items[(string) ($snapshotItem['source_key'] ?? '')] ?? null;
                $links[$position] = $id === null ? null : $current->firstWhere('id', (int) $id);
            }

            return [$links, in_array(null, $links, true)];
        }

        // Created by the import: the Nth question is the Nth, as long as the codes still say so.
        $aligned = $current->count() === count($snapshotItems);

        foreach ($snapshotItems as $position => $snapshotItem) {
            $item = $current[$position] ?? null;

            if ($item === null || $item->code !== $this->importedCode($snapshotItem, $position)) {
                $aligned = false;
            }
        }

        if ($aligned) {
            foreach ($snapshotItems as $position => $snapshotItem) {
                $links[$position] = $current[$position];
            }

            return [$links, false];
        }

        // Changed since: only a code that is unique on both sides is trusted.
        foreach ($snapshotItems as $position => $snapshotItem) {
            $code = $this->importedCode($snapshotItem, $position);
            $matches = $current->where('code', $code);
            $sameCodeInFile = count(array_filter(
                array_keys($snapshotItems),
                fn (int $other): bool => $this->importedCode($snapshotItems[$other], $other) === $code,
            ));

            $links[$position] = $matches->count() === 1 && $sameCodeInFile === 1 ? $matches->first() : null;
        }

        return [$links, true];
    }

    /**
     * The code `ImportCorrectionGrid::itemCode()` gave the question: the file's own
     * when it fits in 16 characters, otherwise «Q» and its position.
     *
     * @param  array<string, mixed>  $snapshotItem
     */
    protected function importedCode(array $snapshotItem, int $position): string
    {
        $code = trim((string) ($snapshotItem['code'] ?? ''));

        return $code === '' || mb_strlen($code) > 16 ? 'Q'.($position + 1) : $code;
    }

    /**
     * @param  array<string, mixed>  $snapshotItem
     */
    protected function quotaChanged(CorrectionImport $import, array $snapshotItem, InstrumentItem $item): bool
    {
        // Associating onto an existing question the quota is the question's own,
        // not the file's: there is nothing the file said to compare with.
        if (! ImportMapping::fromArray($import->mapping_snapshot)->createsInstrument()) {
            return false;
        }

        $imported = $snapshotItem['points_possible'] ?? null;

        if ($imported === null || ! is_numeric($imported) || $item->points_possible === null) {
            return false;
        }

        return Bc::compare(Bc::of((string) $imported), Bc::of((string) $item->points_possible)) !== 0;
    }

    /**
     * @param  array<string, mixed>  $snapshotItem
     * @param  list<int>  $rosterInFile
     * @param  array<int, array<string, mixed>>  $answers  by enrolment, for this question
     * @return array<string, mixed>
     */
    protected function question(array $snapshotItem, InstrumentItem $item, array $rosterInFile, array $answers): array
    {
        $key = $this->letter($snapshotItem['answer_key'] ?? null);
        $counts = [];
        $unanswered = 0;

        foreach ($rosterInFile as $enrollmentId) {
            $answer = $this->letter($answers[$enrollmentId]['raw_response'] ?? null);

            if ($answer === null) {
                $unanswered++;

                continue;
            }

            $counts[$answer] = ($counts[$answer] ?? 0) + 1;
        }

        $total = count($rosterInFile);
        $options = [];

        foreach ($this->alternatives(array_keys($counts), $key) as $letter) {
            $count = $counts[$letter] ?? 0;
            $options[] = [
                'letter' => $letter,
                'count' => $count,
                'percent' => $this->percent($count, $total),
                'is_correct' => $key !== null && $letter === $key,
            ];
        }

        return [
            '_sequence' => (int) $item->sequence,
            'code' => $item->code,
            'has_answer_key' => $key !== null,
            'correct' => $key,
            'total' => $total,
            'options' => $options,
            'unanswered' => $unanswered,
            'unanswered_percent' => $this->percent($unanswered, $total),
        ];
    }

    /** The alternative as an upper-case token; blank and «-» are no answer at all. */
    protected function letter(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = mb_strtoupper(trim($value));

        return $value === '' || $value === '-' ? null : $value;
    }

    /**
     * The alternatives to list: A up to the last letter seen or keyed, in order,
     * then anything that is not a single letter, in the order found.
     *
     * @param  list<int|string>  $seen
     * @return list<string>
     */
    protected function alternatives(array $seen, ?string $key): array
    {
        $tokens = array_map('strval', $seen);

        if ($key !== null) {
            $tokens[] = $key;
        }

        $letters = array_values(array_filter($tokens, fn (string $token): bool => preg_match('/^[A-Z]$/', $token) === 1));
        $others = array_values(array_unique(array_filter($tokens, fn (string $token): bool => preg_match('/^[A-Z]$/', $token) !== 1)));

        $list = [];

        if ($letters !== []) {
            sort($letters);
            $last = end($letters);

            foreach (range('A', $last) as $letter) {
                $list[] = $letter;
            }
        }

        return [...$list, ...$others];
    }

    protected function percent(int $count, int $total): ?string
    {
        if ($total === 0) {
            return null;
        }

        return Bc::round(Bc::mul(Bc::div((string) $count, (string) $total), '100'), 1, 'half_up');
    }

    /**
     * Whether any mark the file judged no longer reads as the file judged it:
     * right → the quota, wrong → zero. Cells the file did not judge (no answer, no
     * answer key) imply no mark and are not compared… except that a mark by hand
     * over a blank is also a change.
     *
     * @param  list<array<string, mixed>>  $snapshotItems
     * @param  array<int, InstrumentItem|null>  $links
     * @param  array<string, array<int, array<string, mixed>>>  $byItem
     * @param  list<int>  $rosterInFile
     */
    protected function scoresChanged(CorrectionImport $import, Instrument $instrument, array $snapshotItems, array $links, array $byItem, array $rosterInFile): bool
    {
        if ($rosterInFile === []) {
            return false;
        }

        $scores = StudentItemScore::query()
            ->where('instrument_id', $instrument->getKey())
            ->whereIn('enrollment_id', $rosterInFile)
            ->get()
            ->keyBy(fn (StudentItemScore $score): string => $score->enrollment_id.':'.$score->instrument_item_id);

        foreach ($snapshotItems as $position => $snapshotItem) {
            $item = $links[$position] ?? null;

            if ($item === null) {
                continue;
            }

            $answers = $byItem[(string) ($snapshotItem['source_key'] ?? '')] ?? [];
            $hasKey = $this->letter($snapshotItem['answer_key'] ?? null) !== null;

            foreach ($rosterInFile as $enrollmentId) {
                $answer = $answers[$enrollmentId] ?? null;
                $judged = $answer !== null && $this->letter($answer['raw_response'] ?? null) !== null && $hasKey;
                $score = $scores->get($enrollmentId.':'.$item->getKey());
                $marked = $score !== null && $score->result_state === ResultState::Assessed && $score->points_earned !== null;

                if (! $judged) {
                    // Nothing was written for it; a mark that is there now was given by hand.
                    if ($answer === null || $this->letter($answer['raw_response'] ?? null) === null) {
                        if ($marked) {
                            return true;
                        }
                    }

                    continue;
                }

                if (! $marked) {
                    return true;
                }

                $expected = ($answer['is_correct'] ?? null) === true
                    ? (string) ($this->importedQuota($import, $snapshotItem, $item))
                    : '0';

                if (Bc::compare(Bc::of((string) $score->points_earned), Bc::of($expected)) !== 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * What a right answer was worth when the marks were written: the file's
     * cotação when the import created the question, the question's own otherwise.
     *
     * @param  array<string, mixed>  $snapshotItem
     */
    protected function importedQuota(CorrectionImport $import, array $snapshotItem, InstrumentItem $item): string
    {
        $imported = $snapshotItem['points_possible'] ?? null;

        if (ImportMapping::fromArray($import->mapping_snapshot)->createsInstrument() && $imported !== null && is_numeric($imported)) {
            return (string) $imported;
        }

        return (string) ($item->points_possible ?? '0');
    }
}
