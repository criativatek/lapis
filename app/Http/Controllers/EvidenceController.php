<?php

namespace App\Http\Controllers;

use App\Actions\Evidence\LinkWarningToFacts;
use App\Actions\Evidence\UnlinkWarningFact;
use App\Domain\Records\MaterialCatalogue;
use App\Domain\Records\QuickPhraseLibrary;
use App\Models\ActivityEvaluation;
use App\Models\DisciplinarySeverity;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\EvidenceRecordConsequence;
use App\Models\EvidenceRecordMaterial;
use App\Models\HomeworkStatus;
use App\Models\Lesson;
use App\Models\ParticipationLevel;
use App\Models\RecordFollowupCategory;
use App\Models\SchoolClass;
use App\Models\UnavailabilityReason;
use App\Models\User;
use App\Rules\BelongsToCurrentOrganization;
use App\Services\Assessment\ClassCohort;
use App\Services\Audit\AuditLog;
use App\Services\Evidence\Ai\IncidentDescriptionAssistant;
use App\Services\Evidence\EvidenceRecordLabels;
use App\Services\Evidence\Followup\AssessmentPeriodTimeline;
use App\Services\Evidence\Followup\RecordFollowupAlerts;
use App\Services\Evidence\Followup\RecordFollowupNotices;
use App\Services\Evidence\Followup\RecordFollowupOutcome;
use App\Services\Evidence\HomeworkGridRoster;
use App\Support\Usage\UsageEventType;
use App\Support\Usage\UsageRecorder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The teacher's logbook (§14): qualitative entries beside the grades. It never
 * touches the calculation (§14.3) — an entry can only be flagged to appear in a
 * report, never to change a result.
 */
class EvidenceController extends Controller
{
    /** Quanto tempo um registo acabado de criar pode ser desfeito pelo aviso. */
    public const int UNDO_MINUTES = 15;

    /** O teto de alunos num só registo — o mesmo do «Desfazer». */
    public const int MAX_STUDENTS_PER_SAVE = 60;

    /** How many of the latest records the class logbook lists. */
    public const int RECENT_RECORDS = 10;

    /** What a record row needs, loaded once for the whole list. */
    protected const array ROW_RELATIONS = ['enrollment.student.identity', 'domain', 'materials', 'consequences', 'motivatingFacts'];

    /** «Associar a registos anteriores»: how many facts one request may link at once. */
    public const int MAX_LINKED_FACTS = 50;

    /** Fase 1: os tipos que só esta versão sabe ler (esquema 57). */
    protected const array PHASE_ONE_KINDS = [EvidenceKind::BehaviourObservation, EvidenceKind::Engagement, EvidenceKind::EquipmentUnavailable];

    /**
     * Passo B da publicação em dois passos (plano do esquema 57, §5): oferecer e aceitar os valores
     * novos. Desligada (passo A), lê-se e apresenta-se tudo, mas nenhuma escrita os introduz.
     */
    public static function phaseOneEnabled(): bool
    {
        return (bool) config('lapis.records_phase_one_enabled', false);
    }

    public function __construct(protected AuditLog $audit, protected RecordFollowupAlerts $followupAlerts) {}

    public function show(Request $request, SchoolClass $class, IncidentDescriptionAssistant $assistant): Response
    {
        Gate::authorize('view', $class);

        // THE CLASS LOGBOOK IS WHERE RECORDS ARE WRITTEN, not where they are
        // consulted (spec 2026-10-12): it shows the few most recent ones to
        // check what was just saved, and the consultation (/records) does the
        // searching. `registo` opens one specific record for editing — the
        // consultation's «Abrir» — and `voltar` brings the teacher back there
        // with filters, page and open case intact.
        $records = EvidenceRecord::query()
            ->forClass($class->id)
            ->with(self::ROW_RELATIONS)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(self::RECENT_RECORDS)
            ->get()
            ->map(fn (EvidenceRecord $record) => $this->recordRow($record));

        // A record deleted meanwhile (the teacher removed it from this very
        // page, a stale bookmark) is said so — never a 404 after a delete.
        $editingUlid = $request->query('registo');
        $editing = is_string($editingUlid)
            ? EvidenceRecord::query()->forClass($class->id)->where('ulid', $editingUlid)->with(self::ROW_RELATIONS)->first()
            : null;

        // Para onde «voltar» leva: à consulta de registos (com os filtros) ou à
        // ficha do aluno DESTA turma, de onde o professor veio (E11). Só
        // caminhos relativos conhecidos — nunca um endereço arbitrário.
        $backUrl = $request->query('voltar');
        $backLabel = null;

        // Q6: partindo de uma aula desta turma, a página aproveita o que a aula já sabe (a data);
        // nunca obriga a ter aulas. Uma aula de outra turma, ou que não existe, é ignorada.
        $lessonUlid = $request->query('aula');
        $lesson = is_string($lessonUlid)
            ? Lesson::query()->where('class_id', $class->id)->where('ulid', $lessonUlid)->first()
            : null;

        if (is_string($backUrl) && preg_match('#^/records(?:[/?]|$)#', $backUrl) === 1) {
            $backLabel = 'Voltar à consulta';
        } elseif ($lesson !== null && $backUrl === '/lessons/'.$lesson->ulid) {
            $backLabel = 'Voltar à aula';
        } elseif (is_string($backUrl) && preg_match('#^/classes/'.preg_quote($class->ulid, '#').'/evolucao/[0-9A-Za-z]+$#', $backUrl) === 1) {
            $backLabel = 'Voltar ao aluno';
        } elseif ($backUrl === '/registar') {
            // Do atalho «Registar»: a correção do contexto é escolher outra
            // turma ou aula, e por isso volta-se à escolha, nunca ao
            // redirecionamento automático que trouxe até aqui.
            $backUrl = '/registar?escolher=1';
            $backLabel = 'Mudar de turma';
        } else {
            $backUrl = null;
        }

        return Inertia::render('records/Show', [
            'schoolClass' => ['ulid' => $class->ulid, 'label' => $class->label, 'subject' => $class->subject->name],
            'activeEnrollmentIds' => $class->activeEnrollments()->pluck('id'),
            // M6: este é o MAPA id→nome para TUDO o que pode aparecer no
            // ecrã — inclui quem já não frequenta esta disciplina, porque um
            // EvidenceRecord existente pode continuar a apontar para ele
            // (registado antes da janela abrir, ou de outro período) e o
            // Vue (`selectableEnrollments`, o dropdown de edição) precisa de
            // resolver o nome de QUALQUER matrícula que um registo referencie,
            // não só de quem frequenta hoje. `all()`, nunca `attending()` —
            // a filtragem de quem pode ser o ALVO DE UM REGISTO NOVO continua
            // a ser feita no Vue com `activeEnrollmentIds` (linha abaixo),
            // que é o único sítio onde «não frequenta» deve mesmo excluir.
            'enrollments' => ClassCohort::for($class)->all()
                ->map(fn ($enrollment) => ['id' => $enrollment->id, 'name' => optional($enrollment->student->identity)->display_name ?? '(sem identidade)']),
            'domains' => Domain::where('subject_id', $class->subject_id)->orderBy('name')->get(['id', 'name']),
            'kinds' => collect(EvidenceKind::cases())->map(fn (EvidenceKind $kind) => [
                'value' => $kind->value,
                'label' => $kind->label(),
                'group' => $kind->group()->value,
                'group_label' => $kind->group()->label(),
                'description_optional' => $kind->descriptionOptionalOnEntry(),
                // «☐ Aplicar advertência (G2)» — só nos factos que a podem motivar (no TPC, só com
                // «não realizado» ou «parcialmente realizado»: `warningHomeworkStatuses`).
                'warning_eligible' => $kind === EvidenceKind::Homework || EvidenceRecord::kindCanMotivateWarning($kind, null),
                // Passo A (chave desligada): um tipo novo não se oferece num registo novo; um
                // registo que já o tem continua a mostrá-lo e a poder ser corrigido.
                'offered' => self::phaseOneEnabled() || ! in_array($kind, self::PHASE_ONE_KINDS, true),
            ]),
            'phaseOneEnabled' => self::phaseOneEnabled(),
            'warningHomeworkStatuses' => [HomeworkStatus::NotDone->value, HomeworkStatus::PartiallyDone->value],
            // O rótulo que o formulário mostra é o que fica gravado: com a Fase 1 desligada, o histórico.
            'severities' => collect(DisciplinarySeverity::cases())->map(fn (DisciplinarySeverity $severity) => ['value' => $severity->value, 'label' => $severity->labelFor(self::phaseOneEnabled() ? DisciplinarySeverity::CURRENT_SCHEME : null)]),
            // Fase 1: o catálogo de materiais efetivo deste professor (nesta organização), as frases
            // rápidas por tipo e os motivos do equipamento indisponível.
            'materials' => MaterialCatalogue::effectiveFor($this->user()),
            'quickPhrases' => QuickPhraseLibrary::toProps(),
            'unavailabilityReasons' => UnavailabilityReason::options(),
            'records' => $records,
            'editingRecord' => $editing === null ? null : $this->recordRow($editing),
            'editingRecordMissing' => is_string($editingUlid) && $editing === null,
            'backUrl' => $backUrl,
            'backLabel' => $backLabel,
            'lessonContext' => $lesson === null ? null : $this->lessonContext($lesson),
            'consultation' => ['year' => $class->academicYear->ulid, 'class' => $class->ulid],
            'periodsNotice' => AssessmentPeriodTimeline::forYear($class->academic_year_id)->isEmpty() ? RecordFollowupNotices::periodsMissing() : null,
            // What «today» means for the form's default date: the application's
            // day, never the UTC one (records/Show.vue, lib/appDate.ts).
            'appTimezone' => (string) config('app.timezone'),
            // «Aperfeiçoar redação» on the ocorrência disciplinar (SUP-U8FMAE).
            // Read on the server before the button is drawn — hiding a control
            // is presentation, not the answer (CLAUDE.md §8.2); the endpoint
            // asks the same question again.
            'ai' => [
                'available' => $assistant->isAvailable($class),
                'reason' => $assistant->unavailableReason($class),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function recordRow(EvidenceRecord $record): array
    {
        return [
            'ulid' => $record->ulid,
            // O aviso some ao fim de 8 s, mas o prazo para desfazer é de 15 minutos: enquanto
            // dura, a própria linha oferece «Desfazer» — só a quem criou o registo.
            'can_undo' => $record->created_by === $this->user()->getKey()
                && $record->created_at !== null
                && $record->created_at->greaterThanOrEqualTo(now()->subMinutes(self::UNDO_MINUTES)),
            'kind' => $record->kind->value,
            'kind_label' => $record->kind->label(),
            'enrollment_id' => $record->enrollment_id,
            'domain_id' => $record->domain_id,
            'disciplinary_severity' => $record->disciplinary_severity?->value,
            'disciplinary_severity_label' => $record->severityLabel(),
            'warning_eligible' => $record->isWarningEligibleFact(),
            'consequence' => $this->consequenceOf($record),
            'homework_status' => $record->homework_status?->value,
            'participation_level' => $record->participation_level?->value,
            'activity_evaluation' => $record->activity_evaluation?->value,
            'activity_include_in_report' => $record->activity_include_in_report,
            'unavailability_reason' => $record->unavailability_reason?->value,
            'unavailability_reason_label' => $record->unavailability_reason?->label(),
            'quick_phrases' => $record->quick_phrases ?? [],
            // O rótulo guardado no momento do registo, nunca o do catálogo de hoje.
            'materials' => $record->materials->map(fn (EvidenceRecordMaterial $material): array => ['key' => $material->material_key, 'label' => $material->label])->values()->all(),
            'lesson_id' => $record->lesson_id,
            'detail_label' => $this->detailLabel($record),
            'description' => $record->description,
            'student' => $record->enrollment === null ? null : (optional($record->enrollment->student->identity)->display_name ?? '(sem identidade)'),
            'domain' => $record->domain?->name,
            'occurred_at' => $record->occurred_at->toIso8601String(),
        ];
    }

    /**
     * A advertência e os factos que a motivaram, como a lista os mostra — só ulids, rótulos e datas
     * (o nome do aluno já está na linha). Num facto: a advertência que motivou. Numa advertência:
     * os seus factos, por data; sem nenhum, é uma advertência autónoma («Advertência sem registos
     * associados»). Só registos vivos dos dois lados.
     *
     * @return array<string, mixed>|null
     */
    protected function consequenceOf(EvidenceRecord $record): ?array
    {
        // Passo A: uma ocorrência G2 só se apresenta como advertência associável quando a Fase 1 está
        // ligada e foi escrita com o esquema novo — um G2 histórico («Advertência / Falta de material
        // (G2)») nunca passa a dizer «sem registos associados». Uma que já tem factos mostra-os sempre.
        if ($record->isWarning() && (
            (self::phaseOneEnabled() && $record->severity_scheme === DisciplinarySeverity::CURRENT_SCHEME)
            || $record->motivatingFacts->isNotEmpty()
        )) {
            return [
                'role' => 'warning',
                'facts' => $record->motivatingFacts->map(fn (EvidenceRecord $fact): array => [
                    'ulid' => $fact->ulid,
                    'kind' => $fact->kind->value,
                    'kind_label' => $fact->kind->label(),
                    'occurred_at' => $fact->occurred_at->toIso8601String(),
                ])->values()->all(),
            ];
        }

        $warning = $record->consequences->first();

        return $warning === null ? null : ['role' => 'fact', 'warning_ulid' => $warning->ulid];
    }

    /**
     * A short, type-specific suffix for the compact listing (§10) — e.g.
     * "Não realizado", "Positiva", "Avaliação positiva — Incluir no
     * relatório". Computed once here so the frontend never re-derives it.
     */
    protected function detailLabel(EvidenceRecord $record): ?string
    {
        return EvidenceRecordLabels::detail($record);
    }

    /**
     * A record can target the whole class (empty `enrollment_ids`) or one or
     * more specific students at once — the multi-student grid is a pure
     * authoring shortcut, never a shared record: each selected student gets
     * their own independent row, identical except for `enrollment_id`, each
     * editable and deletable on its own from then on.
     */
    public function store(Request $request, SchoolClass $class, UsageRecorder $usage): RedirectResponse
    {
        Gate::authorize('writeRecords', $class);

        $this->discardInclusionOutsideActivities($request);

        $validated = $request->validate(array_merge($this->rulesFor($request, $class), [
            'enrollment_ids' => ['present', 'array', 'max:'.self::MAX_STUDENTS_PER_SAVE],
            'enrollment_ids.*' => ['integer', 'distinct'],
            // Uma chave por composição do formulário (o browser gera-a e só a renova depois de
            // guardar): identifica a OPERAÇÃO. Cada item dela é a chave mais o aluno.
            'submission_key' => ['nullable', 'string', 'max:64'],
            // Só depois de o professor ver o conflito: o que escolheu, e a versão do que viu.
            'conflict_resolution' => ['nullable', Rule::in(['update', 'new', 'missing'])],
            'submission_expected' => ['nullable', 'string', 'max:40'],
            // Recriar um registo eliminado é sempre uma escolha à parte, nunca uma consequência.
            'recreate_removed' => ['nullable', 'boolean'],
            // «☐ Aplicar advertência (G2)», desmarcada por omissão: nunca automática.
            'apply_warning' => ['nullable', 'boolean'],
        ]), $this->dateMessages());

        $targets = $validated['enrollment_ids'] === []
            ? [null]
            : array_map(intval(...), array_values($validated['enrollment_ids']));
        $key = ($validated['submission_key'] ?? null) ?: null;

        // Um aluno que já tem registo desta submissão não é um «registo novo»: se entretanto saiu
        // da turma, o pedido não pode ser recusado por causa dele.
        $alreadySaved = $key === null ? [] : $this->savedBySubmission($class, $key)
            ->flatMap(fn (EvidenceRecord $record): array => [(int) $record->enrollment_id, (int) $record->submission_slot])
            ->all();
        $this->guardCrossReferences($class, [
            ...$validated,
            'enrollment_ids' => array_values(array_diff($validated['enrollment_ids'], $alreadySaved)),
        ], isNew: true);

        // G2: a advertência aplica-se a cada facto que ESTE pedido cria (nunca a um reconhecido
        // de uma tentativa anterior, nem a um corrigido). Recusada antes de gravar o que quer que seja.
        $applyWarning = (bool) ($validated['apply_warning'] ?? false);
        $this->guardPhaseOneOff($validated, null);
        // Passo A: a aula de origem não se grava (o ecrã envia-a quando se vem de uma aula).
        $validated = $this->withoutPhaseOneLesson($validated);

        if ($applyWarning) {
            $this->guardWarningOnEntry($class, $validated);
        }

        $attributes = $this->submissionAttributes($validated);
        // Fase 1: os materiais da situação vivem noutra tabela, mas contam como um campo do registo.
        $materials = $this->materialsOf($validated);
        $materialKeys = array_column($materials, 'material_key');
        $resolution = $validated['conflict_resolution'] ?? null;
        $recreate = (bool) ($validated['recreate_removed'] ?? false);
        $expected = $validated['submission_expected'] ?? null;

        /** @var list<EvidenceRecord> $created */
        $created = [];
        /** @var list<EvidenceRecord> $corrected */
        $corrected = [];
        /** @var list<EvidenceRecord> $recognised */
        $recognised = [];
        /** @var list<EvidenceRecord> $warnings */
        $warnings = [];
        $tally = ['removed' => 0, 'unchanged' => 0, 'superseded' => 0, 'left' => 0, 'outside' => 0, 'moved' => 0];
        $hadConflict = false;

        $followup = DB::transaction(function () use ($class, $validated, $targets, $key, $resolution, $recreate, $expected, $attributes, $materials, $materialKeys, $applyWarning, &$created, &$corrected, &$recognised, &$warnings, &$tally, &$hadConflict): RecordFollowupOutcome {
            // Serialises saves on this class: the follow-up's «before» count belongs with the
            // write it is compared against, AND two requests with the same key (double tap)
            // run one after the other, so the second one sees what the first one wrote.
            SchoolClass::query()->whereKey($class->id)->lockForUpdate()->firstOrFail();

            $saved = $key === null ? new Collection : $this->savedBySubmission($class, $key);

            // 1. A que registo corresponde cada aluno: primeiro pelo aluno que o registo tem HOJE
            //    (pode ter sido trocado na lista), só depois pelo slot com que nasceu.
            $matches = [];
            $taken = [];

            foreach ($targets as $index => $enrollmentId) {
                $matches[$index] = $saved->filter(fn (EvidenceRecord $record): bool => $record->enrollment_id === $enrollmentId)->values();
                $taken = [...$taken, ...$matches[$index]->modelKeys()];
            }

            foreach ($targets as $index => $enrollmentId) {
                if ($matches[$index]->isEmpty()) {
                    $matches[$index] = $saved->filter(fn (EvidenceRecord $record): bool => $record->submission_slot !== null
                        && (int) $record->submission_slot === ($enrollmentId ?? 0)
                        && ! in_array($record->id, $taken, true))->values();
                    $taken = [...$taken, ...$matches[$index]->modelKeys()];
                }
            }

            // 2. Item a item: falta, está igual, difere, foi eliminado, ou passou para outro aluno.
            //    Um registo SUBSTITUÍDO (sem slot) só serve para reconhecer um igual: nunca se
            //    corrige, e não faz esquecer que o que o substituiu foi eliminado ou mudou de aluno.
            $missing = [];
            $differing = [];
            $removed = [];
            $fields = [];

            foreach ($targets as $index => $enrollmentId) {
                $equal = $matches[$index]->first(fn (EvidenceRecord $record): bool => ! $record->trashed()
                    && $this->submissionDifferences($record, $enrollmentId, $attributes, $materialKeys) === []);

                if ($equal !== null) {
                    $recognised[] = $equal;

                    continue;
                }

                $current = $matches[$index]->filter(fn (EvidenceRecord $record): bool => $record->submission_slot !== null);
                // O registo que este aluno tinha está agora noutro aluno selecionado (mudado na
                // lista): não se recria um acontecimento que o professor tirou daqui.
                $moved = $current->isEmpty() && $saved->contains(fn (EvidenceRecord $record): bool => $record->submission_slot !== null
                    && (int) $record->submission_slot === ($enrollmentId ?? 0)
                    && $record->enrollment_id !== $enrollmentId);

                if ($moved) {
                    $tally['moved']++;

                    continue;
                }

                if ($matches[$index]->isEmpty()) {
                    $missing[] = $enrollmentId;

                    continue;
                }

                $live = $current->reject(fn (EvidenceRecord $record): bool => $record->trashed());
                $record = $live->last() ?? ($current->isEmpty() ? $matches[$index]->reject(fn (EvidenceRecord $record): bool => $record->trashed())->last() : null);

                if ($record === null) {
                    $removed[] = $enrollmentId;

                    continue;
                }

                $differing[] = [
                    'record' => $record,
                    'enrollment_id' => $enrollmentId,
                    // Alterado depois de nascer (na lista, por outra pessoa), ou já substituído:
                    // não se sobrepõe a partir de um formulário antigo.
                    'correctable' => $record->submission_slot !== null && $record->updated_at?->gt($record->created_at) !== true,
                ];
                $fields = array_values(array_unique([...$fields, ...$this->submissionDifferences($record, $enrollmentId, $attributes, $materialKeys)]));
            }

            // 3. O que cada escolha escreve. A mesma conta serve para perguntar e para aplicar.
            //    Ninguém que já saiu da turma recebe um registo novo, e um registo eliminado só
            //    se recria por escolha própria.
            $active = $class->activeEnrollments()->pluck('id')->all();
            $plan = function (?string $choice, bool $recreating) use ($missing, $differing, $removed, $active): array {
                $correct = $choice === 'update' ? array_values(array_filter($differing, fn (array $item): bool => $item['correctable'])) : [];
                $anew = $choice === 'new' ? array_column($differing, 'enrollment_id') : [];
                $wanted = [...$missing, ...$anew, ...($recreating ? $removed : [])];
                $create = array_values(array_filter($wanted, fn (?int $enrollmentId): bool => $enrollmentId === null || in_array($enrollmentId, $active, true)));

                return [
                    'correct' => $correct,
                    'create' => $create,
                    'superseded' => count($anew),
                    'unchanged' => $choice === 'new' ? 0 : count($differing) - count($correct),
                    'removed' => $recreating ? 0 : count($removed),
                    'left' => count($wanted) - count($create),
                ];
            };

            $hadConflict = $differing !== [] || $removed !== [];

            if ($hadConflict) {
                $correctable = count(array_filter($differing, fn (array $item): bool => $item['correctable']));
                $options = array_keys(array_filter([
                    'update' => $correctable > 0,
                    'new' => $differing !== [],
                    'missing' => $removed !== [] || $correctable < count($differing),
                ]));
                $version = $this->submissionVersion($saved, $targets, [...$attributes, 'materials' => $materialKeys]);

                if (! in_array($resolution, $options, true) || $expected !== $version) {
                    throw $this->submissionConflict(
                        $version,
                        $options,
                        array_combine($options, array_map(fn (string $option): array => $plan($option, false), $options)),
                        differing: count($differing),
                        uncorrectable: count($differing) - $correctable,
                        removed: count($removed),
                        moved: $tally['moved'],
                        fields: $fields,
                        stale: $resolution !== null && $expected !== $version,
                    );
                }
            }

            $chosen = $plan($hadConflict ? $resolution : null, $hadConflict && $recreate);
            $toCorrect = $chosen['correct'];
            $allowed = $chosen['create'];
            $tally = [...$tally, ...array_diff_key($chosen, ['correct' => true, 'create' => true])];

            // O que a tentativa anterior gravou e já não está selecionado fica: informa-se.
            $tally['outside'] = $saved
                ->reject(fn (EvidenceRecord $record): bool => $record->trashed()
                    || in_array($record->id, $taken, true)
                    || in_array($record->enrollment_id, $targets, true))
                ->count();

            $category = RecordFollowupCategory::fromRecord(EvidenceKind::from($attributes['kind']), HomeworkStatus::tryFrom((string) ($attributes['homework_status'] ?? '')));
            $snapshot = $this->followupAlerts->before($class, array_map(fn (?int $enrollmentId): array => [
                'enrollment_id' => $enrollmentId,
                'category' => $category,
                'date' => Carbon::parse($attributes['occurred_at']),
            ], [...$allowed, ...array_column($toCorrect, 'enrollment_id')]));

            foreach ($toCorrect as $item) {
                // A mesma regra da edição (condição 5): um facto associado a uma advertência não
                // passa, por um reenvio corrigido, para um tipo que não a pode motivar nem para
                // outro aluno — e uma advertência associada continua uma advertência do mesmo aluno.
                $this->guardWarningLinks($item['record'], [...$attributes, 'enrollment_id' => $item['enrollment_id']]);

                // Corrigir é uma edição: omitir «Excluir dos relatórios» não volta a incluir.
                $item['record']->update([
                    ...$attributes,
                    'activity_include_in_report' => $this->includeInReports($validated, $item['record']),
                    'enrollment_id' => $item['enrollment_id'],
                    // Passo A: como na edição, a aula de origem fica a que o registo já tinha.
                    'lesson_id' => self::phaseOneEnabled() ? $attributes['lesson_id'] : $item['record']->lesson_id,
                ]);
                $this->syncMaterials($item['record'], $materials);
                $corrected[] = $item['record'];
            }

            foreach ($allowed as $enrollmentId) {
                $slot = $key === null ? null : ($enrollmentId ?? 0);

                // O registo anterior fica, na mesma operação, mas deixa de ocupar o lugar deste
                // aluno. Pela query base: não conta como uma alteração do registo.
                $holders = $saved->filter(fn (EvidenceRecord $record): bool => $record->submission_slot !== null && (int) $record->submission_slot === $slot)->modelKeys();

                if ($holders !== []) {
                    EvidenceRecord::withTrashed()->whereKey($holders)->toBase()->update(['submission_slot' => null]);
                }

                $record = EvidenceRecord::create([
                    ...$attributes,
                    'class_id' => $class->id,
                    'enrollment_id' => $enrollmentId,
                    'created_by' => $this->user()->getKey(),
                    'submission_key' => $key,
                    'submission_slot' => $slot,
                ]);
                $this->syncMaterials($record, $materials);
                $created[] = $record;

                if ($applyWarning) {
                    $warnings[] = $this->applyWarningTo($record);
                }
            }

            // G2: «Aplicar advertência» também vale num reenvio — o facto desta operação que já
            // estava gravado (reconhecido) ou que se corrigiu agora, e que ainda não tem
            // advertência, recebe-a; nunca uma segunda.
            if ($applyWarning) {
                $late = [];

                foreach ([...$recognised, ...$corrected] as $fact) {
                    if ($fact->isWarningEligibleFact()
                        && ! EvidenceRecordConsequence::query()->live()->where('fact_record_id', $fact->getKey())->exists()) {
                        $warning = $this->applyWarningTo($fact);
                        $warnings[] = $warning;
                        $late[] = ['warning' => $warning, 'fact' => $fact];
                    }
                }

                // Uma ocorrência e uma ligação novas nunca ficam sem o seu evento: o `record.created`
                // só fala dos factos que este pedido criou, por isso estas têm o seu. Só ids.
                if ($late !== []) {
                    $this->audit->record(
                        'record.warning_applied',
                        $class,
                        $this->user(),
                        count($late) === 1 ? 'Advertência aplicada a um registo já guardado.' : 'Advertência aplicada a '.count($late).' registos já guardados.',
                        [
                            'class_id' => $class->id,
                            'count' => count($late),
                            'evidence_record_ids' => array_map(fn (array $item): int => (int) $item['warning']->getKey(), $late),
                            'fact_record_ids' => array_map(fn (array $item): int => (int) $item['fact']->getKey(), $late),
                        ],
                    );
                }
            }

            // A auditoria vai na mesma transação: um registo nunca existe sem o seu evento.
            // Um evento por pedido, nunca um por aluno; os ids das inscrições, nunca nomes.
            if ($created !== []) {
                $this->audit->record(
                    'record.created',
                    $class,
                    $this->user(),
                    count($created) === 1 ? 'Registo criado.' : count($created).' registos criados.',
                    ['class_id' => $class->id, 'kind' => $attributes['kind'], 'count' => count($created), 'enrollment_ids' => array_map(fn (EvidenceRecord $record): ?int => $record->enrollment_id, $created), 'warnings' => count($warnings)],
                );
            }

            foreach ($corrected as $record) {
                $this->audit->record(
                    'record.updated',
                    $record,
                    $this->user(),
                    'Registo atualizado.',
                    ['class_id' => $class->id, 'evidence_record_id' => $record->id, 'kind' => $record->kind->value],
                );
            }

            return $this->followupAlerts->after($snapshot);
        });

        // Uma ação com N alunos abrangidos, nunca N ações. Só o que este pedido criou.
        if ($created !== []) {
            $usage->action(UsageEventType::RecordCreated, $created[0], count($created));
        }

        $sentences = [];
        $count = fn (string $message, int $number): string => trans_choice($message, $number, ['count' => $number]);

        if ($corrected !== []) {
            $sentences[] = $count(':count registo corrigido.|:count registos corrigidos.', count($corrected));
        }

        if ($created !== []) {
            $sentences[] = count($created) === 1
                ? __('Registo guardado.')
                : __(':count registos guardados.', ['count' => count($created)]);
        }

        // Sem nomes (Q11). Uma advertência por aluno.
        if ($warnings !== []) {
            $sentences[] = count($warnings) === 1 ? __('Advertência aplicada.') : __('Advertência aplicada a cada aluno.');
        }

        if ($recognised !== []) {
            $sentences[] = $created === [] && $corrected === [] && ! $hadConflict
                ? $count('Este registo já tinha sido guardado.|Estes registos já tinham sido guardados.', count($recognised))
                : $count(':count já estava guardado de uma tentativa anterior.|:count já estavam guardados de uma tentativa anterior.', count($recognised));
        }

        if ($tally['superseded'] > 0) {
            $sentences[] = __('Os registos anteriores mantêm-se.');
        }

        if ($tally['unchanged'] > 0) {
            $sentences[] = $count(':count registo ficou como estava, sem o que está no formulário. Pode corrigi-lo na lista.|:count registos ficaram como estavam, sem o que está no formulário. Pode corrigi-los na lista.', $tally['unchanged']);
        }

        if ($tally['removed'] > 0) {
            $sentences[] = $count(':count registo eliminado não foi recriado.|:count registos eliminados não foram recriados.', $tally['removed']);
        }

        if ($tally['left'] > 0) {
            $sentences[] = $count(':count aluno já não integra a turma e não recebeu um registo novo.|:count alunos já não integram a turma e não receberam um registo novo.', $tally['left']);
        }

        if ($tally['moved'] > 0) {
            $sentences[] = $count(':count registo passou entretanto para outro aluno e não foi recriado.|:count registos passaram entretanto para outro aluno e não foram recriados.', $tally['moved']);
            $sentences[] = __('Se houver um facto novo para o aluno de onde saiu, registe-o de novo, escolhendo apenas esse aluno.');
        }

        if ($tally['outside'] > 0) {
            $sentences[] = $count(':count registo de uma tentativa anterior não está na seleção atual e foi mantido. Pode eliminá-lo na lista.|:count registos de uma tentativa anterior não estão na seleção atual e foram mantidos. Pode eliminá-los na lista.', $tally['outside']);
        }

        // Desfazer só o que este pedido criou. Num reenvio simples (o professor nunca viu o
        // botão), também o reconhecido — mas só dentro do prazo em que o servidor o aceita.
        // «Desfazer» desfaz a OPERAÇÃO (a chave da submissão), e só ela: o que este pedido criou —
        // factos e advertências, a ligação vai com elas — e, num reenvio simples em que nada mais
        // mudou (o professor nunca viu o botão da primeira tentativa), também o facto reconhecido
        // dessa mesma operação e a sua advertência. Nunca um registo de outra operação, nem um que
        // este pedido corrigiu (desfazer não repõe uma correção).
        $undoable = [...$created, ...$warnings];

        if ($created === [] && $corrected === [] && ! $hadConflict && $tally['outside'] === 0 && $tally['moved'] === 0) {
            $facts = array_values(array_filter($recognised, fn (EvidenceRecord $record): bool => $record->created_at?->greaterThanOrEqualTo(now()->subMinutes(self::UNDO_MINUTES)) === true));
            $undoable = [...$facts, ...$warnings];

            // G2: a advertência dessa operação (da primeira tentativa ou desta) desfaz-se com o facto.
            foreach ($facts as $fact) {
                foreach ($fact->consequences()->get() as $warning) {
                    $undoable[] = $warning;
                }
            }

            $undoable = array_values(collect($undoable)->unique(fn (EvidenceRecord $record): string => $record->ulid)->all());
        }

        $this->flashWithFollowup(implode(' ', $sentences), $followup, undo: $undoable === [] ? null : [
            'label' => __('Desfazer'),
            'href' => "/classes/{$class->ulid}/records/desfazer",
            'method' => 'post',
            'data' => ['records' => array_map(fn (EvidenceRecord $record): string => $record->ulid, $undoable)],
        ], persistent: $tally['outside'] > 0 || $tally['moved'] > 0);

        // «Preparar comunicação» logo a seguir: só faz sentido para UM registo
        // de UM aluno. Vários alunos (ou a turma inteira) não abrem nada — cada
        // registo continua a preparar a sua comunicação a partir da lista. Um reenvio pode não
        // criar nada; e criar um só, numa operação com vários alunos, não é «um registo individual».
        Inertia::flash('record_created', count($targets) === 1 && count($created) === 1 && $created[0]->enrollment_id !== null
            ? ['ulid' => $created[0]->ulid, 'individual' => true]
            : ['ulids' => array_map(fn (EvidenceRecord $record): string => $record->ulid, $created), 'individual' => false]);

        return back();
    }

    /**
     * DESFAZER LOGO A SEGUIR (Fase 0). Só os registos que o próprio professor acabou de criar
     * nesta turma, e só durante uns minutos: é a correção de um toque acidental, não uma
     * eliminação em lote. Fora disso, cada registo continua a eliminar-se pela sua linha.
     */
    public function undo(Request $request, SchoolClass $class): RedirectResponse
    {
        Gate::authorize('writeRecords', $class);

        $validated = $request->validate([
            // Um facto e a sua advertência por aluno: o dobro do teto de alunos.
            'records' => ['required', 'array', 'max:'.(2 * self::MAX_STUDENTS_PER_SAVE)],
            'records.*' => ['string', 'max:32'],
        ]);

        $deleted = DB::transaction(function () use ($class, $validated): array {
            SchoolClass::query()->whereKey($class->id)->lockForUpdate()->firstOrFail();

            $records = EvidenceRecord::query()
                ->forClass($class->id)
                ->whereIn('ulid', $validated['records'])
                ->where('created_by', $this->user()->getKey())
                ->where('created_at', '>=', now()->subMinutes(self::UNDO_MINUTES))
                ->get();

            foreach ($records as $record) {
                $record->delete();
            }

            return $records->map(fn (EvidenceRecord $record): array => ['id' => $record->id, 'kind' => $record->kind->value])->all();
        });

        if ($deleted === []) {
            Inertia::flash('toast', ['type' => 'info', 'message' => __('Já não é possível desfazer. Pode eliminar o registo na lista.')]);

            return back();
        }

        $this->audit->record(
            'record.undone',
            $class,
            $this->user(),
            count($deleted) === 1 ? 'Registo desfeito.' : count($deleted).' registos desfeitos.',
            ['class_id' => $class->id, 'evidence_record_ids' => array_column($deleted, 'id'), 'kinds' => array_values(array_unique(array_column($deleted, 'kind')))],
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => count($deleted) === 1 ? __('Registo desfeito.') : __(':count registos desfeitos.', ['count' => count($deleted)]),
        ]);

        return back();
    }

    /**
     * Passo A: a aula de origem (`lesson_id`) também é da Fase 1 — com a chave desligada não se
     * grava num registo novo nem muda num registo corrigido. Ignora-se em vez de recusar: o ecrã
     * envia-a sempre que se chega a partir de uma aula, e o registo em si continua válido.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function withoutPhaseOneLesson(array $validated): array
    {
        if (! self::phaseOneEnabled()) {
            unset($validated['lesson_id']);
        }

        return $validated;
    }

    /**
     * Passo A (chave `lapis.records_phase_one_enabled` desligada): nenhuma escrita INTRODUZ um valor
     * da Fase 1 que o registo ainda não tenha — um tipo novo, o TPC «não aplicável», uma frase
     * rápida, um material ou uma advertência aplicada ao registar. Um registo que já os tem
     * corrige-se sem os perder. Assim, nenhum registo fica com um valor que o código anterior à
     * Fase 1 não sabe ler, e reverter o código continua seguro (plano do esquema 57, correção 2).
     *
     * @param  array<string, mixed>  $validated
     */
    protected function guardPhaseOneOff(array $validated, ?EvidenceRecord $editing): void
    {
        if (self::phaseOneEnabled()) {
            return;
        }

        $unavailable = fn (string $field): ValidationException => ValidationException::withMessages([$field => __('Esta opção ainda não está disponível.')]);
        $kind = EvidenceKind::from((string) $validated['kind']);

        if (in_array($kind, self::PHASE_ONE_KINDS, true) && $editing?->kind !== $kind) {
            throw $unavailable('kind');
        }

        if (($validated['homework_status'] ?? null) === HomeworkStatus::NotApplicable->value && $editing?->homework_status !== HomeworkStatus::NotApplicable) {
            throw $unavailable('homework_status');
        }

        if (array_diff($this->quickPhrases($validated) ?? [], $editing->quick_phrases ?? []) !== []) {
            throw $unavailable('quick_phrases');
        }

        $materials = array_map('strval', (array) ($validated['materials'] ?? []));
        $had = $editing === null ? [] : $editing->materials->pluck('material_key')->map(fn (mixed $key): string => (string) $key)->all();

        if (array_diff($materials, $had) !== []) {
            throw $unavailable('materials');
        }

        if ((bool) ($validated['apply_warning'] ?? false)) {
            throw $unavailable('apply_warning');
        }
    }

    /**
     * «☐ Aplicar advertência (G2)» só num facto que a pode motivar, de alunos, numa turma escolar.
     * Recusado ANTES de gravar o que quer que seja.
     *
     * @param  array<string, mixed>  $validated
     */
    protected function guardWarningOnEntry(SchoolClass $class, array $validated): void
    {
        if (! LinkWarningToFacts::schoolClasses()->whereKey($class->getKey())->exists()) {
            abort(404);
        }

        $kind = EvidenceKind::from($validated['kind']);

        if ($kind === EvidenceKind::EquipmentUnavailable) {
            throw ValidationException::withMessages(['apply_warning' => __('O equipamento indisponível não é imputável ao aluno e não pode motivar uma advertência.')]);
        }

        if (! EvidenceRecord::kindCanMotivateWarning($kind, HomeworkStatus::tryFrom((string) ($validated['homework_status'] ?? '')))) {
            throw ValidationException::withMessages(['apply_warning' => __('A advertência só se aplica a atrasos, faltas de material, TPC não realizados ou parcialmente realizados e observações comportamentais.')]);
        }

        if ($validated['enrollment_ids'] === []) {
            throw ValidationException::withMessages(['apply_warning' => __('A advertência aplica-se a um aluno: escolha pelo menos um.')]);
        }
    }

    /**
     * A advertência que o professor decidiu aplicar ao registar o facto, na mesma transação: uma
     * ocorrência disciplinar G2 do mesmo aluno, na mesma data, com o esquema novo, e a ligação.
     * A descrição é facultativa SÓ aqui — o facto já diz o que aconteceu; a ocorrência formal do
     * formulário continua a pedi-la.
     */
    protected function applyWarningTo(EvidenceRecord $fact): EvidenceRecord
    {
        $warning = EvidenceRecord::create([
            'class_id' => $fact->class_id,
            'lesson_id' => $fact->lesson_id,
            'enrollment_id' => $fact->enrollment_id,
            'occurred_at' => $fact->occurred_at,
            'kind' => EvidenceKind::Incident->value,
            'disciplinary_severity' => DisciplinarySeverity::Grade2->value,
            'severity_scheme' => DisciplinarySeverity::CURRENT_SCHEME,
            'description' => '',
            'created_by' => $this->user()->getKey(),
        ]);

        // The same server rules as a later link (same student, class, organization; eligible
        // fact; no other warning) — by construction here, checked anyway.
        app(LinkWarningToFacts::class)($warning, [$fact], $this->user(), audited: false);

        return $warning;
    }

    /**
     * «Associar a registos anteriores»: os factos elegíveis do mesmo aluno e da mesma turma, até à
     * data da advertência, por data. Os que já têm OUTRA advertência vêm assinalados e não se
     * podem escolher; nenhum vem pré-marcado (nunca presumir).
     */
    public function warningFacts(EvidenceRecord $record, LinkWarningToFacts $link): JsonResponse
    {
        // Passo A: associar ainda não se oferece (retirar um facto continua possível).
        abort_unless(self::phaseOneEnabled(), 404);

        $class = $link->schoolClassOf($record);
        Gate::authorize('writeRecords', $class);

        if (! $record->isLinkableWarning() || $record->enrollment_id === null) {
            throw ValidationException::withMessages(['facts' => __('Só uma advertência (G2) de um aluno pode ser associada a registos.')]);
        }

        $facts = EvidenceRecord::query()
            ->forClass($class->id)
            ->where('enrollment_id', $record->enrollment_id)
            ->whereKeyNot($record->getKey())
            ->where('occurred_at', '<=', $record->occurred_at->copy()->endOfDay())
            ->with('consequences')
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (EvidenceRecord $fact): bool => $fact->isWarningEligibleFact());

        return response()->json([
            'warning' => ['ulid' => $record->ulid, 'occurred_at' => $record->occurred_at->toIso8601String()],
            'facts' => $facts->map(function (EvidenceRecord $fact) use ($record): array {
                $warning = $fact->consequences->first();

                return [
                    'ulid' => $fact->ulid,
                    'kind' => $fact->kind->value,
                    'kind_label' => $fact->kind->label(),
                    'detail_label' => $this->detailLabel($fact),
                    'occurred_at' => $fact->occurred_at->toIso8601String(),
                    'linked' => $warning !== null && $warning->is($record),
                    'linked_elsewhere' => $warning !== null && ! $warning->is($record),
                    // Nada vem marcado: nunca presumir o que o professor quer associar (protótipo de 23/12).
                    'preselected' => false,
                ];
            })->values()->all(),
        ]);
    }

    public function linkWarningFacts(Request $request, EvidenceRecord $record, LinkWarningToFacts $link): RedirectResponse
    {
        abort_unless(self::phaseOneEnabled(), 404);

        $validated = $request->validate([
            'facts' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINKED_FACTS],
            'facts.*' => ['string', 'distinct', 'max:32'],
        ]);

        // Pelo escopo da organização: o ulid de outra organização não existe aqui (404). Os
        // eliminados encontram-se para a recusa dizer porquê.
        $facts = EvidenceRecord::withTrashed()->whereIn('ulid', $validated['facts'])->get();

        if ($facts->count() !== count($validated['facts'])) {
            abort(404);
        }

        $created = $link($record, $facts, $this->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => $created === 0
            ? __('Estes registos já estavam associados a esta advertência.')
            : __('Advertência associada.')]);

        return back();
    }

    public function unlinkWarningFact(EvidenceRecord $record, EvidenceRecord $fact, UnlinkWarningFact $unlink): RedirectResponse
    {
        $unlink($record, $fact, $this->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Registo retirado da advertência.')]);

        return back();
    }

    /**
     * Uma ligação advertência ↔ facto prende os dois registos ao que a tornou válida (condição 5):
     * um facto associado não muda para um tipo que não pode motivar uma advertência (o equipamento
     * indisponível incluído) nem para outro aluno; uma advertência associada continua uma
     * advertência do mesmo aluno. Recusado ANTES de gravar.
     *
     * @param  array<string, mixed>  $validated
     */
    protected function guardWarningLinks(EvidenceRecord $record, array $validated): void
    {
        $kind = EvidenceKind::from($validated['kind']);
        $enrollmentId = isset($validated['enrollment_id']) ? (int) $validated['enrollment_id'] : null;
        $sameStudent = $enrollmentId !== null && $enrollmentId === (int) $record->enrollment_id;

        $isLinkedFact = EvidenceRecordConsequence::query()->live()->where('fact_record_id', $record->getKey())->exists();

        if ($isLinkedFact && ! EvidenceRecord::kindCanMotivateWarning($kind, HomeworkStatus::tryFrom((string) ($validated['homework_status'] ?? '')))) {
            throw ValidationException::withMessages(['kind' => __('Este registo está associado a uma advertência. Retire a associação antes de mudar o tipo.')]);
        }

        if ($isLinkedFact && ! $sameStudent) {
            throw ValidationException::withMessages(['enrollment_id' => __('Este registo está associado a uma advertência. Retire a associação antes de mudar o aluno.')]);
        }

        $isLinkedWarning = EvidenceRecordConsequence::query()->live()->where('consequence_record_id', $record->getKey())->exists();
        $staysWarning = $kind === EvidenceKind::Incident && ($validated['disciplinary_severity'] ?? null) === DisciplinarySeverity::Grade2->value;

        if ($isLinkedWarning && (! $staysWarning || ! $sameStudent)) {
            throw ValidationException::withMessages(['kind' => __('Esta advertência está associada a registos. Retire as associações antes de mudar o tipo, a gravidade ou o aluno.')]);
        }

        // B6 também ao corrigir: um facto associado nunca fica com data posterior à da sua
        // advertência, nem a advertência com data anterior a um dos seus factos.
        $date = isset($validated['occurred_at']) ? Carbon::parse((string) $validated['occurred_at'])->toDateString() : null;

        if ($date !== null && $isLinkedFact) {
            $warningDate = EvidenceRecord::query()
                ->whereIn('id', EvidenceRecordConsequence::query()->live()->where('fact_record_id', $record->getKey())->select('consequence_record_id'))
                ->value('occurred_at');

            if ($warningDate !== null && $date > Carbon::parse($warningDate)->toDateString()) {
                throw ValidationException::withMessages(['occurred_at' => __('Este registo está associado a uma advertência de uma data anterior. Retire a associação antes de mudar a data.')]);
            }
        }

        if ($date !== null && $isLinkedWarning) {
            $latestFact = EvidenceRecord::query()
                ->whereIn('id', EvidenceRecordConsequence::query()->live()->where('consequence_record_id', $record->getKey())->select('fact_record_id'))
                ->max('occurred_at');

            if ($latestFact !== null && $date < Carbon::parse($latestFact)->toDateString()) {
                throw ValidationException::withMessages(['occurred_at' => __('Esta advertência está associada a registos de uma data posterior. Retire as associações antes de mudar a data.')]);
            }
        }
    }

    /**
     * O que a submissão grava em cada registo, além da identidade (turma, aluno, autor, chave).
     * É ESTA lista que se compara num reenvio: um campo novo do registo tem de entrar aqui e em
     * submissionFieldLabels() — RecordSubmissionReconciliationTest falha se ficar de fora.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function submissionAttributes(array $validated): array
    {
        $phrases = $this->quickPhrases($validated);

        return [
            'kind' => $validated['kind'],
            // The DB column is NOT NULL — an omitted, optional description (§4.4)
            // is stored as empty, never as a null that would fail the insert. Fase 1: sem
            // texto, a descrição é a das frases rápidas escolhidas.
            'description' => $this->descriptionOf($validated, $phrases),
            'occurred_at' => $validated['occurred_at'],
            'disciplinary_severity' => $validated['disciplinary_severity'] ?? null,
            // G2: every incident written from this version on reads with the new scheme.
            // Passo A (chave desligada): a leitura histórica, como até aqui — o rótulo novo chega com a Fase 1.
            'severity_scheme' => $validated['kind'] === EvidenceKind::Incident->value && self::phaseOneEnabled() ? DisciplinarySeverity::CURRENT_SCHEME : null,
            'homework_status' => $validated['homework_status'] ?? null,
            'participation_level' => $validated['participation_level'] ?? null,
            'activity_evaluation' => $validated['activity_evaluation'] ?? null,
            // Q9: o mesmo valor que se grava — sem o campo, uma atividade fica incluída.
            'activity_include_in_report' => $this->includeInReports($validated),
            'domain_id' => $validated['domain_id'] ?? null,
            // Fase 1 (esquema 57).
            'unavailability_reason' => $validated['unavailability_reason'] ?? null,
            'quick_phrases' => $phrases,
            'lesson_id' => $validated['lesson_id'] ?? null,
        ];
    }

    /** @return array<string, string> */
    protected function submissionFieldLabels(): array
    {
        return [
            'kind' => __('tipo'),
            'description' => __('descrição'),
            'occurred_at' => __('data'),
            'disciplinary_severity' => __('gravidade'),
            'severity_scheme' => __('gravidade'),
            'homework_status' => __('situação'),
            'participation_level' => __('participação'),
            'activity_evaluation' => __('avaliação'),
            'activity_include_in_report' => __('inclusão no relatório'),
            'domain_id' => __('domínio'),
            'unavailability_reason' => __('motivo'),
            'quick_phrases' => __('frases rápidas'),
            'lesson_id' => __('aula'),
        ];
    }

    /**
     * O QUE DIFERE entre um registo gravado por esta submissão e o que o formulário traz agora.
     * Vazio = é o mesmo registo. Os dois lados passam pelas mesmas conversões do modelo (um
     * «0» é o mesmo que false); da data conta só o dia.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $materialKeys  Fase 1: as chaves dos materiais que o formulário traz
     * @return list<string> nomes dos campos, para o professor — nunca valores nem alunos
     */
    protected function submissionDifferences(EvidenceRecord $record, ?int $enrollmentId, array $attributes, array $materialKeys = []): array
    {
        $sent = (new EvidenceRecord)->fill($attributes);
        $comparable = fn (mixed $value): ?string => match (true) {
            $value === null => null,
            $value instanceof \BackedEnum => (string) $value->value,
            $value instanceof \DateTimeInterface => Carbon::instance($value)->timezone((string) config('app.timezone'))->toDateString(),
            is_bool($value) => $value ? '1' : '0',
            is_array($value) => (string) json_encode(array_values($value)),
            default => (string) $value,
        };
        $labels = $this->submissionFieldLabels();
        $differences = [];

        foreach (array_keys($attributes) as $field) {
            // Passo A: a aula de origem não se escreve, por isso também não é uma diferença.
            if ($field === 'lesson_id' && ! self::phaseOneEnabled()) {
                continue;
            }

            if ($comparable($record->getAttribute($field)) !== $comparable($sent->getAttribute($field))) {
                $differences[] = $labels[$field] ?? $field;
            }
        }

        // Fase 1: os materiais da situação, sem ordem.
        $recorded = $record->materials->pluck('material_key')->map(fn (mixed $key): string => (string) $key)->sort()->values()->all();
        $wanted = $materialKeys;
        sort($wanted);

        if ($recorded !== $wanted) {
            $differences[] = __('materiais');
        }

        // O registo pode ter sido entretanto corrigido na lista para outro aluno.
        if ($record->enrollment_id !== $enrollmentId) {
            $differences[] = __('aluno');
        }

        return $differences;
    }

    /**
     * Os registos desta submissão, DESTE autor e nesta turma, incluindo os eliminados.
     *
     * @return Collection<int, EvidenceRecord>
     */
    protected function savedBySubmission(SchoolClass $class, string $key): Collection
    {
        return EvidenceRecord::withTrashed()
            ->forClass($class->id)
            ->where('created_by', $this->user()->getKey())
            ->where('submission_key', $key)
            ->with('materials')
            ->orderBy('id')
            ->get();
    }

    /**
     * A versão do que o professor viu quando se lhe perguntou: o formulário e cada registo tal
     * como está. Se qualquer um mudar até à resposta, volta a perguntar-se.
     *
     * @param  Collection<int, EvidenceRecord>  $saved
     * @param  list<int|null>  $targets
     * @param  array<string, mixed>  $attributes
     */
    protected function submissionVersion(Collection $saved, array $targets, array $attributes): string
    {
        sort($targets);

        return sha1((string) json_encode([
            $targets,
            $attributes,
            $saved->map(fn (EvidenceRecord $record): array => [
                $record->getRawOriginal(),
                $record->relationLoaded('materials') ? $record->materials->pluck('material_key')->sort()->values()->all() : [],
            ])->all(),
        ]));
    }

    /**
     * A pergunta ao professor. Nada se escreveu. Sem nomes: só contagens e nomes de campos.
     * Diz, por opção oferecida, quantos registos são criados e quantos alterados.
     *
     * @param  list<string>  $options
     * @param  array<string, array{correct: list<mixed>, create: list<int|null>, superseded: int, unchanged: int, removed: int, left: int}>  $plans
     * @param  list<string>  $fields
     */
    protected function submissionConflict(string $version, array $options, array $plans, int $differing, int $uncorrectable, int $removed, int $moved, array $fields, bool $stale): ValidationException
    {
        $count = fn (string $message, int $number): string => trans_choice($message, $number, ['count' => $number, 'fields' => implode(', ', $fields)]);
        $creates = fn (int $number): string => $number === 0
            ? __('não cria registos')
            : $count('cria :count registo|cria :count registos', $number);
        $sentences = $stale ? [__('Os dados mudaram entretanto; confirme novamente.')] : [];

        if ($differing > 0) {
            $sentences[] = $count('Uma tentativa anterior já tinha guardado :count registo deste formulário, com dados diferentes (:fields).|Uma tentativa anterior já tinha guardado :count registos deste formulário, com dados diferentes (:fields).', $differing);
        }

        if ($uncorrectable > 0) {
            $sentences[] = $count(':count desses registos foi alterado depois de gravado e não é substituído a partir daqui. Depois de responder, corrija-o na lista.|:count desses registos foram alterados depois de gravados e não são substituídos a partir daqui. Depois de responder, corrija-os na lista.', $uncorrectable);
        }

        if ($removed > 0) {
            $sentences[] = $count('Uma tentativa anterior tinha guardado :count registo deste formulário que entretanto foi eliminado.|Uma tentativa anterior tinha guardado :count registos deste formulário que entretanto foram eliminados.', $removed);
            $sentences[] = __('O que foi eliminado não volta a ser gravado. Depois de responder, registe de novo apenas o aluno em causa.');
        }

        if ($moved > 0) {
            $sentences[] = $count(':count registo passou entretanto para outro aluno e não é recriado.|:count registos passaram entretanto para outro aluno e não são recriados.', $moved);
            $sentences[] = __('Se houver um facto novo para o aluno de onde saiu, depois de responder registe-o de novo, escolhendo apenas esse aluno.');
        }

        $sentences[] = __('Nada foi gravado agora.');
        $effects = [];
        $missing = 0;

        foreach ($options as $option) {
            $plan = $plans[$option];
            $created = count($plan['create']);

            if ($option === 'update') {
                $label = $uncorrectable > 0 ? __('Corrigir os restantes') : __('Corrigir o que ficou guardado');
                $effects[] = $label.': '.$count('altera :count registo|altera :count registos', count($plan['correct'])).'; '.$creates($created).'.';
            } elseif ($option === 'new') {
                $effects[] = __('Guardar como novo registo').': '.$creates($created).'; '.__('os registos anteriores mantêm-se.');
            } else {
                $missing = $created;
                $label = $created === 0 ? __('Manter como está') : __('Gravar só o que falta');
                $effects[] = $label.': '.$creates($created).($differing + $removed > 0 ? '; '.__('o que está no formulário não substitui o que já está guardado e o formulário é limpo') : '').'.';
            }
        }

        return ValidationException::withMessages([
            'submission_conflict' => implode(' ', $sentences),
            'submission_conflict_effects' => implode("\n", $effects),
            'submission_conflict_options' => implode('|', [...$options, ...($removed > 0 ? ['recreate'] : [])]),
            'submission_conflict_missing' => (string) $missing,
            'submission_conflict_uncorrectable' => (string) $uncorrectable,
            'submission_version' => $version,
        ]);
    }

    /**
     * Q13 — a data não pode ser POSTERIOR A HOJE, comparada pelo DIA no fuso da aplicação: um
     * «2026-10-12T23:30» de hoje é aceite (o `before_or_equal:today` comparava com a meia-noite).
     */
    protected function notInTheFuture(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            try {
                $day = Carbon::parse((string) $value)->timezone((string) config('app.timezone'))->toDateString();
            } catch (\Throwable) {
                return; // a regra «date» já diz que o valor não é uma data
            }

            if ($day > now()->timezone((string) config('app.timezone'))->toDateString()) {
                $fail(__('A data não pode ser posterior a hoje. Um registo diz respeito a algo que já aconteceu.'));
            }
        };
    }

    protected function sameDay(string $value, \DateTimeInterface $stored): bool
    {
        try {
            $timezone = (string) config('app.timezone');

            return Carbon::parse($value)->timezone($timezone)->toDateString() === Carbon::instance($stored)->timezone($timezone)->toDateString();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * O contexto de uma aula para o formulário: a data (no fuso da aplicação), um rótulo curto e
     * o id que o formulário envia para guardar a associação (Fase 1).
     *
     * @return array{id: int, ulid: string, date: string, label: string}
     */
    protected function lessonContext(Lesson $lesson): array
    {
        $start = $lesson->starts_at->copy()->timezone((string) config('app.timezone'));
        $number = $lesson->lesson_number === null ? '' : __('Aula n.º :number, ', ['number' => $lesson->lesson_number]);

        return [
            // Fase 1: o que o formulário envia como `lesson_id` para associar o registo à aula.
            'id' => (int) $lesson->getKey(),
            'ulid' => $lesson->ulid,
            'date' => $start->format('Y-m-d'),
            'label' => $number.$start->format('d/m').', '.$start->format('H:i'),
        ];
    }

    /**
     * Um `false` fora de uma atividade não é uma escolha: há registos restaurados que o trazem
     * gravado, e o formulário devolve-o ao editar. Ignora-se, em vez de recusar a edição. Um
     * `true` continua a ser recusado pelas regras.
     */
    protected function discardInclusionOutsideActivities(Request $request): void
    {
        if ($request->input('kind') !== EvidenceKind::Activity->value
            && in_array($request->input('activity_include_in_report'), [false, 0, '0'], true)) {
            $request->merge(['activity_include_in_report' => null]);
        }
    }

    /**
     * Q9 — «Excluir dos relatórios» desmarcado por omissão: uma atividade sem escolha explícita
     * fica incluída. Os outros tipos não têm este campo.
     *
     * Numa edição que não traga o campo, fica o que a atividade já tinha: omitir não volta a
     * incluir o que o professor excluiu.
     *
     * @param  array<string, mixed>  $validated
     */
    protected function includeInReports(array $validated, ?EvidenceRecord $editing = null): ?bool
    {
        if (($validated['kind'] ?? null) !== EvidenceKind::Activity->value) {
            return null;
        }

        if (($validated['activity_include_in_report'] ?? null) !== null) {
            return (bool) $validated['activity_include_in_report'];
        }

        return $editing?->kind === EvidenceKind::Activity ? $editing->activity_include_in_report : true;
    }

    /**
     * Q13 — um acontecimento registado já aconteceu: a data não pode ser futura. O registo
     * retroativo continua livre. «Hoje» é o dia no fuso da aplicação.
     *
     * @return array<string, string>
     */
    protected function dateMessages(): array
    {
        return [
            'occurred_at.before_or_equal' => __('A data não pode ser posterior a hoje. Um registo diz respeito a algo que já aconteceu.'),
        ];
    }

    /**
     * The save toast, completed by what the follow-up did — a new alert or an
     * occurrence no period covers. The alert itself is persistent; this only
     * tells the teacher at the moment it happened.
     *
     * @param  array{label: string, href: string, method?: string, data?: array<string, mixed>}|null  $undo
     */
    protected function flashWithFollowup(string $message, RecordFollowupOutcome $followup, ?array $undo = null, bool $persistent = false): void
    {
        $sentences = $followup->toastSentences();
        $consult = $followup->consultHref();

        $toast = [
            'type' => $followup->hasAlerts() || $persistent ? 'warning' : ($sentences === [] ? 'success' : 'info'),
            'message' => trim($message.' '.implode(' ', $sentences)),
        ];

        // Um aviso que pede atenção não desaparece sozinho.
        if ($persistent) {
            $toast['persistent'] = true;
        }

        // Desfazer é a ação principal: um toque acidental corrige-se ali. «Consultar» leva ao
        // alerta, que é onde está o detalhe que o aviso não mostra (Q11).
        if ($undo !== null) {
            $toast['action'] = $undo;
        }

        if ($consult !== null) {
            $toast[$undo === null ? 'action' : 'secondaryAction'] = ['label' => __('Consultar'), 'href' => $consult];
        }

        Inertia::flash('toast', $toast);
    }

    /**
     * The homework grid of one calendar day: EVERY student who was in the
     * class that day (HomeworkGridRoster), with the marking already saved, if
     * any. Homework batches deliberately have no persisted batch model:
     * class + kind + calendar date is their authoring identity.
     */
    public function homeworkBatch(Request $request, SchoolClass $class, HomeworkGridRoster $roster): JsonResponse
    {
        Gate::authorize('writeRecords', $class);

        $validated = $request->validate([
            'occurred_at' => ['required', 'date_format:Y-m-d'],
        ]);

        return response()->json([
            'occurred_at' => $validated['occurred_at'],
            'enrollments' => $roster->for($class, $validated['occurred_at'])['rows'],
        ]);
    }

    /**
     * Saves the rows of the homework grid the teacher changed. A blank status
     * means «Não verificado»: an existing marking of that day is soft-deleted,
     * while a row that never existed remains a no-op.
     *
     * PER STUDENT, NEVER PER GRID:
     * - Each row carries `expected`, the version of the marking the teacher
     *   saw (HomeworkGridRoster::versionOf). With the class locked, a row
     *   whose marking changed in between (edited, created or removed in
     *   another session) is NOT written: it comes back as a conflict with
     *   what is there now. The other rows are saved normally — someone
     *   changing a different student never blocks this one.
     * - A row already in the state asked for counts as saved, whatever its
     *   version: a request repeated after a lost connection, or the same
     *   choice made in two tabs, is never a conflict and never a duplicate.
     * - A new marking needs a student who belonged to the class ON THAT DAY,
     *   even if they left since; correcting an existing marking is never
     *   refused; two homework records of that day are never written through
     *   the grid (they are distinct and are not merged by the date).
     *
     * The outcome per row goes back as flash `homework_save` (saved, unchanged,
     * conflicts) — and the toast never says «guardado» when some row was not.
     * A request without `expected` (an older page) saves as before.
     */
    public function updateHomeworkBatch(Request $request, SchoolClass $class, UsageRecorder $usage, HomeworkGridRoster $roster): RedirectResponse
    {
        Gate::authorize('writeRecords', $class);

        $validated = $request->validate([
            'occurred_at' => ['required', 'date_format:Y-m-d', $this->notInTheFuture()],
            'rows' => ['present', 'array'],
            'rows.*.enrollment_id' => ['required', 'integer', 'distinct'],
            'rows.*.homework_status' => ['nullable', Rule::enum(HomeworkStatus::class)],
            'rows.*.description' => ['nullable', 'string', 'max:1000'],
            'rows.*.expected' => ['nullable', 'string', 'max:64'],
        ], $this->dateMessages());

        $date = $validated['occurred_at'];
        $enrollmentIds = array_map('intval', array_column($validated['rows'], 'enrollment_id'));
        // Membership against everyone who was ever on the roll — the per-row
        // rules below decide what may be created.
        $this->guardCrossReferences($class, ['enrollment_ids' => $enrollmentIds]);

        $touched = 0;
        $saved = [];
        $unchanged = [];
        $conflicts = [];

        $followup = DB::transaction(function () use ($class, $validated, $date, $enrollmentIds, $roster, &$touched, &$saved, &$unchanged, &$conflicts): RecordFollowupOutcome {
            // There is deliberately no batch table or uniqueness constraint.
            // Locking the existing parent serializes two saves (two tabs
            // creating the same first marking included), where no
            // EvidenceRecord row exists yet for lockForUpdate() to lock.
            SchoolClass::query()->whereKey($class->id)->lockForUpdate()->firstOrFail();

            $existingRecords = $roster->recordsOn($class, $date)
                ->whereIn('enrollment_id', $enrollmentIds)
                ->lockForUpdate()
                ->get()
                ->groupBy('enrollment_id');

            $enrollments = Enrollment::query()->whereIn('id', $enrollmentIds)->get()->keyBy('id');

            // 1. What can never be written through the grid refuses the whole
            //    request before anything is written.
            foreach ($validated['rows'] as $row) {
                $own = $existingRecords->get($row['enrollment_id'], collect());

                if ($own->count() > 1) {
                    throw ValidationException::withMessages([
                        'rows' => __('Um aluno tem mais do que um registo de TPC nesta data. Corrija-os um a um na pesquisa de registos.'),
                    ]);
                }

                // Passo A (Fase 1 desligada): «não aplicável» só num TPC que já o era.
                if (! self::phaseOneEnabled()
                    && ($row['homework_status'] ?? null) === HomeworkStatus::NotApplicable->value
                    && $own->first()?->homework_status !== HomeworkStatus::NotApplicable) {
                    throw ValidationException::withMessages(['rows' => __('Esta opção ainda não está disponível.')]);
                }

                // G2 (condição 5): um TPC associado a uma advertência não passa, pela grelha, para uma
                // situação que não a pode motivar. Eliminá-lo (repor) continua possível e apaga a ligação.
                $linked = $own->first();
                $wanted = HomeworkStatus::tryFrom((string) ($row['homework_status'] ?? ''));

                if ($linked !== null && $wanted !== null && $wanted !== $linked->homework_status
                    && ! EvidenceRecord::kindCanMotivateWarning(EvidenceKind::Homework, $wanted)
                    && EvidenceRecordConsequence::query()->live()->where('fact_record_id', $linked->getKey())->exists()) {
                    throw ValidationException::withMessages(['rows' => __('Um destes TPC está associado a uma advertência. Retire a associação antes de mudar a situação.')]);
                }

                if ($own->isEmpty() && ($row['homework_status'] ?? null) !== null) {
                    $eligibility = $roster->eligibilityOn($enrollments->get($row['enrollment_id']), $date);

                    if ($eligibility === HomeworkGridRoster::UNDETERMINED) {
                        throw ValidationException::withMessages([
                            'rows' => __('Não se sabe se um dos alunos pertencia à turma nesta data: a inscrição não está ativa e não tem data de saída. Registe a data de saída na turma para o poder marcar.'),
                        ]);
                    }

                    if ($eligibility !== HomeworkGridRoster::ELIGIBLE) {
                        throw ValidationException::withMessages([
                            'rows' => __('Um dos alunos não pertencia à turma nesta data e não pode receber uma marcação de TPC deste dia.'),
                        ]);
                    }
                }
            }

            // 2. Per student: already as asked, changed meanwhile, or to write.
            $toWrite = [];

            foreach ($validated['rows'] as $row) {
                $enrollmentId = (int) $row['enrollment_id'];
                $own = $existingRecords->get($enrollmentId, collect());
                /** @var EvidenceRecord|null $record */
                $record = $own->first();
                $wantedStatus = $row['homework_status'] ?? null;
                $wantedDescription = $wantedStatus === null ? '' : ($row['description'] ?? '');
                $currentStatus = $record?->homework_status?->value;
                $currentDescription = $record === null ? '' : $record->description;

                if ($currentStatus === $wantedStatus && ($wantedStatus === null || $currentDescription === $wantedDescription)) {
                    $unchanged[] = $enrollmentId;

                    continue;
                }

                $expected = $row['expected'] ?? null;
                $current = $roster->versionOf($own);

                if ($expected !== null && $expected !== $current) {
                    $conflicts[] = [
                        'enrollment_id' => $enrollmentId,
                        'homework_status' => $currentStatus,
                        'description' => $currentDescription,
                        'version' => $current,
                        'change' => match (true) {
                            $record === null => 'removed',
                            $expected === HomeworkGridRoster::VERSION_NONE => 'created',
                            default => 'changed',
                        },
                        'at' => $record?->updated_at?->toIso8601String() ?? $this->lastRemovalOf($class, $enrollmentId, $date),
                    ];

                    continue;
                }

                $toWrite[] = ['row' => $row, 'record' => $record];
            }

            // Only a row actually written as «Não realizado» can add to the
            // follow-up; a conflict or an unchanged row moves nothing.
            $snapshot = $this->followupAlerts->before($class, array_map(fn (array $item): array => [
                'enrollment_id' => (int) $item['row']['enrollment_id'],
                'category' => RecordFollowupCategory::fromRecord(EvidenceKind::Homework, HomeworkStatus::tryFrom((string) ($item['row']['homework_status'] ?? ''))),
                'date' => Carbon::parse($date),
            ], $toWrite));

            foreach ($toWrite as ['row' => $row, 'record' => $record]) {
                $saved[] = (int) $row['enrollment_id'];

                if (($row['homework_status'] ?? null) === null) {
                    if ($record?->delete() === true) {
                        $touched++;
                    }

                    continue;
                }

                $values = [
                    'occurred_at' => $date,
                    'homework_status' => $row['homework_status'],
                    'description' => $row['description'] ?? '',
                ];

                if ($record !== null) {
                    $record->fill($values);

                    if ($record->isDirty()) {
                        $record->save();
                        $touched++;
                    }

                    continue;
                }

                EvidenceRecord::create(array_merge($values, [
                    'class_id' => $class->id,
                    'enrollment_id' => $row['enrollment_id'],
                    'kind' => EvidenceKind::Homework->value,
                    'created_by' => $this->user()->getKey(),
                ]));
                $touched++;
            }

            return $this->followupAlerts->after($snapshot);
        });

        if ($touched > 0) {
            $this->audit->record(
                'record.homework_batch_updated',
                $class,
                $this->user(),
                "Trabalho de casa guardado — {$class->label}.",
                ['class_id' => $class->id, 'occurred_at' => $date, 'count' => $touched],
            );

            // O lote não tem registo próprio: turma + dia é a sua identidade.
            $usage->action(UsageEventType::HomeworkBatchSaved, 'homework:'.$class->getKey().':'.$date, $touched);
        }

        Inertia::flash('homework_save', [
            'occurred_at' => $date,
            'saved' => $saved,
            'unchanged' => $unchanged,
            'conflicts' => $conflicts,
        ]);

        if ($conflicts !== []) {
            $done = count($saved) + count($unchanged);
            $pending = trans_choice(':count aluno alterado noutra sessão desde que abriu a grelha ficou por gravar — reveja-o antes de voltar a guardar.|:count alunos alterados noutra sessão desde que abriu a grelha ficaram por gravar — reveja-os antes de voltar a guardar.', count($conflicts), ['count' => count($conflicts)]);
            $message = $done === 0
                ? __('Nada foi gravado:').' '.$pending
                : __('Gravação parcial:').' '.trans_choice(':count linha gravada|:count linhas gravadas', $done, ['count' => $done]).'; '.$pending;
            $sentences = $followup->toastSentences();

            Inertia::flash('toast', ['type' => 'warning', 'message' => trim($message.' '.implode(' ', $sentences))]);

            return back();
        }

        $this->flashWithFollowup($touched > 0 ? __('Trabalho de casa guardado.') : __('Não havia alterações por guardar.'), $followup);

        return back();
    }

    /**
     * When a student's marking of that day was last removed (put back to «Não
     * verificado» or deleted) — what a conflict says happened.
     */
    private function lastRemovalOf(SchoolClass $class, int $enrollmentId, string $date): ?string
    {
        $removed = EvidenceRecord::onlyTrashed()
            ->forClass($class->id)
            ->where('kind', EvidenceKind::Homework->value)
            ->where('enrollment_id', $enrollmentId)
            ->whereDate('occurred_at', $date)
            ->latest('deleted_at')
            ->first();

        return $removed?->deleted_at?->toIso8601String();
    }

    public function destroyHomeworkBatch(Request $request, SchoolClass $class): RedirectResponse
    {
        Gate::authorize('writeRecords', $class);

        $validated = $request->validate([
            'occurred_at' => ['required', 'date_format:Y-m-d'],
        ]);

        $deleted = 0;

        DB::transaction(function () use ($class, $validated, &$deleted): void {
            // The same class lock as every save, so a delete never lands
            // between a save's «before» and «after» follow-up counts.
            SchoolClass::query()->whereKey($class->id)->lockForUpdate()->firstOrFail();

            $rows = EvidenceRecord::query()
                ->forClass($class->id)
                ->where('kind', EvidenceKind::Homework->value)
                ->whereDate('occurred_at', $validated['occurred_at'])
                ->whereNotNull('enrollment_id')
                ->lockForUpdate()
                ->get();

            $deleted = $rows->count();
            $rows->each->delete();
        });

        if ($deleted > 0) {
            $this->audit->record(
                'record.homework_batch_deleted',
                $class,
                $this->user(),
                "Trabalho de casa eliminado — {$class->label}.",
                ['class_id' => $class->id, 'occurred_at' => $validated['occurred_at'], 'count' => $deleted],
            );
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Trabalho de casa eliminado.')]);

        return back();
    }

    public function update(Request $request, EvidenceRecord $record): RedirectResponse
    {
        $class = $record->schoolClass;
        Gate::authorize('writeRecords', $class);

        // Revisão #414 (M2): a regra das datas futuras só se aplica quando a data muda — um registo
        // antigo que já tinha data futura continua a poder ser corrigido (a descrição, por exemplo).
        $dateUnchanged = is_string($request->input('occurred_at'))
            && $this->sameDay($request->input('occurred_at'), $record->occurred_at);
        $this->discardInclusionOutsideActivities($request);
        $validated = $request->validate($this->rulesFor($request, $class, $record, checkFuture: ! $dateUnchanged), $this->dateMessages());

        $this->guardCrossReferences($class, $validated);
        $this->guardPhaseOneOff($validated, $record);
        // Passo A: a aula de origem não se escreve (fica a que o registo já tinha).
        $validated = $this->withoutPhaseOneLesson($validated);

        $followup = DB::transaction(function () use ($class, $record, $validated): RecordFollowupOutcome {
            SchoolClass::query()->whereKey($class->id)->lockForUpdate()->firstOrFail();

            // Dentro da transação e depois do trinco da turma: uma ligação criada entretanto
            // (noutro separador) conta, e a verificação e a escrita pertencem uma à outra.
            $this->guardWarningLinks($record->fresh() ?? $record, $validated);

            // An edit can move a record INTO a count — corrected into «Atraso»,
            // to another student, to a date in another period, or to «Não
            // realizado». Only the count it lands in can cross the threshold;
            // re-saving it unchanged leaves that count where it was.
            $snapshot = $this->followupAlerts->before($class, [[
                'enrollment_id' => isset($validated['enrollment_id']) ? (int) $validated['enrollment_id'] : null,
                'category' => RecordFollowupCategory::fromRecord(EvidenceKind::from($validated['kind']), HomeworkStatus::tryFrom((string) ($validated['homework_status'] ?? ''))),
                'date' => Carbon::parse($validated['occurred_at']),
            ]]);

            $kind = EvidenceKind::from($validated['kind']);
            $sameKind = $record->kind === $kind;

            // Fase 1 — o que um formulário anterior não envia mantém-se: as frases e os materiais
            // de um registo cujo tipo não mudou, e a aula. Mudar de tipo nunca deixa para trás as
            // frases ou os materiais do tipo anterior.
            $phrases = array_key_exists('quick_phrases', $validated)
                ? $this->quickPhrases($validated)
                : ($sameKind ? $record->quick_phrases : null);

            $record->update([
                'enrollment_id' => $validated['enrollment_id'] ?? null,
                'lesson_id' => array_key_exists('lesson_id', $validated) ? $validated['lesson_id'] : $record->lesson_id,
                'domain_id' => $validated['domain_id'] ?? null,
                'occurred_at' => $validated['occurred_at'],
                'kind' => $validated['kind'],
                'disciplinary_severity' => $validated['disciplinary_severity'] ?? null,
                // An edit keeps the scheme the occurrence was written under (a G2 of before
                // 2026-12 keeps its historical label); a record that only now becomes an
                // occurrence is written under the current one.
                // Só a MESMA gravidade guarda o esquema com que foi escrita (um G2 de antes de 2026-12
                // mantém o rótulo histórico); uma gravidade nova lê-se com o rótulo que o formulário
                // mostrou ao escolhê-la — o atual com a Fase 1 ligada, o histórico com ela desligada.
                'severity_scheme' => $kind !== EvidenceKind::Incident
                    ? null
                    : ($record->kind === EvidenceKind::Incident && $record->disciplinary_severity?->value === ($validated['disciplinary_severity'] ?? null)
                        ? $record->severity_scheme
                        : (self::phaseOneEnabled() ? DisciplinarySeverity::CURRENT_SCHEME : null)),
                'homework_status' => $validated['homework_status'] ?? null,
                'participation_level' => $validated['participation_level'] ?? null,
                'activity_evaluation' => $validated['activity_evaluation'] ?? null,
                'activity_include_in_report' => $this->includeInReports($validated, $record),
                'unavailability_reason' => $validated['unavailability_reason'] ?? null,
                'quick_phrases' => $phrases,
                'description' => $this->descriptionOf($validated, $phrases ?? []),
            ]);

            if (! $kind->carriesMaterials()) {
                $record->materials()->delete();
            } elseif (array_key_exists('materials', $validated)) {
                $this->syncMaterials($record, $this->materialsOf($validated));
            }

            return $this->followupAlerts->after($snapshot);
        });

        $this->audit->record(
            'record.updated',
            $record,
            $this->user(),
            'Registo atualizado.',
            ['class_id' => $class->id, 'evidence_record_id' => $record->id, 'kind' => $record->kind->value],
        );

        $this->flashWithFollowup(__('Registo atualizado.'), $followup);

        return back();
    }

    public function destroy(EvidenceRecord $record): RedirectResponse
    {
        Gate::authorize('writeRecords', $record->schoolClass);

        $class = $record->schoolClass;
        $recordId = $record->id;
        $kind = $record->kind->value;

        DB::transaction(function () use ($class, $record): void {
            SchoolClass::query()->whereKey($class->id)->lockForUpdate()->firstOrFail();
            $record->delete();
        });

        $this->audit->record(
            'record.deleted',
            $record,
            $this->user(),
            'Registo eliminado.',
            ['class_id' => $class->id, 'evidence_record_id' => $recordId, 'kind' => $kind],
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Registo removido.')]);

        return back();
    }

    /**
     * Shared between store() and update() — every field a kind needs is
     * required for that kind and prohibited for every other one, so a
     * record can never carry a stray value from a kind it isn't.
     *
     * @return array<string, array<int, mixed>>
     */
    protected function rulesFor(Request $request, SchoolClass $class, ?EvidenceRecord $editing = null, bool $checkFuture = true): array
    {
        $kind = $request->input('kind');
        $kind = is_string($kind) ? $kind : null;

        // Q2: o formulário pede texto só quando o tipo não diz o que aconteceu
        // (EvidenceKind::descriptionOptionalOnEntry). Um registo antigo que já estava sem
        // descrição pode ser corrigido sem ter de a inventar agora — o restauro de uma cópia
        // usa a regra larga, EvidenceKind::allowsEmptyDescription(). Fase 1: no progresso e na
        // dificuldade, uma frase rápida escolhida já diz o quê.
        $resolved = EvidenceKind::tryFrom((string) $kind);
        $phrasesChosen = is_array($request->input('quick_phrases')) && $request->input('quick_phrases') !== [];
        $descriptionOptional = ($resolved?->descriptionOptionalOnEntry() ?? false)
            || ($phrasesChosen && in_array($resolved, [EvidenceKind::Progress, EvidenceKind::Difficulty], true))
            || ($editing !== null && $resolved !== null && $editing->kind === $resolved && $editing->description === '' && $resolved->allowsEmptyDescription());
        $carriesMaterials = $resolved?->carriesMaterials() ?? false;

        return [
            'kind' => ['required', Rule::enum(EvidenceKind::class)],
            'description' => [
                Rule::requiredIf(! $descriptionOptional),
                'nullable', 'string', 'max:1000',
            ],
            'occurred_at' => $checkFuture ? ['required', 'date', $this->notInTheFuture()] : ['required', 'date'],
            'enrollment_id' => ['nullable', 'integer'],
            'domain_id' => ['nullable', 'integer'],
            // Required exactly for a disciplinary occurrence, never set for
            // any other kind — G1 ("Comportamento meritório") is its own
            // EvidenceKind, not a severity of this field. 'nullable' matters
            // here: the real form always sends every kind-specific field,
            // explicit `null` for whichever ones don't belong to the chosen
            // kind — without it, Rule::enum() rejects that null outright,
            // instead of prohibitedIf() being the only thing that runs.
            'disciplinary_severity' => [
                Rule::requiredIf($kind === EvidenceKind::Incident->value),
                Rule::prohibitedIf($kind !== EvidenceKind::Incident->value),
                'nullable', Rule::enum(DisciplinarySeverity::class),
            ],
            'homework_status' => [
                Rule::requiredIf($kind === EvidenceKind::Homework->value),
                Rule::prohibitedIf($kind !== EvidenceKind::Homework->value),
                'nullable', Rule::enum(HomeworkStatus::class),
            ],
            'participation_level' => [
                Rule::requiredIf($kind === EvidenceKind::Participation->value),
                Rule::prohibitedIf($kind !== EvidenceKind::Participation->value),
                'nullable', Rule::enum(ParticipationLevel::class),
            ],
            'activity_evaluation' => [
                Rule::requiredIf($kind === EvidenceKind::Activity->value),
                Rule::prohibitedIf($kind !== EvidenceKind::Activity->value),
                'nullable',
                Rule::enum(ActivityEvaluation::class),
            ],
            // Q9: uma atividade entra nos relatórios por omissão; o professor só age para a
            // excluir. Sem o campo, é «incluir» — um false explícito (de antes ou de agora) fica.
            'activity_include_in_report' => [
                Rule::prohibitedIf($kind !== EvidenceKind::Activity->value),
                'nullable', 'boolean',
            ],
            // Fase 1 — as frases rápidas: só chaves da biblioteca DO TIPO escolhido (um tipo sem
            // frases não aceita nenhuma).
            // No máximo dez: o texto composto cabe sempre nos 1000 carateres da descrição.
            'quick_phrases' => ['nullable', 'array', 'max:10'],
            'quick_phrases.*' => ['string', 'distinct', Rule::in($resolved === null ? [] : QuickPhraseLibrary::keysFor($resolved))],
            // Os materiais da situação: só na falta de material e no equipamento indisponível
            // (aqui pelo menos um). Chaves do catálogo ou dos materiais deste professor nesta
            // organização — também os que ocultou, para um registo antigo se poder corrigir.
            'materials' => [
                Rule::requiredIf($kind === EvidenceKind::EquipmentUnavailable->value),
                Rule::prohibitedIf(! $carriesMaterials),
                'nullable', 'array', 'max:20',
            ],
            'materials.*' => ['string', 'distinct', Rule::in($carriesMaterials ? array_keys(MaterialCatalogue::selectableFor($this->user())) : [])],
            'unavailability_reason' => [
                Rule::requiredIf($kind === EvidenceKind::EquipmentUnavailable->value),
                Rule::prohibitedIf($kind !== EvidenceKind::EquipmentUnavailable->value),
                'nullable', Rule::enum(UnavailabilityReason::class),
            ],
            // A aula de onde o registo partiu: da organização (pelo escopo, nunca um `exists:`) E
            // desta turma.
            'lesson_id' => [
                'nullable', 'integer',
                new BelongsToCurrentOrganization(Lesson::class),
                function (string $attribute, mixed $value, \Closure $fail) use ($class): void {
                    if (! Lesson::query()->whereKey($value)->where('class_id', $class->id)->exists()) {
                        $fail(__('A aula indicada não é desta turma.'));
                    }
                },
            ],
        ];
    }

    /**
     * As chaves das frases escolhidas, ou null quando não há nenhuma.
     *
     * @param  array<string, mixed>  $validated
     * @return list<string>|null
     */
    protected function quickPhrases(array $validated): ?array
    {
        $phrases = array_values(array_map('strval', (array) ($validated['quick_phrases'] ?? [])));

        return $phrases === [] ? null : $phrases;
    }

    /**
     * A descrição a guardar: a que o professor escreveu (ou editou) ganha sempre; sem texto, a das
     * frases escolhidas, pela ordem em que vieram. A coluna é NOT NULL — uma descrição facultativa
     * omitida guarda-se vazia (§4.4).
     *
     * @param  array<string, mixed>  $validated
     * @param  list<string>|null  $phrases
     */
    protected function descriptionOf(array $validated, ?array $phrases): string
    {
        $description = (string) ($validated['description'] ?? '');

        if ($description === '' && $phrases !== null && $phrases !== []) {
            return QuickPhraseLibrary::compose($phrases);
        }

        return $description;
    }

    /**
     * Os materiais escolhidos, com o rótulo de hoje (que fica guardado com o registo).
     *
     * @param  array<string, mixed>  $validated
     * @return list<array{material_key: string, label: string}>
     */
    protected function materialsOf(array $validated): array
    {
        $kind = EvidenceKind::tryFrom((string) ($validated['kind'] ?? ''));

        if ($kind === null || ! $kind->carriesMaterials()) {
            return [];
        }

        $labels = MaterialCatalogue::selectableFor($this->user());
        $materials = [];

        foreach ((array) ($validated['materials'] ?? []) as $key) {
            $key = (string) $key;

            if (isset($labels[$key])) {
                $materials[] = ['material_key' => $key, 'label' => mb_substr($labels[$key], 0, MaterialCatalogue::LABEL_MAX)];
            }
        }

        return $materials;
    }

    /**
     * @param  list<array{material_key: string, label: string}>  $materials
     */
    protected function syncMaterials(EvidenceRecord $record, array $materials): void
    {
        $record->materials()->delete();

        foreach ($materials as $material) {
            $record->materials()->create($material);
        }
    }

    /**
     * A targeted entry must point at a student OF THIS class, and a domain OF
     * THIS class's subject — not just anything in the organization. Checks
     * both the single `enrollment_id` (update()'s single-target edit) and the
     * `enrollment_ids` list (store()'s multi-student grid) in one pass.
     *
     * @param  array<string, mixed>  $validated
     */
    protected function guardCrossReferences(SchoolClass $class, array $validated, bool $isNew = false): void
    {
        $enrollmentIds = array_values(array_unique(array_filter(array_merge(
            [$validated['enrollment_id'] ?? null],
            $validated['enrollment_ids'] ?? [],
        ), fn ($id) => $id !== null)));

        // MEMBERSHIP AGAINST EVERYONE WHO WAS EVER ON THIS ROLL: a record made
        // in November belongs to November's students, and correcting it must
        // not fail because one of them has since moved class.
        if ($enrollmentIds !== [] && $class->enrollments()->whereIn('id', $enrollmentIds)->count() !== count($enrollmentIds)) {
            throw ValidationException::withMessages(['enrollment_ids' => __('Aluno inválido para esta turma.')]);
        }

        // A NEW record is about the class as it stands. Only on create, so an
        // edit to something already recorded can never be refused (§3.2, §3.3).
        if ($isNew && $enrollmentIds !== []
            && $class->activeEnrollments()->whereIn('id', $enrollmentIds)->count() !== count($enrollmentIds)) {
            throw ValidationException::withMessages([
                'enrollment_ids' => __('Um aluno que já não integra a turma não pode entrar num registo novo.'),
            ]);
        }
        if (($validated['domain_id'] ?? null) !== null
            && ! Domain::where('subject_id', $class->subject_id)->whereKey($validated['domain_id'])->exists()) {
            throw ValidationException::withMessages(['domain_id' => __('Domínio inválido para esta disciplina.')]);
        }
    }

    protected function user(): User
    {
        /** @var User $user */
        $user = request()->user();

        return $user;
    }
}
