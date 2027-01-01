<?php

namespace App\Support\Audit;

use App\Models\AuditEvent;
use App\Models\Organization;
use App\Support\Commercial\InternalTestAudit;
use Illuminate\Support\Str;

/**
 * Quem o utilizador vê como autor de um ato da plataforma, fora do Backoffice.
 *
 * O nome, o email e o id de um administrador da plataforma não se mostram: o
 * autor é só «Lapispro» (ou «Suporte técnico Lapispro», no acesso técnico). É
 * apenas apresentação — o autor real continua gravado em `causer_id`, no trilho
 * e no Backoffice. Os utilizadores e os responsáveis da própria organização
 * continuam identificados.
 */
final class PlatformAuthorship
{
    /** O nome do autor que o utilizador vê nos atos da plataforma. */
    public const AUTHOR = InternalTestAudit::PLATFORM_AUTHOR;

    /** O nome do autor no acesso técnico (ADR-0014). */
    public const SUPPORT_AUTHOR = 'Suporte técnico Lapispro';

    /**
     * Eventos comerciais que só a equipa da plataforma executa. Reconhecem-se
     * pelo nome, seja quem for o autor.
     *
     * @var list<string>
     */
    public const OPERATOR_EVENTS = [
        'commercial.condition_set',
        'commercial.payment_recorded',
        'commercial.payment_refunded',
        'commercial.expired_request_confirmed',
        'commercial.voucher_confirmed',
    ];

    /**
     * Famílias de eventos que tanto o cliente como a plataforma podem executar
     * (anular um pedido, libertar um lugar ou uma reserva…): decide o autor.
     *
     * @var list<string>
     */
    private const SHARED_PREFIXES = ['commercial.', 'capability.'];

    /** O início e o fim de um acesso técnico: são do técnico, não da organização. */
    private const SUPPORT_ACCESS_PREFIX = 'admin.impersonation_';

    public static function isSupportAccess(AuditEvent $event): bool
    {
        return str_starts_with($event->event, self::SUPPORT_ACCESS_PREFIX);
    }

    /**
     * @param  list<int>  $memberIds  quem pertence à organização do evento (dono incluído)
     */
    public static function isPlatformAct(AuditEvent $event, array $memberIds): bool
    {
        // `admin.*` só se grava a partir do Backoffice e da consola.
        if (str_starts_with($event->event, 'admin.')
            || in_array($event->event, self::OPERATOR_EVENTS, true)
            || InternalTestAudit::hidesOperator($event)) {
            return true;
        }

        if (! Str::startsWith($event->event, self::SHARED_PREFIXES)) {
            return false;
        }

        // Nos eventos partilhados, é da plataforma quem a administra e não
        // pertence à organização. Quem pertence age como utilizador dela.
        return $event->causer !== null
            && $event->causer->isPlatformAdmin()
            && ! in_array((int) $event->causer->getKey(), $memberIds, true);
    }

    /**
     * @return list<int>
     */
    public static function memberIds(Organization $organization): array
    {
        return array_values($organization->members()->pluck('users.id')
            ->push($organization->owner_id)
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }
}
