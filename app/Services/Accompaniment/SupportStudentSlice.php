<?php

namespace App\Services\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Intervention;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\SupportModality;
use App\Models\TimetableActivityParticipant;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\User;
use App\Support\SupportSessions\ReservedAreas;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * O que se lê sobre UM aluno nos apoios e no diário de intervenção (E13,
 * incremento D; D6, D7 e D8) — a implementação da tabela de leitura
 * (StudentReadingTable, linhas `SUPPORT_*`).
 *
 * Três leitores, e cada um lê o que a sua relação com o aluno permite:
 *
 *  - `planned`: que o aluno tem um apoio — dia e hora, modalidade, profissional.
 *    Lê-o quem acompanha e quem leciona uma turma do aluno. Nunca o local, o
 *    sumário nem um nome de outro aluno.
 *  - `interventions`: as sessões em que o aluno participou, só a FATIA dele
 *    (presença e observação sobre ele), de qualquer autor. Lê-a quem acompanha
 *    HOJE o aluno — também a história de quem já saiu da organização (D8).
 *    Com o diário com etiquetas (decisão 4), a fatia leva também a APRECIAÇÃO da sessão
 *    sobre esse aluno e os OBJETIVOS dele trabalhados nela (a descrição só quando quem lê
 *    a pode ler: o objetivo está ativo, é seu, ou foi partilhado). As etiquetas da sessão
 *    são do autor, como o sumário. Os professores da turma não leem nada disto.
 *    Os próximos passos e o sumário só os lê o próprio autor.
 *  - `shared`: o que o autor MARCOU partilhar com os professores da turma
 *    (a observação individual e, em separado, os próximos passos da sessão).
 *  - `sharedDuring`: o mesmo, por acompanhamento JÁ TERMINADO — só o que o seu
 *    profissional partilhou enquanto ele vigorava (decisão de 2026-12-09).
 *
 * Quem chama já decidiu o acesso ao aluno (StudentPolicy / StudentAccess); isto
 * nunca decide quem pode ler, só o que cada leitura devolve. Todas as consultas
 * são constantes no número de linhas, e nenhuma devolve texto de outro aluno.
 */
final class SupportStudentSlice
{
    private const LIMIT = 30;

    private const SHARED_LIMIT = 5;

    /** Teto da leitura que alimenta a história dos acompanhamentos terminados. */
    private const HISTORY_LIMIT = 100;

    private const WEEKDAYS = [1 => 'segunda-feira', 2 => 'terça-feira', 3 => 'quarta-feira', 4 => 'quinta-feira', 5 => 'sexta-feira', 6 => 'sábado', 7 => 'domingo'];

    /**
     * Os apoios em vigor hoje a que o aluno pertence.
     *
     * @return list<array<string, mixed>>
     */
    public function planned(Student $student, User $viewer, ?CarbonImmutable $today = null): array
    {
        // Numa sessão de suporte, nada dos apoios nem do diário (área reservada).
        if (! ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT)) {
            return [];
        }

        return $this->plannedMany([(int) $student->getKey()], $viewer, $today)[(int) $student->getKey()] ?? [];
    }

    /**
     * Os apoios em vigor hoje de VÁRIOS alunos, em duas consultas, por ordem de
     * «o próximo primeiro» (a partir de hoje). É o que a lista «Alunos
     * acompanhados» usa para mostrar, com discrição, o próximo apoio.
     *
     * @param  array<int, int>  $studentIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function plannedMany(array $studentIds, User $viewer, ?CarbonImmutable $today = null): array
    {
        // Numa sessão de suporte, nada dos apoios nem do diário (área reservada).
        if (! ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT)) {
            return [];
        }

        if ($studentIds === []) {
            return [];
        }

        // O dia LOCAL da organização (a fonte única), não o do servidor.
        $now = $today ?? Accompaniment::tenantToday();
        $day = $now->toDateString();

        /** @var Collection<int, TimetableActivityParticipant> $participants */
        $participants = TimetableActivityParticipant::query()
            ->whereIn('student_id', $studentIds)
            ->on($day)
            ->with('activity.user:id,name')
            ->get();

        $result = [];

        foreach ($participants as $participant) {
            $activity = $participant->activity;

            if ($activity === null || ! $activity->isInForceOn($day)) {
                continue;
            }

            $own = (int) $activity->user_id === (int) $viewer->getKey();
            $result[(int) $participant->student_id][] = [
                'weekday' => (int) $activity->day_of_week,
                'weekday_label' => self::WEEKDAYS[(int) $activity->day_of_week] ?? '',
                'start_time' => substr($activity->starts_at, 0, 5),
                'end_time' => substr($activity->ends_at, 0, 5),
                'modality_label' => $activity->modality?->label(),
                'professional' => $own ? (string) $viewer->name : ($activity->user->name ?? ''),
                'is_own' => $own,
                // Quantos dias faltam para a próxima ocorrência (0 = hoje): ordena «o próximo primeiro».
                'in_days' => (((int) $activity->day_of_week - $now->dayOfWeekIso) % 7 + 7) % 7,
            ];
        }

        foreach ($result as $studentId => $rows) {
            usort($rows, fn (array $a, array $b): int => [$a['in_days'], $a['start_time']] <=> [$b['in_days'], $b['start_time']]);
            $result[$studentId] = array_map(fn (array $row): array => array_diff_key($row, ['in_days' => true]), $rows);
        }

        return $result;
    }

    /**
     * DOS ALUNOS DADOS, os que têm HOJE um apoio em vigor com esta modalidade — o mesmo
     * âmbito de `plannedMany` (de qualquer profissional, como o «Próximo apoio» da lista).
     * Serve o filtro «Modalidade de apoio» da lista «Alunos acompanhados»; não devolve
     * nada além dos ids.
     *
     * @param  array<int, int>  $studentIds
     * @return list<int>
     */
    public function studentsWithModality(array $studentIds, SupportModality $modality, ?CarbonImmutable $today = null): array
    {
        // Numa sessão de suporte, nada dos apoios nem do diário (área reservada).
        if (! ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT)) {
            return [];
        }

        if ($studentIds === []) {
            return [];
        }

        $day = ($today ?? Accompaniment::tenantToday())->toDateString();

        return array_values(TimetableActivityParticipant::query()
            ->whereIn('student_id', $studentIds)
            ->on($day)
            ->with('activity')
            ->get()
            ->filter(fn (TimetableActivityParticipant $participant): bool => $participant->activity !== null
                && $participant->activity->modality === $modality
                && $participant->activity->isInForceOn($day))
            ->map(fn (TimetableActivityParticipant $participant): int => (int) $participant->student_id)
            ->unique()
            ->all());
    }

    /**
     * As sessões em que o aluno participou — a fatia dele — para quem o
     * acompanha hoje.
     *
     * @return list<array<string, mixed>>
     */
    public function interventions(Student $student, User $viewer): array
    {
        // Numa sessão de suporte, nada dos apoios nem do diário (área reservada).
        if (! ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT)) {
            return [];
        }

        $rows = $this->participations($student, workedGoalsOf: (int) $student->getKey());

        return array_values($rows
            ->map(function (TimetableActivitySessionParticipant $row) use ($viewer): array {
                $session = $row->session;
                $own = (int) $session->user_id === (int) $viewer->getKey();

                return [
                    'occurs_on' => $session->occurs_on->toDateString(),
                    'start_time' => substr($session->starts_at, 0, 5),
                    'end_time' => substr($session->ends_at, 0, 5),
                    'modality_label' => $session->activity?->modality?->label(),
                    'status_label' => $session->status->label(),
                    'professional' => $own ? (string) $viewer->name : ($session->user->name ?? ''),
                    'is_own' => $own,
                    'presence' => $row->presence->value,
                    'presence_label' => $row->presence->label(),
                    'observation' => $row->observation,
                    'appraisal' => $row->appraisal?->value,
                    'appraisal_label' => $row->appraisal?->label(),
                    'worked_goals' => $session->relationLoaded('workedGoals')
                        ? array_values($session->workedGoals->map(fn (StudentGoal $goal): array => [
                            'description' => $goal->accompaniment->isCurrent() || (int) $goal->created_by === (int) $viewer->getKey() || $goal->share_with_class_teachers
                                ? $goal->description
                                : null,
                            'area_label' => $goal->area?->label(),
                        ])->all())
                        : [],
                    // Os próximos passos da sessão são do autor; quem acompanha o aluno
                    // só os lê quando o autor os marcou como partilhados (decisão do
                    // responsável do produto, incremento D).
                    'next_steps' => $own || $session->share_next_steps ? $session->next_steps : null,
                ];
            })
            ->all());
    }

    /**
     * As sessões do aluno LIGADAS a uma medida, desde o início dela — a mesma fatia de
     * `interventions` sem o texto: dia, hora, estado, profissional, presença e apreciação.
     * Lê-a quem acompanha hoje o aluno («Desde o início desta medida», §10.1).
     *
     * @return list<array{occurs_on: string, start_time: string, modality_label: string|null, status_label: string, professional: string, presence_label: string, appraisal_label: string|null}>
     */
    public function linkedToMeasure(Student $student, Intervention $measure, User $viewer): array
    {
        // Numa sessão de suporte, nada dos apoios nem do diário (área reservada).
        if (! ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT)) {
            return [];
        }

        return array_values($this->participations($student, linkedTo: $measure)
            ->map(fn (TimetableActivitySessionParticipant $row): array => [
                'occurs_on' => $row->session->occurs_on->toDateString(),
                'start_time' => substr($row->session->starts_at, 0, 5),
                'modality_label' => $row->session->activity?->modality?->label(),
                'status_label' => $row->session->status->label(),
                'professional' => (int) $row->session->user_id === (int) $viewer->getKey() ? (string) $viewer->name : ($row->session->user->name ?? ''),
                'presence_label' => $row->presence->label(),
                'appraisal_label' => $row->appraisal?->label(),
            ])
            ->all());
    }

    /**
     * As sessões do Diário DE QUEM ESTÁ A VER ligadas a uma medida da turma, desde que ela começou,
     * para acompanhar a revisão (E17, P5). Só as suas: o diário de um colega não é da turma. De cada
     * sessão só os alunos da medida, com a presença e a apreciação — nunca o sumário nem as notas.
     *
     * @param  array<int, string>  $names  os alunos da medida, por id de aluno
     * @return list<array{occurs_on: string, modality_label: string|null, status_label: string, professional: null, students: list<array{name: string, presence_label: string, appraisal_label: string|null}>}>
     */
    public function ownLinkedToMeasure(Intervention $measure, User $viewer, array $names): array
    {
        // Numa sessão de suporte, nada dos apoios nem do diário (área reservada).
        if (! ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT)) {
            return [];
        }

        return array_values(TimetableActivitySession::query()
            ->where('user_id', $viewer->getKey())
            ->whereDate('occurs_on', '>=', $measure->started_on->toDateString())
            ->whereHas('interventions', fn ($linked) => $linked->whereKey($measure->getKey()))
            ->with(['activity', 'participants'])
            ->orderByDesc('occurs_on')
            ->orderByDesc('starts_at')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (TimetableActivitySession $session): array => [
                'occurs_on' => $session->occurs_on->toDateString(),
                'modality_label' => $session->activity?->modality?->label(),
                'status_label' => $session->status->label(),
                'professional' => null,
                'students' => array_values($session->participants
                    ->filter(fn (TimetableActivitySessionParticipant $row): bool => isset($names[(int) $row->student_id]))
                    ->map(fn (TimetableActivitySessionParticipant $row): array => [
                        'name' => $names[(int) $row->student_id],
                        'presence_label' => $row->presence->label(),
                        'appraisal_label' => $row->appraisal?->label(),
                    ])
                    ->all()),
            ])
            ->all());
    }

    /**
     * O que foi partilhado com os professores da turma: observações individuais
     * marcadas e, por sessão, os próximos passos marcados. Poucos e recentes —
     * nunca uma cronologia (D7: não é o diário).
     *
     * @return list<array<string, mixed>>
     */
    public function shared(Student $student): array
    {
        // Numa sessão de suporte, nada dos apoios nem do diário (área reservada).
        if (! ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT)) {
            return [];
        }

        return array_values($this->participations($student, shared: true)
            ->map(fn (TimetableActivitySessionParticipant $row): array => [
                'occurs_on' => $row->session->occurs_on->toDateString(),
                'professional' => $row->session->user->name ?? '',
                'observation' => $row->share_with_class_teachers && trim((string) $row->observation) !== '' ? $row->observation : null,
                'next_steps' => $row->session->share_next_steps && trim((string) $row->session->next_steps) !== '' ? $row->session->next_steps : null,
            ])
            ->filter(fn (array $item): bool => $item['observation'] !== null || $item['next_steps'] !== null)
            ->all());
    }

    /**
     * O que cada acompanhamento JÁ TERMINADO deixou partilhado sobre o aluno
     * (decisão de 2026-12-09): as observações individuais e os próximos passos
     * que o profissional desse acompanhamento MARCOU partilhar, em sessões suas
     * com o aluno entre o início e o fim do acompanhamento. Os mesmos critérios
     * de `shared()`, recortados pela autoria e pelo período; nunca o sumário, o
     * diário nem o que não foi marcado. Uma consulta, seja qual for o número de
     * acompanhamentos, e poucos itens por acompanhamento.
     *
     * @param  Collection<int, Accompaniment>  $accompaniments  terminados, deste aluno
     * @return array<int, list<array{occurs_on: string, observation: string|null, next_steps: string|null}>> por id do acompanhamento
     */
    public function sharedDuring(Student $student, Collection $accompaniments): array
    {
        // Numa sessão de suporte, nada dos apoios nem do diário (área reservada).
        if (! ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT)) {
            return [];
        }

        if ($accompaniments->isEmpty()) {
            return [];
        }

        /** @var Collection<int, TimetableActivitySessionParticipant> $rows */
        $rows = TimetableActivitySessionParticipant::query()
            ->select('timetable_activity_session_participants.*')
            ->join('timetable_activity_sessions as support_sessions', 'support_sessions.id', '=', 'timetable_activity_session_participants.timetable_activity_session_id')
            ->where('timetable_activity_session_participants.student_id', $student->getKey())
            ->whereIn('support_sessions.user_id', $accompaniments->pluck('user_id')->unique()->values()->all())
            ->where(fn ($inner) => $inner
                ->where('timetable_activity_session_participants.share_with_class_teachers', true)
                ->orWhere('support_sessions.share_next_steps', true))
            ->with('session')
            ->orderByDesc('support_sessions.occurs_on')
            ->orderByDesc('support_sessions.starts_at')
            ->orderByDesc('timetable_activity_session_participants.id')
            ->limit(self::HISTORY_LIMIT)
            ->get();

        $result = [];

        foreach ($accompaniments as $accompaniment) {
            $from = $accompaniment->starts_on->toDateString();
            $to = $accompaniment->lastDay()?->toDateString();

            $result[(int) $accompaniment->getKey()] = array_values($rows
                ->filter(function (TimetableActivitySessionParticipant $row) use ($accompaniment, $from, $to): bool {
                    $session = $row->session;

                    if (! $session instanceof TimetableActivitySession || (int) $session->user_id !== (int) $accompaniment->user_id) {
                        return false;
                    }

                    $day = $session->occurs_on->toDateString();

                    return $day >= $from && ($to === null || $day <= $to);
                })
                ->map(fn (TimetableActivitySessionParticipant $row): array => [
                    'occurs_on' => $row->session->occurs_on->toDateString(),
                    'observation' => $row->share_with_class_teachers && trim((string) $row->observation) !== '' ? $row->observation : null,
                    'next_steps' => $row->session->share_next_steps && trim((string) $row->session->next_steps) !== '' ? $row->session->next_steps : null,
                ])
                ->filter(fn (array $item): bool => $item['observation'] !== null || $item['next_steps'] !== null)
                ->take(self::SHARED_LIMIT)
                ->all());
        }

        return $result;
    }

    /**
     * @return Collection<int, TimetableActivitySessionParticipant>
     */
    private function participations(Student $student, bool $shared = false, ?int $workedGoalsOf = null, ?Intervention $linkedTo = null): Collection
    {
        $query = TimetableActivitySessionParticipant::query()
            ->select('timetable_activity_session_participants.*')
            ->join('timetable_activity_sessions as support_sessions', 'support_sessions.id', '=', 'timetable_activity_session_participants.timetable_activity_session_id')
            ->where('timetable_activity_session_participants.student_id', $student->getKey())
            ->with(['session' => fn ($sessions) => $sessions->with([
                'user:id,name', 'activity',
                // Só os objetivos DESTE aluno trabalhados na sessão (nunca os de outro aluno).
                ...($workedGoalsOf === null ? [] : ['workedGoals' => fn ($goals) => $goals->where('student_goals.student_id', $workedGoalsOf)->with('accompaniment')]),
            ])])
            ->orderByDesc('support_sessions.occurs_on')
            ->orderByDesc('support_sessions.starts_at')
            ->orderByDesc('timetable_activity_session_participants.id');

        if ($linkedTo !== null) {
            $query->whereDate('support_sessions.occurs_on', '>=', $linkedTo->started_on->toDateString())
                ->whereExists(fn ($links) => $links->selectRaw('1')
                    ->from('timetable_activity_session_interventions as links')
                    ->whereColumn('links.timetable_activity_session_id', 'support_sessions.id')
                    ->where('links.intervention_id', $linkedTo->getKey()));
        }

        if ($shared) {
            $query->where(fn ($inner) => $inner
                ->where('timetable_activity_session_participants.share_with_class_teachers', true)
                ->orWhere('support_sessions.share_next_steps', true));
        }

        /** @var Collection<int, TimetableActivitySessionParticipant> $rows */
        $rows = $query->limit($shared ? self::SHARED_LIMIT * 4 : self::LIMIT)->get();

        $rows = $rows->filter(fn (TimetableActivitySessionParticipant $row): bool => $row->session instanceof TimetableActivitySession);

        return $shared ? $rows->take(self::SHARED_LIMIT)->values() : $rows->values();
    }
}
