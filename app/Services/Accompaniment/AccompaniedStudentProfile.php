<?php

namespace App\Services\Accompaniment;

use App\Models\Enrollment;
use App\Models\EnrollmentCharacterisation;
use App\Models\EnrollmentStatus;
use App\Models\SessionPresence;
use App\Models\Student;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\TimetableActivitySessionStatus;
use App\Models\User;
use App\Support\Assessment\GradeLevelLabel;
use App\Support\Entitlements\Entitlements;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * A FICHA INDIVIDUAL do aluno acompanhado (E13, contributo 1, decisão 5): a vista
 * transversal, só de leitura, que abre a página do aluno. NÃO É UMA LEITURA NOVA: junta
 * o que a página já recebe pelas regras de sempre (identificação, turmas, medidas,
 * adaptações, objetivos, apoios e a fatia do diário) e acrescenta só o que faltava
 * resumir, cada parte pela sua linha de StudentReadingTable:
 *
 *  - ANO: o ano de escolaridade das turmas em que o aluno está hoje inscrito (`CLASSES`).
 *  - POTENCIALIDADES E INTERESSES: as secções já existentes da caracterização pedagógica,
 *    e SÓ das turmas que quem lê leciona (`CHARACTERISATION`: escreve-as e lê-as quem
 *    leciona a turma; acompanhar não a abre). Nenhum campo novo.
 *  - DIÁRIO (últimos 30 dias, no dia da organização): contagens da fatia do aluno —
 *    sessões registadas por estado e presença —, de qualquer autor
 *    (`SUPPORT_STUDENT_SLICE`). Contagens, nunca uma apreciação: o número de sessões não
 *    diz nada da eficácia de uma medida.
 *  - HORÁRIO: o resumo da semana corrente (`StudentWeekSchedule`).
 *
 * Quem chama já decidiu o acesso (StudentPolicy::viewAccompanied). Consultas constantes.
 */
final class AccompaniedStudentProfile
{
    public const DIARY_DAYS = 30;

    public function __construct(
        private readonly StudentWeekSchedule $schedule,
        private readonly Entitlements $entitlements,
    ) {}

    /**
     * @param  Collection<int, Enrollment>  $enrollments  as do aluno, com `schoolClass`
     * @param  array<int, int>  $taught  as turmas que quem lê leciona (observadores incluídos)
     * @return array<string, mixed>
     */
    public function for(Student $student, User $viewer, Collection $enrollments, array $taught, CarbonImmutable $today): array
    {
        $current = $enrollments->filter(fn (Enrollment $enrollment): bool => self::isCurrent($enrollment))->values();

        $gradeLevels = $current
            ->map(fn (Enrollment $enrollment): ?string => $enrollment->schoolClass->grade_level)
            ->filter(fn (?string $level): bool => $level !== null && trim($level) !== '')
            ->unique()
            ->sort()
            ->values()
            ->all();

        return [
            'grade_levels_label' => $gradeLevels === [] ? null : GradeLevelLabel::forList(array_values($gradeLevels)).' ano',
            'characterisation' => $this->characterisation($current, $taught),
            'diary' => $this->diary($student, $today),
            'schedule' => $this->schedule->summary($student, $viewer, $today),
        ];
    }

    /**
     * Uma inscrição de HOJE: ativa, numa turma não arquivada.
     */
    public static function isCurrent(Enrollment $enrollment): bool
    {
        return $enrollment->status === EnrollmentStatus::Active && ! $enrollment->schoolClass->isArchived();
    }

    /**
     * @param  Collection<int, Enrollment>  $current
     * @param  array<int, int>  $taught
     * @return array{teaches: bool, rows: list<array<string, mixed>>}
     */
    private function characterisation(Collection $current, array $taught): array
    {
        $readable = $this->entitlements->canRead('classes')
            ? $current->filter(fn (Enrollment $enrollment): bool => in_array((int) $enrollment->class_id, $taught, true))->values()
            : collect();

        if ($readable->isEmpty()) {
            return ['teaches' => false, 'rows' => []];
        }

        $byEnrollment = $readable->keyBy('id');

        $rows = array_values(EnrollmentCharacterisation::query()
            ->whereIn('enrollment_id', $byEnrollment->keys()->all())
            ->orderBy('id')
            ->get()
            ->filter(fn (EnrollmentCharacterisation $row): bool => trim((string) $row->strengths) !== '' || trim((string) $row->interests) !== '')
            ->map(function (EnrollmentCharacterisation $row) use ($byEnrollment): array {
                /** @var Enrollment $enrollment */
                $enrollment = $byEnrollment->get($row->enrollment_id);

                return [
                    'class_label' => $enrollment->schoolClass->label,
                    'subject' => $enrollment->schoolClass->subject->name,
                    'strengths' => trim((string) $row->strengths) === '' ? null : $row->strengths,
                    'interests' => trim((string) $row->interests) === '' ? null : $row->interests,
                    'updated_on' => $row->last_updated_at?->toDateString(),
                ];
            })
            ->all());

        return ['teaches' => true, 'rows' => $rows];
    }

    /**
     * As sessões com o aluno nos últimos 30 dias (inclusive hoje), de qualquer autor, por
     * estado e presença. Uma consulta agregada.
     *
     * @return array{from: string, to: string, days: int, registered: int, done: int, partial: int, not_held: int, present: int, partial_presence: int, absent: int, last_on: string|null}
     */
    private function diary(Student $student, CarbonImmutable $today): array
    {
        $from = $today->subDays(self::DIARY_DAYS - 1)->toDateString();
        $to = $today->toDateString();

        $rows = TimetableActivitySessionParticipant::query()
            ->join('timetable_activity_sessions as support_sessions', 'support_sessions.id', '=', 'timetable_activity_session_participants.timetable_activity_session_id')
            ->where('timetable_activity_session_participants.student_id', $student->getKey())
            ->whereDate('support_sessions.occurs_on', '>=', $from)
            ->whereDate('support_sessions.occurs_on', '<=', $to)
            ->toBase()
            ->selectRaw('support_sessions.status as session_status, timetable_activity_session_participants.presence as presence, count(*) as total, max(support_sessions.occurs_on) as last_on')
            ->groupBy('support_sessions.status', 'timetable_activity_session_participants.presence')
            ->get();

        $summary = ['from' => $from, 'to' => $to, 'days' => self::DIARY_DAYS, 'registered' => 0, 'done' => 0, 'partial' => 0, 'not_held' => 0, 'present' => 0, 'partial_presence' => 0, 'absent' => 0, 'last_on' => null];

        foreach ($rows as $row) {
            $status = TimetableActivitySessionStatus::tryFrom((string) $row->session_status);
            $total = (int) $row->total;

            if ($status === null || $status === TimetableActivitySessionStatus::Planned) {
                continue;
            }

            $summary['registered'] += $total;
            $summary[match ($status) {
                TimetableActivitySessionStatus::Done => 'done',
                TimetableActivitySessionStatus::Partial => 'partial',
                default => 'not_held',
            }] += $total;

            if ($status->wasHeld()) {
                $presence = SessionPresence::tryFrom((string) $row->presence);

                if ($presence !== null) {
                    $summary[match ($presence) {
                        SessionPresence::Present => 'present',
                        SessionPresence::Partial => 'partial_presence',
                        SessionPresence::Absent => 'absent',
                    }] += $total;
                }
            }

            $last = substr((string) $row->last_on, 0, 10);
            $summary['last_on'] = $summary['last_on'] === null || $last > $summary['last_on'] ? $last : $summary['last_on'];
        }

        return $summary;
    }
}
