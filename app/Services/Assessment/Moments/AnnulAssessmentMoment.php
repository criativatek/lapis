<?php

namespace App\Services\Assessment\Moments;

use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentStatus;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Assessment\AssessmentMomentException;
use Illuminate\Support\Facades\DB;

/**
 * Anular a versão em vigor de um momento histórico, mediante motivo
 * (product-direction §3.4: nada se elimina definitivamente).
 *
 * NADA SE APAGA. O momento passa de `valid` a `annulled`, com quando, quem e
 * porquê; o conteúdo (pautas ou fotografia), as versões substituídas e o
 * próprio registo continuam consultáveis. O que muda é que deixa de contar:
 * as leituras «em vigor» excluem-no e o momento formal volta a aparecer por
 * consolidar.
 *
 * SEM DESANULAR. Quem quiser voltar a consolidar guarda a pauta de novo, o que
 * abre uma cadeia nova. Um momento anulado não se retifica e um substituído
 * não se anula — só a versão válida de uma cadeia.
 *
 * A linha é bloqueada na transação, como na retificação: anular e retificar ao
 * mesmo tempo não se atropelam. O MOTIVO NÃO VAI PARA A AUDITORIA: é texto
 * escrito por uma pessoa e vive no momento (§10.5).
 */
class AnnulAssessmentMoment
{
    public function __construct(protected AuditLog $audit) {}

    public function annul(AssessmentMoment $moment, User $actor, string $reason): AssessmentMoment
    {
        $reason = trim($reason);

        return DB::transaction(function () use ($moment, $actor, $reason): AssessmentMoment {
            /** @var AssessmentMoment $current */
            $current = AssessmentMoment::query()->whereKey($moment->getKey())->lockForUpdate()->firstOrFail();

            if ($current->status === AssessmentMomentStatus::Annulled) {
                throw AssessmentMomentException::alreadyAnnulled();
            }

            if ($current->status !== AssessmentMomentStatus::Valid) {
                throw AssessmentMomentException::notInForce();
            }

            $current->forceFill([
                'status' => AssessmentMomentStatus::Annulled,
                'annulled_at' => now(),
                'annulled_by' => $actor->id,
                'annulment_reason' => $reason,
            ])->save();

            $class = $current->schoolClass;

            $this->audit->record(
                'assessment_moment.annulled',
                $current,
                $actor,
                "Momento de consolidação anulado — {$class->label}.",
                [
                    'class_id' => $class->id,
                    'version' => $current->version,
                    'kind' => $current->kind->value,
                ],
            );

            return $current;
        });
    }
}
