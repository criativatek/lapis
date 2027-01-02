<?php

namespace App\Services\Import\Correction;

use App\Domain\Assessment\Bc;
use App\Domain\Assessment\NotApplicableReason;
use App\Domain\Import\Correction\CanonicalCorrectionGrid;
use App\Domain\Import\Correction\CanonicalItem;
use App\Domain\Import\Correction\GroupResultItem;
use App\Domain\Import\Correction\ImportIssue;
use App\Domain\Import\Correction\ImportMapping;
use App\Domain\Import\Correction\IssueCode;
use App\Domain\Import\Correction\IssueSeverity;
use App\Domain\Import\Correction\OverallResultItem;
use App\Domain\Import\Correction\OverallSourceScale;
use App\Models\CorrectionImport;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\InstrumentStatus;
use App\Models\ResultState;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Services\Assessment\ClassCohort;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\InstrumentCompleteness;
use App\Services\Assessment\InstrumentEligibility;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Everything the wizard shows, and the single answer to "may this be confirmed?".
 *
 * Readiness is computed here rather than in the interface for the same reason
 * the completion rule lives in InstrumentCompleteness: a teacher who is shown a
 * green button must be allowed to press it, and one who is shown a blocked
 * button must be told exactly what is missing. Two copies of that rule would
 * eventually disagree, and the disagreement would surface as a confirmation
 * that fails after the teacher believed they were done.
 *
 * Nothing here writes. It reads the stored grid, the teacher's decisions so far,
 * and the class, and it produces a description.
 */
class BuildImportPreview
{
    /**
     * How far two totals may differ before it is worth telling the teacher.
     *
     * One cent, which is the precision Intuitivo itself writes: a test with
     * marks of 3.33 and 1.67 produces sums that land a hundredth apart without
     * anything being wrong. Anything larger is a real disagreement and is shown.
     */
    protected const TOLERANCE = '0.01';

    public function __construct(
        protected MatchSourceStudents $matcher,
        protected FindBlockedStudents $blockedStudents,
        protected ImportCorrectionGrid $importer,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(CorrectionImport $import): array
    {
        $grid = CanonicalCorrectionGridSnapshot::rehydrate($import->canonical_snapshot ?? []);
        $mapping = ImportMapping::fromArray($import->mapping_snapshot);
        $class = $import->schoolClass;

        // Only an element of this import's class, and only when one is being associated: in «create» mode a
        // previously chosen element no longer says anything about this grid.
        $instrument = $mapping->instrumentId === null || $mapping->createsInstrument() ? null : $class->instruments()->find($mapping->instrumentId);

        // M6: a turma é resolvida À DATA A QUE A GRELHA SE REFERE — a
        // `applied_on` do instrumento, quando um já foi escolhido — nunca a
        // hoje implicitamente. Sem isso, uma grelha aplicada em março e só
        // importada em junho deixava de conseguir corresponder a um aluno que
        // tivesse deixado de frequentar a disciplina entretanto, e as suas
        // notas ficavam silenciosamente sem correspondência possível.
        $students = $this->matcher->for($grid, $class, $mapping->students, $instrument?->applied_on?->toDateString());

        $items = $this->items($grid, $mapping, $instrument);

        $groups = $this->groups($grid, $mapping);

        $students = match (true) {
            $mapping->importsOverallResult() => $this->withOverallResult($students, $grid, $mapping, $instrument),
            $mapping->importsGroupResults() => $this->withGroupResults($students, $grid, $groups),
            default => $this->withQuestionMarks($this->withLapisResult($students, $grid, $items), $grid, $items, $groups),
        };

        $issues = $this->issues($grid, $mapping, $students, $items, $class, $instrument);

        foreach ($this->keptStateIssues($import) as $issue) {
            $issues[] = $issue;
        }
        $blocking = array_values(array_filter($issues, fn (array $issue): bool => $issue['severity'] === 'error'));
        $blocked = $this->blocked($students, $this->appliedOn($mapping, $instrument));

        return [
            'source' => $grid->source->value,
            'source_label' => $grid->source->label(),
            // What this source is entitled to say about itself, so no screen has
            // to branch on a provider name to know whether «não participou» is a
            // fact or an invention (§6).
            'source_states_participation' => $grid->source->statesParticipation(),
            'source_result_label' => $grid->source->resultLabel(),
            'source_needs_describing' => $grid->source->needsToBeDescribed(),
            'suggested_title' => $grid->instrument->title,
            'mode' => $mapping->mode,
            'result_mode' => $mapping->resultMode,
            'instrument_id' => $mapping->instrumentId,
            'instrument_attributes' => $mapping->instrumentAttributes,
            'overall_domains' => $mapping->overallDomains,
            'overall_item_id' => $mapping->overallItemId,
            'groups' => $groups,
            'reconciliation' => $this->reconciliation($grid, $groups),
            'items' => $items,
            'students' => $students,
            'counts' => [
                ...$this->counts($grid, $students, $items),
                // Identified in the file = to import + left out (former students
                // that cannot take scores) + ignored + still unresolved.
                'left_out' => count($blocked),
                'to_import' => max(0, count(array_filter($students, fn (array $row): bool => $row['status'] === MatchSourceStudents::STATUS_MATCHED)) - count($blocked)),
            ],
            'issues' => $issues,
            // Rows of students who no longer attend and whose exit is not proven
            // to come after this instrument (E09). Listed, never an error: the
            // teacher confirms leaving them out, or authorizes them on the class
            // page and reloads. Separate from `students`, which are the rows
            // that will be imported.
            'blocked_students' => $blocked,
            'can_confirm' => $blocking === [],
            'eligible_instruments' => $this->eligibleInstruments($class),
        ];
    }

    /**
     * The matched rows that cannot be imported, student by student with the
     * reason (`FindBlockedStudents`, the same rule the importer applies).
     *
     * @param  list<array<string, mixed>>  $students
     * @return list<array<string, mixed>>
     */
    protected function blocked(array $students, ?CarbonInterface $appliedOn): array
    {
        $matched = [];
        $names = [];

        foreach ($students as $row) {
            if ($row['status'] === MatchSourceStudents::STATUS_MATCHED && $row['enrollment_id'] !== null) {
                $matched[$row['source_key']] = (int) $row['enrollment_id'];
                $names[$row['source_key']] = $row['display_name'];
            }
        }

        return array_map(
            fn (array $blocked): array => [...$blocked, 'display_name' => $names[$blocked['source_key']] ?? null],
            $this->blockedStudents->for($matched, $appliedOn),
        );
    }

    /**
     * Questions, with whatever cotação has been decided so far and what the
     * source itself said. A null `points_possible` is shown as undecided rather
     * than as a zero — the wizard has to be able to say «não está definido».
     *
     * @return list<array<string, mixed>>
     */
    protected function items(CanonicalCorrectionGrid $grid, ImportMapping $mapping, ?Instrument $instrument): array
    {
        return array_map(function (CanonicalItem $item) use ($mapping, $instrument): array {
            // An empty or non-numeric value is «not decided yet», exactly as
            // ImportCorrectionGrid::pointsFor reads it: preview and confirmation
            // must agree on which cotação a question has, so an empty field from
            // the client falls back to the file's own cotação.
            $chosen = $mapping->points[$item->sourceKey] ?? null;

            if (! is_string($chosen) || $chosen === '' || ! is_numeric($chosen)) {
                $chosen = null;
            }

            $mappedId = $mapping->items[$item->sourceKey] ?? null;

            // Associating with an existing instrument: the cotação already
            // configured in Lapispro wins, and is shown so the teacher sees which
            // number is going to be used (§24).
            $existingPoints = null;

            if ($instrument !== null && $mappedId !== null) {
                $existingPoints = $instrument->items->firstWhere('id', (int) $mappedId)?->points_possible;
            }

            return [
                'source_key' => $item->sourceKey,
                'sequence' => $item->sequence,
                // The section the file puts this question in, so the review can
                // draw the questions under their group and a subtotal after them.
                'group_source_key' => $item->groupSourceKey,
                'code' => $item->code,
                'label' => $item->label,
                'question_text' => $item->questionText,
                'answer_key' => $item->answerKey,
                'external_id' => $item->externalId,
                'source_points' => $item->pointsPossible,
                'points' => $existingPoints !== null ? (string) $existingPoints : ($chosen ?? $item->pointsPossible),
                'points_locked' => $existingPoints !== null,
                'instrument_item_id' => $mappedId === null ? null : (int) $mappedId,
                'domains' => $mapping->domains[$item->sourceKey] ?? [],
            ];
        }, $grid->items);
    }

    /**
     * What the questions would be worth once the teacher's cotação is applied —
     * shown beside the platform's own score so the two can be compared.
     *
     * They are different things and the interface says so. Plickers weights
     * every question equally; the moment a teacher gives one question three
     * points and another one, the two numbers legitimately part ways. That is
     * not an error and is never presented as one (§14).
     *
     * The denominator counts only questions this student was actually judged on.
     * An unanswered question is not a zero, so it does not silently drag the
     * percentage down — the same rule the engine keeps everywhere else.
     *
     * @param  list<array<string, mixed>>  $students
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    protected function withLapisResult(array $students, CanonicalCorrectionGrid $grid, array $items): array
    {
        $points = [];

        foreach ($items as $item) {
            $value = $item['points'];

            if (is_string($value) && $value !== '' && is_numeric($value)) {
                $points[$item['source_key']] = $value;
            }
        }

        return array_map(function (array $student) use ($grid, $points): array {
            $earned = '0';
            $possible = '0';
            $judged = 0;

            foreach ($grid->resultsForStudent($student['source_key']) as $result) {
                $worth = $points[$result->itemSourceKey] ?? null;

                // Judged either way: a right/wrong verdict that the cotação turns
                // into a mark, or a mark the source stated outright.
                if ($worth === null || ($result->isCorrect === null && $result->pointsEarned === null)) {
                    continue;
                }

                $judged++;
                $possible = Bc::add($possible, Bc::of($worth));
                $earned = Bc::add($earned, Bc::of($result->resolvedAgainst($worth)->pointsEarned ?? '0'));
            }

            // No cotação decided yet, or nothing judged: no Lapispro result to show.
            // Deliberately null rather than 0 — the distinction the whole feature
            // is built on.
            $student['lapis_percentage'] = ($judged === 0 || Bc::isZero($possible))
                ? null
                : Bc::round(Bc::mul(Bc::div($earned, $possible), '100'), 1, 'half_up');

            return $student;
        }, $students);
    }

    /**
     * Every mark of every student, question by question, with the subtotal of
     * each section and the total — the grid the teacher is about to confirm,
     * shown before anything is written.
     *
     * A count of questions and a percentage are not a review. A teacher
     * confirming an import has to be able to find a student, read the seventeen
     * numbers against the paper and only then press the button; and what they
     * read here is exactly what the grid will hold afterwards, because both come
     * from the same results and the same cotações.
     *
     * A question without a mark is null and shown as a blank, never as a zero; a
     * section with a blank has no subtotal, and a student with a blank section
     * has no total (GroupResultItem::sum).
     *
     * @param  list<array<string, mixed>>  $students
     * @param  list<array<string, mixed>>  $items
     * @param  list<array<string, mixed>>  $groups
     * @return list<array<string, mixed>>
     */
    protected function withQuestionMarks(array $students, CanonicalCorrectionGrid $grid, array $items, array $groups): array
    {
        $points = [];

        foreach ($items as $item) {
            $value = $item['points'];

            if (is_string($value) && $value !== '' && is_numeric($value)) {
                $points[$item['source_key']] = $value;
            }
        }

        $questionsOf = [];

        foreach ($grid->items as $item) {
            if ($item->groupSourceKey !== null) {
                $questionsOf[$item->groupSourceKey][] = $item->sourceKey;
            }
        }

        $allQuestions = array_map(fn (CanonicalItem $item): string => $item->sourceKey, $grid->items);

        return array_map(function (array $student) use ($grid, $points, $groups, $questionsOf, $allQuestions): array {
            $marks = array_fill_keys($allQuestions, null);

            foreach ($grid->resultsForStudent($student['source_key']) as $result) {
                $worth = $points[$result->itemSourceKey] ?? null;

                // The mark the file states, or the one a right/wrong verdict
                // turns into once the question is worth something.
                $mark = $worth === null ? $result->pointsEarned : $result->resolvedAgainst($worth)->pointsEarned;

                $marks[$result->itemSourceKey] = $mark === null ? null : GroupResultItem::points($mark);
            }

            $perGroup = [];

            foreach ($groups as $group) {
                $earned = GroupResultItem::sum($marks, $questionsOf[$group['source_key']] ?? []);

                $perGroup[] = [
                    'source_key' => $group['source_key'],
                    'label' => $group['label'],
                    'earned' => $earned === null ? null : GroupResultItem::points($earned),
                    'possible' => $group['points_possible'],
                ];
            }

            $total = GroupResultItem::sum($marks, $allQuestions);

            $student['marks'] = $marks;
            $student['group_results'] = $perGroup;
            $student['lapis_total'] = $total === null ? null : GroupResultItem::points($total);

            return $student;
        }, $students);
    }

    /**
     * The sections of the test, with what each is worth and where the teacher
     * has said it counts.
     *
     * The cotação is the sum of the section's own questions, exactly as the
     * source declares them — never a share of the total, never inferred. The
     * domain is empty until a person chooses one: a group named «GRUPO III» has
     * said nothing about curriculum (§4).
     *
     * @return list<array<string, mixed>>
     */
    protected function groups(CanonicalCorrectionGrid $grid, ImportMapping $mapping): array
    {
        $rows = [];

        foreach ($grid->groups as $group) {
            $maximum = '0';
            $questions = 0;

            foreach ($grid->items as $item) {
                if ($item->groupSourceKey !== $group->sourceKey) {
                    continue;
                }

                $questions++;

                if ($item->pointsPossible !== null) {
                    $maximum = Bc::add($maximum, Bc::of($item->pointsPossible));
                }
            }

            $rows[] = [
                'source_key' => $group->sourceKey,
                'sequence' => $group->sequence,
                'label' => $group->label,
                'questions' => $questions,
                'points_possible' => GroupResultItem::points($maximum),
                'domains' => $mapping->domainsForGroup($group->sourceKey),
            ];
        }

        return $rows;
    }

    /**
     * What each student scored in each section — the number the grouped import
     * would record, shown before anything is written.
     *
     * A section with any unmarked question shows «—» rather than a partial sum,
     * because a partial sum is a lower score wearing a complete one's clothes.
     *
     * @param  list<array<string, mixed>>  $students
     * @param  list<array<string, mixed>>  $groups
     * @return list<array<string, mixed>>
     */
    protected function withGroupResults(array $students, CanonicalCorrectionGrid $grid, array $groups): array
    {
        $questionsOf = [];

        foreach ($grid->items as $item) {
            if ($item->groupSourceKey !== null) {
                $questionsOf[$item->groupSourceKey][] = $item->sourceKey;
            }
        }

        return array_map(function (array $student) use ($grid, $groups, $questionsOf): array {
            $marks = [];

            foreach ($grid->resultsForStudent($student['source_key']) as $result) {
                $marks[$result->itemSourceKey] = $result->pointsEarned;
            }

            $perGroup = [];
            $overall = '0';
            $complete = true;

            foreach ($groups as $group) {
                $earned = GroupResultItem::sum($marks, $questionsOf[$group['source_key']] ?? []);

                $perGroup[] = [
                    'source_key' => $group['source_key'],
                    'label' => $group['label'],
                    'earned' => $earned,
                    'possible' => $group['points_possible'],
                ];

                if ($earned === null) {
                    $complete = false;

                    continue;
                }

                $overall = Bc::add($overall, Bc::of($earned));
            }

            $student['group_results'] = $perGroup;
            $student['lapis_total'] = $complete ? GroupResultItem::points($overall) : null;

            // The percentage the instrument would produce, for the review
            // screen. The engine draws its own; this is a preview of it.
            $possible = '0';

            foreach ($groups as $group) {
                $possible = Bc::add($possible, Bc::of($group['points_possible']));
            }

            $student['lapis_percentage'] = ($complete && ! Bc::isZero($possible))
                ? Bc::round(Bc::mul(Bc::div($overall, $possible), '100'), 1, 'half_up')
                : null;

            return $student;
        }, $students);
    }

    /**
     * Where Lapispro and the source disagree, and by how much.
     *
     * Two checks the file makes possible: the sections' cotações against the
     * total the export declares, and each student's marks against the total the
     * export computed for them. A disagreement is REPORTED and never resolved —
     * the source total is provenance, and CalculationEngine stays sovereign
     * (§27, §28).
     *
     * A cent of rounding is not a disagreement. Intuitivo itself writes 3.33 and
     * 1.67, so sums land a hundredth away from each other legitimately; the
     * tolerance is one cent, which is the precision the file itself uses.
     *
     * @param  list<array<string, mixed>>  $groups
     * @return array<string, mixed>
     */
    protected function reconciliation(CanonicalCorrectionGrid $grid, array $groups): array
    {
        if ($groups === []) {
            return ['applicable' => false];
        }

        $sumOfGroups = '0';

        foreach ($groups as $group) {
            $sumOfGroups = Bc::add($sumOfGroups, Bc::of($group['points_possible']));
        }

        $declared = $grid->instrument->sourceTotal;
        $maximumAgrees = $declared === null
            || Bc::compare(Bc::round(Bc::sub($sumOfGroups, Bc::of($declared)), 4, 'half_up'), '0') === 0;

        $studentsDisagreeing = 0;

        foreach ($grid->students as $student) {
            if ($student->sourceScore === null) {
                continue;
            }

            $sum = '0';
            $complete = true;

            foreach ($grid->resultsForStudent($student->sourceKey) as $result) {
                if ($result->pointsEarned === null) {
                    $complete = false;

                    break;
                }

                $sum = Bc::add($sum, Bc::of($result->pointsEarned));
            }

            if (! $complete) {
                continue;
            }

            $difference = Bc::sub(Bc::of($sum), Bc::of($student->sourceScore));

            if (Bc::compare($this->absolute($difference), Bc::of(self::TOLERANCE)) > 0) {
                $studentsDisagreeing++;
            }
        }

        return [
            'applicable' => true,
            'groups_total' => GroupResultItem::points($sumOfGroups),
            'source_total' => $declared,
            'maximum_agrees' => $maximumAgrees,
            'students_disagreeing' => $studentsDisagreeing,
        ];
    }

    /**
     * @param  numeric-string  $value
     * @return numeric-string
     */
    protected function absolute(string $value): string
    {
        return Bc::compare($value, '0') < 0 ? Bc::sub('0', $value) : $value;
    }

    /**
     * The same number, in the simple mode: what the platform said.
     *
     * There is no arithmetic to disagree about here — the classification was
     * decided on the platform and Lapispro records it, so the two columns of the
     * review screen agree by construction. It is still computed rather than
     * copied, because on an existing instrument the result lands on an item with
     * its own cotação, and this is where that would show if it ever failed to
     * round-trip.
     *
     * Null stays null the whole way down: no score, or no participation, means
     * no result — never a zero (§3).
     *
     * @param  list<array<string, mixed>>  $students
     * @return list<array<string, mixed>>
     */
    protected function withOverallResult(array $students, CanonicalCorrectionGrid $grid, ImportMapping $mapping, ?Instrument $instrument): array
    {
        $possible = OverallResultItem::POINTS_POSSIBLE;

        if (! $mapping->createsInstrument()) {
            $target = $instrument?->items->firstWhere('id', $mapping->overallItemId);
            $possible = $target === null ? null : (string) $target->points_possible;
        }

        $fromSource = [];
        $scale = OverallSourceScale::of($grid, $mapping);

        foreach ($grid->students as $student) {
            $fromSource[$student->sourceKey] = [$scale->percentOf($student), $student->answeredNothing()];
        }

        return array_map(function (array $student) use ($fromSource, $possible): array {
            [$percent, $answeredNothing] = $fromSource[$student['source_key']] ?? [null, false];

            if ($percent === null || $answeredNothing || $possible === null || Bc::isZero(Bc::of($possible))) {
                $student['lapis_percentage'] = null;

                return $student;
            }

            $student['lapis_percentage'] = Bc::round(
                Bc::mul(Bc::div(Bc::of(OverallResultItem::earned($percent, $possible)), Bc::of($possible)), '100'),
                1,
                'half_up',
            );

            return $student;
        }, $students);
    }

    /**
     * @param  list<array<string, mixed>>  $students
     * @param  list<array<string, mixed>>  $items
     * @return array<string, int>
     */
    protected function counts(CanonicalCorrectionGrid $grid, array $students, array $items): array
    {
        $judged = 0;
        $unresolved = 0;

        foreach ($grid->results as $result) {
            $result->isCorrect === null && $result->pointsEarned === null ? $unresolved++ : $judged++;
        }

        return [
            'students_in_file' => count($grid->students),
            'questions' => count($items),
            'responses' => count($grid->results),
            'responses_judged' => $judged,
            'responses_unresolved' => $unresolved,
            'matched' => count(array_filter($students, fn (array $row): bool => $row['status'] === MatchSourceStudents::STATUS_MATCHED)),
            'ambiguous' => count(array_filter($students, fn (array $row): bool => $row['status'] === MatchSourceStudents::STATUS_AMBIGUOUS)),
            'unmatched' => count(array_filter($students, fn (array $row): bool => $row['status'] === MatchSourceStudents::STATUS_UNMATCHED)),
            'ignored' => count(array_filter($students, fn (array $row): bool => $row['status'] === MatchSourceStudents::STATUS_IGNORED)),
            'non_participants' => count(array_filter($students, fn (array $row): bool => $row['participated'] === false)),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $students
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    protected function issues(CanonicalCorrectionGrid $grid, ImportMapping $mapping, array $students, array $items, SchoolClass $class, ?Instrument $instrument): array
    {
        // Whatever the parser already said about the file itself, minus the
        // cotação complaint — that one is answered by the wizard, so repeating
        // it after the teacher has answered it would be noise.
        $issues = array_values(array_filter(
            $grid->issues,
            fn (ImportIssue $issue): bool => $issue->code !== IssueCode::MissingPoints,
        ));

        $issues = array_map(fn (ImportIssue $issue): array => $issue->toArray(), $issues);

        $undecided = count(array_filter(
            $students,
            fn (array $row): bool => in_array($row['status'], [MatchSourceStudents::STATUS_AMBIGUOUS, MatchSourceStudents::STATUS_UNMATCHED], true),
        ));

        if ($undecided > 0) {
            $issues[] = ImportIssue::make(
                IssueCode::UnknownStudent,
                'Há alunos do ficheiro por corresponder. Escolha o aluno ou marque a linha como ignorada.',
                ['students' => $undecided],
                IssueSeverity::Error,
            )->toArray();
        }

        foreach ($this->configurationIssues($grid, $mapping, $items, $instrument) as $issue) {
            $issues[] = $issue;
        }

        foreach ($this->reconciliationIssues($grid, $mapping) as $issue) {
            $issues[] = $issue;
        }

        foreach ($this->applicabilityIssues($grid, $mapping, $class, $instrument) as $issue) {
            $issues[] = $issue;
        }

        foreach ($this->missingFromFile($students, $class, $mapping, $instrument) as $issue) {
            $issues[] = $issue;
        }

        foreach ($this->outOfRangeIssues($grid, $mapping, $instrument) as $issue) {
            $issues[] = $issue;
        }

        return $issues;
    }

    /**
     * The marks the confirmation would refuse (RecordScores): above the question's cotação, or
     * negative outside a deduction (a bonus question with cotação 0). Said here, one per cell, with
     * the row and the student, so the teacher corrects the file before confirming instead of
     * finding out at the last step. Only for marks that land on the questions of an existing
     * element — those are the ones whose range is already known.
     *
     * @return list<array<string, mixed>>
     */
    protected function outOfRangeIssues(CanonicalCorrectionGrid $grid, ImportMapping $mapping, ?Instrument $instrument): array
    {
        if ($instrument === null || $mapping->createsInstrument() || $mapping->importsOverallResult() || $mapping->importsGroupResults()) {
            return [];
        }

        $issues = [];

        foreach ($grid->results as $result) {
            if ($result->isCorrect !== null || ! is_numeric($result->pointsEarned) || $mapping->enrollmentFor($result->studentSourceKey) === null) {
                continue;
            }

            $itemId = $mapping->items[$result->itemSourceKey] ?? null;
            $item = $itemId === null ? null : $instrument->items->firstWhere('id', (int) $itemId);

            if (! $item instanceof InstrumentItem) {
                continue;
            }

            $earned = (float) $result->pointsEarned;
            $student = $grid->student($result->studentSourceKey);
            $row = preg_match('/(\d+)$/', $result->studentSourceKey, $match) === 1 ? $match[1] : null;
            $who = trim(($row !== null ? (string) __('Linha :row', ['row' => $row]).', ' : '').($student->displayName ?? ''), ', ');
            $value = $this->decimal((string) $result->pointsEarned);

            $problem = match (true) {
                $earned < 0 && ! $item->takesNegativeMarks() => (string) __('a nota :value na questão :code é inferior a 0. Só uma questão de bónus com cotação 0 aceita valores negativos.', ['value' => $value, 'code' => $item->code]),
                $item->points_possible !== null && $earned > (float) $item->points_possible => (string) __('a nota :value na questão :code excede a cotação máxima (:max).', ['value' => $value, 'code' => $item->code, 'max' => $this->decimal((string) $item->points_possible)]),
                default => null,
            };

            if ($problem !== null) {
                $issues[] = ImportIssue::make(
                    IssueCode::ScoreOutOfRange,
                    $who.': '.$problem.' '.(string) __('Corrija o ficheiro e volte a carregá-lo.'),
                    ['student' => $result->studentSourceKey, 'item' => $result->itemSourceKey],
                )->toArray();
            }
        }

        return $issues;
    }

    /**
     * What is still missing, named field by field.
     *
     * A single «falta preencher a configuração» tells a teacher that something
     * is wrong and nothing about what, which is how they end up staring at a
     * grey button with every visible field filled in. Each message here points
     * at one control (§11).
     *
     * Nothing about cotações or question structure is ever asked for in the
     * simple mode. The platform already produced the classification; demanding
     * twenty cotações before Lapispro will accept a number it is not going to use
     * would be the whole problem this rewrite exists to remove.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    protected function configurationIssues(CanonicalCorrectionGrid $grid, ImportMapping $mapping, array $items, ?Instrument $instrument): array
    {
        $issues = [];
        $overall = $mapping->importsOverallResult();

        // Points out of a maximum the file does not state (or states twice,
        // differently): said here, at once, and it blocks — the confirmation
        // refuses the same file with the same sentence (§5).
        $scale = $overall ? OverallSourceScale::of($grid, $mapping) : null;
        $refusal = $scale?->refusal();

        if ($refusal !== null) {
            $issues[] = ImportIssue::make(
                IssueCode::UnknownSourceScale,
                $refusal,
                ['field' => 'result_mode'],
            )->toArray();

            return $issues;
        }

        // 40 in the file and 80 % on this screen is right, and should be
        // explained rather than discovered.
        $maximum = $scale?->maximum;

        if ($scale !== null && $maximum !== null && $scale->converts()) {
            $issues[] = ImportIssue::make(
                IssueCode::ConvertedSourceScale,
                (string) __('O total desta ficha é de :maximum pontos. O total de cada aluno é convertido em percentagem (por exemplo, :half em :maximum dá 50 %).', [
                    'maximum' => $this->decimal($maximum),
                    'half' => $this->decimal(Bc::div($maximum, '2')),
                ]),
                ['source_total' => $this->decimal($maximum)],
            )->toArray();
        }

        // A property of the file, not of the teacher's decisions, so it is worth
        // saying at once rather than at the last step: this export carries no
        // classification for anybody, and the simple mode has nothing to import.
        //
        // Unless the parser already said something more specific. A spreadsheet
        // whose result column has not been given a maximum has no percentages
        // YET, which is not the same as carrying none — telling the teacher
        // their file has no classifications when it plainly does would send them
        // looking for the wrong problem.
        if ($overall && ! $this->carriesOverallResults($grid, $mapping) && $grid->errors() === []) {
            $issues[] = ImportIssue::make(
                IssueCode::UnsupportedStructure,
                'Este ficheiro não traz uma classificação por aluno. Ative «Importar também o detalhe das perguntas» para importar a correção pergunta a pergunta.',
                ['field' => 'result_mode'],
            )->toArray();

            return $issues;
        }

        if ($mapping->createsInstrument()) {
            $fields = [
                'title' => 'Indique a designação da avaliação.',
                'applied_on' => 'Indique a data de aplicação.',
                'instrument_type_id' => 'Selecione o tipo de avaliação.',
                'academic_period_id' => 'Selecione o período a que esta avaliação pertence.',
            ];

            foreach ($fields as $key => $message) {
                $value = $mapping->instrumentAttributes[$key] ?? null;

                if ($value === null || $value === '') {
                    $issues[] = ImportIssue::make(IssueCode::UnsupportedStructure, $message, ['field' => $key])->toArray();
                }
            }

            // Only when it counts. An item with no allocation enters no domain,
            // which the model allows (§4.3) and which is harmless for an
            // instrument that does not enter the calculation at all. A
            // diagnostic instrument never counts, whatever the mapping
            // carries — this mirrors the effective flag InstrumentEligibility
            // resolves, so the preview never asks for a domain the import
            // itself will end up storing as not counting.
            $counts = ($mapping->instrumentAttributes['purpose'] ?? null) !== InstrumentEligibility::DIAGNOSTIC
                && (bool) ($mapping->instrumentAttributes['counts_toward_classification'] ?? false);

            if ($overall) {
                if ($counts && ! $mapping->overallDomainIsDecided()) {
                    $issues[] = ImportIssue::make(
                        IssueCode::UnsupportedStructure,
                        'Selecione o domínio avaliado. É ele que diz para onde conta este resultado.',
                        ['field' => 'overall_domains'],
                    )->toArray();
                }

                return $issues;
            }

            if ($mapping->importsGroupResults()) {
                $withoutDomain = [];

                foreach ($grid->groups as $group) {
                    if ($mapping->domainsForGroup($group->sourceKey) === []) {
                        $withoutDomain[] = $group->label ?? $group->sourceKey;
                    }
                }

                if ($counts && $withoutDomain !== []) {
                    $issues[] = ImportIssue::make(
                        IssueCode::UnsupportedStructure,
                        count($withoutDomain) === 1
                            ? 'Indique o domínio avaliado por «'.$withoutDomain[0].'».'
                            : 'Indique o domínio avaliado por: '.implode(', ', $withoutDomain).'.',
                        ['field' => 'group_domains', 'groups' => count($withoutDomain)],
                    )->toArray();
                }

                return $issues;
            }
        } else {
            if ($mapping->importsGroupResults()) {
                // Grouped results build their own structure; laying them onto
                // somebody else's instrument would mean guessing which of its
                // questions each group corresponds to.
                $issues[] = ImportIssue::make(
                    IssueCode::UnsupportedStructure,
                    'Os resultados por grupos só podem criar uma avaliação nova. Para uma avaliação existente, use o resultado global ou o detalhe das perguntas.',
                    ['field' => 'result_mode'],
                )->toArray();

                return $issues;
            }

            if ($instrument === null) {
                $issues[] = ImportIssue::make(
                    IssueCode::UnsupportedStructure,
                    'Escolha a avaliação a que os resultados se destinam.',
                    ['field' => 'instrument_id'],
                )->toArray();

                return $issues;
            }

            if ($overall) {
                if ($mapping->overallItemId === null) {
                    $issues[] = ImportIssue::make(
                        IssueCode::UnsupportedStructure,
                        'Indique qual a pergunta da avaliação que recebe o resultado global.',
                        ['field' => 'overall_item_id'],
                    )->toArray();
                }

                return $issues;
            }

            $unmapped = count(array_filter($items, fn (array $item): bool => $item['instrument_item_id'] === null));

            if ($unmapped > 0) {
                $issues[] = ImportIssue::make(
                    IssueCode::UnmappedItem,
                    trans_choice(
                        '{1}Há 1 pergunta do ficheiro por associar a uma pergunta da avaliação.|[2,*]Há :count perguntas do ficheiro por associar às perguntas da avaliação.',
                        $unmapped,
                        ['count' => $unmapped],
                    ),
                    ['questions' => $unmapped],
                    IssueSeverity::Error,
                )->toArray();
            }
        }

        // Detailed mode only, both ways in: the cotação is what turns an answer
        // into a mark, and nothing here invents one.
        $withoutPoints = count(array_filter($items, fn (array $item): bool => $item['points'] === null || $item['points'] === ''));

        if ($withoutPoints > 0) {
            $issues[] = ImportIssue::make(
                IssueCode::MissingPoints,
                trans_choice(
                    '{1}Existe 1 pergunta sem cotação.|[2,*]Existem :count perguntas sem cotação.',
                    $withoutPoints,
                    ['count' => $withoutPoints],
                ),
                ['questions' => $withoutPoints],
            )->toArray();
        }

        return $issues;
    }

    /**
     * Where Lapispro and the source disagree, said out loud.
     *
     * Never resolved silently and never allowed to change a mark: the source
     * total is provenance, Lapispro computes its own, and a source that weights its
     * questions differently will legitimately disagree (§27, §28). So these are
     * warnings the teacher accepts knowingly, not errors that block.
     *
     * @return list<array<string, mixed>>
     */
    protected function reconciliationIssues(CanonicalCorrectionGrid $grid, ImportMapping $mapping): array
    {
        if (! $mapping->importsGroupResults() || $grid->groups === []) {
            return [];
        }

        $reconciliation = $this->reconciliation($grid, $this->groups($grid, $mapping));
        $issues = [];

        if ($reconciliation['maximum_agrees'] === false) {
            $issues[] = ImportIssue::make(
                IssueCode::SourceTotalMismatch,
                'As cotações dos grupos somam '.$reconciliation['groups_total']
                    .', mas o ficheiro declara um total de '.$reconciliation['source_total']
                    .'. O Lapispro usa a soma dos grupos.',
                ['groups_total' => $reconciliation['groups_total'], 'source_total' => $reconciliation['source_total']],
            )->toArray();
        }

        if ($reconciliation['students_disagreeing'] > 0) {
            $issues[] = ImportIssue::make(
                IssueCode::SourceTotalMismatch,
                trans_choice(
                    '{1}Há 1 aluno cujo total no ficheiro não bate certo com as suas próprias classificações.'
                        .'|[2,*]Há :count alunos cujo total no ficheiro não bate certo com as suas próprias classificações.',
                    $reconciliation['students_disagreeing'],
                    ['count' => $reconciliation['students_disagreeing']],
                ),
                ['students' => $reconciliation['students_disagreeing']],
            )->toArray();
        }

        return $issues;
    }

    /**
     * Cells where the grid records a state — «ausente», «dispensado»… — and the
     * file carries a mark. The confirmation keeps the state; this says so
     * before the teacher confirms, in a sentence of its own, rather than
     * folding it into the count of mark conflicts. Never blocks: keeping what
     * the teacher recorded is the safe outcome, and the rest of the file still
     * imports.
     *
     * @return list<array<string, mixed>>
     */
    protected function keptStateIssues(CorrectionImport $import): array
    {
        $kept = $this->importer->statesKeptBy($import);

        if ($kept === []) {
            return [];
        }

        $states = [];

        foreach ($kept as $cell) {
            $state = ResultState::tryFrom($cell['result_state']);
            $states[$cell['result_state']] = mb_strtolower($state?->label() ?? $cell['result_state']);
        }

        return [ImportIssue::make(
            IssueCode::StateKept,
            trans_choice(
                '{1}1 célula tem um estado registado na grelha (:states) e o ficheiro traz uma nota. Mantém-se o estado registado. Para importar a nota, limpe primeiro o estado na grelha e volte a importar.'
                    .'|[2,*]:count células têm um estado registado na grelha (:states) e o ficheiro traz uma nota. Mantêm-se os estados registados. Para importar as notas, limpe primeiro os estados na grelha e volte a importar.',
                count($kept),
                ['count' => count($kept), 'states' => implode(', ', $states)],
            ),
            ['cells' => count($kept)],
        )->toArray()];
    }

    /**
     * A number as a teacher writes it: «50», «12,5». For sentences only.
     */
    protected function decimal(string $value): string
    {
        $value = str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;

        return str_replace('.', ',', $value);
    }

    /**
     * Whether the export states a classification for anybody at all. One is
     * enough — a class where only two students sat the test is an ordinary
     * class, not a broken file.
     */
    protected function carriesOverallResults(CanonicalCorrectionGrid $grid, ImportMapping $mapping): bool
    {
        $scale = OverallSourceScale::of($grid, $mapping);

        foreach ($grid->students as $student) {
            if ($scale->percentOf($student) !== null && ! $student->answeredNothing()) {
                return true;
            }
        }

        return false;
    }

    /**
     * A student the instrument does not apply to — one who joined after it was
     * applied, or left before — carrying a result in the file. Never discarded
     * silently: the file says something the calendar says is impossible, and the
     * teacher should see the contradiction rather than have it resolved for them
     * (§22).
     *
     * @return list<array<string, mixed>>
     */
    protected function applicabilityIssues(CanonicalCorrectionGrid $grid, ImportMapping $mapping, SchoolClass $class, ?Instrument $instrument): array
    {
        $appliedOn = $this->appliedOn($mapping, $instrument);

        if ($appliedOn === null) {
            return [];
        }

        // NOT routed through ClassCohort::for(): this is a keyBy lookup map
        // for enrolment ids already chosen by MatchSourceStudents, not a
        // cohort — the filtering to attending-only already happened there.
        $enrollments = $class->enrollments()->get()->keyBy('id');
        // A13: a mesma regra do motor — também a não frequência da disciplina, não só as datas.
        $windows = ClassCohort::windowsFor($enrollments->keys()->map(fn ($id): int => (int) $id));
        $affected = 0;
        /** @var array<string, true> $reasons */
        $reasons = [];

        foreach ($grid->students as $student) {
            $enrollmentId = $mapping->enrollmentFor($student->sourceKey);

            // Only a row that actually carries answers can contradict the date.
            // A student who took no part contradicts nothing.
            if ($enrollmentId === null || $student->answeredNothing()) {
                continue;
            }

            $enrollment = $enrollments->get($enrollmentId);

            if ($enrollment === null) {
                continue;
            }

            $reason = NotApplicableReason::forDates(
                $enrollment->enrolled_on,
                $enrollment->left_on,
                ClassResultsCalculator::plainNonAttendanceWindows($windows, (int) $enrollment->getKey()),
                $appliedOn,
            );

            if ($reason !== null) {
                $affected++;
                $reasons[$reason->value] = true;
            }
        }

        if ($affected === 0) {
            return [];
        }

        $why = [
            NotApplicableReason::LateEntry->value => 'entrada posterior',
            NotApplicableReason::Left->value => 'saída anterior',
            NotApplicableReason::NotAttending->value => 'não frequência da disciplina',
        ];
        $listed = array_values(array_intersect_key($why, $reasons));
        $last = array_pop($listed);
        $causes = $listed === [] ? $last : implode(', ', $listed).' ou '.$last;

        return [ImportIssue::make(
            IssueCode::NotApplicableStudent,
            'O ficheiro traz resultados para alunos a quem este elemento de avaliação não é aplicável na data indicada ('.$causes.'). Confirme a data ou a correspondência.',
            ['students' => $affected],
        )->toArray()];
    }

    /**
     * The date the grid refers to: an existing instrument states its own; a new
     * one only has the one the teacher has typed so far, which may still be
     * empty (null).
     */
    protected function appliedOn(ImportMapping $mapping, ?Instrument $instrument): ?CarbonInterface
    {
        if ($instrument !== null) {
            return $instrument->applied_on;
        }

        $chosenDate = $mapping->instrumentAttributes['applied_on'] ?? null;

        return is_string($chosenDate) && $chosenDate !== '' ? Carbon::parse($chosenDate) : null;
    }

    /**
     * How many students of the class have results in the file and how many do
     * not. Informative only: the ones without stay unassessed — the grid belongs
     * to the class and the instrument, not to the file, so the teacher fills
     * them in there. Never a zero, never an absence (§21).
     *
     * The universe is the students the instrument APPLIES to on its date: the
     * attending cohort on that date (the same one MatchSourceStudents pairs
     * against) and inside the enrolment window (InstrumentCompleteness::
     * isWithinEnrolment). Someone who left before the date, or arrived after it, was
     * never expected to have a result and is not «sem resultados».
     *
     * Without a known date (no instrument chosen and no date typed yet) the
     * universe is the whole class — the same fallback MatchSourceStudents uses
     * (`all()`), so the two always count the same students.
     *
     * @param  list<array<string, mixed>>  $students
     * @return list<array<string, mixed>>
     */
    protected function missingFromFile(array $students, SchoolClass $class, ImportMapping $mapping, ?Instrument $instrument): array
    {
        $appliedOn = $this->appliedOn($mapping, $instrument);

        $cohort = ClassCohort::for($class, $appliedOn?->toDateString());

        $applicable = ($appliedOn === null ? $cohort->all() : $cohort->attending())
            ->filter(fn (Enrollment $enrollment): bool => $appliedOn === null || InstrumentCompleteness::isWithinEnrolment($enrollment, $appliedOn))
            ->map(fn (Enrollment $enrollment): int => (int) $enrollment->getKey())
            ->all();

        // Rows the teacher ignored have no enrolment and so never count.
        $paired = [];

        foreach ($students as $row) {
            $enrollmentId = $row['enrollment_id'] ?? null;

            if ($enrollmentId !== null && in_array((int) $enrollmentId, $applicable, true)) {
                $paired[(int) $enrollmentId] = true;
            }
        }

        $withResults = count($paired);
        $missing = count($applicable) - $withResults;

        if ($missing <= 0) {
            return [];
        }

        return [ImportIssue::make(
            IssueCode::StudentMissingFromSource,
            sprintf(
                '%d %s com resultados para importar. %d %s da turma sem resultados neste ficheiro. Poderá preencher as respetivas classificações na grelha de correção.',
                $withResults,
                $withResults === 1 ? 'aluno' : 'alunos',
                $missing,
                $missing === 1 ? 'aluno' : 'alunos',
            ),
            ['with_results' => $withResults, 'missing' => $missing],
        )->toArray()];
    }

    /**
     * Instruments this import could be attached to: this class's, in a state
     * where writing marks is allowed. A finished correction is deliberately not
     * offered — reopening it is an explicit act that happens elsewhere (§23).
     *
     * @return list<array<string, mixed>>
     */
    protected function eligibleInstruments(SchoolClass $class): array
    {
        $instruments = $class->instruments()
            ->whereIn('status', [InstrumentStatus::Prepared->value, InstrumentStatus::InCorrection->value])
            ->with(['items.group', 'academicPeriod'])
            ->orderByDesc('applied_on')
            ->get();

        $eligible = [];

        foreach ($instruments as $instrument) {
            $items = [];

            foreach ($instrument->items as $item) {
                $items[] = [
                    'id' => (int) $item->id,
                    'code' => $item->code,
                    'label' => $item->label,
                    // The group is what disambiguates two questions sharing a
                    // code, so the teacher can tell them apart in the dropdown
                    // (§24).
                    'group' => $item->group?->label,
                    'points_possible' => (string) $item->points_possible,
                ];
            }

            $eligible[] = [
                'id' => (int) $instrument->getKey(),
                'ulid' => $instrument->ulid,
                'title' => $instrument->title,
                'applied_on' => $instrument->applied_on->toDateString(),
                // The evaluation's own date and period, so the review step can
                // SHOW them instead of asking again. They belong to the
                // instrument and the file never gets a say in either (§18).
                'period' => $instrument->academicPeriod?->label,
                'status' => $instrument->status->value,
                'status_label' => $instrument->status->label(),
                'items' => $items,
            ];
        }

        return $eligible;
    }

    /**
     * Marks the file would change. Shown before anything is written, so
     * replacing a mark is always a choice rather than a discovery (§25).
     *
     * @return list<array{enrollment_id: int, instrument_item_id: int, current: string, incoming: string}>
     */
    public function conflicts(CorrectionImport $import): array
    {
        $mapping = ImportMapping::fromArray($import->mapping_snapshot);

        if ($mapping->createsInstrument() || $mapping->instrumentId === null) {
            return []; // A new instrument has nothing to disagree with.
        }

        $instrument = $import->schoolClass->instruments()->find($mapping->instrumentId);

        if ($instrument === null) {
            return [];
        }

        $grid = CanonicalCorrectionGridSnapshot::rehydrate($import->canonical_snapshot ?? []);

        // Marks only. A cell with a state and no mark («ausente»…) has nothing
        // to compare a number against; keptStateIssues() says what happens to
        // it. Reading its NULL as «» used to throw here (lapis-31, D1).
        $existing = StudentItemScore::query()
            ->where('instrument_id', $instrument->getKey())
            ->whereNotNull('points_earned')
            ->get(['enrollment_id', 'instrument_item_id', 'points_earned'])
            ->mapWithKeys(fn (StudentItemScore $score): array => [
                $score->enrollment_id.':'.$score->instrument_item_id => (string) $score->points_earned,
            ]);

        $conflicts = [];

        foreach ($grid->results as $result) {
            $enrollmentId = $mapping->enrollmentFor($result->studentSourceKey);
            $itemId = $mapping->items[$result->itemSourceKey] ?? null;
            $item = $grid->item($result->itemSourceKey);

            if ($enrollmentId === null || $itemId === null || $item === null
                || ($result->isCorrect === null && $result->pointsEarned === null)) {
                continue;
            }

            $points = $instrument->items->firstWhere('id', (int) $itemId)?->points_possible;

            if ($points === null) {
                continue;
            }

            $incoming = $result->resolvedAgainst((string) $points)->pointsEarned;
            $current = $existing->get($enrollmentId.':'.$itemId);

            if ($incoming === null || $current === null) {
                continue;
            }

            if (Bc::compare(Bc::of($current), Bc::of($incoming)) === 0) {
                continue;
            }

            $conflicts[] = [
                'enrollment_id' => (int) $enrollmentId,
                'instrument_item_id' => (int) $itemId,
                'current' => $current,
                'incoming' => $incoming,
            ];
        }

        return $conflicts;
    }
}
