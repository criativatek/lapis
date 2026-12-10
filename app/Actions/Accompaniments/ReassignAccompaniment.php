<?php

namespace App\Actions\Accompaniments;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\User;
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
 * NADA SE COPIA. O novo acompanhamento leva a responsabilidade e o fim previsto, nunca a
 * finalidade nem a informação partilhada (são texto de quem saía). Lembretes pessoais,
 * etiquetas pessoais, rascunhos de sínteses, o sumário das sessões, os próximos passos não partilhados
 * ficam onde estavam: são do autor. O que é história do acompanhamento (o diário com o aluno,
 * os objetivos, as medidas, as sínteses finalizadas) lê-se pelas regras de sempre, e o
 * painel «Continuidade» mostra-o ao novo profissional.
 *
 * AUDITORIA sem nomes nem texto: `accompaniment.ended` (motivo `reassigned`, se terminou já),
 * `accompaniment.created` e `accompaniment.reassigned` com os ids de um e do outro.
 */
class ReassignAccompaniment
{
    public function __construct(
        protected AuditLog $audit,
        protected EndAccompaniment $ending,
        protected CreateAccompaniment $creator,
    ) {}

    public function reassign(Organization $organization, Accompaniment $current, User $professional, User $by, string $from): Accompaniment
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

        return DB::transaction(function () use ($organization, $current, $professional, $by, $starts, $today): Accompaniment {
            /** @var Accompaniment $locked */
            $locked = Accompaniment::query()->whereKey($current->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->ended_at !== null) {
                throw ValidationException::withMessages(['professional_id' => __('Este acompanhamento já terminou.')]);
            }

            $plannedEnd = $locked->ends_on?->toDateString();
            $lastDayBefore = $starts->subDay()->toDateString();

            if ($starts->toDateString() === $today->toDateString() || $lastDayBefore < $locked->starts_on->toDateString()) {
                // Hoje (ou antes de o atual ter começado): termina já, como «Terminar».
                $this->ending->end($locked, $by, 'reassigned');
            } else {
                // Um dia futuro: o atual vigora até à véspera.
                $locked->forceFill(['ends_on' => $lastDayBefore])->save();
            }

            $created = $this->creator->forExistingStudent($organization, $locked->student, $professional, $by, [
                'responsibility' => $locked->responsibility->value,
                'starts_on' => $starts->toDateString(),
                'ends_on' => $plannedEnd,
            ]);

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
                ],
            );

            return $created;
        });
    }
}
