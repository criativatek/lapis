<?php

namespace App\Support\InternalDemo;

use App\Models\Organization;
use App\Models\User;
use App\Services\Ai\Gateway\AiAsk;
use App\Services\Audit\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Inertia;
use WeakMap;

/**
 * A SESSÃO DE DEMONSTRAÇÃO: um administrador da plataforma entra na conta de demonstração interna e
 * usa o LÁPISPRO como um professor, IA incluída, só com dados fictícios
 * (docs/conta-demonstracao-interna.md).
 *
 * NÃO É UM ACESSO TÉCNICO. Não há `impersonator_id` na sessão, e as restrições do acesso técnico
 * ficam exatamente como estão para todas as contas (incluindo esta, se for aberta por acesso
 * técnico). É um tipo de sessão próprio, marcado por `demo_session_by`.
 *
 * - **Só** para administradores da plataforma, **só** para a organização marcada e só se as
 *   invariantes (`InternalDemoInvariants`) se verificam.
 * - Tem duração limitada (`lapis.internal_demo.session_minutes`).
 * - É auditada à entrada, à saída (com o motivo) e em cada pedido de IA, com quem, quando e que
 *   funcionalidade, nunca com conteúdo.
 * - Fecha sozinha em cada pedido em que alguma condição falhe (`EnforceInternalDemoSession`).
 * - Nunca chega a outra conta: a conta de demonstração só pertence à sua organização.
 */
final class InternalDemoSession
{
    public const BY = 'demo_session_by';

    public const ID = 'demo_session_id';

    public const ORGANIZATION = 'demo_session_organization_id';

    public const EXPIRES_AT = 'demo_session_expires_at';

    /** @var WeakMap<AiAsk, true>|null os pedidos de IA já auditados (um evento por pedido) */
    private ?WeakMap $audited = null;

    public function __construct(
        private readonly AuditLog $audit,
        private readonly InternalDemoInvariants $invariants,
    ) {}

    /** Entre 5 e 240 minutos, e nunca mais do que a própria sessão do Laravel dura. */
    public static function minutes(): int
    {
        $lifetime = max(5, (int) config('session.lifetime', 120));

        return max(5, min(240, $lifetime, (int) config('lapis.internal_demo.session_minutes', 60)));
    }

    public static function isActive(?Session $session = null): bool
    {
        return $session !== null ? $session->has(self::BY) : session()->has(self::BY);
    }

    /**
     * Porque é que este administrador não pode abrir a sessão nesta organização, ou null.
     */
    public function refusal(User $admin, Organization $organization, Session $session): ?string
    {
        return match (true) {
            ! $admin->isPlatformAdmin() || ! $admin->isActive() => 'Só um administrador da plataforma abre a sessão de demonstração.',
            $session->has('impersonator_id') || self::isActive($session) => 'Termine primeiro o acesso em curso.',
            ! $organization->isInternalDemo() => 'Esta conta não é a conta de demonstração interna.',
            ! $this->invariants->hold($organization) => 'A conta de demonstração não está conforme: corra «lapis:demo-account:verify».',
            default => null,
        };
    }

    /**
     * Abre a sessão: audita primeiro (sem rasto não há sessão), depois troca de conta.
     */
    public function start(User $admin, Organization $organization, Session $session): User
    {
        /** @var User $owner */
        $owner = $organization->owner()->firstOrFail();
        $id = (string) Str::ulid();
        $expiresAt = CarbonImmutable::now()->addMinutes(self::minutes());

        $this->audit->recordPlatform('admin.demo_session_started', $admin, 'Sessão de demonstração iniciada (dados fictícios).', [
            'organization_id' => (int) $organization->getKey(),
            'user_id' => (int) $owner->getKey(),
            'demo_session_id' => $id,
            'expires_at' => $expiresAt->toIso8601String(),
        ]);

        // Uma sessão nova: nada da sessão do administrador passa para a conta de demonstração, nem
        // o histórico cifrado do Inertia (que «Atrás» voltaria a mostrar), nem o «lembrar-me» dele
        // (que, caducada a sessão, voltaria a autenticá-lo sem palavra-passe).
        Auth::guard('web')->logoutCurrentDevice();
        $session->invalidate();
        $session->regenerateToken();
        Inertia::clearHistory();
        $session->put([
            self::BY => (int) $admin->getKey(),
            self::ID => $id,
            self::ORGANIZATION => (int) $organization->getKey(),
            self::EXPIRES_AT => $expiresAt->getTimestamp(),
            'organization_id' => (int) $organization->getKey(),
        ]);

        Auth::login($owner);
        $session->regenerate();

        return $owner;
    }

    /**
     * Porque é que a sessão em curso tem de fechar, ou null se pode continuar. Lido em cada pedido.
     */
    public function violation(Session $session, ?User $user): ?string
    {
        $organization = Organization::query()->whereKey((int) $session->get(self::ORGANIZATION))->first();
        $admin = User::query()->whereKey((int) $session->get(self::BY))->first();

        return match (true) {
            Cache::has(self::endedKey((string) $session->get(self::ID))) => 'terminada',
            (int) $session->get(self::EXPIRES_AT) <= CarbonImmutable::now()->getTimestamp() => 'expirada',
            $session->has('impersonator_id') => 'acesso_tecnico',
            ! $admin instanceof User || ! $admin->isPlatformAdmin() || ! $admin->isActive() => 'administrador',
            ! $organization instanceof Organization || ! $organization->isInternalDemo() => 'organizacao',
            ! $user instanceof User || (int) $organization->owner_id !== (int) $user->getKey() => 'conta',
            ! $this->invariants->hold($organization) => 'invariantes',
            default => null,
        };
    }

    public function organizationUlid(Session $session): string
    {
        return (string) Organization::query()->whereKey((int) $session->get(self::ORGANIZATION))->value('ulid');
    }

    private static function endedKey(string $id): string
    {
        return 'internal-demo-session-ended:'.$id;
    }

    /**
     * Fecha a sessão. Só com `$restoreAdministrator` («Sair da demonstração», pedido por quem a
     * abriu) se volta ao administrador; em qualquer outro fim ninguém fica autenticado. Devolve o
     * administrador reposto, ou null.
     */
    public function end(Session $session, string $reason, bool $restoreAdministrator = false): ?User
    {
        $adminId = (int) $session->get(self::BY);
        $admin = User::query()->whereKey($adminId)->first();
        $properties = [
            'organization_id' => (int) $session->get(self::ORGANIZATION),
            'demo_session_id' => (string) $session->get(self::ID),
            'reason' => $reason,
        ];

        $this->audit->recordPlatform('admin.demo_session_ended', $admin, 'Sessão de demonstração terminada ('.$reason.').', $properties);

        // Um pedido em paralelo que volte a gravar a sessão antiga encontra-a terminada.
        Cache::put(self::endedKey($properties['demo_session_id']), true, now()->addDay());

        Auth::logout();
        $session->invalidate();
        $session->regenerateToken();
        Inertia::clearHistory();

        if (! $restoreAdministrator || ! $admin instanceof User || ! $admin->isPlatformAdmin() || ! $admin->isActive()) {
            return null;
        }

        Auth::login($admin);
        $session->regenerate();

        return $admin;
    }

    /**
     * Cada pedido de IA feito numa sessão de demonstração fica no rasto, uma vez por pedido, sem
     * conteúdo. Se o rasto não se escrever, o pedido não segue (a exceção sobe).
     */
    public function recordAiRequest(AiAsk $ask, ?Organization $organization, ?User $user): void
    {
        $capability = $ask->capability();

        if (! self::isActive() || $capability === null) {
            return;
        }

        $this->audited ??= new WeakMap;

        if (isset($this->audited[$ask])) {
            return;
        }

        $admin = User::query()->whereKey((int) session()->get(self::BY))->first();

        $this->audit->recordPlatform('admin.demo_session_ai_request', $admin, 'Pedido de IA na sessão de demonstração.', [
            'organization_id' => $organization === null ? null : (int) $organization->getKey(),
            'user_id' => $user === null ? null : (int) $user->getKey(),
            'demo_session_id' => (string) session()->get(self::ID),
            'use_case' => $ask->useCase->value,
            'capability' => $capability->value,
        ]);

        $this->audited[$ask] = true;
    }

    /** @return array{expires_at: string, expires_at_epoch: int, minutes_left: int}|null para a faixa */
    public static function banner(): ?array
    {
        if (! self::isActive()) {
            return null;
        }

        $expires = CarbonImmutable::createFromTimestamp((int) session()->get(self::EXPIRES_AT))->setTimezone((string) config('app.timezone'));

        return [
            'expires_at' => $expires->format('H:i'),
            'expires_at_epoch' => $expires->getTimestamp(),
            'minutes_left' => max(0, (int) ceil((($expires->getTimestamp() - CarbonImmutable::now()->getTimestamp()) / 60))),
        ];
    }

    /** O identificador da sessão de demonstração em curso, para o rasto das ações feitas nela. */
    public static function currentId(): ?string
    {
        return self::isActive() ? (string) session()->get(self::ID) : null;
    }
}
