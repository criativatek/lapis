<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\Accompaniment;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\ReportType;
use App\Models\Student;
use App\Models\User;
use App\Services\Accompaniment\SynthesisIntervals;
use App\Services\Audit\AuditLog;
use App\Services\Reporting\ComposeReport;
use App\Services\Reporting\CreateReport;
use App\Services\Reporting\DeriveReport;
use App\Services\Reporting\Export\DocxRenderer;
use App\Services\Reporting\Export\PdfRenderer;
use App\Services\Reporting\Export\ReportDocumentBuilder;
use App\Services\Reporting\Export\SectionTables;
use App\Services\Reporting\FinalizeReport;
use App\Services\Reporting\ReportNotices;
use App\Services\Reporting\Source\AccompanimentSynthesisSource;
use App\Support\Accompaniment\StudentAccess;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * SÍNTESES DE AVALIAÇÃO (E13, contributo 1, decisão 1; docs/domain-model.md §10.17) — na
 * área «Acompanhamento», sobre o MOTOR DE RELATÓRIOS (ADR-0005): uma síntese é um
 * `Report` do tipo `accompaniment_synthesis`, com o rascunho → finalizado (congelado) →
 * derivado, a autoria, o PDF e o Word de sempre. Não há segundo motor.
 *
 * QUEM: ReportPolicy, sempre lida no pedido. Abrir, exportar e derivar — quem acompanha
 * HOJE o aluno (o autor e os outros profissionais). O autor cujo acompanhamento terminou
 * continua a abrir as suas, só para ler, enquanto a história dos acompanhamentos do aluno
 * lhe for visível (adenda C1): exporta as finalizadas e elimina os seus rascunhos, nunca
 * edita, finaliza nem deriva. Editar, regenerar e finalizar o rascunho — só o autor,
 * enquanto o acompanhamento em que o preparou estiver em vigor. A todos os outros (antigos
 * profissionais que não são autores, os professores das turmas, o responsável da
 * organização, outra organização, um ULID forjado) a resposta é 404, indistinguível de uma
 * síntese que não existe.
 *
 * As rotas `reports/{report}` nunca resolvem uma síntese (Report::resolveRouteBindingQuery):
 * a lista, os modelos e «Aperfeiçoar redação» (IA) de Relatórios não lhe chegam.
 *
 * Numa sessão de suporte técnico nada se escreve: preparar, editar, regenerar, repor,
 * finalizar, derivar e eliminar recusam com 403 (RefusesDuringImpersonation), e ler e exportar
 * também: a área é reservada em acesso técnico (EnforceSupportSessionReservedAreas, antes destas
 * ações).
 */
class AccompanimentSynthesisController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(
        protected StudentAccess $access,
        protected AuditLog $audit,
        protected CurrentOrganization $currentOrganization,
    ) {}

    /** «Preparar síntese»: gera o rascunho a partir dos registos que o autor pode ler. */
    public function store(Request $request, Student $student, SynthesisIntervals $intervals, CreateReport $creator, AccompanimentSynthesisSource $source): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $user = $this->user($request);
        $accompaniment = $this->access->currentAccompaniment($user, $student);

        abort_if($accompaniment === null, 404);

        // EE21-4: só estas medidas e objetivos; ausente ou `null`, todos. O formulário envia
        // `selection: null` quando não se escolheu nada — e `present_with` trata um `null` presente
        // como presente, por isso as regras das listas só se aplicam a uma escolha a sério.
        $data = $request->validate([
            'preset' => ['required', Rule::in(SynthesisIntervals::PRESETS)],
            'starts_on' => ['nullable', 'required_if:preset,custom', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'required_if:preset,custom', 'date_format:Y-m-d'],
            'selection' => ['nullable', 'array'],
            ...($request->input('selection') === null ? [] : [
                'selection.measures' => ['present', 'array', 'max:200'],
                'selection.measures.*' => ['string', 'max:26'],
                'selection.goals' => ['present', 'array', 'max:200'],
                'selection.goals.*' => ['string', 'max:26'],
            ]),
            'exception_notes' => ['nullable', 'boolean'],
        ]);

        $interval = $intervals->resolve(
            (string) $data['preset'],
            $data['starts_on'] ?? null,
            $data['ends_on'] ?? null,
            $this->currentOrganization->get()->today(),
        );

        if (is_string($interval)) {
            return back()->withErrors(['preset' => $interval]);
        }

        $selection = null;

        if (($data['selection'] ?? null) !== null) {
            $choices = $source->choices($student, $user, $this->currentOrganization->get(), $interval['starts_on']->toDateString(), $interval['ends_on']->toDateString());
            $selection = $this->selection($data['selection'], $choices);

            if (is_string($selection)) {
                return back()->withErrors(['selection' => $selection]);
            }
        }

        $synthesis = $creator->forAccompanimentSynthesis(
            accompaniment: $accompaniment,
            author: $user,
            startsOn: $interval['starts_on'],
            endsOn: $interval['ends_on'],
            scopeLabel: $interval['label'],
            preset: $interval['preset'],
            selection: $selection,
            exceptionNotes: (bool) ($data['exception_notes'] ?? false),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Rascunho da síntese preparado. Reveja cada secção antes de finalizar.']);

        return redirect()->route('accompaniment.syntheses.show', $synthesis->ulid);
    }

    /**
     * As medidas e os objetivos por onde escolher, no intervalo indicado (EE21-4): os que a
     * síntese levaria. JSON, para não se perder o que já se escolheu no formulário.
     */
    public function options(Request $request, Student $student, SynthesisIntervals $intervals, AccompanimentSynthesisSource $source): JsonResponse
    {
        $user = $this->user($request);

        abort_if($this->access->currentAccompaniment($user, $student) === null, 404);

        $data = $request->validate([
            'preset' => ['required', Rule::in(SynthesisIntervals::PRESETS)],
            'starts_on' => ['nullable', 'required_if:preset,custom', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'required_if:preset,custom', 'date_format:Y-m-d'],
        ]);

        $interval = $intervals->resolve((string) $data['preset'], $data['starts_on'] ?? null, $data['ends_on'] ?? null, $this->currentOrganization->get()->today());

        if (is_string($interval)) {
            return response()->json(['message' => $interval], 422);
        }

        return response()
            ->json($source->choices($student, $user, $this->currentOrganization->get(), $interval['starts_on']->toDateString(), $interval['ends_on']->toDateString()))
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * A escolha, conferida com o que o autor pode incluir. Escolher tudo é não escolher.
     *
     * @param  array{measures: list<string>, goals: list<string>}  $chosen
     * @param  array{measures: list<array{ulid: string}>, goals: list<array{ulid: string}>}  $choices
     * @return array{measures: list<string>, goals: list<string>}|string|null
     */
    protected function selection(array $chosen, array $choices): array|string|null
    {
        $selection = [];
        $everything = true;

        foreach (['measures', 'goals'] as $kind) {
            $available = array_column($choices[$kind], 'ulid');
            $kept = array_values(array_unique($chosen[$kind]));

            if (array_diff($kept, $available) !== []) {
                return (string) __('As medidas ou os objetivos do intervalo mudaram. Escolha de novo.');
            }

            $everything = $everything && count($kept) === count($available);
            $selection[$kind] = $kept;
        }

        if ($everything) {
            return null;
        }

        return $selection['measures'] === [] && $selection['goals'] === []
            ? (string) __('Escolha pelo menos uma medida ou um objetivo.')
            : ['measures' => $selection['measures'], 'goals' => $selection['goals']];
    }

    public function show(Request $request, string $synthesis): Response
    {
        $user = $this->user($request);
        $report = $this->resolve($synthesis, $user);
        $report->load(['student.identity', 'author:id,name', 'basedOn:id,ulid,title,type', 'sections']);
        $student = $report->student;
        $accompaniesToday = $student !== null && $this->access->currentAccompaniment($user, $student) !== null;
        $canUpdate = Gate::forUser($user)->allows('update', $report);

        return Inertia::render('accompaniment/Synthesis', [
            'synthesis' => [
                'ulid' => $report->ulid,
                'title' => $report->title,
                'status' => $report->status->value,
                'status_label' => $report->status->label(),
                'scope_label' => $report->scope_label,
                'author' => (int) $report->created_by === (int) $user->getKey() ? $user->name : ($report->author->name ?? ''),
                'is_own' => (int) $report->created_by === (int) $user->getKey(),
                'created_at' => $report->created_at->toIso8601String(),
                'finalized_at' => $report->finalized_at?->toIso8601String(),
                'based_on' => $report->basedOn === null || ! $report->basedOn->isAccompanimentSynthesis() ? null : [
                    'ulid' => $report->basedOn->ulid,
                    'title' => $report->basedOn->title,
                ],
            ],
            'student' => [
                'ulid' => $student?->ulid,
                'identification' => $student?->identificationLabel(),
                // A ficha do aluno acompanhado só abre a quem o acompanha hoje.
                'href' => $accompaniesToday ? route('accompaniment.students.show', $student->ulid) : null,
            ],
            // De que dia são os dados e se é parcial (ReportNotices), como no PDF e no Word.
            'notices' => app(ReportNotices::class)->forScreen($report),
            'readOnlyNote' => $this->readOnlyNote($report, $user, $accompaniesToday, $canUpdate),
            'sections' => $report->isFinalized() ? $this->frozenSections($report) : $this->draftSections($report),
            'can' => [
                'update' => $canUpdate,
                'finalize' => Gate::forUser($user)->allows('finalize', $report),
                'delete' => Gate::forUser($user)->allows('delete', $report),
                'derive' => Gate::forUser($user)->allows('derive', $report),
                'export' => Gate::forUser($user)->allows('export', $report),
            ],
            'area' => [
                'organization' => Gate::forUser($user)->allows('viewOrganizationAssignments', [Accompaniment::class, $this->currentOrganization->get()]),
            ],
        ]);
    }

    /**
     * Porque é que um rascunho do próprio, ou uma síntese aberta pela história, está só
     * para leitura (adenda C1). Nada a dizer a quem pode editar, nem numa finalizada que
     * se abre enquanto se acompanha.
     */
    protected function readOnlyNote(Report $report, User $user, bool $accompaniesToday, bool $canUpdate): ?string
    {
        if (! $accompaniesToday) {
            return 'Já não acompanha este aluno: a síntese fica para consulta, só de leitura.';
        }

        if ($report->isDraft() && ! $canUpdate && (int) $report->created_by === (int) $user->getKey()) {
            return 'O acompanhamento em que preparou este rascunho terminou: fica só de leitura. Pode eliminá-lo ou preparar uma síntese nova.';
        }

        return null;
    }

    /** O texto do profissional. A partir daqui a secção é dele (`edited`). */
    public function updateSection(Request $request, string $synthesis, string $section): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        [$report, $row] = $this->writableSection($request, $synthesis, $section);

        $data = $request->validate([
            'body' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'included' => ['sometimes', 'boolean'],
        ]);

        $attributes = [];

        if (array_key_exists('body', $data)) {
            $body = trim((string) $data['body']);
            $attributes['body'] = $body === '' ? null : $body;
            $attributes['edited'] = $attributes['body'] !== $row->generated_body;
        }

        if (array_key_exists('included', $data)) {
            $attributes['included'] = (bool) $data['included'];
        }

        if ($attributes !== []) {
            $row->update($attributes);
        }

        return back();
    }

    /** Volta a ler os registos: as secções não editadas mudam; as editadas ficam. */
    public function regenerate(Request $request, string $synthesis, ComposeReport $composer): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $report = $this->writable($request, $synthesis);
        $composer->generate($report);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Factos atualizados. O texto que editou ficou como estava.']);

        return back();
    }

    /** Repõe o último texto composto de uma secção, sem voltar a ler nada. */
    public function restoreSection(Request $request, string $synthesis, string $section, ComposeReport $composer): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        [, $row] = $this->writableSection($request, $synthesis, $section);
        $composer->restore($row);

        return back();
    }

    public function finalize(Request $request, string $synthesis, FinalizeReport $finalizer): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $user = $this->user($request);
        $report = $this->resolve($synthesis, $user);

        abort_unless(Gate::forUser($user)->allows('finalize', $report), 403, __('Só o autor finaliza o rascunho, enquanto o acompanhamento em que o preparou estiver em vigor.'));

        $finalizer->finalize($report, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Síntese finalizada. A partir de agora não se altera; uma nova versão cria-se a partir dela.']);

        return back();
    }

    /** Uma nova versão: um rascunho novo, do mesmo intervalo, com o texto editado. */
    public function derive(Request $request, string $synthesis, DeriveReport $deriver): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $user = $this->user($request);
        $report = $this->resolve($synthesis, $user);

        abort_unless(Gate::forUser($user)->allows('derive', $report), 403, __('Uma nova versão prepara-se enquanto acompanha o aluno.'));

        $draft = $deriver->derive($report, $user);

        return redirect()->route('accompaniment.syntheses.show', $draft->ulid);
    }

    public function destroy(Request $request, string $synthesis): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $user = $this->user($request);
        $report = $this->resolve($synthesis, $user);

        abort_unless(Gate::forUser($user)->allows('delete', $report), 403, __('Uma síntese finalizada não se elimina; só o autor elimina o seu rascunho.'));

        $student = $report->student;
        // Para onde voltar: a ficha do aluno só abre a quem o acompanha hoje; o autor que já
        // não acompanha encontra as suas sínteses em «Alunos acompanhados → Terminados».
        $accompaniesToday = $student !== null && $this->access->currentAccompaniment($user, $student) !== null;
        $report->delete();

        $this->audit->record(
            'accompaniment.synthesis.deleted',
            null,
            $user,
            summary: 'Rascunho de síntese de avaliação eliminado.',
            properties: ['synthesis' => $synthesis],
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Rascunho eliminado.']);

        return $accompaniesToday
            ? redirect()->route('accompaniment.students.show', $student->ulid)
            : redirect()->route('accompaniment.list', ['estado' => 'terminados']);
    }

    public function pdf(Request $request, string $synthesis, ReportDocumentBuilder $builder, PdfRenderer $renderer): HttpResponse
    {
        $report = $this->exportable($request, $synthesis);

        return $this->download($renderer->render($builder->build($report)), $report, 'pdf', 'application/pdf');
    }

    public function docx(Request $request, string $synthesis, ReportDocumentBuilder $builder, DocxRenderer $renderer): HttpResponse
    {
        $report = $this->exportable($request, $synthesis);

        return $this->download(
            $renderer->render($builder->build($report)),
            $report,
            'docx',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        );
    }

    /**
     * A síntese pelo ULID, ou 404: outro tipo de relatório, outra organização (o âmbito
     * da organização), ou quem não acompanha hoje o aluno — o mesmo 404.
     */
    protected function resolve(string $ulid, User $user): Report
    {
        $report = Report::query()
            ->where('type', ReportType::AccompanimentSynthesis->value)
            ->where('ulid', $ulid)
            ->first();

        abort_if($report === null || ! Gate::forUser($user)->allows('view', $report), 404);

        return $report;
    }

    protected function writable(Request $request, string $ulid): Report
    {
        $user = $this->user($request);
        $report = $this->resolve($ulid, $user);

        abort_unless(Gate::forUser($user)->allows('update', $report), 403, __('Só o autor edita o rascunho, enquanto o acompanhamento em que o preparou estiver em vigor. Uma síntese finalizada não se altera.'));

        return $report;
    }

    /**
     * @return array{0: Report, 1: ReportSection}
     */
    protected function writableSection(Request $request, string $ulid, string $sectionUlid): array
    {
        $report = $this->writable($request, $ulid);
        $row = ReportSection::query()->where('report_id', $report->getKey())->where('ulid', $sectionUlid)->first();

        abort_if($row === null, 404);

        return [$report, $row];
    }

    protected function exportable(Request $request, string $ulid): Report
    {
        $user = $this->user($request);
        $report = $this->resolve($ulid, $user);

        abort_unless(Gate::forUser($user)->allows('export', $report), 403, __('Depois de o acompanhamento terminar, exportam-se só as sínteses finalizadas.'));

        $report->load(['sections', 'author', 'student.identity', 'organization.identity']);

        return $report;
    }

    protected function download(string $bytes, Report $report, string $extension, string $mime): HttpResponse
    {
        // SEM NOMES na auditoria: o ulid, o formato e o estado chegam para o rasto.
        $this->audit->record(
            'accompaniment.synthesis.exported',
            $report,
            summary: 'Síntese de avaliação exportada em '.strtoupper($extension).'.',
            properties: ['format' => $extension, 'status' => $report->status->value],
        );

        // O título não leva o nome do aluno: o nome do ficheiro também não.
        $name = str($report->title)->slug()->limit(80, '')->value();

        return response($bytes, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'attachment; filename="'.($name === '' ? 'sintese' : $name).'.'.$extension.'"',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function draftSections(Report $report): array
    {
        return array_values($report->sections
            ->sortBy('position')
            ->map(fn (ReportSection $section): array => [
                'ulid' => $section->ulid,
                'key' => $section->key,
                'heading' => $section->heading,
                'included' => $section->included,
                'body' => $section->body,
                'edited' => $section->edited,
                'can_restore' => $section->canRestore(),
                'tables' => SectionTables::for($section->key, $section->data),
            ])
            ->all());
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function frozenSections(Report $report): array
    {
        $sections = [];

        foreach ((array) data_get($report->document, 'sections', []) as $section) {
            if (! is_array($section)) {
                continue;
            }

            $sections[] = [
                'ulid' => null,
                'key' => (string) ($section['key'] ?? ''),
                'heading' => (string) ($section['heading'] ?? ''),
                'included' => true,
                'body' => $section['body'] ?? null,
                'edited' => (bool) ($section['edited'] ?? false),
                'can_restore' => false,
                'tables' => SectionTables::for((string) ($section['key'] ?? ''), $section['data'] ?? null),
            ];
        }

        return $sections;
    }

    protected function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
