<?php

namespace App\Services\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityKind;
use App\Models\TimetableActivityParticipant;
use App\Models\TimetableActivitySession;
use App\Models\User;
use App\Services\Classes\ClassArchivalWindow;
use App\Services\Timetable\ActivitySessionWeek;
use App\Services\Timetable\SupportDiaryPresenter;
use App\Support\Entitlements\Entitlements;
use Carbon\CarbonImmutable;

/**
 * O QUE O DIÁLOGO DOS APOIOS PRECISA, para «Horários e apoios» e, desde a 0.267.0, para o horário
 * do aluno: os apoios do próprio, os alunos e as turmas que pode escolher, e o que já tem no seu
 * horário. SÓ DADOS DO PRÓPRIO UTILIZADOR — nunca o apoio de um colega. Era código de
 * AccompanimentSupportController; saiu de lá para as duas páginas lerem o mesmo.
 *
 * Só leitura: quem decide o que se guarda é TimetableActivityRequest e SyncActivityParticipants.
 */
final class OwnSupportSchedule
{
    public function __construct(
        private readonly ActivitySessionWeek $week,
        private readonly ClassArchivalWindow $archivalWindow,
        private readonly Entitlements $entitlements,
        private readonly SupportDiaryPresenter $diary,
    ) {}

    /**
     * As ocorrências da semana de todos os blocos do utilizador, numa só consulta por intervalo e
     * só de leitura (ver a semana nunca cria uma sessão). Os apoios com participantes saem como a
     * linha do Diário (`is_support`), como no Horário do Professor — com o módulo do
     * Acompanhamento, que é o que protege esta área.
     *
     * @return list<array<string, mixed>>
     */
    public function occurrences(User $user, CarbonImmutable $weekStart): array
    {
        $items = $this->week->between($user, $weekStart, $weekStart->endOfWeek(), false);

        return $this->entitlements->allows('accompaniment') ? $this->diary->enrichSupports($user, $items) : $items;
    }

    /**
     * Os apoios do utilizador em vigor na semana, com a sessão de cada data (sem ela quando se
     * pedem só os de um aluno).
     *
     * @param  Student|null  $student  só aqueles em que este aluno é, ou foi, participante
     * @param  list<array<string, mixed>>|null  $occurrences  as de `occurrences()`, se quem chama já as tem
     * @return list<array<string, mixed>>
     */
    public function supports(User $user, CarbonImmutable $weekStart, ?Student $student = null, ?array $occurrences = null): array
    {
        $supports = TimetableActivity::query()
            ->where('user_id', $user->getKey())
            ->where('kind', TimetableActivityKind::StudentSupport->value)
            ->when($student !== null, fn ($query) => $query->whereHas('participants', fn ($participants) => $participants->where('student_id', $student?->getKey())))
            ->with(['schoolClass', 'participants.student.identity'])
            ->orderBy('day_of_week')
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (TimetableActivity $activity): bool => $activity->isInForceOn(
                $weekStart->addDays($activity->day_of_week - 1)->toDateString(),
            ))
            ->values();

        // No horário de um aluno só se edita o bloco: o estado das sessões é do Diário, e lê-lo custa
        // consultas por dia.
        $items = $student !== null ? collect() : collect($occurrences ?? $this->occurrences($user, $weekStart))
            ->filter(fn (array $item): bool => $item['kind'] === TimetableActivityKind::StudentSupport->value)
            ->values();

        $records = TimetableActivitySession::query()
            ->where('user_id', $user->getKey())
            ->withRecords()
            ->whereNotNull('timetable_activity_id')
            ->selectRaw('timetable_activity_id, count(*) as total')
            ->groupBy('timetable_activity_id')
            ->pluck('total', 'timetable_activity_id');

        return array_values($supports->map(function (TimetableActivity $activity) use ($items, $weekStart, $records): array {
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
        })->all());
    }

    /**
     * O QUE O PRÓPRIO JÁ TEM nessa semana, para a grelha e para o aviso antes de guardar: as aulas
     * das turmas em que escreve (as mesmas de SupportScheduleOverlap: nunca as que só observa) e
     * as suas atividades. Com as aulas só quando o módulo se lê.
     *
     * As aulas levam a ligação para «Aulas e Sumários» dessa semana, filtrada pela turma; as outras
     * atividades levam a ocorrência da semana (se `$occurrences` vier), para se registar o sumário.
     *
     * @param  list<array<string, mixed>>|null  $occurrences  as de `occurrences()`
     * @return list<array<string, mixed>>
     */
    public function commitments(User $user, CarbonImmutable $weekStart, string $timezone, ?array $occurrences = null): array
    {
        $onWeek = fn (int $day): string => $weekStart->addDays($day - 1)->toDateString();

        $activities = TimetableActivity::query()
            ->where('user_id', $user->getKey())
            ->orderBy('day_of_week')
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (TimetableActivity $activity): bool => $activity->isInForceOn($onWeek($activity->day_of_week)))
            ->map(fn (TimetableActivity $activity): array => [
                'key' => 'activity-'.$activity->ulid,
                'kind' => $activity->kind === TimetableActivityKind::StudentSupport ? 'support' : 'activity',
                'ulid' => $activity->ulid,
                'day_of_week' => $activity->day_of_week,
                'starts_at' => substr($activity->starts_at, 0, 5),
                'ends_at' => substr($activity->ends_at, 0, 5),
                'label' => $activity->title,
                'detail' => $activity->kind->label(),
                'occurrence' => $activity->kind === TimetableActivityKind::StudentSupport || $occurrences === null
                    ? null
                    : $this->occurrenceOf($occurrences, $activity->ulid, $onWeek($activity->day_of_week)),
            ]);

        $lessons = ! $this->entitlements->canRead('lessons') ? collect() : RecurringLessonSlot::query()
            ->whereIn('class_id', SchoolClass::query()->inSchool()->writtenBy($user)->select('id'))
            ->with(['schoolClass.subject'])
            ->orderBy('day_of_week')
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get()
            ->filter(function (RecurringLessonSlot $slot) use ($onWeek, $timezone): bool {
                $day = $onWeek($slot->day_of_week);

                return ($slot->starts_on === null || $slot->starts_on->toDateString() <= $day)
                    && ($slot->ends_on === null || $slot->ends_on->toDateString() >= $day)
                    && $this->archivalWindow->coversDate($slot->schoolClass, $day, $timezone);
            })
            ->map(fn (RecurringLessonSlot $slot): array => [
                'key' => 'lesson-'.$slot->ulid,
                'kind' => 'lesson',
                'ulid' => null,
                'day_of_week' => $slot->day_of_week,
                'starts_at' => substr($slot->starts_at, 0, 5),
                'ends_at' => substr($slot->ends_at, 0, 5),
                'label' => $slot->schoolClass->label,
                'detail' => $slot->schoolClass->subject->name,
                'class_ulid' => $slot->schoolClass->ulid,
                'href' => route('lessons.index', ['view' => 'semana', 'week' => $weekStart->toDateString(), 'classes' => $slot->schoolClass->ulid], false),
            ]);

        return [...array_values($lessons->all()), ...array_values($activities->all())];
    }

    /**
     * @param  list<array<string, mixed>>  $occurrences
     * @return array<string, mixed>|null
     */
    private function occurrenceOf(array $occurrences, string $activityUlid, string $date): ?array
    {
        foreach ($occurrences as $item) {
            if (($item['activity_ulid'] ?? null) === $activityUlid && ($item['occurs_on'] ?? null) === $date) {
                return $item;
            }
        }

        return null;
    }

    /**
     * As turmas a que um apoio se pode referir.
     *
     * @return list<array{ulid: string, label: string, subject: string}>
     */
    public function classes(User $user): array
    {
        return array_values(SchoolClass::query()->taughtBy($user)->inSchool()->notArchived()->with('subject')->orderBy('label')->get()
            ->map(fn (SchoolClass $class): array => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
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
    public function candidates(User $user): array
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
            ->inSchool()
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
