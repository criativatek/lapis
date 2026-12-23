<?php

namespace App\Services\Reporting;

use App\Domain\Reporting\SectionPlan;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\Accompaniment;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\Enrollment;
use App\Models\InterimAssessment;
use App\Models\Report;
use App\Models\ReportScopeKind;
use App\Models\ReportStatus;
use App\Models\ReportTemplate;
use App\Models\ReportTone;
use App\Models\ReportType;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Creating a draft: the envelope, its sections, and a first generation.
 *
 * THE SCOPE IS RESOLVED HERE AND WRITTEN DOWN (§29). Every report carries an
 * explicit stretch of time in words, decided once at creation, so that no
 * sentence downstream has to reconstruct a period name and no two sections can
 * disagree about which moment they describe.
 *
 * WHICH FIGURE ANSWERS IS NOT ASKED OF THE TEACHER. They choose a period; the
 * profile version decides whether the reading that answers for it is the
 * period's own weighted average or the accumulated one, exactly as every other
 * screen does (PrimaryResultScope). Offering that as a choice here would let a
 * report contradict Resultados on the same class (§7).
 *
 * WHAT THE PLAN DOES NOT ALLOW IS NOT CREATED. Section keys arriving from a
 * form are filtered against ReportCapabilities before a row exists, so a Base
 * organization cannot end up with an empty «Propostas de superação» that looks
 * like a bug rather than a plan boundary (§4).
 */
class CreateReport
{
    public function __construct(
        protected ReportCapabilities $capabilities,
        protected ComposeReport $composer,
        protected AuditLog $audit,
        protected MomentReportBasis $moments,
    ) {}

    /**
     * @param  list<string>|null  $sectionKeys  Null keeps the defaults for the type.
     * @param  array<string, mixed>  $options
     */
    public function forClass(
        SchoolClass $class,
        User $author,
        ?AcademicPeriod $period = null,
        ?InterimAssessment $interim = null,
        ?array $sectionKeys = null,
        ReportTone $tone = ReportTone::Objective,
        array $options = [],
        ?string $title = null,
        ?ReportTemplate $template = null,
        ?AssessmentMoment $moment = null,
    ): Report {
        if ($moment !== null) {
            $this->moments->guard($class, $moment);
        }

        return $this->create(
            type: ReportType::SchoolClass,
            author: $author,
            attributes: [
                'class_id' => $class->id,
                'academic_year_id' => $class->academic_year_id,
                'academic_period_id' => $moment->academic_period_id ?? $period->id ?? null,
                'interim_assessment_id' => $interim?->id,
                'assessment_moment_id' => $moment?->id,
                ...$this->scopeFor($period, $interim, $moment),
            ],
            title: $title ?? $this->defaultTitle(ReportType::SchoolClass, $class->label, $period, $interim, $moment),
            tone: $tone,
            sectionKeys: $sectionKeys,
            options: $options,
            template: $template,
        );
    }

    /**
     * @param  list<string>|null  $sectionKeys
     * @param  array<string, mixed>  $options
     */
    public function forStudent(
        Enrollment $enrollment,
        User $author,
        ?AcademicPeriod $period = null,
        ?array $sectionKeys = null,
        ReportTone $tone = ReportTone::Objective,
        array $options = [],
        ?string $title = null,
        ?ReportTemplate $template = null,
        ?AssessmentMoment $moment = null,
    ): Report {
        $class = $enrollment->schoolClass;

        if ($moment !== null) {
            $this->moments->guard($class, $moment, (int) $enrollment->id);
        }

        return $this->create(
            type: ReportType::Student,
            author: $author,
            attributes: [
                'class_id' => $class->id,
                'enrollment_id' => $enrollment->id,
                'academic_year_id' => $class->academic_year_id,
                'academic_period_id' => $moment->academic_period_id ?? $period->id ?? null,
                'assessment_moment_id' => $moment?->id,
                ...$this->scopeFor($period, null, $moment),
            ],
            title: $title ?? $this->defaultTitle(
                ReportType::Student,
                optional($enrollment->student->identity)->display_name ?? $class->label,
                $period,
                null,
                $moment,
            ),
            tone: $tone,
            sectionKeys: $sectionKeys,
            options: $options,
            template: $template,
        );
    }

    /**
     * A Registos report (§21).
     *
     * ITS SCOPE IS DATES, NOT A PERIOD. A logbook question is «o que aconteceu
     * entre estas duas datas», and the report says so in words rather than
     * borrowing a period name that only approximates the interval. Where the
     * teacher picked a period instead, the period's own dates become the
     * interval and the label is the period's — one scope, stated once.
     *
     * @param  list<string>|null  $sectionKeys
     * @param  array<string, mixed>  $options
     */
    public function forRecords(
        AcademicYear $year,
        User $author,
        ?SchoolClass $class = null,
        ?Enrollment $enrollment = null,
        ?AcademicPeriod $period = null,
        ?CarbonInterface $startsOn = null,
        ?CarbonInterface $endsOn = null,
        ?array $sectionKeys = null,
        ReportTone $tone = ReportTone::Objective,
        array $options = [],
        ?string $title = null,
        ?ReportTemplate $template = null,
    ): Report {
        $scope = $this->recordsScope($year, $period, $startsOn, $endsOn);

        return $this->create(
            type: ReportType::Records,
            author: $author,
            attributes: [
                'class_id' => $class?->id,
                'enrollment_id' => $enrollment?->id,
                'academic_year_id' => $year->id,
                'academic_period_id' => $period?->id,
                ...$scope,
            ],
            title: $title ?? ReportType::Records->label().' · '
                .($class === null ? 'Todas as turmas' : $class->label).' · '.$scope['scope_label'],
            tone: $tone,
            sectionKeys: $sectionKeys,
            options: $options,
            template: $template,
        );
    }

    /**
     * A SÍNTESE DE AVALIAÇÃO de um aluno acompanhado (E13, contributo 1, decisão 1): um
     * relatório deste motor ancorado no aluno e no acompanhamento VIGENTE de quem a
     * prepara, sobre um intervalo de datas já validado (nunca para lá de hoje). O título
     * não leva o nome do aluno — vai para a lista e para o nome do ficheiro.
     *
     * @param  array{measures: list<string>|null, goals: list<string>|null}|null  $selection  EE21-4: só estas medidas e objetivos, por ulid; null são todos
     */
    public function forAccompanimentSynthesis(
        Accompaniment $accompaniment,
        User $author,
        CarbonInterface $startsOn,
        CarbonInterface $endsOn,
        string $scopeLabel,
        ?string $preset = null,
        ?array $selection = null,
        bool $exceptionNotes = false,
    ): Report {
        $range = $startsOn->format('d/m/Y').' a '.$endsOn->format('d/m/Y');

        return $this->create(
            type: ReportType::AccompanimentSynthesis,
            author: $author,
            attributes: [
                'student_id' => $accompaniment->student_id,
                'accompaniment_id' => $accompaniment->getKey(),
                'scope_kind' => ReportScopeKind::DateRange,
                'scope_label' => $scopeLabel,
                'starts_on' => $startsOn->toDateString(),
                'ends_on' => $endsOn->toDateString(),
            ],
            title: ReportType::AccompanimentSynthesis->label().' · '.$range,
            tone: ReportTone::Objective,
            options: [
                'preset' => $preset,
                'show_logo' => false,
                'exception_notes' => $exceptionNotes,
                ...($selection === null ? [] : [ReportNotices::SELECTION => $selection]),
            ],
        );
    }

    /**
     * A SÍNTESE DE PASSAGEM DE TESTEMUNHO de uma turma (E15-6): um relatório deste motor
     * ancorado na turma, sobre um intervalo de datas já validado (nunca para lá de hoje).
     * Sem tom a escolher e sem modelo: a estrutura é fixa e nenhuma frase é interpretativa.
     * O título leva a turma e o intervalo, como os outros relatórios da turma — nunca o
     * nome de um aluno.
     *
     * @param  list<string>|null  $sectionKeys  Null mantém as secções por omissão.
     * @param  array<string, mixed>  $options  `name_students` e `show_logo`.
     */
    public function forClassHandover(
        SchoolClass $class,
        User $author,
        CarbonInterface $startsOn,
        CarbonInterface $endsOn,
        ?array $sectionKeys = null,
        array $options = [],
        ?string $title = null,
    ): Report {
        // O intervalo vai no título com as palavras do âmbito («de … a …»): assim o
        // cabeçalho do documento reconhece-o e não o repete (DocumentHeading).
        $range = 'de '.$startsOn->format('d/m/Y').' a '.$endsOn->format('d/m/Y');

        return $this->create(
            type: ReportType::ClassHandover,
            author: $author,
            attributes: [
                'class_id' => $class->id,
                'academic_year_id' => $class->academic_year_id,
                'scope_kind' => ReportScopeKind::DateRange,
                'scope_label' => $this->rangeLabel($startsOn, $endsOn),
                'starts_on' => $startsOn->toDateString(),
                'ends_on' => $endsOn->toDateString(),
            ],
            title: $title ?? ReportType::ClassHandover->label().' · '.$class->label.' · '.$range,
            tone: ReportTone::Objective,
            sectionKeys: $sectionKeys,
            options: $options,
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function recordsScope(

        AcademicYear $year,
        ?AcademicPeriod $period,
        ?CarbonInterface $startsOn,
        ?CarbonInterface $endsOn,
    ): array {
        if ($period !== null) {
            return [
                'scope_kind' => ReportScopeKind::Period,
                'scope_label' => (string) $period->label,
                'starts_on' => $period->starts_on,
                'ends_on' => $period->ends_on,
            ];
        }

        if ($startsOn !== null || $endsOn !== null) {
            return [
                'scope_kind' => ReportScopeKind::DateRange,
                'scope_label' => $this->rangeLabel($startsOn, $endsOn),
                'starts_on' => $startsOn,
                'ends_on' => $endsOn,
            ];
        }

        return [
            'scope_kind' => ReportScopeKind::Year,
            'scope_label' => 'Ano letivo '.$year->label,
            'starts_on' => null,
            'ends_on' => null,
        ];
    }

    protected function rangeLabel(?CarbonInterface $startsOn, ?CarbonInterface $endsOn): string
    {
        return match (true) {
            $startsOn !== null && $endsOn !== null => 'De '.$startsOn->format('d/m/Y').' a '.$endsOn->format('d/m/Y'),
            $startsOn !== null => 'A partir de '.$startsOn->format('d/m/Y'),
            default => 'Até '.$endsOn?->format('d/m/Y'),
        };
    }

    /**
     * The school-wide report (§24).
     *
     * ITS SCOPE IS A YEAR, or one period inside it. There is no «acumulado» at
     * school level: what is aggregated are classifications teachers assigned at
     * a moment, and an accumulated reading across classes on different scales
     * would be a figure with no meaning (§26).
     *
     * @param  list<string>|null  $sectionKeys
     * @param  array<string, mixed>  $options
     */
    public function forSchool(
        AcademicYear $year,
        User $author,
        ?AcademicPeriod $period = null,
        ?array $sectionKeys = null,
        ReportTone $tone = ReportTone::Objective,
        array $options = [],
        ?string $title = null,
        ?ReportTemplate $template = null,
    ): Report {
        $label = $period === null
            ? 'Ano letivo '.$year->label
            : (string) $period->label.' · '.$year->label;

        return $this->create(
            type: ReportType::School,
            author: $author,
            attributes: [
                'academic_year_id' => $year->id,
                'academic_period_id' => $period?->id,
                'scope_kind' => $period === null ? ReportScopeKind::Year : ReportScopeKind::Period,
                'scope_label' => $label,
                'starts_on' => $period?->starts_on,
                'ends_on' => $period?->ends_on,
            ],
            title: $title ?? ReportType::School->label().' · '.$label,
            tone: $tone,
            sectionKeys: $sectionKeys,
            // A school-wide report is aggregate by definition and never names a
            // student (§28). Not offered as a choice, and no template may turn
            // it on — this runs after the template's own options are merged.
            options: [...$options, 'name_students' => false],
            template: $template,
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>|null  $sectionKeys
     * @param  array<string, mixed>  $options
     */
    public function create(
        ReportType $type,
        User $author,
        array $attributes,
        string $title,
        ReportTone $tone = ReportTone::Objective,
        ?array $sectionKeys = null,
        array $options = [],
        ?ReportTemplate $template = null,
    ): Report {
        if (! $this->capabilities->allowsType($type)) {
            throw new \RuntimeException('O plano desta organização não inclui este tipo de relatório.');
        }

        // THE TEMPLATE IS A STARTING POINT (§13). Its tone and options apply
        // only where the caller did not state one — a teacher who picked a tone
        // on the creation screen meant it.
        if ($template !== null) {
            $tone = $this->toneFrom($template, $tone, $sectionKeys === null);
            $options = array_replace($template->options(), $options);
        }

        // A tone the plan does not allow silently becomes the one it does,
        // rather than refusing the whole report over a presentation choice.
        // This runs AFTER the template, so a template cannot grant a register
        // the school is not entitled to (§28).
        if (! $this->capabilities->allowsTone($tone)) {
            $tone = ReportTone::Objective;
        }

        // O momento «final do ano» muda o que um relatório começa por ter: as secções que só
        // dizem a estatística do último período desligam-se, e as do fecho do ano só existem aqui.
        $yearEndMoment = $this->yearEndMomentFrom($attributes);
        $plan = $this->planFor($type, $sectionKeys, $template, $yearEndMoment !== null);

        $report = DB::transaction(function () use ($type, $author, $attributes, $title, $tone, $plan, $options, $template, $yearEndMoment): Report {
            $report = Report::create([
                'type' => $type,
                'status' => ReportStatus::Draft,
                'title' => $title,
                'tone' => $tone,
                'options' => $options === [] ? null : $options,
                'teacher_input_version' => Report::CURRENT_TEACHER_INPUT_VERSION,
                'created_by' => $author->id,
                'template_key' => $template?->key,
                // §15, §30: what the template said AT THIS MOMENT. Taken once
                // and never read back, so editing the template afterwards
                // changes nothing here (§14).
                'template_snapshot' => $template?->snapshot(),
                ...$attributes,
            ]);

            $this->buildSections($report, $plan, $yearEndMoment);

            return $report;
        });

        $this->composer->generate($report);

        $this->audit->record(
            'report.created',
            $report,
            $author,
            summary: "Relatório «{$report->title}» criado como rascunho.",
            properties: ['type' => $type->value, 'scope' => $report->scope_label],
        );

        return $report->fresh(['sections']) ?? $report;
    }

    /**
     * WHICH SECTIONS, IN WHAT ORDER — the three sources, in precedence order.
     *
     * An explicit list from the creation form wins: the teacher just ticked
     * those boxes. A template comes next, bringing its own order with it. The
     * catalogue's defaults are the floor.
     *
     * @param  list<string>|null  $chosen
     */
    protected function planFor(ReportType $type, ?array $chosen, ?ReportTemplate $template, bool $yearEnd = false): SectionPlan
    {
        if ($template !== null) {
            $plan = SectionPlan::fromTemplate($type, $this->capabilities, $template->sections());

            // The template arranges; an explicit checklist decides what prints.
            // Letting either one win outright would throw the other away.
            if ($chosen !== null) {
                return $plan->withInclusion($chosen);
            }

            // NO FIM DO ANO, o modelo arruma mas não decide o que se imprime: os modelos foram feitos
            // para relatórios de período e não conhecem as secções anuais. Ficam as do fim do ano.
            if ($yearEnd) {
                $defaults = SectionPlan::defaultFor($type, $this->capabilities, true)->entries;

                return $plan->withInclusion(array_values(array_map(
                    fn (array $entry): string => $entry['key']->value,
                    array_filter($defaults, fn (array $entry): bool => $entry['included']),
                )));
            }

            return $plan;
        }

        if ($chosen !== null) {
            return SectionPlan::fromChosenKeys($type, $this->capabilities, $chosen);
        }

        return SectionPlan::defaultFor($type, $this->capabilities, $yearEnd);
    }

    /**
     * A template's tone applies only where the caller did not state one.
     *
     * `$callerWasSilent` is true when no explicit section list was posted,
     * which is the same signal: the creation form sends both together, so a
     * form that named sections also named a tone.
     */
    protected function toneFrom(ReportTemplate $template, ReportTone $tone, bool $callerWasSilent): ReportTone
    {
        return $callerWasSilent ? ($template->tone() ?? $tone) : $tone;
    }

    /**
     * O momento «final do ano» em que o relatório se apoia, ou null se o relatório não se
     * apoia em nenhum ou o momento é de outro tipo. Lê-se do `assessment_moment_id` que o
     * envelope vai guardar, para que nenhum chamador tenha de o repetir.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function yearEndMomentFrom(array $attributes): ?AssessmentMoment
    {
        $momentId = $attributes['assessment_moment_id'] ?? null;

        if ($momentId === null) {
            return null;
        }

        $moment = AssessmentMoment::query()->find($momentId);

        return $moment instanceof AssessmentMoment && $moment->kind === AssessmentMomentKind::YearFinal ? $moment : null;
    }

    /** O nome do último período, tal como o momento o guardou; é o que identifica a estatística do relatório do ano. */
    public static function periodLabelOf(AssessmentMoment $moment): ?string
    {
        $snapshot = data_get($moment->statistics, 'period.label_snapshot');

        if (is_string($snapshot) && $snapshot !== '') {
            return $snapshot;
        }

        $label = $moment->academicPeriod?->label;

        return $label === null ? null : (string) $label;
    }

    protected function buildSections(Report $report, SectionPlan $plan, ?AssessmentMoment $yearEndMoment = null): void
    {
        $definitions = [];

        foreach ($this->capabilities->sectionsFor($report->type) as $definition) {
            $definitions[$definition->key->value] = $definition;
        }

        $periodLabel = $yearEndMoment === null ? null : self::periodLabelOf($yearEndMoment);
        $position = 0;

        foreach ($plan->entries as $entry) {
            $definition = $definitions[$entry['key']->value] ?? null;

            // Uma secção do fecho do ano não existe fora de um relatório do final do ano:
            // nem desligada. Assim nunca aparece vazia noutro relatório.
            if ($definition?->yearEndOnly === true && $yearEndMoment === null) {
                continue;
            }

            $position += 10;

            $report->sections()->create([
                'key' => $entry['key']->value,
                'heading' => $definition?->headingFor($yearEndMoment !== null, $periodLabel) ?? $entry['key']->value,
                'position' => $position,
                // Every allowed section gets a row; `included` is what decides
                // whether it prints. Keeping the row means a teacher can turn a
                // section back on without losing what was in it (§45, §36).
                'included' => $entry['included'],
            ]);
        }
    }

    /**
     * The temporal scope, decided once (§29).
     *
     * @return array<string, mixed>
     */
    protected function scopeFor(?AcademicPeriod $period, ?InterimAssessment $interim, ?AssessmentMoment $moment = null): array
    {
        if ($moment !== null) {
            return self::momentScope($moment);
        }

        if ($interim !== null) {
            return [
                'scope_kind' => ReportScopeKind::Interim,
                'scope_label' => $interim->name.' ('.$interim->reference_date->format('d/m/Y').')',
                'starts_on' => null,
                'ends_on' => $interim->reference_date,
            ];
        }

        if ($period !== null) {
            return [
                'scope_kind' => ReportScopeKind::Period,
                'scope_label' => (string) $period->label,
                'starts_on' => $period->starts_on,
                'ends_on' => $period->ends_on,
            ];
        }

        // No period chosen: the report covers the year so far, and says so
        // rather than leaving the reader to guess from an unlabelled figure.
        return [
            'scope_kind' => ReportScopeKind::Year,
            'scope_label' => 'Ano letivo até ao momento',
            'starts_on' => null,
            'ends_on' => null,
        ];
    }

    /**
     * O âmbito de um relatório sobre uma VERSÃO de um momento consolidado: o intervalo do
     * momento, até à sua data de referência (D3). Também o usa a atualização de versão.
     *
     * @return array<string, mixed>
     */
    public static function momentScope(AssessmentMoment $moment): array
    {
        return [
            'scope_kind' => ReportScopeKind::Moment,
            'scope_label' => $moment->label.' ('.$moment->reference_date->format('d/m/Y').', versão '.$moment->version.')',
            'starts_on' => $moment->interval_starts_on,
            'ends_on' => $moment->reference_date,
        ];
    }

    protected function defaultTitle(
        ReportType $type,
        string $subject,
        ?AcademicPeriod $period,
        ?InterimAssessment $interim,
        ?AssessmentMoment $moment = null,
    ): string {
        $when = match (true) {
            $moment !== null => $moment->label,
            $interim !== null => $interim->name,
            $period !== null => (string) $period->label,
            default => 'Ano letivo',
        };

        return $type->label().' · '.$subject.' · '.$when;
    }
}
