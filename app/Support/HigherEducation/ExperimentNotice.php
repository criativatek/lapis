<?php

namespace App\Support\HigherEducation;

use App\Models\CapabilityGrant;
use App\Models\Organization;
use App\Models\User;
use App\Support\Entitlements\AccessState;
use App\Support\Entitlements\Entitlements;
use Carbon\CarbonInterface;

/**
 * O que a área do superior tem sempre de lembrar a quem lá está, seja qual for a via do acesso: que só
 * valem dados fictícios (ou, com dados reais, que é experimental e até quando), que falta aceitar
 * as condições, e, nos últimos 30 dias, que o período está a acabar.
 */
final class ExperimentNotice
{
    private const WARN_DAYS = 30;

    /** @return array{syntheticDataOnly: bool, experimentalUntil: string|null, endsOn: string|null, ended: bool, concludingUntil: string|null, conclusionEndsOn: string|null, conditionsPending: bool, twoFactorRequired: bool} */
    public static function for(Organization $organization, ?User $user = null): array
    {
        $end = self::end($organization);
        $past = $end !== null && $end->isPast();
        $entitlements = app(Entitlements::class);
        // «Terminou» só quando o acesso fechou mesmo: a administração pode tê-lo dado por outra via.
        $ended = $past && ! $entitlements->allowsFor($organization, 'higher_education');
        $realData = Conditions::mode($organization) === Conditions::REAL_DATA;
        // Só se pede a quem pode mesmo escrever: uma conta só de consulta não tem o que aceitar.
        $state = $entitlements->accessStateFor($organization, 'higher_education');
        $writer = ! $ended && $user !== null && $state->permitsWrite();
        $concludingUntil = $state === AccessState::Concluding ? RestrictedConclusion::until($organization) : null;
        $twoFactor = $writer && Conditions::needsTwoFactor($organization, $user);
        $unaccepted = $writer && ! Conditions::accepted($organization, $user);
        $format = fn (CarbonInterface $date): string => $date->copy()->setTimezone($organization->timezone)->format('d/m/Y');
        // Uma data passada nunca se anuncia como futura.
        $endsOn = $end !== null && ! $past && $end->lessThanOrEqualTo(now()->addDays(self::WARN_DAYS)) ? $format($end) : null;

        return [
            // Enquanto não aceitar as condições da modalidade aplicável, vale a limitação aos fictícios.
            'syntheticDataOnly' => ! $ended && (! $realData || $unaccepted),
            'experimentalUntil' => $realData && ! $unaccepted && $end !== null && ! $past && $endsOn === null ? $format($end) : null,
            'endsOn' => $endsOn,
            'ended' => $ended,
            'concludingUntil' => $concludingUntil === null ? null : $format($concludingUntil),
            // Com o fim próximo, a data até à qual ainda se poderá concluir; `null` sem período configurado.
            'conclusionEndsOn' => $endsOn === null || RestrictedConclusion::days() === 0 ? null
                : $format($end->copy()->setTimezone($organization->timezone)->addDays(RestrictedConclusion::days())),
            // Sem a autenticação em dois passos pede-se primeiro essa, e não a aceitação.
            'conditionsPending' => $unaccepted && ! $twoFactor,
            'twoFactorRequired' => $twoFactor,
        ];
    }

    /** O fim previsto, para o texto das condições: o do acesso ou, sem ele, o oficial. */
    public static function untilDate(Organization $organization): ?string
    {
        $end = self::end($organization);
        $end = $end !== null && ! $end->isPast() ? $end : ExperimentalPeriod::endsAt($organization->timezone);

        return $end?->copy()->setTimezone($organization->timezone)->format('d/m/Y');
    }

    /** Quando acaba o acesso: a concessão que mais dura. `null` = sem fim marcado (plano ou exceção). */
    private static function end(Organization $organization): ?CarbonInterface
    {
        if (app(Entitlements::class)->allowsFor($organization, 'higher_education')
            && ! CapabilityGrant::query()
                ->withoutGlobalScope('organization')
                ->where('organization_id', $organization->getKey())
                ->whereNull('revoked_at')
                ->where('starts_at', '<=', now())
                ->where('expires_at', '>', now())
                ->whereHas('modules', fn ($query) => $query->where('key', 'higher_education'))
                ->exists()
            && ! Activation::selfActivated($organization)) {
            return null;
        }

        $grant = CapabilityGrant::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->whereNull('revoked_at')
            ->whereHas('modules', fn ($query) => $query->where('key', 'higher_education'))
            ->orderByDesc('expires_at')
            ->first();

        if ($grant === null) {
            return null;
        }

        // Numa ativação autónoma a data oficial pode já ter avançado sem o comando ter corrido.
        $official = $grant->reason === Activation::GRANT_REASON && SelfService::enabled() && ! Activation::wasRevoked($organization)
            ? ExperimentalPeriod::endsAt($organization->timezone)
            : null;

        return $official !== null && $official->greaterThan($grant->expires_at) ? $official : $grant->expires_at;
    }
}
