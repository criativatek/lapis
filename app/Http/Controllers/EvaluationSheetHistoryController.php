<?php

namespace App\Http\Controllers;

use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentOrigin;
use App\Models\ClassificationScope;
use App\Models\EvaluationSheetExport;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Models\User;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\Moments\ConsolidateAssessmentMoment;
use App\Services\Assessment\Moments\PresentAssessmentMoment;
use App\Services\Assessment\Moments\SuggestFormalMoments;
use App\Services\Audit\AuditLog;
use App\Support\Assessment\AssessmentInterval;
use App\Support\Assessment\EvaluationSheetException;
use App\Support\Usage\UsageEventType;
use App\Support\Usage\UsageRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Keeping a Pauta de Avaliação, and opening it again later.
 *
 * A CONTROLLER OF ITS OWN, DELIBERATELY. `EvaluationSheetController` is
 * constructed with `BuildEvaluationSheet` and exists to show the live sheet;
 * this one is constructed without it. The rule that a snapshot is READ and
 * never rebuilt is therefore structural rather than a habit: `snapshot()` here
 * has nothing to rebuild it with, and a future edit cannot quietly reach for
 * the calculator because the calculator is not in the room.
 *
 * `store()` is the one method that looks at live state — that is precisely what
 * taking a photograph is — and it does so through CaptureEvaluationSheet.
 */
class EvaluationSheetHistoryController extends Controller
{
    public function __construct(
        protected CaptureEvaluationSheet $capture,
        protected AuditLog $audit,
        protected ConsolidateAssessmentMoment $moments,
        protected PresentAssessmentMoment $presenter,
        protected SuggestFormalMoments $formalMoments,
    ) {}

    public function store(Request $request, SchoolClass $class, AcademicPeriod $period, UsageRecorder $usage): RedirectResponse
    {
        // Guardar a pauta é consolidar um momento: não é para observadores.
        Gate::authorize('manageAssessmentMoments', $class);

        $validated = $request->validate([
            // The column is 200; validating to the same number means the
            // teacher is told, rather than the database truncating in silence.
            'moment_label' => ['required', 'string', 'max:200'],
            // Com intervalo próprio a data de referência é a data final, e não
            // se pede em duplicado.
            'effective_at' => ['required_without:interval_ends_on', 'nullable', 'date_format:Y-m-d'],
            // UM MOMENTO PERSONALIZADO PODE TER UM INTERVALO PRÓPRIO. As duas
            // datas vão juntas; só uma delas é um erro junto do campo que falta.
            'interval_starts_on' => ['nullable', 'required_with:interval_ends_on', 'date_format:Y-m-d'],
            'interval_ends_on' => ['nullable', 'required_with:interval_starts_on', 'date_format:Y-m-d'],
            'scope' => ['nullable', 'string', 'in:period,accumulated'],
            // QUAL DOS DOIS MOMENTOS ESTRUTURAIS está a ser guardado. Ausente
            // significa o final — o momento por omissão, e aquilo que toda a
            // pauta guardada até aqui foi.
            'moment' => ['nullable', 'string', 'in:interim,final'],
            // Consolidar também o OUTRO final (do ano / da última unidade) na
            // mesma operação. É só um pedido: o servidor decide se cabe.
            'consolidate_also' => ['nullable', 'boolean'],
        ], [], [
            'moment_label' => 'título do momento',
            'effective_at' => 'data de referência',
            'interval_starts_on' => 'data inicial do intervalo',
            'interval_ends_on' => 'data final do intervalo',
        ]);

        $scope = ClassificationScope::from($validated['scope'] ?? ClassificationScope::Period->value);
        $moment = SheetMomentKind::fromRequest($validated['moment'] ?? null);
        $interval = AssessmentInterval::maybe($validated['interval_starts_on'] ?? null, $validated['interval_ends_on'] ?? null);

        // A UNIDADE DE UM INTERVALO é a que contém a data final, seja qual for
        // a aberta no ecrã; a data de referência é a data final.
        if ($interval !== null) {
            try {
                $this->capture->guardTheInterval($class, $interval);
            } catch (EvaluationSheetException $exception) {
                throw ValidationException::withMessages([($exception->field ?? 'interval_ends_on') => $exception->getMessage()]);
            }

            [$period] = $this->capture->intervalUnit($class, $interval);
        }

        $label = $this->capture->labelFor($validated['moment_label'], $period, $moment);

        // NÃO DUPLICAR EM SILÊNCIO: o final (da unidade ou do ano) que já está
        // consolidado retifica-se no histórico. Só vale para a Pauta — a grelha
        // do Inovar não passa por aqui — e nunca para intercalares, títulos
        // personalizados ou intervalos próprios.
        if ($interval === null && $this->moments->alreadyConsolidated($class, $period, $label, $moment)) {
            throw ValidationException::withMessages([
                'moment_label' => 'Este momento já está consolidado. Para o atualizar, retifique-o no histórico da pauta.',
            ]);
        }

        // Fora das condições (última unidade, um dos dois títulos estruturais,
        // o outro sem momento válido) o pedido é ignorado. Nunca com intervalo
        // próprio: é sempre um momento personalizado.
        $alsoLabel = ($validated['consolidate_also'] ?? false) && $interval === null
            ? $this->moments->companionFinalLabel($class, $period, $label, $moment)
            : null;

        try {
            // GUARDAR É CONSOLIDAR (product-direction §3.2.5): a pauta, a sua
            // companheira no outro âmbito e o cabeçalho do momento nascem na
            // mesma transação — se uma falhar, nada fica a meio.
            [$export] = $this->moments->captureAndConsolidate(
                $class,
                $period,
                $scope,
                $label,
                Carbon::parse($interval?->endsOn->toDateString() ?? $validated['effective_at']),
                $this->user($request),
                $moment,
                AssessmentMomentOrigin::EvaluationSheet,
                alsoLabel: $alsoLabel,
                interval: $interval,
            );
        } catch (EvaluationSheetException $exception) {
            // The reason names the real boundary — the fix is always a
            // different date, and the teacher needs to know which one.
            throw ValidationException::withMessages([($exception->field ?? 'effective_at') => $exception->getMessage()]);
        }

        // Só conta uma pauta que difere da guardada antes para a mesma turma,
        // período e âmbito: guardar duas vezes o mesmo conteúdo não é trabalho novo.
        // Protegida: a pauta já está guardada, e uma falha desta leitura não pode
        // transformar isso num erro para o professor.
        $usage->attempt(function () use ($class, $scope, $export, $usage): void {
            // A «PAUTA ANTERIOR» É SEMPRE DO MESMO GÉNERO: a da unidade compara-se
            // com a da unidade (nunca com a leitura de um intervalo), e a de um
            // intervalo só com a do mesmo intervalo.
            $previous = EvaluationSheetExport::query()
                ->where('class_id', $class->getKey())
                ->where('academic_period_id', $export->academic_period_id)
                ->where('scope', $scope->value)
                ->whereKeyNot($export->getKey())
                ->when(
                    $export->hasCustomInterval(),
                    fn ($query) => $query
                        ->whereDate('interval_starts_on', $export->interval_starts_on)
                        ->whereDate('interval_ends_on', $export->interval_ends_on),
                    fn ($query) => $query->withoutCustomInterval(),
                )
                ->orderByDesc('id')
                ->first();

            // O registo é a pauta da turma, do período e do âmbito — não cada
            // versão guardada: guardar três versões diferentes no mesmo dia é
            // uma ação.
            if ($previous === null || $previous->payload_hash !== $export->payload_hash) {
                $usage->action(UsageEventType::EvaluationSheetSaved, $class->getKey().':'.$export->academic_period_id.':'.$scope->value
                    .($export->hasCustomInterval() ? ':'.$export->interval_starts_on?->toDateString().':'.$export->interval_ends_on?->toDateString() : ''));
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => $alsoLabel === null ? 'Pauta guardada no histórico.' : 'Pautas guardadas no histórico.']);

        return redirect()->route('evaluation-sheets.history', [$class->ulid]);
    }

    public function history(SchoolClass $class): Response
    {
        Gate::authorize('view', $class);

        // Most recent first, `id` breaking the tie: two snapshots kept in the
        // same second are still two snapshots, and the order between them must
        // not depend on whatever order the database felt like returning.
        //
        // The whole row is fetched, payload included, because the temporal
        // labels are a historical statement and live only in the payload. A
        // JSON-path select would save bytes at the cost of a driver-specific
        // expression, and a class's history is bounded by how many times a
        // teacher pressed a button.
        $inMoments = AssessmentMoment::query()
            ->where('class_id', $class->id)
            ->get(['period_sheet_id', 'accumulated_sheet_id'])
            ->flatMap(fn (AssessmentMoment $moment): array => [$moment->period_sheet_id, $moment->accumulated_sheet_id])
            ->filter()
            ->all();

        // SÓ AS ANTERIORES À CONSOLIDAÇÃO. Uma pauta que pertence a um momento
        // (incluindo a companheira) aparece dentro dele e nunca solta.
        $exports = EvaluationSheetExport::query()
            ->where('class_id', $class->id)
            ->whereNotIn('id', $inMoments)
            ->with('exporter')
            ->orderByDesc('exported_at')
            ->orderByDesc('id')
            ->get();

        return Inertia::render('evaluation-sheets/History', [
            'schoolClass' => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
            ],
            // OS MOMENTOS FORMAIS DO ANO e o estado de cada um — uma leitura
            // do calendário e dos momentos válidos; nada se cria por abrir esta página.
            'formalMoments' => $this->formalMoments->for($class, now()),
            // Retificar, anular e consolidar: o servidor diz quem pode (os
            // observadores só consultam).
            'canManageMoments' => Gate::allows('manageAssessmentMoments', $class),
            'moments' => $this->presenter->chains($class, fn (EvaluationSheetExport $export): array => $this->entry($export)),
            'entries' => $exports->map(fn (EvaluationSheetExport $export): array => $this->entry($export))->all(),
        ]);
    }

    /**
     * A AVALIAÇÃO CONTÍNUA (Quadro Síntese) preservada num momento de final do
     * ano. Só leitura, e só do documento congelado: nada aqui lê o Quadro vivo
     * nem o recalcula, e esta classe nem sequer o tem à mão.
     */
    public function synthesis(SchoolClass $class, AssessmentMoment $moment): Response
    {
        Gate::authorize('view', $class);

        // Um momento de outra turma não é desta, mesmo dentro da mesma
        // organização: sem isto o ulid do URL é um IDOR entre colegas.
        abort_unless((int) $moment->class_id === (int) $class->id, 404);
        abort_unless($moment->hasSynthesis(), 404);

        $moment->loadMissing(['confirmer', 'annuller', 'root.confirmer', 'academicPeriod']);

        $intact = $moment->synthesisIsIntact();

        if (! $intact) {
            Log::warning('Moment synthesis failed its integrity check.', [
                'assessment_moment_ulid' => $moment->ulid,
                'class_id' => (int) $moment->class_id,
            ]);
        }

        return Inertia::render('evaluation-sheets/MomentSynthesis', [
            'schoolClass' => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
            ],
            'moment' => $this->presenter->summary($moment),
            // FALHA FECHADA: um documento que já não bate com o seu hash não é
            // prova de nada e não se mostra.
            'synthesis' => $intact ? $moment->synthesis : null,
            'integrityFailure' => $intact ? null : 'A avaliação contínua guardada neste momento já não corresponde ao registo '
                .'original e por isso não é mostrada. O conteúdo foi alterado fora da aplicação. Comunique a ocorrência ao suporte.',
        ]);
    }

    public function snapshot(SchoolClass $class, EvaluationSheetExport $export): Response
    {
        Gate::authorize('view', $class);

        // A photograph of another class is not this class's to open, even
        // inside the same organization — without this the ulid in the URL is
        // an IDOR between colleagues.
        abort_unless((int) $export->class_id === (int) $class->id, 404);

        // FAIL CLOSED. A document that no longer matches its own hash is not
        // evidence of anything, and showing it would let a tampered pauta be
        // read as the real one. The record itself stays — the evidence that
        // something happened to it is the point.
        if (! $export->isIntact()) {
            Log::warning('Evaluation sheet snapshot failed its integrity check.', [
                'evaluation_sheet_export_ulid' => $export->ulid,
                'class_id' => (int) $export->class_id,
            ]);

            return Inertia::render('evaluation-sheets/Snapshot', [
                'schoolClass' => [
                    'ulid' => $class->ulid,
                    'label' => $class->label,
                    'subject' => $class->subject->name,
                ],
                'entry' => $this->entry($export),
                'moment' => $this->presenter->bannerForSheet($export),
                'snapshot' => null,
                'integrityFailure' => 'Esta pauta guardada já não corresponde ao registo original e por isso não é '
                    .'mostrada. O conteúdo foi alterado fora da aplicação. Guarde uma nova pauta e comunique a '
                    .'ocorrência ao suporte.',
            ]);
        }

        return Inertia::render('evaluation-sheets/Snapshot', [
            'schoolClass' => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
            ],
            'entry' => $this->entry($export),
            'moment' => $this->presenter->bannerForSheet($export),
            // READ, never rebuilt. Nothing on this screen consults
            // BuildEvaluationSheet, the classifications, or today's domains.
            'snapshot' => $export->payload,
            'integrityFailure' => null,
        ]);
    }

    /**
     * The file a record points at, handed over — and only ever this way.
     *
     * THE BYTES LIVE ON A PRIVATE DISK AND HAVE NO URL OF THEIR OWN. The folder
     * they sit in is a random ULID that is deliberately NOT the record's, so
     * nothing a browser has seen can be turned into a path. This route is the
     * only door, and it is locked four times over: the class must be one this
     * teacher may view, the record must belong to THAT class (a ulid is not a
     * key to a colleague's turma), the record must claim a file, and the file
     * must really be there.
     *
     * The name comes from the PAYLOAD, so a downloaded grid is named after what
     * the record said at the time — renaming a period afterwards does not
     * rewrite it.
     */
    public function download(SchoolClass $class, EvaluationSheetExport $export): StreamedResponse
    {
        Gate::authorize('view', $class);

        abort_unless((int) $export->class_id === (int) $class->id, 404);
        abort_if($export->file_path === null, 404);

        $disk = Storage::disk($export->file_disk);

        abort_unless($disk->exists($export->file_path), 404);

        $name = $this->downloadName($export);

        // O ficheiro guardado tem as classificações dos alunos: descarregá-lo é
        // uma exportação, no mesmo padrão das pautas exportadas. Sem nomes.
        $this->audit->record(
            'report.exported',
            $class,
            auth()->user(),
            "Pauta guardada de {$class->label} descarregada.",
            [
                'format' => strtolower(pathinfo($name, PATHINFO_EXTENSION)),
                'source' => 'evaluation_sheet_file',
                'evaluation_sheet_export_ulid' => $export->ulid,
                'scope' => $export->scope->value,
            ],
        );

        return $disk->download($export->file_path, $name);
    }

    /** «INOVAR_7A_Portugues_1Semestre.xls», from the frozen document itself. */
    protected function downloadName(EvaluationSheetExport $export): string
    {
        /** @var array<string, mixed> $payload */
        $payload = $export->payload;
        /** @var array{label?: string, subject?: string} $schoolClass */
        $schoolClass = $payload['class'] ?? [];
        /** @var array{label?: string} $period */
        $period = $payload['period'] ?? [];

        $parts = array_map(
            fn (string $part): string => Str::of($part)->ascii()->replaceMatches('/[^A-Za-z0-9]+/', '')->value(),
            [(string) ($schoolClass['label'] ?? ''), (string) ($schoolClass['subject'] ?? ''), (string) ($period['label'] ?? '')],
        );

        $stem = implode('_', array_filter($parts));

        return 'INOVAR_'.($stem === '' ? 'pauta' : $stem).'.'.($export->original_extension ?? 'xls');
    }

    /**
     * One row of history, said the way the snapshot says it.
     *
     * The temporal labels come from the PAYLOAD and never from the live
     * AcademicPeriod: renaming a period afterwards must not rewrite what the
     * history claims about the past.
     *
     * @return array<string, mixed>
     */
    protected function entry(EvaluationSheetExport $export): array
    {
        /** @var array<string, mixed> $payload */
        $payload = $export->payload;
        /** @var array{label?: string, kind_label?: string} $period */
        $period = $payload['period'] ?? [];
        /** @var array{name?: string} $author */
        $author = $payload['author'] ?? [];
        /** @var array{kind?: string} $moment */
        $moment = $payload['moment'] ?? [];
        // Not typed as a list: this comes back out of a JSON column, and what
        // the column holds is only as well-shaped as whatever wrote it. The
        // array_values() below is the normalisation, not a formality.
        /** @var array<array-key, string> $warnings */
        $warnings = $payload['warnings'] ?? [];

        return [
            'ulid' => $export->ulid,
            'moment_label' => $export->moment_label,
            'period_label' => $period['label'] ?? null,
            'period_kind_label' => $period['kind_label'] ?? null,
            // Qual dos dois momentos estruturais, quando a fotografia o diz.
            // As guardadas antes desta distinção não o dizem, e não lhes é
            // atribuído nenhum: null é «não foi registado», nunca «final».
            'moment_kind' => $moment['kind'] ?? null,
            'scope' => $export->scope->value,
            'scope_label' => $export->scope->label(),
            'effective_at' => $export->effective_at?->toDateString(),
            'exported_at' => $export->exported_at->toIso8601String(),
            'author' => $author['name'] ?? $export->exporter?->name,
            'status_label' => $export->statusLabel(),
            // WHAT produced the record — «snapshot» when somebody simply kept
            // the pauta, «inovar» when a grid was generated from it.
            'adapter' => $export->adapter,
            'has_file' => $export->file_path !== null,
            // Só quando é verdade: as pautas que nunca estiveram nesse caso respondem exatamente o que sempre responderam.
            ...($export->inovarFileUnavailable() ? ['inovar_file_unavailable' => true] : []),
            // Só na leitura de um intervalo personalizado: as outras respondem o que sempre responderam.
            ...($export->hasCustomInterval() ? $this->intervalEntry($export) : []),
            'warning_count' => (int) $export->warning_count,
            'warnings' => array_values($warnings),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function intervalEntry(EvaluationSheetExport $export): array
    {
        $starts = (string) $export->interval_starts_on?->toDateString();
        $ends = (string) $export->interval_ends_on?->toDateString();

        return [
            'has_custom_interval' => true,
            'interval_starts_on' => $starts,
            'interval_ends_on' => $ends,
            'interval_label' => AssessmentInterval::label($starts, $ends),
            'reading_label' => $export->scope === ClassificationScope::Accumulated
                ? AssessmentInterval::accumulatedReadingLabel($ends)
                : 'Leitura circunscrita ao intervalo',
        ];
    }

    protected function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
