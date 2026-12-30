<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\Instrument;
use App\Models\MaterialShare;
use App\Models\User;
use App\Support\Sharing\InstrumentSharing;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * «Partilhar com um colega» na página de um elemento de avaliação, e retirar a partilha.
 *
 * Partilha quem pode partilhar a estrutura do elemento (SchoolClassPolicy::shareStructure), com
 * membros nomeados da MESMA organização. Os destinatários resolvem-se pelos membros da
 * organização atual — nunca por `exists:` — e um id de fora dá 422 sem dizer porquê.
 * Uma sessão de suporte não partilha nem retira: ficaria em nome da pessoa.
 */
class InstrumentShareController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(
        private readonly InstrumentSharing $sharing,
        private readonly CurrentOrganization $tenancy,
    ) {}

    public function store(Request $request, Instrument $instrument): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        Gate::authorize('shareStructure', $instrument->schoolClass);

        $organization = $this->tenancy->get();
        abort_if($organization->isPersonal(), 404);

        $validated = $request->validate([
            'recipients' => ['required', 'array', 'min:1', 'max:'.InstrumentSharing::MAX_RECIPIENTS],
            'recipients.*' => ['required', 'integer', 'distinct'],
        ], [
            'recipients.required' => __('Escolha pelo menos um colega.'),
            'recipients.min' => __('Escolha pelo menos um colega.'),
            'recipients.max' => __('Escolha no máximo :max colegas de cada vez.'),
        ]);

        $user = $this->user($request);
        $ids = array_values(array_unique(array_map('intval', $validated['recipients'])));
        $recipients = $this->sharing->colleaguesOf($user, $organization)->whereIn('id', $ids)->values();

        if ($recipients->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'recipients' => __('Só é possível partilhar com colegas desta escola.'),
            ]);
        }

        $shared = $this->sharing->share($user, $instrument, $recipients);

        Inertia::flash('toast', ['type' => 'success', 'message' => match (true) {
            $shared === 0 => __('Já estava partilhado com os colegas escolhidos.'),
            $shared === 1 => __('Partilhado com 1 colega. Só a estrutura foi partilhada.'),
            default => __('Partilhado com :count colegas. Só a estrutura foi partilhada.', ['count' => $shared]),
        }]);

        return back();
    }

    public function destroy(Request $request, Instrument $instrument, string $share): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        Gate::authorize('shareStructure', $instrument->schoolClass);

        $record = MaterialShare::query()
            ->ofInstruments()
            ->active()
            ->where('material_id', $instrument->getKey())
            ->where('ulid', $share)
            ->first();

        abort_if($record === null, 404);

        $this->sharing->revoke($this->user($request), $record);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Partilha retirada. As cópias que o colega já fez continuam a ser dele.')]);

        return back();
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
