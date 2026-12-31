<?php

namespace App\Mail;

use App\Models\CommercialCondition;
use App\Models\Organization;
use App\Models\SubscriptionPayment;
use App\Support\Commercial\CommercialOffer;
use App\Support\Commercial\FounderStanding;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * As instruções de pagamento, por email.
 *
 * O ECRÃ NÃO CHEGA. Quem transfere fá-lo no homebanking, muitas vezes noutro
 * dispositivo e horas depois — e a referência tem de ir junto, senão a
 * transferência chega sem se saber de quem é. Este email é a cópia que fica na
 * caixa de entrada quando o separador já foi fechado.
 *
 * Não leva dados de alunos. Leva o que é preciso para pagar e a referência que
 * liga o extrato ao pedido.
 */
class BankTransferInstructionsMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public SubscriptionPayment $payment,
        public string $planName,
    ) {}

    public function build(): self
    {
        // O prazo do pedido: a coluna nos pedidos novos, `metadata.expires_at` nos anteriores.
        $expira = $this->payment->transferExpiresAt();

        return $this->subject(__('Dados para pagamento — :plan', ['plan' => $this->planName]))
            ->view('emails.bank-transfer-instructions', [
                'planName' => $this->planName,
                'amount' => number_format($this->payment->amount_cents / 100, 2, ',', ' ').' '
                    .($this->payment->currency === 'EUR' ? '€' : $this->payment->currency),
                'reference' => $this->payment->provider_reference,
                'beneficiary' => config('billing.bank_transfer.beneficiary'),
                'iban' => config('billing.bank_transfer.iban'),
                'bic' => config('billing.bank_transfer.bic'),
                'expiresAt' => $expira,
                'founderTerms' => $this->founderTerms(),
            ]);
    }

    /** O que este valor de Membro Fundador abrange, ou null quando não é um pedido de fundador. */
    private function founderTerms(): ?string
    {
        if ($this->payment->commercial_condition !== CommercialCondition::Founder) {
            return null;
        }

        $discount = (int) config('billing.founder.renewal_discount_percent');
        $organization = Organization::withoutGlobalScopes()->findOrFail($this->payment->organization_id);

        if (app(FounderStanding::class)->keepsFounderPrice($organization)) {
            $price = CommercialOffer::money(app(CommercialOffer::class)->renewalCentsFor($organization));

            $date = CommercialOffer::legacyUntilLabel();
            $why = $date === null
                ? __('O seu lugar foi adquirido antes da alteração das condições')
                : __('O seu lugar foi adquirido antes de :date', ['date' => $date]);

            return ($this->payment->metadata[FounderStanding::RENEWAL_FLAG] ?? false) === true
                ? __('Renovação Membro Fundador. :why, por isso mantém este valor nas renovações consecutivas.', ['why' => $why])
                : __('Condição Membro Fundador. :why, por isso nas renovações anuais consecutivas paga :price.', ['why' => $why, 'price' => $price]);
        }

        return ($this->payment->metadata[FounderStanding::RENEWAL_FLAG] ?? false) === true
            ? __('Renovação Membro Fundador, com :discount % de desconto sobre o preço regular em vigor.', ['discount' => $discount])
            : __('Condição Membro Fundador: este valor vale para os primeiros 12 meses. Nas renovações anuais consecutivas tem :discount % de desconto sobre o preço regular em vigor.', ['discount' => $discount]);
    }
}
