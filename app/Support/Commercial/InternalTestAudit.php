<?php

namespace App\Support\Commercial;

use App\Actions\Commercial\CorrectSubscriptionPayment;
use App\Models\AuditEvent;

/**
 * Os eventos do trilho que uma marca de «teste interno» produz, e o que o
 * utilizador pode saber deles.
 *
 * QUEM MARCOU É DA PLATAFORMA. A marca de um pedido como teste interno, e as
 * libertações de reserva que ela origina (lugar de Membro Fundador, voucher),
 * são atos da plataforma sobre a conta. Fora do Backoffice — a Atividade, a
 * auditoria da organização, a exportação dos dados — o autor aparece só como
 * «Lapispro»: nunca o nome, o email nem o id do administrador. O autor real
 * continua gravado em `causer_id` e visível no Backoffice.
 *
 * Os restantes atos da plataforma (registar ou reembolsar um pagamento, marcar
 * a condição comercial, mudar o plano…) decidem-se em
 * `App\Support\Audit\PlatformAuthorship`, que também passa por esta regra.
 */
final class InternalTestAudit
{
    /** O nome do autor que o utilizador vê nestes eventos. */
    public const PLATFORM_AUTHOR = 'Lapispro';

    /** A chave com que a marca identifica, nas libertações, o pedido que as originou. */
    public const CONTEXT_KEY = 'internal_test_payment_ulid';

    public const MARKED_EVENT = 'commercial.payment_marked_internal_test';

    /** @var list<string> */
    public const RELEASE_EVENTS = [
        'commercial.founder_seat_released',
        'commercial.voucher_reservation_released',
    ];

    /**
     * O evento é a marca de um teste interno, ou uma libertação originada por
     * ela. As libertações reconhecem-se pela chave de contexto e, nas gravadas
     * antes dela existir, pelo motivo neutro que só a marca escreve.
     */
    public static function hidesOperator(AuditEvent $event): bool
    {
        if ($event->event === self::MARKED_EVENT) {
            return true;
        }

        if (! in_array($event->event, self::RELEASE_EVENTS, true)) {
            return false;
        }

        $properties = $event->properties ?? [];

        return isset($properties[self::CONTEXT_KEY])
            || ($properties['reason'] ?? null) === CorrectSubscriptionPayment::NEUTRAL_TEST_SUMMARY;
    }
}
