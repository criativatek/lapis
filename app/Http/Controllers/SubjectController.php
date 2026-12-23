<?php

namespace App\Http\Controllers;

use App\Http\Requests\SubjectRequest;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Services\SubjectCodeGenerator;
use App\Services\SubjectUsage;
use App\Support\Help\HelpArticle;
use App\Support\Help\HelpCenter;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class SubjectController extends Controller
{
    public function index(Request $request, SubjectUsage $usage, HelpCenter $helpCenter): Response
    {
        Gate::authorize('viewAny', Subject::class);

        $subjects = Subject::query()->forSchool()->orderBy('name')->get();
        $inUse = $usage->idsInUse(array_values(array_map(intval(...), $subjects->modelKeys())));

        return Inertia::render('subjects/Index', [
            'subjects' => $subjects->map(fn (Subject $subject) => [
                'ulid' => $subject->ulid,
                'name' => $subject->name,
                'code' => $subject->code,
                // Apresentação: diz antes do clique que não se pode eliminar.
                // Quem recusa é destroy(), que volta a perguntar.
                'in_use' => in_array($subject->getKey(), $inUse, true),
            ]),
            // A member still reads the catalogue every class depends on; only
            // the organization's owner manages it (Fatia 1).
            'canManage' => Gate::allows('create', Subject::class),
            // «Criar a primeira turma →»: só enquanto o professor não tem nenhuma e pode criá-la.
            'canCreateClass' => Gate::allows('create', SchoolClass::class),
            'hasClasses' => SchoolClass::query()->inSchool()->whereHas('teachers', fn ($query) => $query->whereKey($request->user()?->getKey()))->exists(),
            // «Precisa de ajuda?»: o artigo «Gerir disciplinas», já escrito para este ecrã.
            'helpArticles' => $helpCenter->forContext('subjects.index')
                ->map(fn (HelpArticle $article): array => $article->toArray())
                ->values()
                ->all(),
        ]);
    }

    public function store(SubjectRequest $request, SubjectCodeGenerator $codes): RedirectResponse
    {
        Gate::authorize('create', Subject::class);

        $this->saveWithCode($request, $codes, null, fn (array $data) => Subject::create($data));

        return to_route('subjects.index');
    }

    public function update(SubjectRequest $request, Subject $subject, SubjectCodeGenerator $codes): RedirectResponse
    {
        Gate::authorize('update', $subject);
        $this->abortUnlessSchoolSubject($subject);

        $this->saveWithCode($request, $codes, $subject, fn (array $data) => $subject->update($data));

        return to_route('subjects.index');
    }

    public function destroy(Subject $subject, SubjectUsage $usage): RedirectResponse
    {
        Gate::authorize('delete', $subject);
        $this->abortUnlessSchoolSubject($subject);

        $blocking = $usage->blocking($subject);

        if ($blocking !== []) {
            // Um redirecionamento com toast, como as outras recusas de negócio
            // (§ EnrollmentController::destroy) — nunca o 500 da chave
            // estrangeira, e nunca uma cascata.
            Inertia::flash('toast', ['type' => 'error', 'message' => $usage->explain($subject->name, $blocking)]);

            return back();
        }

        try {
            DB::transaction(fn () => $subject->delete());
        } catch (QueryException) {
            // Passou a estar em uso entre a verificação e o DELETE.
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => "Não é possível eliminar a disciplina {$subject->name} porque está a ser utilizada. Nenhum dado foi alterado.",
            ]);

            return back();
        }

        return to_route('subjects.index');
    }

    /**
     * O catálogo da escola só gere as disciplinas que lista (`forSchool`): uma usada só por unidades do
     * Ensino Superior gere-se lá, e renomeá-la daqui mudaria o nome mostrado na UC (revisão #382).
     */
    private function abortUnlessSchoolSubject(Subject $subject): void
    {
        abort_unless(Subject::query()->forSchool()->whereKey($subject->getKey())->exists(), 404);
    }

    /**
     * O código é opcional: se vier vazio (ao criar, ou quando o professor o limpa
     * ao editar) gera-se a partir do nome. Um código escrito mantém-se como está,
     * e editar sem o mudar não o toca. Dois pedidos em simultâneo podem escolher
     * o mesmo código gerado: a base de dados recusa o segundo e volta-se a gerar.
     *
     * @param  \Closure(array<string, mixed>): mixed  $save
     */
    private function saveWithCode(SubjectRequest $request, SubjectCodeGenerator $codes, ?Subject $subject, \Closure $save): void
    {
        /** @var array{name: string, code?: string|null} $data */
        $data = $request->validated();

        if (filled($data['code'] ?? null)) {
            $save($data);

            return;
        }

        for ($attempt = 1; ; $attempt++) {
            $data['code'] = $codes->for($data['name'], $subject);

            try {
                $save($data);

                return;
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= 3) {
                    throw $exception;
                }
            }
        }
    }
}
