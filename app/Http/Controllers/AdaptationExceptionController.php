<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\AdaptationExceptionOutcome;
use App\Models\AssessmentAdaptationException;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\User;
use App\Services\Interventions\AdaptationExceptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * A exceção à aplicação de uma adaptação, para UM aluno num elemento (AdaptationExceptions). Uma
 * só rota regista, corrige e retira: sem `outcome`, retira-se. Escreve quem avalia a turma.
 * Numa sessão de suporte técnico recusa com 403 (RefusesDuringImpersonation).
 */
class AdaptationExceptionController extends Controller
{
    use RefusesDuringImpersonation;

    public function update(Request $request, Instrument $instrument, Enrollment $enrollment, AdaptationExceptions $exceptions): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        Gate::authorize('assess', $instrument->schoolClass);
        // Um ulid de outra turma é um 404: confirmar que existe já seria dizer demais.
        abort_unless((int) $enrollment->class_id === (int) $instrument->class_id, 404);
        abort_if($instrument->status === InstrumentStatus::Cancelled, 403, __('Este elemento de avaliação está anulado — reverta a anulação antes de registar uma exceção.'));

        $data = $request->validate([
            'measure' => ['required', 'string', 'max:26'],
            'code' => ['required', 'string', 'max:64', function (string $attribute, mixed $value, callable $fail): void {
                if (! AssessmentAdaptationException::isAdaptationCode((string) $value)) {
                    $fail(__('Adaptação inválida.'));
                }
            }],
            'outcome' => ['nullable', Rule::enum(AdaptationExceptionOutcome::class)],
            'note' => ['nullable', 'string', 'max:'.AssessmentAdaptationException::NOTE_MAX_LENGTH],
            'lock_version' => ['required', 'integer', 'min:0'],
        ]);

        $note = trim((string) ($data['note'] ?? ''));
        /** @var User $user */
        $user = $request->user();
        $outcome = ($data['outcome'] ?? null) === null ? null : AdaptationExceptionOutcome::from($data['outcome']);

        $action = $exceptions->write($instrument, $enrollment, $data['measure'], $data['code'], $outcome, $note === '' ? null : $note, (int) $data['lock_version'], $user);

        if ($action !== null) {
            Inertia::flash('toast', ['type' => 'success', 'message' => $action === 'deleted' ? __('Exceção retirada.') : __('Exceção guardada.')]);
        }

        return back();
    }
}
