<?php

namespace App\Services\Accompaniment;

use App\Models\AcademicCalendarException;
use App\Models\AcademicYear;
use App\Models\ClassGroupMembership;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentExternalActivity;
use App\Models\SupportModality;
use App\Models\TimetableActivity;
use App\Models\TimetableActivityParticipant;
use App\Models\User;
use App\Services\Lessons\ScheduleOccurrences;
use App\Support\Accompaniment\StudentAccess;
use App\Support\Entitlements\Entitlements;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * O HORÁRIO DO ALUNO numa semana (E13, contributo 1, decisão 5): as aulas das suas
 * turmas e os apoios do acompanhamento, dia a dia, com as sobreposições à vista.
 * SÓ LEITURA, e nunca decide nada: uma sobreposição é um aviso, não uma recusa.
 *
 * O QUE ENTRA, e por que regra (StudentReadingTable):
 *
 *  - AULAS (`CLASS_TIMETABLE`): os tempos do horário (`recurring_lesson_slots`) das
 *    turmas do aluno que QUEM LÊ leciona (observadores incluídos) e, para quem o
 *    ACOMPANHA HOJE, também os das turmas em que o aluno está inscrito hoje (inscrição
 *    ativa, turma não arquivada) — dessas, SÓ OS TEMPOS: dia, horas, disciplina e rótulo
 *    da turma, sem o turno nem nada mais da turma (decisão de 2026-12-10). As turmas que
 *    não se leem aparecem em `curricular.hidden`, com rótulo e disciplina (que `CLASSES`
 *    já abre), para a página dizer o que falta em vez de o inventar. Só com o módulo das
 *    aulas legível; um tempo de grupo (turnos) só se o aluno pertence ao grupo nesse dia.
 *  - APOIOS (`SUPPORTS_PLANNED`): todos os apoios em que o aluno é participante, de
 *    qualquer profissional — dia, hora, modalidade e profissional. Nunca o local, e o
 *    título só nos apoios do próprio (é texto livre de quem o escreveu).
 *  - ATIVIDADES EXTERNAS (`EXTERNAL_ACTIVITIES`, §10.20): as atividades extraescolares do
 *    perfil pedagógico com dia e horas, todas as semanas, como «Atividade externa» — para
 *    quem lê o perfil (StudentAccess::keepsPedagogicalProfile). Não dependem do calendário
 *    escolar: acontecem fora da escola.
 *
 * A SEMANA tem datas (segunda a domingo), não é uma abstração: cada tempo e cada apoio
 * conta nos dias em que está em vigor, o aluno está inscrito (ou é participante) e o
 * calendário do ano letivo diz que é dia letivo — a mesma regra das aulas
 * (`ScheduleOccurrences::isNonTeachingDay`, pelo ano da turma) e do diário (pelo ano da
 * turma do apoio, senão o ano da organização que contém a data). Num dia não letivo
 * não há aulas nem apoios, logo não há sobreposições.
 *
 * SOBREPOSIÇÃO: no mesmo dia, um apoio ou uma atividade externa e outra coisa (aula,
 * apoio ou atividade externa) cujos intervalos se cruzam — `início < fim do outro` dos
 * dois lados. Encostados (10:45 e 10:45) não se sobrepõem. Duas aulas entre si não são
 * assunto deste horário. Um apoio de
 * «intervenção em contexto de sala» coincide com a aula por natureza: fica marcado
 * como coincidência esperada e não conta como aviso.
 *
 * CONSTANTE EM CONSULTAS: tudo se lê de uma vez para a semana, seja qual for o
 * número de turmas, tempos, apoios ou dias.
 */
final class StudentWeekSchedule
{
    private const WEEKDAYS = [1 => 'Segunda-feira', 2 => 'Terça-feira', 3 => 'Quarta-feira', 4 => 'Quinta-feira', 5 => 'Sexta-feira', 6 => 'Sábado', 7 => 'Domingo'];

    public function __construct(
        private readonly ScheduleOccurrences $occurrences,
        private readonly Entitlements $entitlements,
        private readonly StudentAccess $access,
        private readonly PedagogicalProfileReader $profiles,
    ) {}

    /**
     * A segunda-feira da semana que contém o dia.
     */
    public static function mondayOf(CarbonImmutable $day): CarbonImmutable
    {
        return $day->startOfDay()->subDays($day->dayOfWeekIso - 1);
    }

    /**
     * @return array{
     *     week: array{starts_on: string, ends_on: string, previous: string, next: string, is_current: bool},
     *     days: list<array<string, mixed>>,
     *     conflicts: list<array<string, mixed>>,
     *     counts: array{lessons: int, supports: int, external: int, conflicts: int, expected: int},
     *     curricular: array{available: bool, has_classes: bool, shown: list<string>, times_only: list<string>, hidden: list<array{label: string, subject: string, academic_year: string}>}
     * }
     */
    public function week(Student $student, User $viewer, CarbonImmutable $anyDay, CarbonImmutable $today): array
    {
        $monday = self::mondayOf($anyDay);
        $sunday = $monday->addDays(6);
        $from = $monday->toDateString();
        $to = $sunday->toDateString();

        /** @var Collection<int, Enrollment> $enrollments */
        $enrollments = Enrollment::query()
            ->inSchool()
            ->where('student_id', $student->getKey())
            ->with(['schoolClass.subject', 'schoolClass.academicYear'])
            ->orderBy('enrolled_on')
            ->orderBy('id')
            ->get();

        // As inscrições que tocam a semana, numa turma cujo ano letivo também a toca.
        $inWeek = $enrollments->filter(fn (Enrollment $enrollment): bool => $this->enrollmentTouches($enrollment, $from, $to))->values();

        $classIds = $inWeek->pluck('class_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $taught = $classIds === [] ? [] : SchoolClass::query()
            ->taughtBy($viewer)
            ->whereIn('id', $classIds)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        // CLASS_TIMETABLE para quem acompanha HOJE o aluno: só as turmas em que está inscrito
        // hoje (inscrição ativa, turma não arquivada) e só os tempos. Quem já acompanhou, nada.
        $accompanying = $this->access->currentAccompaniment($viewer, $student) !== null;
        $timesOnly = ! $accompanying ? [] : array_values(array_diff(
            $inWeek
                ->filter(fn (Enrollment $enrollment): bool => AccompaniedStudentProfile::isCurrent($enrollment))
                ->pluck('class_id')
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all(),
            $taught,
        ));

        $lessonsReadable = $this->entitlements->canRead('lessons');
        $readableClassIds = $lessonsReadable ? [...$taught, ...$timesOnly] : [];

        // EXTERNAL_ACTIVITIES: as atividades do perfil com dia e horas, para quem lê o perfil.
        $external = $accompanying || $this->access->teachesTodayAsWriter($viewer, $student)
            ? $this->profiles->scheduledActivities($student)
            : collect();

        /** @var Collection<int, RecurringLessonSlot> $slots */
        $slots = $readableClassIds === [] ? collect() : RecurringLessonSlot::query()
            ->whereIn('class_id', $readableClassIds)
            ->where(fn (Builder $query) => $query->whereNull('starts_on')->orWhereDate('starts_on', '<=', $to))
            ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $from))
            ->with('classGroup:id,label')
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();

        // Turnos: só se o aluno pertence ao grupo NESSE dia.
        /** @var Collection<int, ClassGroupMembership> $memberships */
        $memberships = $slots->contains(fn (RecurringLessonSlot $slot): bool => $slot->class_group_id !== null)
            ? ClassGroupMembership::query()
                ->whereIn('enrollment_id', $inWeek->pluck('id')->all())
                ->whereDate('effective_from', '<=', $to)
                ->where(fn (Builder $query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $from))
                ->get()
            : collect();

        /** @var Collection<int, TimetableActivityParticipant> $participants */
        $participants = TimetableActivityParticipant::query()
            ->where('student_id', $student->getKey())
            ->whereDate('starts_on', '<=', $to)
            ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $from))
            ->with(['activity.user:id,name', 'activity.schoolClass:id,academic_year_id'])
            ->orderBy('id')
            ->get();

        // O calendário: os anos que tocam a semana (para «o ano que contém a data») e os das
        // turmas, com as suas exceções — duas consultas para a semana inteira.
        /** @var Collection<int, AcademicYear> $years */
        $years = AcademicYear::query()
            ->forSchool()
            ->whereDate('starts_on', '<=', $to)
            ->whereDate('ends_on', '>=', $from)
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get();

        $yearIds = $years->pluck('id')
            ->merge($inWeek->map(fn (Enrollment $enrollment): int => (int) $enrollment->schoolClass->academic_year_id))
            ->merge($participants->map(fn (TimetableActivityParticipant $participant): ?int => $participant->activity?->schoolClass?->academic_year_id))
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        /** @var Collection<int, Collection<int, AcademicCalendarException>> $exceptions */
        $exceptions = $yearIds === [] ? collect() : AcademicCalendarException::query()
            ->whereIn('academic_year_id', $yearIds)
            ->whereDate('starts_on', '<=', $to)
            ->whereDate('ends_on', '>=', $from)
            ->get()
            ->groupBy('academic_year_id');

        $classes = $inWeek->keyBy('class_id');
        $days = [];
        $conflicts = [];
        $counts = ['lessons' => 0, 'supports' => 0, 'external' => 0, 'conflicts' => 0, 'expected' => 0];

        for ($date = $monday; $date->lessThanOrEqualTo($sunday); $date = $date->addDay()) {
            $day = $date->toDateString();
            $containing = $years->first(fn (AcademicYear $year): bool => $year->starts_on->toDateString() <= $day && $year->ends_on->toDateString() >= $day);
            $nonTeaching = $this->nonTeaching($containing?->getKey(), $date, $exceptions);

            $items = [
                ...$this->lessonsOn($date, $slots, $inWeek, $classes, $memberships, $exceptions, $timesOnly),
                ...$this->supportsOn($date, $participants, $containing, $exceptions, $viewer),
                ...$this->externalOn($date, $external),
            ];

            usort($items, fn (array $a, array $b): int => [$a['starts_at'], $a['type'] === 'lesson' ? 0 : 1, $a['ends_at']]
                <=> [$b['starts_at'], $b['type'] === 'lesson' ? 0 : 1, $b['ends_at']]);

            foreach ($items as $index => $item) {
                $items[$index]['key'] = $day.'#'.$index;
                $items[$index]['conflict'] = false;
                $items[$index]['expected_overlap'] = false;
                $counts[match ($item['type']) {
                    'lesson' => 'lessons',
                    'external' => 'external',
                    default => 'supports',
                }]++;
            }

            foreach ($this->overlaps($items) as [$first, $second, $expected]) {
                $flag = $expected ? 'expected_overlap' : 'conflict';
                $items[$first][$flag] = true;
                $items[$second][$flag] = true;
                $counts[$expected ? 'expected' : 'conflicts']++;

                $conflicts[] = [
                    'date' => $day,
                    'weekday_label' => self::WEEKDAYS[$date->dayOfWeekIso],
                    'kind' => $this->conflictKind($items[$first]['type'], $items[$second]['type']),
                    'expected' => $expected,
                    'first' => $this->brief($items[$first]),
                    'second' => $this->brief($items[$second]),
                ];
            }

            // O fim de semana só aparece se tiver alguma coisa.
            if ($date->dayOfWeekIso >= 6 && $items === []) {
                continue;
            }

            $days[] = [
                'date' => $day,
                'weekday' => $date->dayOfWeekIso,
                'weekday_label' => self::WEEKDAYS[$date->dayOfWeekIso],
                'is_today' => $day === $today->toDateString(),
                'non_teaching' => $nonTeaching && $items === [],
                // O dia é não letivo, mesmo que tenha uma atividade externa: não se marcam apoios nele.
                'school_closed' => $nonTeaching,
                'items' => $items,
            ];
        }

        // As turmas cujo horário quem lê NÃO lê (o que falta, e porquê): nem as leciona nem, por
        // acompanhar o aluno, lhes lê os tempos. Sem o módulo das aulas nada se mostra, e a
        // página di-lo à parte.
        $hidden = array_values($inWeek
            ->reject(fn (Enrollment $enrollment): bool => in_array((int) $enrollment->class_id, $taught, true) || in_array((int) $enrollment->class_id, $timesOnly, true))
            ->unique('class_id')
            ->map(fn (Enrollment $enrollment): array => [
                'label' => $enrollment->schoolClass->label,
                'subject' => $enrollment->schoolClass->subject->name,
                'academic_year' => $enrollment->schoolClass->academicYear->label,
            ])
            ->all());

        return [
            'week' => [
                'starts_on' => $from,
                'ends_on' => $to,
                'previous' => $monday->subWeek()->toDateString(),
                'next' => $monday->addWeek()->toDateString(),
                'is_current' => $from === self::mondayOf($today)->toDateString(),
            ],
            'days' => $days,
            'conflicts' => $conflicts,
            'counts' => $counts,
            'curricular' => [
                'available' => $lessonsReadable,
                'has_classes' => $inWeek->isNotEmpty(),
                'shown' => array_values($inWeek
                    ->filter(fn (Enrollment $enrollment): bool => $lessonsReadable && in_array((int) $enrollment->class_id, $taught, true))
                    ->unique('class_id')
                    ->map(fn (Enrollment $enrollment): string => $enrollment->schoolClass->label.' · '.$enrollment->schoolClass->subject->name)
                    ->all()),
                // As turmas de que quem acompanha lê só os tempos (não as leciona).
                'times_only' => array_values($inWeek
                    ->filter(fn (Enrollment $enrollment): bool => $lessonsReadable && in_array((int) $enrollment->class_id, $timesOnly, true))
                    ->unique('class_id')
                    ->map(fn (Enrollment $enrollment): string => $enrollment->schoolClass->label.' · '.$enrollment->schoolClass->subject->name)
                    ->all()),
                'hidden' => $hidden,
            ],
        ];
    }

    /**
     * O resumo da semana corrente, para a ficha: quantas aulas e apoios se veem e quantas
     * sobreposições há a rever.
     *
     * @return array{week_starts_on: string, lessons: int, supports: int, external: int, conflicts: int, hidden_classes: int}
     */
    public function summary(Student $student, User $viewer, CarbonImmutable $today): array
    {
        $week = $this->week($student, $viewer, $today, $today);

        return [
            'week_starts_on' => $week['week']['starts_on'],
            'lessons' => $week['counts']['lessons'],
            'supports' => $week['counts']['supports'],
            'external' => $week['counts']['external'],
            'conflicts' => $week['counts']['conflicts'],
            'hidden_classes' => count($week['curricular']['hidden']),
        ];
    }

    private function enrollmentTouches(Enrollment $enrollment, string $from, string $to): bool
    {
        $year = $enrollment->schoolClass->academicYear;

        if ($year->starts_on->toDateString() > $to || $year->ends_on->toDateString() < $from) {
            return false;
        }

        if ($enrollment->enrolled_on->toDateString() > $to) {
            return false;
        }

        if ($enrollment->left_on !== null) {
            return $enrollment->left_on->toDateString() >= $from;
        }

        return $enrollment->status === EnrollmentStatus::Active;
    }

    /**
     * Inscrito na turma nesse dia: entrada ≤ dia ≤ saída; sem data de saída, só uma
     * inscrição ativa conta (uma saída sem data não se estende para sempre).
     */
    private function enrolledOn(Enrollment $enrollment, string $day): bool
    {
        if ($enrollment->enrolled_on->toDateString() > $day) {
            return false;
        }

        return $enrollment->left_on !== null
            ? $enrollment->left_on->toDateString() >= $day
            : $enrollment->status === EnrollmentStatus::Active;
    }

    /**
     * @param  Collection<int, Collection<int, AcademicCalendarException>>  $exceptions
     */
    private function nonTeaching(mixed $yearId, CarbonImmutable $date, Collection $exceptions): bool
    {
        if ($yearId === null) {
            return false;
        }

        return $this->occurrences->isNonTeachingDay($date, $exceptions->get((int) $yearId, collect()));
    }

    /**
     * @param  Collection<int, RecurringLessonSlot>  $slots
     * @param  Collection<int, Enrollment>  $inWeek
     * @param  Collection<int|string, Enrollment>  $classes
     * @param  Collection<int, ClassGroupMembership>  $memberships
     * @param  Collection<int, Collection<int, AcademicCalendarException>>  $exceptions
     * @param  list<int>  $timesOnly  as turmas de que quem lê só lê os tempos (acompanha, não leciona)
     * @return list<array<string, mixed>>
     */
    private function lessonsOn(CarbonImmutable $date, Collection $slots, Collection $inWeek, Collection $classes, Collection $memberships, Collection $exceptions, array $timesOnly): array
    {
        $day = $date->toDateString();
        $items = [];

        foreach ($slots as $slot) {
            if ($slot->day_of_week !== $date->dayOfWeekIso
                || ($slot->starts_on !== null && $slot->starts_on->toDateString() > $day)
                || ($slot->ends_on !== null && $slot->ends_on->toDateString() < $day)) {
                continue;
            }

            /** @var Enrollment|null $any */
            $any = $classes->get($slot->class_id);

            if ($any === null) {
                continue;
            }

            $class = $any->schoolClass;
            $year = $class->academicYear;

            if ($year->starts_on->toDateString() > $day || $year->ends_on->toDateString() < $day) {
                continue;
            }

            $enrollment = $inWeek->first(fn (Enrollment $row): bool => (int) $row->class_id === (int) $slot->class_id && $this->enrolledOn($row, $day));

            if ($enrollment === null || $this->nonTeaching($year->getKey(), $date, $exceptions)) {
                continue;
            }

            if ($slot->class_group_id !== null && ! $memberships->contains(fn (ClassGroupMembership $membership): bool => (int) $membership->enrollment_id === (int) $enrollment->getKey()
                && (int) $membership->class_group_id === (int) $slot->class_group_id
                && $membership->effective_from->toDateString() <= $day
                && ($membership->effective_until === null || $membership->effective_until->toDateString() >= $day))) {
                continue;
            }

            // Só os tempos, para quem acompanha sem lecionar: a disciplina e o rótulo da turma,
            // nunca o turno nem nada mais da turma.
            $onlyTimes = in_array((int) $slot->class_id, $timesOnly, true);

            $items[] = [
                'type' => 'lesson',
                'starts_at' => substr($slot->starts_at, 0, 5),
                'ends_at' => substr($slot->ends_at, 0, 5),
                'label' => $class->subject->name,
                'detail' => $class->label.(! $onlyTimes && $slot->classGroup !== null ? ' · '.$slot->classGroup->label : ''),
                'is_own' => false,
                'in_class' => false,
            ];
        }

        return $items;
    }

    /**
     * @param  Collection<int, TimetableActivityParticipant>  $participants
     * @param  Collection<int, Collection<int, AcademicCalendarException>>  $exceptions
     * @return list<array<string, mixed>>
     */
    private function supportsOn(CarbonImmutable $date, Collection $participants, ?AcademicYear $containing, Collection $exceptions, User $viewer): array
    {
        $day = $date->toDateString();
        $items = [];

        foreach ($participants as $participant) {
            $activity = $participant->activity;

            if (! $activity instanceof TimetableActivity || ! $participant->isOn($day) || ! $activity->occursOn($day)) {
                continue;
            }

            // O calendário do diário: o ano da turma do apoio, se a tiver; senão o que contém a data.
            $yearId = $activity->class_id !== null ? $activity->schoolClass->academic_year_id : $containing?->getKey();

            if ($this->nonTeaching($yearId, $date, $exceptions)) {
                continue;
            }

            $own = (int) $activity->user_id === (int) $viewer->getKey();

            $items[] = [
                'type' => 'support',
                'starts_at' => substr($activity->starts_at, 0, 5),
                'ends_at' => substr($activity->ends_at, 0, 5),
                'label' => $activity->modality?->label() ?? (string) __('Apoio'),
                // O título é texto livre do autor: só o próprio o lê aqui. Nunca o local.
                'detail' => $own ? (string) $viewer->name.' · '.$activity->title : ($activity->user->name ?? ''),
                'is_own' => $own,
                // Só o do próprio se abre e edita a partir do horário (0.267.0).
                'activity_ulid' => $own ? $activity->ulid : null,
                'in_class' => $activity->modality === SupportModality::InClassIntervention,
            ];
        }

        return $items;
    }

    /**
     * As atividades externas do perfil nesse dia da semana. O rótulo é texto do perfil, que
     * quem lê já lê; nunca a nota.
     *
     * @param  Collection<int, StudentExternalActivity>  $activities
     * @return list<array<string, mixed>>
     */
    private function externalOn(CarbonImmutable $date, Collection $activities): array
    {
        $items = [];

        foreach ($activities as $activity) {
            if ($activity->weekday !== $date->dayOfWeekIso || $activity->starts_at === null || $activity->ends_at === null) {
                continue;
            }

            $items[] = [
                'type' => 'external',
                'starts_at' => substr($activity->starts_at, 0, 5),
                'ends_at' => substr($activity->ends_at, 0, 5),
                'label' => (string) __('Atividade externa'),
                'detail' => $activity->label,
                'is_own' => false,
                'in_class' => false,
            ];
        }

        return $items;
    }

    private function conflictKind(string $first, string $second): string
    {
        return match (true) {
            $first === 'lesson' || $second === 'lesson' => 'lesson',
            $first === 'external' || $second === 'external' => 'external',
            default => 'support',
        };
    }

    /**
     * Os pares que se sobrepõem num dia, com pelo menos um apoio ou uma atividade externa.
     * Intervalos meio-abertos: encostados não se cruzam.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return list<array{int, int, bool}>
     */
    private function overlaps(array $items): array
    {
        $pairs = [];
        $count = count($items);

        for ($first = 0; $first < $count; $first++) {
            for ($second = $first + 1; $second < $count; $second++) {
                $a = $items[$first];
                $b = $items[$second];

                if ($a['type'] === 'lesson' && $b['type'] === 'lesson') {
                    continue;
                }

                if (! ($a['starts_at'] < $b['ends_at'] && $b['starts_at'] < $a['ends_at'])) {
                    continue;
                }

                $lessonAndInClass = ($a['type'] === 'lesson' && $b['in_class']) || ($b['type'] === 'lesson' && $a['in_class']);

                $pairs[] = [$first, $second, $lessonAndInClass];
            }
        }

        return $pairs;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{type: string, label: string, detail: string, starts_at: string, ends_at: string}
     */
    private function brief(array $item): array
    {
        return [
            'type' => (string) $item['type'],
            'label' => (string) $item['label'],
            'detail' => (string) $item['detail'],
            'starts_at' => (string) $item['starts_at'],
            'ends_at' => (string) $item['ends_at'],
        ];
    }
}
