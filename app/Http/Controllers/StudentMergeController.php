<?php

namespace App\Http\Controllers;

use App\Actions\Students\MergeRedundantEmptyStudents;
use App\Actions\Students\MergeStudents;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\Student;
use App\Models\StudentDistinction;
use App\Services\Students\FindPossibleDuplicateStudents;
use App\Services\Students\FindRedundantEmptyStudents;
use App\Services\Students\PlanStudentMerge;
use App\Services\Students\StudentMergeRefused;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Possíveis alunos duplicados» (docs/domain-model.md §10.25): a lista de pares que podem ser a
 * mesma pessoa, a escolha manual de outros dois, a revisão lado a lado e a união.
 *
 * SÓ QUEM PODE UNIR (StudentPolicy::merge: o dono da conta pessoal, o responsável da instituição),
 * e 404 a todos os outros. FORA do módulo `students`: serve quem só usa Educação Especial e
 * Inclusão e nunca abriu o diretório.
 *
 * NADA SE UNE SOZINHO. A lista sugere; a revisão mostra o impacto; a união só corre com o botão
 * «Unir os dois registos» e com a assinatura do estado que o utilizador reviu — o servidor
 * recalcula-o e recusa se mudou (MergeStudents).
 *
 * Os dois registos vão em `keep` e `absorb` (ulids), nunca em segmentos de rota; resolvem-se
 * pelo âmbito da organização, por isso um aluno de outra organização é 404.
 */
class StudentMergeController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(
        protected CurrentOrganization $currentOrganization,
        protected FindPossibleDuplicateStudents $finder,
        protected PlanStudentMerge $planner,
        protected MergeStudents $merger,
        protected FindRedundantEmptyStudents $redundant,
        protected MergeRedundantEmptyStudents $mergeRedundant,
    ) {}

    public function index(Request $request): Response
    {
        // Em acesso técnico, nem a lista nem a revisão: os cartões e o plano contam e mostram
        // alunos que só existem pela Educação Especial e Inclusão (área reservada), e unir já é
        // recusado.
        $this->refuseDuringImpersonation($request);
        Gate::authorize('merge', Student::class);

        $organizationId = (int) $this->currentOrganization->id();
        $term = trim((string) $request->query('q', ''));

        return Inertia::render('students/Duplicates', [
            'q' => $term,
            'results' => $term === '' ? [] : $this->finder->search($organizationId, $term),
            // Fichas sem turma nem dados, repetidas de uma com turma: regularizam-se de uma vez,
            // com confirmação. Diferida, como a lista de pares.
            'redundant' => Inertia::defer(function () use ($organizationId): array {
                $found = $this->redundant->find($organizationId);

                return [
                    'items' => $this->redundant->present($organizationId, $found['items']),
                    'truncated' => $found['truncated'],
                    'limit' => FindRedundantEmptyStudents::MAX_ITEMS,
                    'excluded' => $found['excluded'],
                    // Só ulids da organização corrente, e só nesta página (Gate 'merge' acima).
                    'waiting' => $this->redundant->ulids($organizationId, $found['waiting']),
                ];
            }),
            // Diferida: percorre os nomes da organização, e a página abre sem esperar por isso.
            'duplicates' => Inertia::defer(function () use ($organizationId): array {
                $found = $this->finder->find($organizationId);

                return [
                    'pairs' => $this->finder->present($organizationId, $found['pairs']),
                    'truncated' => $found['truncated'],
                ];
            }),
        ]);
    }

    public function review(Request $request): Response
    {
        $this->refuseDuringImpersonation($request);
        Gate::authorize('merge', Student::class);

        [$kept, $absorbed] = $this->resolvePair($request->query('keep'), $request->query('absorb'));

        return Inertia::render('students/MergeReview', [
            'plan' => $this->planner->plan($kept, $absorbed)->toArray(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        Gate::authorize('merge', Student::class);

        $validated = $request->validate([
            'keep' => ['required', 'string', 'size:26'],
            'absorb' => ['required', 'string', 'size:26'],
            'name_from' => ['required', 'in:kept,absorbed'],
            // Só são obrigatórias quando os dois registos têm valores diferentes: a união recusa sem elas.
            'process_number_from' => ['nullable', 'in:kept,absorbed'],
            'birth_date_from' => ['nullable', 'in:kept,absorbed'],
            'photo_from' => ['nullable', 'in:kept,absorbed'],
            'signature' => ['required', 'string', 'size:64'],
            'confirmed' => ['accepted'],
        ]);

        [$kept, $absorbed] = $this->resolvePair($validated['keep'], $validated['absorb']);

        try {
            $this->merger->execute($request->user(), $kept, $absorbed, $validated['name_from'], $validated['signature'], array_filter([
                'process_number' => $validated['process_number_from'] ?? null,
                'birth_date' => $validated['birth_date_from'] ?? null,
                'photo' => $validated['photo_from'] ?? null,
            ]));
        } catch (StudentMergeRefused $refusal) {
            return redirect()
                ->route('students.duplicates.review', ['keep' => $kept->ulid, 'absorb' => $absorbed->ulid])
                ->withErrors(['merge' => $refusal->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Os dois registos foram unidos num só aluno.']);

        return redirect()->route('students.duplicates.index');
    }

    /**
     * «Registos repetidos sem turma nem dados»: une cada ficha selecionada na sua gémea com turma.
     * O servidor volta a verificar tudo, ficha a ficha, e diz quantas uniu e quantas saltou.
     */
    public function regularize(Request $request): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        Gate::authorize('merge', Student::class);

        $validated = $request->validate([
            'students' => ['required', 'array', 'min:1', 'max:'.FindRedundantEmptyStudents::MAX_ITEMS],
            'students.*' => ['required', 'string', 'size:26'],
            'confirmed' => ['accepted'],
        ]);

        $result = $this->mergeRedundant->execute($request->user(), (int) $this->currentOrganization->id(), $validated['students']);

        $message = $result['merged'] === 1 ? 'Foi unido 1 registo repetido.' : "Foram unidos {$result['merged']} registos repetidos.";

        if ($result['skipped'] > 0) {
            $message .= $result['skipped'] === 1
                ? ' 1 foi saltado porque já não cumpria as condições; reveja-o na lista.'
                : " {$result['skipped']} foram saltados porque já não cumpriam as condições; reveja-os na lista.";
        }

        Inertia::flash('toast', ['type' => $result['merged'] > 0 ? 'success' : 'warning', 'message' => $message]);

        return redirect()->route('students.duplicates.index');
    }

    /** «São alunos diferentes»: o par deixa de ser sugerido. */
    public function distinct(Request $request): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        Gate::authorize('merge', Student::class);

        $validated = $request->validate([
            'keep' => ['required', 'string', 'size:26'],
            'absorb' => ['required', 'string', 'size:26'],
        ]);

        [$first, $second] = $this->resolvePair($validated['keep'], $validated['absorb']);
        [$low, $high] = StudentDistinction::orderedPair((int) $first->getKey(), (int) $second->getKey());

        StudentDistinction::query()->firstOrCreate(
            ['student_low_id' => $low, 'student_high_id' => $high],
            ['created_by' => $request->user()->getKey()],
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Guardado: estes dois registos deixam de ser sugeridos.']);

        return redirect()->route('students.duplicates.index');
    }

    /**
     * @return array{Student, Student}
     */
    protected function resolvePair(mixed $keep, mixed $absorb): array
    {
        abort_unless(is_string($keep) && is_string($absorb) && $keep !== $absorb, 404);

        $kept = Student::query()->where('ulid', $keep)->firstOrFail();
        $absorbed = Student::query()->where('ulid', $absorb)->firstOrFail();

        return [$kept, $absorbed];
    }
}
