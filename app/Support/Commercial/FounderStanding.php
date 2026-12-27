<?php

namespace App\Support\Commercial;

use App\Models\AuditEvent;
use App\Models\CommercialCondition;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\PaymentStatus;
use App\Models\SubscriptionPayment;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Em que situação está um Membro Fundador DEPOIS da adesão (ADR-0023).
 *
 * QUATRO COISAS DIFERENTES, que não se podem confundir:
 *
 *  - **Identificação** (`isMember`): aderiu como fundador. Não se perde.
 *  - **Direito ao desconto** (`hasRenewalDiscount`): enquanto as renovações
 *    forem consecutivas.
 *  - **Validade** (`coveredUntil`): até quando vai o período já pago. A renovação
 *    é consecutiva se for pedida (ou paga) até esse dia, inclusive.
 *  - **Interrupção**: um período que começa depois de o anterior ter acabado, um
 *    período que acabou sem renovação, ou um reembolso. A reativação paga o
 *    preço regular.
 *
 * O PRIMEIRO PERÍODO PROVA-SE COM UM PAGAMENTO. Um lugar confirmado sem
 * dinheiro, ou reembolsado, não é um primeiro ano pago.
 *
 * Só LÊ. Não atribui lugares nem altera pagamentos.
 */
class FounderStanding
{
    public function __construct(protected FounderSeats $seats) {}

    /** A marca que um pedido de renovação leva, e que o pagamento confirmado herda. */
    public const RENEWAL_FLAG = 'founder_renewal';

    /** Quando foi feito o pedido que o pagamento confirmou: a data que conta para o regime. */
    public const JOINED_AT_FLAG = 'founder_joined_at';

    /**
     * O instante que separa os dois regimes, ou null sem valor configurado.
     * Uma data sem hora vale o dia inteiro.
     */
    public static function legacyUntil(): ?CarbonImmutable
    {
        $configured = trim((string) config('billing.founder.legacy_until'));

        if (preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?$/', $configured) !== 1) {
            return null;
        }

        $instant = CarbonImmutable::parse($configured, 'Europe/Lisbon');

        return strlen($configured) === 10 ? $instant->addDay()->startOfDay() : $instant;
    }

    /**
     * Mantém o valor anunciado antes da alteração comercial? Conta a data em que
     * o lugar foi reservado, em que um pagamento Fundador foi feito ou em que o
     * operador marcou a conta. Sem instante configurado, quem já tem alguma
     * destas provas fica no regime mais favorável.
     */
    public function keepsFounderPrice(Organization $organization): bool
    {
        $joinedAt = $this->joinedAt($organization);
        $until = self::legacyUntil();

        if ($until === null) {
            return $joinedAt !== null;
        }

        return ($joinedAt ?? CarbonImmutable::now())->lessThan($until);
    }

    public function for(Organization $organization, ?CarbonInterface $at = null): FounderStandingResult
    {
        $at ??= Carbon::now();
        $payments = $this->payments($organization);
        $paid = $payments->where('status', PaymentStatus::Paid)->values();
        $refunded = $payments->contains(
            fn (SubscriptionPayment $payment): bool => $payment->status === PaymentStatus::Refunded
                && $payment->commercial_condition === CommercialCondition::Founder,
        );
        $seat = $this->seats->seatOf($organization);

        $first = $paid->first(
            fn (SubscriptionPayment $payment): bool => $payment->commercial_condition === CommercialCondition::Founder,
        ) ?? ($seat?->isConfirmed() === true ? $paid->first() : null);

        if ($first === null) {
            return $this->withoutPayment($organization, $seat?->isConfirmed() === true, $refunded, $at);
        }

        $coveredUntil = $first->period_ends_at
            ?? ($first->period_starts_at ?? $first->paid_at ?? $first->created_at)?->copy()->addYear();

        $interrupted = $refunded;

        foreach ($paid as $payment) {
            if ($payment->getKey() === $first->getKey() || $coveredUntil === null) {
                continue;
            }

            // Sem datas de período (registo manual), o período infere-se: uma
            // renovação paga a tempo continua o anterior, e nunca se perde o
            // benefício só por faltarem datas.
            $paidAt = $payment->paid_at ?? $payment->created_at;
            $onTime = ($payment->metadata[self::RENEWAL_FLAG] ?? false) === true
                || ($paidAt !== null && $paidAt->lessThanOrEqualTo($coveredUntil->copy()->endOfDay()));
            $starts = $payment->period_starts_at
                ?? ($onTime || $paidAt === null ? $coveredUntil : $paidAt);
            $ends = $payment->period_ends_at ?? $starts->copy()->addYear();

            if ($ends->lessThanOrEqualTo($coveredUntil)) {
                continue;
            }

            if (($payment->metadata[self::RENEWAL_FLAG] ?? false) !== true
                && $starts->greaterThan($coveredUntil->copy()->endOfDay())) {
                $interrupted = true;
            }

            $coveredUntil = $ends;
        }

        return new FounderStandingResult(
            isMember: true,
            hasPaidFirstPeriod: true,
            coveredUntil: $coveredUntil,
            hasRenewalDiscount: ! $interrupted
                && $coveredUntil !== null
                && $at->lessThanOrEqualTo($coveredUntil->copy()->endOfDay()),
        );
    }

    /**
     * Sem um período pago. Três casos: reembolsado (perdeu o benefício); marcado
     * pelo operador antes do instante de corte (tem a condição anterior, sem
     * gastar um lugar novo); ou só identificado.
     */
    protected function withoutPayment(Organization $organization, bool $seatConfirmed, bool $refunded, CarbonInterface $at): FounderStandingResult
    {
        if ($refunded) {
            return new FounderStandingResult(true, false, null, false, forfeited: true);
        }

        $marked = $this->operatorMark($organization);
        $until = self::legacyUntil();

        if ($marked !== null && $this->seats->seatOf($organization) === null
            && ($until === null || $marked['at']->lessThan($until))) {
            $termEndsAt = $marked['termEndsAt'];

            return new FounderStandingResult(
                isMember: true,
                hasPaidFirstPeriod: true,
                coveredUntil: $termEndsAt,
                hasRenewalDiscount: $termEndsAt === null || $at->lessThanOrEqualTo($termEndsAt->copy()->endOfDay()),
            );
        }

        return new FounderStandingResult($marked !== null || $seatConfirmed, false, null, false);
    }

    protected function joinedAt(Organization $organization): ?CarbonInterface
    {
        $dates = [$this->seats->seatOf($organization)?->claimed_at, $this->operatorMark($organization)['at'] ?? null];

        foreach ($this->payments($organization) as $payment) {
            if ($payment->status !== PaymentStatus::Paid || $payment->commercial_condition !== CommercialCondition::Founder) {
                continue;
            }

            $requestedAt = $payment->metadata[self::JOINED_AT_FLAG] ?? null;
            array_push($dates, $payment->paid_at, $payment->created_at, is_string($requestedAt) ? Carbon::parse($requestedAt) : null);
        }

        return collect($dates)->filter()->min();
    }

    /** @return Collection<int, SubscriptionPayment> */
    protected function payments(Organization $organization): Collection
    {
        return SubscriptionPayment::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->orderBy('paid_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * A marca de Fundador posta por uma pessoa (ou herdada numa subscrição): quando
     * foi posta, e até quando vai o termo comercial, se houver.
     *
     * @return array{at: CarbonInterface, termEndsAt: ?CarbonInterface}|null
     */
    protected function operatorMark(Organization $organization): ?array
    {
        $subscription = OrganizationSubscription::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('commercial_condition', CommercialCondition::Founder)
            ->orderBy('id')
            ->first();

        if ($subscription === null) {
            return null;
        }

        $recorded = AuditEvent::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('event', 'commercial.condition_set')
            ->where('properties->condition', CommercialCondition::Founder->value)
            ->orderBy('id')
            ->first();

        return [
            'at' => $recorded->created_at ?? $subscription->created_at ?? $subscription->starts_at,
            'termEndsAt' => $subscription->commercial_term_ends_at,
        ];
    }
}
