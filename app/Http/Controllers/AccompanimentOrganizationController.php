<?php

namespace App\Http\Controllers;

use App\Models\Accompaniment;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Acompanhamentos da organização»: a vista de gestão do responsável de uma
 * instituição — QUEM acompanha QUEM, com que responsabilidade e entre que datas.
 *
 * SÓ AS ATRIBUIÇÕES. O responsável vê isto porque as gere; nunca a finalidade,
 * a informação partilhada nem o que se registe sob o acompanhamento. Um membro
 * que não é o responsável não tem esta página (403 da política).
 */
class AccompanimentOrganizationController extends Controller
{
    protected const PER_PAGE = 50;

    public function __construct(protected CurrentOrganization $currentOrganization) {}

    public function index(Request $request): Response
    {
        $organization = $this->currentOrganization->get();

        abort_unless(Gate::allows('viewOrganizationAssignments', [Accompaniment::class, $organization]), 403);

        $today = $organization->today()->toDateString();
        $filter = $request->query('estado') === 'terminados' ? 'terminados' : 'vigentes';

        $page = Accompaniment::query()
            ->when($filter === 'vigentes', fn ($query) => $query
                ->whereNull('ended_at')
                ->where(fn ($inner) => $inner->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today)))
            ->when($filter === 'terminados', fn ($query) => $query
                ->where(fn ($inner) => $inner->whereNotNull('ended_at')->orWhereDate('ends_on', '<', $today)))
            ->with(['student.identity', 'professional:id,name'])
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $page->through(fn (Accompaniment $accompaniment): array => [
            'ulid' => $accompaniment->ulid,
            'professional' => $accompaniment->professional->name,
            'identification' => $accompaniment->student->identificationLabel(),
            'responsibility_label' => $accompaniment->responsibility->label(),
            'starts_on' => $accompaniment->starts_on->toDateString(),
            'ends_on' => $accompaniment->ends_on?->toDateString(),
            'ended' => $accompaniment->ended_at !== null,
            'can_end' => $accompaniment->ended_at === null,
            'can_edit_terms' => $accompaniment->ended_at === null,
            // Reatribuir (continuidade, §10.19): terminar e criar para outro profissional.
            'can_reassign' => Gate::allows('reassign', $accompaniment),
        ]);

        return Inertia::render('accompaniment/Organization', [
            'accompaniments' => $page,
            'filter' => $filter,
            'area' => ['organization' => true],
        ]);
    }
}
