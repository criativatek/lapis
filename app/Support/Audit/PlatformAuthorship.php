<?php

namespace App\Support\Audit;

use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\User;
use App\Support\Commercial\InternalTestAudit;
use App\Support\Tenancy\CurrentOrganization;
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
        // Apagamentos assistidos: só se executam no servidor, por um operador.
        'privacy.student_erased',
        'privacy.student_unit_deleted',
        'privacy.exports_purged',
    ];

    /**
     * A marca gravada em `properties` nos eventos partilhados: foi, ou não, um
     * ato da plataforma. Fica decidido no momento da gravação; mudar depois o
     * estatuto ou a pertença de alguém não muda o que se mostra.
     */
    public const MARK = 'platform_actor';

    /**
     * Famílias de eventos que tanto o cliente como a plataforma podem executar
     * (anular um pedido, libertar um lugar ou uma reserva…): decide o autor.
     *
     * @var list<string>
     */
    private const SHARED_PREFIXES = ['commercial.', 'capability.', 'privacy.'];

    /** O início e o fim de um acesso técnico: são do técnico, não da organização. */
    private const SUPPORT_ACCESS_PREFIX = 'admin.impersonation_';

    public static function isSupportAccess(AuditEvent $event): bool
    {
        return str_starts_with($event->event, self::SUPPORT_ACCESS_PREFIX);
    }

    public static function isShared(string $event): bool
    {
        return Str::startsWith($event, self::SHARED_PREFIXES);
    }

    /**
     * O valor da marca, no momento da gravação: no Backoffice é sempre um ato da
     * plataforma; fora dele, é-o quando quem age administra a plataforma e não
     * pertence à organização.
     */
    public static function actsForPlatform(?User $causer): bool
    {
        if ($causer === null || ! $causer->isPlatformAdmin()) {
            return false;
        }

        if (request()->routeIs('admin.*')) {
            return true;
        }

        $tenant = app(CurrentOrganization::class);

        return ! $tenant->isResolved()
            || ! in_array((int) $causer->getKey(), self::memberIds($tenant->get()), true);
    }

    /**
     * Limpezas automáticas, sem autor. Nas linhas antigas ficou gravado quem por
     * acaso tinha sessão aberta — podia ser alguém de outra organização.
     */
    public static function isAutomaticCleanup(AuditEvent $event): bool
    {
        return $event->event === 'commercial.voucher_reservation_expired'
            || ($event->event === 'commercial.founder_seat_released'
                && ($event->properties['reason'] ?? null) === 'reservation_expired');
    }

    /**
     * O resumo como o utilizador o lê: as linhas antigas do acesso técnico dizem
     * «Impersonação», que não é uma palavra do utilizador.
     */
    public static function visibleSummary(AuditEvent $event): ?string
    {
        if ($event->summary === null || ! self::isSupportAccess($event)) {
            return $event->summary;
        }

        return strtr($event->summary, [
            // A conta já não existia: sem repetir «conta». `strtr` escolhe a chave mais longa.
            'Impersonação terminada de conta removida' => 'Acesso técnico terminado à conta removida',
            'Impersonação iniciada de' => 'Acesso técnico iniciado à conta',
            'Impersonação terminada de' => 'Acesso técnico terminado à conta',
        ]);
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

        if (! self::isShared($event->event)) {
            return false;
        }

        if (is_bool($mark = $event->properties[self::MARK] ?? null)) {
            return $mark;
        }

        // Só nas linhas anteriores à marca: é da plataforma quem a administra e
        // não pertence à organização.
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
