<?php

namespace App\Http\Middleware;

use App\Actions\Admin\EndSupportSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Numa sessão de suporte técnico, a segurança da conta do professor fica fora
 * de alcance: email, palavra-passe, autenticação de dois fatores, passkeys,
 * confirmação da palavra-passe, eliminação e encerramento da conta, e também a
 * exportação e a cópia de segurança pessoais, e a aceitação das condições de
 * utilização e o seu histórico. Recusa sempre, com ou sem
 * confirmação da palavra-passe na sessão.
 *
 * Também termina e audita a sessão de suporte quando se usa «Terminar sessão»
 * dentro dela, como «Terminar acesso».
 *
 * Fica antes da associação de modelos (ver bootstrap/app.php): a recusa não
 * depende de o registo existir.
 */
class EnforceSupportSessionAccountBoundaries
{
    /** @var list<string> */
    protected const ACCOUNT_SECURITY_ROUTE_NAMES = [
        'profile.update',
        'profile.destroy',
        'user-profile-information.update',
        'account.closure.request',
        'account.closure.cancel',
        // Envia um email ao professor.
        'verification.send',
        'user-password.update',
        'security.edit',
        'password.confirm',
        'password.confirm.store',
        // A exportação e a cópia de segurança pessoais: nem se descarregam, nem se leem, nem se criam.
        'data-exports.store',
        'data-exports.download',
        // As condições de utilização: quem as aceita (ou adia) é o titular, e o histórico das suas aceitações não se
        // consulta pela conta dele.
        'legal-acceptance.store',
        'legal-acceptance.defer',
        'settings.legal-acceptances.index',
        'settings.legal-acceptances.show',
    ];

    /** @var list<string> */
    protected const ACCOUNT_SECURITY_ROUTE_PREFIXES = [
        'two-factor.',
        'passkey.',
        'data-imports.',
    ];

    public function __construct(protected EndSupportSession $endSupportSession) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! $request->session()->has('impersonator_id')) {
            return $next($request);
        }

        $routeName = (string) $request->route()?->getName();

        if ($routeName === 'logout') {
            // Audita e deixa a marca: é o logout (`session()->invalidate()`) que a retira.
            // Se algo falhar antes disso, a sessão continua marcada e restrita.
            $this->endSupportSession->auditEnd($request->session(), $request->user(), endedBy: 'logout');

            return $next($request);
        }

        if (self::refuses($routeName)) {
            abort(403, __('Não é possível realizar esta ação durante uma sessão de suporte.'));
        }

        return $next($request);
    }

    /** Se a rota com este nome é recusada numa sessão de suporte (ver SupportSessionAccountRouteClassificationTest). */
    public static function refuses(string $routeName): bool
    {
        if (in_array($routeName, self::ACCOUNT_SECURITY_ROUTE_NAMES, true)) {
            return true;
        }

        foreach (self::ACCOUNT_SECURITY_ROUTE_PREFIXES as $prefix) {
            if (str_starts_with($routeName, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
