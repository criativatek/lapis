<?php

namespace App\Actions\Timetable;

use App\Actions\Accompaniments\Goals\RecordGoalObservation;
use App\Models\Accompaniment;
use App\Models\DiaryTag;
use App\Models\Intervention;
use App\Models\SessionAppraisal;
use App\Models\SessionPresence;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\StudentGoalObservation;
use App\Models\TimetableActivity;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\TimetableActivitySessionStatus;
use App\Models\User;
use App\Services\Accompaniment\AccompaniedMeasures;
use App\Services\Accompaniment\PedagogicalResourceLinks;
use App\Services\Accompaniment\StudentGoalReader;
use App\Services\Audit\AuditLog;
use App\Services\Timetable\ActivityOccurrences;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Guarda o registo de UMA sessão de uma «outra atividade» (0.170.0).
 *
 * É O ÚNICO SÍTIO ONDE UMA SESSÃO NASCE. Ver o horário ou a semana nunca chega
 * aqui; nada converte atividades existentes em sessões.
 *
 * IDEMPOTENTE POR (ATIVIDADE, DATA). A linha da atividade é bloqueada
 * (`lockForUpdate`) e a sessão da data lida sob esse bloqueio, com o UNIQUE da
 * tabela por baixo: um pedido repetido, um duplo clique ou duas abas encontram
 * a sessão que o primeiro criou e editam-na. O mesmo bloqueio serializa a
 * atribuição do número da sessão.
 *
 * PARA CRIAR, a data tem de ser uma ocorrência do bloco (dia da semana certo,
 * vigência a cobri-la) e não pode ser um dia não letivo. Uma sessão que já
 * existe edita-se sempre — incluindo uma que ficou fora do horário atual.
 *
 * NUMERAÇÃO (opcional, por atividade): nunca entra em `LessonNumbering`. Ao
 * passar a «realizada» (ou «parcialmente realizada») sem número, recebe o
 * maior número das sessões da MESMA atividade, do mesmo professor e do mesmo
 * ano letivo, mais um, nunca abaixo do número inicial. Ao sair de uma sessão
 * realizada o número é limpo, sem renumerar as outras.
 *
 * APOIOS COM ALUNOS (E13, EE09). Quando a atividade tem participantes, a
 * sessão que se realiza (por inteiro ou em parte) ganha UMA LINHA POR ALUNO
 * participante nessa data, todos «presentes» — é o que «Realizada — todos
 * presentes» faz, num só pedido e sem nenhum campo. Uma falta ou uma
 * observação individual são só o que o professor acrescenta. Quem entrou
 * depois da data, ou saiu antes dela, nunca é acrescentado a essa sessão. Uma
 * sessão com linhas por aluno passa a ser história do acompanhamento
 * (`has_participants`): o sumário passa a guardar-se cifrado e a sessão deixa
 * de poder ser apagada em cascata com a conta do autor.
 *
 * REAGENDAR é o mecanismo mais simples que já existia: uma sessão que não se
 * realizou pode indicar uma nova data e hora, e nasce uma segunda sessão
 * (por realizar) nessa data, ligada à original. Não há motor de reagendamento.
 *
 * DIÁRIO COM ETIQUETAS (decisão 4 do contributo 1). As etiquetas da sessão (do sistema ou
 * pessoais do autor), a apreciação qualitativa por aluno e os objetivos TRABALHADOS por aluno
 * (só os que o autor pode ler: ativos, de alunos que acompanha hoje) guardam-se no mesmo
 * pedido. Registar a apreciação num objetivo é um toque explícito por objetivo
 * (`record_goals`), nunca automático e nunca em todos: cria UMA observação ligada à sessão
 * (RecordGoalObservation), com a data da sessão, e repetir o pedido não a duplica. NADA DISTO
 * TOCA NO SUMÁRIO: o texto gerado das etiquetas é composto no navegador e só chega aqui como
 * o sumário que o professor confirmou.
 *
 * A auditoria só regista contagens e vocabulário fechado, e só de sessões com
 * alunos: uma sessão sem participantes comporta-se exatamente como sempre.
 */
final class SaveActivitySession
{
    public function __construct(
        private readonly ActivityOccurrences $occurrences,
        private readonly AuditLog $audit,
        private readonly AccompaniedMeasures $measures,
        private readonly StudentGoalReader $goals,
        private readonly RecordGoalObservation $observations,
        private readonly PedagogicalResourceLinks $resources,
    ) {}

    /**
     * Guarda a sessão desta data, criando-a se ainda não existir.
     */
    public function forOccurrence(
        TimetableActivity $activity,
        string $date,
        ?string $summary,
        bool $summaryGiven,
        ActivitySessionAction $action,
        ?ActivitySessionDetails $details = null,
    ): TimetableActivitySession {
        $details ??= new ActivitySessionDetails;

        return DB::transaction(function () use ($activity, $date, $summary, $summaryGiven, $action, $details): TimetableActivitySession {
            /** @var TimetableActivity $locked */
            $locked = TimetableActivity::query()->whereKey($activity->getKey())->lockForUpdate()->firstOrFail();

            $session = $locked->sessions()->whereDate('occurs_on', $date)->lockForUpdate()->first();

            if ($session === null) {
                $this->assertCanCreate($locked, $date, $summary, $action, $details);
                $session = $this->create($locked, $date);
            }

            return $this->apply($session, $locked, $summary, $summaryGiven, $action, $details);
        });
    }

    /**
     * Edita uma sessão que já existe (por ulid) — sempre possível, esteja ou
     * não no horário atual.
     */
    public function forSession(
        TimetableActivitySession $session,
        ?string $summary,
        bool $summaryGiven,
        ActivitySessionAction $action,
        ?ActivitySessionDetails $details = null,
    ): TimetableActivitySession {
        $details ??= new ActivitySessionDetails;

        return DB::transaction(function () use ($session, $summary, $summaryGiven, $action, $details): TimetableActivitySession {
            $activity = $session->timetable_activity_id === null
                ? null
                : TimetableActivity::query()->whereKey($session->timetable_activity_id)->lockForUpdate()->first();

            /** @var TimetableActivitySession $locked */
            $locked = TimetableActivitySession::query()->whereKey($session->getKey())->lockForUpdate()->firstOrFail();

            return $this->apply($locked, $activity, $summary, $summaryGiven, $action, $details);
        });
    }

    private function assertCanCreate(TimetableActivity $activity, string $date, ?string $summary, ActivitySessionAction $action, ActivitySessionDetails $details): void
    {
        if (! $activity->occursOn($date)) {
            throw ValidationException::withMessages([
                'occurs_on' => __('Esta atividade não tem uma sessão nesta data.'),
            ]);
        }

        if (! $this->occurrences->isRegistrable($activity, $date)) {
            throw ValidationException::withMessages([
                'occurs_on' => __('Este dia é não letivo no calendário: não se pode registar uma sessão.'),
            ]);
        }

        // Sem texto, só um estado cria a sessão: «guardar» um registo vazio
        // não regista nada.
        if ($summary === null && ! $details->hasContent() && in_array($action, [ActivitySessionAction::Save, ActivitySessionAction::Reopen], true)) {
            throw ValidationException::withMessages([
                'summary' => __('Falta escrever o sumário antes de guardar.'),
            ]);
        }
    }

    private function create(TimetableActivity $activity, string $date): TimetableActivitySession
    {
        $session = new TimetableActivitySession;
        $session->forceFill([
            'user_id' => $activity->user_id,
            'timetable_activity_id' => $activity->getKey(),
            'activity_kind' => $activity->kind->value,
            'activity_title' => $activity->title,
            'class_id' => $activity->class_id,
            'academic_year_id' => $this->occurrences->academicYearFor($activity, $date)?->getKey(),
            'occurs_on' => $date,
            'starts_at' => $activity->starts_at,
            'ends_at' => $activity->ends_at,
            'status' => TimetableActivitySessionStatus::Planned,
        ]);
        $session->save();

        return $session;
    }

    private function apply(
        TimetableActivitySession $session,
        ?TimetableActivity $activity,
        ?string $summary,
        bool $summaryGiven,
        ActivitySessionAction $action,
        ActivitySessionDetails $details,
    ): TimetableActivitySession {
        $previousStatus = $session->status;
        $hadParticipants = (bool) $session->has_participants;

        $status = match ($action) {
            ActivitySessionAction::Save => $session->status,
            ActivitySessionAction::Done => TimetableActivitySessionStatus::Done,
            ActivitySessionAction::Partial => TimetableActivitySessionStatus::Partial,
            ActivitySessionAction::NotHeld => TimetableActivitySessionStatus::NotHeld,
            ActivitySessionAction::Reopen => TimetableActivitySessionStatus::Planned,
        };

        // O texto em claro antes de a sessão poder passar a ter alunos: se a
        // forma de o guardar mudar (cifrado), reescreve-se com a mesma frase.
        $plainSummary = $session->summary;

        $counts = $this->syncParticipants($session, $activity, $details, $status->wasHeld());

        if ($session->has_participants && ! $hadParticipants) {
            $session->summary = $plainSummary;
        }

        if ($summaryGiven) {
            $session->summary = $summary;
        }

        $session->status = $status;

        if ($details->nextStepsGiven) {
            $session->next_steps = $details->nextSteps;
        }

        if ($details->shareNextSteps !== null) {
            $session->share_next_steps = $details->shareNextSteps;
        }

        if ($details->durationGiven) {
            $session->duration_minutes = $details->durationMinutes;
        }

        // O motivo é de uma sessão que não se realizou; ao sair desse estado
        // deixa de fazer sentido.
        $session->not_held_reason = $status === TimetableActivitySessionStatus::NotHeld
            ? ($details->notHeldReason ?? $session->not_held_reason)
            : null;

        if (! $status->wasHeld()) {
            $session->session_number = null;
        } elseif ($session->session_number === null && $activity !== null && $activity->numbering_enabled) {
            $session->session_number = $this->nextNumber($session, $activity);
        }

        $session->save();

        $rescheduled = $this->syncReschedule($session, $activity, $status, $details);
        $this->syncInterventions($session, $details);
        $counts['tags'] = $this->syncTags($session, $details);
        // Os recursos referidos (EE17): do autor ou partilhados com a escola; os que já estavam ficam.
        $counts['resources'] = $this->resources->syncSession($session, $details->resourceUlids);
        $diary = $this->syncWorkedGoals($session, $details, $status);
        $counts['worked_goals'] = $diary['worked_goals'];
        $counts['goal_observations'] = $diary['goal_observations'];
        $this->auditChange($session, $previousStatus, $status, $counts, $rescheduled, $details);

        return $session;
    }

    /**
     * Cria, completa e atualiza as linhas por aluno. Devolve as contagens para
     * a auditoria (nunca nomes nem texto).
     *
     * @return array{participants: int, absent: int, partial: int, notes: int, shared: int, appraisals: int}
     */
    private function syncParticipants(
        TimetableActivitySession $session,
        ?TimetableActivity $activity,
        ActivitySessionDetails $details,
        bool $held,
    ): array {
        $date = $session->occurs_on->toDateString();
        $eligible = $activity === null
            ? []
            : $activity->participants()->on($date)->pluck('student_id')->map(fn ($id): int => (int) $id)->values()->all();

        /** @var Collection<int, TimetableActivitySessionParticipant> $rows */
        $rows = $session->participants()->get()->keyBy(fn (TimetableActivitySessionParticipant $row): int => (int) $row->student_id);

        $specIds = $this->resolveSpecs($details, $eligible, $rows->keys()->values()->all());

        // A sessão que se realiza leva TODOS os participantes dessa data (e só
        // eles), presentes por omissão; uma que ainda não se realizou só ganha
        // as linhas que o professor pediu.
        $wanted = $held ? array_values(array_unique([...$eligible, ...array_keys($specIds)])) : array_keys($specIds);

        foreach ($wanted as $studentId) {
            $spec = $specIds[$studentId] ?? [];
            $row = $rows->get($studentId);

            if ($row === null) {
                $row = new TimetableActivitySessionParticipant;
                $row->forceFill([
                    'timetable_activity_session_id' => $session->getKey(),
                    'student_id' => $studentId,
                    'presence' => $spec['presence'] ?? SessionPresence::Present,
                    'share_with_class_teachers' => false,
                ]);
                $rows->put($studentId, $row);
            } elseif (isset($spec['presence'])) {
                $row->presence = $spec['presence'];
            }

            if (array_key_exists('observation', $spec)) {
                $row->observation = $spec['observation'];
            }

            if (array_key_exists('share', $spec)) {
                $row->share_with_class_teachers = $spec['share'];
            }

            if (array_key_exists('appraisal', $spec)) {
                $row->appraisal = $spec['appraisal'];
            }

            // Um aluno ausente não tem apreciação desta sessão: a apreciação sai com a falta.
            if ($row->presence === SessionPresence::Absent && $row->appraisal !== null) {
                if (($spec['appraisal'] ?? null) !== null) {
                    throw ValidationException::withMessages([
                        'participants' => __('Um aluno ausente não tem apreciação desta sessão.'),
                    ]);
                }

                $row->appraisal = null;
            }

            if (! $row->exists || $row->isDirty()) {
                $row->save();
            }
        }

        if ($rows->isNotEmpty() && ! $session->has_participants) {
            $session->has_participants = true;
        }

        return [
            'participants' => $rows->count(),
            'absent' => $rows->filter(fn (TimetableActivitySessionParticipant $row): bool => $row->presence === SessionPresence::Absent)->count(),
            'partial' => $rows->filter(fn (TimetableActivitySessionParticipant $row): bool => $row->presence === SessionPresence::Partial)->count(),
            'notes' => $rows->filter(fn (TimetableActivitySessionParticipant $row): bool => trim((string) $row->observation) !== '')->count(),
            'shared' => $rows->filter(fn (TimetableActivitySessionParticipant $row): bool => $row->share_with_class_teachers && trim((string) $row->observation) !== '')->count(),
            'appraisals' => $rows->filter(fn (TimetableActivitySessionParticipant $row): bool => $row->appraisal !== null)->count(),
        ];
    }

    /**
     * Resolve os ULIDs do pedido para ids de aluno. Um aluno que não seja um
     * participante dessa data (nem já tenha linha nesta sessão) responde como
     * um que não existe: nunca se confirma que o aluno existe noutro sítio.
     *
     * @param  array<int, int>  $eligible
     * @param  array<int, int>  $existing
     * @return array<int, array{presence?: SessionPresence, observation?: string|null, share?: bool, appraisal?: SessionAppraisal|null, goals?: list<string>, record_goals?: list<string>}>
     */
    private function resolveSpecs(ActivitySessionDetails $details, array $eligible, array $existing): array
    {
        if ($details->participants === []) {
            return [];
        }

        $ids = Student::query()->whereIn('ulid', array_keys($details->participants))->pluck('id', 'ulid');
        $allowed = array_flip([...$eligible, ...$existing]);
        $resolved = [];

        foreach ($details->participants as $ulid => $spec) {
            $id = $ids->get($ulid);

            if ($id === null || ! isset($allowed[(int) $id])) {
                throw ValidationException::withMessages([
                    'participants' => __('O aluno indicado não existe nesta sessão.'),
                ]);
            }

            $resolved[(int) $id] = $spec;
        }

        return $resolved;
    }

    /**
     * A segunda sessão de um reagendamento: só quando a sessão não se realizou
     * e o professor indicou a nova data. Ao sair de «não realizada», a sessão
     * reagendada que ainda não tem nada registado desaparece com a ligação.
     */
    private function syncReschedule(
        TimetableActivitySession $session,
        ?TimetableActivity $activity,
        TimetableActivitySessionStatus $status,
        ActivitySessionDetails $details,
    ): bool {
        $target = TimetableActivitySession::query()->where('rescheduled_from_id', $session->getKey())->first();

        if ($status !== TimetableActivitySessionStatus::NotHeld) {
            if ($target !== null && $this->isUntouchedReschedule($target)) {
                $target->delete();
            }

            return false;
        }

        if ($details->reschedule === null) {
            return false;
        }

        if ($activity === null) {
            throw ValidationException::withMessages([
                'reschedule_date' => __('Esta sessão já não pertence a uma atividade do horário: não se pode reagendar.'),
            ]);
        }

        $date = $details->reschedule['date'];

        $clash = $activity->occursOn($date)
            || $activity->sessions()->whereDate('occurs_on', $date)->when(
                $target !== null,
                fn ($query) => $query->whereKeyNot($target->getKey()),
            )->exists();

        if ($clash || $date === $session->occurs_on->toDateString()) {
            throw ValidationException::withMessages([
                'reschedule_date' => __('Já existe uma sessão desta atividade nesse dia. É preciso escolher outra data.'),
            ]);
        }

        if ($target !== null && ! $this->isUntouchedReschedule($target)) {
            throw ValidationException::withMessages([
                'reschedule_date' => __('A sessão reagendada já tem registos: não se pode mudar a data.'),
            ]);
        }

        $target ??= new TimetableActivitySession;
        $target->forceFill([
            'user_id' => $session->user_id,
            'timetable_activity_id' => $activity->getKey(),
            'activity_kind' => $session->activity_kind,
            'activity_title' => $session->activity_title,
            'class_id' => $session->class_id,
            'academic_year_id' => $this->occurrences->academicYearFor($activity, $date)?->getKey(),
            'occurs_on' => $date,
            'starts_at' => $details->reschedule['starts_at'],
            'ends_at' => $details->reschedule['ends_at'],
            'status' => TimetableActivitySessionStatus::Planned,
            'rescheduled_from_id' => $session->getKey(),
        ]);
        $target->save();

        return true;
    }

    private function isUntouchedReschedule(TimetableActivitySession $target): bool
    {
        return $target->status === TimetableActivitySessionStatus::Planned
            && ! $target->hasSummary()
            && ! $target->has_participants
            && trim((string) $target->next_steps) === '';
    }

    /**
     * As medidas a que a sessão se liga: só as ATIVAS de algum dos alunos
     * participantes, lidas pelo mesmo leitor que o resto do acompanhamento —
     * nunca se escrevem à mão.
     */
    private function syncInterventions(TimetableActivitySession $session, ActivitySessionDetails $details): void
    {
        if ($details->interventionUlids === null) {
            return;
        }

        $wanted = array_values(array_unique($details->interventionUlids));

        if ($wanted === []) {
            $session->interventions()->sync([]);

            return;
        }

        $author = User::query()->find($session->user_id);
        $studentIds = $session->participants()->pluck('student_id')->map(fn ($id): int => (int) $id)->all();

        $reachable = [];

        if ($author instanceof User && $studentIds !== []) {
            foreach ($this->measures->forStudents($studentIds, $author) as $rows) {
                foreach ($rows as $row) {
                    $reachable[(string) $row['ulid']] = true;
                }
            }
        }

        foreach ($wanted as $ulid) {
            if (! isset($reachable[$ulid])) {
                throw ValidationException::withMessages([
                    'interventions' => __('A medida indicada não está ativa para os alunos desta sessão.'),
                ]);
            }
        }

        $session->interventions()->sync(Intervention::query()->whereIn('ulid', $wanted)->pluck('id')->all());
    }

    /**
     * As etiquetas da sessão: as do sistema e as PESSOAIS DO AUTOR (nunca as de outra pessoa —
     * respondem como uma etiqueta que não existe). Uma etiqueta arquivada só se mantém se a
     * sessão já a tinha. Devolve quantas ficaram.
     */
    private function syncTags(TimetableActivitySession $session, ActivitySessionDetails $details): int
    {
        if ($details->tagUlids === null) {
            return $session->tags()->reorder()->count();
        }

        $wanted = array_values(array_unique($details->tagUlids));

        if ($wanted === []) {
            $session->tags()->sync([]);

            return 0;
        }

        $author = User::query()->find($session->user_id);
        $already = $session->tags()->pluck('diary_tags.id')->map(fn ($id): int => (int) $id)->flip();

        $tags = $author instanceof User
            ? DiaryTag::query()->visibleTo($author)->whereIn('ulid', $wanted)->get()->keyBy('ulid')
            : collect();

        $ids = [];

        foreach ($wanted as $ulid) {
            $tag = $tags->get($ulid);

            if (! $tag instanceof DiaryTag || ($tag->archived_at !== null && ! $already->has((int) $tag->getKey()))) {
                throw ValidationException::withMessages([
                    'tags' => __('A etiqueta indicada não existe.'),
                ]);
            }

            $ids[] = (int) $tag->getKey();
        }

        $session->tags()->sync($ids);

        return count($ids);
    }

    /**
     * Os objetivos trabalhados, por aluno, e as observações que o professor PEDIU (um toque
     * por objetivo). Só os objetivos que o autor pode ler — ativos, de alunos que acompanha
     * hoje — se escolhem; uma ligação a um objetivo que ele já não lê (passou a história) fica
     * como estava, nunca se apaga por omissão.
     *
     * @return array{worked_goals: int, goal_observations: int}
     */
    private function syncWorkedGoals(TimetableActivitySession $session, ActivitySessionDetails $details, TimetableActivitySessionStatus $status): array
    {
        $touched = collect($details->participants)->contains(
            fn (array $spec): bool => array_key_exists('goals', $spec) || array_key_exists('record_goals', $spec),
        );

        if (! $touched) {
            return ['worked_goals' => $session->workedGoals()->count(), 'goal_observations' => 0];
        }

        $author = User::query()->findOrFail($session->user_id);
        $rows = $session->participants()->with('student:id,ulid')->get()->keyBy(fn (TimetableActivitySessionParticipant $row): string => (string) $row->student?->ulid);
        $workable = $this->goals->workableInSessions($author, $rows->map(fn (TimetableActivitySessionParticipant $row): int => (int) $row->student_id)->values()->all());
        $linked = $session->workedGoals()->get(['student_goals.id', 'student_goals.ulid', 'student_goals.student_id'])->keyBy('ulid');

        $refuse = fn (): never => throw ValidationException::withMessages([
            'participants' => __('O objetivo indicado não existe para este aluno.'),
        ]);

        $attach = [];
        $detach = [];
        $requests = [];

        foreach ($details->participants as $studentUlid => $spec) {
            $row = $rows->get($studentUlid);

            if (! $row instanceof TimetableActivitySessionParticipant) {
                if (($spec['goals'] ?? []) !== [] || ($spec['record_goals'] ?? []) !== []) {
                    $refuse();
                }

                continue;
            }

            /** @var array<string, StudentGoal> $readable */
            $readable = collect($workable[(int) $row->student_id] ?? [])->keyBy('ulid')->all();

            if (array_key_exists('goals', $spec)) {
                foreach ($spec['goals'] as $ulid) {
                    if (! isset($readable[$ulid])) {
                        $refuse();
                    }

                    $attach[(int) $readable[$ulid]->getKey()] = true;
                }

                // Só se desliga o que o autor lê e deixou de escolher.
                foreach ($readable as $ulid => $goal) {
                    if (! in_array($ulid, $spec['goals'], true) && $linked->has($ulid)) {
                        $detach[] = (int) $goal->getKey();
                    }
                }
            }

            $worked = array_key_exists('goals', $spec)
                ? $spec['goals']
                : $linked->filter(fn (StudentGoal $goal): bool => (int) $goal->student_id === (int) $row->student_id)->keys()->all();

            foreach ($spec['record_goals'] ?? [] as $ulid) {
                if (! isset($readable[$ulid]) || ! in_array($ulid, $worked, true)) {
                    throw ValidationException::withMessages([
                        'participants' => __('Só se regista a apreciação num objetivo trabalhado nesta sessão.'),
                    ]);
                }

                $requests[] = [$row, $readable[$ulid]];
            }
        }

        if ($detach !== []) {
            $session->workedGoals()->detach($detach);
        }

        if ($attach !== []) {
            $session->workedGoals()->syncWithoutDetaching(array_keys($attach));
        }

        $recorded = 0;

        foreach ($requests as [$row, $goal]) {
            $recorded += $this->recordFromAppraisal($session, $row, $goal, $author, $status);
        }

        return ['worked_goals' => $session->workedGoals()->count(), 'goal_observations' => $recorded];
    }

    /**
     * Uma observação do objetivo a partir da apreciação do aluno nesta sessão — um só campo
     * (SessionAppraisal::goalObservationFields), a data da sessão, a ligação à sessão. Repetir
     * não duplica: se o autor já registou este objetivo a partir desta sessão, nada muda.
     */
    private function recordFromAppraisal(
        TimetableActivitySession $session,
        TimetableActivitySessionParticipant $row,
        StudentGoal $goal,
        User $author,
        TimetableActivitySessionStatus $status,
    ): int {
        if (! $status->wasHeld() || $row->presence === SessionPresence::Absent) {
            throw ValidationException::withMessages([
                'participants' => __('Só se regista num objetivo uma sessão realizada, com o aluno presente.'),
            ]);
        }

        if (! $row->appraisal instanceof SessionAppraisal) {
            throw ValidationException::withMessages([
                'participants' => __('É preciso escolher primeiro a apreciação do aluno nesta sessão.'),
            ]);
        }

        $day = $session->occurs_on->toDateString();

        if ($day > Accompaniment::tenantToday()->toDateString()) {
            throw ValidationException::withMessages([
                'participants' => __('Uma sessão futura ainda não se regista num objetivo.'),
            ]);
        }

        $exists = StudentGoalObservation::query()
            ->where('student_goal_id', $goal->getKey())
            ->where('timetable_activity_session_id', $session->getKey())
            ->where('created_by', $author->getKey())
            ->exists();

        if ($exists) {
            return 0;
        }

        $this->observations->record($goal, $author, [
            'observed_on' => $day,
            'timetable_activity_session_id' => (int) $session->getKey(),
            ...$row->appraisal->goalObservationFields(),
        ]);

        return 1;
    }

    /**
     * @param  array{participants: int, absent: int, partial: int, notes: int, shared: int, appraisals: int, tags: int, resources: int, worked_goals: int, goal_observations: int}  $counts
     */
    private function auditChange(
        TimetableActivitySession $session,
        TimetableActivitySessionStatus $previous,
        TimetableActivitySessionStatus $status,
        array $counts,
        bool $rescheduled,
        ActivitySessionDetails $details,
    ): void {
        if (! $session->has_participants && ! ($session->activity?->participants()->exists() ?? false)) {
            return;
        }

        $event = match (true) {
            $rescheduled => 'support_session.rescheduled',
            $status === TimetableActivitySessionStatus::NotHeld && $previous !== $status => 'support_session.cancelled',
            $previous === TimetableActivitySessionStatus::Planned && $status !== TimetableActivitySessionStatus::Planned => 'support_session.registered',
            default => 'support_session.changed',
        };

        $this->audit->record(
            $event,
            $session,
            summary: __('Sessão de apoio registada ou alterada.'),
            properties: [
                'status' => $status->value,
                'reason' => $session->not_held_reason?->value,
            ] + $counts,
        );

        $shareTouched = $details->shareNextSteps !== null
            || collect($details->participants)->contains(fn (array $spec): bool => array_key_exists('share', $spec));

        if ($shareTouched) {
            $this->audit->record(
                'support_session.sharing_changed',
                $session,
                summary: __('Partilha com os professores da turma alterada.'),
                properties: ['shared_notes' => $counts['shared'], 'next_steps_shared' => $session->share_next_steps],
            );
        }
    }

    /**
     * O maior número já dado a uma sessão desta atividade, deste professor e
     * deste ano letivo, mais um — e nunca abaixo do número inicial.
     */
    private function nextNumber(TimetableActivitySession $session, TimetableActivity $activity): int
    {
        $highest = TimetableActivitySession::query()
            ->where('timetable_activity_id', $activity->getKey())
            ->where('user_id', $session->user_id)
            ->when(
                $session->academic_year_id === null,
                fn ($query) => $query->whereNull('academic_year_id'),
                fn ($query) => $query->where('academic_year_id', $session->academic_year_id),
            )
            ->whereKeyNot($session->getKey())
            ->max('session_number');

        return max((int) $activity->numbering_start, ((int) $highest) + 1);
    }
}
