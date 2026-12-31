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
use Illuminate\Support\Facades\Log;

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
 *  - **Interrupção**: um período que começa depois de o anterior ter acabado, ou
 *    um período que acabou sem renovação. A reativação paga o preço regular.
 *  - **Primeiro ano reembolsado**: a condição cessa e o lugar é libertado. O que
 *    existia até esse momento (pagamentos, marcas) deixa de contar; uma
 *    subscrição posterior é uma subscrição nova, às condições em vigor.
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

    /** O único formato aceite para o instante que separa os dois regimes (hora de Lisboa). */
    public const CUTOFF_FORMAT = 'Y-m-d H:i:s';

    /**
     * O instante que separa os dois regimes, ou null sem valor configurado.
     *
     * NUNCA LANÇA: é lido em cada pedido. Um valor que não seja exatamente
     * «AAAA-MM-DD HH:MM:SS» de uma data que exista vale como ausente, e fica
     * registado no log.
     */
    public static function legacyUntil(): ?CarbonImmutable
    {
        $configured = config('billing.founder.legacy_until');

        if ($configured === null || $configured === '') {
            return null;
        }

        $instant = self::parseCutoff($configured);

        if ($instant === null) {
            $reported = 'billing.invalid_cutoff.'.md5(serialize($configured));

            if (! app()->bound($reported)) {
                app()->instance($reported, true);
                Log::error('BILLING_FOUNDER_LEGACY_UNTIL inválido; tratado como ausente.', ['value' => $configured]);
            }
        }

        return $instant;
    }

    public static function parseCutoff(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value)) {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('!'.self::CUTOFF_FORMAT, $value, new \DateTimeZone('Europe/Lisbon'));

        // Ida e volta: recusa 30 de fevereiro, 24:00:00 e horas que a mudança
        // de hora saltou, que o PHP converteria em silêncio noutro instante.
        return $parsed === false || $parsed->format(self::CUTOFF_FORMAT) !== $value
            ? null
            : CarbonImmutable::instance($parsed);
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
        $paid = $this->periodPayments($this->sinceFirstYearRefund($payments));
        $seat = $this->seats->seatOf($organization);

        $first = $paid->first(
            fn (SubscriptionPayment $payment): bool => $payment->commercial_condition === CommercialCondition::Founder,
        ) ?? ($seat?->isConfirmed() === true ? $paid->first() : null);

        if ($first === null) {
            return $this->withoutPayment($organization, $seat?->isConfirmed() === true, $at);
        }

        $coveredUntil = $first->period_ends_at
            ?? ($first->period_starts_at ?? $first->paid_at ?? $first->created_at)?->copy()->addYear();

        // A interrupção decide-se SÓ pelo que está pago: um reembolso (de um
        // duplicado, de uma renovação) não entra na cobertura, e é a falta de
        // cobertura que interrompe.
        $interrupted = false;

        foreach ($paid as $payment) {
            if ($payment->getKey() === $first->getKey() || $coveredUntil === null) {
                continue;
            }

            [$starts, $ends] = $this->periodOf($payment, $coveredUntil);

            if ($ends === null || $ends->lessThanOrEqualTo($coveredUntil)) {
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
     * Até quando vai o que está pago, de Fundador ou não: a mesma leitura dos
     * registos sem datas, para que ninguém pague duas vezes o mesmo ano.
     */
    public function paidCoverage(Organization $organization): ?CarbonInterface
    {
        return $this->paidCoverageFrom($this->payments($organization));
    }

    /**
     * A mesma leitura, sobre pagamentos já carregados (todos os da organização,
     * por `paid_at` e `id`) — para quem lê várias contas de uma vez.
     *
     * @param  Collection<int, SubscriptionPayment>  $payments
     */
    public function paidCoverageFrom(Collection $payments): ?CarbonInterface
    {
        $coveredUntil = null;

        foreach ($this->periodPayments($payments->sortBy([['paid_at', 'asc'], ['id', 'asc']])->values()) as $payment) {
            [, $ends] = $this->periodOf($payment, $coveredUntil);

            if ($ends !== null && ($coveredUntil === null || $ends->greaterThan($coveredUntil))) {
                $coveredUntil = $ends;
            }
        }

        return $coveredUntil;
    }

    /**
     * Os pagamentos recebidos que compram um período: os que o dizem (datas) e
     * os registos manuais sem datas cujo valor é o de uma anuidade. Um
     * complemento ou um acerto não acrescenta um ano.
     *
     * @param  Collection<int, SubscriptionPayment>  $payments
     * @return Collection<int, SubscriptionPayment>
     */
    protected function periodPayments(Collection $payments): Collection
    {
        $annual = array_map('intval', [
            CommercialOffer::regularCents(),
            CommercialOffer::renewalCents(),
            config('billing.founder.price_cents'),
            config('billing.founder.legacy_renewal_price_cents'),
            ...config('billing.previous_annual_prices_cents', []),
        ]);

        return $payments
            ->filter(fn (SubscriptionPayment $payment): bool => $payment->status === PaymentStatus::Paid
                && ($payment->period_ends_at !== null || in_array($payment->amount_cents, $annual, true)))
            ->values();
    }

    /**
     * O período que um pagamento comprou. Sem datas (registo manual), infere-se:
     * pago a tempo continua o anterior, e nunca se perde o benefício só por
     * faltarem datas.
     *
     * @return array{?CarbonInterface, ?CarbonInterface}
     */
    protected function periodOf(SubscriptionPayment $payment, ?CarbonInterface $coveredUntil): array
    {
        $paidAt = $payment->paid_at ?? $payment->created_at;
        $onTime = $coveredUntil !== null && (($payment->metadata[self::RENEWAL_FLAG] ?? false) === true
            || ($paidAt !== null && $paidAt->lessThanOrEqualTo($coveredUntil->copy()->endOfDay())));
        $starts = $payment->period_starts_at ?? ($onTime || $paidAt === null ? $coveredUntil : $paidAt);

        return [$starts, $payment->period_ends_at ?? $starts?->copy()->addYear()];
    }

    /**
     * Sem um período pago. Dois casos: marcado pelo operador antes do instante de
     * corte (tem a condição anterior, sem gastar um lugar novo); ou só
     * identificado.
     */
    protected function withoutPayment(Organization $organization, bool $seatConfirmed, CarbonInterface $at): FounderStandingResult
    {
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

        foreach ($this->sinceFirstYearRefund($this->payments($organization)) as $payment) {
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

        $markedAt = $recorded->created_at ?? $subscription->created_at ?? $subscription->starts_at;
        $refundedAt = $this->firstYearRefundedAt($this->payments($organization));

        if ($refundedAt !== null && $markedAt->lessThanOrEqualTo($refundedAt)) {
            return null;
        }

        return ['at' => $markedAt, 'termEndsAt' => $subscription->commercial_term_ends_at];
    }

    /**
     * Quando foi devolvido um primeiro ano de Fundador: um reembolso num momento
     * em que não havia outro pagamento de Fundador recebido (o de um duplicado
     * ou de uma renovação não conta). Null se nunca aconteceu.
     *
     * @param  Collection<int, SubscriptionPayment>  $payments
     */
    protected function firstYearRefundedAt(Collection $payments): ?CarbonInterface
    {
        $founder = $payments->where('commercial_condition', CommercialCondition::Founder);

        return $founder
            ->filter(fn (SubscriptionPayment $refund): bool => $refund->status === PaymentStatus::Refunded
                && $refund->status_changed_at !== null
                && ! $founder->contains(fn (SubscriptionPayment $other): bool => $other->status === PaymentStatus::Paid
                    && $other->created_at !== null
                    && $other->created_at->lessThanOrEqualTo($refund->status_changed_at)))
            ->max('status_changed_at');
    }

    /**
     * @param  Collection<int, SubscriptionPayment>  $payments
     * @return Collection<int, SubscriptionPayment>
     */
    protected function sinceFirstYearRefund(Collection $payments): Collection
    {
        $refundedAt = $this->firstYearRefundedAt($payments);

        return $refundedAt === null
            ? $payments
            : $payments->filter(fn (SubscriptionPayment $payment): bool => $payment->created_at?->greaterThan($refundedAt) === true)->values();
    }
}
