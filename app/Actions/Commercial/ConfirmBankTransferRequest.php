<?php

namespace App\Actions\Commercial;

use App\Models\CommercialCondition;
use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Models\PaymentStatus;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Models\VoucherRedemption;
use App\Services\Audit\AuditLog;
use App\Support\Commercial\CheckoutUnavailable;
use App\Support\Commercial\FounderSeats;
use App\Support\Commercial\FounderStanding;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * O dinheiro chegou: fecha o pedido e regista o pagamento verdadeiro.
 *
 * DUAS LINHAS, NÃO UMA ALTERADA. Um `SubscriptionPayment` é imutável excepto no
 * estado — `paid_at` não se escreve depois da criação, e uma linha `paid` sem
 * essa data violaria a restrição da base de dados. Por isso o pedido pendente
 * é **anulado com razão** e o pagamento recebido é **registado de novo**, que é
 * exactamente o mecanismo que o `CorrectSubscriptionPayment` documenta para
 * qualquer correcção: duas linhas e um rasto, em vez de uma linha que mudou de
 * sentido a meio.
 *
 * O VALOR É O QUE ENTROU, não o que foi pedido. Quem confirma vê o extrato: se
 * o cliente transferiu 44,90 € quando o pedido dizia 29,90 €, regista-se 44,90 €.
 * O pedido era uma intenção; só isto é receita.
 *
 * NÃO MUDA O PLANO, e é deliberado — a regra é do upstream e está certa:
 * aprovisionar e cobrar são factos independentes, e juntá-los aqui seria o
 * princípio de «conta Pro» passar a implicar «pagou». Quem confirma activa o
 * plano a seguir, no ecrã da conta, com esse acto registado em separado.
 */
class ConfirmBankTransferRequest
{
    public function __construct(
        protected RecordSubscriptionPayment $records,
        protected CorrectSubscriptionPayment $corrections,
        protected FounderSeats $seats,
        protected RedeemVoucher $redemptions,
        protected FounderStanding $standing,
        protected AuditLog $audit,
        protected CurrentOrganization $currentOrganization,
    ) {}

    /**
     * UM PEDIDO EXPIRADO AINDA SE CONFIRMA. O prazo diz até quando os dados
     * valem para quem vai transferir; não apaga o dinheiro que chegue depois.
     * Mas quem confirma tem de o fazer de olhos abertos: sem
     * `$acknowledgeExpired`, um pedido cujo prazo já passou é recusado com a
     * data à vista, e com ele a confirmação fica registada à parte no trilho
     * (`commercial.expired_request_confirmed`) e no próprio pagamento.
     *
     * @throws CheckoutUnavailable
     */
    public function confirm(
        SubscriptionPayment $request,
        Organization $organization,
        User $operator,
        int $amountCents,
        Carbon $paidAt,
        bool $acknowledgeExpired = false,
    ): SubscriptionPayment {
        // Um teste interno nunca se confirma: não houve compra, e confirmar
        // seria inventar receita. Dito pelo nome, e não como mais um estado.
        if ($request->status === PaymentStatus::InternalTest) {
            throw new CheckoutUnavailable(__('Este pedido está marcado como teste interno e não pode ser confirmado como pago.'));
        }

        if ($request->status !== PaymentStatus::Pending) {
            throw new CheckoutUnavailable(__('Só um pedido pendente pode ser confirmado. Este está :status.', [
                'status' => mb_strtolower($request->status->label()),
            ]));
        }

        if ($request->provider !== RequestBankTransferPayment::PROVIDER) {
            throw new CheckoutUnavailable(__('Este registo não é um pedido de transferência bancária.'));
        }

        $expiresAt = $request->transferExpiresAt();
        $expired = $request->transferWindowExpired();

        if ($expired && ! $acknowledgeExpired) {
            throw new CheckoutUnavailable(__(
                'Este pedido expirou a :date. Se a transferência entrou mesmo, assinale que confirma o pagamento de um pedido cujo prazo já passou e volte a registar.',
                ['date' => $expiresAt?->format('d/m/Y')],
            ));
        }

        return DB::transaction(function () use ($request, $organization, $operator, $amountCents, $paidAt, $expiresAt, $expired): SubscriptionPayment {
            $referencia = (string) $request->provider_reference;

            $this->corrections->void($request, $organization, $operator, __(
                'Substituído pelo pagamento recebido (referência :reference).',
                ['reference' => $referencia],
            ));

            // O LUGAR DEIXA DE PODER EXPIRAR. Foi reservado quando o comprador
            // concluiu o checkout e aguentou-se durante a janela de
            // transferência; o dinheiro que acabou de entrar é o que o torna
            // definitivo. Não faz nada quando esta organização não tem lugar,
            // que é o caso de toda a gente depois dos 250.
            $renewal = ($request->metadata[FounderStanding::RENEWAL_FLAG] ?? false) === true;
            $founderAdhesion = $request->commercial_condition === CommercialCondition::Founder && ! $renewal;

            if ($founderAdhesion) {
                $paidInTime = $expiresAt === null || $paidAt->lessThanOrEqualTo($expiresAt->copy()->endOfDay());

                // Recusar aqui desfaz também a anulação do pedido.
                if ($this->seats->claimForConfirmation($organization, $paidInTime, $operator) === null) {
                    throw new CheckoutUnavailable(__(
                        'Este pedido de Membro Fundador já não tem lugar disponível. Não o confirme: anule-o e combine com o cliente o preço em vigor ou a devolução.',
                    ));
                }

                $this->seats->confirm($organization, $operator, $paidAt);
            }

            // Uma renovação começa onde o período pago acaba, e não no dia da
            // confirmação: quem renova antes do fim não perde dias.
            $periodStartsAt = $paidAt;
            $coveredUntil = $this->coveredUntil($organization);

            if ($coveredUntil !== null && $coveredUntil->greaterThan($paidAt)) {
                $periodStartsAt = Carbon::instance($coveredUntil);
            }

            $paid = $this->records->record(
                organization: $organization,
                operator: $operator,
                amountCents: $amountCents,
                status: PaymentStatus::Paid,
                paidAt: $paidAt,
                currency: $request->currency,
                method: PaymentMethod::BankTransfer,
                providerReference: $referencia,
                // A condição que foi MOSTRADA ao cliente segue como proposta; o
                // `record()` copia-a, e quem confirma pode corrigi-la depois no
                // ecrã da condição comercial se não for essa.
                commercialCondition: $request->commercial_condition,
                periodStartsAt: $periodStartsAt,
                periodEndsAt: $periodStartsAt->copy()->addYear(),
                metadata: ['confirmed_request_ulid' => $request->ulid]
                    + ($expired ? ['confirmed_after_expiry' => true, 'request_expired_at' => $expiresAt?->toDateTimeString()] : [])
                    + ($renewal ? [FounderStanding::RENEWAL_FLAG => true] : [])
                    + ($founderAdhesion ? [FounderStanding::JOINED_AT_FLAG => $request->created_at?->toDateTimeString()] : []),
            );

            // A RESERVA DO VOUCHER TORNA-SE DEFINITIVA pelo mesmo motivo que o
            // lugar: o dinheiro entrou. Idempotente, e uma reserva já caducada
            // ainda se confirma — «chegou tarde» é decisão da janela do pedido,
            // que o operador acabou de tomar ao aceitar a transferência. O fio
            // do resgate passa do pedido anulado para o pagamento verdadeiro,
            // que é a linha de onde a receita se calcula.
            if ($request->commercial_condition === CommercialCondition::Voucher) {
                $redemption = VoucherRedemption::query()
                    ->where('subscription_payment_id', $request->getKey())
                    ->first();

                if ($redemption !== null) {
                    $this->redemptions->confirm($redemption, $operator, $paid);
                }
            }

            // O PAGAMENTO TARDIO FICA DITO NO TRILHO, à parte do registo do
            // dinheiro: quem, quando, sobre que pedido e com que prazo. É o que
            // permite, um ano depois, distinguir «confirmado a tempo» de
            // «aceite depois de o pedido ter caducado».
            if ($expired) {
                $this->currentOrganization->runFor($organization, fn () => $this->audit->record(
                    'commercial.expired_request_confirmed',
                    $organization,
                    $operator,
                    summary: sprintf(
                        'Pagamento confirmado depois do prazo do pedido: referência %s, expirado a %s, dinheiro entrado a %s.',
                        $request->provider_reference,
                        $expiresAt?->format('d/m/Y') ?? '-',
                        $paidAt->format('d/m/Y'),
                    ),
                    properties: [
                        'request_ulid' => $request->ulid,
                        'payment_ulid' => $paid->ulid,
                        'reference' => $request->provider_reference,
                        'expires_at' => $expiresAt?->toDateTimeString(),
                        'paid_at' => $paidAt->toDateTimeString(),
                        // O dinheiro entrou depois do prazo (pelo dia civil), ou só a
                        // confirmação é que chega tarde.
                        'paid_after_expiry' => $expiresAt !== null && $paidAt->copy()->startOfDay()->greaterThan($expiresAt->copy()->startOfDay()),
                        'amount_cents' => $paid->amount_cents,
                    ],
                ));
            }

            return $paid;
        }, CorrectSubscriptionPayment::ATTEMPTS);
    }

    /** Até quando vai o que já foi pago: quem renova antes do fim não perde dias. */
    private function coveredUntil(Organization $organization): ?CarbonInterface
    {
        return $this->standing->for($organization)->coveredUntil
            ?? $this->standing->paidCoverage($organization);
    }
}
