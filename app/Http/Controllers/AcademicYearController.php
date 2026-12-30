<?php

namespace App\Http\Controllers;

use App\Http\Requests\AcademicYearRequest;
use App\Models\AcademicCalendarExceptionType;
use App\Models\AcademicPeriodKind;
use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\EducationLevel;
use App\Models\Subject;
use App\Services\AcademicYearService;
use App\Services\Audit\AuditLog;
use App\Support\AcademicYears\AcademicYearValidationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class AcademicYearController extends Controller
{
    public function __construct(protected AcademicYearService $service, protected AuditLog $audit) {}

    public function index(): Response
    {
        Gate::authorize('viewAny', AcademicYear::class);

        return Inertia::render('academic-years/Index', [
            'academicYears' => AcademicYear::where('education_level', EducationLevel::School)->withCount('periods')
                ->orderByDesc('starts_on')
                ->get()
                ->map(fn (AcademicYear $year) => [
                    'ulid' => $year->ulid,
                    'label' => $year->label,
                    'starts_on' => $year->starts_on->toDateString(),
                    'ends_on' => $year->ends_on->toDateString(),
                    'status' => $year->status->value,
                    'status_label' => $year->status->label(),
                    'periods_count' => $year->periods_count,
                    'editable' => $year->isEditable(),
                ]),
            'statuses' => $this->statusOptions(),
            'periodKinds' => $this->periodKindOptions(),
            // A member reads and picks a year to work in; only the
            // organization's owner shapes the calendar itself (Fatia 1).
            'canManage' => Gate::allows('create', AcademicYear::class),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', AcademicYear::class);

        // SEM `exceptionTypes`: um ano que ainda não existe não pode ter
        // feriados — uma exceção pertence a um ano letivo, e o ano tem de estar
        // gravado antes de haver a que a agarrar. A secção «Feriados e
        // interrupções» vive só na página de edição, e o passo de criar um ano
        // voltou a ser o que era: a etiqueta, o estado, as datas e os períodos.
        return Inertia::render('academic-years/Create', [
            // Só os estados com que um ano pode nascer: rascunho ou ativo.
            'statuses' => $this->statusOptions(AcademicYearRequest::CREATION_STATUSES),
            'periodKinds' => $this->periodKindOptions(),
            'suggestion' => $this->suggestion(),
        ]);
    }

    public function store(AcademicYearRequest $request): RedirectResponse
    {
        Gate::authorize('create', AcademicYear::class);

        $year = $this->service->create(
            $request->safe()->except(['periods']),
            $request->validated('periods'),
        );

        $this->audit->record(
            'academic_year.created',
            $year,
            $request->user(),
            "Ano letivo criado — {$year->label}.",
            $this->yearProperties($year, count($request->validated('periods'))),
        );

        // O passo seguinte, dito uma vez e só enquanto fizer falta: sem disciplinas
        // não há turma. Um aviso (Inertia::flash, a sessão não chega à página) com
        // um botão para as disciplinas; desaparece sozinho assim que existirem.
        if (Gate::allows('create', Subject::class) && ! Subject::query()->forSchool()->exists()) {
            Inertia::flash('toast', [
                'type' => 'success',
                'message' => "Ano letivo {$year->label} guardado.",
                'action' => ['label' => 'Seguinte: disciplinas →', 'href' => route('subjects.index', absolute: false)],
            ]);
        }

        return to_route('academic-years.index');
    }

    public function edit(AcademicYear $academicYear): Response
    {
        Gate::authorize('view', $academicYear);

        return Inertia::render('academic-years/Edit', [
            'academicYear' => [
                'ulid' => $academicYear->ulid,
                'label' => $academicYear->label,
                'starts_on' => $academicYear->starts_on->toDateString(),
                'ends_on' => $academicYear->ends_on->toDateString(),
                'status' => $academicYear->status->value,
                'country_code' => $academicYear->country_code,
                'region_code' => $academicYear->region_code,
                'editable' => $academicYear->isEditable(),
                'periods' => $academicYear->periods->map(fn ($period) => [
                    'ulid' => $period->ulid,
                    'label' => $period->label,
                    'kind' => $period->kind->value,
                    'sequence' => $period->sequence,
                    'starts_on' => $period->starts_on->toDateString(),
                    'ends_on' => $period->ends_on->toDateString(),
                ]),
                // As exceções letivas do ano — já não campos de um formulário
                // que se grava em bloco com os períodos, mas a lista que
                // ExceptionsManager.vue mostra em texto e grava uma de cada vez.
                // `source` não vai no payload porque a página não a oferece:
                // escreve-se no servidor e não é do professor.
                //
                // POR DATA, E COM DESEMPATE ESTÁVEL. A ordem é uma decisão do
                // servidor e não da página: uma exceção acabada de criar aparece
                // onde cronologicamente lhe compete, e não no fundo da lista por
                // ser a mais recente. `reorder()` porque a relação já traz a sua
                // própria ordem (data, título) e o que aqui se quer dizer é uma
                // frase inteira — data, depois id — em vez de um acrescento a
                // meio de outra. O `id` é o que a torna determinística quando
                // duas exceções caem no mesmo dia (um feriado que também é dia
                // não letivo), coisa que a tabela permite de propósito.
                'exceptions' => $academicYear->exceptions()
                    ->reorder()
                    ->orderBy('starts_on')
                    ->orderBy('id')
                    ->get()
                    ->map(fn ($exception) => [
                        'ulid' => $exception->ulid,
                        'type' => $exception->type->value,
                        'title' => $exception->title,
                        'starts_on' => $exception->starts_on->toDateString(),
                        'ends_on' => $exception->ends_on->toDateString(),
                        'note' => $exception->note,
                    ]),
            ],
            'statuses' => $this->statusOptions(),
            'periodKinds' => $this->periodKindOptions(),
            'exceptionTypes' => $this->exceptionTypeOptions(),
            // Ownership alone — kept separate from `editable` (the year's own
            // pedagogical state) so the page can tell the two refusal reasons
            // apart instead of collapsing them into one silent blank form.
            'canManage' => Gate::allows('create', AcademicYear::class),
        ]);
    }

    public function update(AcademicYearRequest $request, AcademicYear $academicYear): RedirectResponse
    {
        Gate::authorize('update', $academicYear);

        try {
            $year = $this->service->update(
                $academicYear,
                $request->safe()->except(['periods']),
                $request->validated('periods'),
            );
        } catch (AcademicYearValidationException $exception) {
            return back()->withErrors(['periods' => $exception->getMessage()])->withInput();
        }

        $this->audit->record(
            'academic_year.updated',
            $year,
            $request->user(),
            "Ano letivo alterado — {$year->label}.",
            $this->yearProperties($year, count($request->validated('periods'))),
        );

        return to_route('academic-years.index');
    }

    public function destroy(Request $request, AcademicYear $academicYear): RedirectResponse
    {
        Gate::authorize('delete', $academicYear);

        // As exceções letivas têm a MESMA chave estrangeira RESTRICT que os
        // períodos, e por isso a mesma remoção explícita: um ano nunca leva
        // consigo, por arrasto e em silêncio, a estrutura que dependia dele.
        $periodsCount = $academicYear->periods()->count();

        $academicYear->exceptions()->delete();
        $academicYear->periods()->delete();
        $academicYear->delete();

        $this->audit->record(
            'academic_year.deleted',
            $academicYear,
            $request->user(),
            "Ano letivo eliminado — {$academicYear->label}.",
            $this->yearProperties($academicYear, $periodsCount),
        );

        return to_route('academic-years.index');
    }

    /**
     * Valores INICIAIS do formulário de um ano novo — nunca uma obrigação, o
     * professor muda-os à vontade (o mesmo princípio de classes/Create.vue).
     * O ano escolar corre de 1 de setembro a 31 de agosto: de julho a dezembro é
     * o que começa este ano civil, de janeiro a junho o que começou no anterior.
     * Os semestres separam-se no fim de janeiro, como na maioria das escolas: se
     * a separação fosse no fim de dezembro, o trabalho de janeiro cairia no 2.º.
     * O PRIMEIRO ano da organização nasce «Ativo» (não há outro de que o
     * distinguir, e um rascunho obrigava a voltar para o ativar); os seguintes
     * continuam a nascer em rascunho, que é como se prepara um ano à frente.
     *
     * @return array{label: string, starts_on: string, ends_on: string, status: string, periods: list<array{label: string, kind: string, sequence: int, starts_on: string, ends_on: string}>}
     */
    protected function suggestion(): array
    {
        $today = Carbon::now();
        $startYear = $today->month >= 7 ? $today->year : $today->year - 1;
        $endYear = $startYear + 1;

        return [
            'label' => "{$startYear}/{$endYear}",
            'starts_on' => "{$startYear}-09-01",
            'ends_on' => "{$endYear}-08-31",
            'status' => AcademicYear::query()->where('education_level', EducationLevel::School)->exists() ? AcademicYearStatus::Draft->value : AcademicYearStatus::Active->value,
            'periods' => [
                ['label' => '1.º Semestre', 'kind' => AcademicPeriodKind::Semester->value, 'sequence' => 1, 'starts_on' => "{$startYear}-09-01", 'ends_on' => "{$endYear}-01-31"],
                ['label' => '2.º Semestre', 'kind' => AcademicPeriodKind::Semester->value, 'sequence' => 2, 'starts_on' => "{$endYear}-02-01", 'ends_on' => "{$endYear}-08-31"],
            ],
        ];
    }

    /**
     * Contagens e datas de calendário; nunca texto livre.
     *
     * @return array<string, mixed>
     */
    protected function yearProperties(AcademicYear $year, int $periodsCount): array
    {
        return [
            'periods_count' => $periodsCount,
            'starts_on' => $year->starts_on->toDateString(),
            'ends_on' => $year->ends_on->toDateString(),
        ];
    }

    /**
     * @param  list<AcademicYearStatus>|null  $statuses  null: todos (edição e listagem).
     * @return list<array{value: string, label: string}>
     */
    protected function statusOptions(?array $statuses = null): array
    {
        return array_map(
            fn (AcademicYearStatus $status) => ['value' => $status->value, 'label' => $status->label()],
            $statuses ?? AcademicYearStatus::cases(),
        );
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    protected function periodKindOptions(): array
    {
        return array_map(
            fn (AcademicPeriodKind $kind) => ['value' => $kind->value, 'label' => $kind->label()],
            AcademicPeriodKind::cases(),
        );
    }

    /**
     * As três espécies de exceção letiva, oferecidas à página de edição a partir
     * do próprio enum — nunca reescritas na página, pela mesma razão que as
     * espécies de período não o são: a lista que o formulário oferece e a lista
     * que AcademicCalendarExceptionRequest aceita não podem divergir.
     *
     * @return list<array{value: string, label: string}>
     */
    protected function exceptionTypeOptions(): array
    {
        return array_map(
            fn (AcademicCalendarExceptionType $type) => ['value' => $type->value, 'label' => $type->label()],
            AcademicCalendarExceptionType::cases(),
        );
    }
}
