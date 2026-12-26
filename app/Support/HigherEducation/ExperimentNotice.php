<?php

namespace App\Support\HigherEducation;

use App\Models\CapabilityGrant;
use App\Models\Organization;

/**
 * O que a área do superior tem de lembrar a quem se ativou sozinho: que só valem dados
 * fictícios (até `real_data_allowed`) e, nos últimos 30 dias, que o período está a acabar.
 */
final class ExperimentNotice
{
    private const WARN_DAYS = 30;

    /** @return array{syntheticDataOnly: bool, endsOn: string|null}|null */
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

        $synthetic = config('lapis.higher_education.real_data_allowed') !== true;
        $endsOn = $latest->expires_at->lessThanOrEqualTo(now()->addDays(self::WARN_DAYS))
            ? $latest->expires_at->copy()->setTimezone($organization->timezone)->format('d/m/Y')
            : null;

        return $synthetic || $endsOn !== null ? ['syntheticDataOnly' => $synthetic, 'endsOn' => $endsOn] : null;
    }
}
