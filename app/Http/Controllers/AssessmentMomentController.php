<?php

namespace App\Http\Controllers;

use App\Models\AssessmentMoment;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Assessment\Moments\AnnulAssessmentMoment;
use App\Services\Assessment\Moments\RectifyAssessmentMoment;
use App\Support\Assessment\AssessmentMomentException;
use App\Support\Assessment\EvaluationSheetException;
use App\Support\Assessment\InterimAssessmentException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Retificar ou anular um momento histórico da avaliação.
 *
 * Só escreve: a consulta dos momentos vive no histórico da Pauta e nas páginas
 * das avaliações intercalares, e não há aqui nenhum ecrã novo (product-direction
 * §3.5). A retificação nunca edita nada — cria a versão seguinte
 * (RectifyAssessmentMoment); a anulação não apaga nada (AnnulAssessmentMoment).
 *
 * QUEM PODE: o professor responsável pela avaliação — quem leciona a turma —,
 * e não necessariamente quem a consolidou, mas nunca um observador (`manageAssessmentMoments`).
 */
class AssessmentMomentController extends Controller
{
    public function __construct(
        protected RectifyAssessmentMoment $rectifier,
        protected AnnulAssessmentMoment $annuller,
    ) {}

    public function rectify(Request $request, SchoolClass $class, AssessmentMoment $moment): RedirectResponse
    {
        Gate::authorize('manageAssessmentMoments', $class);

        // Um momento de outra turma não é desta, mesmo dentro da mesma
        // organização: sem isto o ulid do URL é um IDOR entre colegas.
        abort_unless((int) $moment->class_id === (int) $class->id, 404);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ], [], ['reason' => 'motivo da retificação']);

        try {
            $this->rectifier->rectify($moment, $this->user($request), $validated['reason']);
        } catch (AssessmentMomentException $exception) {
            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
        } catch (EvaluationSheetException|InterimAssessmentException $exception) {
            // Por exemplo, a data de referência deixou de caber no período.
            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Momento retificado. A versão anterior foi preservada.']);

        return back();
    }

    public function annul(Request $request, SchoolClass $class, AssessmentMoment $moment): RedirectResponse
    {
        Gate::authorize('manageAssessmentMoments', $class);

        abort_unless((int) $moment->class_id === (int) $class->id, 404);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ], [], ['reason' => 'motivo da anulação']);

        try {
            $this->annuller->annul($moment, $this->user($request), $validated['reason']);
        } catch (AssessmentMomentException $exception) {
            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Momento anulado. Nada foi apagado: continua consultável.']);

        return back();
    }

    protected function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
