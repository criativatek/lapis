<?php

namespace App\Actions\HigherEducation;

use App\Models\CapabilityGrant;
use App\Models\CapabilityGrantSource;
use App\Models\Module;
use App\Models\Organization;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Entitlements\Entitlements;
use App\Support\HigherEducation\Activation;
use App\Support\HigherEducation\Conditions;
use App\Support\HigherEducation\ExperimentalPeriod;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * O próprio professor ativa o ensino superior na sua conta pessoal, aceitando o aviso da fase
 * experimental. É uma concessão de capacidade como as outras (revogável, nunca apagada), com o
 * fim do período oficial como validade e o registo de quem aceitou o quê na auditoria.
 */
class ActivateExperimentalAccess
{
    public function __construct(
        private Activation $activation,
        private AuditLog $audit,
        private CurrentOrganization $tenancy,
        private Entitlements $entitlements,
        private AcceptHigherEducationConditions $accept,
    ) {}

    public function handle(Organization $organization, User $teacher): CapabilityGrant
    {
        $grant = DB::transaction(function () use ($organization, $teacher): CapabilityGrant {
            // O bloqueio da organização serializa dois cliques: o segundo já a encontra ativa.
            $locked = Organization::query()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();
            $this->entitlements->flush();
            $endsAt = ExperimentalPeriod::endsAt($locked->timezone);

            if ($this->activation->status($locked, $teacher) !== Activation::AVAILABLE || $endsAt === null) {
                throw ValidationException::withMessages(['accept' => __('A ativação não está disponível para esta conta.')]);
            }

            $grant = $this->grant($locked, $teacher, $endsAt, 'higher_education.self_activated', 'Ensino superior ativado pelo próprio, na fase experimental.');
            // A autoativação é sempre com dados fictícios, e a aceitação fica registada como as outras.
            $this->accept->handle($locked, $teacher, Conditions::SYNTHETIC);

            return $grant;
        });

        $this->entitlements->flush();

        return $grant;
    }

    /**
     * Cria a concessão e regista-a na auditoria da organização. Quem chama já decidiu que pode.
     */
    public function grant(Organization $organization, ?User $teacher, \DateTimeInterface $endsAt, string $event, string $summary): CapabilityGrant
    {
        $grant = new CapabilityGrant;
        $grant->forceFill([
            'organization_id' => $organization->getKey(),
            'source' => CapabilityGrantSource::Direct,
            'capability_voucher_id' => null,
            'granted_by' => $teacher?->getKey(),
            'reason' => Activation::GRANT_REASON,
            'starts_at' => now(),
            'expires_at' => $endsAt,
        ]);
        $grant->save();
        $grant->modules()->attach(Module::query()->where('key', 'higher_education')->firstOrFail()->getKey());

        $properties = [
            'capability_grant_id' => $grant->getKey(),
            // A versão das condições só se grava quando alguém as aceitou.
            ...($teacher === null ? [] : ['conditions_version' => Conditions::version(Conditions::SYNTHETIC)]),
            'expires_at' => $grant->expires_at->toIso8601String(),
        ];

        $this->tenancy->runFor($organization, fn () => $teacher === null
            ? $this->audit->recordWithoutCauser($event, $grant, $summary, $properties)
            : $this->audit->record($event, $grant, $teacher, $summary, $properties));

        return $grant;
    }
}
