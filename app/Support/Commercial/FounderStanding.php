<?php

namespace App\Support\Commercial;

use App\Models\CommercialCondition;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\PaymentStatus;
use App\Models\SubscriptionPayment;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Em que situação está um Membro Fundador DEPOIS da adesão (ADR-0023).
 *
 * QUATRO COISAS DIFERENTES, que não se podem confundir:
 *
 *  - **Identificação** (`isMember`): aderiu como fundador. Não se perde.
 *  - **Direito ao desconto** (`hasRenewalDiscount`): 20 % sobre o preço regular
 *    em vigor, enquanto as renovações forem consecutivas.
 *  - **Validade** (`coveredUntil`): até quando vai o período já pago. A renovação
 *    é consecutiva se for pedida até esse dia, inclusive.
 *  - **Interrupção**: um período que começa depois de o anterior ter acabado, ou
 *    um período que acabou sem renovação. A reativação paga o preço regular.
 *
 * Só LÊ. Não atribui lugares nem altera pagamentos.
 */
class FounderStanding
{
    public function __construct(protected FounderSeats $seats) {}

    /** A marca que um pedido de renovação leva, e que o pagamento confirmado herda. */
    public const RENEWAL_FLAG = 'founder_renewal';

    /**
     * Aderiu quando a página anunciava «29,90 € / ano» sem limite? Conta a data
     * do lugar ou de um pagamento Fundador já feito; sem nenhum, a de agora.
     */
    public function keepsFounderPrice(Organization $organization): bool
    {
        $first = $this->paidPayments($organization)->first(
            fn (SubscriptionPayment $payment): bool => $payment->commercial_condition === CommercialCondition::Founder,
        );

        $joinedAt = collect([$this->seats->seatOf($organization)?->claimed_at, $first?->paid_at, $first?->created_at])
            ->filter()
            ->min() ?? Carbon::now();

        return $joinedAt->lessThanOrEqualTo(Carbon::parse((string) config('billing.founder.legacy_until'), 'Europe/Lisbon')->endOfDay());
    }

    public function for(Organization $organization, ?CarbonInterface $at = null): FounderStandingResult
    {
        $at ??= Carbon::now();
        $seat = $this->seats->seatOf($organization);
        $payments = $this->paidPayments($organization);

        $first = $payments->first(
            fn (SubscriptionPayment $payment): bool => $payment->commercial_condition === CommercialCondition::Founder,
        );

        $hasEvidence = $first !== null || ($seat !== null && $seat->isConfirmed());

        if (! $hasEvidence) {
            // Contas anteriores aos lugares, marcadas à mão pelo operador: têm a
            // identificação, mas sem prova de um primeiro período pago não há
            // renovação a calcular.
            return new FounderStandingResult(
                isMember: $this->markedByOperator($organization),
                hasPaidFirstPeriod: false,
                coveredUntil: null,
                hasRenewalDiscount: false,
            );
        }

        $coveredUntil = $first->period_ends_at
            ?? $seat?->confirmed_at?->copy()->addYear()
            ?? $first?->paid_at?->copy()->addYear();

        $interrupted = false;

        foreach ($payments as $payment) {
            if ($first !== null && $payment->getKey() === $first->getKey()) {
                continue;
            }

            if ($payment->period_starts_at === null || $payment->period_ends_at === null) {
                continue;
            }

            if ($coveredUntil === null || $payment->period_ends_at->lessThanOrEqualTo($coveredUntil)) {
                continue;
            }

            $renewal = ($payment->metadata[self::RENEWAL_FLAG] ?? false) === true;

            if (! $renewal && $payment->period_starts_at->greaterThan($coveredUntil->copy()->endOfDay())) {
                $interrupted = true;
            }

            $coveredUntil = $payment->period_ends_at;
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

    /** @return Collection<int, SubscriptionPayment> */
    protected function paidPayments(Organization $organization): Collection
    {
        return SubscriptionPayment::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('status', PaymentStatus::Paid)
            ->orderBy('period_starts_at')
            ->orderBy('id')
            ->get();
    }

    protected function markedByOperator(Organization $organization): bool
    {
        return OrganizationSubscription::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('commercial_condition', CommercialCondition::Founder)
            ->exists();
    }
}
