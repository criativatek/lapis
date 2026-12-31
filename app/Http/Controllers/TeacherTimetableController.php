<?php

namespace App\Http\Controllers;

use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use App\Models\SessionNotHeldReason;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityKind;
use App\Models\TimetableActivitySession;
use App\Models\User;
use App\Services\Accompaniment\DiaryTagLibrary;
use App\Services\Classes\ClassArchivalWindow;
use App\Services\Classes\ClassIdentityTones;
use App\Services\Timetable\ActivitySessionWeek;
use App\Services\Timetable\DefaultValidity;
use App\Services\Timetable\SupportDiaryPresenter;
use App\Support\Entitlements\Entitlements;
use App\Support\SupportSessions\ReservedAreas;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Horário do Professor» — the teacher's whole week, in one place.
 *
 * A STANDALONE DESTINATION, NOT A REPLACEMENT. `classes.schedule-setup` (the
 * picker reached from Turmas' own header) and the turma's own schedule editor
 * are untouched and still reached exactly where they always were: a turma
 * keeps its contextual shortcut to its own horário. What did not exist until
 * now is the answer to «como é a minha semana?» — every recurring block of
 * every turma, read together instead of one turma at a time.
 *
 * THIS PAGE WRITES NOTHING. It reads RecurringLessonSlot rows that already
 * exist and points at the two flows that create them (the PDF import, the
 * per-turma editor). It never materializes a Lesson: unlike the weekly
 * «Aulas e Sumários» view, which deliberately creates the occurrences of the
 * week it is showing, a horário is the RULE and not its occurrences, so there
 * is nothing here to bring into being. Being GET-only and side-effect free, it
 * needs no impersonation refusal — a support session may look at the week it
 * is being asked about, because looking changes nothing.
 */
class TeacherTimetableController extends Controller implements HasMiddleware
{
    public function __construct(
        protected CurrentOrganization $currentOrganization,
        protected ClassArchivalWindow $archivalWindow,
        protected ClassIdentityTones $identityTones,
        protected ActivitySessionWeek $activitySessions,
        protected SupportDiaryPresenter $supportDiary,
        protected Entitlements $entitlements,
        protected DefaultValidity $defaultValidity,
    ) {}

    /**
     * Gated by module:lessons, like classes.schedule-setup and the
     * timetable-imports.* routes it links to: RecurringLessonSlot is the same
     * capability, so this reuses that entitlement rather than inventing one.
     *
     * @return list<string>
     */
    public static function middleware(): array
    {
        return ['module:lessons'];
    }

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', SchoolClass::class);

        $teacher = $this->user($request);

        // The turmas this teacher teaches, asked ONCE. «Whose turma» comes
        // from SchoolClass::scopeTaughtBy — the same source of truth
        // ClassController::teacherClasses() uses — and the tenancy from the
        // model's own organization scope. Both halves of this page are built
        // from this one list, so the week and the manual list below it can
        // never disagree about which turmas they are about.
        $schoolClasses = SchoolClass::query()
            ->taughtBy($teacher)->inSchool()
            ->with('subject')
            ->orderBy('label')
            ->get();

        // A cor de identidade que ESTE professor deu a cada turma — gravada, e
        // por isso igual aqui e em «Aulas e Sumários» —, numa só consulta.
        $tones = $this->identityTones->forTeacher(
            (int) $teacher->getKey(),
            $schoolClasses->modelKeys(),
        );

        // As turmas em que só observa: vê-se o horário, e o servidor recusa qualquer alteração.
        $writable = array_fill_keys(SchoolClass::query()->inSchool()->writtenBy($teacher)->pluck('id')->all(), true);

        $timezone = $this->currentOrganization->get()->timezone;
        $today = CarbonImmutable::now($timezone)->startOfDay();

        // A SEMANA CONSULTADA, e não «de hoje em diante». `?week=` aceita
        // qualquer dia da semana (o mesmo contrato de «Aulas e Sumários») e,
        // por omissão, é a semana de hoje.
        $week = $request->validate(['week' => ['sometimes', 'date_format:Y-m-d']])['week'] ?? null;
        $weekStart = (is_string($week) ? CarbonImmutable::parse($week, $timezone) : $today)->startOfWeek();

        // Every recurring block of those turmas, and of no others. Narrowed by
        // class_id over the list already in hand, the same way
        // GenerateDataExport already reaches a teacher's dependent rows.
        //
        // A REGRA É TEMPORAL E POR OCORRÊNCIA. Um bloco recorrente tem uma só
        // ocorrência por semana — o seu `day_of_week` na semana consultada — e
        // aparece se, NESSE dia:
        //
        //   · a vigência o cobre (starts_on ≤ dia ≤ ends_on, NULL = aberto), a
        //     mesma regra de MaterializeLessonsForRange. A linha fechada por
        //     uma revisão (ReviseRecurringLessonSlot) e a que a substituiu
        //     nunca aparecem juntas, e uma versão futura só aparece a partir
        //     da semana em que entra em vigor;
        //   · a turma ainda não estava arquivada (archived_at depois do dia).
        //     FRONTEIRAS: datas locais da organização; starts_on e ends_on são
        //     inclusivos. Arquivar grava `now()` (ArchiveSchoolClass), por isso
        //     a turma arquivada num dia já NÃO aparece na ocorrência desse
        //     mesmo dia — aparece até à véspera.
        //     Arquivar uma turma não fecha os seus blocos — nem deve: o
        //     histórico fica —, por isso decide-se aqui, na projeção.
        //
        // NUNCA `archived_at IS NULL` global: numa semana anterior ao
        // arquivamento a turma estava viva, e o horário dessa semana mostra-a.
        $slots = RecurringLessonSlot::query()
            ->whereIn('class_id', $schoolClasses->modelKeys())
            ->with(['schoolClass.subject', 'classGroup'])
            ->orderBy('day_of_week')
            ->orderBy('starts_at')
            ->get()
            ->filter(fn (RecurringLessonSlot $slot): bool => $this->occursInWeek($slot, $weekStart, $timezone))
            ->map(fn (RecurringLessonSlot $slot) => [
                'ulid' => $slot->ulid,
                'day_of_week' => $slot->day_of_week,
                // The column is a `time`, so Eloquent hands back «HH:MM:SS».
                // Trimmed exactly as ClassController::show() already trims it
                // for the turma's own editor, so both read «09:30».
                'starts_at' => substr($slot->starts_at, 0, 5),
                'ends_at' => substr($slot->ends_at, 0, 5),
                'occurs_on' => $this->occurrenceInWeek($slot, $weekStart),
                'starts_on' => $slot->starts_on?->toDateString(),
                'ends_on' => $slot->ends_on?->toDateString(),
                'already_in_vigor' => $slot->isAlreadyInVigor($timezone),
                'requires_versioning' => $slot->requiresVersioning($timezone),
                // Os grupos (T1/T2) continuam a ser geridos na página da turma;
                // aqui só se mostram e se preservam ao editar o tempo.
                'class_group_id' => $slot->class_group_id,
                'class_group_label' => $slot->classGroup?->label,
                'school_class' => [
                    'id' => $slot->schoolClass->id,
                    'ulid' => $slot->schoolClass->ulid,
                    'label' => $slot->schoolClass->label,
                    'identity_tone' => $tones[$slot->schoolClass->id] ?? null,
                    'can_update' => isset($writable[$slot->schoolClass->id]),
                ],
                'subject' => $slot->schoolClass->subject->name,
            ])
            ->values();

        // «Configurar manualmente» é CONFIGURAÇÃO OPERACIONAL ATUAL, não uma
        // projeção temporal: só turmas hoje não arquivadas (o eixo `archived_at`
        // de SchoolClass::scopeNotArchived). O horário acima pode mostrar uma
        // turma arquivada numa semana em que ainda estava viva; esta lista
        // nunca a oferece como configurável. Nada é apagado nem escondido.
        $classes = $schoolClasses
            ->filter(fn (SchoolClass $schoolClass): bool => $schoolClass->archived_at === null)
            ->map(fn (SchoolClass $schoolClass) => [
                'id' => $schoolClass->id,
                'ulid' => $schoolClass->ulid,
                'label' => $schoolClass->label,
                'subject' => $schoolClass->subject->name,
                'identity_tone' => $tones[$schoolClass->id] ?? null,
                'can_update' => isset($writable[$schoolClass->id]),
            ])
            ->values();

        // As atividades NÃO LETIVAS do professor (0.168.0): tabela própria, a
        // mesma regra de vigência por ocorrência, e nenhuma ligação ao
        // arquivamento da turma referida — a «DT 6.º D» é uma referência, não
        // uma aula dessa turma. Nunca geram aulas: esta página continua a não
        // escrever nada.
        $activityRows = TimetableActivity::query()
            ->where('user_id', $teacher->getKey())
            // Os participantes só para saber, numa sessão de suporte, quais são apoios (sem N+1).
            ->with(ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT) ? ['schoolClass'] : ['schoolClass', 'participants'])
            ->orderBy('day_of_week')
            ->orderBy('starts_at')
            ->get()
            ->filter(fn (TimetableActivity $activity): bool => $activity->isInForceOn(
                $weekStart->addDays($activity->day_of_week - 1)->toDateString(),
            ))
            // Numa sessão de suporte, os apoios da Educação Especial e Inclusão não se mostram.
            ->reject(fn (TimetableActivity $activity): bool => ! ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT)
                && ReservedAreas::isSupportActivity($activity))
            ->values();

        // O registo por sessão (0.170.0): a ocorrência de cada bloco NESTA
        // semana, com o estado da sessão dessa data se já existir — uma só
        // consulta por intervalo, e só leitura: ver a semana nunca cria uma
        // sessão. As sessões que já não batem com nenhum bloco desta semana
        // (o bloco mudou de dia, fechou ou foi eliminado) vão à parte, na sua
        // data, para o que lá está continuar à vista.
        $weekItems = collect($this->activitySessions->between($teacher, $weekStart, $weekStart->endOfWeek(), false));

        // OS APOIOS COM PARTICIPANTES registam-se aqui como no Diário (decisão de
        // 2026-12-09): a mesma linha (SupportDiaryPresenter) e o mesmo pedido, para o
        // professor nunca ter de mudar de área para registar a mesma sessão. Só com o
        // módulo do Acompanhamento: sem ele não se serve identificação de alunos e a
        // sessão abre o diálogo de sempre. Uma atividade sem participantes não muda.
        $supportReasons = null;

        // Numa sessão de suporte, os participantes dos apoios não se servem (área reservada).
        if ($this->entitlements->allows('accompaniment') && ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT)) {
            $weekItems = collect($this->supportDiary->enrichSupports($teacher, array_values($weekItems->all())));

            if ($weekItems->contains(fn (array $item): bool => ($item['is_support'] ?? false) === true)) {
                $supportReasons = SessionNotHeldReason::options();
            }
        }
        $recordsByActivity = TimetableActivitySession::query()
            ->where('user_id', $teacher->getKey())
            ->withRecords()
            ->whereNotNull('timetable_activity_id')
            ->selectRaw('timetable_activity_id, count(*) as total')
            ->groupBy('timetable_activity_id')
            ->pluck('total', 'timetable_activity_id');
        $shownKeys = [];

        $activities = $activityRows
            ->map(function (TimetableActivity $activity) use ($weekItems, $weekStart, $recordsByActivity, &$shownKeys): array {
                $date = $weekStart->addDays($activity->day_of_week - 1)->toDateString();
                $occurrence = $weekItems->first(
                    fn (array $item): bool => $item['activity_ulid'] === $activity->ulid && $item['occurs_on'] === $date,
                );

                if ($occurrence !== null) {
                    $shownKeys[$occurrence['key']] = true;
                }

                return [
                    'ulid' => $activity->ulid,
                    'kind' => $activity->kind->value,
                    'kind_label' => $activity->kind->label(),
                    'title' => $activity->title,
                    'day_of_week' => $activity->day_of_week,
                    'starts_at' => substr($activity->starts_at, 0, 5),
                    'ends_at' => substr($activity->ends_at, 0, 5),
                    'starts_on' => $activity->starts_on?->toDateString(),
                    'ends_on' => $activity->ends_on?->toDateString(),
                    'numbering_enabled' => $activity->numbering_enabled,
                    'numbering_start' => $activity->numbering_start,
                    // Quantas sessões com registos tem (decide se eliminar fecha o bloco).
                    'records_count' => (int) ($recordsByActivity[$activity->getKey()] ?? 0),
                    'school_class' => $activity->schoolClass === null ? null : [
                        'ulid' => $activity->schoolClass->ulid,
                        'label' => $activity->schoolClass->label,
                    ],
                    'occurrence' => $occurrence,
                ];
            })
            ->values();

        $detachedSessions = $weekItems
            ->reject(fn (array $item): bool => isset($shownKeys[$item['key']]))
            ->values();

        return Inertia::render('timetable/Index', [
            'slots' => $slots,
            'activities' => $activities,
            'detachedSessions' => $detachedSessions,
            'activityKinds' => collect(TimetableActivityKind::cases())
                ->map(fn (TimetableActivityKind $kind): array => ['value' => $kind->value, 'label' => $kind->label()])
                ->values(),
            'classes' => $classes,
            'week' => [
                'start' => $weekStart->toDateString(),
                'end' => $weekStart->endOfWeek()->toDateString(),
                'is_current' => $weekStart->equalTo($today->startOfWeek()),
            ],
            'today' => $today->toDateString(),
            // A vigência que um tempo ou uma atividade NOVOS propõem (0.276.0): o ano letivo do contexto.
            'defaultValidity' => $this->defaultValidity->forRequest($request),
            // Só quando a semana tem um apoio com participantes: as restantes páginas não mudam.
            ...($supportReasons === null ? [] : [
                'supportReasons' => $supportReasons,
                // As etiquetas do diário de quem regista (decisão 4): o mesmo formulário do Diário.
                'supportDiaryTags' => app(DiaryTagLibrary::class)->forPicker($teacher),
            ]),
        ]);
    }

    /**
     * Is this block in force on its one occurrence inside the consulted week,
     * for a turma that was not yet archived on that day?
     */
    protected function occursInWeek(RecurringLessonSlot $slot, CarbonImmutable $weekStart, string $timezone): bool
    {
        $occurrence = $this->occurrenceInWeek($slot, $weekStart);

        if ($slot->starts_on !== null && $slot->starts_on->toDateString() > $occurrence) {
            return false;
        }

        if ($slot->ends_on !== null && $slot->ends_on->toDateString() < $occurrence) {
            return false;
        }

        // A MESMA regra, e já não uma cópia dela: a condição temporal do
        // arquivamento vive em ClassArchivalWindow, e é de lá que a
        // materialização e a vista semanal a leem também (0.154.3). Era por
        // estarem escritas em três sítios que só este sítio a aplicava.
        return $this->archivalWindow->coversDate($slot->schoolClass, $occurrence, $timezone);
    }

    protected function occurrenceInWeek(RecurringLessonSlot $slot, CarbonImmutable $weekStart): string
    {
        return $weekStart->addDays($slot->day_of_week - 1)->toDateString();
    }

    protected function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
