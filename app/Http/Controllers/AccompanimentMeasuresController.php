<?php

namespace App\Http\Controllers;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\User;
use App\Services\Accompaniment\AccompaniedMeasures;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Acompanhamento → Medidas e adaptações»: só leitura. As medidas ativas e as
 * adaptações à avaliação dos alunos que o utilizador acompanha HOJE, agrupadas
 * por aluno, com o que a tabela de leitura permite (designação, nível, estado e
 * datas). Nada se escreve aqui: as medidas continuam a viver em «Estratégias e
 * Medidas», nas turmas.
 */
class AccompanimentMeasuresController extends Controller
{
    public function __construct(
        protected CurrentOrganization $currentOrganization,
        protected AccompaniedMeasures $measures,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Accompaniment::class);

        /** @var User $user */
        $user = $request->user();
        $organization = $this->currentOrganization->get();

        $accompaniments = Accompaniment::query()
            ->current()
            ->forProfessional($user)
            ->with('student.identity')
            // LIMITADA, como a lista própria: as identidades só se decifram para quem tem medidas.
            ->limit(AccompanimentController::MAX_ROWS)
            ->get()
            ->unique('student_id')
            ->values();

        $byStudent = $this->measures->forStudents($accompaniments->pluck('student_id')->map(fn ($id): int => (int) $id)->values()->all(), $user);

        $groups = $accompaniments
            ->filter(fn (Accompaniment $accompaniment): bool => ! empty($byStudent[(int) $accompaniment->student_id]))
            ->map(fn (Accompaniment $accompaniment): array => [
                'student_ulid' => $accompaniment->student->ulid,
                'identification' => $accompaniment->student->identificationLabel(),
                'measures' => $byStudent[(int) $accompaniment->student_id],
            ])
            ->values()
            ->all();

        return Inertia::render('accompaniment/Measures', [
            'groups' => $groups,
            'withoutMeasures' => $accompaniments->count() - count($groups),
            'area' => [
                'organization' => $this->mayManage($user, $organization),
            ],
        ]);
    }

    private function mayManage(User $user, Organization $organization): bool
    {
        return Gate::forUser($user)->allows('viewOrganizationAssignments', [Accompaniment::class, $organization]);
    }
}
