<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\EnforceSupportSessionAccountBoundaries;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteRegistry;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Cada rota registada da área da conta (autenticação, palavra-passe, 2FA,
 * passkeys, perfil, segurança, encerramento) está classificada aqui: recusada
 * numa sessão de suporte, ou permitida com o motivo. Uma rota nova nesta área
 * faz falhar o teste até ser classificada.
 */
class SupportSessionAccountRouteClassificationTest extends TestCase
{
    /** Recusadas sempre numa sessão de suporte (403). */
    private const REFUSED = [
        'profile.update',
        'profile.destroy',
        'account.closure.request',
        'account.closure.cancel',
        'verification.send',
        'user-password.update',
        'security.edit',
        'password.confirm',
        'password.confirm.store',
        'two-factor.enable',
        'two-factor.confirm',
        'two-factor.disable',
        'two-factor.qr-code',
        'two-factor.secret-key',
        'two-factor.recovery-codes',
        'two-factor.regenerate-recovery-codes',
        // Só para convidados (`guest`); numa sessão de suporte nunca se chega lá, e o prefixo recusa-as.
        'two-factor.login',
        'two-factor.login.store',
        'passkey.login-options',
        'passkey.login',
        'passkey.confirm-options',
        'passkey.confirm',
        'passkey.registration-options',
        'passkey.store',
        'passkey.destroy',
        // A exportação e a cópia de segurança pessoais.
        'data-exports.store',
        'data-exports.download',
        'data-imports.create',
        'data-imports.store',
        'data-imports.edit',
        'data-imports.confirm',
        'data-imports.subject-choices',
        'data-imports.destroy',
        // A aceitação das condições de utilização é do titular; o histórico não se lê pela conta dele.
        'legal-acceptance.store',
        'legal-acceptance.defer',
        'settings.legal-acceptances.index',
        'settings.legal-acceptances.show',
    ];

    /** Permitidas, com o motivo. */
    private const ALLOWED = [
        'profile.edit' => 'leitura da página de perfil',
        'data-exports.index' => 'lista das exportações (só datas e estado); descarregar é recusado',
        'logout' => 'termina e audita a sessão de suporte (EndSupportSession)',
        'password.confirmation' => 'só diz se há uma confirmação válida; não altera nada',
        'well-known.passkeys' => 'endereços estáticos da gestão de passkeys',
        // Só para convidados (`guest`): uma sessão autenticada é redirecionada.
        'login' => 'só para convidados',
        'login.store' => 'só para convidados',
        'register' => 'só para convidados',
        'register.store' => 'só para convidados',
        'password.request' => 'só para convidados',
        'password.email' => 'só para convidados',
        'password.reset' => 'só para convidados',
        'password.update' => 'só para convidados',
        // Verificação do email: sem envios; o reenvio (`verification.send`) é recusado.
        'verification.notice' => 'página de aviso, só leitura',
        'verification.verify' => 'ligação assinada enviada ao próprio endereço',
        'legal-acceptance.show' => 'ecrã das condições atualizadas, sem caixa numa sessão de suporte; aceitar é recusado',
    ];

    private const ACCOUNT_AREA = '#^(user/|passkeys/|two-factor|login$|logout$|register$|forgot-password|reset-password|email/|settings/(profile|password|security|account-closure|condicoes-aceites)(/|$)|condicoes-de-utilizacao/|\.well-known/passkey|data-exports|data-imports)#';

    #[Test]
    public function every_account_route_is_classified(): void
    {
        $unclassified = [];
        $seen = [];

        /** @var Route $route */
        foreach (RouteRegistry::getRoutes() as $route) {
            if (preg_match(self::ACCOUNT_AREA, $route->uri()) !== 1) {
                continue;
            }

            $name = $route->getName();
            $label = implode('|', $route->methods()).' '.$route->uri().' ('.($name ?? 'sem nome').')';

            if ($name === null || (! in_array($name, self::REFUSED, true) && ! array_key_exists($name, self::ALLOWED))) {
                $unclassified[] = $label;

                continue;
            }

            $seen[] = $name;
            $this->assertSame(
                in_array($name, self::REFUSED, true),
                EnforceSupportSessionAccountBoundaries::refuses($name),
                "Classificação diferente da do middleware: {$label}",
            );
        }

        $this->assertSame([], $unclassified, 'Rotas da área da conta por classificar.');
        $this->assertContains('profile.update', $seen);
        $this->assertContains('two-factor.secret-key', $seen);
        $this->assertContains('passkey.store', $seen);
    }
}
