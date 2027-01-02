<?php

namespace App\Http\Controllers;

use App\Actions\Lessons\AnnulTaughtLesson;
use App\Actions\Lessons\ClearLessonSummary;
use App\Actions\Lessons\DeleteLesson;
use App\Actions\Lessons\MarkLessonAsTaught;
use App\Actions\Lessons\RecordLessonOutcome;
use App\Actions\Lessons\RectifyLessonOutcome;
use App\Actions\Lessons\SaveLessonSummary;
use App\Actions\Lessons\SetLessonNumber;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Http\Requests\Lessons\AdministrativeRectifyLessonOutcomeRequest;
use App\Http\Requests\Lessons\AnnulTaughtLessonRequest;
use App\Http\Requests\Lessons\LessonSummaryContentRequest;
use App\Http\Requests\Lessons\LessonSummaryRequest;
use App\Http\Requests\Lessons\MarkLessonAsTaughtRequest;
use App\Http\Requests\Lessons\RecordLessonOutcomeRequest;
use App\Http\Requests\Lessons\RectifyLessonOutcomeRequest;
use App\Models\AcademicCalendarException;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LessonOutcome;
use App\Models\LessonStatus;
use App\Models\LessonSummary;
use App\Models\SchoolClass;
use App\Models\TeacherAbsenceReason;
use App\Models\User;
use App\Services\Lessons\CalendarReconciliationPresenter;
use App\Services\Lessons\LessonAttendanceRoster;
use App\Services\Lessons\LessonDayEvents;
use App\Services\Lessons\LessonPreparationContext;
use App\Services\Lessons\LessonReminders;
use App\Services\Lessons\NonTeachingDayConflicts;
use App\Services\Lessons\ShiftLessonPlanning;
use App\Support\Classroom\ClassroomAccess;
use App\Support\Entitlements\Entitlements;
use App\Support\Lessons\LessonNumberingFreeze;
use App\Support\Lessons\LessonOutcomeDetails;
use App\Support\Lessons\LessonOutcomeRectificationView;
use App\Support\Lessons\NotHeldOptions;
use App\Support\Usage\UsageEventType;
use App\Support\Usage\UsageRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LessonController extends Controller implements HasMiddleware
{
    use RefusesDuringImpersonation;

    /** A impressão digital do sumário não se conseguiu ler (ver summaryFingerprint()). */
    private const FINGERPRINT_UNAVAILABLE = 'unavailable';

    public function __construct(
        protected MarkLessonAsTaught $markLessonAsTaught,
        protected SaveLessonSummary $saveLessonSummary,
        protected ClearLessonSummary $clearLessonSummary,
        protected DeleteLesson $deleteLesson,
        protected LessonAttendanceRoster $attendanceRoster,
        protected RecordLessonOutcome $recordLessonOutcome,
        protected RectifyLessonOutcome $rectifyLessonOutcome,
        protected AnnulTaughtLesson $annulTaughtLesson,
        protected ShiftLessonPlanning $lessonPlanning,
        protected LessonDayEvents $dayEvents,
        protected Entitlements $entitlements,
        protected LessonPreparationContext $lessonContext,
        protected UsageRecorder $usage,
        protected SetLessonNumber $setLessonNumber,
        protected NonTeachingDayConflicts $calendarConflicts,
        protected CalendarReconciliationPresenter $calendarPresenter,
        protected LessonReminders $reminders,
    ) {}

    /**
     * @return list<string>
     */
    public static function middleware(): array
    {
        return ['module:lessons'];
    }

    public function show(Request $request, Lesson $lesson): Response
    {
        Gate::authorize('view', $lesson);
        $lesson->load(['schoolClass.subject', 'schoolClass.organization', 'classGroup', 'summary', 'plan']);

        return Inertia::render('lessons/Show', [
            'attendance' => $this->attendanceProp($lesson),
            // Os acontecimentos do Calendário do Ano Letivo que cobrem o dia
            // local desta aula, na mesma turma — nunca com o Calendário
            // trancado (o professor não pode ver o que não pode aceder), e
            // canRead() e não allows(): um plano só de leitura continua a ver
            // os seus próprios acontecimentos aqui, tal como no Calendário.
            'day_events' => $this->entitlements->canRead('calendar')
                ? $this->dayEvents->for($lesson, $this->user($request))
                : [],
            // «Esta aula cai num dia não letivo»: a exceção do ano que cobre o dia
            // local da aula, ou null. DERIVADA EM LEITURA — não há coluna: a aula
            // está em conflito enquanto o seu dia for de exceção.
            'calendar_conflict' => $this->calendarConflict($lesson, $this->user($request)),
            'lesson' => [
                'ulid' => $lesson->ulid,
                // Q6: a entrada para os registos a partir da aula — só com o módulo e quando quem
                // vê pode escrever registos nesta turma. O destino volta a perguntar tudo.
                'can_register_records' => $this->entitlements->allows('records')
                    && Gate::forUser($this->user($request))->allows('writeRecords', $lesson->schoolClass),
                'starts_at' => $lesson->starts_at->toIso8601String(),
                'ends_at' => $lesson->ends_at?->toIso8601String(),
                'status' => $lesson->status->value,
                'status_label' => $this->statusLabel($lesson->status),
                'lesson_number' => $lesson->lesson_number,
                // O fim de uma aula que corresponde a várias lições («11–12»), e
                // se o número foi indicado pelo professor (0.169.0). Uma ausência
                // do professor não tem lição: o ecrã não oferece o campo.
                'lesson_number_end' => $lesson->lesson_number_end,
                'lesson_number_manual' => $lesson->lesson_number_manual,
                'can_set_number' => $lesson->outcome === null || $lesson->outcome->isNumbered(),
                // Contenção da recuperação: o campo aparece só de leitura, com a frase.
                'numbering_frozen' => LessonNumberingFreeze::frozen(),
                // A versão do sumário que este ecrã viu — volta no PUT e no
                // DELETE para o servidor recusar uma gravação sobre texto mais novo.
                'summary_version' => $lesson->summary_version,
                // O resultado real da ocorrência (0.146.0) — NULL enquanto aberta.
                'outcome' => $lesson->outcome?->value,
                'outcome_label' => $lesson->outcome?->label(),
                // A categoria da ausência é um dado sobre o professor que a
                // registou: só a ele chega (LessonOutcomeDetails). Um colega,
                // observador incluído, vê o resultado e «reservado».
                ...LessonOutcomeDetails::for($lesson, $this->user($request)),
                'outcome_note' => $lesson->outcome_note,
                // As mesmas três recusas de RecordLessonOutcome::guard(), para
                // que o botão não prometa o que o servidor recusa.
                'can_record_outcome' => $this->user($request)->can('recordOutcome', $lesson)
                    && ! $lesson->isClosed()
                    && ! $lesson->attendanceRecorded()
                    && $this->lessonPlanning->closedLessonAfter($lesson) === null,
                'absence_reasons' => array_map(
                    fn (TeacherAbsenceReason $reason): array => ['value' => $reason->value, 'label' => $reason->label()],
                    TeacherAbsenceReason::cases(),
                ),
                'not_held_options' => NotHeldOptions::forPage(),
                // Registo retroativo: só quando a única coisa que impede o registo é haver
                // aulas posteriores já fechadas. As razões vão já, para o ecrã as dizer.
                'retroactive_outcome' => $this->retroactiveOutcome($request, $lesson),
                // Corrigir o resultado já registado: só chega ao titular do registo (o dado pode ser reservado).
                'outcome_rectification' => LessonOutcomeRectificationView::for($lesson, $this->user($request), $this->rectifyLessonOutcome),
                // Anular um «Lecionada» (0.194.0): só para quem pode (policy), com o destino do
                // sumário já decidido pelo servidor, para o diálogo dizer o que vai acontecer.
                'annul_taught' => $this->annulTaughtProps($request, $lesson),
                // Planeamento que desceu até aqui e já não coube em nenhuma
                // ocorrência até ao fim do ano (ShiftLessonPlanning).
                // Sem o parágrafo «Notas privadas: …» que um plano LEGADO possa ter
                // (issue #76): para TODOS os leitores, o titular incluído — o lembrete
                // dele vem em `personal_reminder`.
                'pending_plan' => LessonPreparationContext::publicPlan($lesson->plan?->planned_summary) ?: null,
                // O lembrete pessoal de QUEM VÊ, e só esse (LessonReminders é a única porta).
                'personal_reminder' => $this->reminders->for($lesson, $this->user($request)),
                // As duas ações destrutivas desta página decidem-se no
                // servidor e chegam ao ecrã já decididas: esconder um botão é
                // apresentação, e a recusa real vive em DeleteLesson e em
                // ClearLessonSummary, que a repetem por sua conta.
                // `can_update`: quem só observa a turma lê a aula e guarda o seu lembrete pessoal
                // (rota própria), mas não altera o sumário, a assiduidade nem o número.
                'can_update' => Gate::allows('update', $lesson),
                'can_delete' => ! $lesson->isClosed() && Gate::allows('delete', $lesson),
                'can_clear_summary' => Gate::allows('update', $lesson)
                    && ! $lesson->isTaught()
                    && $lesson->summary !== null
                    && trim($lesson->summary->content) !== '',
                // «8.º F» ou «8.º F · T1» — composto no servidor para que o
                // título, o cabeçalho e o `<Head>` digam todos a mesma coisa.
                'context_label' => $lesson->contextLabel(),
                // A Sala de Aula desta aula (experimental): só para quem a tem.
                'classroom_url' => ClassroomAccess::allows($this->user($request)) ? route('classroom.index', ['aula' => $lesson->ulid]) : null,
                'class_group_label' => $lesson->classGroup?->label,
                'school_class' => [
                    'ulid' => $lesson->schoolClass->ulid,
                    'label' => $lesson->schoolClass->label,
                    'subject' => $lesson->schoolClass->subject->name,
                ],
                'summary' => $lesson->summary === null ? null : [
                    'content' => $lesson->summary->content,
                    'resources' => $lesson->summary->resources,
                    'homework' => $lesson->summary->homework,
                    'reviewed_at' => $lesson->summary->reviewed_at?->toIso8601String(),
                ],
            ],
        ]);
    }

    /**
     * A exceção que cobre o dia, e o que a reconciliação faria a ESTA aula — a
     * MESMA classificação do aviso e de «Ver e corrigir»
     * (NonTeachingDayConflicts, no âmbito do professor), e não uma regra à
     * parte: `retirable` só é verdadeiro se «Ver e corrigir» a retirar mesmo
     * (A, ou B com o planeamento a descer), e `reasons` diz porquê quando não.
     *
     * NAS TURMAS DE QUEM VÊ, TODAS: «Ver e corrigir» classifica as turmas que o
     * utilizador leciona de uma vez — o limite de planeamentos por execução
     * (`batch_limit`) conta as B de todas elas —, por isso a página da aula
     * classifica o mesmo conjunto, e não só a turma da aula. Uma aula de uma
     * turma que o utilizador não leciona (o responsável a ver a aula de um
     * colega) fica sem classificação (`in_scope` falso): só os professores da
     * turma a corrigem.
     *
     * @return array{title: string, type: string, type_label: string, starts_on: string, ends_on: string, kind: string|null, retirable: bool, in_scope: bool, year_editable: bool, reasons: list<array{code: string, label: string}>}|null
     */
    private function calendarConflict(Lesson $lesson, User $viewer): ?array
    {
        $day = CarbonImmutable::instance($lesson->starts_at)->setTimezone('Europe/Lisbon')->toDateString();

        $exception = AcademicCalendarException::query()
            ->where('academic_year_id', $lesson->schoolClass->academic_year_id)
            ->whereDate('starts_on', '<=', $day)
            ->whereDate('ends_on', '>=', $day)
            ->orderBy('id')
            ->first();

        if ($exception === null) {
            return null;
        }

        $class = $lesson->schoolClass;
        /** @var AcademicYear|null $year */
        $year = $class->academicYear()->first();
        $row = null;
        $inScope = false;

        if ($year !== null) {
            $classes = SchoolClass::query()
                ->where('academic_year_id', $year->getKey())
                ->notArchived()
                ->taughtBy($viewer)->inSchool()
                ->orderBy('id')
                ->get();
            $inScope = $classes->contains(fn (SchoolClass $candidate): bool => (int) $candidate->getKey() === (int) $class->getKey());

            foreach ($inScope ? $this->calendarConflicts->classify($classes, $year) : [] as $candidate) {
                if ((int) $candidate['lesson']->getKey() === (int) $lesson->getKey()) {
                    $row = $candidate;

                    break;
                }
            }
        }

        $kind = $row['kind'] ?? null;

        return [
            'title' => $exception->title,
            'type' => $exception->type->value,
            'type_label' => $exception->type->label(),
            'starts_on' => $exception->starts_on->toDateString(),
            'ends_on' => $exception->ends_on->toDateString(),
            'kind' => $kind,
            'retirable' => in_array($kind, [NonTeachingDayConflicts::RETIRABLE, NonTeachingDayConflicts::PLANNED], true)
                && $year !== null && $year->isEditable(),
            'in_scope' => $inScope,
            'year_editable' => $year !== null && $year->isEditable(),
            'reasons' => $row === null ? [] : $this->calendarPresenter->reasons($row['reasons']),
        ];
    }

    public function updateSummary(
        LessonSummaryRequest $request,
        Lesson $lesson,
    ): RedirectResponse {
        $this->refuseDuringImpersonation($request);

        $before = $this->summaryFingerprint($lesson, $this->user($request));

        $plan = $this->saveSummaryAndNumber(
            $request,
            $lesson,
            fn () => $this->saveLessonSummary->execute(
                $lesson,
                [
                    'content' => $request->string('content')->toString(),
                    'private_notes' => $this->nullableString($request, 'private_notes'),
                    'resources' => $this->nullableString($request, 'resources'),
                    'homework' => $this->nullableString($request, 'homework'),
                ],
                $this->user($request),
                $request->absentStudentUlids(),
                $request->integer('summary_version'),
            ),
        );

        $this->recordSummarySaved($lesson, $this->user($request), $before);

        return $this->summarySavedResponse($plan, $this->summaryWasCleared($request));
    }

    /**
     * Grava SÓ o texto do sumário: a ação recebe a chave `content` e nenhuma
     * outra, para que o lembrete pessoal, os recursos e o TPC fiquem como
     * estavam, byte a byte.
     */
    public function updateSummaryContent(
        LessonSummaryContentRequest $request,
        Lesson $lesson,
    ): RedirectResponse {
        $this->refuseDuringImpersonation($request);

        $before = $this->summaryFingerprint($lesson, $this->user($request));

        $plan = $this->saveSummaryAndNumber(
            $request,
            $lesson,
            fn () => $this->saveLessonSummary->execute(
                $lesson,
                ['content' => $request->string('content')->toString()],
                $this->user($request),
                null,
                $request->integer('summary_version'),
            ),
        );

        $this->recordSummarySaved($lesson, $this->user($request), $before);

        return $this->summarySavedResponse($plan, $this->summaryWasCleared($request));
    }

    /**
     * A caixa vazia numa aula aberta gravou como «limpar» (0.194.2): a mensagem
     * diz isso, não «Sumário guardado». Numa aula lecionada a validação já
     * recusou antes de chegar aqui.
     */
    private function summaryWasCleared(LessonSummaryRequest|LessonSummaryContentRequest $request): bool
    {
        return trim($request->string('content')->toString()) === '';
    }

    /**
     * Grava o sumário e, quando o pedido traz o número da lição (0.169.0), o
     * número — NA MESMA TRANSAÇÃO: uma recusa de qualquer dos dois (um conflito de
     * número, uma versão de sumário velha) reverte ambos. O número vai primeiro e
     * toma o bloqueio da turma antes do da aula, que o sumário toma a seguir.
     *
     * Sem nenhuma chave `lesson_number*` no pedido a numeração não se toca.
     *
     * @param  \Closure(): mixed  $saveSummary
     * @return array<string, mixed>|null o plano da numeração, se o pedido a trazia
     */
    private function saveSummaryAndNumber(LessonSummaryRequest|LessonSummaryContentRequest $request, Lesson $lesson, \Closure $saveSummary): ?array
    {
        $change = $request->lessonNumberChange();

        if ($change === null) {
            $saveSummary();

            return null;
        }

        return DB::transaction(function () use ($change, $lesson, $request, $saveSummary): array {
            $plan = $this->setLessonNumber->execute($lesson, $change, $request->lessonNumberConfirmation(), $this->user($request));
            $saveSummary();

            return $plan;
        });
    }

    /**
     * «Sumário guardado. Lição 11. As aulas seguintes passam a ser numeradas a
     * partir da Lição 12.» — a mensagem diz o que aconteceu à numeração, e os
     * avisos (uma vizinha com número incoerente) seguem à parte.
     *
     * @param  array<string, mixed>|null  $plan
     */
    private function summarySavedResponse(?array $plan, bool $cleared = false): RedirectResponse
    {
        $message = $cleared ? 'Sumário limpo. A aula foi mantida.' : 'Sumário guardado.';

        if ($plan !== null && $plan['changed'] === true) {
            $number = Lesson::formatLessonNumber($plan['result']['start'], $plan['result']['end']);

            $message .= $number === null
                ? ' A aula ficou sem número.'
                : ($plan['result']['end'] === null ? ' Lição ' : ' Lições ').$number.'.';

            if ($plan['following_from'] !== null) {
                $message .= ' As aulas seguintes passam a ser numeradas a partir da Lição '.$plan['following_from'].'.';
            }
        }

        $response = back()->with('success', $message);

        // VISÍVEL, NÃO SÓ NA SESSÃO: a flash de sessão `success` não chega a
        // nenhum ecrã; o que o professor vê é o toast. Uma mudança de numeração
        // nunca é silenciosa — e os avisos (uma vizinha com número incoerente,
        // uma aula que fica sem número) vão no mesmo toast, como aviso.
        if ($plan !== null && $plan['changed'] === true) {
            $warnings = $plan['warnings'];

            Inertia::flash('toast', [
                'type' => $warnings === [] ? 'success' : 'warning',
                'message' => trim($message.' '.implode(' ', $warnings)),
            ]);
        }

        return $response;
    }

    /**
     * Impressão digital do sumário (os quatro campos, com o lembrete pessoal de
     * QUEM GRAVA no lugar das antigas notas privadas) e do estado da aula, lida
     * com uma consulta NOVA: carregar a relação `summary` no modelo vindo do
     * route binding mudaria o que a resposta devolve a seguir. O texto do
     * lembrete só entra no hash, nunca em registo nenhum.
     */
    private function summaryFingerprint(Lesson $lesson, User $actor): ?string
    {
        // Protegida: uma leitura que falhasse aqui, antes da gravação, não pode
        // impedir o professor de guardar o sumário (UsageRecorder::attempt).
        return $this->usage->attempt(function () use ($actor, $lesson): ?string {
            $summary = LessonSummary::query()->where('lesson_id', $lesson->getKey())->first();

            // Sem linha de sumário o modelo é a própria aula: todas as chaves
            // abaixo trazem valor, por isso nada é lido dela.
            return $this->usage->fingerprint($summary ?? $lesson, [
                'summary_exists' => $summary !== null,
                'content' => $summary?->content,
                'resources' => $summary?->resources,
                'homework' => $summary?->homework,
                'personal_reminder' => $this->reminders->for($lesson, $actor),
                'lesson_status' => Lesson::query()->whereKey($lesson->getKey())->value('status'),
            ]);
        }, self::FINGERPRINT_UNAVAILABLE);
    }

    /** Só conta uma gravação que mudou alguma coisa (docs/usage-insights.md). */
    private function recordSummarySaved(Lesson $lesson, User $actor, ?string $before): void
    {
        $after = $this->summaryFingerprint($lesson, $actor);

        // Sem impressão digital de um dos lados não se sabe se mudou: não conta.
        if ($before === self::FINGERPRINT_UNAVAILABLE || $after === self::FINGERPRINT_UNAVAILABLE) {
            return;
        }

        if ($after !== $before) {
            $this->usage->action(UsageEventType::LessonSummarySaved, $lesson);
        }
    }

    /**
     * "Basear no sumário anterior" — a read-only convenience, never a write.
     * (Lê do LessonPreparationContext: a mais recente anterior
     * COM TEXTO, lecionada ou só preparada, e diz qual das duas.)
     * Finds the same class's most recent earlier lesson that already has a
     * summary, and hands its text back so the frontend can copy it into the
     * CURRENT lesson's still-open, not-yet-saved form. Nothing is persisted
     * here, and nothing here links the two lessons afterwards — once copied,
     * it is just text the teacher can edit or overwrite like anything else.
     *
     * DO MESMO GRUPO, E DE MAIS NENHUM. Numa turma desdobrada, T1 e T2 são
     * duas sequências pedagógicas distintas que avançam a ritmos diferentes: o
     * anterior de «8.º F · T1» é a aula anterior de T1, e o anterior da turma
     * inteira é a aula anterior da turma inteira. Oferecer o sumário de T2 a
     * quem está a escrever o de T1 é oferecer matéria que aquele grupo não deu
     * — e como isto pré-preenche um campo que o professor pode gravar sem
     * reler, um engano destes escreve-se sozinho no registo da turma.
     *
     * SEM RECURSO A OUTRO GRUPO quando não há anterior do mesmo. A resposta é
     * a mesma que numa primeira aula do ano — «não há sumário anterior» —, e
     * não o de outro grupo por não haver melhor. Uma sugestão errada custa
     * mais do que sugestão nenhuma.
     *
     * A comparação é com `class_group_id` da PRÓPRIA aula (o instantâneo) e
     * não com o do tempo do horário que a gerou: é o grupo que a aula teve, e
     * é esse que continua verdadeiro depois de o horário ser revisto.
     */
    public function previousSummary(Request $request, Lesson $lesson): JsonResponse
    {
        Gate::authorize('view', $lesson);

        // O mesmo contexto do painel «Aula anterior»: a entrada MAIS
        // RECENTE com texto de sumário, lecionada ou apenas preparada — o
        // estado vai na resposta para o ecrã dizer de onde vem o texto.
        $found = $this->lessonContext->latestWithSummary($lesson);

        if ($found === null) {
            return response()->json(null, 204);
        }

        return response()->json([
            'content' => $found['entry']['content'],
            // O lembrete do PRÓPRIO nessa aula, e de mais ninguém: o «Basear»
            // copia-o para o formulário do próprio professor.
            'private_notes' => $this->reminders->for($found['lesson'], $this->user($request)),
            'resources' => $found['entry']['resources'],
            'homework' => $found['entry']['homework'],
            'starts_at' => $found['entry']['starts_at'],
            'state' => $found['entry']['state'],
            'state_label' => $found['entry']['state_label'],
        ]);
    }

    /**
     * «Aula anterior» — a aula anterior mais próxima (lecionada ou preparada
     * por lecionar) do mesmo público, para quem está a preparar esta; `null`
     * quando não há. Só leitura; as regras vivem em LessonPreparationContext.
     */
    public function preparationContext(Lesson $lesson): JsonResponse
    {
        Gate::authorize('view', $lesson);

        return response()->json(['lesson' => $this->lessonContext->previous($lesson)]);
    }

    public function markTaught(MarkLessonAsTaughtRequest $request, Lesson $lesson): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        $wasTaught = $lesson->status === LessonStatus::Taught;

        $this->markLessonAsTaught->execute($lesson, $this->user($request), $request->absentStudentUlids());

        if (! $wasTaught) {
            $this->usage->action(UsageEventType::LessonTaught, $lesson);
        }

        return back()->with('success', 'Aula marcada como lecionada.');
    }

    /**
     * «Professor ausente» / «Turma em outras atividades letivas» (0.146.0).
     */
    public function recordOutcome(RecordLessonOutcomeRequest $request, Lesson $lesson): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        // O valor CRU da coluna, dos dois lados: o atributo do modelo é um enum e
        // `value()` devolve a string, e `enum !== string` diria sempre «mudou».
        $outcomeBefore = $lesson->getRawOriginal('outcome');

        $result = $this->recordLessonOutcome->perform(
            $lesson,
            $request->outcome(),
            $this->user($request),
            $request->reason(),
            $request->note(),
            $request->cause(),
            $request->situation(),
            $request->causeNote(),
            $request->retroactive(),
        );

        $outcomeAfter = $this->usage->attempt(
            fn (): mixed => Lesson::query()->whereKey($lesson->getKey())->value('outcome'),
            $outcomeBefore,
        );

        if ($outcomeAfter !== $outcomeBefore) {
            $this->usage->action(UsageEventType::LessonOutcomeRecorded, $lesson);
        }

        $recorded = match ($request->outcome()) {
            LessonOutcome::TeacherAbsent => 'Ausência registada.',
            LessonOutcome::NotHeld => 'Aula não realizada registada.',
            default => 'Atividade registada.',
        };
        $message = $recorded.' O planeamento passou para a aula seguinte.';

        // O toast diz o destino REAL do planeamento (0.171.0): a flash de
        // sessão `success` não chega a nenhum ecrã, e «passou para a aula
        // seguinte» às cegas deixava o professor sem saber para onde foi o plano.
        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __($recorded).' '.($request->retroactive()
                ? __('Nenhuma aula lecionada mudou de número.')
                : ShiftLessonPlanning::destinationSentence($result['planning'], $result['lesson'])),
        ]);

        return back()->with('success', $message);
    }

    /**
     * «Corrigir o resultado»: a aula continua fechada; números, planeamento, sumário e faltas não se mexem
     * (RectifyLessonOutcome). Fica o histórico com o valor anterior, o novo, quem e porquê.
     */
    public function rectifyOutcome(RectifyLessonOutcomeRequest $request, Lesson $lesson): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        $this->rectifyLessonOutcome->execute(
            $lesson,
            $request->outcome(),
            $this->user($request),
            $request->motive(),
            $request->reason(),
            $request->note(),
            $request->cause(),
            $request->situation(),
            $request->causeNote(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Resultado corrigido. A correção fica no histórico da aula.')]);

        return back();
    }

    /**
     * Correção ADMINISTRATIVA da causa (a direção, com o titular fora da turma). Não abre a aula nem devolve
     * detalhe nenhum: responde só que foi feito. Ver LessonPolicy::rectifyOutcomeAsAdministrator.
     */
    public function rectifyOutcomeAsAdministrator(AdministrativeRectifyLessonOutcomeRequest $request, Lesson $lesson): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        $this->rectifyLessonOutcome->executeAsAdministrator(
            $lesson,
            $this->user($request),
            $request->cause(),
            $request->motive(),
            $request->causeNote(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Causa corrigida. A correção fica registada.')]);

        return back();
    }

    /**
     * ANULAR UM «LECIONADA»: a aula não se realizou (AnnulTaughtLesson, 0.194.0). Serve o professor
     * (página da aula) e a direção (lista «Aulas fechadas»); a policy decide. O toast diz o destino
     * real do sumário.
     */
    public function annulTaught(AnnulTaughtLessonRequest $request, Lesson $lesson): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        $result = $this->annulTaughtLesson->execute(
            $lesson,
            $this->user($request),
            $request->cause(),
            $request->motive(),
            $request->causeNote(),
            $request->situation(),
        );

        $destination = $result['summary_kept_in_history']
            ? __('O sumário ficou no histórico desta aula.')
            : ($result['planning'] === null ? '' : ShiftLessonPlanning::destinationSentence($result['planning'], $result['lesson']));

        Inertia::flash('toast', ['type' => 'success', 'message' => trim(__('Marcação de lecionada anulada.').' '.$destination)]);

        return back();
    }

    /**
     * O registo retroativo de UMA aula, para a vista semanal: a mesma resposta que a página da aula
     * dá em `retroactive_outcome`, com as mesmas razões. `null` = o registo normal basta.
     */
    public function retroactiveOutcomeInfo(Request $request, Lesson $lesson): JsonResponse
    {
        Gate::authorize('view', $lesson);

        return response()->json(['retroactive' => $this->retroactiveOutcome($request, $lesson)]);
    }

    /**
     * @return array{closed_after: string, blockers: list<string>}|null
     */
    private function retroactiveOutcome(Request $request, Lesson $lesson): ?array
    {
        if (! config('lapis.lesson_not_held_enabled', false)
            || ! $this->user($request)->can('recordOutcome', $lesson)
            || $lesson->isClosed()
            || $lesson->attendanceRecorded()) {
            return null;
        }

        $closedAfter = $this->lessonPlanning->closedLessonAfter($lesson);

        if ($closedAfter === null) {
            return null;
        }

        return [
            'closed_after' => $closedAfter->starts_at->setTimezone('Europe/Lisbon')->format('d/m/Y'),
            'blockers' => $this->recordLessonOutcome->retroactiveObstacles($lesson),
        ];
    }

    /**
     * «Limpar sumário» — apaga o TEXTO, mantém a aula. A ação distinta de
     * «Eliminar aula», e é por isso que tem rota própria: as duas confundidas
     * num só botão foi exatamente o que levou professores a apagar a aula para
     * corrigir um sumário.
     */
    public function clearSummary(Request $request, Lesson $lesson): RedirectResponse
    {
        Gate::authorize('update', $lesson);
        $this->refuseDuringImpersonation($request);

        $validated = $request->validate(['summary_version' => ['required', 'integer', 'min:0']]);

        $this->clearLessonSummary->execute($lesson, $this->user($request), (int) $validated['summary_version']);

        return back()->with('success', 'Sumário limpo. A aula foi mantida.');
    }

    /**
     * Eliminar a ocorrência criada por engano. O tempo do horário recorrente
     * que a gerou não é tocado — ver DeleteLesson.
     *
     * Redireciona para a semana da aula, e não `back()`: a página da aula que
     * se acabou de eliminar deixou de existir.
     */
    public function destroy(Request $request, Lesson $lesson): RedirectResponse
    {
        Gate::authorize('delete', $lesson);
        $this->refuseDuringImpersonation($request);

        $week = $lesson->starts_at->copy()->setTimezone('Europe/Lisbon')->startOfWeek()->toDateString();

        $this->deleteLesson->execute($lesson, $this->user($request));

        return redirect()
            ->to('/lessons?week='.$week)
            ->with('success', 'Aula eliminada. O horário da turma não foi alterado.');
    }

    protected function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    /**
     * @return array{summary_destination: 'next'|'history', lesson_number: int|null, closed_after: string|null}|null
     */
    private function annulTaughtProps(Request $request, Lesson $lesson): ?array
    {
        if (! $this->user($request)->can('annulTaught', $lesson)) {
            return null;
        }

        $closedAfter = $this->lessonPlanning->closedLessonAfter($lesson);

        return [
            'summary_destination' => $closedAfter === null ? 'next' : 'history',
            'lesson_number' => $lesson->lesson_number === null ? null : (int) $lesson->lesson_number,
            'closed_after' => $closedAfter?->starts_at->setTimezone('Europe/Lisbon')->format('d/m/Y'),
        ];
    }

    protected function nullableString(Request $request, string $key): ?string
    {
        $value = $request->input($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    protected function statusLabel(LessonStatus $status): string
    {
        return match ($status) {
            LessonStatus::Preparation => 'Por preparar',
            LessonStatus::Prepared => 'Preparada',
            LessonStatus::Taught => 'Lecionada',
        };
    }

    /**
     * A prop `attendance` — o instantâneo consolidado quando existe, o roster
     * do dia (com os rascunhos já assinalados) quando ainda não existe. O
     * roster nunca é recalculado depois de consolidado: `RecordLessonAttendance`
     * já o fechou, e reabri-lo aqui divergiria da fotografia que a auditoria
     * guarda.
     *
     * @return array<string, mixed>
     */
    private function attendanceProp(Lesson $lesson): array
    {
        $canEdit = Gate::allows('update', $lesson);

        if ($lesson->attendanceRecorded()) {
            $rows = $lesson->attendances()
                ->with(['student.identity', 'enrollment'])
                ->get()
                ->all();
            usort($rows, function ($a, $b): int {
                $byClassNumber = ($a->enrollment->class_number ?? PHP_INT_MAX) <=> ($b->enrollment->class_number ?? PHP_INT_MAX);

                return $byClassNumber !== 0
                    ? $byClassNumber
                    : (optional($a->student->identity)->display_name ?? '') <=> (optional($b->student->identity)->display_name ?? '');
            });
            $rows = collect($rows);

            return [
                'recorded' => true,
                'recorded_at' => $lesson->attendance_recorded_at?->toIso8601String(),
                'can_edit' => $canEdit,
                'excluded_without_left_on' => 0,
                'students' => $rows->map(fn ($row): array => [
                    'student_ulid' => $row->student->ulid,
                    'enrollment_ulid' => $row->enrollment->ulid,
                    'class_number' => $row->enrollment->class_number,
                    'name' => optional($row->student->identity)->display_name ?? '(sem identidade)',
                    'photo_url' => $row->student->photoUrl(),
                    'status' => $row->status->value,
                ])->values()->all(),
                'counts' => [
                    'present' => $rows->filter(fn ($row) => $row->status->value === 'present')->count(),
                    'absent' => $rows->filter(fn ($row) => $row->status->value === 'absent')->count(),
                ],
                'roster_error' => null,
            ];
        }

        try {
            $roster = $this->attendanceRoster->for($lesson);
        } catch (ValidationException $exception) {
            return [
                'recorded' => false,
                'recorded_at' => null,
                'can_edit' => $canEdit,
                'excluded_without_left_on' => 0,
                'students' => [],
                'counts' => ['present' => 0, 'absent' => 0],
                'roster_error' => collect($exception->errors())->collapse()->first(),
            ];
        }

        $draftAbsentEnrollmentIds = $lesson->attendances()->pluck('enrollment_id')->all();

        return [
            'recorded' => false,
            'recorded_at' => null,
            'can_edit' => $canEdit,
            'excluded_without_left_on' => $roster['excluded_without_left_on'],
            'students' => $roster['students']->map(fn (Enrollment $enrollment): array => [
                'student_ulid' => $enrollment->student->ulid,
                'enrollment_ulid' => $enrollment->ulid,
                'class_number' => $enrollment->class_number,
                'name' => optional($enrollment->student->identity)->display_name ?? '(sem identidade)',
                'photo_url' => $enrollment->student->photoUrl(),
                'status' => in_array($enrollment->id, $draftAbsentEnrollmentIds, true) ? 'absent' : null,
            ])->values()->all(),
            'counts' => ['present' => 0, 'absent' => 0],
            'roster_error' => null,
        ];
    }
}
