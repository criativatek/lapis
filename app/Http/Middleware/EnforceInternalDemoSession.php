<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\InternalDemo\InternalDemoSession;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * A sessão de demonstração, conferida em CADA pedido (`InternalDemoSession`).
 *
 * - Se alguma condição falhar — expirou, já foi terminada, o administrador deixou de o ser, a
 *   conta deixou de cumprir as invariantes, apareceu um acesso técnico, a conta autenticada não é
 *   a da demonstração —, a sessão fecha aqui, com o motivo no rasto, e **ninguém fica autenticado**.
 * - «Terminar sessão» numa sessão de demonstração termina mesmo: não devolve o Backoffice.
 * - Só «Sair da demonstração» (`demo-session.stop`) volta ao administrador que a abriu.
 * - É recusado o que o acesso técnico também recusa na conta de um professor
 *   (`EnforceSupportSessionAccountBoundaries::refuses()`), menos a exportação e o restauro
 *   (aqui só há dados fictícios, e é para os experimentar), e ainda o que aceitaria condições ou
 *   ativaria áreas em nome da conta, compraria, resgataria códigos, falaria com a equipa de
 *   suporte, ligaria uma conta pessoal de IA ou chegaria ao Backoffice. A classificação é
 *   verificada em `InternalDemoSessionTest`.
 *
 * Fora de uma sessão de demonstração não faz nada.
 */
class EnforceInternalDemoSession
{
    /** O que o acesso técnico recusa e aqui se permite: experimentar a exportação e o restauro. */
    public const ALLOWED_DESPITE_SUPPORT_RULES = [
        'data-exports.store',
        'data-exports.download',
        'settings.legal-acceptances.index',
        'settings.legal-acceptances.show',
    ];

    /** @var list<string> */
    public const ALLOWED_PREFIXES_DESPITE_SUPPORT_RULES = [
        'data-imports.',
    ];

    /** @var list<string> */
    public const REFUSED_ROUTE_NAMES = [
        'organization.closure.request',
        'impersonate.stop',
        // Condições e áreas: ninguém aceita nem ativa em nome da conta de demonstração.
        'legal-acceptance.store',
        'legal-acceptance.defer',
        'higher-education.activation.store',
        'higher-education.conditions.accept',
        'experimental-areas.activate',
        'experimental-areas.request',
        'experimental-areas.start',
        // Comercial: não compra, não resgata códigos, não inicia períodos experimentais.
        'settings.checkout.create',
        'settings.checkout.store',
        'settings.plan.activate-trial',
        'settings.plan.redeem-voucher',
        'settings.plan.redeem-capability-voucher',
        'settings.plan.redeem-code',
        // Não chega à equipa de suporte.
        'support.store',
        'support.reply',
        'issues.store',
    ];

    /** @var list<string> */
    public const REFUSED_ROUTE_PREFIXES = [
        'settings.ai.openrouter.',
        'admin.',
    ];

    public function __construct(private readonly InternalDemoSession $demoSession) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! InternalDemoSession::isActive($request->session())) {
            return $next($request);
        }

        $session = $request->session();
        $user = $request->user();
        $routeName = (string) $request->route()?->getName();

        $reason = $this->demoSession->violation($session, $user instanceof User ? $user : null);

        if ($reason === null && $routeName === 'demo-session.stop') {
            $organizationUlid = $this->demoSession->organizationUlid($session);
            $admin = $this->demoSession->end($session, 'saida', restoreAdministrator: true);

            return $admin === null ? $this->away($request, '/') : $this->away($request, '/admin/accounts/'.$organizationUlid);
        }

        if ($reason === null && $routeName === 'logout') {
            $this->demoSession->end($session, 'terminar_sessao', restoreAdministrator: false);

            return $this->away($request, '/');
        }

        if ($reason !== null) {
            $this->demoSession->end($session, $reason, restoreAdministrator: false);

            return $this->away($request, '/login', __('A sessão de demonstração terminou: :reason.', ['reason' => self::label($reason)]));
        }

        if (self::refuses($routeName)) {
            abort(403, __('Na sessão de demonstração não se fazem compras, não se aceitam condições, não se contacta o suporte e não se alteram a identidade, as credenciais nem o encerramento da conta.'));
        }

        return $next($request);
    }

    /** Se a rota é recusada numa sessão de demonstração. */
    public static function refuses(string $routeName): bool
    {
        if (in_array($routeName, self::REFUSED_ROUTE_NAMES, true)) {
            return true;
        }

        foreach (self::REFUSED_ROUTE_PREFIXES as $prefix) {
            if (str_starts_with($routeName, $prefix)) {
                return true;
            }
        }

        if (in_array($routeName, self::ALLOWED_DESPITE_SUPPORT_RULES, true)) {
            return false;
        }

        foreach (self::ALLOWED_PREFIXES_DESPITE_SUPPORT_RULES as $prefix) {
            if (str_starts_with($routeName, $prefix)) {
                return false;
            }
        }

        return EnforceSupportSessionAccountBoundaries::refuses($routeName);
    }

    /**
     * Sai da sessão sem repetir o pedido: 303 (um PUT ou DELETE não é repetido contra o destino), e
     * 401 para quem espera JSON.
     */
    protected function away(Request $request, string $to, ?string $message = null): Response
    {
        if ($request->expectsJson() && $request->header('X-Inertia') === null) {
            return response()->json(['message' => $message ?? __('A sessão de demonstração terminou.')], 401);
        }

        if ($message !== null) {
            $request->session()->flash('status', $message);
        }

        return $request->header('X-Inertia') !== null ? Inertia::location($to) : redirect($to, 303);
    }

    protected static function label(string $reason): string
    {
        return match ($reason) {
            'expirada' => 'o tempo acabou',
            'invariantes' => 'a conta de demonstração deixou de estar conforme',
            'terminada' => 'já tinha sido terminada',
            default => 'as condições da sessão deixaram de se verificar',
        };
    }
}
