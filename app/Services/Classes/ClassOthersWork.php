<?php

namespace App\Services\Classes;

use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\AuditEvent;
use App\Models\CharacterisationRevision;
use App\Models\ClassCharacterisation;
use App\Models\ClassificationScope;
use App\Models\ClassSubstitution;
use App\Models\ClassSubstitutionKind;
use App\Models\EnrollmentCharacterisation;
use App\Models\EvidenceKind;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\Intervention;
use App\Models\InterventionReview;
use App\Models\Lesson;
use App\Models\LessonOutcome;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\Report;
use App\Models\ReportStatus;
use App\Models\ReportType;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Audit\PlatformAuthorship;
use App\Support\Entitlements\Entitlements;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

/**
 * «ENQUANTO ESTEVE AUSENTE» (E15-5; docs/domain-model.md §12.6): o que OUTRAS PESSOAS criaram
 * ou alteraram numa turma entre duas datas, com a autoria.
 *
 * VISTA DERIVADA, SEM DADOS NOVOS. Cada bloco lê as colunas de autoria e os carimbos que as
 * tabelas da turma já têm; onde a tabela não guarda quem fez — o sumário de uma aula, a
 * criação e a alteração de um elemento de avaliação, a publicação das classificações —, lê o
 * acontecimento correspondente do registo de auditoria (`audit_events`), que é a única fonte
 * fiável dessa autoria. Da auditoria só se usa QUEM, QUANDO e SOBRE QUE OBJETO DA TURMA: nunca
 * o texto nem as propriedades, com duas exceções contadas (quantas classificações foram
 * publicadas e de que período; e se foi em acesso técnico, caso em que o autor é o suporte), e nunca um acontecimento cujo objeto quem lê não abriria.
 *
 * SÓ O QUE QUEM LÊ JÁ LÊ. Chega aqui quem leciona a turma sem ser observador
 * (`SchoolClassPolicy::viewOthersWork`). Todos os blocos são dados DA TURMA (§12.2), que essa
 * pessoa já lê nos ecrãs da turma; os relatórios entram só FINALIZADOS e só dos tipos que
 * `ReportPolicy::view` abre a quem leciona a turma. Por construção não há uma única consulta
 * a: lembretes pessoais, caderno da turma, comentários privados nos elementos, sequências,
 * outras atividades, a causa de uma aula não realizada ou o motivo de uma ausência (as aulas
 * não realizadas dizem-se «Não realizada», sem distinguir porquê), rascunhos de relatórios e
 * tudo o que é do acompanhamento individual (as medidas ancoradas num acompanhamento ficam de
 * fora). `ClassOthersWorkPrivacyTest` afirma-o tipo a tipo.
 *
 * «OUTRAS PESSOAS» = um autor conhecido diferente de quem lê. Um registo sem autor (restauro
 * de uma exportação, dados antigos) não entra: não se atribui a ninguém o que não se sabe.
 *
 * O INTERVALO é de dias civis da organização, inclusivos, e compara-se com o carimbo do ATO
 * (quando foi registado), não com a data da aula ou do elemento: é «o que foi feito enquanto
 * esteve ausente».
 *
 * NÚMERO DE CONSULTAS CONSTANTE, seja qual for o tamanho da turma ou do intervalo: nenhuma
 * consulta dentro de um ciclo (`ClassOthersWorkCompositionTest` conta-as).
 */
class ClassOthersWork
{
    /** Durante quantos dias depois de uma substituição temporária terminar a entrada se mostra. */
    public const WINDOW_DAYS = 90;

    /** O intervalo livre por omissão, quando a turma não teve nenhuma substituição. */
    public const DEFAULT_FREE_DAYS = 30;

    /**
     * Os acontecimentos da auditoria que dizem quem escreveu o sumário de uma aula. O PRIMEIRO
     * sumário de uma aula em preparação grava `lesson.prepared` (só `SaveLessonSummary` o
     * escreve), os seguintes `lesson.summary_saved`, e depois de lecionada `lesson.summary_reviewed`.
     */
    private const SUMMARY_EVENTS = ['lesson.prepared', 'lesson.summary_saved', 'lesson.summary_reviewed', 'lesson.summary_cleared'];

    /** Os que dizem quem criou ou alterou um elemento de avaliação. */
    private const INSTRUMENT_EVENTS = ['instrument.created', 'instrument.updated'];

    /** Os tipos de relatório que `ReportPolicy::view` abre a quem leciona a turma. */
    private const CLASS_REPORT_TYPES = [ReportType::SchoolClass, ReportType::Student, ReportType::Records, ReportType::ClassHandover];

    /** O «autor» do que foi feito em acesso técnico: nenhum utilizador tem este id. */
    private const SUPPORT_AUTHOR_ID = 0;

    public function __construct(protected Entitlements $entitlements) {}

    /** O autor de um acontecimento, sem o id do administrador num acesso técnico. */
    private static function authorOf(AuditEvent $event): int
    {
        return isset($event->properties['acting_as_user_id'])
            ? self::SUPPORT_AUTHOR_ID
            : (int) $event->causer_id;
    }

    /**
     * As substituições temporárias da turma, da mais recente para a mais antiga, com o
     * intervalo de cada uma (do início ao fim efetivo, ou até hoje se ainda decorre).
     *
     * @return list<array{ulid: string, name: string|null, from: string, to: string, current: bool}>
     */
    public function substitutionsOf(SchoolClass $class, Organization $organization): array
    {
        if ($organization->type !== OrganizationType::Institutional) {
            return [];
        }

        $today = $organization->today();

        $substitutions = ClassSubstitution::query()
            ->where('class_id', $class->getKey())
            ->where('kind', ClassSubstitutionKind::Temporary->value)
            ->with('user:id,name,anonymized_at')
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get();

        $list = [];

        foreach ($substitutions as $substitution) {
            [$from, $to] = $this->intervalOf($substitution, $organization, $today);

            $list[] = [
                'ulid' => $substitution->ulid,
                'name' => $substitution->user?->anonymized_at === null ? $substitution->user?->name : null,
                'from' => $from,
                'to' => $to,
                'current' => $substitution->isCurrent(),
            ];
        }

        return $list;
    }

    /**
     * A substituição temporária que justifica a entrada na página da turma: a que decorre, ou
     * a última que terminou há no máximo `WINDOW_DAYS` dias. `null` sem nenhuma — e sempre numa
     * conta pessoal, que não tem substituições.
     *
     * @return array{ulid: string, user_id: int, name: string|null, from: string, to: string, current: bool}|null
     */
    public function recentSubstitution(SchoolClass $class, Organization $organization): ?array
    {
        if ($organization->type !== OrganizationType::Institutional) {
            return null;
        }

        $today = $organization->today();
        $since = $today->subDays(self::WINDOW_DAYS)->toDateString();

        // Uma consulta; as poucas substituições de uma turma decidem-se aqui.
        $substitutions = ClassSubstitution::query()
            ->where('class_id', $class->getKey())
            ->where('kind', ClassSubstitutionKind::Temporary->value)
            ->with('user:id,name,anonymized_at')
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get();

        foreach ($substitutions as $substitution) {
            [$from, $to] = $this->intervalOf($substitution, $organization, $today);

            if ($substitution->isCurrent() || $to >= $since) {
                return [
                    'ulid' => $substitution->ulid,
                    'user_id' => (int) $substitution->user_id,
                    'name' => $substitution->user?->anonymized_at === null ? $substitution->user?->name : null,
                    'from' => $from,
                    'to' => $to,
                    'current' => $substitution->isCurrent(),
                ];
            }
        }

        return null;
    }

    /**
     * A linha da faixa da turma para o TITULAR que volta depois de uma substituição terminar:
     * quem substituiu, de quando a quando, e quantas aulas outros professores registaram nesse
     * intervalo. `null` se quem lê não é titular, se a última substituição ainda decorre (a
     * entrada da página da turma chega) ou se terminou há mais de `WINDOW_DAYS` dias.
     *
     * Dispensa-se no próprio dispositivo (`dismiss_key`, por pessoa e por substituição).
     *
     * @return array{substitution: string, name: string|null, from: string, to: string, lessons: int, href: string, dismiss_key: string}|null
     */
    public function returnNoticeFor(User $reader, SchoolClass $class, Organization $organization): ?array
    {
        $recent = $this->recentSubstitution($class, $organization);

        if ($recent === null || $recent['current'] || $recent['user_id'] === (int) $reader->getKey()) {
            return null;
        }

        if (! $class->teachers()->whereKey($reader->getKey())->wherePivot('role', 'owner')->exists()) {
            return null;
        }

        [$start, $end] = $this->bounds($recent['from'], $recent['to'], $organization);

        // Uma consulta: as aulas cujo resultado outra pessoa registou no intervalo.
        $lessons = $this->entitlements->canRead('lessons')
            ? Lesson::query()
                ->where('class_id', $class->getKey())
                ->where('outcome_recorded_by', '<>', $reader->getKey())
                ->whereBetween('outcome_recorded_at', [$start, $end])
                ->count()
            : 0;

        return [
            'substitution' => $recent['ulid'],
            'name' => $recent['name'],
            'from' => $recent['from'],
            'to' => $recent['to'],
            'lessons' => $lessons,
            'href' => "/classes/{$class->ulid}/trabalho-de-outros?substituicao={$recent['ulid']}",
            'dismiss_key' => 'lapispro:ausencia:'.$reader->getKey().':'.$recent['ulid'],
        ];
    }

    /**
     * Do início ao fim efetivo (ou até hoje, se ainda decorre), em dias civis da organização.
     * O fim efetivo é o dia em que terminou, ou o último dia de acesso se esse veio antes.
     *
     * @return array{string, string}
     */
    public function intervalOf(ClassSubstitution $substitution, Organization $organization, ?CarbonImmutable $today = null): array
    {
        $today ??= $organization->today();
        $from = $substitution->starts_on->toDateString();

        if ($substitution->isCurrent()) {
            $to = $today->toDateString();
        } else {
            $to = CarbonImmutable::parse($substitution->ended_at)->setTimezone($organization->timezone)->toDateString();

            if ($substitution->ends_on !== null && $substitution->ends_on->toDateString() < $to) {
                $to = $substitution->ends_on->toDateString();
            }
        }

        return [$from, $to < $from ? $from : $to];
    }

    /**
     * Tudo o que outras pessoas criaram ou alteraram na turma entre `$from` e `$to` (dias
     * civis da organização, inclusivos).
     *
     * @return array<string, mixed>
     */
    public function for(User $reader, SchoolClass $class, Organization $organization, string $from, string $to): array
    {
        [$start, $end] = $this->bounds($from, $to, $organization);
        $me = (int) $reader->getKey();

        $blocks = [
            'lessons' => $this->entitlements->canRead('lessons') ? $this->lessons($class, $organization, $me, $start, $end) : null,
            'instruments' => $this->entitlements->canRead('instruments') ? $this->instruments($class, $me, $start, $end) : null,
            'classifications' => $this->entitlements->canRead('assessments') ? $this->classifications($class, $me, $start, $end) : null,
            'moments' => $this->entitlements->canRead('results') ? $this->moments($class, $me, $start, $end) : null,
            'records' => $this->entitlements->canRead('records') ? $this->records($class, $me, $start, $end) : null,
            'measures' => $this->entitlements->canRead('interventions') ? $this->measures($class, $me, $start, $end) : null,
            'reports' => $this->entitlements->canRead('reports') ? $this->reports($class, $me, $start, $end) : null,
            'characterisation' => $this->characterisation($class, $me, $start, $end),
        ];

        $authorIds = [];

        array_walk_recursive($blocks, function (mixed $value, string|int $key) use (&$authorIds): void {
            if ($key === 'author_id' && is_int($value)) {
                $authorIds[$value] = true;
            }
        });

        // Uma consulta para todos os nomes. Uma conta encerrada e anonimizada sai sem nome.
        $names = $authorIds === [] ? collect() : User::query()
            ->whereIn('id', array_keys($authorIds))
            ->get(['id', 'name', 'anonymized_at'])
            ->mapWithKeys(fn (User $user): array => [(int) $user->getKey() => $user->anonymized_at === null ? $user->name : null]);

        $authors = [];

        foreach (array_keys($authorIds) as $id) {
            $authors[(string) $id] = $id === self::SUPPORT_AUTHOR_ID
                ? PlatformAuthorship::SUPPORT_AUTHOR
                : $names[$id] ?? null;
        }

        return [
            'interval' => ['from' => $from, 'to' => $to],
            'authors' => $authors,
            ...$blocks,
        ];
    }

    /**
     * AULAS E SUMÁRIOS. Por aula: a data, o número, o estado e o que outra pessoa registou nela
     * — o sumário (auditoria), o resultado e a assiduidade (colunas da aula). O estado de uma aula
     * que não se deu é sempre «Não realizada»: a causa e o motivo da ausência nunca saem.
     *
     * @return list<array<string, mixed>>
     */
    protected function lessons(SchoolClass $class, Organization $organization, int $me, string $start, string $end): array
    {
        $classLessons = Lesson::query()->where('class_id', $class->getKey())->select('id');

        $summaryEvents = AuditEvent::query()
            ->where('subject_type', 'Lesson')
            ->whereIn('subject_id', $classLessons)
            ->whereIn('event', self::SUMMARY_EVENTS)
            ->whereNotNull('causer_id')
            ->where('causer_id', '<>', $me)
            ->whereBetween('created_at', [$start, $end])
            ->get(['subject_id', 'causer_id', 'created_at', 'properties']);

        $summaryByLesson = [];

        foreach ($summaryEvents as $event) {
            $summaryByLesson[(int) $event->subject_id][self::authorOf($event)] = true;
        }

        /** @var EloquentCollection<int, Lesson> $lessons */
        $lessons = Lesson::query()
            ->where('class_id', $class->getKey())
            ->where(function (Builder $query) use ($summaryByLesson, $me, $start, $end): void {
                $query->whereIn('id', array_keys($summaryByLesson))
                    ->orWhere(fn (Builder $outcome) => $outcome->where('outcome_recorded_by', '<>', $me)->whereBetween('outcome_recorded_at', [$start, $end]))
                    ->orWhere(fn (Builder $attendance) => $attendance->where('attendance_recorded_by', '<>', $me)->whereBetween('attendance_recorded_at', [$start, $end]));
            })
            ->with('classGroup')
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();

        $rows = [];

        foreach ($lessons as $lesson) {
            $lesson->setRelation('schoolClass', $class);
            $acts = [];

            foreach (array_keys($summaryByLesson[(int) $lesson->getKey()] ?? []) as $authorId) {
                $acts[] = ['label' => 'Sumário', 'author_id' => $authorId];
            }

            if ($lesson->outcome_recorded_by !== null && (int) $lesson->outcome_recorded_by !== $me
                && $this->within($lesson->outcome_recorded_at, $start, $end)) {
                $acts[] = ['label' => 'Estado da aula', 'author_id' => (int) $lesson->outcome_recorded_by];
            }

            if ($lesson->attendance_recorded_by !== null && (int) $lesson->attendance_recorded_by !== $me
                && $this->within($lesson->attendance_recorded_at, $start, $end)) {
                $acts[] = ['label' => 'Assiduidade', 'author_id' => (int) $lesson->attendance_recorded_by];
            }

            if ($acts === []) {
                continue;
            }

            $rows[] = [
                'ulid' => $lesson->ulid,
                'date' => $lesson->starts_at->copy()->setTimezone($organization->timezone)->toDateString(),
                'number' => $lesson->lessonNumberLabel(),
                'context' => $lesson->classGroup?->label,
                'state' => self::lessonState($lesson),
                'acts' => $acts,
            ];
        }

        return $rows;
    }

    /**
     * ELEMENTOS DE AVALIAÇÃO. Por elemento: criado ou alterado (auditoria — a tabela não guarda
     * quem o criou), alunos classificados (`student_item_scores.assessed_by`), correção concluída
     * (`completed_by`) e anulação (`cancelled_by`). Do elemento só o título, a data, o tipo e o
     * estado — nunca a descrição, as notas internas nem os comentários por aluno.
     *
     * @return list<array<string, mixed>>
     */
    protected function instruments(SchoolClass $class, int $me, string $start, string $end): array
    {
        $classInstruments = Instrument::query()->where('class_id', $class->getKey())->select('id');

        $events = AuditEvent::query()
            ->where('subject_type', 'Instrument')
            ->whereIn('subject_id', $classInstruments)
            ->whereIn('event', self::INSTRUMENT_EVENTS)
            ->whereNotNull('causer_id')
            ->where('causer_id', '<>', $me)
            ->whereBetween('created_at', [$start, $end])
            ->get(['subject_id', 'causer_id', 'event', 'properties']);

        $edits = [];

        foreach ($events as $event) {
            $edits[(int) $event->subject_id][$event->event === 'instrument.created' ? 'Criado' : 'Alterado'][self::authorOf($event)] = true;
        }

        $scores = DB::table('student_item_scores')
            ->join('instruments', 'instruments.id', '=', 'student_item_scores.instrument_id')
            ->where('instruments.class_id', $class->getKey())
            ->whereNull('instruments.deleted_at')
            ->whereNotNull('student_item_scores.assessed_by')
            ->where('student_item_scores.assessed_by', '<>', $me)
            ->whereBetween('student_item_scores.assessed_at', [$start, $end])
            ->groupBy('student_item_scores.instrument_id', 'student_item_scores.assessed_by')
            ->selectRaw('student_item_scores.instrument_id as instrument_id, student_item_scores.assessed_by as author_id, count(distinct student_item_scores.enrollment_id) as students')
            ->get();

        $scored = [];

        foreach ($scores as $row) {
            $scored[(int) $row->instrument_id][(int) $row->author_id] = (int) $row->students;
        }

        /** @var EloquentCollection<int, Instrument> $instruments */
        $instruments = Instrument::query()
            ->where('class_id', $class->getKey())
            ->where(function (Builder $query) use ($edits, $scored, $me, $start, $end): void {
                $query->whereIn('id', array_values(array_unique([...array_keys($edits), ...array_keys($scored)])))
                    ->orWhere(fn (Builder $completed) => $completed->where('completed_by', '<>', $me)->whereBetween('completed_at', [$start, $end]))
                    ->orWhere(fn (Builder $cancelled) => $cancelled->where('cancelled_by', '<>', $me)->whereBetween('cancelled_at', [$start, $end]));
            })
            ->with('type:id,name')
            ->orderBy('applied_on')
            ->orderBy('id')
            ->get();

        $rows = [];

        foreach ($instruments as $instrument) {
            $id = (int) $instrument->getKey();
            $acts = [];

            foreach (['Criado', 'Alterado'] as $label) {
                foreach (array_keys($edits[$id][$label] ?? []) as $authorId) {
                    $acts[] = ['label' => $label, 'author_id' => $authorId];
                }
            }

            foreach ($scored[$id] ?? [] as $authorId => $students) {
                $acts[] = ['label' => $students === 1 ? 'Classificou 1 aluno' : "Classificou {$students} alunos", 'author_id' => $authorId];
            }

            if ($instrument->completed_by !== null && (int) $instrument->completed_by !== $me && $this->within($instrument->completed_at, $start, $end)) {
                $acts[] = ['label' => 'Correção concluída', 'author_id' => (int) $instrument->completed_by];
            }

            if ($instrument->cancelled_by !== null && (int) $instrument->cancelled_by !== $me && $this->within($instrument->cancelled_at, $start, $end)) {
                $acts[] = ['label' => 'Anulado', 'author_id' => (int) $instrument->cancelled_by];
            }

            if ($acts === []) {
                continue;
            }

            $rows[] = [
                'ulid' => $instrument->ulid,
                'title' => $instrument->title,
                'type' => $instrument->type?->name,
                'date' => $instrument->applied_on->toDateString(),
                'state' => $instrument->status->label(),
                'cancelled' => $instrument->status === InstrumentStatus::Cancelled,
                'acts' => $acts,
            ];
        }

        return $rows;
    }

    /**
     * CLASSIFICAÇÕES DE PERÍODO. Contadas por período, ato e autor: confirmadas
     * (`confirmed_by`), alteradas pelo professor (`overridden_by`), retificadas
     * (`rectified_by`) e publicadas (auditoria `classification.published`, sobre a turma —
     * a tabela não guarda quem publicou). A linha de uma retificação nasce com os carimbos
     * de confirmação e de alteração da mesma decisão: conta-se só como retificada. Sem notas por aluno: essas leem-se nas
     * Classificações e na Pauta.
     *
     * @return list<array{period: string, scope: string, label: string, count: int, author_id: int}>
     */
    protected function classifications(SchoolClass $class, int $me, string $start, string $end): array
    {
        $rows = DB::table('classifications')
            ->join('enrollments', 'enrollments.id', '=', 'classifications.enrollment_id')
            ->where('enrollments.class_id', $class->getKey())
            ->where(function ($query) use ($me, $start, $end): void {
                foreach (['confirmed', 'overridden', 'rectified'] as $act) {
                    $query->orWhere(fn ($inner) => $inner->where("classifications.{$act}_by", '<>', $me)->whereBetween("classifications.{$act}_at", [$start, $end]));
                }
            })
            ->get([
                'classifications.enrollment_id', 'classifications.academic_period_id', 'classifications.scope',
                'classifications.confirmed_by', 'classifications.confirmed_at',
                'classifications.overridden_by', 'classifications.overridden_at',
                'classifications.rectified_by', 'classifications.rectified_at',
            ]);

        $published = AuditEvent::query()
            ->where('subject_type', 'SchoolClass')
            ->where('subject_id', $class->getKey())
            ->where('event', 'classification.published')
            ->whereNotNull('causer_id')
            ->where('causer_id', '<>', $me)
            ->whereBetween('created_at', [$start, $end])
            ->get(['causer_id', 'properties']);

        $periodIds = [...$rows->pluck('academic_period_id')->all()];

        foreach ($published as $event) {
            $periodIds[] = $event->properties['period_id'] ?? null;
        }

        $periods = AcademicPeriod::query()
            ->whereIn('id', array_values(array_unique(array_filter($periodIds, fn (mixed $id): bool => is_numeric($id)))))
            ->get(['id', 'label', 'starts_on'])
            ->keyBy('id');

        /** @var array<string, array{period: string, scope: string, label: string, enrollments: array<int, true>, count: int, author_id: int, order: string}> $groups */
        $groups = [];

        $labels = ['confirmed' => 'Confirmadas', 'overridden' => 'Alteradas pelo professor', 'rectified' => 'Retificadas'];

        foreach ($rows as $row) {
            foreach ($labels as $act => $label) {
                if ($act !== 'rectified' && $row->rectified_at !== null) {
                    continue;
                }

                $by = $row->{"{$act}_by"};

                if ($by === null || (int) $by === $me || ! $this->within($row->{"{$act}_at"}, $start, $end)) {
                    continue;
                }

                $key = "{$row->academic_period_id}|{$row->scope}|{$act}|{$by}";
                $period = $periods->get((int) $row->academic_period_id);

                $groups[$key] ??= [
                    'period' => (string) ($period->label ?? 'Período'),
                    'scope' => self::scopeLabel((string) $row->scope),
                    'label' => $label,
                    'enrollments' => [],
                    'count' => 0,
                    'author_id' => (int) $by,
                    'order' => ($period?->starts_on?->toDateString() ?? '').'|'.$act,
                ];
                $groups[$key]['enrollments'][(int) $row->enrollment_id] = true;
            }
        }

        foreach ($published as $event) {
            $periodId = $event->properties['period_id'] ?? null;
            $period = is_numeric($periodId) ? $periods->get((int) $periodId) : null;
            $scope = (string) ($event->properties['scope'] ?? ClassificationScope::Period->value);
            $authorId = self::authorOf($event);
            $key = "{$periodId}|{$scope}|published|{$authorId}";

            $groups[$key] ??= [
                'period' => (string) ($period->label ?? 'Período'),
                'scope' => self::scopeLabel($scope),
                'label' => 'Publicadas',
                'enrollments' => [],
                'count' => 0,
                'author_id' => $authorId,
                'order' => ($period?->starts_on?->toDateString() ?? '').'|published',
            ];
            $groups[$key]['count'] += (int) ($event->properties['published'] ?? 0);
        }

        uasort($groups, fn (array $a, array $b): int => [$a['order'], $a['label']] <=> [$b['order'], $b['label']]);

        return array_values(array_map(fn (array $group): array => [
            'period' => $group['period'],
            'scope' => $group['scope'],
            'label' => $group['label'],
            'count' => $group['enrollments'] === [] ? $group['count'] : count($group['enrollments']),
            'author_id' => $group['author_id'],
        ], $groups));
    }

    /**
     * MOMENTOS DE AVALIAÇÃO consolidados, retificados ou anulados por outra pessoa.
     *
     * @return list<array<string, mixed>>
     */
    protected function moments(SchoolClass $class, int $me, string $start, string $end): array
    {
        $moments = AssessmentMoment::query()
            ->where('class_id', $class->getKey())
            ->where(function (Builder $query) use ($me, $start, $end): void {
                $query->where(fn (Builder $confirmed) => $confirmed->where('confirmed_by', '<>', $me)->whereBetween('confirmed_at', [$start, $end]))
                    ->orWhere(fn (Builder $annulled) => $annulled->where('annulled_by', '<>', $me)->whereBetween('annulled_at', [$start, $end]));
            })
            ->orderBy('reference_date')
            ->orderBy('id')
            ->get(['id', 'kind', 'label', 'reference_date', 'rectifies_id', 'confirmed_by', 'confirmed_at', 'annulled_by', 'annulled_at']);

        $rows = [];

        foreach ($moments as $moment) {
            $acts = [];

            if ($moment->confirmed_by !== null && (int) $moment->confirmed_by !== $me && $this->within($moment->confirmed_at, $start, $end)) {
                $acts[] = ['label' => $moment->rectifies_id === null ? 'Consolidado' : 'Retificado', 'author_id' => (int) $moment->confirmed_by];
            }

            if ($moment->annulled_by !== null && (int) $moment->annulled_by !== $me && $this->within($moment->annulled_at, $start, $end)) {
                $acts[] = ['label' => 'Anulado', 'author_id' => (int) $moment->annulled_by];
            }

            if ($acts !== []) {
                $rows[] = [
                    'label' => $moment->label,
                    'kind' => $moment->kind->label(),
                    'date' => $moment->reference_date->toDateString(),
                    'acts' => $acts,
                ];
            }
        }

        return $rows;
    }

    /**
     * REGISTOS PEDAGÓGICOS criados por outra pessoa, contados por tipo e autor
     * (`evidence_records.created_by`). A tabela não guarda quem alterou um registo: as
     * alterações não entram. O conteúdo lê-se na página dos Registos.
     *
     * @return list<array{kind: string, count: int, author_id: int}>
     */
    protected function records(SchoolClass $class, int $me, string $start, string $end): array
    {
        $rows = DB::table('evidence_records')
            ->where('class_id', $class->getKey())
            ->whereNull('deleted_at')
            ->whereNotNull('created_by')
            ->where('created_by', '<>', $me)
            ->whereBetween('created_at', [$start, $end])
            ->groupBy('kind', 'created_by')
            ->selectRaw('kind, created_by as author_id, count(*) as total')
            ->get();

        $list = [];

        foreach ($rows as $row) {
            $list[] = [
                'kind' => EvidenceKind::tryFrom((string) $row->kind)?->label() ?? (string) $row->kind,
                'count' => (int) $row->total,
                'author_id' => (int) $row->author_id,
            ];
        }

        usort($list, fn (array $a, array $b): int => [$a['kind'], $a['author_id']] <=> [$b['kind'], $b['author_id']]);

        return $list;
    }

    /**
     * MEDIDAS E ESTRATÉGIAS DA TURMA criadas (`interventions.created_by`) ou revistas
     * (`intervention_reviews.reviewed_by`) por outra pessoa. As ancoradas num acompanhamento
     * nunca entram — são do acompanhamento, não da turma.
     *
     * @return list<array<string, mixed>>
     */
    protected function measures(SchoolClass $class, int $me, string $start, string $end): array
    {
        $classMeasures = Intervention::query()
            ->where('class_id', $class->getKey())
            ->whereNull('accompaniment_id')
            ->select('id');

        $reviews = InterventionReview::query()
            ->whereIn('intervention_id', $classMeasures)
            ->whereNotNull('reviewed_by')
            ->where('reviewed_by', '<>', $me)
            ->whereBetween('created_at', [$start, $end])
            ->get(['intervention_id', 'reviewed_by']);

        $reviewed = [];

        foreach ($reviews as $review) {
            $reviewed[(int) $review->intervention_id][(int) $review->reviewed_by] = true;
        }

        $measures = Intervention::query()
            ->where('class_id', $class->getKey())
            ->whereNull('accompaniment_id')
            ->where(function (Builder $query) use ($reviewed, $me, $start, $end): void {
                $query->whereIn('id', array_keys($reviewed))
                    ->orWhere(fn (Builder $created) => $created->where('created_by', '<>', $me)->whereBetween('created_at', [$start, $end]));
            })
            ->orderBy('started_on')
            ->orderBy('id')
            ->get(['id', 'title', 'status', 'target_type', 'started_on', 'created_by', 'created_at']);

        $rows = [];

        foreach ($measures as $measure) {
            $acts = [];

            if ($measure->created_by !== null && (int) $measure->created_by !== $me && $this->within($measure->created_at, $start, $end)) {
                $acts[] = ['label' => 'Criada', 'author_id' => (int) $measure->created_by];
            }

            foreach (array_keys($reviewed[(int) $measure->getKey()] ?? []) as $authorId) {
                $acts[] = ['label' => 'Revista', 'author_id' => $authorId];
            }

            if ($acts !== []) {
                $rows[] = [
                    'title' => $measure->title,
                    'state' => $measure->status->label(),
                    'target' => $measure->target_type->label(),
                    'date' => $measure->started_on->toDateString(),
                    'acts' => $acts,
                ];
            }
        }

        return $rows;
    }

    /**
     * RELATÓRIOS DA TURMA FINALIZADOS por outro autor no intervalo. Os rascunhos de outro autor
     * são privados e nunca entram; só os tipos que quem leciona a turma lê.
     *
     * @return list<array{ulid: string, title: string, type: string, date: string, author_id: int}>
     */
    protected function reports(SchoolClass $class, int $me, string $start, string $end): array
    {
        return array_values(Report::query()
            ->where('class_id', $class->getKey())
            ->whereIn('type', array_map(fn (ReportType $type): string => $type->value, self::CLASS_REPORT_TYPES))
            ->where('status', ReportStatus::Finalized->value)
            ->whereNotNull('created_by')
            ->where('created_by', '<>', $me)
            ->whereBetween('finalized_at', [$start, $end])
            ->orderBy('finalized_at')
            ->orderBy('id')
            ->get(['id', 'ulid', 'title', 'type', 'finalized_at', 'created_by'])
            ->map(fn (Report $report): array => [
                'ulid' => $report->ulid,
                'title' => $report->title,
                'type' => $report->type->label(),
                'date' => $report->finalized_at?->toDateString() ?? '',
                'author_id' => (int) $report->created_by,
            ])
            ->all());
    }

    /**
     * ALTERAÇÕES À CARACTERIZAÇÃO, pelas revisões que a caracterização já guarda
     * (`characterisation_revisions.author_id`): a da turma, e a de quantos alunos, por autor.
     * Nunca o texto antigo nem o novo — esses leem-se na Caracterização.
     *
     * @return array{class: list<array{date: string, author_id: int}>, students: list<array{count: int, author_id: int}>}
     */
    protected function characterisation(SchoolClass $class, int $me, string $start, string $end): array
    {
        $revisions = CharacterisationRevision::query()
            ->whereNotNull('author_id')
            ->where('author_id', '<>', $me)
            ->whereBetween('created_at', [$start, $end])
            ->where(function (Builder $query) use ($class): void {
                $query->where(fn (Builder $own) => $own
                    ->where('characterisable_type', ClassCharacterisation::class)
                    ->whereIn('characterisable_id', ClassCharacterisation::query()->where('class_id', $class->getKey())->select('id')))
                    ->orWhere(fn (Builder $students) => $students
                        ->where('characterisable_type', EnrollmentCharacterisation::class)
                        ->whereIn('characterisable_id', EnrollmentCharacterisation::query()
                            ->whereIn('enrollment_id', $class->enrollments()->select('id'))
                            ->select('id')));
            })
            ->orderBy('created_at')
            ->get(['characterisable_type', 'characterisable_id', 'author_id', 'created_at']);

        $classLevel = [];
        $students = [];

        foreach ($revisions as $revision) {
            $authorId = (int) $revision->author_id;

            if ($revision->characterisable_type === ClassCharacterisation::class) {
                $classLevel[$authorId] = $revision->created_at->toDateString();

                continue;
            }

            $students[$authorId][(int) $revision->characterisable_id] = true;
        }

        return [
            'class' => array_map(fn (int $authorId, string $date): array => ['date' => $date, 'author_id' => $authorId], array_keys($classLevel), $classLevel),
            'students' => array_map(fn (int $authorId, array $ids): array => ['count' => count($ids), 'author_id' => $authorId], array_keys($students), $students),
        ];
    }

    /**
     * Os limites do intervalo como carimbos da aplicação: do início do primeiro dia ao fim do
     * último, no dia civil da organização.
     *
     * @return array{string, string}
     */
    public function bounds(string $from, string $to, Organization $organization): array
    {
        $appTimezone = (string) config('app.timezone');

        return [
            CarbonImmutable::parse($from, $organization->timezone)->startOfDay()->setTimezone($appTimezone)->toDateTimeString(),
            CarbonImmutable::parse($to, $organization->timezone)->endOfDay()->setTimezone($appTimezone)->toDateTimeString(),
        ];
    }

    private function within(mixed $at, string $start, string $end): bool
    {
        if ($at === null) {
            return false;
        }

        $value = CarbonImmutable::parse($at)->toDateTimeString();

        return $value >= $start && $value <= $end;
    }

    /** O estado de uma aula, sem nunca dizer porque não se deu. */
    private static function lessonState(Lesson $lesson): string
    {
        return match ($lesson->outcome) {
            LessonOutcome::Taught => 'Lecionada',
            LessonOutcome::TeacherAbsent, LessonOutcome::NotHeld => 'Não realizada',
            LessonOutcome::ClassExternalActivity => 'Atividade da turma',
            null => $lesson->status->label(),
        };
    }

    private static function scopeLabel(string $scope): string
    {
        return ClassificationScope::tryFrom($scope)?->label() ?? $scope;
    }
}
