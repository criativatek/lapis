<?php

use App\Http\Controllers\Settings\AiConnectionController;
use App\Http\Controllers\Settings\CheckoutController;
use App\Http\Controllers\Settings\EducationLevelsController;
use App\Http\Controllers\Settings\LapisPresenceController;
use App\Http\Controllers\Settings\LegalAcceptancesController;
use App\Http\Controllers\Settings\PlanController;
use App\Http\Controllers\Settings\PresentToSchoolController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SchoolIdentityController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\TrialNoticeController;
use App\Http\Controllers\Settings\UsageMetricsController;
use App\Http\Middleware\EnsureEducationLevelsPage;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\ConfirmablePasswordController;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');

    // «Condições aceites»: o histórico das aceitações e o texto exato de cada uma (TransversalAcceptance).
    Route::get('settings/condicoes-aceites', [LegalAcceptancesController::class, 'index'])->name('settings.legal-acceptances.index');
    Route::get('settings/condicoes-aceites/{legalAcceptance}/{document}', [LegalAcceptancesController::class, 'show'])
        ->whereIn('document', ['terms', 'processing', 'privacy', 'subprocessors'])
        ->name('settings.legal-acceptances.show');
    // Contador próprio (prefixo): não partilha o limite com outras rotas de 6 por minuto.
    Route::patch('settings/profile', [ProfileController::class, 'update'])
        ->middleware('throttle:6,1,profile-update')
        ->name('profile.update');
    // Confirmar a palavra-passe com limite próprio. Substitui a rota do Fortify (mesmo método, URI
    // e nome, registada depois), que não tem limite. A confirmação por chave de acesso
    // (`passkey.confirm`) já tem o limitador `passkeys`.
    Route::post('user/confirm-password', [ConfirmablePasswordController::class, 'store'])
        ->middleware('throttle:6,1,password-confirm')
        ->name('password.confirm.store');

    // «Não registar a minha utilização» (docs/usage-insights.md). Sem {user},
    // como o encerramento: atua sempre sobre a pessoa autenticada. Sem
    // `verified`: opor-se nunca pode depender de confirmar o email.
    Route::put('settings/usage-metrics', [UsageMetricsController::class, 'update'])->name('settings.usage-metrics.update');

    // «Apresentar o LÁPISPRO à minha escola»: facultativo, em todos os planos, só leitura. Sem
    // `verified` nem módulo — é o mesmo recurso que a página pública dá a quem não tem conta.
    Route::get('settings/apresentar-a-minha-escola', PresentToSchoolController::class)->name('settings.present-to-school');

    // A presença do «Lápis»: preferência da própria pessoa (404 com o interruptor desligado).
    Route::put('settings/lapis-presence', [LapisPresenceController::class, 'update'])->name('settings.lapis-presence.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Recoverable closure (§5-§7) — distinct from profile.destroy above, which
    // stays immediate and exceptional (§34). No {user} parameter on either
    // route: both always act on the authenticated user, never a target
    // resolved from the URL, so there is no cross-account surface to guard.
    Route::post('settings/account-closure', [ProfileController::class, 'requestClosure'])->name('account.closure.request');
    Route::delete('settings/account-closure', [ProfileController::class, 'cancelClosure'])->name('account.closure.cancel');

    // A voluntary, self-service Pro trial (§Trial). No {organization} parameter,
    // same reasoning as account-closure above: always the current organization,
    // never one resolved from the URL.
    Route::get('settings/plan', [PlanController::class, 'edit'])->name('settings.plan.edit');
    Route::post('settings/plan/trial', [PlanController::class, 'activateTrial'])->name('settings.plan.activate-trial');
    // «Dispensar» um aviso de fim do período experimental: só a etapa em vigor, sempre a da
    // organização em curso. O aviso continua em Configurações › Plano.
    Route::post('settings/plan/trial-notice/{stage}/dismissal', [TrialNoticeController::class, 'dismiss'])
        ->whereIn('stage', ['seven_days', 'three_days', 'one_day', 'ended'])
        ->middleware('throttle:20,1,trial-notice')
        ->name('settings.plan.trial-notice.dismiss');

    // Resgatar um voucher `free_until` — o único tipo sem quantia, e por isso
    // sem checkout. O plano-alvo vem do corpo, explícito e validado; o código
    // nunca decide sozinho. Throttled: cada tentativa consulta códigos, e um
    // campo de texto autenticado não é um oráculo para adivinhar os que restam.
    Route::post('settings/plan/voucher', [PlanController::class, 'redeemVoucher'])
        ->middleware('throttle:10,1')
        ->name('settings.plan.redeem-voucher');
    Route::post('settings/plan/capability-code', [PlanController::class, 'redeemCapabilityVoucher'])
        ->middleware('throttle:10,1')
        ->name('settings.plan.redeem-capability-voucher');

    // O campo único "Tem um código?" (resources/js/pages/settings/Plan.vue) —
    // resolve para o universo comercial ou de capacidades por EXISTÊNCIA do
    // código, ver PlanController::redeemCode(). As duas rotas acima continuam
    // a funcionar tal como antes; esta não as substitui.
    Route::post('settings/plan/code', [PlanController::class, 'redeemCode'])
        ->middleware('throttle:10,1')
        ->name('settings.plan.redeem-code');

    /*
     * Checkout por transferência bancária. Sem parâmetro de plano na rota: só o
     * Pro tem preço, e deixar o plano vir do URL abriria a porta a subscrever o
     * Institucional pelo preço do Pro.
     */
    Route::get('settings/plan/checkout', [CheckoutController::class, 'create'])->name('settings.checkout.create');
    Route::post('settings/plan/checkout', [CheckoutController::class, 'store'])->name('settings.checkout.store');
    Route::get('settings/plan/checkout/{payment}', [CheckoutController::class, 'show'])->name('settings.checkout.show');

    /*
     * Ligação pessoal a um fornecedor de IA (ADR-0024). Atrás do interruptor
     * (desligado: 404). Ligar e verificar exigem o direito; ver, DESLIGAR e deixar
     * de pagar por omissão não, porque quem o perde tem de o poder fazer.
     */
    // Gerir o que já existe: aberto mesmo com o interruptor desligado, a quem tem ligação.
    Route::middleware(['ai-personal:keep', 'organization'])->group(function (): void {
        Route::get('settings/ai', [AiConnectionController::class, 'show'])->name('settings.ai.show');
        Route::delete('settings/ai/openrouter', [AiConnectionController::class, 'disconnect'])->name('settings.ai.openrouter.disconnect');
        Route::put('settings/ai/openrouter/preferences', [AiConnectionController::class, 'preferences'])
            ->middleware('throttle:10,1')->name('settings.ai.openrouter.preferences');
    });

    Route::middleware(['ai-personal', 'organization', 'module:ai_personal_connection', 'throttle:10,1'])->group(function (): void {
        Route::post('settings/ai/openrouter/connect', [AiConnectionController::class, 'connect'])->name('settings.ai.openrouter.connect');
        Route::get('settings/ai/openrouter/callback', [AiConnectionController::class, 'callback'])->name('settings.ai.openrouter.callback');
        Route::post('settings/ai/openrouter/verify', [AiConnectionController::class, 'verify'])->name('settings.ai.openrouter.verify');
    });

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::inertia('settings/appearance', 'settings/Appearance')->name('appearance.edit');

    /*
     * «Níveis de ensino». Sem a chave `lapis.higher_education.self_service_enabled` é a segunda
     * porta discreta para o Ensino Superior (o mesmo portão de `/superior`). Com ela, é de todos:
     * é onde se define a preferência «Níveis em que leciono».
     */
    Route::middleware(EnsureEducationLevelsPage::class)->group(function (): void {
        Route::get('settings/education-levels', [EducationLevelsController::class, 'edit'])
            ->name('settings.education-levels');
        Route::put('settings/education-levels', [EducationLevelsController::class, 'update'])
            ->name('settings.education-levels.update');
    });

    /*
     * The school as it appears on a document.
     *
     * Gated by `module:reports`, because that is what it is FOR: the identity
     * exists so that Relatórios — a Base module — can head a document without
     * asking the teacher to type their school's name into every one. Reading
     * and writing are told apart by the policy, not by the plan.
     */
    Route::middleware('module:reports')->group(function () {
        Route::get('settings/school-identity', [SchoolIdentityController::class, 'edit'])
            ->name('settings.school-identity.edit');
        Route::put('settings/school-identity', [SchoolIdentityController::class, 'update'])
            ->name('settings.school-identity.update');
        Route::post('settings/school-identity/logo', [SchoolIdentityController::class, 'storeLogo'])
            ->name('settings.school-identity.logo.store');
        Route::delete('settings/school-identity/logo', [SchoolIdentityController::class, 'destroyLogo'])
            ->name('settings.school-identity.logo.destroy');
        // The file itself, streamed from the private disk after authorization.
        Route::get('settings/school-identity/logo', [SchoolIdentityController::class, 'logo'])
            ->name('settings.school-identity.logo');
    });
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
