<?php

namespace App\Support\ExperimentalAreas;

use App\Actions\ExperimentalAreas\RequestExperimentalAreaAccess;
use App\Models\ExperimentalAccessRequestStatus;
use App\Models\Organization;
use App\Models\User;
use App\Support\Entitlements\AccessState;
use App\Support\Entitlements\Entitlements;
use Carbon\CarbonInterface;

/**
 * O que o professor vê sobre o acesso experimental a uma área, no ecrã do pedido e no ecrã de área
 * indisponível: se pode aderir (pedir, em `request`; ativar, em `self_service`), o estado do último
 * pedido e até quando vai a experimentação. Só ids e estados — nada de texto livre.
 */
final class ExperimentalAreaRequestState
{
    /**
     * A adesão está aberta: a área está em `request` (pede-se) ou em `self_service` (ativa-se), com o
     * fim por chegar e o texto legal em vigor.
     */
    public const OPEN = 'open';

    /**
     * A adesão está fechada (área desligada, sem data ou sem o texto legal que a descreve em vigor).
     */
    public const CLOSED = 'closed';

    /** A data de fim configurada já passou: a experimentação terminou. */
    public const ENDED = 'ended';

    /**
     * Nos últimos dias da campanha, o ecrã avisa que um pedido feito agora pode não ser decidido
     * antes do fim. É um limiar de aviso, não um prazo de resposta: nenhum prazo é prometido.
     */
    public const ENDS_SOON_DAYS = 14;

    public function __construct(private ExperimentalAreaActivation $activation, private Entitlements $entitlements) {}

    /**
     * Se esta pessoa tem alguma história com a área nesta organização (pedido, aceitação ou concessão
     * da área): mesmo com a área desligada, continua a poder ver em que ponto ficou.
     */
    public static function hasHistory(Organization $organization, User $user, ExperimentalArea $area): bool
    {
        return RequestExperimentalAreaAccess::latestFor($organization, $area) !== null
            || ExperimentalAreaConditions::everAccepted($organization, $user, $area)
            || $area->grantsOf($organization)->exists();
    }

    /**
     * Se a área aceita pedidos agora (`open`), se estão fechados (`closed`) ou se a experimentação já
     * terminou pela data (`ended`). Um só estado «fechado» para o ecrã do pedido, o ecrã de área
     * indisponível e Configurações › Plano: nenhum pede uma ação que já não é possível.
     *
     * Abre em `request` (o professor pede) e em `self_service` (o professor ativa), e só com a área
     * aberta (`isOpen()`: a data de fim no futuro e o texto legal que a descreve em vigor).
     */
    public static function window(ExperimentalArea $area, string $timezone): string
    {
        if ($area->hasEnded($timezone)) {
            return self::ENDED;
        }

        return in_array($area->activation(), [ExperimentalArea::REQUEST, ExperimentalArea::SELF_SERVICE], true) && $area->isOpen($timezone)
            ? self::OPEN
            : self::CLOSED;
    }

    /**
     * «31/08/2027» (DD/MM/AAAA), no fuso da conta: o formato das datas da Educação Especial e
     * Inclusão em todas as superfícies — site público, condições, pedido, Plano, Ajuda e Backoffice.
     */
    public static function date(CarbonInterface $date, string $timezone): string
    {
        return $date->copy()->setTimezone($timezone)->format('d/m/Y');
    }

    /**
     * @return array{key: string, name: string, activation: string, requestUrl: string, conditionsUrl: string, conditionsAvailable: bool, areaUrl: string, status: string, restricted: bool, requestWindow: string, endedOn: string|null, canRequest: bool, canWithdraw: bool, needsNewAcceptance: bool, otherAccess: bool, until: string|null, untilLabel: string|null, endsSoon: bool, accessUntil: string|null, request: array{status: string, statusLabel: string, createdAt: string, decidedAt: string|null}|null}
     */
    public function for(Organization $organization, User $user, ExperimentalArea $area): array
    {
        $status = $this->activation->status($organization, $user, $area);

        // Uma concessão em vigor não vence um bloqueio da administração: a área não abre.
        if ($status === ExperimentalAreaActivation::ACTIVE && ExperimentalAreaActivation::disabledByAdministration($organization, $area)) {
            $status = ExperimentalAreaActivation::UNAVAILABLE;
        }

        $latest = RequestExperimentalAreaAccess::latestFor($organization, $area);
        $timezone = $organization->timezone;
        $pending = $latest?->status === ExperimentalAccessRequestStatus::Pending;
        $window = self::window($area, $timezone);
        $selfService = $area->activation() === ExperimentalArea::SELF_SERVICE;
        $endsAt = $area->endsAt($timezone);
        $configuredEnd = $area->configuredEnd($timezone);
        // As condições mudaram depois do pedido: pede-se nova aceitação no mesmo pedido — só com os
        // pedidos abertos. Fechados (ou depois do fim) não há formulário, e não se pede o impossível.
        // Em `self_service` não: a ativação grava sempre a aceitação nova e fecha o pendente.
        $needsNewAcceptance = $pending && $window === self::OPEN && ! $selfService
            && ! ExperimentalAreaConditions::isCurrent($organization, $latest->acceptance_id, $area);

        // Com a área ativa, a data que conta é a da concessão (a última em vigor), não a da configuração.
        $accessUntil = null;

        if ($status === ExperimentalAreaActivation::ACTIVE) {
            $latestGrant = $area->grantsOf($organization)->whereNull('revoked_at')->where('starts_at', '<=', now())->where('expires_at', '>', now())->orderByDesc('expires_at')->first();
            $accessUntil = $latestGrant === null ? null : self::date($latestGrant->expires_at, $timezone);
        }

        // Já tem a área por outra via (uma concessão manual de piloto, uma exceção ou o plano).
        $otherAccess = $status !== ExperimentalAreaActivation::ACTIVE
            && $this->entitlements->accessStateFor($organization, $area->moduleKey()) === AccessState::Allowed;

        return [
            'key' => $area->key(),
            'name' => ExperimentalAreaPages::name($area),
            // Como se adere: `request` (pedir) ou `self_service` (ativar); `off` com a área desligada.
            'activation' => $area->activation(),
            'requestUrl' => ExperimentalAreaPages::requestUrl($area),
            'conditionsUrl' => ExperimentalAreaPages::conditionsUrl($area),
            'conditionsAvailable' => ExperimentalAreaConditions::published($area) || ExperimentalAreaConditions::everAccepted($organization, $user, $area),
            'areaUrl' => ExperimentalAreaPages::areaUrl($area),
            'status' => $status,
            // Uma restrição da administração (conta suspensa ou a encerrar, área bloqueada, concessão
            // revogada ou, em `self_service`, um pedido recusado) impede a adesão até ser levantada no
            // Backoffice: o ecrã diz que contacte o suporte. Só ids e estados, nunca o motivo interno.
            'restricted' => $status === ExperimentalAreaActivation::UNAVAILABLE && $user->owns($organization)
                && ExperimentalAreaActivation::restriction($organization, $area) !== null,
            'requestWindow' => $window,
            'endedOn' => $window === self::ENDED && $configuredEnd !== null ? self::date($configuredEnd, $timezone) : null,
            // Pode aderir agora: pedir (sem pendente, ou com as condições mudadas) ou, em
            // `self_service`, ativar — também com um pendente do modo anterior, que a ativação fecha.
            'canRequest' => $window === self::OPEN && $status === ExperimentalAreaActivation::AVAILABLE && (! $pending || $needsNewAcceptance || $selfService),
            // Só quem fez o pedido o retira, e só enquanto está pendente — em qualquer modo e momento.
            'canWithdraw' => $pending && $latest->user_id === $user->getKey(),
            'needsNewAcceptance' => $needsNewAcceptance,
            'otherAccess' => $otherAccess,
            // `until` é o que o formulário devolve para provar a data que se teve à vista; `untilLabel`
            // é o mesmo dia, para ler (hoje no mesmo formato DD/MM/AAAA).
            'until' => ExperimentalAreaConditions::until($area, $timezone),
            'untilLabel' => $endsAt === null ? null : self::date($endsAt, $timezone),
            // O aviso de que um pedido pode não ser decidido a tempo: só faz sentido quando se pede.
            'endsSoon' => $window === self::OPEN && ! $selfService && $endsAt !== null && $endsAt->lessThanOrEqualTo(now()->addDays(self::ENDS_SOON_DAYS)),
            'accessUntil' => $accessUntil,
            'request' => $latest === null ? null : [
                'status' => $latest->status->value,
                'statusLabel' => $latest->status->label(),
                'createdAt' => self::date($latest->created_at, $timezone),
                'decidedAt' => $latest->decided_at === null ? null : self::date($latest->decided_at, $timezone),
            ],
        ];
    }
}
