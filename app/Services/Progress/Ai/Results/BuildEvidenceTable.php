<?php

namespace App\Services\Progress\Ai\Results;

use App\Models\CorrectionImport;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\StudentItemScore;
use App\Services\Assessment\InstrumentEligibility;
use App\Services\Assessment\InstrumentPointsSummary;
use App\Services\Assessment\ScaleProposalResolver;
use App\Support\Assessment\PercentageDisplay;

/**
 * The evidence behind a reading, as the teacher can check it: element by element
 * and question by question, with real names, dates and links.
 *
 * LOCAL ONLY. Nothing built here is part of a request to an engine — it carries
 * titles, designations, dates and identifiers on purpose, because it never
 * leaves the application.
 *
 * A LEARNING LIVES INSIDE ITS ELEMENT. There is no stable identity for a
 * learning yet, and two elements that write the same words are not thereby
 * assessing the same thing: they are two lines, each marked as such, and
 * nothing is said to have evolved from one to the other.
 *
 * TWO DATES, NEVER ONE. «Realizado» is the element's own date. The other is the
 * LAST time a mark of this student was saved — it is rewritten on every save,
 * and is not when the marks were first entered.
 */
class BuildEvidenceTable
{
    public function __construct(
        protected InstrumentPointsSummary $points,
        protected ScaleProposalResolver $proposals,
        protected InstrumentEligibility $eligibility,
    ) {}

    /**
     * @param  list<array{instrument: Instrument, moment: string}>  $entries  the applicable elements, oldest first
     * @param  list<array{result: string|null}>  $results  as the facts say them, same order
     * @param  array<int, array{ulid: string, name: string}>  $domains  domain id => its ulid and name
     * @param  list<string>  $domainUlids  the domains chosen; empty means all
     * @param  list<int>|null  $profileDomainIds  the domains of the class's profile version
     * @return array{elements: list<array<string, mixed>>, domains: list<array<string, mixed>>, learnings: list<array<string, mixed>>}
     */
    public function for(Enrollment $enrollment, array $entries, array $results, array $domains, array $domainUlids, ?array $profileDomainIds, ?Scale $scale, string $absenceMode): array
    {
        if ($entries === []) {
            return ['elements' => [], 'domains' => [], 'learnings' => []];
        }

        $ids = array_map(fn (array $entry): int => (int) $entry['instrument']->getKey(), $entries);
        $scores = StudentItemScore::query()
            ->where('enrollment_id', $enrollment->getKey())
            ->whereIn('instrument_id', $ids)
            ->get()
            ->keyBy('instrument_item_id')
            ->all();
        $questionTexts = CorrectionImport::query()
            ->whereIn('instrument_id', $ids)
            ->where('source', 'plickers')
            ->pluck('instrument_id')
            ->flip();

        $elements = [];
        $byDomain = [];
        $learnings = [];

        foreach ($entries as $index => $entry) {
            $instrument = $entry['instrument'];
            $diagnostic = $this->eligibility->isDiagnostic($instrument);
            $groupNames = $instrument->groups->pluck('label', 'id');
            $date = $instrument->applied_on->toDateString();
            $questions = [];
            $saved = null;
            $inDomain = [];
            $inLearning = [];

            foreach ($instrument->items as $item) {
                $score = $scores[$item->getKey()] ?? null;
                $state = $score->result_state ?? ResultState::Pending;
                $written = $score === null ? null : ($score->assessed_at ?? $score->updated_at);

                if ($written !== null && ($saved === null || $written->greaterThan($saved))) {
                    $saved = $written;
                }

                $allocated = $item->domainAllocations->pluck('domain_id')->map(fn ($id): int => (int) $id)->all();
                $designation = LearningDesignation::of($item, $groupNames->get($item->instrument_group_id), $questionTexts->has($instrument->getKey()));

                $questions[] = [
                    'code' => (string) $item->code,
                    'label' => trim((string) $item->label) === '' ? null : (string) $item->label,
                    'domains' => array_values(array_filter(array_map(fn (int $id): ?string => $domains[$id]['name'] ?? null, $allocated))),
                    'state' => $state->value,
                    // A marked zero is a result; every other state has no value at all.
                    'state_label' => $state->label(),
                    'points' => $state->carriesValue() ? $this->plain($score?->points_earned) : null,
                    'possible' => $this->plain($item->points_possible),
                    'bonus' => (bool) $item->is_bonus,
                ];

                // A diagnosis says where the student started, not what has been learnt.
                if ($diagnostic || $item->is_bonus) {
                    continue;
                }

                foreach ($allocated as $id) {
                    $inDomain[$id][] = $item;
                }

                if ($designation === null
                    || ($profileDomainIds !== null && $allocated !== [] && array_intersect($allocated, $profileDomainIds) === [])
                    || ($domainUlids !== [] && array_intersect($domainUlids, array_map(fn (int $id): string => $domains[$id]['ulid'] ?? '', $allocated)) === [])) {
                    continue;
                }

                $key = LearningDesignation::key($designation);
                $inLearning[$key]['name'] ??= $designation;
                $inLearning[$key]['items'][] = $item;

                foreach ($allocated as $id) {
                    $inLearning[$key]['domains'][$id] = true;
                }
            }

            foreach ($inDomain as $id => $items) {
                $this->occasion($byDomain[$id], $items, $scores, $date, (string) $instrument->ulid, $scale, $absenceMode);
            }

            foreach ($inLearning as $key => $learning) {
                $group = null;
                $assessed = array_values(array_filter(
                    $learning['items'],
                    fn (InstrumentItem $item): bool => ($scores[$item->getKey()] ?? null)?->result_state === ResultState::Assessed,
                ));
                $this->occasion($group, $learning['items'], $scores, $date, (string) $instrument->ulid, $scale, $absenceMode);
                $value = $assessed === [] ? null : $this->points->figureFor($assessed, $scores, $absenceMode)['percent_exact'];

                if ($value === null) {
                    continue;
                }

                $learnings[] = [
                    'key' => $instrument->ulid.'.'.substr(sha1($key), 0, 12),
                    'same_as' => $key,
                    'element' => (string) $instrument->ulid,
                    'element_number' => $index + 1,
                    'element_title' => $instrument->title,
                    'applied_on' => $date,
                    'value' => (string) $value,
                    'codes' => array_map(fn (InstrumentItem $item): string => (string) $item->code, $assessed),
                    'domain_ids' => array_keys($learning['domains'] ?? []),
                    ...$this->line($learning['name'], $group),
                ];
            }

            $elements[] = [
                'ulid' => (string) $instrument->ulid,
                'url' => route('instruments.show', ['instrument' => $instrument->ulid]),
                'title' => $instrument->title,
                'type' => $instrument->type->name ?? 'Elemento de avaliação',
                'applied_on' => $date,
                'saved_on' => $saved?->copy()->timezone('Europe/Lisbon')->toDateString(),
                'moment' => $entry['moment'],
                'initial_assessment' => $diagnostic,
                'result' => $results[$index]['result'] ?? null,
                'questions' => $questions,
            ];
        }

        $repeated = array_count_values(array_column($learnings, 'same_as'));

        foreach ($learnings as $position => $learning) {
            $learnings[$position]['same_name_elsewhere'] = $repeated[$learning['same_as']] > 1;
            unset($learnings[$position]['same_as']);
        }

        ksort($byDomain);
        $lines = [];

        foreach ($byDomain as $id => $group) {
            // A domain that was not chosen is only seen in the elements of the chosen ones: half a
            // picture, so nothing is said about it.
            if (isset($domains[$id]) && ($group['occasions'] ?? []) !== []
                && ($domainUlids === [] || in_array($domains[$id]['ulid'], $domainUlids, true))) {
                $lines[] = [
                    ...$this->line($domains[$id]['name'], $group),
                    'ulid' => $domains[$id]['ulid'],
                    // This domain's own elements, oldest first: up AND down, or not.
                    'oscillates' => self::upAndDown($group['values'] ?? []),
                ];
            }
        }

        return ['elements' => $elements, 'domains' => $lines, 'learnings' => $learnings];
    }

    /**
     * What one element shows of one domain or learning. Only an element with a
     * marked question is an occasion; a question left to mark is remembered.
     *
     * @param  array<string, mixed>|null  $group
     * @param  list<InstrumentItem>  $items
     * @param  array<int, StudentItemScore>  $scores
     *
     * @param-out array<string, mixed> $group
     */
    private function occasion(?array &$group, array $items, array $scores, string $date, string $element, ?Scale $scale, string $absenceMode): void
    {
        $group['occasions'] ??= [];
        $group['questions'] ??= 0;
        $group['unmarked'] ??= false;
        $marked = 0;

        foreach ($items as $item) {
            $state = ($scores[$item->getKey()] ?? null)->result_state ?? ResultState::Pending;

            if ($state === ResultState::Assessed) {
                $marked++;
            } elseif ($state === ResultState::Pending || $state === ResultState::UnderReview) {
                $group['unmarked'] = true;
            }
        }

        if ($marked === 0) {
            return;
        }

        $exact = $this->points->figureFor($items, $scores, $absenceMode)['percent_exact'];

        $group['questions'] += $marked;
        $group['elements'][] = $element;

        if ($exact !== null) {
            // As shown on screen: a difference nobody can see is not a rise or a fall.
            $group['values'][] = (float) PercentageDisplay::truncate($exact);
        }
        $group['occasions'][] = ['date' => $date, 'negative' => $exact === null ? null : $this->proposals->bandFor($scale, $exact)?->is_negative];
    }

    /**
     * Whether figures in the order they were obtained go both up and down.
     *
     * @param  list<float>  $values
     */
    public static function upAndDown(array $values): bool
    {
        $directions = [];

        for ($index = 1; $index < count($values); $index++) {
            $directions[$values[$index] <=> $values[$index - 1]] = true;
        }

        return isset($directions[1], $directions[-1]);
    }

    /**
     * @param  array<string, mixed>  $group
     * @return array<string, mixed>
     */
    private function line(string $name, array $group): array
    {
        $dates = array_column($group['occasions'] ?? [], 'date');
        sort($dates);

        return [
            'name' => $name,
            ...EvidenceSufficiency::of($group['occasions'] ?? [], (bool) ($group['unmarked'] ?? false)),
            'questions' => $group['questions'] ?? 0,
            'elements' => $group['elements'] ?? [],
            'first_on' => $dates[0] ?? null,
            'last_on' => $dates === [] ? null : $dates[count($dates) - 1],
        ];
    }

    /** «7.5000» is «7.5», and nothing stays nothing. */
    private function plain(mixed $points): ?string
    {
        if ($points === null) {
            return null;
        }

        $text = (string) $points;

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }
}
