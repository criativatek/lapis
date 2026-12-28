<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateAiPreferencesRequest;
use App\Models\AiPersonalConnection;
use App\Models\AiUsageEvent;
use App\Models\User;
use App\Services\Ai\Personal\OpenRouterAuthorization;
use App\Services\Ai\Personal\OpenRouterEndpoints;
use App\Services\Ai\Personal\PersonalAi;
use App\Services\Ai\Personal\PersonalConnectionFailed;
use App\Services\Ai\Personal\PersonalConnections;
use App\Support\Entitlements\Entitlements;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * «A minha conta › Inteligência artificial»: a ligação pessoal (ADR-0024).
 *
 * SEM `{user}` e sem identificador da ligação nas rotas: atua sempre sobre a
 * ligação da pessoa autenticada. A chave nunca vai para o navegador, e uma sessão
 * de apoio técnico não liga, não verifica nem desliga nada.
 */
class AiConnectionController extends Controller
{
    private const VERIFICATION = 'ai.personal.verification';

    private const ORPHAN_KEY = 'ai.personal.orphan_key';

    public function __construct(
        protected PersonalConnections $connections,
        protected OpenRouterAuthorization $authorization,
        protected PersonalAi $personal,
        protected Entitlements $entitlements,
    ) {}

    /** Quem perdeu o direito continua a ver a sua ligação, para a poder desligar. */
    public function show(Request $request): Response
    {
        $user = $this->user($request);
        $connection = AiPersonalConnection::currentFor($user);
        $entitled = $this->mayUse();

        // Todas as chaves desligadas ou substituídas há pouco continuam a existir no fornecedor.
        $previous = AiPersonalConnection::query()->ownedBy($user)
            ->where('status', AiPersonalConnection::REVOKED)
            ->where('revoked_at', '>=', now()->subDays(AiPersonalConnection::OLD_KEY_DAYS))
            ->when($connection !== null, fn ($query) => $query->where('credential_fingerprint', '!=', $connection->credential_fingerprint))
            ->latest('id')
            ->get()
            ->unique('credential_fingerprint')
            ->values();

        abort_unless($entitled || $connection !== null || $previous->isNotEmpty(), 403, __('O seu plano não inclui a ligação pessoal a um fornecedor de IA.'));

        // Numa sessão de apoio técnico não se vê o histórico nem a impressão da chave.
        $support = $request->session()->has('impersonator_id');

        if ($connection !== null) {
            Gate::authorize('view', $connection);
        }

        return Inertia::render('settings/Ai', [
            'entitled' => $entitled,
            'connection' => $connection === null ? null : [
                'status' => $connection->status,
                'hint' => $connection->credential_hint,
                'connectedAt' => $connection->connected_at->toIso8601String(),
                'lastVerifiedAt' => $connection->last_verified_at?->toIso8601String(),
                'defaultModel' => $connection->default_model,
                'isDefaultFunding' => $connection->is_default_funding,
                'monthlyCapUsd' => $connection->personal_monthly_cap_micros === null ? null : $connection->personal_monthly_cap_micros / 1_000_000,
                'keyPageUrl' => $support ? null : OpenRouterEndpoints::KEY_PAGE.$connection->credential_fingerprint,
            ],
            'models' => collect($this->personal->models())->map(fn (array $model, string $id): array => ['id' => $id, 'label' => $model['label']])->values(),
            'verification' => $request->session()->get(self::VERIFICATION),
            'previousKeys' => $support ? [] : $previous->map(fn (AiPersonalConnection $old): array => [
                'hint' => $old->credential_hint,
                'keyPageUrl' => OpenRouterEndpoints::KEY_PAGE.$old->credential_fingerprint,
            ]),
            'orphanKeyUrl' => $support ? null : $request->session()->get(self::ORPHAN_KEY),
            'history' => $support ? [] : AiUsageEvent::query()
                ->where('user_id', $user->getKey())
                ->where('funding_source', AiUsageEvent::FUNDING_PERSONAL)
                ->latest('id')
                ->limit(20)
                ->get()
                ->map(fn (AiUsageEvent $event): array => [
                    'at' => $event->created_at->toIso8601String(),
                    'feature' => $event->use_case->label(),
                    'model' => $event->model,
                    'status' => $event->status,
                    'costUsd' => $event->reported_cost_micros === null ? null : $event->reported_cost_micros / 1_000_000,
                ]),
        ]);
    }

    public function connect(Request $request): HttpResponse
    {
        $user = $this->user($request);
        $callback = route('settings.ai.openrouter.callback');

        // O regresso só por HTTPS fora do ambiente local.
        abort_if(app()->isProduction() && ! str_starts_with($callback, 'https://'), 500);

        return Inertia::location($this->authorization->start($request->session(), $user, $callback));
    }

    public function callback(Request $request): RedirectResponse
    {
        $user = $this->user($request);

        try {
            $verifier = $this->authorization->consume($request->session(), $user, $request->query('state'));
            $code = $request->query('code');

            if (! is_string($code) || $code === '') {
                throw PersonalConnectionFailed::cancelled();
            }

            $this->connections->connect($user, $code, $verifier);
        } catch (PersonalConnectionFailed $exception) {
            if ($exception->keyPageUrl !== null) {
                $request->session()->flash(self::ORPHAN_KEY, $exception->keyPageUrl);
            }

            return $this->back('error', $exception->getMessage());
        }

        return $this->back('success', __('Conta ligada. Escolha quando a quer usar.'));
    }

    public function verify(Request $request): RedirectResponse
    {
        $user = $this->user($request);
        $connection = $this->current($user);
        Gate::authorize('update', $connection);

        try {
            $result = $this->connections->verify($user, $connection);
        } catch (PersonalConnectionFailed $exception) {
            return $this->back('error', $exception->getMessage());
        }

        $request->session()->flash(self::VERIFICATION, $result);

        return $this->back('success', __('Ligação verificada, sem consumo.'));
    }

    public function preferences(UpdateAiPreferencesRequest $request): RedirectResponse
    {
        $connection = $this->current($this->user($request));
        Gate::authorize('update', $connection);

        // Sem o direito, ou com o interruptor desligado, só se pode deixar de pagar por omissão.
        if (! $this->mayUse()) {
            abort_if($request->boolean('is_default_funding'), 403);
            $changes = ['is_default_funding' => false];
        } else {
            $cap = $request->validated('monthly_cap_usd');
            $changes = [
                'is_default_funding' => $request->boolean('is_default_funding'),
                'default_model' => $request->validated('default_model'),
                'personal_monthly_cap_micros' => $cap === null ? null : (int) round(((float) $cap) * 1_000_000),
                'catalogue_version' => $this->personal->catalogueVersion(),
            ];
        }

        AiPersonalConnection::query()->whereKey($connection->getKey())
            ->where('status', '!=', AiPersonalConnection::REVOKED)
            ->update($changes);

        return $this->back('success', __('Preferências guardadas.'));
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $this->connections->disconnect($this->user($request));

        return $this->back('success', __('Ligação desligada e chave apagada no Lapispro. Apague-a também na sua conta OpenRouter.'));
    }

    private function mayUse(): bool
    {
        return $this->personal->providerEnabled(AiPersonalConnection::PROVIDER_OPENROUTER)
            && $this->entitlements->allows(PersonalAi::MODULE);
    }

    private function current(User $user): AiPersonalConnection
    {
        return AiPersonalConnection::currentFor($user) ?? abort(404);
    }

    private function user(Request $request): User
    {
        // A credencial é do próprio: nada disto numa sessão de apoio técnico.
        abort_if(! $request->isMethodSafe() && $request->session()->has('impersonator_id'), 403);
        abort_if($request->routeIs('settings.ai.openrouter.callback') && $request->session()->has('impersonator_id'), 403);

        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function back(string $type, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);

        return to_route('settings.ai.show');
    }
}
