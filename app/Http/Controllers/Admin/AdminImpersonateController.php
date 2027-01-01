<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Admin\EndSupportSession;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StartSupportAccessRequest;
use App\Models\Organization;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Support impersonation (§ backoffice): a platform admin views the app as a
 * teacher to debug or help. Both start and stop are audited — this is the most
 * sensitive action, so it always leaves a trail. Never impersonate another admin.
 */
class AdminImpersonateController extends Controller
{
    public function __construct(
        protected AuditLog $audit,
        protected CurrentOrganization $currentOrganization,
    ) {}

    public function start(StartSupportAccessRequest $request, Organization $organization): RedirectResponse
    {
        $target = $organization->owner;

        if ($target === null || $target->isPlatformAdmin()) {
            abort(403, __('Não é possível impersonar esta conta.'));
        }

        // Uma conta com o encerramento por concluir não entra (`EnsureUserIsActive`): o pedido
        // seguinte terminaria a sessão do próprio técnico, com o acesso por fechar.
        if ($target->isClosurePending()) {
            abort(403, __('Não é possível iniciar um acesso técnico a uma conta com o encerramento por concluir.'));
        }

        // Audit FIRST, while the causer is still the admin: if the trail cannot
        // be written, nothing below happens. Then remember who we really are and
        // where the start was audited (the end is audited there too), and only
        // then become the teacher.
        $validated = $request->validated();
        $accessId = (string) Str::ulid();

        $this->audit(
            $organization,
            'admin.impersonation_started',
            EndSupportSession::summary('Acesso técnico iniciado à conta', $target->email),
            [
                'category' => $validated['category'],
                'ticket_reference' => $validated['ticket_reference'] ?? null,
                'note' => $validated['note'] ?? null,
                'support_access_id' => $accessId,
            ],
        );

        session([
            'impersonator_id' => Auth::id(),
            'support_access_id' => $accessId,
            'support_organization_id' => $organization->id,
        ]);
        // A confirmação da palavra-passe é de quem a fez: não passa para a conta do professor.
        session()->forget('auth.password_confirmed_at');

        Auth::login($target);

        return redirect('/dashboard');
    }

    public function stop(Request $request, EndSupportSession $endSupportSession): RedirectResponse
    {
        if (! $request->session()->has('impersonator_id')) {
            abort(403);
        }

        $impersonated = User::find(Auth::id()); // the teacher we are currently viewing as
        $technician = $endSupportSession->end($request->session(), $impersonated);

        if ($technician === null) {
            // Sem o técnico, a sessão não fica na conta do professor.
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/');
        }

        Auth::login($technician);

        return redirect('/admin');
    }

    /** @param  array<string, mixed>  $properties */
    protected function audit(Organization $organization, string $event, string $summary, array $properties = []): void
    {
        $this->currentOrganization->runFor(
            $organization,
            fn () => $this->audit->record($event, $organization, summary: $summary, properties: $properties),
        );
    }
}
