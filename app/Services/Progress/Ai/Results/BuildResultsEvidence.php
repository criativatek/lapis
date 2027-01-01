<?php

namespace App\Services\Progress\Ai\Results;

use App\Domain\Assessment\Bc;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Services\Assessment\Advanced\BuildAssessmentTimeline;
use App\Services\Assessment\Advanced\TimelineSeries;
use App\Services\Assessment\Advanced\TrajectoryReading;
use App\Services\Assessment\BuildResultsProgression;
use App\Services\Assessment\ClassCohort;
use App\Services\Assessment\InstrumentCompleteness;
use App\Services\Assessment\InstrumentPointsSummary;
use App\Services\Assessment\Progress\BuildStudentProgress;
use App\Services\Assessment\ScaleProposalResolver;
use App\Support\Assessment\PercentageDisplay;
use App\Support\Privacy\DomainLabels;
use App\Support\Privacy\SubjectLabels;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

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

    private const CUT_MOMENTS = 'Só os momentos mais recentes entram nesta leitura.';

    private const CUT_DOMAINS = 'Só os primeiros domínios entram nesta leitura.';

    private const CUT_ELEMENTS = 'Só os elementos mais recentes entram nesta leitura.';

    /** Learnings that travel: the lowest and the highest, this many of each. */
    public const MAX_LEARNINGS_PER_END = 5;

    public const MAX_DOMAINS = 10;

    public const MAX_MOMENTS = 8;

    public function __construct(
        protected BuildAssessmentTimeline $timeline,
        protected BuildStudentProgress $progress,
        protected InstrumentPointsSummary $points,
        protected ScaleProposalResolver $proposals,
        protected BuildClassReference $classReference,
    ) {}

    /**
     * @param  string|null  $from  point key of the first moment to read, or null for the first
     * @param  string|null  $to  point key of the last, or null for the latest
     * @param  list<string>  $domainUlids  the domains to read; empty means all of them
     * @param  bool  $withClass  the teacher asked for the class averages beside the student
     */
    public function for(SchoolClass $class, Enrollment $enrollment, ?string $from = null, ?string $to = null, array $domainUlids = [], bool $withClass = false): ResultsEvidence
    {
        $timeline = $this->timeline->for($class);
        $all = TimelineSeries::of($timeline)['points'] ?? [];
        $interval = $this->selected($all, $from, $to);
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

        // Period id => the key of the latest selected moment of that period.
        $periods = $this->periodsOf($class, $timeline, $points);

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

        // The overall result, moment by moment, then each domain the same way.
        $overall = $this->entries($points, fn (string $key): ?array => $cells[$key]['result'] ?? null);
        $this->addSeries($facts, 'Resultado global', $overall, $moments);

        // Point key => domain reference => value: domains are only set beside each other at the same moment.
        $byMoment = [];
        $withResultDomains = 0;

        foreach ($domains as $domain) {
            $entries = $this->entries($points, fn (string $key): ?array => $cells[$key]['domains'][$domain['ulid']] ?? null);
            $withValue = array_filter($entries, fn (array $entry): bool => $entry['value'] !== null);

            if ($withValue === []) {
                continue;
            }

            $reference = $domainReferences[$domain['ulid']];
            $this->addSeries($facts, $reference, $entries, $moments);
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

        $instruments = $this->instrumentsOf($class, $enrollment, array_keys($periods), $this->momentsByPeriod($class, $timeline, $moments), $domainUlids);

        if ($instruments['cut']) {
            $cuts[] = self::CUT_ELEMENTS;
        }

        [$elements, $withResult, $without] = $this->addElements(
            $facts,
            $class,
            $enrollment,
            $instruments['applicable'],
            $domainReferences,
        );
        $learnings = $this->addLearnings($facts, $references, $class, $enrollment, array_column($instruments['applicable'], 'instrument'), $domainUlids, $domainReferences);

        if ($withClass) {
            $this->addClassReference($facts, $class, $periods, $cells, $moments, array_intersect_key(
                $domainReferences,
                array_flip(array_column($domains, 'ulid')),
            ));
        }

        $comparable = count(array_filter($overall, fn (array $entry): bool => $entry['value'] !== null && $entry['comparable']));

        $limitations = $this->limitations(
            $overall,
            $moments,
            $withResult,
            $without,
            $instruments['notApplicable'] || (bool) $enrollment->is_late_entry,
            $comparable,
            $withResultDomains,
            $learnings,
            $withClass && ! $this->mentionsClass($facts),
        );

        return new ResultsEvidence(
            subject: SubjectLabels::forAi($class->subject->name),
            gradeLevel: $this->gradeLevel($class->grade_level),
            facts: $facts,
            limitations: [...$cuts, ...$limitations],
            references: $references,
            elements: $elements,
            elementsWithResult: $withResult,
            comparableMoments: $comparable,
        );
    }

    /**
     * The moments and domains a teacher may restrict the reading to.
     *
     * @return array{moments: list<array{key: string, label: string}>, domains: list<array{ulid: string, name: string}>}
     */
    public function options(SchoolClass $class): array
    {
        $timeline = $this->timeline->for($class);

        return [
            'moments' => array_map(
                fn (array $point): array => ['key' => (string) $point['key'], 'label' => (string) $point['label']],
                TimelineSeries::of($timeline)['points'] ?? [],
            ),
            'domains' => array_values(array_map(
                fn (array $domain): array => ['ulid' => (string) $domain['ulid'], 'name' => (string) $domain['name']],
                $timeline['domains'] ?? [],
            )),
        ];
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
     * @param  list<array<string, mixed>>  $points
     * @return list<array<string, mixed>>
     */
    protected function selected(array $points, ?string $from, ?string $to): array
    {
        $keys = array_column($points, 'key');
        $first = $from === null ? false : array_search($from, $keys, true);
        $last = $to === null ? false : array_search($to, $keys, true);

        $first = $first === false ? 0 : (int) $first;
        $last = $last === false ? count($points) - 1 : (int) $last;

        // Chosen backwards is still the same interval.
        if ($first > $last) {
            [$first, $last] = [$last, $first];
        }

        return array_slice($points, $first, $last - $first + 1);
    }

    /**
     * @param  list<array<string, mixed>>  $points
     * @param  callable(string): (array<string, mixed>|null)  $figureAt
     * @return list<array{key: string, label: string, comparable: bool, value: string|null, band: array<string, mixed>|null, partial: bool}>
     */
    protected function entries(array $points, callable $figureAt): array
    {
        return array_map(
            fn (array $entry): array => [
                ...$entry,
                'partial' => (bool) ($figureAt($entry['key'])['coverage_warning'] ?? false),
            ],
            TimelineSeries::entries($points, $figureAt),
        );
    }

    /**
     * Values, movements, trend and persistent result of one line.
     *
     * @param  array<string, string>  $facts
     * @param  list<array{key: string, label: string, comparable: bool, value: string|null, band: array<string, mixed>|null, partial: bool}>  $entries
     * @param  array<string, string>  $moments
     */
    protected function addSeries(array &$facts, string $subject, array $entries, array $moments): void
    {
        foreach ($entries as $entry) {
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
            ));
        }

        $usable = array_values(array_filter($entries, fn (array $entry): bool => $entry['comparable'] && $entry['value'] !== null));

        for ($index = 1; $index < count($usable); $index++) {
            $movement = BuildResultsProgression::movement($this->shown($usable[$index - 1]['value']), $this->shown($usable[$index]['value']));

            if ($movement === null) {
                continue;
            }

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
            ));
        }

        $trend = TrajectoryReading::trend($entries);
        $description = match ($trend['state']) {
            'consistent_up' => 'subida consistente',
            'consistent_down' => 'descida consistente',
            'stable' => 'estabilidade',
            'variable' => 'percurso variável, sem um sentido único',
            default => null,
        };

        if ($description !== null) {
            $this->add($facts, sprintf('%s: %s ao longo de %d momentos comparáveis.', $subject, $description, $trend['with_value']));
        }

        $persistent = TrajectoryReading::persistent($entries);

        if ($persistent['state'] === 'yes') {
            $this->add($facts, sprintf('%s: abaixo do nível positivo em %d momentos seguidos.', $subject, $persistent['run']));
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
     * @param  array<string, mixed>  $timeline
     * @param  list<array<string, mixed>>  $points  the selected moments
     * @return array<int, string> period id => the key of the latest selected moment of that period
     */
    protected function periodsOf(SchoolClass $class, array $timeline, array $points): array
    {
        $ids = $class->academicYear->periods()->pluck('id', 'ulid');
        $ulids = array_column($timeline['points'] ?? [], 'period_ulid', 'key');
        $periods = [];

        foreach ($points as $point) {
            $id = $ids->get($ulids[$point['key']] ?? '');

            if ($id !== null) {
                $periods[(int) $id] = (string) $point['key'];
            }
        }

        return $periods;
    }

    /**
     * Every moment of each period, in order, with the date it was kept on (null
     * for the period itself, which holds everything). ALL of them, selected or
     * not: which moment first contained an element does not depend on what the
     * teacher chose to read.
     *
     * @param  array<string, mixed>  $timeline
     * @param  array<string, string>  $selected  point key => neutral reference
     * @return array<int, list<array{reference: string|null, until: string|null}>>
     */
    protected function momentsByPeriod(SchoolClass $class, array $timeline, array $selected): array
    {
        $ids = $class->academicYear->periods()->pluck('id', 'ulid');
        $byPeriod = [];

        foreach (TimelineSeries::of($timeline)['points'] ?? [] as $entry) {
            $point = array_column($timeline['points'], null, 'key')[$entry['key']];
            $id = $ids->get($point['period_ulid']);

            if ($id !== null) {
                $byPeriod[(int) $id][] = ['reference' => $selected[$entry['key']] ?? null, 'until' => $point['basis']['as_of'] ?? null];
            }
        }

        return $byPeriod;
    }

    /**
     * The reference of the first moment that contains an element applied on this
     * day, or null when that moment is outside the selection.
     *
     * @param  list<array{reference: string|null, until: string|null}>  $moments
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
     * @param  list<int>  $periodIds
     * @param  array<int, list<array{reference: string|null, until: string|null}>>  $momentsByPeriod
     * @param  list<string>  $domainUlids
     * @return array{applicable: list<array{instrument: Instrument, period: int, moment: string}>, notApplicable: bool, cut: bool}
     */
    protected function instrumentsOf(SchoolClass $class, Enrollment $enrollment, array $periodIds, array $momentsByPeriod, array $domainUlids): array
    {
        $instruments = Instrument::query()
            ->where('class_id', $class->getKey())
            ->whereIn('academic_period_id', $periodIds)
            ->with(['type', 'items.domainAllocations'])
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
            if (! $marked->has((int) $instrument->getKey())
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
     * @param  list<array{instrument: Instrument, period: int, moment: string}>  $instruments
     * @param  array<string, string>  $domainReferences
     * @return array{list<array{reference: string, title: string, type: string, applied_on: string, result: string|null}>, int, int}
     */
    protected function addElements(array &$facts, SchoolClass $class, Enrollment $enrollment, array $instruments, array $domainReferences): array
    {
        if ($instruments === []) {
            return [[], 0, 0];
        }

        $rows = collect($this->progress->recentInstruments($class, $enrollment, null))->keyBy('ulid');
        $domainNames = $this->domainsOf(array_column($instruments, 'instrument'));
        $scale = $class->profileVersion?->scale()->with('levels')->first();
        $list = [];
        $with = 0;
        $without = 0;

        foreach ($instruments as $index => $entry) {
            $instrument = $entry['instrument'];
            $row = $rows->get($instrument->ulid);
            $value = $row['result'] ?? null;
            $value === null ? $without++ : $with++;

            $reference = 'Elemento '.($index + 1);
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
                $value === null ? 'sem resultado deste aluno' : $this->percent((string) $value).$this->level($band?->is_negative),
                ($row['counts_toward_classification'] ?? false) ? '' : '; não entra no cálculo do resultado',
            ));

            $list[] = [
                'reference' => $reference,
                'title' => $instrument->title,
                'type' => $instrument->type->name ?? 'Elemento de avaliação',
                'applied_on' => $instrument->applied_on->toDateString(),
                'result' => $value === null ? null : $this->percent((string) $value),
            ];
        }

        return [$list, $with, $without];
    }

    /**
     * «Conteúdo ou aprendizagem» of the items this student was assessed on.
     *
     * The figure is the element formula applied to the items that share a
     * designation. The designation itself is the teacher's own text: it never
     * travels, only «Aprendizagem N».
     *
     * @param  array<string, string>  $facts
     * @param  array<string, string>  $references
     * @param  list<Instrument>  $instruments
     * @param  list<string>  $domainUlids
     * @param  array<string, string>  $domainReferences
     */
    protected function addLearnings(array &$facts, array &$references, SchoolClass $class, Enrollment $enrollment, array $instruments, array $domainUlids, array $domainReferences): int
    {
        if ($instruments === []) {
            return 0;
        }

        $scores = StudentItemScore::query()
            ->where('enrollment_id', $enrollment->getKey())
            ->whereIn('instrument_id', array_map(fn (Instrument $instrument): int => (int) $instrument->getKey(), $instruments))
            ->get()
            ->keyBy('instrument_item_id');

        $domainNames = $this->domainsOf($instruments);
        $groups = [];

        foreach ($instruments as $instrument) {
            foreach ($instrument->items as $item) {
                $label = trim((string) $item->label);
                $score = $scores->get($item->getKey());

                if ($label === '' || $item->is_bonus || $score === null || $score->result_state->value !== 'assessed') {
                    continue;
                }

                $ids = $item->domainAllocations->pluck('domain_id')->map(fn ($id): int => (int) $id)->all();
                $ulids = array_values(array_filter(array_map(fn (int $id): ?string => $domainNames[$id] ?? null, $ids)));

                if ($domainUlids !== [] && array_intersect($domainUlids, $ulids) === []) {
                    continue;
                }

                $key = Str::lower((string) preg_replace('/\s+/u', ' ', $label));
                $groups[$key]['label'] ??= $label;
                $groups[$key]['items'][] = $item;

                foreach ($ulids as $ulid) {
                    $groups[$key]['domains'][$ulid] = true;
                }
            }
        }

        $absenceMode = $class->profileVersion->absence_mode ?? 'exclude_all_warn';
        $read = [];

        foreach ($groups as $group) {
            $exact = $this->points->figureFor($group['items'], $scores->all(), $absenceMode)['percent_exact'] ?? null;

            if ($exact !== null) {
                $read[] = [
                    'label' => $group['label'],
                    'value' => (string) $exact,
                    'items' => count($group['items']),
                    'domains' => array_keys($group['domains'] ?? []),
                ];
            }
        }

        usort($read, fn (array $first, array $second): int => Bc::compare(Bc::of($first['value']), Bc::of($second['value'])));

        if (count($read) > self::MAX_LEARNINGS_PER_END * 2) {
            $read = [...array_slice($read, 0, self::MAX_LEARNINGS_PER_END), ...array_slice($read, -self::MAX_LEARNINGS_PER_END)];
        }

        $scale = $class->profileVersion?->scale()->with('levels')->first();

        foreach ($read as $index => $learning) {
            $reference = 'Aprendizagem '.($index + 1);
            $references[$reference] = '«'.$learning['label'].'»';
            $names = [];

            foreach ($learning['domains'] as $ulid) {
                if (isset($domainReferences[$ulid])) {
                    $names[] = $domainReferences[$ulid];
                }
            }

            $this->add($facts, sprintf(
                '%s%s: %s%s, em %s.',
                $reference,
                $names === [] ? '' : ' (domínios: '.implode(', ', $names).')',
                $this->percent($learning['value']),
                $this->level($this->proposals->bandFor($scale, $learning['value'])?->is_negative),
                $learning['items'] === 1 ? '1 questão' : $learning['items'].' questões',
            ));
        }

        return count($read);
    }

    /**
     * Class averages of the periods in which this student has a result.
     *
     * @param  array<string, string>  $facts
     * @param  array<int, string>  $periods
     * @param  array<string, array<string, mixed>>  $cells
     * @param  array<string, string>  $moments
     * @param  array<string, string>  $domainReferences
     */
    protected function addClassReference(array &$facts, SchoolClass $class, array $periods, array $cells, array $moments, array $domainReferences): void
    {
        $read = [];

        foreach ($periods as $period => $key) {
            // A kept moment is a photograph; the class average is only read from the period itself.
            if (str_starts_with($key, 'period:') && ($cells[$key]['result']['value'] ?? null) !== null) {
                $read[$period] = $moments[$key];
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
     * @param  list<array{key: string, label: string, comparable: bool, value: string|null, band: array<string, mixed>|null, partial: bool}>  $overall
     * @param  array<string, string>  $moments
     * @return list<string>
     */
    protected function limitations(
        array $overall,
        array $moments,
        int $withResult,
        int $withoutResult,
        bool $lateOrNotApplicable,
        int $comparableMoments,
        int $domains,
        int $learnings,
        bool $classWithheld,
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
            } elseif ($entry['value'] === null) {
                $limitations[] = $moments[$entry['key']].' não tem resultado deste aluno, e isso não conta como zero.';
            }
        }

        if (array_filter($overall, fn (array $entry): bool => $entry['partial']) !== []) {
            $limitations[] = 'Há resultados com cobertura parcial.';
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

    /** @param  array<string, string>  $facts */
    protected function add(array &$facts, string $sentence): void
    {
        $facts['F'.(count($facts) + 1)] = $sentence;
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
