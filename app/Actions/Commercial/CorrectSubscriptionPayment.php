<?php

namespace App\Actions\Commercial;

use App\Models\CommercialCondition;
use App\Models\FounderSeat;
use App\Models\Organization;
use App\Models\PaymentStatus;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Models\VoucherRedemption;
use App\Services\Audit\AuditLog;
use App\Support\Commercial\FounderSeats;
use App\Support\Commercial\InternalTestAudit;
use App\Support\Commercial\PaymentCorrectionException;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The only way a recorded payment ever changes — and it never changes the money.
 *
 * `SubscriptionPayment` refuses at the model level any update touching the
 * amount, the currency, the date the money arrived, the organization, the period
 * or who recorded it. So "correcting" a payment cannot mean editing it. It means
 * moving its STATUS, with a reason and a name attached, and leaving the original
 * figure and date exactly where they are:
 *
 *  - **Refund** — the money went back to the customer. The payment stays in the
 *    history at its original amount, and leaves net revenue entirely, because
 *    only `paid` counts. TOTAL REFUNDS ONLY: this schema carries one amount, so
 *    a partial refund cannot be represented honestly and is not faked.
 *  - **Void** — the payment should never have been recorded (typed twice, wrong
 *    account, wrong figure). Same mechanism, different meaning, and the right
 *    fix for a wrong amount: void the bad row with a reason, record the correct
 *    one. Two rows and an audit trail, instead of one row that quietly became
 *    something else.
 *
 * A REASON IS MANDATORY in both cases, and both are refused on a payment that is
 * already refunded or cancelled — correcting a correction would be editing
 * history through the back door, and the trail would no longer say what
 * happened.
 */
class CorrectSubscriptionPayment
{
    /**
     * Tentativas de uma marca como teste interno. Bloqueia a organização e depois
     * o pedido, como o checkout; confirmar, anular e reembolsar bloqueiam o pedido
     * e, ao escrever o trilho, a organização. Dois operadores sobre o mesmo pedido
     * no mesmo instante podem cruzar os dois bloqueios: a base de dados escolhe
     * um, e a transação repete-se de raiz.
     */
    public const ATTEMPTS = 3;

    /**
     * O que o dono da conta lê de um pedido marcado como teste interno: na
     * Atividade, na exportação dos dados e no ecrã do pedido. Nunca o motivo.
     */
    public const NEUTRAL_TEST_SUMMARY = 'Pedido de teste interno';

    public function __construct(
        protected AuditLog $audit,
        protected CurrentOrganization $currentOrganization,
    ) {}

    /**
     * The money went back. Only a payment that actually counted as revenue can
     * be refunded — refunding a `pending` or `failed` one would claim money
     * moved that never did; void it instead.
     *
     * @throws PaymentCorrectionException
     */
    public function refund(SubscriptionPayment $payment, Organization $organization, User $operator, string $reason): SubscriptionPayment
    {
        if ($payment->status !== PaymentStatus::Paid) {
            throw PaymentCorrectionException::notRefundable($payment->status);
        }

        return DB::transaction(function () use ($payment, $organization, $operator, $reason): SubscriptionPayment {
            $refunded = $this->transition($payment, $organization, $operator, PaymentStatus::Refunded, $reason, 'commercial.payment_refunded', 'Pagamento reembolsado');

            $this->releaseSeatOfRefundedFirstYear($refunded, $organization, $operator);

            return $refunded;
        });
    }

    /**
     * Um primeiro ano devolvido faz cessar a condição de Membro Fundador e
     * liberta o lugar (ADR-0023 e Termos). Só quando não sobra nenhum outro
     * pagamento de Fundador recebido (um duplicado devolvido não mexe em nada).
     */
    protected function releaseSeatOfRefundedFirstYear(SubscriptionPayment $payment, Organization $organization, User $operator): void
    {
        if ($payment->commercial_condition !== CommercialCondition::Founder) {
            return;
        }

        $stillPaid = SubscriptionPayment::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('commercial_condition', CommercialCondition::Founder)
            ->where('status', PaymentStatus::Paid)
            ->exists();

        if (! $stillPaid) {
            app(FounderSeats::class)->release($organization, __('Primeiro ano reembolsado.'), $operator);
        }
    }

    /**
     * The record was wrong. Available from any non-terminal status, because a
     * mistyped `pending` is as wrong as a mistyped `paid`.
     *
     * @throws PaymentCorrectionException
     */
    public function void(SubscriptionPayment $payment, Organization $organization, User $operator, string $reason): SubscriptionPayment
    {
        return $this->transition($payment, $organization, $operator, PaymentStatus::Cancelled, $reason, 'commercial.payment_voided', 'Pagamento anulado');
    }

    /**
     * O pedido foi um teste interno da equipa, e não uma compra.
     *
     * SÓ UM PEDIDO DE TRANSFERÊNCIA PENDENTE, sem data de pagamento e sem
     * subscrição: um pedido que nunca recebeu dinheiro nem deu acesso a nada. Um
     * pagamento recebido não é um teste — devolve-se (reembolso) ou anula-se,
     * com o dinheiro à vista no trilho.
     *
     * NADA SE APAGA. A linha fica com o valor, a referência e as datas
     * originais; muda só o estado, com motivo, autor (ou nenhum, se vier de um
     * comando no servidor) e instante, e o evento `commercial.payment_marked_internal_test`
     * entra no trilho ao lado do pedido original.
     *
     * O QUE O PEDIDO SEGURAVA É LIBERTADO, com a mesma indicação neutra: o lugar de Membro
     * Fundador ainda por confirmar reservado POR ESTE pedido, e a reserva de
     * voucher que ele segurava. Um ensaio não pode ficar com um dos 250 lugares
     * nem com a capacidade de um código.
     *
     * @param  string  $channel  por onde chegou a marca: `backoffice` ou `console`
     *
     * @throws PaymentCorrectionException
     */
    public function markInternalTest(SubscriptionPayment $payment, Organization $organization, ?User $operator, string $reason, string $channel = 'backoffice'): SubscriptionPayment
    {
        if ((int) $payment->organization_id !== (int) $organization->getKey()) {
            throw PaymentCorrectionException::notMarkableAsInternalTest();
        }

        // A ORGANIZAÇÃO PRIMEIRO, como no checkout (`RequestBankTransferPayment::request()`):
        // um comprador que volte ao checkout ao mesmo tempo espera aqui, em vez
        // de receber de volta (e por email) o pedido que está a ser marcado; e
        // as duas operações bloqueiam pela mesma ordem, sem deadlock.
        return DB::transaction(function () use ($payment, $organization, $operator, $reason, $channel): SubscriptionPayment {
            Organization::query()->whereKey($organization->getKey())->lockForUpdate()->first();

            return $this->transition(
                $payment,
                $organization,
                $operator,
                PaymentStatus::InternalTest,
                $reason,
                'commercial.payment_marked_internal_test',
                // Sem uso aqui: o resumo vem de `summary`, logo abaixo.
                'Pedido marcado como teste interno',
                // NEUTRO, SEM O MOTIVO. O resumo é o que o dono da conta lê na
                // Atividade e na exportação dos dados; o motivo escrito pelo
                // operador fica só em `properties.reason` e em `status_reason`,
                // que só o Backoffice mostra.
                summary: self::NEUTRAL_TEST_SUMMARY,
                guard: function (SubscriptionPayment $locked): void {
                    if (! self::markableAsInternalTest($locked)) {
                        throw PaymentCorrectionException::notMarkableAsInternalTest();
                    }
                },
                after: function (SubscriptionPayment $locked, PaymentStatus $previous) use ($organization, $operator, $channel): array {
                    // O motivo das libertações também é neutro: estes eventos
                    // aparecem na Atividade do dono da conta.
                    $why = __(self::NEUTRAL_TEST_SUMMARY);

                    $seat = FounderSeat::query()
                        ->where('organization_id', $organization->getKey())
                        ->where('subscription_payment_id', $locked->getKey())
                        ->first();
                    $seatReleased = $seat !== null && ! $seat->isConfirmed()
                        && app(FounderSeats::class)->release($organization, $why, $operator, [InternalTestAudit::CONTEXT_KEY => $locked->ulid]);

                    $redemption = VoucherRedemption::query()
                        ->where('subscription_payment_id', $locked->getKey())
                        ->first();
                    $voucherReleased = false;

                    if ($redemption !== null && ! $redemption->isConfirmed()) {
                        app(ReleaseVoucherRedemption::class)->release($redemption, $organization, $why, $operator, [InternalTestAudit::CONTEXT_KEY => $locked->ulid]);
                        $voucherReleased = true;
                    }

                    $expiresAt = $locked->transferExpiresAt();

                    return [
                        'reference' => $locked->provider_reference,
                        'expires_at' => $expiresAt?->toDateTimeString(),
                        'expired' => $locked->transferWindowExpired(),
                        'founder_seat_released' => $seatReleased,
                        'voucher_reservation_released' => $voucherReleased,
                        'channel' => $channel,
                    ];
                },
            );
        }, self::ATTEMPTS);
    }

    /**
     * Pode ser marcado como teste interno: um pedido de transferência pendente,
     * sem dinheiro registado e sem subscrição. A mesma pergunta para o ecrã (o
     * botão) e para a ação (sobre a linha bloqueada).
     *
     * «SEM DINHEIRO REGISTADO» inclui um pagamento recebido escrito à mão com a
     * mesma referência («Registar pagamento»): esse caminho deixa o pedido
     * pendente, e marcá-lo seria dizer que foi um ensaio o que foi uma compra.
     */
    public static function markableAsInternalTest(SubscriptionPayment $payment): bool
    {
        return $payment->status === PaymentStatus::Pending
            && $payment->provider === RequestBankTransferPayment::PROVIDER
            && $payment->paid_at === null
            && $payment->organization_subscription_id === null
            && ! self::hasPaymentWithSameReference($payment);
    }

    /** Um pagamento recebido da mesma organização com a referência deste pedido. */
    protected static function hasPaymentWithSameReference(SubscriptionPayment $payment): bool
    {
        if ($payment->provider_reference === null) {
            return false;
        }

        return SubscriptionPayment::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $payment->organization_id)
            ->where('provider_reference', $payment->provider_reference)
            ->whereKeyNot($payment->getKey())
            // Também um reembolsado: o dinheiro entrou, ainda que tenha voltado.
            ->whereIn('status', [PaymentStatus::Paid, PaymentStatus::Refunded])
            ->exists();
    }

    /**
     * @param  (\Closure(SubscriptionPayment): void)|null  $guard  a regra própria de quem chama, sobre a linha bloqueada
     * @param  (\Closure(SubscriptionPayment, PaymentStatus): array<string, mixed>)|null  $after  efeitos na mesma transação; devolve o que acrescentar ao trilho
     *
     * @throws PaymentCorrectionException
     */
    protected function transition(
        SubscriptionPayment $payment,
        Organization $organization,
        ?User $operator,
        PaymentStatus $status,
        string $reason,
        string $event,
        string $summaryVerb,
        ?string $summary = null,
        ?\Closure $guard = null,
        ?\Closure $after = null,
    ): SubscriptionPayment {
        $reason = trim($reason);

        if ($reason === '') {
            throw PaymentCorrectionException::reasonRequired();
        }

        return DB::transaction(function () use ($payment, $organization, $operator, $status, $reason, $event, $summaryVerb, $summary, $guard, $after): SubscriptionPayment {
            // Re-read under lock. Two operators pressing "reembolsar" on the
            // same payment must not both succeed and both write an audit line
            // claiming they were the one who did it.
            $locked = SubscriptionPayment::query()
                ->withoutGlobalScope('organization')
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status->isTerminal()) {
                throw PaymentCorrectionException::alreadyCorrected($locked->status);
            }

            // A regra própria de quem chama, verificada sobre a linha BLOQUEADA:
            // entre a leitura do ecrã e este ponto outro operador pode ter
            // mexido no pedido.
            if ($guard !== null) {
                $guard($locked);
            }

            $previous = $locked->status;

            // Exactly the four columns the model's guard allows. Anything else
            // here would throw, which is the intended safety net rather than a
            // thing to work around.
            $locked->forceFill([
                'status' => $status,
                'status_changed_at' => Carbon::now(),
                'status_reason' => $reason,
                'status_changed_by' => $operator?->getKey(),
            ])->save();

            // Os efeitos que acompanham a transição (libertar uma reserva, por
            // exemplo), dentro da mesma transação, e o que eles acrescentam ao
            // trilho.
            $extra = $after === null ? [] : $after($locked, $previous);

            // O resumo do trilho é cortado a 255 caracteres pelo `AuditLog`; o
            // motivo segue inteiro em `properties.reason` e em `status_reason`.
            // Quem chama pode dar um resumo próprio (a marca como teste dá um
            // neutro, sem o motivo).
            $summary ??= sprintf(
                '%s: %s %s. Motivo: %s',
                $summaryVerb,
                number_format($locked->amount_cents / 100, 2, ',', ' '),
                $locked->currency,
                $reason,
            );

            $properties = [
                'payment_ulid' => $locked->ulid,
                // The figure is repeated into the trail deliberately: the
                // audit line must stay readable even to somebody who only
                // has the trail in front of them.
                'amount_cents' => $locked->amount_cents,
                'currency' => $locked->currency,
                'previous_status' => $previous->value,
                'status' => $status->value,
                'reason' => $reason,
            ] + $extra;

            // Sem operador (um comando corrido no servidor), o evento fica sem
            // autor pessoal em vez de herdar uma sessão qualquer.
            $this->currentOrganization->runFor($organization, fn () => $operator === null
                ? $this->audit->recordWithoutCauser($event, $organization, $summary, $properties)
                : $this->audit->record($event, $organization, $operator, summary: $summary, properties: $properties));

            return $locked;
        });
    }
}
