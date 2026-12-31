<?php

namespace App\Http\Controllers\Settings;

use App\Actions\Accounts\CancelPersonalAccountClosure;
use App\Actions\Accounts\RequestPersonalAccountClosure;
use App\Actions\Users\DeleteUserAccount;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Mail\AccountEmailChangedMail;
use App\Models\User;
use App\Support\Accounts\AccountClosureException;
use App\Support\Legal\LegalAcceptanceHistory;
use App\Support\Legal\PrivacyVersion;
use App\Support\Retention\ClosureStatusPresenter;
use App\Support\Retention\RetentionPolicy;
use App\Support\Usage\UsageCoverage;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class ProfileController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(
        protected RequestPersonalAccountClosure $requestClosure,
        protected CancelPersonalAccountClosure $cancelClosure,
        protected ClosureStatusPresenter $closureStatus,
        protected RetentionPolicy $retentionPolicy,
    ) {}

    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('settings/Profile', [
            'mustVerifyEmail' => $user instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
            'closure' => $user->isClosureRequested()
                ? $this->closureStatus->personal($user->closure_requested_at, $user->scheduled_deletion_at)
                : null,
            'closureRetentionDays' => $this->retentionPolicy->personalAccountClosureDays(),
            'usageMetrics' => $this->usageMetrics($user),
            // Mudar o email pede a palavra-passe atual, salvo uma confirmação recente.
            'emailChangeNeedsPassword' => ! ProfileUpdateRequest::hasRecentPasswordConfirmation($request),
            'hasPasskeys' => $user->passkeys()->exists(),
            // «Condições aceites»: só com a Declaração de Responsabilidade do Utilizador em vigor ou com aceitações
            // registadas. Sem isso, as props do Perfil ficam como eram.
            ...(($legalAcceptances = LegalAcceptanceHistory::summary($user)) === null ? [] : ['legalAcceptances' => $legalAcceptances]),
        ]);
    }

    /**
     * «Não registar a minha utilização». Aparece quando a Política descreve as
     * métricas — isto é, a partir da primeira ativação da recolha, e também
     * depois de a recolha ser desligada — ou quando a pessoa já se opôs. Não
     * aparece durante o encerramento da conta: aí nada é registado e as
     * métricas já foram eliminadas.
     *
     * @return array{opted_out: bool, opted_out_at: string|null, resumed_at: string|null, collecting: bool}|null
     */
    private function usageMetrics(User $user): ?array
    {
        if ($user->isClosureRequested()) {
            return null;
        }

        if (! PrivacyVersion::describesUsageMetrics() && $user->usage_opted_out_at === null) {
            return null;
        }

        return [
            'opted_out' => $user->usage_opted_out_at !== null,
            'opted_out_at' => $user->usage_opted_out_at?->toIso8601String(),
            'resumed_at' => $user->usage_resumed_at?->toIso8601String(),
            'collecting' => app(UsageCoverage::class)->isActive(),
        ];
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        // Os dados da conta não se alteram numa sessão de suporte (ver EnforceSupportSessionAccountBoundaries).
        $this->refuseDuringImpersonation($request);

        $user = $request->user();
        $previousEmail = (string) $user->email;
        $previousWasVerified = $user->hasVerifiedEmail();

        $user->fill($request->safe()->only(['name', 'email']));
        $emailChanged = $user->isDirty('email');

        if ($emailChanged) {
            $user->email_verified_at = null;
        }

        $user->save();

        // Só a um endereço que a pessoa confirmou ser seu.
        if ($emailChanged && $previousWasVerified) {
            $this->noticeOfEmailChange($previousEmail);
        }

        // A ligação para confirmar o endereço NOVO. Uma falha de entrega fica no registo técnico e
        // é dita na página de verificação, de onde se pode reenviar (User::sendEmailVerificationNotification).
        $verificationSent = false;

        if ($emailChanged) {
            $request->session()->forget('verification_send_failed');
            $user->sendEmailVerificationNotification();
            $verificationSent = ! $request->session()->get('verification_send_failed', false);
        }

        Inertia::flash('toast', match (true) {
            ! $emailChanged => ['type' => 'success', 'message' => __('Perfil atualizado.')],
            $verificationSent => ['type' => 'success', 'message' => __('Perfil atualizado. Enviámos uma ligação para confirmar o novo endereço.')],
            default => ['type' => 'warning', 'message' => __('Perfil atualizado. Não foi possível enviar a ligação de confirmação agora; use «Enviar novamente».')],
        });

        return to_route('profile.edit');
    }

    /**
     * O aviso vai para o endereço ANTERIOR: é aí que a pessoa dá pela alteração
     * se não foi ela a fazê-la. Não leva o endereço novo. Uma falha de entrega
     * fica no registo técnico e não desfaz a alteração.
     */
    protected function noticeOfEmailChange(string $previousEmail): void
    {
        try {
            Mail::to($previousEmail)->send(new AccountEmailChangedMail(now()));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Request the recoverable closure of the user's own personal account
     * (§5-§6 of the lifecycle brief). Never immediate, never the hard-delete
     * path below — see RequestPersonalAccountClosure.
     */
    public function requestClosure(Request $request): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        try {
            $this->requestClosure->request($request->user());
        } catch (AccountClosureException $exception) {
            return back()->withErrors(['account' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Encerramento da conta pedido.')]);

        return to_route('profile.edit');
    }

    /**
     * Reactivate a personal account within its recovery window (§7).
     */
    public function cancelClosure(Request $request): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        try {
            $this->cancelClosure->cancel($request->user());
        } catch (AccountClosureException $exception) {
            return back()->withErrors(['account' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Conta reativada.')]);

        return to_route('profile.edit');
    }

    /**
     * Delete the user's profile — immediate, irreversible, exceptional
     * (§34 of the lifecycle brief; not the door most people use, which is
     * requestClosure() above). Guarded inside DeleteUserAccount itself, so
     * the account stays logged in and untouched when that guard refuses.
     *
     * Deletes a FRESH copy, not $request->user() itself: that object is the
     * same instance Auth::logout() below calls save() on (to cycle the
     * remember token). Eloquent flips exists=false on the instance a
     * successful delete() runs on — reusing it for logout would make that
     * save() an INSERT instead of an UPDATE and resurrect the very row just
     * deleted. Acting on a separate instance keeps the two unrelated.
     */
    public function destroy(ProfileDeleteRequest $request, DeleteUserAccount $deleteUserAccount): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        $user = $request->user();

        try {
            $deleteUserAccount->delete($user->fresh() ?? $user);
        } catch (AccountClosureException $exception) {
            return back()->withErrors(['account' => $exception->getMessage()]);
        }

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        // What the browser kept of the closed account is unreadable from here on.
        Inertia::clearHistory();

        return redirect('/');
    }
}
