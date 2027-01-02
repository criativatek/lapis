<?php

namespace App\Services\Progress\Ai\Results;

use App\Domain\Assessment\Bc;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Services\Assessment\Advanced\BuildAssessmentTimeline;
use App\Services\Assessment\Advanced\TimelineSeries;
use App\Services\Assessment\Advanced\TrajectoryReading;
use App\Services\Assessment\BuildResultsProgression;
use App\Services\Assessment\ClassCohort;
use App\Services\Assessment\FullAbsence;
use App\Services\Assessment\InstrumentCompleteness;
use App\Services\Assessment\InstrumentEligibility;
use App\Services\Assessment\InstrumentPointsSummary;
use App\Services\Assessment\Progress\BuildStudentProgress;
use App\Services\Assessment\ScaleProposalResolver;
use App\Support\Assessment\PercentageDisplay;
use App\Support\Privacy\DomainLabels;
use App\Support\Privacy\SubjectLabels;
use Illuminate\Support\Collection;

/**
 * One student's assessment evidence, and nothing else.
 *
 * DETERMINISTIC. Every figure, movement, trend and «below the positive level» is
 * decided here, from the same read models the rest of the application shows
 * (`BuildAssessmentTimeline`, `TrajectoryReading`, the element readings of
 * Evolução do Aluno). An engine is later asked to put words around these facts;
 * it is never asked to work one out.
 *
 * WHAT IS NOT READ, AND THAT IS THE DESIGN: records, measures, interventions,
 * characterisations, comments, self-assessments, classifications and
 * attendance. None of them is queried here, so none of them can end up in a
 * request by mistake. The class is read only when the teacher asks for it, and
 * only through `BuildClassReference`.
 */
class BuildResultsEvidence
{
    /** The most recent elements that travel. */
    public const MAX_ELEMENTS = 20;

    public const OVERALL = 'Resultado global';

    private const CUT_MOMENTS = 'Só os momentos mais recentes entram nesta leitura.';

    private const CUT_DOMAINS = 'Só os primeiros domínios entram nesta leitura.';

    private const CUT_ELEMENTS = 'Só os elementos mais recentes entram nesta leitura.';

    /**
     * Learnings that travel in one request. Above it, the ones of the most recent
     * elements go — never a selection by value, which would leave only extremes.
     */
    public const MAX_LEARNINGS = 30;

    private const CUT_LEARNINGS = 'Há mais aprendizagens do que as que cabem num pedido: seguem as dos elementos mais recentes, e as restantes ficam de fora.';

    private const CHOSEN_LEARNINGS = 'O professor escolheu as aprendizagens desta leitura: há outras que não entram.';

    private const NO_LEARNINGS = 'O professor deixou as aprendizagens de fora desta leitura.';

    private const SAME_NAME = 'Há designações de aprendizagem iguais em elementos diferentes: não está confirmado que sejam a mesma aprendizagem, e são lidas em separado.';

    /** Said when the elements go up AND down: no single direction can be told from them. */
    private const OSCILLATION = 'Pela ordem de realização, os resultados dos elementos de avaliação sobem e descem: não mostram uma progressão contínua num só sentido.';

    public const MAX_DOMAINS = 10;

    public const MAX_MOMENTS = 8;

    /** @var array<string, array{kind: string, subject: string, side: string|null, direction: string|null, moment: int|null, from?: int, points?: string, value?: string, level?: int|null, level_name?: string|null, single?: string, partial?: bool, comparable?: bool}> what each fact of the reading being built is about */
    private array $meta = [];

    /** @var list<string> the subjects of the reading being built with no result at the latest moment */
    private array $stale = [];

    /** @var array<int, array<string, mixed>> class id => its timeline, built once per request */
    private array $timelines = [];

    public function __construct(
        protected BuildAssessmentTimeline $timeline,
        protected BuildStudentProgress $progress,
        protected InstrumentPointsSummary $points,
        protected ScaleProposalResolver $proposals,
        protected BuildClassReference $classReference,
        protected InstrumentEligibility $eligibility,
        protected BuildEvidenceTable $table,
    ) {}

    /**
     * Read a timeline the caller already built for this class, so a page that
     * shows both does not build it twice.
     *
     * @param  array<string, mixed>  $timeline  as `BuildAssessmentTimeline::for()` wrote it
     */
    public function using(SchoolClass $class, array $timeline): static
    {
        $this->timelines[(int) $class->getKey()] = $timeline;

        return $this;
    }

    /**
     * @param  string|null  $periodUlid  the period to read, with every moment it holds; null for the whole year
     * @param  list<string>  $domainUlids  the domains to read; empty means all of them
     * @param  bool  $withClass  the teacher asked for the class averages beside the student
     * @param  list<string>  $learningKeys  the learnings to send; empty means all that fit
     * @param  bool  $withoutLearnings  the teacher left the learnings out altogether
     */
    public function for(SchoolClass $class, Enrollment $enrollment, ?string $periodUlid = null, array $domainUlids = [], bool $withClass = false, array $learningKeys = [], bool $withoutLearnings = false): ResultsEvidence
    {
        $timeline = $this->timelineOf($class);
        $periodOfPoint = array_column($timeline['points'] ?? [], 'period_ulid', 'key');
        $interval = array_values(array_filter(
            TimelineSeries::of($timeline)['points'] ?? [],
            fn (array $point): bool => $periodUlid === null || ($periodOfPoint[$point['key']] ?? null) === $periodUlid,
        ));
        $points = array_slice($interval, -self::MAX_MOMENTS);
        $cuts = count($interval) > count($points) ? [self::CUT_MOMENTS] : [];
        $cells = $this->cellsOf($timeline, $enrollment);

        $moments = [];
        $references = [];

        foreach ($points as $index => $point) {
            $reference = 'Momento '.($index + 1);
            $moments[$point['key']] = $reference;
            $references[$reference] = (string) $point['label'];
        }

        // Period id => the selected moments it holds, in order.
        $periods = $this->momentsByPeriod($class, $timeline, $points, $moments);

        $chosen = array_values(array_filter(
            $timeline['domains'] ?? [],
            fn (array $domain): bool => $domainUlids === [] || in_array($domain['ulid'], $domainUlids, true),
        ));
        $domains = array_slice($chosen, 0, self::MAX_DOMAINS);

        if (count($chosen) > count($domains)) {
            $cuts[] = self::CUT_DOMAINS;
        }

        // One numbering for the whole request, in the profile's order.
        $labels = new DomainLabels;
        $domainReferences = [];

        foreach ($timeline['domains'] ?? [] as $domain) {
            $label = $labels->label($domain['name']);
            $domainReferences[$domain['ulid']] = $label;

            if ($label !== $domain['name']) {
                $references[$label] = $domain['name'];
            }
        }

        $facts = [];
        $this->meta = [];
        $this->stale = [];

        // The overall result, moment by moment, then each domain the same way.
        $overall = $this->entries($points, fn (string $key): ?array => $cells[$key]['result'] ?? null);
        $this->addSeries($facts, self::OVERALL, $overall, $moments);

        // Point key => domain reference => value: domains are only set beside each other at the same moment.
        $byMoment = [];
        $withResultDomains = 0;

        foreach ($domains as $domain) {
            $entries = $this->entries($points, fn (string $key): ?array => $cells[$key]['domains'][$domain['ulid']] ?? null);
            $withValue = array_filter($entries, fn (array $entry): bool => $entry['value'] !== null);
            $reference = $domainReferences[$domain['ulid']];
            $this->addSeries($facts, $reference, $entries, $moments);

            if ($withValue === []) {
                continue;
            }

            $withResultDomains++;

            foreach ($withValue as $entry) {
                $byMoment[$entry['key']][$reference] = $this->shown((string) $entry['value']);
            }
        }

        foreach (array_reverse($points) as $point) {
            if (count($byMoment[$point['key']] ?? []) >= 2) {
                $this->addExtremes($facts, $moments[$point['key']], $byMoment[$point['key']]);

                break;
            }
        }

        $instruments = $this->instrumentsOf($class, $enrollment, $periods, $domainUlids);

        if ($instruments['cut']) {
            $cuts[] = self::CUT_ELEMENTS;
        }

        [$elements, $withResult, $without, $absent] = $this->addElements(
            $facts,
            $references,
            $class,
            $enrollment,
            $instruments['applicable'],
            $domainReferences,
        );
        $scale = $class->profileVersion?->scale()->with('levels')->first();
        $table = $this->table->for(
            $enrollment,
            array_map(fn (array $entry): array => ['instrument' => $entry['instrument'], 'moment' => $references[$entry['moment']]], $instruments['applicable']),
            $elements,
            $this->domainsByName($timeline, array_column($instruments['applicable'], 'instrument')),
            $domainUlids,
            $class->profileVersion === null ? null : array_values($class->profileVersion->domains()->pluck('domain_id')->map(fn ($id): int => (int) $id)->all()),
            $scale,
            $class->profileVersion->absence_mode ?? 'exclude_all_warn',
        );
        $total = count($table['learnings']);
        // A key that belongs to another selection is not a choice: it is dropped, not obeyed.
        $learningKeys = $withoutLearnings ? [] : array_values(array_intersect($learningKeys, array_column($table['learnings'], 'key')));
        [$sent, $learningSources, $learningCuts] = $withoutLearnings
            ? [[], [], $total === 0 ? [] : [self::NO_LEARNINGS]]
            : $this->addLearnings($facts, $references, $table['learnings'], $learningKeys, $this->domainsOf(array_column($instruments['applicable'], 'instrument')), $domainReferences, $scale, $this->momentsOfElements($instruments['applicable']));
        $cuts = [...$cuts, ...$learningCuts];
        $learnings = count($sent);
        $table['learnings'] = array_map(
            fn (array $learning): array => [
                ...array_diff_key($learning, ['domain_ids' => true, 'element_number' => true]),
                'result' => $this->percent($learning['value']).$this->level($this->proposals->bandFor($scale, $learning['value'])?->is_negative),
                'sent' => in_array($learning['key'], $sent, true),
            ],
            $table['learnings'],
        );
        $oscillates = $this->oscillates($table['elements']);

        if ($oscillates) {
            $cuts[] = self::OSCILLATION;
        }

        // Said of a subject only when ITS OWN figures go up and down: the overall result by the
        // elements, each domain by its part of them.
        $oscillating = $oscillates ? [self::OVERALL] : [];

        foreach ($table['domains'] as $domain) {
            if ($domain['oscillates'] && isset($domainReferences[$domain['ulid']])) {
                $oscillating[] = $domainReferences[$domain['ulid']];
            }
        }

        if ($withClass) {
            $this->addClassReference($facts, $class, $periods, $cells, $moments, array_intersect_key(
                $domainReferences,
                array_flip(array_column($domains, 'ulid')),
            ));
        }

        $comparable = count(array_filter($overall, fn (array $entry): bool => $entry['value'] !== null && $entry['comparable']));

        // Whether an absence weighs in the figures as a zero, by the profile's own rule.
        $countedAsZero = $this->absencesCountedAsZero($class, $enrollment, array_column($instruments['applicable'], 'instrument'));

        $limitations = $this->limitations(
            $overall,
            $moments,
            $withResult,
            $without,
            $absent,
            $instruments['notApplicable'] || (bool) $enrollment->is_late_entry,
            $comparable,
            $withResultDomains,
            $total,
            $withClass && ! $this->mentionsClass($facts),
            $countedAsZero,
        );

        // The same choice made in another order is the same choice.
        $chosenKeys = $domainUlids;
        sort($chosenKeys);

        $chosenPeriod = $periodUlid === null ? 'Todo o ano' : (string) $class->academicYear->periods()->where('ulid', $periodUlid)->value('label');
        $chosenDomains = $domainUlids === [] ? 'todos os domínios' : implode(', ', array_column($domains, 'name'));
        $chosenLearnings = $total === 0 ? '' : sprintf(', %d de %d aprendizagens', $learnings, $total);

        return new ResultsEvidence(
            subject: SubjectLabels::forAi($class->subject->name),
            gradeLevel: $this->gradeLevel($class->grade_level),
            facts: $facts,
            limitations: [...$cuts, ...$limitations],
            references: $references,
            elements: array_map(fn (array $element): array => [
                'reference' => $element['reference'],
                'title' => $element['title'],
                'type' => $element['type'],
                'applied_on' => $element['applied_on'],
                'result' => $element['result'],
            ], $elements),
            elementsWithResult: $withResult,
            comparableMoments: $comparable,
            filtered: $periodUlid !== null || $domainUlids !== [],
            table: $table,
            sources: $this->sources($facts, $instruments['applicable'], $moments, $periods, $domainReferences, $learningSources),
            oscillates: $oscillates,
            oscillating: $oscillating,
            meta: $this->meta,
            stale: $this->stale,
            scope: $chosenPeriod.', '.$chosenDomains.$chosenLearnings.', '.($this->mentionsClass($facts) ? 'com média da turma' : 'sem média da turma'),
            // Two choices may read the same in words: what was chosen is compared by its keys.
            selection: sha1((string) json_encode([$periodUlid, $chosenKeys, $withClass, $sent])),
            learningKeys: $learningKeys,
        );
    }

    /**
     * The periods and domains a teacher may restrict the reading to.
     *
     * @return array{periods: list<array{ulid: string, label: string}>, domains: list<array{ulid: string, name: string}>}
     */
    public function options(SchoolClass $class): array
    {
        $timeline = $this->timelineOf($class);
        $periodOfPoint = array_column($timeline['points'] ?? [], 'period_ulid', 'key');
        $withResults = array_unique(array_map(
            fn (array $point): string => (string) ($periodOfPoint[$point['key']] ?? ''),
            TimelineSeries::of($timeline)['points'] ?? [],
        ));
        $labels = $class->academicYear->periods()->orderBy('sequence')->pluck('label', 'ulid');
        $periods = [];

        foreach ($labels as $ulid => $label) {
            if (in_array((string) $ulid, $withResults, true)) {
                $periods[] = ['ulid' => (string) $ulid, 'label' => (string) $label];
            }
        }

        return [
            'periods' => $periods,
            'domains' => array_values(array_map(
                fn (array $domain): array => ['ulid' => (string) $domain['ulid'], 'name' => (string) $domain['name']],
                $timeline['domains'] ?? [],
            )),
        ];
    }

    /** @return array<string, mixed> */
    protected function timelineOf(SchoolClass $class): array
    {
        return $this->timelines[(int) $class->getKey()] ??= $this->timeline->for($class);
    }

    /**
     * @param  array<string, mixed>  $timeline
     * @return array<string, array<string, mixed>> point key => this student's cell
     */
    protected function cellsOf(array $timeline, Enrollment $enrollment): array
    {
        foreach ($timeline['students'] ?? [] as $student) {
            if ($student['enrollment_ulid'] === $enrollment->ulid) {
                return $student['cells'];
            }
        }

        return [];
    }

    /**
     * A moment the student missed in full has no value here, whatever the
     * profile counts an absence as: it is said as «faltou» and read as a gap,
     * never as a result of zero.
     *
     * @param  list<array<string, mixed>>  $points
     * @param  callable(string): (array<string, mixed>|null)  $figureAt
     * @return list<array{key: string, label: string, comparable: bool, value: string|null, band: array<string, mixed>|null, partial: bool, absent: bool}>
     */
    protected function entries(array $points, callable $figureAt): array
    {
        return array_map(
            function (array $entry) use ($figureAt): array {
                $figure = $figureAt($entry['key']);
                $absent = isset($figure['full_absence']);
                $value = $absent ? null : $entry['value'];

                return [
                    ...$entry,
                    'value' => $value,
                    'band' => $value === null ? null : $entry['band'],
                    'partial' => $value !== null && (bool) ($figure['coverage_warning'] ?? false),
                    'absent' => $absent,
                ];
            },
            TimelineSeries::entries($points, $figureAt),
        );
    }

    /**
     * Values, movements, trend and persistent result of one line.
     *
     * @param  array<string, string>  $facts
     * @param  list<array{key: string, label: string, comparable: bool, value: string|null, band: array<string, mixed>|null, partial: bool, absent: bool}>  $entries
     * @param  array<string, string>  $moments
     */
    protected function addSeries(array &$facts, string $subject, array $entries, array $moments): void
    {
        if ($entries !== [] && $entries[count($entries) - 1]['value'] === null) {
            $this->stale[] = $subject;
        }

        foreach ($entries as $entry) {
            if ($entry['absent']) {
                $this->add($facts, sprintf('%s no %s: faltou.', $subject, $moments[$entry['key']]), $this->about('absent', $subject));
            }

            if ($entry['value'] === null) {
                continue;
            }

            $this->add($facts, sprintf(
                '%s no %s: %s%s%s.',
                $subject,
                $moments[$entry['key']],
                $this->percent($entry['value']),
                $this->level($entry['band']['is_negative'] ?? null),
                $entry['partial'] ? ', com cobertura parcial' : '',
            ), [
                ...$this->about('value', $subject, side: $this->side($entry['band']['is_negative'] ?? null), moment: $this->ordinal($moments[$entry['key']])),
                'value' => $this->shown($entry['value']),
                // The level of the profile's own scale: what says whether a change is one.
                'level' => $entry['band']['sequence'] ?? null,
                'level_name' => $this->levelName($entry['band']),
                'partial' => $entry['partial'],
                'comparable' => $entry['comparable'],
            ]);
        }

        $usable = array_values(array_filter($entries, fn (array $entry): bool => $entry['comparable'] && $entry['value'] !== null));
        $directions = [];

        for ($index = 1; $index < count($usable); $index++) {
            $movement = BuildResultsProgression::movement($this->shown($usable[$index - 1]['value']), $this->shown($usable[$index]['value']));

            if ($movement === null) {
                continue;
            }

            $directions[$movement['direction']] = true;

            $this->add($facts, sprintf(
                '%s: do %s para o %s %s.',
                $subject,
                $moments[$usable[$index - 1]['key']],
                $moments[$usable[$index]['key']],
                match ($movement['direction']) {
                    'up' => 'subiu '.$this->number($movement['points']).' pontos',
                    'down' => 'desceu '.$this->number(ltrim($movement['points'], '-')).' pontos',
                    default => 'não se alterou',
                },
            ), [
                ...$this->about('movement', $subject, direction: in_array($movement['direction'], ['up', 'down'], true) ? $movement['direction'] : 'flat', moment: $this->ordinal($moments[$usable[$index]['key']])),
                'from' => $this->ordinal($moments[$usable[$index - 1]['key']]),
                'points' => in_array($movement['direction'], ['up', 'down'], true) ? ltrim($movement['points'], '-') : '0',
            ]);
        }

        $trend = TrajectoryReading::trend($entries);
        $description = match ($trend['state']) {
            'consistent_up' => 'subida consistente',
            'consistent_down' => 'descida consistente',
            'stable' => 'estabilidade',
            // A rise or a fall with a pause still has one direction: nothing is said of the line.
            'variable' => isset($directions['up'], $directions['down']) ? 'percurso variável, sem um sentido único' : null,
            default => null,
        };

        if ($description !== null) {
            $this->add($facts, sprintf('%s: %s dos resultados por momento, ao longo de %d momentos comparáveis.', $subject, $description, $trend['with_value']), $this->about('trend', $subject, direction: match ($trend['state']) {
                'consistent_up' => 'up',
                'consistent_down' => 'down',
                'stable' => 'stable',
                default => 'variable',
            }));
        }

        $persistent = TrajectoryReading::persistent($entries);

        if ($persistent['state'] === 'yes') {
            $this->add($facts, sprintf('%s: abaixo do nível positivo em %d momentos seguidos.', $subject, $persistent['run']), $this->about('persistent', $subject, side: 'negative'));
        }
    }

    /**
     * @param  array<string, string>  $facts
     * @param  array<string, string>  $latest  domain reference => value at this moment
     */
    protected function addExtremes(array &$facts, string $moment, array $latest): void
    {
        uasort($latest, fn (string $first, string $second): int => Bc::compare(Bc::of($second), Bc::of($first)));

        $highest = (string) array_key_first($latest);
        $lowest = (string) array_key_last($latest);

        if ($latest[$highest] === $latest[$lowest]) {
            return;
        }

        $this->add($facts, sprintf(
            'No %s, o domínio com o resultado mais alto é %s (%s) e o mais baixo é %s (%s).',
            $moment,
            $highest,
            $this->percent($latest[$highest]),
            $lowest,
            $this->percent($latest[$lowest]),
        ));
    }

    /**
     * The selected moments of each period, in order, with the date each was kept
     * on (null for the period itself, which holds everything).
     *
     * @param  array<string, mixed>  $timeline
     * @param  list<array<string, mixed>>  $points  the selected moments
     * @param  array<string, string>  $moments  point key => neutral reference
     * @return array<int, list<array{key: string, reference: string, until: string|null}>>
     */
    protected function momentsByPeriod(SchoolClass $class, array $timeline, array $points, array $moments): array
    {
        $ids = $class->academicYear->periods()->pluck('id', 'ulid');
        $full = array_column($timeline['points'] ?? [], null, 'key');
        $byPeriod = [];

        foreach ($points as $point) {
            $id = $ids->get($full[$point['key']]['period_ulid'] ?? '');

            if ($id !== null) {
                $byPeriod[(int) $id][] = [
                    'key' => (string) $point['key'],
                    'reference' => $moments[$point['key']],
                    'until' => $full[$point['key']]['basis']['as_of'] ?? null,
                ];
            }
        }

        return $byPeriod;
    }

    /**
     * The first SELECTED moment that contains an element applied on this day, or
     * null when none of them does. The period itself contains all its elements.
     *
     * @param  list<array{key: string, reference: string, until: string|null}>  $moments
     */
    protected function momentOf(array $moments, string $appliedOn): ?string
    {
        foreach ($moments as $moment) {
            if ($moment['until'] === null || $appliedOn <= $moment['until']) {
                return $moment['reference'];
            }
        }

        return null;
    }

    /**
     * The elements of the periods being read that somebody in the class has been
     * marked on, split into the ones that apply to this student and the rest.
     *
     * @param  array<int, list<array{key: string, reference: string, until: string|null}>>  $momentsByPeriod
     * @param  list<string>  $domainUlids
     * @return array{applicable: list<array{instrument: Instrument, period: int, moment: string}>, notApplicable: bool, cut: bool}
     */
    protected function instrumentsOf(SchoolClass $class, Enrollment $enrollment, array $momentsByPeriod, array $domainUlids): array
    {
        $instruments = Instrument::query()
            ->where('class_id', $class->getKey())
            ->whereIn('academic_period_id', array_keys($momentsByPeriod))
            ->with(['type', 'groups', 'items.domainAllocations'])
            ->orderBy('applied_on')
            ->orderBy('id')
            ->get();

        // An element still being prepared is not a gap of this student's.
        $marked = StudentItemScore::query()
            ->whereIn('instrument_id', $instruments->modelKeys())
            ->distinct()
            ->pluck('instrument_id')
            ->map(fn ($id): int => (int) $id)
            ->flip();

        $wanted = $domainUlids === [] ? null : Domain::query()->whereIn('ulid', $domainUlids)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $windows = ClassCohort::windowsFor(collect([(int) $enrollment->getKey()]));
        $applicable = [];
        $notApplicable = false;

        foreach ($instruments as $instrument) {
            // A draft is not an element yet and a cancelled one stopped being one: the engine reads neither.
            if (! $instrument->status->entersCalculation()
                || ! $marked->has((int) $instrument->getKey())
                || ($wanted !== null && array_intersect($wanted, $this->domainIdsOf($instrument)) === [])) {
                continue;
            }

            $moment = $this->momentOf($momentsByPeriod[(int) $instrument->academic_period_id] ?? [], $instrument->applied_on->toDateString());

            if ($moment === null) {
                continue;
            }

            if (InstrumentCompleteness::notApplicableReason($enrollment, $instrument, $windows) !== null) {
                $notApplicable = true;

                continue;
            }

            $applicable[] = ['instrument' => $instrument, 'period' => (int) $instrument->academic_period_id, 'moment' => $moment];
        }

        return [
            'applicable' => array_slice($applicable, -self::MAX_ELEMENTS),
            'notApplicable' => $notApplicable,
            'cut' => count($applicable) > self::MAX_ELEMENTS,
        ];
    }

    /**
     * @param  array<string, string>  $facts
     * @param  array<string, string>  $references
     * @param  list<array{instrument: Instrument, period: int, moment: string}>  $instruments
     * @param  array<string, string>  $domainReferences
     * @return array{list<array{ulid: string, reference: string, title: string, type: string, applied_on: string, result: string|null}>, int, int, int}
     *                                                                                                                                                  the list, then how many have a result, none, and a full absence
     */
    protected function addElements(array &$facts, array &$references, SchoolClass $class, Enrollment $enrollment, array $instruments, array $domainReferences): array
    {
        if ($instruments === []) {
            return [[], 0, 0, 0];
        }

        $rows = collect($this->progress->recentInstruments($class, $enrollment, null))->keyBy('ulid');
        $domainNames = $this->domainsOf(array_column($instruments, 'instrument'));
        $scale = $class->profileVersion?->scale()->with('levels')->first();
        $list = [];
        $with = 0;
        $without = 0;
        $absent = 0;

        foreach ($instruments as $index => $entry) {
            $instrument = $entry['instrument'];
            $row = $rows->get($instrument->ulid);
            $missed = isset($row['full_absence']);
            $value = $missed ? null : ($row['result'] ?? null);

            match (true) {
                $missed => $absent++,
                $value === null => $without++,
                default => $with++,
            };

            $reference = 'Elemento '.($index + 1);
            // The title goes back only on the teacher's own screen.
            $references[$reference] = '«'.$instrument->title.'»';
            // A type the school created carries whatever name it was given: it travels as a plain element.
            $type = $instrument->type !== null && $instrument->type->organization_id === null
                ? $instrument->type->name
                : 'Elemento de avaliação';
            $names = [];

            foreach ($this->domainIdsOf($instrument) as $id) {
                if (isset($domainNames[$id], $domainReferences[$domainNames[$id]])) {
                    $names[] = $domainReferences[$domainNames[$id]];
                }
            }

            $band = $value === null ? null : $this->proposals->bandFor($scale, (string) $value);

            $this->add($facts, sprintf(
                '%s (%s, %s%s): %s%s.',
                $reference,
                $type,
                $entry['moment'],
                $names === [] ? '' : '; domínios: '.implode(', ', $names),
                match (true) {
                    $missed => 'faltou',
                    $value === null => 'sem resultado deste aluno',
                    default => $this->percent((string) $value).$this->level($band?->is_negative),
                },
                ($row['counts_toward_classification'] ?? false) ? '' : '; não entra no cálculo do resultado',
            ), [
                ...$this->about('value', $reference, side: $this->side($band?->is_negative), moment: $this->ordinal($entry['moment'])),
                'single' => 'element',
            ]);

            $list[] = [
                'ulid' => (string) $instrument->ulid,
                'reference' => $reference,
                'title' => $instrument->title,
                'type' => $instrument->type->name ?? 'Elemento de avaliação',
                'applied_on' => $instrument->applied_on->toDateString(),
                'result' => match (true) {
                    $missed => FullAbsence::LABEL,
                    $value === null => null,
                    default => $this->percent((string) $value),
                },
            ];
        }

        return [$list, $with, $without, $absent];
    }

    /**
     * @param  list<Instrument>  $instruments
     */
    protected function absencesCountedAsZero(SchoolClass $class, Enrollment $enrollment, array $instruments): bool
    {
        $states = match ($class->profileVersion->absence_mode ?? null) {
            'zero_all' => [ResultState::Absent->value, ResultState::AbsentJustified->value],
            'zero_unjustified_only' => [ResultState::Absent->value],
            default => [],
        };

        return $states !== [] && $instruments !== [] && StudentItemScore::query()
            ->where('enrollment_id', $enrollment->getKey())
            ->whereIn('instrument_id', array_map(fn (Instrument $instrument): int => (int) $instrument->getKey(), $instruments))
            ->whereIn('result_state', $states)
            ->exists();
    }

    /**
     * «Conteúdo ou aprendizagem», element by element.
     *
     * The designation is the teacher's own text: it never travels, only
     * «Aprendizagem N», said of the one element it was read in. The order is the
     * order the elements were done in — never the order of the values.
     *
     * @param  array<string, string>  $facts
     * @param  array<string, string>  $references
     * @param  list<array<string, mixed>>  $learnings  the evidence table's, oldest element first
     * @param  list<string>  $keys  the ones the teacher chose; empty means all that fit
     * @param  array<int, string>  $domainUlids  domain id => ulid
     * @param  array<string, string>  $domainReferences
     * @param  array<int, int>  $elementMoments  element number => moment number
     * @return array{list<string>, array<string, list<string>>, list<string>} keys sent, «Aprendizagem N» => its element, what was left out
     */
    protected function addLearnings(array &$facts, array &$references, array $learnings, array $keys, array $domainUlids, array $domainReferences, ?Scale $scale, array $elementMoments = []): array
    {
        $cuts = [];
        $read = $learnings;

        if ($keys !== []) {
            $read = array_values(array_filter($read, fn (array $learning): bool => in_array($learning['key'], $keys, true)));

            if (count($read) < count($learnings)) {
                $cuts[] = self::CHOSEN_LEARNINGS;
            }
        }

        if (count($read) > self::MAX_LEARNINGS) {
            $read = array_slice($read, -self::MAX_LEARNINGS);
            $cuts[] = self::CUT_LEARNINGS;
        }

        if (array_filter($read, fn (array $learning): bool => $learning['same_name_elsewhere']) !== []) {
            $cuts[] = self::SAME_NAME;
        }

        $sources = [];

        foreach ($read as $index => $learning) {
            $reference = 'Aprendizagem '.($index + 1);
            $references[$reference] = '«'.$learning['name'].'»'.($learning['same_name_elsewhere'] ? ' (em «'.$learning['element_title'].'»)' : '');
            $sources[$reference] = [$learning['element']];
            $names = [];

            foreach ($learning['domain_ids'] as $id) {
                if (isset($domainUlids[$id], $domainReferences[$domainUlids[$id]])) {
                    $names[] = $domainReferences[$domainUlids[$id]];
                }
            }

            $this->add($facts, sprintf(
                '%s (Elemento %d%s): %s%s, em %s.',
                $reference,
                $learning['element_number'],
                $names === [] ? '' : '; domínios: '.implode(', ', $names),
                $this->percent($learning['value']),
                $this->level($this->proposals->bandFor($scale, $learning['value'])?->is_negative),
                $learning['questions'] === 1 ? '1 questão' : $learning['questions'].' questões',
            ), [
                ...$this->about('value', $reference, side: $this->side($this->proposals->bandFor($scale, $learning['value'])?->is_negative), moment: $elementMoments[$learning['element_number']] ?? null),
                'single' => 'learning',
            ]);
        }

        return [array_column($read, 'key'), $sources, $cuts];
    }

    /**
     * @param  array<string, mixed>  $timeline
     * @param  list<Instrument>  $instruments
     * @return array<int, array{ulid: string, name: string}> domain id => its ulid and the name on screen
     */
    protected function domainsByName(array $timeline, array $instruments): array
    {
        $names = array_column($timeline['domains'] ?? [], 'name', 'ulid');
        $domains = [];

        foreach ($this->domainsOf($instruments) as $id => $ulid) {
            if (isset($names[$ulid])) {
                $domains[$id] = ['ulid' => $ulid, 'name' => (string) $names[$ulid]];
            }
        }

        return $domains;
    }

    /**
     * Up AND down across three or more elements, in the order they were done.
     * A diagnosis is a starting point and is left out.
     *
     * @param  list<array<string, mixed>>  $elements  the evidence table's, oldest first
     */
    protected function oscillates(array $elements): bool
    {
        $values = [];

        foreach ($elements as $element) {
            if (! $element['initial_assessment'] && preg_match('/^([\d,]+) %$/u', (string) $element['result'], $match) === 1) {
                $values[] = (float) str_replace(',', '.', $match[1]);
            }
        }

        return BuildEvidenceTable::upAndDown($values);
    }

    /**
     * Which elements each fact was read from, so the screen can point at them.
     * Local bookkeeping: identifiers of elements never travel.
     *
     * @param  array<string, string>  $facts
     * @param  list<array{instrument: Instrument, period: int, moment: string}>  $instruments
     * @param  array<string, string>  $moments  point key => «Momento N»
     * @param  array<int, list<array{key: string, reference: string, until: string|null}>>  $periods
     * @param  array<string, string>  $domainReferences  domain ulid => reference
     * @param  array<string, list<string>>  $learningSources
     * @return array<string, list<string>> fact id => element ulids
     */
    protected function sources(array $facts, array $instruments, array $moments, array $periods, array $domainReferences, array $learningSources): array
    {
        // What each moment holds: everything of its period up to the day it was kept.
        $held = [];

        foreach ($periods as $period => $selected) {
            foreach ($selected as $moment) {
                foreach ($instruments as $entry) {
                    // A diagnosis, or an element that does not count, is in no figure of a moment.
                    if ($this->eligibility->contributesToAverages($entry['instrument'])
                        && $entry['period'] === $period && ($moment['until'] === null || $entry['instrument']->applied_on->toDateString() <= $moment['until'])) {
                        $held[$moment['reference']][] = $entry['instrument'];
                    }
                }
            }
        }

        $domainUlids = $this->domainsOf(array_column($instruments, 'instrument'));
        $sources = [];

        foreach ($facts as $id => $fact) {
            if (str_starts_with($fact, 'Média da turma')) {
                continue;
            }

            if (preg_match('/^Elemento (\d+) /u', $fact, $match) === 1) {
                $element = $instruments[(int) $match[1] - 1] ?? null;
                $sources[$id] = $element === null ? [] : [(string) $element['instrument']->ulid];

                continue;
            }

            if (preg_match('/^(Aprendizagem \d+)/u', $fact, $match) === 1) {
                $sources[$id] = $learningSources[$match[1]] ?? [];

                continue;
            }

            preg_match_all('/Momento \d+/u', $fact, $named);
            // A fact about a line over time («subida consistente ao longo de…») rests on all of them.
            $wanted = $named[0] === [] ? array_values($moments) : $named[0];
            $domain = preg_match('/^(.+?)(?: no Momento \d+:|: )/u', $fact, $match) === 1
                ? array_search($match[1], $domainReferences, true)
                : false;
            $list = [];

            foreach ($wanted as $moment) {
                foreach ($held[$moment] ?? [] as $instrument) {
                    if ($domain !== false && ! array_filter(
                        $this->domainIdsOf($instrument),
                        fn (int $domainId): bool => ($domainUlids[$domainId] ?? null) === $domain,
                    )) {
                        continue;
                    }

                    $list[(string) $instrument->ulid] = true;
                }
            }

            $sources[$id] = array_keys($list);
        }

        return $sources;
    }

    /**
     * Class averages of the periods in which this student has a result.
     *
     * @param  array<string, string>  $facts
     * @param  array<int, list<array{key: string, reference: string, until: string|null}>>  $periods
     * @param  array<string, array<string, mixed>>  $cells
     * @param  array<string, string>  $moments
     * @param  array<string, string>  $domainReferences
     */
    protected function addClassReference(array &$facts, SchoolClass $class, array $periods, array $cells, array $moments, array $domainReferences): void
    {
        $read = [];

        foreach ($periods as $period => $selected) {
            foreach ($selected as $moment) {
                // A kept moment is a photograph; the class average is only read from the period itself.
                $cell = $cells[$moment['key']] ?? [];

                if (! str_starts_with($moment['key'], 'period:') || ($cell['result']['value'] ?? null) === null || isset($cell['result']['full_absence'])) {
                    continue;
                }

                $domains = [];

                foreach ($cell['domains'] ?? [] as $ulid => $figure) {
                    if (($figure['value'] ?? null) !== null && ! isset($figure['full_absence'])) {
                        $domains[$ulid] = (string) $figure['value'];
                    }
                }

                $read[$period] = ['moment' => $moments[$moment['key']], 'overall' => (string) $cell['result']['value'], 'domains' => $domains];
            }
        }

        foreach ($this->classReference->for($class, $read, $domainReferences) as $sentence) {
            $this->add($facts, $sentence);
        }
    }

    /** A result as every screen of the application writes it: cut to one decimal, never rounded up. */
    protected function shown(string $value): string
    {
        return (string) PercentageDisplay::truncate($value);
    }

    /** @param  array<string, string>  $facts */
    protected function mentionsClass(array $facts): bool
    {
        return array_filter($facts, fn (string $fact): bool => str_starts_with($fact, 'Média da turma')) !== [];
    }

    /**
     * @param  list<array{key: string, label: string, comparable: bool, value: string|null, band: array<string, mixed>|null, partial: bool, absent: bool}>  $overall
     * @param  array<string, string>  $moments
     * @return list<string>
     */
    protected function limitations(
        array $overall,
        array $moments,
        int $withResult,
        int $withoutResult,
        int $absences,
        bool $lateOrNotApplicable,
        int $comparableMoments,
        int $domains,
        int $learnings,
        bool $classWithheld,
        bool $countedAsZero,
    ): array {
        $limitations = [];

        if ($withResult === 1) {
            $limitations[] = 'Há um único elemento com resultado: não há base para falar de padrões.';
        }

        if ($comparableMoments < 2) {
            $limitations[] = 'Não há dois momentos comparáveis: não há base para falar de progressos ou regressões.';
        } elseif ($comparableMoments === 2) {
            $limitations[] = 'Há 2 momentos comparáveis: dá para comparar, não para falar de tendência.';
        }

        foreach ($overall as $entry) {
            if (! $entry['comparable']) {
                $limitations[] = $moments[$entry['key']].' usa critérios ou escala diferentes e não é comparado.';
            } elseif ($entry['absent']) {
                $limitations[] = 'No '.$moments[$entry['key']].' o aluno faltou: não é lido como desempenho nem conta como zero.';
            } elseif ($entry['value'] === null) {
                $limitations[] = $moments[$entry['key']].' não tem resultado deste aluno, e isso não conta como zero.';
            }
        }

        if (array_filter($overall, fn (array $entry): bool => $entry['partial']) !== []) {
            $limitations[] = 'Há resultados com cobertura parcial.';
        }

        if ($absences > 0) {
            $limitations[] = 'Elementos a que o aluno faltou: '.$absences.($countedAsZero
                ? '. São ditos como faltas.'
                : '. Não são lidos como desempenho.');
        }

        if ($countedAsZero) {
            $limitations[] = 'Há faltas que contam como zero no resultado, segundo a regra configurada: os valores e as variações incluem essas faltas.';
        }

        if ($withoutResult > 0) {
            $limitations[] = 'Elementos sem resultado deste aluno: '.$withoutResult.'. Não contam como zero.';
        }

        if ($lateOrNotApplicable) {
            $limitations[] = 'Há elementos ou momentos que não se aplicam a este aluno e que não contam.';
        }

        if ($domains < 2) {
            $limitations[] = 'Há resultados em menos de dois domínios: não há comparação entre domínios.';
        }

        if ($learnings === 0) {
            $limitations[] = 'Não há questões com conteúdo ou aprendizagem indicada.';
        }

        if ($classWithheld) {
            $limitations[] = 'Não há média da turma para mostrar nesta seleção: exige o resultado do período, deste aluno e de pelo menos 5 alunos.';
        }

        $limitations[] = ResultsEvidence::SCOPE_NOTE;

        return $limitations;
    }

    /**
     * @param  list<Instrument>  $instruments
     * @return array<int, string> domain id => ulid
     */
    protected function domainsOf(array $instruments): array
    {
        $ids = (new Collection($instruments))->flatMap(fn (Instrument $instrument): array => $this->domainIdsOf($instrument))->unique()->values();

        return Domain::query()->whereIn('id', $ids)->pluck('ulid', 'id')->all();
    }

    /** @return list<int> */
    protected function domainIdsOf(Instrument $instrument): array
    {
        $ids = [];

        foreach ($instrument->items as $item) {
            foreach ($item->domainAllocations as $allocation) {
                $ids[(int) $allocation->domain_id] = true;
            }
        }

        ksort($ids);

        return array_keys($ids);
    }

    /**
     * @param  list<array{instrument: Instrument, period: int, moment: string}>  $instruments
     * @return array<int, int> element number => moment number
     */
    protected function momentsOfElements(array $instruments): array
    {
        $moments = [];

        foreach ($instruments as $index => $entry) {
            $moments[$index + 1] = $this->ordinal($entry['moment']);
        }

        return $moments;
    }

    /**
     * How a level of the profile's scale is called on screen: «nível 4», or its label when the
     * code is not a number. Never sent.
     *
     * @param  array<string, mixed>|null  $band
     */
    protected function levelName(?array $band): ?string
    {
        $code = (string) ($band['code'] ?? '');

        return match (true) {
            ctype_digit($code) => 'nível '.$code,
            ($band['label'] ?? null) !== null => 'nível «'.$band['label'].'»',
            default => null,
        };
    }

    /**
     * @param  array<string, string>  $facts
     * @param  array{kind: string, subject: string, side: string|null, direction: string|null, moment: int|null, from?: int, points?: string, value?: string, level?: int|null, level_name?: string|null, single?: string, partial?: bool, comparable?: bool}|null  $about  what a claim may rest on
     */
    protected function add(array &$facts, string $sentence, ?array $about = null): void
    {
        $id = 'F'.(count($facts) + 1);
        $facts[$id] = $sentence;

        if ($about !== null) {
            $this->meta[$id] = $about;
        }
    }

    /** @return array{kind: string, subject: string, side: string|null, direction: string|null, moment: int|null} */
    protected function about(string $kind, string $subject, ?string $side = null, ?string $direction = null, ?int $moment = null): array
    {
        return ['kind' => $kind, 'subject' => $subject, 'side' => $side, 'direction' => $direction, 'moment' => $moment];
    }

    protected function side(mixed $isNegative): ?string
    {
        return match ($isNegative) {
            true => 'negative',
            false => 'positive',
            default => null,
        };
    }

    /** «Momento 3» is the third. */
    protected function ordinal(string $moment): int
    {
        return (int) preg_replace('/\D+/', '', $moment);
    }

    protected function number(string $value): string
    {
        return str_replace('.', ',', $this->shown($value));
    }

    protected function percent(string $value): string
    {
        return $this->number($value).' %';
    }

    protected function level(mixed $isNegative): string
    {
        return match ($isNegative) {
            true => ', abaixo do nível positivo',
            false => ', no nível positivo',
            default => '',
        };
    }

    protected function gradeLevel(mixed $gradeLevel): ?string
    {
        return preg_match('/^\s*(1[0-2]|[1-9])\s*\.?\s*[ºo°]?(\s*ano)?\s*$/iu', (string) $gradeLevel, $match) === 1
            ? $match[1].'.º ano'
            : null;
    }
}
