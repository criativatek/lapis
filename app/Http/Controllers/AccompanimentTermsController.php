<?php

namespace App\Http\Controllers;

use App\Actions\Accompaniments\UpdateAccompanimentTerms;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * As CONDIÇÕES de um acompanhamento — responsabilidade, início e fim previsto — depois de
 * criado (E13). Só lê e escreve estes três campos: o texto (finalidade e informação
 * partilhada) é de quem acompanha e tem a sua própria página, e quem atribui nunca o lê.
 * Quem pode: AccompanimentPolicy::updateTerms (404 aos outros).
 */
class AccompanimentTermsController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(
        protected CurrentOrganization $currentOrganization,
        protected UpdateAccompanimentTerms $terms,
    ) {}

    public function edit(Request $request, Accompaniment $accompaniment): Response
    {
        Gate::authorize('updateTerms', $accompaniment);

        /** @var User $user */
        $user = $request->user();

        return Inertia::render('accompaniment/Terms', [
            'accompaniment' => [
                'ulid' => $accompaniment->ulid,
                'responsibilities' => $accompaniment->responsibilityValues(),
                'starts_on' => $accompaniment->starts_on->toDateString(),
                'ends_on' => $accompaniment->ends_on?->toDateString(),
            ],
            'responsibilities' => AccompanimentResponsibility::options(),
            'area' => [
                'organization' => Gate::forUser($user)->allows('viewOrganizationAssignments', [Accompaniment::class, $this->currentOrganization->get()]),
            ],
        ]);
    }

    public function update(Request $request, Accompaniment $accompaniment): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        Gate::authorize('updateTerms', $accompaniment);

        $validated = $request->validate([
            // A LISTA de responsabilidades (uma ou mais). A chave antiga `responsibility` continua
            // a ser aceite como lista de uma (páginas abertas antes da atualização).
            'responsibilities' => ['required_without:responsibility', 'nullable', 'array', 'min:1', 'max:'.count(AccompanimentResponsibility::cases())],
            'responsibilities.*' => ['distinct', Rule::enum(AccompanimentResponsibility::class)],
            'responsibility' => ['required_without:responsibilities', 'nullable', Rule::enum(AccompanimentResponsibility::class)],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
        ], ['responsibilities.required_without' => __('Escolha pelo menos uma responsabilidade.'), 'responsibilities.min' => __('Escolha pelo menos uma responsabilidade.')]);

        /** @var User $user */
        $user = $request->user();
        $this->terms->update($accompaniment, $user, $validated);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Condições do acompanhamento atualizadas.']);

        return back();
    }
}
