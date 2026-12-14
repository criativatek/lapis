<?php

namespace App\Http\Controllers;

use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Interventions\ElementAdaptations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * AS ADAPTAÇÕES, PEDIDAS AO PREPARAR UM ELEMENTO DE AVALIAÇÃO (docs/domain-model.md §10.1).
 *
 *  - `index`: a leitura para a data que o professor tem no formulário, antes de gravar. JSON,
 *    porque uma visita Inertia deitaria fora o que está a ser escrito;
 *  - `sheet`: a folha de preparação, um documento próprio e pedido de propósito. Leva nome,
 *    número e designação; «Como se avalia» só com `?como=1`, e sem isso o texto nem sai do
 *    servidor. Nada se guarda.
 *
 * Quem a lê é quem leciona a turma (SchoolClassPolicy): preparar pede `assess`; a folha lê-a
 * também um observador, que já lê o aviso na grelha, sem ações.
 */
class InstrumentAdaptationsController extends Controller
{
    public function __construct(private readonly ElementAdaptations $adaptations) {}

    public function index(Request $request, SchoolClass $class): JsonResponse
    {
        Gate::authorize('assess', $class);

        $validated = $request->validate([
            'data' => ['required', 'date_format:Y-m-d'],
            'elemento' => ['nullable', 'string'],
        ]);

        $instrument = ($validated['elemento'] ?? null) === null
            ? null
            : $class->instruments()->where('ulid', $validated['elemento'])->firstOrFail();

        $reading = $this->adaptations->read($class, Carbon::parse($validated['data']), $this->user($request), $instrument);

        return response()->json(['adaptations' => $reading['payload'] ?? null])
            // Dados de alunos: nunca ficam na cache do browser.
            ->header('Cache-Control', 'no-store, private');
    }

    public function sheet(Request $request, Instrument $instrument): Response
    {
        $class = $instrument->schoolClass;
        Gate::authorize('view', $class);
        abort_if($instrument->status === InstrumentStatus::Cancelled, 404);

        $withHow = $request->boolean('como');
        $reading = $this->adaptations->read($class, $instrument->applied_on, $this->user($request), withHow: true);
        $groups = $reading['payload']['by_adaptation'] ?? [];

        return Inertia::render('instruments/PreparationSheet', [
            'instrument' => [
                'ulid' => $instrument->ulid,
                'title' => $instrument->title,
                'applied_on' => $instrument->applied_on->toDateString(),
                'class_label' => $class->label,
                'subject' => $class->subject->name,
                'is_draft' => $instrument->status === InstrumentStatus::Draft,
            ],
            'adaptations' => $withHow ? $groups : array_map($this->withoutHow(...), $groups),
            // Existe texto para juntar? A opção só se oferece quando serve para alguma coisa.
            'has_how' => collect($groups)->contains(fn (array $group): bool => $group['how'] !== []
                || collect($group['students'])->contains(fn (array $student): bool => $student['how'] !== [])),
            'with_how' => $withHow,
            'can_print' => Gate::allows('assess', $class),
        ]);
    }

    /**
     * @param  array<string, mixed>  $group
     * @return array<string, mixed>
     */
    private function withoutHow(array $group): array
    {
        return [
            ...$group,
            'how' => [],
            'students' => array_map(fn (array $student): array => [...$student, 'how' => []], $group['students']),
        ];
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
