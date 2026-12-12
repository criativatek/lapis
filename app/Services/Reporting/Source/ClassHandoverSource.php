<?php

namespace App\Services\Reporting\Source;

use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentStatus;
use App\Models\ClassCharacterisation;
use App\Models\Classification;
use App\Models\ClassificationStatus;
use App\Models\Enrollment;
use App\Models\FormalMomentState;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\InterventionStatus;
use App\Models\Lesson;
use App\Models\Report;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Assessment\InstrumentCompleteness;
use App\Services\Assessment\Moments\SuggestFormalMoments;
use App\Services\Dashboard\DashboardContext;
use App\Services\Dashboard\PendingWork;
use App\Services\Evidence\Followup\AssessmentPeriodTimeline;
use App\Services\Evidence\Followup\RecordFollowupCaseBook;
use App\Services\Lessons\ClassLessonRecord;
use App\Services\Reporting\ClassDocuments\ClassMeasuresMap;
use App\Support\Entitlements\Entitlements;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Os factos da SÍNTESE DE PASSAGEM DE TESTEMUNHO de uma turma (E15-6; docs/domain-model.md
 * §10.8, docs/reports-class-documents.md).
 *
 * NÃO CALCULA NADA DE NOVO. Cada bloco é a leitura que outro ecrã ou documento já faz, pelo
 * mesmo serviço e com as mesmas regras de minimização:
 *
 *  - aulas ......... ClassLessonRecord (o do relatório de turma) — só os totais;
 *  - avaliação ..... os elementos da turma, InstrumentCompleteness (o progresso da
 *                    correção) e os momentos válidos;
 *  - medidas ....... ClassMeasuresMap (o Mapa de Medidas, com as adaptações à avaliação):
 *                    só designações do catálogo, só o que está disponível para relatórios;
 *  - a acompanhar .. RecordFollowupCaseBook (os alertas dos registos «por tratar»);
 *  - pendências .... PendingWork (o «O que tenho de fazer» do Painel), pedido só para
 *                    esta turma, e SuggestFormalMoments (os momentos por consolidar).
 *
 * O QUE NUNCA SE LÊ AQUI, por construção — não há uma única consulta a estas tabelas nem a
 * estas colunas: lembretes pessoais, caderno da turma, comentários privados nos elementos,
 * sequências de aulas, planos de aula, o motivo de uma ausência do professor, a causa de
 * uma aula não realizada e a especificação perante a greve (as aulas não lecionadas saem
 * SOMADAS, sem distinguir ausência de outra causa), e tudo o que é do acompanhamento
 * individual (diário, objetivos, caderneta, pedidos de colaboração, medidas ancoradas no
 * aluno). Nenhuma IA. ClassHandoverPrivacyTest afirma-o tipo a tipo.
 *
 * OS NOMES SÓ ENTRAM SE O AUTOR O PEDIU (`name_students`, como em qualquer relatório da
 * turma): sem a opção, as medidas e os alertas saem contados e os nomes nem chegam aos
 * factos — o que não está nos dados não pode aparecer no documento.
 *
 * «HOJE» É O DIA DA ORGANIZAÇÃO (`Organization::today()`). O intervalo termina, no máximo,
 * hoje. A situação da turma, as medidas, os alertas e as pendências são as do dia em que
 * o documento é gerado; as aulas, os sumários e os elementos realizados são os do intervalo.
 *
 * NÚMERO DE CONSULTAS CONSTANTE: nenhuma consulta dentro de um ciclo por aluno, por aula
 * ou por elemento.
 */
class ClassHandoverSource implements ReportSource
{
    /** Quantos sumários entram na lista compacta (os mais recentes do intervalo). */
    public const SUMMARY_LIMIT = 10;

    /** Um sumário mais comprido do que isto sai cortado, com reticências. */
    public const SUMMARY_EXCERPT = 400;

    /** O mesmo para a caracterização da turma. */
    public const CHARACTERISATION_EXCERPT = 1200;

    public function __construct(
        protected Entitlements $entitlements,
        protected ClassLessonRecord $lessonRecord,
        protected InstrumentCompleteness $completeness,
        protected SuggestFormalMoments $formalMoments,
        protected ClassMeasuresMap $measuresMap,
        protected RecordFollowupCaseBook $followupCases,
        protected PendingWork $pendingWork,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function factsFor(Report $report): array
    {
        $class = $report->schoolClass;

        if (! $class instanceof SchoolClass) {
            return ['available' => false];
        }

        $class->loadMissing(['subject', 'academicYear', 'organization', 'profileVersion.profile']);

        $organization = $class->organization;
        $now = CarbonImmutable::now($organization->timezone);
        $today = $organization->today()->toDateString();

        $from = $report->starts_on?->toDateString() ?? $class->academicYear->starts_on->toDateString();
        $to = $report->ends_on?->toDateString() ?? $today;
        // Nunca para lá de hoje: um intervalo aberto ao futuro não descreve nada.
        $to = $to > $today ? $today : $to;
        $to = $to < $from ? $from : $to;

        $names = $report->namesStudents();
        $timeline = AssessmentPeriodTimeline::forYear((int) $class->academic_year_id);

        return [
            'available' => true,
            'class' => [
                'label' => $class->label,
                'grade_level' => $class->grade_level,
                'subject' => $class->subject->name,
                'academic_year' => $class->academicYear->label,
                'profile_version' => $class->profileVersion?->profile?->name,
            ],
            'interval' => ['from' => $from, 'to' => $to],
            'today' => $today,
            'names_students' => $names,
            'author' => ['name' => $report->author?->name],
            'roster' => $this->rosterFacts($class, $from, $to),
            'characterisation' => $this->characterisationFacts($class),
            'lessons' => $this->lessonFacts($class, $from, $to, $now),
            'assessment' => $this->assessmentFacts($class, $from, $to),
            'measures' => $this->measureFacts($class, $names),
            'attention' => $this->attentionFacts($class, $timeline, $names),
            'pending' => $this->pendingFacts($report, $class, $timeline, $now),
        ];
    }

    /**
     * Quantos alunos a turma tem hoje, e quem entrou e saiu no intervalo.
     *
     * «Entrada» é a entrada tardia que a inscrição já regista (`is_late_entry`): no início
     * do ano todos os alunos têm a mesma data de inscrição, e contá-los como entradas seria
     * inventar um critério. Uma saída sem data conta-se à parte, como no relatório de turma.
     *
     * @return array<string, int>
     */
    protected function rosterFacts(SchoolClass $class, string $from, string $to): array
    {
        $enrollments = $class->enrollments()->get(['id', 'class_id', 'status', 'enrolled_on', 'left_on', 'is_late_entry']);

        $inInterval = fn (?string $date): bool => $date !== null && $date >= $from && $date <= $to;
        $departed = $enrollments->reject(fn (Enrollment $enrollment): bool => $enrollment->status->isCurrent());

        return [
            'active' => $enrollments->filter(fn (Enrollment $enrollment): bool => $enrollment->status->isCurrent())->count(),
            'entered' => $enrollments
                ->filter(fn (Enrollment $enrollment): bool => $enrollment->is_late_entry && $inInterval($enrollment->enrolled_on->toDateString()))
                ->count(),
            'left' => $departed->filter(fn (Enrollment $enrollment): bool => $inInterval($enrollment->left_on?->toDateString()))->count(),
            'left_without_date' => $departed->filter(fn (Enrollment $enrollment): bool => $enrollment->left_on === null)->count(),
        ];
    }

    /**
     * A caracterização DA TURMA (o resumo do grupo), se existir. Nunca a de um aluno.
     *
     * @return array{summary: string|null, updated_on: string|null}
     */
    protected function characterisationFacts(SchoolClass $class): array
    {
        $characterisation = ClassCharacterisation::query()->where('class_id', $class->getKey())->first();
        $summary = self::excerpt($characterisation?->summary, self::CHARACTERISATION_EXCERPT);

        return [
            'summary' => $summary,
            'updated_on' => $summary === null ? null : $characterisation?->last_updated_at?->toDateString(),
        ];
    }

    /**
     * As aulas do intervalo e a matéria lecionada.
     *
     * Do registo das aulas saem SÓ OS TOTAIS: a causa agregada de uma aula não realizada
     * («Greve: 2») fica de fora, e as ausências do professor somam-se às aulas não
     * realizadas num só número — quem recebe a turma precisa de saber quantas aulas não se
     * deram, não porquê. O último número de lição lê-se das mesmas linhas, por contexto
     * (a turma, ou cada turno quando a turma se desdobra).
     *
     * @return array<string, mixed>
     */
    protected function lessonFacts(SchoolClass $class, string $from, string $to, CarbonImmutable $now): array
    {
        if (! $this->entitlements->canRead('lessons')) {
            return ['available' => false];
        }

        $record = $this->lessonRecord->for($class, $from, $to, $now);
        $totals = $record['totals'];

        $lastNumbers = [];

        foreach ($record['rows'] as $row) {
            if ($row['lesson_number'] !== null) {
                $lastNumbers[$row['context_label']] = [
                    'context' => $row['context_label'],
                    'number' => Lesson::formatLessonNumber($row['lesson_number'], $row['lesson_number_end']),
                    'date' => $row['date'],
                ];
            }
        }

        $withSummary = Lesson::query()
            ->where('class_id', $class->getKey())
            ->whereDate('starts_at', '>=', $from)
            ->whereDate('starts_at', '<=', $to)
            ->whereHas('summary', fn (Builder $query) => $query->whereNotNull('content')->whereRaw("TRIM(content) <> ''"));

        $summaryCount = (clone $withSummary)->count();

        $timezone = $class->organization->timezone;

        $summaries = $withSummary
            ->with(['summary:id,lesson_id,content', 'classGroup'])
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->limit(self::SUMMARY_LIMIT)
            ->get()
            ->map(function (Lesson $lesson) use ($class, $timezone): array {
                // A turma já carregada, entregue à aula: contextLabel() lê-a.
                $lesson->setRelation('schoolClass', $class);

                return [
                    'date' => $lesson->starts_at->copy()->setTimezone($timezone)->toDateString(),
                    'number' => $lesson->lessonNumberLabel(),
                    'context' => $lesson->contextLabel(),
                    // Só o sumário. Nunca os recursos, o TPC nem as notas antigas da aula.
                    'content' => (string) self::excerpt($lesson->summary?->content, self::SUMMARY_EXCERPT),
                ];
            })
            ->all();

        return [
            'available' => true,
            'totals' => [
                'planned' => $totals['planned'],
                'taught' => $totals['subject_development'],
                'other_activity' => $totals['class_external_activity'],
                // Ausência do professor + aula não realizada, num só número e sem causa.
                'not_taught' => $totals['teacher_absent'] + $totals['not_held'],
                'not_recorded' => $totals['not_recorded'],
            ],
            'last_numbers' => array_values($lastNumbers),
            'summaries' => array_values($summaries),
            'summaries_total' => $summaryCount,
        ];
    }

    /**
     * A avaliação: o perfil em vigor, os elementos do intervalo e os que vêm depois, o
     * estado das classificações e os momentos consolidados. SEM NOTAS POR ALUNO: essas
     * leem-se na Pauta e no Quadro Síntese, que quem leciona a turma já abre.
     *
     * Dos elementos só o título, a data, o tipo e o estado — nunca a descrição, as notas
     * internas nem os comentários privados por aluno.
     *
     * @return array<string, mixed>
     */
    protected function assessmentFacts(SchoolClass $class, string $from, string $to): array
    {
        if (! $this->entitlements->canRead('instruments')) {
            return ['available' => false];
        }

        /** @var EloquentCollection<int, Instrument> $instruments */
        $instruments = Instrument::query()
            ->where('class_id', $class->getKey())
            ->whereNotIn('status', InstrumentStatus::hiddenFromDashboard())
            ->whereDate('applied_on', '>=', $from)
            ->with('type:id,name')
            ->orderBy('applied_on')
            ->orderBy('id')
            ->get();

        /** @var EloquentCollection<int, Instrument> $inCorrection */
        $inCorrection = $instruments->filter(fn (Instrument $instrument): bool => $instrument->status === InstrumentStatus::InCorrection)->values();
        $progress = $inCorrection->isEmpty() ? collect() : $this->completeness->forMany($inCorrection);

        $done = [];
        $upcoming = [];

        foreach ($instruments as $instrument) {
            $date = $instrument->applied_on->toDateString();
            $row = [
                'date' => $date,
                'title' => $instrument->title,
                'type' => $instrument->type?->name,
                'status' => $instrument->status->value,
                'status_label' => $instrument->status->label(),
                'counts' => (bool) $instrument->counts_toward_classification,
            ];

            if ($date > $to) {
                $upcoming[] = $row;

                continue;
            }

            $counts = $progress->get($instrument->id);

            $done[] = [
                ...$row,
                'corrected' => $counts === null ? null : (int) $counts['completed'],
                'applicable' => $counts === null ? null : (int) $counts['applicable'],
            ];
        }

        $version = $class->profileVersion;

        return [
            'available' => true,
            'profile' => $version === null ? null : [
                'name' => $version->profile?->name,
                'version' => $version->version_number,
            ],
            'done' => $done,
            'upcoming' => $upcoming,
            'classifications' => $this->classificationCounts($class),
            'moments' => AssessmentMoment::query()
                ->where('class_id', $class->getKey())
                ->where('status', AssessmentMomentStatus::Valid->value)
                ->orderBy('reference_date')
                ->orderBy('id')
                ->get(['id', 'kind', 'label', 'reference_date'])
                ->map(fn (AssessmentMoment $moment): array => [
                    'label' => $moment->label,
                    'kind_label' => $moment->kind->label(),
                    'reference_date' => $moment->reference_date->toDateString(),
                ])
                ->all(),
        ];
    }

    /**
     * Quantas classificações da turma estão em cada estado (as substituídas não contam).
     *
     * @return array{proposed: int, confirmed: int, published: int}
     */
    protected function classificationCounts(SchoolClass $class): array
    {
        $counts = Classification::query()
            ->join('enrollments', 'classifications.enrollment_id', '=', 'enrollments.id')
            ->where('enrollments.class_id', $class->getKey())
            ->whereIn('classifications.status', [
                ClassificationStatus::Proposed->value,
                ClassificationStatus::Confirmed->value,
                ClassificationStatus::Published->value,
            ])
            ->selectRaw('classifications.status as status, count(*) as total')
            ->groupBy('classifications.status')
            ->toBase()
            ->pluck('total', 'status');

        return [
            'proposed' => (int) ($counts[ClassificationStatus::Proposed->value] ?? 0),
            'confirmed' => (int) ($counts[ClassificationStatus::Confirmed->value] ?? 0),
            'published' => (int) ($counts[ClassificationStatus::Published->value] ?? 0),
        ];
    }

    /**
     * As medidas PLANEADAS OU EM CURSO, lidas do Mapa de Medidas — e portanto com as regras
     * dele: só designações do catálogo (nunca texto do professor), só o que está disponível
     * para relatórios, só alunos ativos, uma medida de grupo só nos seus participantes, e
     * só as medidas da turma (as ancoradas no acompanhamento de um aluno nunca entram).
     *
     * Por omissão saem as designações e quantos alunos cada uma alcança; a lista por aluno
     * só com `name_students`.
     *
     * @return array<string, mixed>
     */
    protected function measureFacts(SchoolClass $class, bool $names): array
    {
        if (! $this->entitlements->canRead('interventions')) {
            return ['available' => false];
        }

        $map = $this->measuresMap->build($class, showImplemented: true, showPlanned: true, showAdaptations: true);

        $planned = InterventionStatus::New->label();
        $inProgress = InterventionStatus::InProgress->label();

        /** @var array<string, array{label: string, state: string, students: int, class_wide: bool}> $designations */
        $designations = [];

        $collect = function (array $items, ?string $fixedState) use ($inProgress): array {
            $kept = [];

            foreach ($items as $item) {
                $state = $fixedState ?? ($item['status'] ?? null);

                // Da coluna «Implementadas» só as que estão em curso: as concluídas e as
                // suspensas já não se aplicam a quem chega.
                if ($fixedState === null && $state !== $inProgress) {
                    continue;
                }

                $kept[] = ['label' => (string) $item['label'], 'state' => (string) $state, 'group' => (bool) ($item['group'] ?? false)];
            }

            return $kept;
        };

        $touch = function (array $item, bool $classWide) use (&$designations): void {
            $key = $item['label'].'|'.$item['state'];
            $designations[$key] ??= ['label' => $item['label'], 'state' => $item['state'], 'students' => 0, 'class_wide' => false];

            if ($classWide) {
                $designations[$key]['class_wide'] = true;
            } else {
                $designations[$key]['students']++;
            }
        };

        foreach ([...$collect($map['class_wide']['implemented'], null), ...$collect($map['class_wide']['planned'], $planned)] as $item) {
            $touch($item, true);
        }

        $students = [];

        foreach ($map['students'] as $student) {
            $items = [...$collect($student['implemented'], null), ...$collect($student['planned'], $planned)];

            if ($items === []) {
                continue;
            }

            // Uma designação conta uma vez por aluno, mesmo que venha de duas medidas.
            $seen = [];

            foreach ($items as $item) {
                $key = $item['label'].'|'.$item['state'];

                if (! isset($seen[$key])) {
                    $seen[$key] = true;
                    $touch($item, false);
                }
            }

            $students[] = [
                'number' => $student['number'],
                'name' => $student['name'],
                'measures' => array_values(array_unique(array_map(
                    fn (array $item): string => $item['label'].' ('.$item['state'].($item['group'] ? ', em grupo' : '').')',
                    $items,
                ))),
            ];
        }

        $designations = array_values($designations);
        usort($designations, fn (array $a, array $b): int => [$a['label'], $a['state']] <=> [$b['label'], $b['state']]);

        $adaptations = (array) ($map['adaptations'] ?? []);
        $adaptationStudents = (array) ($adaptations['students'] ?? []);

        $byAdaptation = [];

        foreach ($adaptationStudents as $student) {
            foreach ((array) $student['adaptations'] as $label) {
                $byAdaptation[(string) $label] = ($byAdaptation[(string) $label] ?? 0) + 1;
            }
        }

        ksort($byAdaptation);

        return [
            'available' => true,
            'designations' => $designations,
            'students_with_measures' => count($students),
            // Os nomes só existem nos factos quando o autor pediu a lista por aluno.
            'students' => $names ? $students : [],
            'adaptations' => [
                'count' => (int) ($adaptations['count'] ?? 0),
                'class_wide' => array_values((array) ($adaptations['class_wide'] ?? [])),
                'by_designation' => array_map(
                    fn (string $label, int $count): array => ['label' => $label, 'students' => $count],
                    array_keys($byAdaptation),
                    $byAdaptation,
                ),
                'students' => $names ? array_values($adaptationStudents) : [],
            ],
        ];
    }

    /**
     * OS ALUNOS A ACOMPANHAR SÃO OS QUE OS REGISTOS JÁ ASSINALAM: os alertas de acumulação
     * «por tratar» (três ou mais ocorrências da mesma categoria no período), exatamente os
     * que o Painel e a página dos Registos mostram. Nenhum critério novo.
     *
     * @return array<string, mixed>
     */
    protected function attentionFacts(SchoolClass $class, AssessmentPeriodTimeline $timeline, bool $names): array
    {
        if (! $this->entitlements->canRead('records')) {
            return ['available' => false];
        }

        // Sem os nomes pedidos, nenhuma identidade é carregada (nem decifrada).
        $alerts = $this->followupCases->pendingAlerts([(int) $class->getKey()], $timeline, null, $names);

        $byCategory = [];
        $rows = [];

        foreach ($alerts as $alert) {
            $case = $alert['case'];
            $label = $case->category->label();
            $byCategory[$label] = ($byCategory[$label] ?? 0) + 1;

            if ($names) {
                $rows[] = [
                    'number' => $case->enrollment?->class_number,
                    'name' => (string) (optional($case->enrollment?->student?->identity)->display_name ?? '(sem identidade)'),
                    'category' => $label,
                    'occurrences' => (int) $alert['occurrences'],
                    'period' => $case->academicPeriod?->label,
                ];
            }
        }

        ksort($byCategory);
        usort($rows, fn (array $a, array $b): int => [$a['number'] ?? PHP_INT_MAX, $a['name'], $a['category'], (string) $a['period']]
            <=> [$b['number'] ?? PHP_INT_MAX, $b['name'], $b['category'], (string) $b['period']]);

        return [
            'available' => true,
            'alerts' => $alerts->count(),
            'by_category' => array_map(
                fn (string $label, int $count): array => ['label' => $label, 'alerts' => $count],
                array_keys($byCategory),
                $byCategory,
            ),
            'rows' => $rows,
        ];
    }

    /**
     * AS PENDÊNCIAS SÃO AS DO PAINEL, pedidas só para esta turma: sumários por registar,
     * elementos em correção com alunos por corrigir, elementos aplicados sem correção
     * iniciada, classificações por confirmar e por publicar, alertas dos registos por
     * tratar e medidas com a revisão em atraso (PendingWork); e os momentos de avaliação
     * por consolidar (SuggestFormalMoments). Nada se decide aqui.
     *
     * @return array<string, mixed>
     */
    protected function pendingFacts(Report $report, SchoolClass $class, AssessmentPeriodTimeline $timeline, CarbonImmutable $now): array
    {
        $author = $report->author;

        if (! $author instanceof User) {
            return ['available' => false];
        }

        $hasLessons = $this->entitlements->canRead('lessons');
        $hasAssessments = $this->entitlements->canRead('assessments');
        $hasRecords = $this->entitlements->canRead('records');
        $hasInterventions = $this->entitlements->canRead('interventions');

        $painelNow = $now->setTimezone(DashboardContext::TIMEZONE);

        // O contexto do Painel reduzido a esta turma. Nenhuma consulta corre aqui: é um
        // valor, e PendingWork lê com ele o que leria para todas as turmas do professor.
        $context = new DashboardContext(
            teacher: $author,
            academicYear: $class->academicYear,
            now: $painelNow,
            classes: new EloquentCollection([$class]),
            tones: [],
            timeline: $timeline,
            currentPeriod: $timeline->periodOn($painelNow),
            hasLessons: $hasLessons,
            hasCalendar: false,
            hasAssessments: $hasAssessments,
            hasRecords: $hasRecords,
            hasInterventions: $hasInterventions,
            hasSelfAssessments: false,
            weekOccurrences: [],
            currentAcademicYear: $class->academicYear,
        );

        $work = $this->pendingWork->for($context);
        $perClass = $work['per_class'][(int) $class->getKey()] ?? [];

        $toConsolidate = [];

        if ($this->entitlements->canRead('results')) {
            foreach ($this->formalMoments->for($class, $painelNow) as $moment) {
                if ($moment['state'] === FormalMomentState::ToConsolidate->value) {
                    $toConsolidate[] = (string) $moment['title'];
                }
            }
        }

        return [
            'available' => true,
            'summaries_missing' => $hasLessons ? (int) ($perClass['summaries_missing'] ?? 0) : null,
            'corrections' => $hasAssessments ? array_map(fn (array $item): array => [
                'title' => (string) $item['title'],
                'applied_on' => (string) $item['applied_on'],
                'pending_students' => (int) $item['pending_students'],
                'applicable_students' => (int) $item['applicable_students'],
            ], $work['corrections']['items']) : null,
            'applied_without_correction' => $hasAssessments ? (int) $work['corrections']['applied_without_correction'] : null,
            'classifications_proposed' => $hasAssessments ? (int) ($perClass['classifications_proposed'] ?? 0) : null,
            'classifications_confirmed' => $hasAssessments ? (int) ($perClass['classifications_confirmed'] ?? 0) : null,
            'moments_to_consolidate' => $toConsolidate,
            'record_alerts' => $hasRecords ? (int) ($perClass['alerts'] ?? 0) : null,
            'measure_reviews' => $hasInterventions ? (int) ($perClass['reviews'] ?? 0) : null,
        ];
    }

    /** Texto numa só linha, aparado, cortado no limite com reticências; vazio ⇒ null. */
    protected static function excerpt(?string $text, int $limit): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text));

        if ($text === '') {
            return null;
        }

        return mb_strlen($text) > $limit ? rtrim(mb_substr($text, 0, $limit - 1)).'…' : $text;
    }
}
