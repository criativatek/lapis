<?php

namespace App\Support\HigherEducation;

use App\Models\CapabilityGrant;
use App\Models\Organization;
use App\Support\Entitlements\Entitlements;

/**
 * O que a área do superior tem de lembrar a quem se ativou sozinho: que só valem dados
 * fictícios (até `real_data_allowed`) e, nos últimos 30 dias, que o período está a acabar.
 */
final class ExperimentNotice
{
    private const WARN_DAYS = 30;

    /** @return array{syntheticDataOnly: bool, endsOn: string|null, ended: bool}|null */
    public static function for(Organization $organization): ?array
    {
        $latest = CapabilityGrant::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('reason', Activation::GRANT_REASON)
            ->whereNull('revoked_at')
            ->orderByDesc('expires_at')
            ->first();

        if ($latest === null) {
            return null;
        }

        // A data oficial pode já ter avançado sem o comando ter corrido.
        $end = $latest->expires_at;
        $official = SelfService::enabled() && ! Activation::wasRevoked($organization)
            ? ExperimentalPeriod::endsAt($organization->timezone)
            : null;
        if ($official !== null && $official->greaterThan($end)) {
            $end = $official;
        }

        $past = $end->isPast();
        // «Terminou» só quando o acesso fechou mesmo: a administração pode tê-lo dado por outra via.
        $ended = $past && ! app(Entitlements::class)->allowsFor($organization, 'higher_education');
        $synthetic = ! $ended && config('lapis.higher_education.real_data_allowed') !== true;
        // Uma data passada nunca se anuncia como futura.
        $endsOn = ! $past && $end->lessThanOrEqualTo(now()->addDays(self::WARN_DAYS))
            ? $end->copy()->setTimezone($organization->timezone)->format('d/m/Y')
            : null;

        return $synthetic || $ended || $endsOn !== null
            ? ['syntheticDataOnly' => $synthetic, 'endsOn' => $endsOn, 'ended' => $ended]
            : null;
    }
}
