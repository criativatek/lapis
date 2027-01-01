<?php

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\ChecksSafeHttpMethod;
use App\Models\PersonalCollaborationSetting;
use App\Models\User;
use App\Support\InternalDemo\InternalDemoSession;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\TransversalAcceptance;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Quem já tinha conta aceita a versão dos Termos com a Declaração de Responsabilidade do Utilizador UMA vez, na
 * primeira utilização depois da data (`TransversalAcceptance`). Sem a data, este middleware não faz nada.
 *
 * - NAVEGAR (GET) numa página autenticada leva ao ecrã «Atualizámos as condições de utilização», uma vez por sessão:
 *   quem escolhe «Continuar só para consultar» navega à vontade até à sessão seguinte.
 * - CRIAR OU ALTERAR (qualquer outro método) fica suspenso até aceitar — também numa sessão de suporte, que nunca
 *   aceita por ninguém. Sem aceitar, continua a ser possível consultar e exportar os dados, gerir a segurança da
 *   conta, exercer os direitos sobre os dados da conta (retificar o perfil, opor-se às métricas), pedir ajuda ao
 *   suporte, pedir ou cancelar o encerramento da conta, recusar ou retirar uma partilha e terminar sessão: é o
 *   comportamento mínimo para quem não aceita, e nada é apagado nem retirado por isso.
 * - As páginas públicas (sem `auth`) nunca são tocadas, com ou sem sessão: os Termos leem-se sempre.
 *
 * Uma lista do que é permitido, e não do que é recusado, pela razão de `EnsureAccountIsOperational`: o que se pode
 * fazer sem aceitar é pouco e conhecido; o resto cresce.
 */
class RequireCurrentLegalAcceptance
{
    use ChecksSafeHttpMethod;

    /** A marca de sessão de quem escolheu continuar só para consultar (com a versão da declaração). */
    public const DEFERRED_SESSION_KEY = 'legal_acceptance_deferred';

    /** @var list<string> */
    protected const ALLOWED_ROUTE_NAMES = [
        'logout',
        'impersonate.stop',
        'legal-acceptance.show',
        'legal-acceptance.store',
        'legal-acceptance.defer',
        'settings.legal-acceptances.index',
        'settings.legal-acceptances.show',
        'privacy-notice.dismiss',
        // Os dados da conta: consultar, exportar, retificar, opor-se às métricas.
        'profile.edit',
        'profile.update',
        'user-profile-information.update',
        'data-exports.index',
        'data-exports.store',
        'data-exports.download',
        // Segurança da conta.
        'security.edit',
        'user-password.update',
        'password.confirm',
        'password.confirm.store',
        'password.confirmation',
        'verification.notice',
        'verification.verify',
        'verification.send',
        // Encerramento e organizações.
        'account.closure.request',
        'account.closure.cancel',
        'organization.closure.request',
        'organization.closure.cancel',
        'organizations.switch',
        // Pedir ajuda.
        'support.index',
        'support.create',
        'support.store',
        'support.show',
        'support.reply',
        'support.image',
        'issues.store',
        // Retirar acessos, partilhas e pedidos, desligar uma chave, sair de uma organização: nunca ficam presos —
        // proteger os dados dos alunos não pode esperar pela aceitação.
        'material-sharing.revoke',
        'instruments.account-shares.revoke',
        'experimental-areas.request.withdraw',
        'settings.ai.openrouter.disconnect',
        'team.members.destroy',
        'team.members.transfer-ownership',
        'organizations.leave',
        'self-assessments.cards.revoke',
        'personal-collaboration.invitations.revoke',
        'personal-collaboration.relationships.end',
        'personal-collaboration.relationships.block',
        'team.invitations.destroy',
        'instruments.shares.destroy',
        'classes.substitution.withdraw',
        'accompaniment.end',
        // As saídas de privacidade: dispensar avisos e entradas, denunciar, remover uma partilha recebida.
        'onboarding.dismiss',
        'dashboard.higher-education-entry.dismiss',
        'material-sharing.dismiss',
        'material-sharing.report',
        'personal-collaboration.invitations.report',
        'personal-collaboration.requests.report',
        // Consultar e exportar o que já existe, mesmo quando o pedido é um POST (mudar de ano letivo para ver
        // anos anteriores, procurar um aluno, gerar uma exportação).
        'academic-years.select',
        'academic-years.leave-higher-education',
        'accompaniment.students.search',
        // A exportação INOVAR das pautas (`evaluation-sheets.inovar.*`) NÃO está aqui: confirmá-la consolida o momento
        // de avaliação, que é criar um registo oficial.
        'exports.inovar.store',
        'configuration-sharing.download',
    ];

    /**
     * Rotas que servem para aceitar E para recusar: só a recusa passa sem a aceitação das condições (aceitar uma
     * partilha ou um convite traz dados novos para a conta).
     *
     * @var array<string, array{field: string, values: list<bool|int|string>}>
     */
    protected const ALLOWED_ONLY_TO_DECLINE = [
        'material-sharing.respond' => ['field' => 'decision', 'values' => ['decline']],
        'personal-collaboration.invitations.respond' => ['field' => 'response', 'values' => ['decline', 'block']],
        // Recusar, anular ou desistir de um pedido de colaboração (direto ou na escola).
        'personal-collaboration.requests.transition' => ['field' => 'action', 'values' => ['unavailable', 'withdraw', 'cancel_commitment']],
        'collaboration.requests.transition' => ['field' => 'action', 'values' => ['unavailable', 'withdraw', 'cancel_commitment']],
        // Opor-se às métricas de utilização (só desligar).
        'settings.usage-metrics.update' => ['field' => 'opted_out', 'values' => [true, 1, '1', 'true']],
    ];

    /** DELETE que repõe em vez de apagar: não são saídas, e ficam suspensos como as outras alterações. */
    protected const DELETE_THAT_RESTORES = [
        'onboarding.restore',
        'classes.restore',
        'classes.groups.restore',
    ];

    /** @var list<string> */
    protected const ALLOWED_ROUTE_NAME_PREFIXES = [
        'two-factor.',
        'passkey.',
        'legal.',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! TransversalAcceptance::required()) {
            return $next($request);
        }

        // A SESSÃO DE DEMONSTRAÇÃO não passa por aqui. A conta de demonstração interna não é de
        // ninguém: não há titular que aceite, e ninguém aceita por ela — nada é registado em
        // `legal_acceptances`. A sessão já foi conferida neste pedido (`EnforceInternalDemoSession`,
        // antes deste middleware), e é só sobre dados fictícios. Num acesso técnico, nesta conta
        // ou noutra, nada muda.
        if ($request->hasSession() && InternalDemoSession::isActive($request->session())) {
            return $next($request);
        }

        $user = $request->user();

        if ($user === null || ! $this->isAuthenticatedRoute($request) || $this->routeIsAllowed($request)
            || TransversalAcceptance::isCurrent($user)) {
            return $next($request);
        }

        $supportSession = $request->hasSession() && $request->session()->has('impersonator_id');

        if ($this->requestIsSafe($request)) {
            $deferred = $request->hasSession()
                && $request->session()->get(self::DEFERRED_SESSION_KEY) === LegalDocuments::declarationVersion();

            // Numa sessão de suporte não se encaminha: quem aceita é o titular, nunca a equipa. Quem está a encerrar a
            // conta também não é interrompido. Só se encaminham navegações (uma página): um pedido JSON, uma imagem
            // ou um ficheiro descarregado por uma página já aberta seguem como estavam.
            if ($supportSession || $deferred || $user->isClosureRequested() || ! $this->isNavigation($request)) {
                return $next($request);
            }

            redirect()->setIntendedUrl($request->fullUrl());

            return redirect()->route('legal-acceptance.show');
        }

        $message = $supportSession
            ? __('Esta conta tem as condições de utilização atualizadas por aceitar: até o titular as aceitar, não é possível criar nem alterar informação.')
            : __('Para criar ou alterar informação, aceite primeiro as condições de utilização atualizadas.');

        // Um pedido do Inertia não se redireciona: o que a pessoa escreveu perdia-se. Volta atrás com o aviso e a
        // ligação para o ecrã, num separador novo, e a página fica como estava (o padrão de
        // RequireHigherEducationConditions): aceite lá, a gravação faz-se aqui com o mesmo clique.
        if ($request->header('X-Inertia') !== null) {
            // A página aberta fica como estava: o regresso (GET) não pode ser encaminhado para o ecrã das condições,
            // ou o que se escreveu perdia-se. Conta como «continuar só para consultar» nesta sessão.
            if (! $supportSession && $request->hasSession()) {
                $request->session()->put(self::DEFERRED_SESSION_KEY, LegalDocuments::declarationVersion());
            }

            // Em todas as recusas, com um identificador fixo: o aviso substitui o anterior em vez de se empilhar (uma
            // grelha que grava sozinha), e nenhuma gravação falha sem resposta.
            Inertia::flash('toast', [
                'id' => 'legal-acceptance-refusal',
                'type' => 'error',
                'message' => $message,
                'persistent' => true,
                ...($supportSession ? [] : ['action' => ['label' => __('Rever e aceitar'), 'href' => route('legal-acceptance.show'), 'newTab' => true]]),
            ]);

            // 303, e não 302: este middleware corre antes do do Inertia, que já não converte o estado, e com 302 o
            // navegador repetia um PUT ou um DELETE contra a página de origem.
            return back(303)->withErrors(['conditions' => $message]);
        }

        if ($request->expectsJson()) {
            // Como no ramo do Inertia: o resto da sessão é «só consulta», sem levar ao ecrã a cada página.
            if (! $supportSession && $request->hasSession()) {
                $request->session()->put(self::DEFERRED_SESSION_KEY, LegalDocuments::declarationVersion());
            }

            return response()->json([
                'message' => $message,
                'reason' => 'legal_acceptance',
                'action' => $supportSession ? null : ['label' => __('Rever e aceitar'), 'href' => route('legal-acceptance.show')],
            ], 403);
        }

        if ($supportSession) {
            abort(403, $message);
        }

        return redirect()->route('legal-acceptance.show', status: 303);
    }

    /** Uma navegação para uma página (Inertia ou documento HTML), e não um pedido de dados ou de um ficheiro. */
    protected function isNavigation(Request $request): bool
    {
        if ($request->header('X-Inertia') !== null) {
            // Um recarregamento parcial ou uma pré-busca de uma página já aberta não é chegar a uma página.
            return $request->header('X-Inertia-Partial-Data') === null
                && $request->header('X-Inertia-Partial-Component') === null
                && $request->header('Purpose') !== 'prefetch';
        }

        $destination = $request->header('Sec-Fetch-Dest');

        if ($destination !== null) {
            return $destination === 'document';
        }

        return ! $request->expectsJson() && $request->accepts(['text/html']);
    }

    /** Só as rotas que pedem sessão iniciada: as páginas públicas leem-se e usam-se sempre. */
    protected function isAuthenticatedRoute(Request $request): bool
    {
        foreach ($request->route()?->gatherMiddleware() ?? [] as $middleware) {
            if (is_string($middleware) && ($middleware === 'auth' || str_starts_with($middleware, 'auth:'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Se este pedido passa sem a aceitação das condições (a lista do que é permitido). Pública para o teste-matriz que
     * percorre as rotas.
     */
    public function allowsWithoutAcceptance(Request $request): bool
    {
        return $this->routeIsAllowed($request);
    }

    protected function routeIsAllowed(Request $request): bool
    {
        $name = $request->route()?->getName();

        // Apagar nunca fica preso: registos, alunos, fotografias, medidas, importações, partilhas, a conta. Repor
        // (um DELETE que desfaz um arquivamento ou uma dispensa) não é apagar.
        if ($request->isMethod('DELETE')) {
            return ! in_array($name, self::DELETE_THAT_RESTORES, true);
        }

        if ($name === null) {
            return false;
        }

        if (in_array($name, self::ALLOWED_ROUTE_NAMES, true)) {
            return true;
        }

        if (array_key_exists($name, self::ALLOWED_ONLY_TO_DECLINE)) {
            $rule = self::ALLOWED_ONLY_TO_DECLINE[$name];

            return in_array($request->input($rule['field']), $rule['values'], true);
        }

        $user = $request->user();

        // Deixar de receber avisos por email ou convites: passa quando nada se liga que estivesse desligado.
        if ($name === 'personal-collaboration.settings') {
            return $user instanceof User
                && ! ($request->boolean('email_notices') && ! PersonalCollaborationSetting::emailNoticesFor($user))
                && ! ($request->boolean('accepts_invitations') && ! PersonalCollaborationSetting::acceptsInvitations($user));
        }

        // Deixar de ser encontrável pelo nome, sem escrever informação profissional nova (apagá-la passa).
        if ($name === 'personal-collaboration.search.discovery') {
            $info = trim((string) $request->input('professional_info', ''));
            $current = $user instanceof User
                ? trim((string) PersonalCollaborationSetting::query()->where('user_id', $user->getKey())->value('professional_info'))
                : '';

            return ! $request->boolean('findable_by_name') && ($info === '' || $info === $current);
        }

        // Limpar o comentário a um aluno é apagá-lo.
        if ($name === 'instruments.students.comment') {
            return trim((string) $request->input('body', '')) === '';
        }

        foreach (self::ALLOWED_ROUTE_NAME_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
