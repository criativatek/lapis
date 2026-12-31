<?php

namespace App\Http\Controllers;

use App\Actions\Lessons\MaterializeLessonsForWeek;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Http\Requests\Lessons\LessonSummarySearchRequest;
use App\Http\Requests\Lessons\WeeklyLessonsRequest;
use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\SchoolClass;
use App\Models\SessionNotHeldReason;
use App\Models\TeacherAbsenceReason;
use App\Models\User;
use App\Services\Accompaniment\DiaryTagLibrary;
use App\Services\Lessons\ClassLessonsView;
use App\Services\Lessons\LessonSummarySearch;
use App\Services\Lessons\NextLessonDay;
use App\Services\Lessons\WeeklyLessonsQuery;
use App\Services\Timetable\ActivitySessionWeek;
use App\Services\Timetable\SupportDiaryPresenter;
use App\Support\Entitlements\AccessState;
use App\Support\Entitlements\Entitlements;
use App\Support\Lessons\NotHeldOptions;
use App\Support\Retention\ResolveSelectedAcademicYear;
use App\Support\SupportSessions\ReservedAreas;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LessonWeekController extends Controller implements HasMiddleware
{
    use RefusesDuringImpersonation;

    public function __construct(
        private readonly WeeklyLessonsQuery $weeklyLessons,
        private readonly ClassLessonsView $classView,
        private readonly MaterializeLessonsForWeek $materializeLessons,
        private readonly ResolveSelectedAcademicYear $resolveAcademicYear,
        private readonly Entitlements $entitlements,
        private readonly NextLessonDay $nextLessonDay,
        private readonly ActivitySessionWeek $activitySessions,
        private readonly SupportDiaryPresenter $supportDiary,
    ) {}

    /** @return list<string> */
    public static function middleware(): array
    {
        return ['module:lessons'];
    }

    public function index(WeeklyLessonsRequest $request): Response
    {
        $academicYear = $this->selectedAcademicYear($request);
        $weekStart = CarbonImmutable::parse($request->validated('week', now()->toDateString()), 'Europe/Lisbon')->startOfWeek();

        // Abrir a semana passa a criar as suas próprias aulas, em vez de
        // exigir um passo manual antes de o horário aparecer. A ação é
        // idempotente (firstOrCreate sobre um índice único real) e está
        // estritamente limitada à semana pedida — nunca ao ano letivo
        // inteiro nem a qualquer outra semana. Uma sessão de suporte
        // continua a não escrever nada em nome do professor.
        //
        // E NÃO ESCREVE NADA QUANDO O MÓDULO ESTÁ `ReadOnly` (§Lote 2): uma
        // assinatura suspensa deixa consultar as aulas já existentes da
        // semana, mas `RequireModule` já deixa este GET passar precisamente
        // porque é uma leitura — sem esta verificação extra, abrir a semana
        // continuaria, incorretamente, a criar aulas novas durante a
        // suspensão. `Allowed` continua a materializar exatamente como antes.
        if ($academicYear !== null
            && ! $request->session()->has('impersonator_id')
            && $this->entitlements->accessState('lessons') === AccessState::Allowed) {
            $this->materializeLessons->execute(
                $this->user($request),
                $academicYear,
                $weekStart,
                $weekStart->endOfWeek()->startOfDay(),
            );
        }

        $teacher = $this->user($request);
        $classes = $academicYear === null ? [] : $this->classView->classes($teacher, $academicYear);

        // Os apoios com participantes registam-se como no Diário (decisão de
        // 2026-12-09), com o módulo do Acompanhamento — o mesmo que o Horário faz.
        $activitySessions = $this->activitySessions->between($teacher, $weekStart, $weekStart->endOfWeek());
        $supportReasons = null;

        // Numa sessão de suporte, os participantes dos apoios não se servem (área reservada).
        if ($this->entitlements->allows('accompaniment') && ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT)) {
            $activitySessions = $this->supportDiary->enrichSupports($teacher, $activitySessions);

            if (collect($activitySessions)->contains(fn (array $item): bool => ($item['is_support'] ?? false) === true)) {
                $supportReasons = SessionNotHeldReason::options();
            }
        }

        return Inertia::render('lessons/Index', [
            'lessons' => $academicYear === null ? [] : $this->weeklyLessons->for($this->user($request), $academicYear, $weekStart),
            // As sessões das «outras atividades» do professor nesta semana
            // (0.170.0): prop PRÓPRIA e separada. `lessons` fica só com aulas —
            // as sessões não são aulas e nunca entram em contadores, lote,
            // filtros, pesquisa, numeração nem «Aulas de hoje». Só leitura: ver
            // a semana nunca cria uma sessão.
            'activitySessions' => $activitySessions,
            // Só quando a semana tem um apoio com participantes: as restantes páginas não mudam.
            ...($supportReasons === null ? [] : [
                'supportReasons' => $supportReasons,
                // As etiquetas do diário de quem regista (decisão 4): o mesmo formulário do Diário.
                'supportDiaryTags' => app(DiaryTagLibrary::class)->forPicker($teacher),
            ]),
            // Todas as turmas do professor neste ano (arquivadas marcadas), com
            // a cor de identidade que ele lhes deu e os grupos ativos.
            'classes' => $classes,
            // A vista «por turma» — só calculada quando é pedida (função, para
            // que um reload parcial `only: ['classView']` não pague o resto) e
            // só leitura: nada aqui cria ou altera aulas. A semana
            // selecionada já foi materializada acima, como sempre.
            'classView' => fn (): ?array => $academicYear === null || $request->validated('view') !== 'turma'
                ? null
                : $this->classView->for(
                    $teacher,
                    $academicYear,
                    $classes,
                    $this->stringParameter($request, 'class'),
                    $this->stringParameter($request, 'group') ?? 'todos',
                    $this->stringParameter($request, 'range') ?? '1',
                    $weekStart,
                ),
            'week' => ['start' => $weekStart->toDateString(), 'end' => $weekStart->endOfWeek()->toDateString()],
            'academicYear' => $academicYear?->label,
            // Os limites do ano letivo selecionado: os campos de data do
            // filtro da pesquisa nos sumários não oferecem dias fora dele.
            'academicYearBounds' => $academicYear === null ? null : [
                'start' => $academicYear->starts_on->toDateString(),
                'end' => $academicYear->ends_on->toDateString(),
            ],
            'configuredClassesCount' => $academicYear === null ? 0 : SchoolClass::query()->inSchool()
                ->where('academic_year_id', $academicYear->getKey())
                ->whereHas('teachers', fn ($query) => $query->whereKey($this->user($request)->getKey()))
                ->whereHas('recurringLessonSlots')
                ->count(),
            // «Hoje» vem do SERVIDOR, no fuso da aplicação (`app.timezone`, a
            // mesma fonte de NextLessonDay), e não do relógio do portátil do
            // professor: é o mesmo dia que o lote de «Hoje» vai usar do lado
            // de lá, e um botão que diga um dia e marque outro é pior do que
            // não existir.
            'today' => $this->today()->toDateString(),
            // As turmas onde é possível inserir uma aula, com os seus grupos:
            // a sequência em que se insere é (turma, grupo), e sem os grupos o
            // formulário não conseguiria distinguir T1 de T2.
            'insertableClasses' => $academicYear === null ? [] : $this->insertableClasses($request, $academicYear),
            // Fecho rápido (0.147.0): as categorias de «Professor ausente» vão UMA
            // vez com a semana, e não por cartão — o diálogo é um só na página.
            'absenceReasons' => array_map(
                fn (TeacherAbsenceReason $reason): array => ['value' => $reason->value, 'label' => $reason->label()],
                TeacherAbsenceReason::cases(),
            ),
            // «Aula não realizada»: as causas e as especificações da greve, UMA vez com a
            // semana; NULL com a funcionalidade desligada (a opção nem existe no ecrã).
            'notHeldOptions' => NotHeldOptions::forPage(),
        ]);
    }

    /**
     * O próximo dia, depois de `after`, em que o professor tem aula — SÓ
     * LEITURA, para o atalho «Aulas de hoje» saber para que semana saltar
     * quando o resto da semana aberta não tem aulas. Não materializa nada:
     * abrir a semana de destino é que o faz, como sempre.
     */
    public function nextDay(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'after' => ['required', 'date_format:Y-m-d'],
            'classes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $academicYear = $this->selectedAcademicYear($request);

        if ($academicYear === null) {
            return response()->json(['date' => null]);
        }

        $classUlids = array_values(array_unique(array_filter(
            array_map('trim', explode(',', (string) ($validated['classes'] ?? ''))),
            fn (string $ulid): bool => $ulid !== '',
        )));

        // Com filtro, é a interseção com as turmas do professor: se TODOS os
        // ULIDs forem desconhecidos a resposta é `null`, e nunca «todas as
        // turmas» (NextLessonDay devolve `null` sem turmas).
        $classes = $classUlids === [] ? [] : array_values(SchoolClass::query()
            ->where('academic_year_id', $academicYear->getKey())
            ->taughtBy($this->user($request))->inSchool()
            ->whereIn('ulid', array_slice($classUlids, 0, 100))
            ->pluck('ulid')
            ->map(fn (mixed $ulid): string => (string) $ulid)
            ->all());

        if ($classUlids !== [] && $classes === []) {
            return response()->json(['date' => null]);
        }

        return response()->json([
            'date' => $this->nextLessonDay->after(
                $this->user($request),
                $academicYear,
                CarbonImmutable::parse($validated['after'], (string) config('app.timezone')),
                $this->today(),
                $classes,
            ),
        ]);
    }

    /**
     * Pesquisa nos sumários de TODO o ano letivo selecionado — SÓ LEITURA, e
     * por isso permitida durante uma impersonação e com o módulo em
     * `ReadOnly`: nada é materializado nem auditado.
     */
    public function search(LessonSummarySearchRequest $request, LessonSummarySearch $summarySearch): JsonResponse
    {
        $academicYear = $this->selectedAcademicYear($request);
        $term = (string) $request->validated('q');

        if ($academicYear === null) {
            return response()->json([
                'term' => $term,
                'academic_year' => null,
                'classes' => [],
                'total' => 0,
                'occurrences' => 0,
                'page' => 1,
                'last_page' => 1,
                'per_page' => LessonSummarySearch::PER_PAGE,
                'results' => [],
            ]);
        }

        $timezone = (string) config('app.timezone');
        $from = $request->validated('from');
        $to = $request->validated('to');
        $page = $request->validated('page');

        return response()->json($summarySearch->search(
            $this->user($request),
            $academicYear,
            $term,
            $request->classUlids(),
            $request->states(),
            is_string($from) ? CarbonImmutable::parse($from, $timezone) : null,
            is_string($to) ? CarbonImmutable::parse($to, $timezone) : null,
            is_numeric($page) ? (int) $page : 1,
        ));
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('app.timezone'));
    }

    public function materialize(Request $request): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $validated = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = CarbonImmutable::parse($validated['from'], 'Europe/Lisbon')->startOfDay();
        $to = CarbonImmutable::parse($validated['to'], 'Europe/Lisbon')->startOfDay();

        if ($from->dayOfWeekIso !== 1 || $to->dayOfWeekIso !== 7 || (int) $from->diffInDays($to) !== 6) {
            throw ValidationException::withMessages([
                'range' => __('O intervalo tem de corresponder a uma semana, de segunda-feira a domingo.'),
            ]);
        }

        $academicYear = $this->selectedAcademicYear($request);

        if ($academicYear === null) {
            throw ValidationException::withMessages(['academic_year' => __('Selecione um ano letivo.')]);
        }

        $this->materializeLessons->execute(
            $this->user($request),
            $academicYear,
            $from,
            $to,
        );

        return back();
    }

    /**
     * @return list<array{ulid: string, label: string, subject: string, groups: list<array{id: int, label: string}>}>
     */
    private function insertableClasses(Request $request, AcademicYear $academicYear): array
    {
        return array_values(SchoolClass::query()
            ->where('academic_year_id', $academicYear->getKey())
            // Inserir é escrever na turma: as que o utilizador só observa ficam de fora.
            ->writtenBy($this->user($request))->inSchool()
            // Uma turma arquivada está só para consulta: não se oferece para uma aula nova.
            ->notArchived()
            // Só turmas COM horário configurado: inserir uma aula é ocupar a
            // próxima ocorrência válida do horário, e numa turma sem horário
            // não existe nenhuma para ocupar.
            ->whereHas('recurringLessonSlots')
            // `active()` e não a relação inteira: `classGroups()` devolve
            // também os arquivados, de propósito (uma aula de novembro continua
            // a dizer o grupo que tinha), mas oferecer um grupo arquivado para
            // uma aula NOVA seria o mesmo beco que RecurringLessonSlotRequest
            // já recusa abrir.
            ->with(['subject', 'classGroups' => fn ($query) => $query->active()])
            ->orderBy('label')
            ->get()
            ->map(fn (SchoolClass $class): array => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
                'groups' => array_values($class->classGroups
                    ->map(fn (ClassGroup $group): array => [
                        'id' => (int) $group->getKey(),
                        'label' => (string) $group->label,
                    ])
                    ->all()),
            ])
            ->all());
    }

    private function stringParameter(WeeklyLessonsRequest $request, string $key): ?string
    {
        $value = $request->validated($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function selectedAcademicYear(Request $request): ?AcademicYear
    {
        $years = AcademicYear::query()->forSchool()->orderByDesc('starts_on')->get();
        $selectedId = $request->session()->get('academic_year_id');

        return $this->resolveAcademicYear->for($years, is_int($selectedId) ? $selectedId : null);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
