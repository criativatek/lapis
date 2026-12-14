<?php

namespace App\Http\Controllers;

use App\Models\Domain;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Assessment\ReassociateClassDomains;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Associar, de uma só vez, os elementos de avaliação de uma turma aos domínios do
 * perfil em vigor (decisão 9.6): ver o impacto nas propostas abertas e confirmar
 * com um motivo. A mesma permissão de aplicar um perfil — quem pode mudar o perfil
 * da turma pode dizer a que domínios os seus elementos passam.
 */
class ClassDomainReassociationController extends Controller
{
    public function __construct(protected ReassociateClassDomains $reassociator) {}

    public function create(Request $request, SchoolClass $class): Response
    {
        Gate::authorize('applyProfileVersion', $class);

        $state = $this->reassociator->state($class);
        $preview = null;
        $map = $request->query('map');

        if (is_array($map) && $map !== []) {
            $preview = $this->reassociator->preview($class, $this->mappingFromUlids($state, $map));
        }

        return Inertia::render('classes/DomainReassociation', [
            'schoolClass' => ['ulid' => $class->ulid, 'label' => $class->label, 'subject' => $class->subject->name],
            'profileName' => $class->profileVersion?->profile?->name,
            'profileVersionNumber' => $class->profileVersion?->version_number,
            'state' => $state,
            'preview' => $preview,
            // O que o professor escolheu ao pedir o impacto: a página só deixa confirmar o que viu.
            'chosen' => is_array($map) ? $map : null,
        ]);
    }

    public function store(Request $request, SchoolClass $class): RedirectResponse
    {
        Gate::authorize('applyProfileVersion', $class);

        $data = $request->validate([
            'mapping' => ['required', 'array'],
            'mapping.*' => ['nullable', 'string'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ], [], ['mapping' => 'domínios', 'reason' => 'motivo']);

        $state = $this->reassociator->state($class);

        // Acesso técnico (ADR-0014): quem confirma é o administrador, em nome do
        // professor que a sessão representa. Decide-se aqui, na borda HTTP.
        $representedTeacher = $this->user();
        $impersonatorId = $request->session()->get('impersonator_id');
        $impersonator = $impersonatorId === null || (int) $impersonatorId === (int) $representedTeacher->getKey()
            ? null
            : User::query()->whereKey($impersonatorId)->first();

        try {
            $record = $this->reassociator->apply(
                $class,
                $this->mappingFromUlids($state, $data['mapping']),
                $data['reason'],
                $impersonator ?? $representedTeacher,
                $impersonator === null ? null : $representedTeacher,
            );
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        $questions = count(array_unique(array_column($record->allocations_before, 'instrument_item_id')));
        $affected = $record->affected_enrollment_count;

        Inertia::flash('toast', ['type' => 'success', 'message' => __(
            'Elementos associados aos domínios do perfil atual: :questions :questionsWord reassociadas, :affected :students com a proposta alterada.',
            [
                'questions' => $questions,
                'questionsWord' => $questions === 1 ? __('pergunta') : __('perguntas'),
                'affected' => $affected,
                'students' => $affected === 1 ? __('aluno') : __('alunos'),
            ],
        )]);

        return redirect()->route('classes.show', $class);
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<int|string, mixed>  $map  domínio de origem (ulid) => domínio de destino (ulid) ou vazio
     * @return array<int, int|null>
     *
     * @throws ValidationException
     */
    protected function mappingFromUlids(array $state, array $map): array
    {
        $ulids = [];
        foreach ($map as $origin => $target) {
            $ulids[] = (string) $origin;
            if (is_string($target) && $target !== '') {
                $ulids[] = $target;
            }
        }

        // Pelo âmbito da organização: um domínio de outra organização não se
        // encontra, nunca se converte numa chave primária.
        /** @var array<string, int> $ids */
        $ids = Domain::query()->whereIn('ulid', $ulids)->pluck('id', 'ulid')->map(fn ($id): int => (int) $id)->all();

        $mapping = [];
        foreach ($map as $origin => $target) {
            $targetUlid = is_string($target) && $target !== '' ? $target : null;

            if (! isset($ids[(string) $origin]) || ($targetUlid !== null && ! isset($ids[$targetUlid]))) {
                throw ValidationException::withMessages(['mapping' => __('Domínio inválido.')]);
            }

            $mapping[$ids[(string) $origin]] = $targetUlid === null ? null : $ids[$targetUlid];
        }

        return $mapping;
    }

    protected function user(): User
    {
        /** @var User $user */
        $user = request()->user();

        return $user;
    }
}
