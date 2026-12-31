<?php

namespace App\Console\Commands;

use App\Actions\Commercial\CorrectSubscriptionPayment;
use App\Models\FounderSeat;
use App\Models\Organization;
use App\Models\PaymentStatus;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Models\VoucherRedemption;
use App\Support\Commercial\PaymentCorrectionException;
use Illuminate\Console\Command;

/**
 * A mesma marca do Backoffice («Marcar como teste interno»), a partir do servidor.
 *
 * PARA OS GUIÕES DE OPERAÇÃO, e por isso estreito: um pedido, identificado pela
 * referência que o comprador recebeu, um motivo obrigatório, e sem `--apply` só
 * diz o que faria. Corre a ação do domínio (`CorrectSubscriptionPayment::markInternalTest()`),
 * com as mesmas regras e o mesmo evento de auditoria — não há um segundo
 * caminho para o mesmo efeito.
 *
 * O AUTOR. Sem `--operator-id`, o evento fica sem autor pessoal (o trilho diz
 * `channel=console`); com ele, fica em nome dessa pessoa, que tem de ser
 * administrador da plataforma.
 *
 * NUNCA IMPRIME DADOS PESSOAIS. Nem o nome da conta, nem o do titular, nem o
 * email: só identificadores internos, o estado, o valor e as contagens que um
 * guião precisa de conferir antes e depois. As linhas `chave=valor` são para
 * serem lidas por um guião.
 */
class MarkPaymentRequestAsInternalTest extends Command
{
    protected $signature = 'lapis:payments-mark-internal-test
                            {--reference= : A referência do pedido (ex.: LPRO-ABC234)}
                            {--reason= : O motivo, registado no pedido e no trilho (obrigatório)}
                            {--operator-id= : O id do administrador em nome de quem fica a marca (opcional)}
                            {--apply : Marca. Sem esta opção, só diz o que faria.}';

    protected $description = 'Marca um pedido de transferência pendente como teste interno (fora dos indicadores e dos alertas), com auditoria';

    public function handle(CorrectSubscriptionPayment $corrections): int
    {
        $reference = trim((string) $this->option('reference'));
        $reason = trim((string) $this->option('reason'));
        $apply = (bool) $this->option('apply');

        if (preg_match('/^[A-Z0-9]{2,10}-[A-Z0-9]{6}$/', $reference) !== 1) {
            $this->error('resultado=erro motivo=referencia_invalida (use --reference=PREFIXO-XXXXXX)');

            return self::INVALID;
        }

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 255) {
            $this->error('resultado=erro motivo=motivo_obrigatorio (--reason com 3 a 255 caracteres)');

            return self::INVALID;
        }

        $operator = null;

        if ($this->option('operator-id') !== null) {
            $operator = User::query()->whereKey((int) $this->option('operator-id'))->first();

            if ($operator === null || ! $operator->isPlatformAdmin()) {
                $this->error('resultado=erro motivo=operador_invalido (o --operator-id tem de ser um administrador da plataforma)');

                return self::INVALID;
            }
        }

        $matches = SubscriptionPayment::query()
            ->withoutGlobalScope('organization')
            ->where('provider_reference', $reference)
            ->get();

        if ($matches->count() !== 1) {
            $this->error('resultado=erro motivo=referencia_'.($matches->isEmpty() ? 'inexistente' : 'repetida').' encontrados='.$matches->count());

            return self::FAILURE;
        }

        /** @var SubscriptionPayment $payment */
        $payment = $matches->first();
        $this->describe($payment, 'antes');

        if (! CorrectSubscriptionPayment::markableAsInternalTest($payment)) {
            $this->error('resultado=recusado motivo=nao_marcavel (só um pedido de transferência pendente, sem pagamento e sem subscrição)');

            return self::FAILURE;
        }

        if (! $apply) {
            $this->line('resultado=simulacao (nada foi escrito; use --apply para marcar)');

            return self::SUCCESS;
        }

        $organization = Organization::withoutGlobalScopes()->findOrFail($payment->organization_id);

        try {
            $marked = $corrections->markInternalTest($payment, $organization, $operator, $reason, 'console');
        } catch (PaymentCorrectionException $exception) {
            $this->error('resultado=recusado motivo=acao ('.$exception->getMessage().')');

            return self::FAILURE;
        }

        $this->describe($marked->fresh() ?? $marked, 'depois');
        $this->line('resultado=marcado estado='.PaymentStatus::InternalTest->value);

        return self::SUCCESS;
    }

    /** Uma linha `chave=valor` com o estado do pedido — sem nomes nem emails. */
    protected function describe(SubscriptionPayment $payment, string $moment): void
    {
        $this->line(implode(' ', [
            "{$moment}:",
            'id='.$payment->getKey(),
            'ulid='.$payment->ulid,
            'organizacao_id='.$payment->organization_id,
            'estado='.$payment->status->value,
            'fornecedor='.($payment->provider ?? '-'),
            'valor_centimos='.$payment->amount_cents,
            'moeda='.$payment->currency,
            'pago_em='.($payment->paid_at?->toDateTimeString() ?? '-'),
            'subscricao='.($payment->organization_subscription_id ?? '-'),
            'expira_em='.str_replace(' ', 'T', $payment->transferExpiresAt()?->toDateTimeString() ?? '-'),
            'expirado='.(int) $payment->transferWindowExpired(),
            'lugar_fundador='.FounderSeat::query()->where('subscription_payment_id', $payment->getKey())->count(),
            'reserva_voucher='.VoucherRedemption::query()->where('subscription_payment_id', $payment->getKey())->count(),
            'pagamentos_que_o_confirmam='.SubscriptionPayment::query()
                ->withoutGlobalScope('organization')
                ->where('organization_id', $payment->organization_id)
                ->where('metadata->confirmed_request_ulid', $payment->ulid)
                ->count(),
        ]));
    }
}
