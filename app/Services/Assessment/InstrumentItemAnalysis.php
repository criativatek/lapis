<?php

namespace App\Services\Assessment;

use App\Domain\Assessment\Bc;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\InstrumentStatus;
use App\Models\ResultState;
use App\Models\StudentItemScore;
use App\Services\Assessment\Analysis\InstrumentResultsContext;

/**
 * Item analysis of one instrument — what each QUESTION, each GROUP, each DOMAIN and
 * each CONTENT of it asked of the students who were assessed on it. Descriptive and
 * nothing else: plain decimal arithmetic over the cells, never the engine's, and
 * never read by it. THE SINGLE SOURCE of the «média por questão» both the Resultados
 * screen and the grid's PDF chart show: `InstrumentGridCharts::questions()` reads this
 * class AND `InstrumentGrid` hands that chart `rosterFor()`, so the screen and the
 * chart share the calculation and the roster. The PRINTED ROWS of the grid follow
 * the grid's own roster (the engine's `out_of_scope`), which is not this one.
 *
 * WHAT COUNTS. Only a cell marked `assessed` WITH points enters a mean. An absence
 * (justified or not), an exemption, a «não aplicável» and a mark still to give are
 * NOT zeros: they are left out of the mean and counted beside it, so a question few
 * students were assessed on says so («20 de 24 avaliados · 2 ausentes»). Empty is
 * not zero (§12.4); not applicable never enters the denominator.
 *
 * WHO IS THE ROSTER. The same students the engine and the grid cover: the class's
 * enrolments minus those the instrument does not apply to — enrolled after it was
 * applied, left before it, or outside the subject that day (the derived late-entry
 * rule, §11.4, mirrored from `ClassResultsCalculator::scoreInputsFor()`). A late
 * entrant is therefore never a column of «por avaliar», and never a zero.
 *
 * THE MEAN. Points earned over the points possible among the assessed cells, to one
 * decimal, half-up, on the quota (a bonus question may pass 100 % and is NOT capped).
 *
 * THE AGGREGATES (group / domain / content) POOL the assessed cells of their
 * questions: Σ earned ÷ Σ possible. As in the engine (§4.2) a bonus question adds
 * to the numerator and never to the denominator. For a DOMAIN each question is
 * weighted by its allocation percentage to that domain (a question split 60/40
 * counts 0.6 in one and 0.4 in the other) — the engine's own weighting of a
 * domain's points. It is the points view of the domain, NOT the domain's official
 * result: that one is the engine's, with the profile's weights and rules, and is
 * shown elsewhere on the page.
 *
 * NO SIGNALS. This class labels nothing as hard, easy or worth rethinking. The
 * thresholds that would justify it are a pedagogical decision not yet taken
 * (DR-7), so `signals` is an empty, documented extension point.
 *
 * NO NAMES, NO IDENTIFIERS: every figure is an aggregate over the roster.
 */
final class InstrumentItemAnalysis
{
    /** Below this many students a figure carries a caution. */
    public const FEW = 5;

    /** The content of a question that has none. */
    public const WITHOUT_CONTENT = 'Sem conteúdo indicado';

    /**
     * The analysis of an instrument that is prepared, in correction or concluded;
     * null for a draft or an annulled one, which have nothing to analyse.
     *
     * @return array<string, mixed>|null
     */
    public function forInstrument(Instrument $instrument): ?array
    {
        if (in_array($instrument->status, [InstrumentStatus::Draft, InstrumentStatus::Cancelled], true)) {
            return null;
        }

        $instrument->loadMissing(['items.domainAllocations.domain', 'groups', 'schoolClass']);

        $roster = $this->rosterFor($instrument);
        $scores = $this->scoresByCell($instrument, array_map(fn (Enrollment $enrollment): int => (int) $enrollment->getKey(), $roster));

        return $this->analyse($instrument, array_values($instrument->items->all()), $roster, $scores);
    }

    /**
     * The students the instrument applies to: the class's enrolments, less late
     * entrants, leavers and those outside the subject on the day it was applied.
     *
     * @return list<Enrollment>
     */
    public function rosterFor(Instrument $instrument): array
    {
        $enrollments = ClassCohort::enrollmentsFor($instrument->schoolClass);
        $windows = ClassCohort::windowsFor($enrollments->keys());
        $appliedOn = $instrument->applied_on;

        $roster = [];

        foreach ($enrollments as $enrollment) {
            $applies = $enrollment->enrolled_on->lessThanOrEqualTo($appliedOn)
                && ($enrollment->left_on === null || $enrollment->left_on->greaterThanOrEqualTo($appliedOn))
                && ClassCohort::wasAttendingOn($windows, (int) $enrollment->getKey(), $appliedOn->toDateString());

            if ($applies) {
                $roster[] = $enrollment;
            }
        }

        return $roster;
    }

    /**
     * The analysis over a roster and its scores the caller already holds (the grid
     * has both; it must not read them twice).
     *
     * @param  list<InstrumentItem>  $items
     * @param  list<Enrollment>  $roster
     * @param  array<int, array<int, StudentItemScore>>  $scores  by enrolment, then by item
     * @return array<string, mixed>
     */
    public function analyse(Instrument $instrument, array $items, array $roster, array $scores): array
    {
        $covered = count($roster);

        // Quem faltou a tudo (true) e quem não tem questão normal com pontos possíveis (false): a quem o
        // bónus não se aplica (a regra única, sobre as questões sem bónus).
        $fullyAbsent = [];

        foreach ($roster as $enrollment) {
            $id = (int) $enrollment->getKey();

            if (InstrumentResultsContext::isFullAbsence($items, $scores[$id] ?? [])) {
                $fullyAbsent[$id] = true;
            } elseif (InstrumentResultsContext::bonusDoesNotApply($items, $scores[$id] ?? [])) {
                // Nenhuma questão normal com pontos possíveis (DEC-G.4): o bónus não se lhe aplica.
                $fullyAbsent[$id] = false;
            }
        }

        $questions = [];
        foreach ($items as $item) {
            $questions[] = $this->question($item, $roster, $scores, $fullyAbsent);
        }

        $groupLabels = $this->groupLabels($instrument);
        $domainNames = [];
        foreach ($items as $item) {
            foreach ($item->domainAllocations as $allocation) {
                $domainNames[(int) $allocation->domain_id] ??= (string) ($allocation->domain->name ?? '');
            }
        }

        $groups = $this->aggregate($items, $questions, fn (InstrumentItem $item): array => [
            [(string) $item->instrument_group_id, $groupLabels[(int) $item->instrument_group_id] ?? '—', '1'],
        ]);

        $domains = $this->aggregate($items, $questions, function (InstrumentItem $item) use ($domainNames): array {
            $memberships = [];

            foreach ($item->domainAllocations as $allocation) {
                $weight = Bc::div(Bc::of((string) $allocation->allocation_percent), '100');
                $memberships[] = [(string) $allocation->domain_id, $domainNames[(int) $allocation->domain_id] ?? '—', $weight];
            }

            return $memberships;
        });

        $contents = $this->aggregate($items, $questions, function (InstrumentItem $item): array {
            [$key, $label] = $this->content($item);

            return [[$key, $label, '1']];
        });

        // The raw sums served the aggregates; they are not part of the answer.
        $questions = array_map(function (array $question): array {
            unset($question['_sum']);

            return $question;
        }, $questions);

        $withoutDomain = count(array_filter($items, fn (InstrumentItem $item): bool => $item->domainAllocations->isEmpty()));

        return [
            'covered' => $covered,
            'caution' => $covered > 0 && $covered < self::FEW
                ? __('Poucos alunos (n = :n): leia com cautela.', ['n' => $covered])
                : null,
            'note' => __('Ausências, dispensas, não aplicáveis e questões por avaliar não contam como zero: ficam fora da média e aparecem na cobertura.'),
            'domain_note' => __('Por domínio: pontos obtidos sobre pontos possíveis das questões do domínio, entre os avaliados em cada questão, ponderando cada questão pela sua atribuição ao domínio. Não é o resultado oficial do domínio, que segue as regras do perfil.'),
            'bonus_note' => __('Uma questão de bónus pode ultrapassar 100 % da cotação; nas agregações, o bónus soma aos pontos obtidos mas não aos possíveis.'),
            'questions_without_domain' => $withoutDomain,
            'questions' => $questions,
            'groups' => count($groups) > 1 ? $groups : [],
            'domains' => count($domains) > 1 ? $domains : [],
            'contents' => count($contents) > 1 ? $contents : [],
            // DR-7: limiares por decidir pelo responsável. Left empty on purpose —
            // nothing here may call a question «difícil» or «para refletir» until
            // the thresholds are decided. When they are, they fill THIS list.
            'signals' => [],
        ];
    }

    /**
     * One question's figures.
     *
     * @param  list<Enrollment>  $roster
     * @param  array<int, array<int, StudentItemScore>>  $scores
     * @param  array<int, bool>  $fullyAbsent  true: faltou a tudo; false: sem questão normal com pontos (o bónus não se aplica)
     * @return array<string, mixed>
     */
    protected function question(InstrumentItem $item, array $roster, array $scores, array $fullyAbsent = []): array
    {
        $possible = $item->points_possible === null ? '0' : Bc::of((string) $item->points_possible);
        $withoutQuota = Bc::isZero($possible);

        $assessed = 0;
        $sum = '0';
        $minimum = null;
        $maximum = null;
        $full = 0;
        $partial = 0;
        $zero = 0;
        $counts = ['pending' => 0, 'absent' => 0, 'exempt' => 0, 'not_applicable' => 0, 'other' => 0];

        foreach ($roster as $enrollment) {
            $score = $scores[(int) $enrollment->getKey()][(int) $item->getKey()] ?? null;
            $state = $score !== null ? $score->result_state : ResultState::Pending;

            // O bónus em branco de quem faltou a tudo não está por avaliar: conta-se como falta. O de quem
            // não tem nenhuma questão normal com pontos possíveis também não: não se aplica (DEC-G.4).
            if ($item->is_bonus && $state === ResultState::Pending && isset($fullyAbsent[(int) $enrollment->getKey()])) {
                $state = $fullyAbsent[(int) $enrollment->getKey()] ? ResultState::Absent : ResultState::NotApplicable;
            }

            if ($state === ResultState::Assessed && $score !== null && $score->points_earned !== null) {
                $earned = Bc::of((string) $score->points_earned);
                $assessed++;
                $sum = Bc::add($sum, $earned);
                $minimum = $minimum === null || Bc::compare($earned, $minimum) < 0 ? $earned : $minimum;
                $maximum = $maximum === null || Bc::compare($earned, $maximum) > 0 ? $earned : $maximum;

                if (! $withoutQuota) {
                    if (Bc::isZero($earned)) {
                        $zero++;
                    } elseif (Bc::compare($earned, $possible) >= 0) {
                        $full++;
                    } else {
                        $partial++;
                    }
                }

                continue;
            }

            match ($state) {
                ResultState::Absent, ResultState::AbsentJustified => $counts['absent']++,
                ResultState::Exempt => $counts['exempt']++,
                ResultState::Pending => $counts['pending']++,
                ResultState::NotApplicable => $counts['not_applicable']++,
                // Annulled, under review — and a cell marked assessed with no
                // points to measure.
                default => $counts['other']++,
            };
        }

        $meanPercent = $assessed > 0 && ! $withoutQuota
            ? Bc::round(Bc::mul(Bc::div($sum, Bc::mul((string) $assessed, $possible)), '100'), 1, 'half_up')
            : null;

        $meanPoints = $assessed > 0 ? Bc::round(Bc::div($sum, (string) $assessed), 2, 'half_up') : null;

        [, $content] = $this->content($item);

        return [
            'code' => $item->code,
            'content' => $content,
            'group_id' => (int) $item->instrument_group_id,
            'quota' => $this->compact(Bc::round($possible, 2, 'half_up')),
            'is_bonus' => (bool) $item->is_bonus,
            'without_quota' => $withoutQuota,
            'covered' => count($roster),
            'assessed' => $assessed,
            'mean_points' => $meanPoints === null ? null : $this->compact($meanPoints),
            'mean_percent' => $meanPercent,
            'full' => $withoutQuota ? null : $full,
            'partial' => $withoutQuota ? null : $partial,
            'zero' => $withoutQuota ? null : $zero,
            'minimum' => $minimum === null ? null : $this->compact(Bc::round($minimum, 2, 'half_up')),
            'maximum' => $maximum === null ? null : $this->compact(Bc::round($maximum, 2, 'half_up')),
            ...$counts,
            // Raw, for the aggregates; never shown.
            '_sum' => $sum,
        ];
    }

    /**
     * Pools the questions into the buckets the callback names (group, domain,
     * content). `$memberships(item)` returns `[key, label, weight]` triples.
     *
     * @param  list<InstrumentItem>  $items
     * @param  list<array<string, mixed>>  $questions  parallel to `$items`
     * @param  callable(InstrumentItem): list<array{0: string, 1: string, 2: string}>  $memberships
     * @return list<array<string, mixed>>
     */
    protected function aggregate(array $items, array $questions, callable $memberships): array
    {
        $buckets = [];

        foreach ($items as $index => $item) {
            $question = $questions[$index];

            foreach ($memberships($item) as [$key, $label, $weight]) {
                $bucket = $buckets[$key] ?? [
                    'label' => $label, 'questions' => 0, 'cells' => 0, 'assessed' => 0,
                    'pending' => 0, 'absent' => 0, 'exempt' => 0, 'not_applicable' => 0, 'other' => 0,
                    'numerator' => '0', 'denominator' => '0',
                ];

                $bucket['questions']++;
                $bucket['cells'] += $question['covered'];
                $bucket['assessed'] += $question['assessed'];

                foreach (['pending', 'absent', 'exempt', 'not_applicable', 'other'] as $state) {
                    $bucket[$state] += $question[$state];
                }

                $bucket['numerator'] = Bc::add($bucket['numerator'], Bc::mul(Bc::of($question['_sum']), Bc::of($weight)));

                if (! $question['is_bonus'] && ! $question['without_quota']) {
                    $possible = Bc::of((string) $items[$index]->points_possible);
                    $bucket['denominator'] = Bc::add(
                        $bucket['denominator'],
                        Bc::mul(Bc::mul(Bc::of((string) $question['assessed']), $possible), Bc::of($weight)),
                    );
                }

                $buckets[$key] = $bucket;
            }
        }

        $rows = [];

        foreach ($buckets as $key => $bucket) {
            $mean = Bc::isZero($bucket['denominator'])
                ? null
                : Bc::round(Bc::mul(Bc::div($bucket['numerator'], $bucket['denominator']), '100'), 1, 'half_up');

            $rows[] = [
                'key' => (string) $key,
                'label' => $bucket['label'],
                'questions' => $bucket['questions'],
                'cells' => $bucket['cells'],
                'assessed' => $bucket['assessed'],
                'mean_percent' => $mean,
                'pending' => $bucket['pending'],
                'absent' => $bucket['absent'],
                'exempt' => $bucket['exempt'],
                'not_applicable' => $bucket['not_applicable'],
                'other' => $bucket['other'],
            ];
        }

        return $rows;
    }

    /**
     * The «Conteúdo» line of a question, normalised so «Frações» and « frações »
     * are one content; the first wording seen is the one shown.
     *
     * @return array{0: string, 1: string}
     */
    protected function content(InstrumentItem $item): array
    {
        $label = trim((string) preg_replace('/\s+/u', ' ', (string) $item->label));

        if ($label === '') {
            return ['', self::WITHOUT_CONTENT];
        }

        return [mb_strtolower($label), $label];
    }

    /**
     * The name of each group, «Grupo n» for an unnamed one when there are several.
     *
     * @return array<int, string>
     */
    protected function groupLabels(Instrument $instrument): array
    {
        $labels = [];

        foreach ($instrument->groups->sortBy('sequence')->values() as $position => $group) {
            $labels[(int) $group->getKey()] = $group->label !== null && $group->label !== ''
                ? $group->label
                : __('Grupo :n', ['n' => $position + 1]);
        }

        return $labels;
    }

    /**
     * The scores of the given enrolments for this instrument, by enrolment and item.
     *
     * @param  list<int>  $enrollmentIds
     * @return array<int, array<int, StudentItemScore>>
     */
    protected function scoresByCell(Instrument $instrument, array $enrollmentIds): array
    {
        $byCell = [];

        $scores = StudentItemScore::query()
            ->where('instrument_id', $instrument->getKey())
            ->whereIn('enrollment_id', $enrollmentIds)
            ->get();

        foreach ($scores as $score) {
            $byCell[(int) $score->enrollment_id][(int) $score->instrument_item_id] = $score;
        }

        return $byCell;
    }

    /** «7.50» is «7.5»; «10.00» is «10». */
    protected function compact(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
