<?php

namespace App\Http\Middleware;

use App\Http\Middleware\Concerns\ChecksSafeHttpMethod;
use App\Support\Entitlements\AccessState;
use App\Support\Entitlements\Entitlements;
use App\Support\Entitlements\ExperimentalCapabilities;
use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreaRequestState;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use App\Support\HigherEducation\Activation;
use App\Support\HigherEducation\RestrictedConclusion;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks a route whose module the organization is not entitled to, and — new
 * in §Lote 2 — restricts a `ReadOnly` module (a paused subscription, §9 of the
 * Entitlements brief) to safe HTTP methods only.
 *
 * Declared per route — `->middleware('module:agenda')` — rather than through a
 * central route-name → module map. A map has to be kept in sync by hand and
 * silently stops gating a route the day someone renames it; the requirement
 * sitting on the route itself cannot drift away from it.
 *
 * `ReadOnly` never bypasses anything else. Tenancy (global scopes), policies
 * and every other authorization layer still run exactly as before — this
 * only adds the read/write distinction on top of the existing entitlement
 * gate.
 */
class RequireModule
{
    use ChecksSafeHttpMethod;

    public function __construct(protected Entitlements $entitlements) {}

    public function handle(Request $request, Closure $next, string $module): Response
    {
        $state = $this->entitlements->accessState($module);

        if ($state === AccessState::Locked) {
            // Nenhum plano dá uma capacidade experimental: convidar a mudar de plano seria falso.
            $experimental = in_array($module, ExperimentalCapabilities::KEYS, true);

            // A page visit from the app gets a real page — still a 403. Inertia
            // renders an Inertia response whatever its status, but shows a plain
            // HTML error inside its technical modal, which is what a teacher
            // following a link used to see. A plan boundary is a business
            // situation, not a malfunction. Writes and JSON keep the bare abort:
            // they are never a link someone followed.
            if ($this->requestIsSafe($request) && ! $request->expectsJson()) {
                return Inertia::render('ModuleUnavailable', [
                    'canManagePlan' => $request->user()?->ownsCurrentOrganization() ?? false,
                    'experimental' => $experimental,
                    ...$this->experimentalAreaRequest($request, $module),
                ])->toResponse($request)->setStatusCode(Response::HTTP_FORBIDDEN);
            }

            abort(403, $experimental
                ? __('Esta área está em fase experimental e o acesso é ativado caso a caso. Fale connosco.')
                : __('O seu plano não inclui este módulo.'));
        }

        if ($state === AccessState::ReadOnly && ! $this->requestIsSafe($request)) {
            if ($module === 'higher_education' && (Activation::selfActivated(app(CurrentOrganization::class)->get())
                || RestrictedConclusion::endedAt(app(CurrentOrganization::class)->get()) !== null)) {
                abort(403, __('A experimentação do ensino superior terminou ou a conta está suspensa: pode consultar e exportar, mas não alterar.'));
            }

            if (($area = ExperimentalAreas::find($module)) !== null && $area->endedFor(app(CurrentOrganization::class)->get())) {
                abort(403, __('A experimentação desta área terminou: pode consultar e exportar, mas não alterar.'));
            }

            abort(403, __('Este módulo está temporariamente só para consulta — a assinatura da organização está suspensa. Reative a assinatura para voltar a alterar dados.'));
        }

        return $next($request);
    }

    /**
     * Numa área experimental com a adesão ligada (`request` ou `self_service`), o ecrã diz se o
     * professor pode pedir ou ativar o acesso e em que estado está o pedido. Com a área em `off` (ou fora de uma área) não acrescenta
     * nada: as props ficam exatamente as de antes.
     *
     * @return array<string, mixed>
     */
    private function experimentalAreaRequest(Request $request, string $module): array
    {
        $area = ExperimentalAreas::find($module);
        $user = $request->user();

        if ($area === null || $user === null || ! in_array($area->activation(), [ExperimentalArea::REQUEST, ExperimentalArea::SELF_SERVICE], true)) {
            return [];
        }

        return ['experimentalArea' => app(ExperimentalAreaRequestState::class)->for(app(CurrentOrganization::class)->get(), $user, $area)];
    }
}
