<?php

namespace App\Http\Controllers;

use App\Actions\Timetable\ReconcileActivitySessions;
use App\Actions\Timetable\RemoveTimetableActivity;
use App\Actions\Timetable\SyncActivityParticipants;
use App\Models\Accompaniment;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\SupportHandover;
use App\Models\SupportModality;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityKind;
use App\Models\TimetableActivityParticipant;
use App\Models\TimetableActivitySession;
use App\Models\User;
use App\Services\Timetable\ActivitySessionWeek;
use App\Services\Timetable\SupportScheduleOverlap;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Acompanhamento → Horários e apoios» (E13, incremento D; EE08): os apoios do
 * próprio utilizador — as suas «outras atividades» do tipo apoio a alunos, com
 * modalidade, local e participantes.
 *
 * NÃO HÁ HORÁRIO PARALELO. É a mesma tabela, a mesma validação e as mesmas
 * ações do Horário (herdadas de TimetableActivityController); só muda o módulo
 * que protege as rotas — `accompaniment` em vez de `lessons` — para que uma
 * organização que tem a área do acompanhamento e não tem as aulas também possa
 * ter os seus apoios. Quando tem as duas, são as mesmas linhas, vistas nos
 * dois sítios, uma só vez cada.
 *
 * Quem pode ser participante decide-se em SyncActivityParticipants (um aluno de
 * uma turma que o autor leciona sem ser como observador, ou que acompanha hoje);
 * as rotas com `{timetableActivity}` respondem 404 a quem não é o dono.
 */
class AccompanimentSupportController extends TimetableActivityController
{
    public function __construct(
        ReconcileActivitySessions $reconcile,
        RemoveTimetableActivity $remove,
        SyncActivityParticipants $participants,
        SupportScheduleOverlap $overlap,
        protected CurrentOrganization $currentOrganization,
        protected ActivitySessionWeek $week,
    ) {
        parent::__construct($reconcile, $remove, $participants, $overlap);
    }

    /**
     * @return list<string>
     */
    public static function middleware(): array
    {
        return ['module:accompaniment'];
    }

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $validated = $request->validate(['week' => ['sometimes', 'nullable', 'date_format:Y-m-d']]);

        $timezone = $this->currentOrganization->get()->timezone;
        $today = $this->currentOrganization->get()->today();
        $weekStart = isset($validated['week']) ? CarbonImmutable::parse($validated['week'], $timezone)->startOfWeek() : $today->startOfWeek();
        $weekEnd = $weekStart->endOfWeek();

        $supports = TimetableActivity::query()
            ->where('user_id', $user->getKey())
            ->where('kind', TimetableActivityKind::StudentSupport->value)
            ->with(['schoolClass', 'participants.student.identity'])
            ->orderBy('day_of_week')
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (TimetableActivity $activity): bool => $activity->isInForceOn(
                $weekStart->addDays($activity->day_of_week - 1)->toDateString(),
            ))
            ->values();

        $items = collect($this->week->between($user, $weekStart, $weekEnd, false))
            ->filter(fn (array $item): bool => $item['kind'] === TimetableActivityKind::StudentSupport->value)
            ->values();

        $records = TimetableActivitySession::query()
            ->where('user_id', $user->getKey())
            ->withRecords()
            ->whereNotNull('timetable_activity_id')
            ->selectRaw('timetable_activity_id, count(*) as total')
            ->groupBy('timetable_activity_id')
            ->pluck('total', 'timetable_activity_id');

        $activities = $supports->map(function (TimetableActivity $activity) use ($items, $weekStart, $records): array {
            $date = $weekStart->addDays($activity->day_of_week - 1)->toDateString();
            $occurrence = $items->first(fn (array $item): bool => $item['activity_ulid'] === $activity->ulid && $item['occurs_on'] === $date);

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
                'records_count' => (int) ($records[$activity->getKey()] ?? 0),
                'modality' => $activity->modality?->value,
                'modality_label' => $activity->modality?->label(),
                'location' => $activity->location,
                'school_class' => $activity->schoolClass === null ? null : [
                    'ulid' => $activity->schoolClass->ulid,
                    'label' => $activity->schoolClass->label,
                ],
                'participants' => $activity->participants
                    ->sortBy('id')
                    ->map(fn (TimetableActivityParticipant $participant): array => [
                        'ulid' => $participant->ulid,
                        'student' => $participant->student->ulid,
                        'identification' => $participant->student->identificationLabel(),
                        'starts_on' => $participant->starts_on->toDateString(),
                        'ends_on' => $participant->ends_on?->toDateString(),
                    ])
                    ->values()
                    ->all(),
                'occurrence' => $occurrence,
            ];
        })->values();

        $classes = SchoolClass::query()->taughtBy($user)->with('subject')->orderBy('label')->get();

        return Inertia::render('accompaniment/Supports', [
            'activities' => $activities,
            'modalities' => SupportModality::options(),
            'classes' => $classes->filter(fn (SchoolClass $class): bool => $class->archived_at === null)->map(fn (SchoolClass $class): array => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
            ])->values(),
            'candidates' => $this->candidates($user),
            // APOIOS POR AGENDAR (§10.19): alunos que passaram para o utilizador numa reatribuição,
            // à espera de um apoio no seu horário. Só a identificação, a modalidade e a data.
            'toSchedule' => $this->toSchedule($user, $today),
            'week' => [
                'start' => $weekStart->toDateString(),
                'end' => $weekEnd->toDateString(),
                'is_current' => $weekStart->equalTo($today->startOfWeek()),
            ],
            'today' => $today->toDateString(),
            'area' => ['organization' => Gate::forUser($user)->allows('viewOrganizationAssignments', [Accompaniment::class, $this->currentOrganization->get()])],
        ]);
    }

    /**
     * @return list<array{ulid: string, student: array{ulid: string, identification: string}, modality: string|null, modality_label: string|null, since: string, starts_on: string}>
     */
    private function toSchedule(User $user, CarbonImmutable $today): array
    {
        return array_values(SupportHandover::query()
            ->pendingFor($user)
            ->with('student.identity')
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get()
            ->map(fn (SupportHandover $handover): array => [
                'ulid' => $handover->ulid,
                'student' => ['ulid' => $handover->student->ulid, 'identification' => $handover->student->identificationLabel()],
                'modality' => $handover->modality?->value,
                'modality_label' => $handover->modality?->label(),
                'since' => $handover->starts_on->toDateString(),
                // A entrada no apoio novo: hoje — nunca antes da passagem.
                'starts_on' => max($today->toDateString(), $handover->starts_on->toDateString()),
            ])
            ->all());
    }

    /**
     * Os alunos que o utilizador pode pôr num apoio — a mesma regra do servidor
     * (StudentAccess::maySupport), à vista: os que acompanha hoje e, por turma
     * que leciona sem ser como observador, os inscritos. Nada de pesquisa na
     * organização.
     *
     * @return array{accompanied: list<array{ulid: string, identification: string}>, classes: list<array<string, mixed>>}
     */
    private function candidates(User $user): array
    {
        $accompanied = array_values(Accompaniment::query()->current()->forProfessional($user)
            ->with('student.identity')
            ->get()
            ->map(fn (Accompaniment $accompaniment): Student => $accompaniment->student)
            ->unique('id')
            ->sortBy(fn (Student $student): string => $student->identificationLabel())
            ->map(fn (Student $student): array => ['ulid' => $student->ulid, 'identification' => $student->identificationLabel()])
            ->all());

        $classes = array_values(SchoolClass::query()
            ->writtenBy($user)
            ->notArchived()
            ->with(['enrollments' => fn ($enrollments) => $enrollments
                ->where('status', EnrollmentStatus::Active)
                ->with('student.identity')
                ->orderBy('class_number')])
            ->orderBy('label')
            ->get()
            ->map(fn (SchoolClass $class): array => [
                'label' => $class->label,
                'students' => array_values($class->enrollments
                    ->map(fn (Enrollment $enrollment): array => [
                        'ulid' => $enrollment->student->ulid,
                        'identification' => $enrollment->student->identificationLabel(),
                        'class_number' => $enrollment->class_number,
                    ])
                    ->all()),
            ])
            ->all());

        return ['accompanied' => $accompanied, 'classes' => $classes];
    }
}
