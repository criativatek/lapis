<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UsageInsightsRequest;
use App\Models\AuditEvent;
use App\Models\UsageUserState;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Usage\Insights\UsageOverview;
use App\Services\Usage\Insights\UsageUserDirectory;
use Carbon\CarbonImmutable;
use Inertia\Inertia;
use Inertia\Response;

/**
 * O painel de utilização e acompanhamento (`/admin/usage`). Só leitura.
 *
 * O acesso é do middleware `usage-insights` nas rotas; este controlador não
 * decide quem vê, só o que mostra. Tudo vem do agregado diário — nunca de
 * conteúdos pedagógicos.
 *
 * VER O PAINEL DEIXA RASTO. Cada vista grava `admin.usage_insights_viewed` na
 * auditoria de PLATAFORMA, com o administrador como causador, a vista
 * (`overview`, `accounts`, `account`) e, na ficha, o utilizador a que ela se
 * refere. Nada sobre os filtros nem sobre o que foi mostrado. Para filtros,
 * ordenações e recarregamentos não encherem a auditoria, o mesmo administrador
 * não volta a gravar a mesma vista (e o mesmo alvo) dentro da janela abaixo.
 * Só chega aqui quem o middleware autorizou, e só depois de a página estar
 * construída: um 403 ou um pedido recusado por validação não gravam nada.
 */
class AdminUsageController extends Controller
{
    /** Janela em que a mesma vista, do mesmo administrador e sobre o mesmo alvo, conta como um só acesso. */
    public const VIEW_DEDUP_MINUTES = 30;

    public function overview(UsageInsightsRequest $request, UsageOverview $overview, AuditLog $audit): Response
    {
        $page = Inertia::render('admin/usage/Overview', $overview->build($request->filters(), CarbonImmutable::now()));

        $this->recordView($audit, $request->user(), 'overview', null);

        return $page;
    }

    public function users(UsageInsightsRequest $request, UsageUserDirectory $directory, AuditLog $audit): Response
    {
        $page = Inertia::render('admin/usage/Users', $directory->list($request->filters(), CarbonImmutable::now()));

        $this->recordView($audit, $request->user(), 'accounts', null);

        return $page;
    }

    public function user(UsageInsightsRequest $request, UsageUserState $usageUser, UsageUserDirectory $directory, AuditLog $audit): Response
    {
        $page = Inertia::render('admin/usage/User', $directory->detail($usageUser, $request->filters(), CarbonImmutable::now()));

        $this->recordView($audit, $request->user(), 'account', $usageUser->user_id);

        return $page;
    }

    private function recordView(AuditLog $audit, ?User $admin, string $view, ?int $targetUserId): void
    {
        if ($admin === null) {
            return;
        }

        // Sem o scope de organização: o evento é de plataforma (organization_id NULL).
        $alreadyRecorded = AuditEvent::query()
            ->withoutGlobalScope('organization')
            ->where('event', 'admin.usage_insights_viewed')
            ->where('causer_id', $admin->getKey())
            ->where('properties->view', $view)
            ->when($targetUserId !== null, fn ($query) => $query->where('properties->target_user_id', $targetUserId))
            ->where('created_at', '>=', now()->subMinutes(self::VIEW_DEDUP_MINUTES))
            ->exists();

        if ($alreadyRecorded) {
            return;
        }

        $audit->recordPlatform(
            'admin.usage_insights_viewed',
            $admin,
            match ($view) {
                'overview' => 'Consultou o painel de utilização (visão geral).',
                'accounts' => 'Consultou o painel de utilização (lista de contas).',
                default => 'Consultou o painel de utilização (ficha de uma conta).',
            },
            $targetUserId === null
                ? ['view' => $view]
                : ['view' => $view, 'target_user_id' => $targetUserId],
        );
    }
}
