<?php

namespace App\Actions\Accounts;

use App\Models\AccountClosureIncident;
use App\Models\AccountClosureIncidentStatus;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Confirmar, no Backoffice, que um encerramento pendente ficou resolvido: regista quem confirmou
 * e quando. SÓ DEPOIS DE A FALHA DEIXAR DE EXISTIR — uma tentativa seguinte eliminou os ficheiros
 * e concluiu o encerramento (`resolved`, conta anonimizada). Confirmar um pendente não resolve
 * nada; para isso há «Tentar novamente agora» (`AttemptAccountClosure`).
 */
class ConfirmAccountClosureResolution
{
    public function __construct(protected AuditLog $audit) {}

    public function confirm(AccountClosureIncident $incident, User $operator): AccountClosureIncident
    {
        return DB::transaction(function () use ($incident, $operator): AccountClosureIncident {
            /** @var AccountClosureIncident $locked */
            $locked = AccountClosureIncident::query()->whereKey($incident->getKey())->lockForUpdate()->firstOrFail();
            $anonymised = User::query()->whereKey($locked->user_id)->whereNotNull('anonymized_at')->exists();

            if (! $locked->isResolved() || ! $anonymised) {
                throw ValidationException::withMessages([
                    'incident' => $locked->status === AccountClosureIncidentStatus::Confirmed
                        ? __('Esta resolução já foi confirmada.')
                        : __('Ainda não há nada para confirmar: o encerramento continua pendente. Corrija a causa e use «Tentar novamente agora».'),
                ]);
            }

            $locked->forceFill([
                'status' => AccountClosureIncidentStatus::Confirmed,
                'confirmed_at' => now(),
                'confirmed_by' => $operator->getKey(),
            ])->save();

            $this->audit->recordPlatform(
                'account.closure_incident_confirmed',
                $operator,
                __('Confirmou a resolução de um encerramento de conta pendente.'),
                [
                    'incident' => $locked->ulid,
                    'user_id' => (int) $locked->user_id,
                    'attempts' => (int) $locked->attempts,
                ],
            );

            return $locked;
        });
    }
}
