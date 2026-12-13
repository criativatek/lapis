<?php

namespace App\Actions\Accompaniments;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\SupportHandover;
use App\Models\TimetableActivityParticipant;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\User;
use App\Services\Accompaniment\ReassignableSupports;
use App\Services\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * REATRIBUIR um acompanhamento numa instituição (E13, EE19, D5, D8; docs/domain-model.md
 * §10.19): terminar o atual e criar o mesmo para outro profissional, NUM SÓ ATO (uma
 * transação — ou acontecem as duas coisas, ou nenhuma). Quem chama já autorizou
 * (AccompanimentPolicy::reassign).
 *
 * A DATA é o dia em que o novo profissional começa. Hoje: o atual termina já (como
 * «Terminar») e o novo vigora desde hoje. Um dia futuro: o atual vigora até à véspera e o
 * novo começa nesse dia. Nunca no passado — quem saía já tinha acesso nesses dias.
 *
 * NADA SE COPIA. O novo acompanhamento leva TODAS as responsabilidades e o fim previsto, nunca a
 * finalidade nem a informação partilhada (são texto de quem saía). Lembretes pessoais,
 * etiquetas pessoais, rascunhos de sínteses, o sumário das sessões, os próximos passos não partilhados
 * ficam onde estavam: são do autor. O que é história do acompanhamento (o diário com o aluno,
 * os objetivos, as medidas, as sínteses finalizadas) lê-se pelas regras de sempre, e o
 * painel «Continuidade» mostra-o ao novo profissional.
 *
 * OS APOIOS ESCOLHIDOS (decisão de produto, §10.19). Quem reatribui escolhe, um a um, que apoios
 * do profissional que sai passam com o aluno (ReassignableSupports; nenhum vem escolhido). Por
 * cada um: a participação do aluno termina no último dia do acompanhamento atual (a linha e as
 * sessões ficam — é história) e o aluno fica num APOIO POR AGENDAR do novo profissional
 * (SupportHandover), que ele agenda no seu horário. Nunca se copia o dia, a hora, a recorrência,
 * o local nem a designação — são compromissos pessoais de quem saía —, nunca se mexe no bloco
 * do horário dele nem nos outros alunos. Os apoios não escolhidos ficam exatamente como estão.
 *
 * TUDO NUMA TRANSAÇÃO, com o mesmo `lockForUpdate` do acompanhamento e das participações.
 *
 * AUDITORIA sem nomes nem texto: `accompaniment.ended` (motivo `reassigned`, se terminou já),
 * `accompaniment.created` e `accompaniment.reassigned` com os ids de um e do outro e dos apoios
 * que passaram; `support.participant_removed` em cada apoio de onde o aluno saiu.
 */
class ReassignAccompaniment
{
    public function __construct(
        protected AuditLog $audit,
        protected EndAccompaniment $ending,
        protected CreateAccompaniment $creator,
        protected ReassignableSupports $supports,
    ) {}

    /**
     * @param  list<string>  $supportUlids  as participações (ulid) do aluno nos apoios do profissional que sai que passam com ele
     */
    public function reassign(Organization $organization, Accompaniment $current, User $professional, User $by, string $from, array $supportUlids = []): Accompaniment
    {
        $today = $organization->today();
        $starts = CarbonImmutable::parse($from, $organization->timezone)->startOfDay();

        if ($starts->toDateString() < $today->toDateString()) {
            throw ValidationException::withMessages(['starts_on' => __('A mudança não pode ser numa data passada.')]);
        }

        if ($current->ends_on !== null && $starts->toDateString() > $current->ends_on->toDateString()) {
            throw ValidationException::withMessages(['starts_on' => __('O acompanhamento atual já termina antes dessa data.')]);
        }

        if ((int) $professional->getKey() === (int) $current->user_id) {
            throw ValidationException::withMessages(['professional_id' => __('Escolha outro profissional: este já acompanha o aluno.')]);
        }

        // UM ACOMPANHAMENTO POR PROFISSIONAL E ALUNO, EM CADA PERÍODO (§10.11): quem já acompanha
        // o aluno nesse período não recebe um segundo — as responsabilidades acrescentam-se ao
        // que já tem. Dito aqui, no campo do profissional, antes de mexer em nada.
        $alreadyAccompanies = Accompaniment::query()
            ->notEnded()
            ->where('student_id', $current->student_id)
            ->where('user_id', $professional->getKey())
            ->when($current->ends_on !== null, fn ($query) => $query->whereDate('starts_on', '<=', $current->ends_on?->toDateString()))
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $starts->toDateString()))
            ->exists();

        if ($alreadyAccompanies) {
            throw ValidationException::withMessages(['professional_id' => __('Este profissional já acompanha o aluno nesse período. Acrescente as responsabilidades ao acompanhamento que ele já tem e termine este, em vez de reatribuir.')]);
        }

        return DB::transaction(function () use ($organization, $current, $professional, $by, $starts, $today, $supportUlids): Accompaniment {
            /** @var Accompaniment $locked */
            $locked = Accompaniment::query()->whereKey($current->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->ended_at !== null) {
                throw ValidationException::withMessages(['professional_id' => __('Este acompanhamento já terminou.')]);
            }

            $plannedEnd = $locked->ends_on?->toDateString();
            $lastDayBefore = $starts->subDay()->toDateString();

            // Os apoios escolhidos, lidos e bloqueados ANTES de terminar o atual (a regra é a do
            // formulário: participações em vigor nos apoios do profissional que sai).
            $selected = $this->selectedSupports($locked, $today, $supportUlids);

            if ($starts->toDateString() === $today->toDateString() || $lastDayBefore < $locked->starts_on->toDateString()) {
                // Hoje (ou antes de o atual ter começado): termina já, como «Terminar».
                $this->ending->end($locked, $by, 'reassigned');
            } else {
                // Um dia futuro: o atual vigora até à véspera.
                $locked->forceFill(['ends_on' => $lastDayBefore])->save();
            }

            $created = $this->creator->forExistingStudent($organization, $locked->student, $professional, $by, [
                'responsibilities' => $locked->responsibilityValues(),
                'starts_on' => $starts->toDateString(),
                'ends_on' => $plannedEnd,
            ]);

            $handovers = $this->handOver($selected, $locked, $created, $by, $starts);

            $this->audit->record(
                'accompaniment.reassigned',
                $created,
                causer: $by,
                summary: __('Acompanhamento reatribuído.'),
                properties: [
                    'from_accompaniment_id' => (int) $locked->getKey(),
                    'to_accompaniment_id' => (int) $created->getKey(),
                    'previous_professional_id' => (int) $locked->user_id,
                    'professional_id' => (int) $professional->getKey(),
                    'student_id' => (int) $locked->student_id,
                    'starts_on' => $starts->toDateString(),
                    'responsibility' => $created->responsibility->value,
                    'responsibilities' => $created->responsibilityValues(),
                    'support_activity_ids' => array_map(fn (TimetableActivityParticipant $participant): int => (int) $participant->timetable_activity_id, $selected),
                    'support_handover_ids' => array_map(fn (SupportHandover $handover): int => (int) $handover->getKey(), $handovers),
                ],
            );

            return $created;
        });
    }

    /**
     * As participações escolhidas, bloqueadas. Uma que não seja deste aluno num apoio em vigor
     * do profissional que sai (outro aluno, outro colega, já terminada, um ulid forjado) recusa
     * o pedido inteiro — nada acontece.
     *
     * @param  list<string>  $ulids
     * @return list<TimetableActivityParticipant>
     */
    private function selectedSupports(Accompaniment $locked, CarbonImmutable $today, array $ulids): array
    {
        $ulids = array_values(array_unique($ulids));

        if ($ulids === []) {
            return [];
        }

        $found = $this->supports->query($locked, $today)
            ->whereIn('ulid', $ulids)
            ->with('activity')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($found->count() !== count($ulids)) {
            throw ValidationException::withMessages(['supports' => __('Um dos apoios escolhidos já não é deste aluno com este profissional. Recarregue a página.')]);
        }

        return array_values($found->all());
    }

    /**
     * Por cada apoio escolhido: a participação termina no último dia do acompanhamento atual (a
     * linha fica — é história), e o aluno fica num apoio por agendar do novo profissional.
     *
     * @param  list<TimetableActivityParticipant>  $selected
     * @return list<SupportHandover>
     */
    private function handOver(array $selected, Accompaniment $previous, Accompaniment $created, User $by, CarbonImmutable $starts): array
    {
        // O último dia do acompanhamento atual: hoje, se terminou já; senão a véspera da mudança.
        $lastDay = $previous->ends_on?->toDateString() ?? $starts->subDay()->toDateString();
        $handovers = [];

        foreach ($selected as $participant) {
            if ($participant->starts_on->toDateString() > $lastDay) {
                // Ainda não começou: não há sessões nem história — a participação não chega a existir.
                if ($this->hasSessions($participant)) {
                    throw ValidationException::withMessages(['supports' => __('Um dos apoios escolhidos já tem sessões registadas depois da mudança. Escolha outra data ou deixe esse apoio como está.')]);
                }

                $participant->delete();
            } elseif ($participant->ends_on === null || $participant->ends_on->toDateString() > $lastDay) {
                $participant->forceFill(['ends_on' => $lastDay])->save();
            }

            $this->audit->record('support.participant_removed', $participant->activity, causer: $by, summary: __('Participantes retirados de um apoio.'), properties: ['count' => 1, 'via' => 'reassignment']);

            $handover = new SupportHandover;
            $handover->forceFill([
                'student_id' => $previous->student_id,
                'accompaniment_id' => $created->getKey(),
                'from_accompaniment_id' => $previous->getKey(),
                'from_activity_id' => $participant->timetable_activity_id,
                'modality' => $participant->activity->modality,
                'starts_on' => $starts->toDateString(),
                'created_by' => $by->getKey(),
            ])->save();

            $handovers[] = $handover;
        }

        return $handovers;
    }

    private function hasSessions(TimetableActivityParticipant $participant): bool
    {
        return TimetableActivitySessionParticipant::query()
            ->where('student_id', $participant->student_id)
            ->whereHas('session', fn ($sessions) => $sessions
                ->where('timetable_activity_id', $participant->timetable_activity_id)
                ->whereDate('occurs_on', '>=', $participant->starts_on->toDateString()))
            ->exists();
    }
}
