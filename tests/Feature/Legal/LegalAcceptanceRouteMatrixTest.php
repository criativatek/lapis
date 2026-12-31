<?php

namespace Tests\Feature\Legal;

use App\Http\Middleware\RequireCurrentLegalAcceptance;
use App\Models\PersonalCollaborationSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteRegistry;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O QUE PASSA SEM A ACEITAÇÃO DAS CONDIÇÕES, rota a rota. Quem não aceita fica sem criar nem alterar, mas mantém
 * os apagamentos e as saídas de privacidade. Este teste percorre as rotas registadas e compara com listas fechadas:
 * uma rota nova que passe obriga a decidir.
 */
class LegalAcceptanceRouteMatrixTest extends TestCase
{
    use RefreshDatabase;

    /** As saídas que não são DELETE e passam sempre. */
    private const ALWAYS = [
        'logout', 'privacy-notice.dismiss', 'onboarding.dismiss', 'dashboard.higher-education-entry.dismiss',
        'material-sharing.dismiss', 'material-sharing.report', 'material-sharing.revoke',
        'personal-collaboration.invitations.report', 'personal-collaboration.requests.report',
        'personal-collaboration.invitations.revoke', 'personal-collaboration.relationships.end', 'personal-collaboration.relationships.block',
        'instruments.account-shares.revoke', 'organizations.leave', 'self-assessments.cards.revoke', 'accompaniment.end',
        'account.closure.request', 'profile.update', 'team.members.transfer-ownership', 'data-exports.store', 'support.store', 'issues.store',
        'experimental-areas.request.withdraw', 'settings.ai.openrouter.disconnect',
    ];

    /** Só para recusar, deixar de ser encontrável ou anular — nunca para aceitar ou ligar. */
    private const CONDITIONAL = [
        'material-sharing.respond' => [['decision' => 'decline'], ['decision' => 'accept']],
        'personal-collaboration.invitations.respond' => [['response' => 'decline'], ['response' => 'accept']],
        'personal-collaboration.requests.transition' => [['action' => 'withdraw'], ['action' => 'answer']],
        'collaboration.requests.transition' => [['action' => 'unavailable'], ['action' => 'accept']],
        'personal-collaboration.search.discovery' => [['findable_by_name' => false], ['findable_by_name' => true]],
        'settings.usage-metrics.update' => [['opted_out' => true], ['opted_out' => false]],
        'instruments.students.comment' => [['body' => ''], ['body' => 'Texto fictício novo.']],
    ];

    /** Criar e alterar dados pedagógicos: recusado. */
    private const REFUSED = ['classes.store', 'instruments.store', 'reports.store', 'evaluation-sheets.inovar.confirm'];

    private function allows(Route $route, string $method, array $input = []): bool
    {
        $request = Request::create('/'.ltrim($route->uri(), '/'), $method, $input);
        $request->setRouteResolver(fn () => $route);
        $request->setUserResolver(fn () => User::query()->first());

        return app(RequireCurrentLegalAcceptance::class)->allowsWithoutAcceptance($request);
    }

    /** @return array<string, Route> */
    private function routes(): array
    {
        $byName = [];

        foreach (RouteRegistry::getRoutes() as $route) {
            if ($route->getName() !== null) {
                $byName[$route->getName()] = $route;
            }
        }

        return $byName;
    }

    /**
     * A LISTA FECHADA das escritas que não são DELETE e passam sem a aceitação (pedido sem dados). Uma rota nova que
     * passe, ou uma que deixe de passar, parte este teste: alguém tem de decidir. As condicionais aparecem aqui porque,
     * sem dados, não ligam nada (desligar, limpar, deixar de ser encontrável); com dados que liguem ou escrevam, são
     * recusadas (`declining_passes_and_accepting_does_not`).
     */
    private const ALLOWED_NON_DELETE_WRITES = [
        'academic-years.leave-higher-education',
        'academic-years.select',
        'accompaniment.end',
        'accompaniment.students.search',
        'account.closure.request',
        'configuration-sharing.download',
        'dashboard.higher-education-entry.dismiss',
        'data-exports.store',
        'exports.inovar.store',
        'impersonate.stop',
        'instruments.account-shares.revoke',
        'instruments.students.comment',
        'issues.store',
        'legal-acceptance.defer',
        'legal-acceptance.store',
        'logout',
        'material-sharing.dismiss',
        'material-sharing.report',
        'material-sharing.revoke',
        'onboarding.dismiss',
        'organization.closure.request',
        'organizations.leave',
        'organizations.switch',
        'passkey.confirm',
        'passkey.store',
        'password.confirm.store',
        'personal-collaboration.invitations.report',
        'personal-collaboration.invitations.revoke',
        'personal-collaboration.relationships.block',
        'personal-collaboration.relationships.end',
        'personal-collaboration.requests.report',
        'personal-collaboration.search.discovery',
        'personal-collaboration.settings',
        'privacy-notice.dismiss',
        'profile.update',
        'support.reply',
        'support.store',
        'team.members.transfer-ownership',
        'two-factor.confirm',
        'two-factor.enable',
        'two-factor.regenerate-recovery-codes',
        'user-password.update',
        'verification.send',
    ];

    /** Os DELETE que repõem em vez de apagar: recusados. Todos os outros DELETE passam. */
    private const RESTORING_DELETES = ['classes.groups.restore', 'classes.restore', 'onboarding.restore'];

    /** @return list<Route> */
    private function authenticatedRoutes(): array
    {
        return array_values(array_filter(RouteRegistry::getRoutes()->getRoutes(), function (Route $route): bool {
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && ($middleware === 'auth' || str_starts_with($middleware, 'auth:'))) {
                    return true;
                }
            }

            return false;
        }));
    }

    #[Test]
    public function the_writes_allowed_without_the_acceptance_are_a_closed_list(): void
    {
        User::factory()->create();
        $allowed = [];

        foreach ($this->authenticatedRoutes() as $route) {
            $method = collect($route->methods())->first(fn (string $method): bool => in_array($method, ['POST', 'PUT', 'PATCH'], true));

            if ($method !== null && $route->getName() !== null && $this->allows($route, $method)) {
                $allowed[] = $route->getName();
            }
        }

        sort($allowed);
        $this->assertSame(self::ALLOWED_NON_DELETE_WRITES, array_values(array_unique($allowed)));
    }

    #[Test]
    public function only_the_deletes_that_restore_are_refused(): void
    {
        $refused = [];

        foreach ($this->authenticatedRoutes() as $route) {
            if (in_array('DELETE', $route->methods(), true) && ! $this->allows($route, 'DELETE')) {
                $refused[] = (string) $route->getName();
            }
        }

        sort($refused);
        $this->assertSame(self::RESTORING_DELETES, $refused);
    }

    #[Test]
    public function the_privacy_exits_and_withdrawals_pass(): void
    {
        $routes = $this->routes();

        foreach (self::ALWAYS as $name) {
            $this->assertArrayHasKey($name, $routes, "Rota inexistente: {$name}");
            $route = $routes[$name];
            $method = collect($route->methods())->first(fn (string $method): bool => ! in_array($method, ['GET', 'HEAD'], true)) ?? 'POST';
            $this->assertTrue($this->allows($route, $method), "Fica preso: {$name}");
        }
    }

    #[Test]
    public function declining_passes_and_accepting_does_not(): void
    {
        User::factory()->create();
        $routes = $this->routes();

        foreach (self::CONDITIONAL as $name => [$out, $in]) {
            $this->assertArrayHasKey($name, $routes, "Rota inexistente: {$name}");
            $this->assertTrue($this->allows($routes[$name], 'POST', $out), "Recusar fica preso: {$name}");
            $this->assertFalse($this->allows($routes[$name], 'POST', $in), "Aceitar passa sem as condições: {$name}");
        }
    }

    #[Test]
    public function turning_off_emails_or_invitations_passes_and_turning_them_on_does_not(): void
    {
        $user = User::factory()->create();
        $route = $this->routes()['personal-collaboration.settings'];

        $this->assertTrue($this->allows($route, 'POST', ['email_notices' => false, 'accepts_invitations' => true]));
        $this->assertTrue($this->allows($route, 'POST', ['email_notices' => false, 'accepts_invitations' => false]));

        PersonalCollaborationSetting::query()->create(['user_id' => $user->id, 'email_notices' => false, 'accepts_invitations' => false]);
        $this->assertFalse($this->allows($route, 'POST', ['email_notices' => true, 'accepts_invitations' => false]));
        $this->assertFalse($this->allows($route, 'POST', ['email_notices' => false, 'accepts_invitations' => true]));
        $this->assertTrue($this->allows($route, 'POST', ['email_notices' => false, 'accepts_invitations' => false]));

        // Deixar de ser encontrável não escreve informação profissional nova; apagá-la ou mantê-la passa.
        $discovery = $this->routes()['personal-collaboration.search.discovery'];
        PersonalCollaborationSetting::query()->where('user_id', $user->id)->update(['professional_info' => 'Matemática, 3.º ciclo']);
        $this->assertFalse($this->allows($discovery, 'POST', ['findable_by_name' => false, 'professional_info' => 'Texto fictício novo']));
        $this->assertTrue($this->allows($discovery, 'POST', ['findable_by_name' => false, 'professional_info' => 'Matemática, 3.º ciclo']));
        $this->assertTrue($this->allows($discovery, 'POST', ['findable_by_name' => false, 'professional_info' => '']));
    }

    #[Test]
    public function creating_and_changing_pedagogical_data_is_refused(): void
    {
        $routes = $this->routes();

        foreach (self::REFUSED as $name) {
            $this->assertArrayHasKey($name, $routes, "Rota inexistente: {$name}");
            $this->assertFalse($this->allows($routes[$name], 'POST'), "Passa sem as condições: {$name}");
        }
    }
}
