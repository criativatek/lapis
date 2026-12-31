<?php

namespace App\Http\Controllers;

use App\Actions\Accompaniments\UpdateStudentIdentification;
use App\Models\AcademicYear;
use App\Models\Accompaniment;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\OrganizationType;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Support\Accompaniment\StudentAccess;
use App\Support\Entitlements\Entitlements;
use App\Support\Privacy\BlindIndex;
use App\Support\Students\DuplicateStudentsHint;
use App\Support\SupportSessions\ReservedAreas;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Alunos» — the directory: find somebody, see where they are, go there.
 *
 * NOT A SECOND FICHA DO ALUNO, and the whole design follows from that. Two
 * screens already exist around a student and neither is replaced here:
 *
 *   - «Acompanhamento → Aluno» (StudentProgressController::student) is the
 *     pedagogical reading of one person — results, evolução, o ano inteiro.
 *   - «Turmas → turma» (ClassController::show) is the administrative home of
 *     the enrolment: editar um nome, o N.º de processo, a fotografia, importar
 *     uma relação de turma, remover alguém da turma.
 *
 * This page is the INDEX over both. It answers «onde está o João?» and then
 * hands the question over: it writes nothing, it interprets nothing, and it
 * deliberately duplicates no action either of the other two owns.
 *
 * WHAT A TEACHER SEES IS THEIR OWN TURMAS' STUDENTS, never the organization's.
 * Tenancy alone would show a colleague's roll to anybody in the same school, and
 * «só as minhas turmas» (§23) is the rule everywhere else in the app —
 * `SchoolClass::scopeTaughtBy()` is the same scope Turmas and «Horário do
 * Professor» already use, so the three cannot disagree about whose classes
 * these are.
 *
 * THE LISTING STARTS AT `Student`, NEVER AT `StudentIdentity`. Both now carry
 * the organization global scope, but this file predates it and every query
 * that touches the identity still says `organization_id` out loud as a second
 * lock on a door that is already shut — belt-and-braces, not load-bearing.
 */
class StudentDirectoryController extends Controller
{
    /**
     * A page of the directory. Deliberately not "all of them": every row costs
     * one decrypted identity, and a teacher's roll is hundreds of real people.
     */
    protected const PER_PAGE = 100;

    /**
     * «Por turma» não pagina alunos — um grupo cortado a meio diria que a turma
     * tem menos gente do que tem —, por isso o limite é global: acima destas
     * linhas só se devolvem as turmas que cabem INTEIRAS e diz-se que a lista
     * está incompleta.
     */
    protected const GROUPED_ROW_CAP = 600;

    public function __construct(
        protected CurrentOrganization $currentOrganization,
        protected Entitlements $entitlements,
        protected StudentAccess $access,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', SchoolClass::class);

        // The boundary of everything below — the turmas this teacher teaches,
        // already inside the organization scope. Loaded once: it is the filter
        // catalogue, the enrolment whitelist AND the empty-state answer to «tem
        // turmas?». Asking the database three times for one fact would be three
        // chances to answer it differently.
        $visibleClasses = SchoolClass::query()
            ->taughtBy($this->user())->inSchool()
            ->with(['subject', 'academicYear'])
            ->get()
            ->sortBy([['academic_year_id', 'desc'], ['label', 'asc']])
            ->values();

        $visibleClassIds = $visibleClasses->modelKeys();

        $term = trim((string) $request->query('q', ''));
        $class = $this->resolveClassFilter($request, $visibleClasses);
        $academicYear = $this->resolveYearFilter($request, $visibleClasses);
        $status = EnrollmentStatus::tryFrom((string) $request->query('status', ''));

        // The turmas the FILTERS leave standing, narrowed in memory from the
        // collection above rather than with a second whereHas — the answer is
        // already loaded, and a subquery would only re-derive it.
        $scopedClassIds = $visibleClasses
            ->when($class !== null, fn (EloquentCollection $classes) => $classes->where('id', $class?->getKey()))
            ->when($academicYear !== null, fn (EloquentCollection $classes) => $classes->where('academic_year_id', $academicYear?->getKey()))
            ->modelKeys();

        $organizationId = $this->currentOrganization->id();

        // THE SECOND ORIGIN (E13): the students this teacher reaches through a
        // CURRENT accompaniment, in organizations that have the area. A filter by
        // turma, ano or estado is a question about turmas, so a student who is
        // only accompanied (no turma at all) is left out when one is set.
        // Numa sessão de suporte, os acompanhados não entram na lista (área reservada).
        $withAccompaniments = $this->entitlements->allows('accompaniment') && ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT);
        $includeAccompanied = $withAccompaniments && $class === null && $academicYear === null && $status === null;

        if ($request->query('view') === 'class') {
            return $this->groupedIndex(
                $visibleClasses, $scopedClassIds, $term, $status, $includeAccompanied, $withAccompaniments,
                [
                    'q' => $term,
                    'class' => $class?->ulid,
                    'year' => $academicYear?->ulid,
                    'status' => $status?->value,
                ],
            );
        }

        $writableClassIds = $this->writableClassIds($visibleClasses);

        $students = Student::query()
            // WHO APPEARS: anybody with at least one enrolment in the turmas the
            // filters left standing — and, when the area is on and nothing narrows
            // by turma, anybody this teacher accompanies today. `whereHas` and not
            // a join, so a student in three of this teacher's turmas is still one
            // row (§4); the union is ONE predicate, so nobody appears twice.
            ->where(function (Builder $origins) use ($scopedClassIds, $status, $includeAccompanied): void {
                $origins->whereHas('enrollments', function (Builder $query) use ($scopedClassIds, $status): void {
                    $query->whereIn('class_id', $scopedClassIds);

                    if ($status !== null) {
                        $query->where('status', $status);
                    }
                });

                if ($includeAccompanied) {
                    $origins->orWhere(fn (Builder $accompanied) => $this->access->scopeAccompaniedBy($accompanied, $this->user()));
                }
            })
            ->when($term !== '', fn (Builder $query) => $query->where(
                fn (Builder $inner) => $this->applySearch($inner, $term, $organizationId),
            ))
            // WHAT IS SHOWN of each of them: every enrolment of theirs in a
            // turma THIS teacher teaches — not only the ones the filters
            // matched. Somebody found by filtering «7.º A» is also in «8.º B»,
            // and hiding that would make the row lie about where they are. A
            // colleague's turma is not in this whitelist at all, so it cannot
            // appear either way.
            ->with([
                'enrollments' => fn ($query) => $query->whereIn('class_id', $visibleClassIds)->orderBy('class_number'),
                'identity',
                'enrollments.schoolClass.subject',
                'enrollments.schoolClass.academicYear',
            ])
            // ORDER. The name cannot be it: display_name is encrypted at rest
            // and its blind index answers equality only, never «greater than»
            // (ADR-0004, §22.3). Sorting by it would mean decrypting the whole
            // roll before paginating it, which is exactly what paginating is
            // here to avoid. So the roll's own number orders the page — and a
            // turma filtered here then reads in the order the Relação de Turma
            // has it, which in a Portuguese school IS alphabetical. Ties, and
            // students the roll never numbered, fall back on a stable key so
            // page 2 can never repeat a row from page 1.
            //
            // AND THE TURMA DOES NOT LEAD THIS ORDER, deliberately. Ordering by
            // turma first needs ONE turma per row, and a student enrolled in two
            // of this teacher's turmas has no such thing — picking one would be
            // inventing a «turma principal» for them. It would also be
            // incoherent: min(class_id) and min(class_number) can come from
            // different enrolments, sorting somebody under 7.º A with 8.º B's
            // number. Nothing is lost by leaving it out, because whenever a
            // context IS chosen — the turma filter, or an ano with one turma in
            // it — $scopedClassIds holds a single class and this order already
            // reads exactly as «turma → class_number → id».
            ->withMin(
                ['enrollments as roll_number' => fn ($query) => $query->whereIn('class_id', $scopedClassIds)],
                'class_number',
            )
            ->orderByRaw('roll_number is null')
            ->orderBy('roll_number')
            ->orderBy('students.id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        // The accompanied ones among THIS page, in one query — never one per row.
        $accompaniedIds = $withAccompaniments && $students->isNotEmpty()
            ? Accompaniment::query()->current()->forProfessional($this->user())
                ->whereIn('student_id', $students->getCollection()->pluck('id')->all())
                ->pluck('student_id')->flip()
            : collect();

        // Quais destes se corrigem pelo acompanhamento: uma só consulta, nunca uma por linha.
        $editableFromAccompaniment = $this->editableFromAccompaniment($accompaniedIds->keys()->all());

        $students->through(fn (Student $student): array => [
            'student_ulid' => $student->ulid,
            // Pode corrigir o nome pela mesma regra de quem o corrige pela turma:
            // alguma das turmas DESTE professor em que o aluno está é uma em que
            // ele escreve. Calculado a partir do que já está carregado.
            // Ou a corrige a partir do acompanhamento (aluno acompanhado, ainda sem turmas).
            'can_edit_identification' => $student->enrollments->contains(fn (Enrollment $enrollment): bool => isset($writableClassIds[$enrollment->class_id]))
                || isset($editableFromAccompaniment[$student->getKey()]),
            // Shown to the teacher of their own turma, who is authorized to know
            // it. The pseudonym is what leaves the application (§19.3).
            // `optional()` and not `?->`: the same idiom ClassController and
            // StudentProgressController already use for this exact read. A
            // Student with no identity is a real state (an import that never
            // carried a name), not an impossible one.
            'name' => $this->nameOf($student, $withAccompaniments),
            'pseudonym' => $student->pseudonym_code,
            // A URL onto the guarded route, never the bytes and never the path.
            'photo_url' => $student->photoUrl(),
            // Where this teacher reaches the student from — only in organizations
            // that have the area, so every other page is byte-for-byte what it was.
            // A turma never names a colleague's enrolment: `enrollments` below is
            // already the teacher's own whitelist.
            ...($withAccompaniments ? [
                'origins' => array_values(array_filter([
                    $student->enrollments->isNotEmpty() ? 'class' : null,
                    $accompaniedIds->has($student->getKey()) ? 'accompaniment' : null,
                ])),
                'accompaniment_href' => $accompaniedIds->has($student->getKey()) ? route('accompaniment.students.show', $student->ulid) : null,
            ] : []),
            'enrollments' => $student->enrollments->map(fn (Enrollment $enrollment): array => [
                'enrollment_ulid' => $enrollment->ulid,
                'class_ulid' => $enrollment->schoolClass->ulid,
                'class_label' => $enrollment->schoolClass->label,
                'subject' => $enrollment->schoolClass->subject->name,
                'academic_year' => $enrollment->schoolClass->academicYear->label,
                'class_number' => $enrollment->class_number,
                'status' => $enrollment->status->value,
                'status_label' => $enrollment->status->label(),
                'is_current' => $enrollment->status->isCurrent(),
            ])->values()->all(),
        ]);

        return Inertia::render('students/Index', [
            'view' => 'list',
            'students' => $students,
            'groups' => null,
            'truncated' => false,
            'filters' => [
                'q' => $term,
                'class' => $class?->ulid,
                'year' => $academicYear?->ulid,
                'status' => $status?->value,
            ],
            ...$this->catalogue($visibleClasses),
        ]);
    }

    /**
     * What both modes share: the filter catalogue and the duplicates hint.
     *
     * @param  EloquentCollection<int, SchoolClass>  $visibleClasses
     * @return array<string, mixed>
     */
    protected function catalogue(EloquentCollection $visibleClasses): array
    {
        return [
            'classes' => $visibleClasses->map(fn (SchoolClass $schoolClass): array => [
                'ulid' => $schoolClass->ulid,
                'label' => $schoolClass->label,
                'subject' => $schoolClass->subject->name,
                'academic_year' => $schoolClass->academicYear->label,
            ])->values()->all(),
            'academicYears' => $visibleClasses
                ->map(fn (SchoolClass $schoolClass): AcademicYear => $schoolClass->academicYear)
                ->unique('id')
                ->sortByDesc('starts_on')
                ->map(fn (AcademicYear $year): array => ['ulid' => $year->ulid, 'label' => $year->label])
                ->values()
                ->all(),
            'statuses' => array_map(
                fn (EnrollmentStatus $case): array => ['value' => $case->value, 'label' => $case->label()],
                EnrollmentStatus::cases(),
            ),
            'canMergeStudents' => DuplicateStudentsHint::canMerge($this->user()),
            'duplicateStudents' => DuplicateStudentsHint::count($this->user()),
        ];
    }

    /**
     * The turmas of this teacher where they WRITE — not observer, not archived —
     * keyed by id. It is the same question `SchoolClassPolicy::manageRoster` and
     * `StudentPolicy::renameFromClass` answer, asked once for every turma on the
     * page so no row asks it again.
     *
     * @param  EloquentCollection<int, SchoolClass>  $visibleClasses
     * @return array<int, true>
     */
    protected function writableClassIds(EloquentCollection $visibleClasses): array
    {
        $ids = SchoolClass::query()
            ->writtenBy($this->user())->inSchool()
            ->whereNull('archived_at')
            ->whereIn('id', $visibleClasses->modelKeys())
            ->pluck('id');

        return array_fill_keys($ids->all(), true);
    }

    /**
     * «Por turma»: every group COMPLETE, or not shown at all.
     *
     * Counts first (one query), then the rows of the turmas that fit under the
     * cap (one query), then the accompanied-only group (one or two more). A
     * student in two turmas is a row in each — same ulid, same links.
     *
     * @param  EloquentCollection<int, SchoolClass>  $visibleClasses
     * @param  array<int, int|string>  $scopedClassIds
     * @param  array<string, mixed>  $filters
     */
    protected function groupedIndex(
        EloquentCollection $visibleClasses,
        array $scopedClassIds,
        string $term,
        ?EnrollmentStatus $status,
        bool $includeAccompanied,
        bool $withAccompaniments,
        array $filters,
    ): Response {
        $organizationId = $this->currentOrganization->id();
        $user = $this->user();

        $counts = $this->matchingEnrollments($scopedClassIds, $status, $term, $organizationId)
            ->selectRaw('class_id, count(distinct student_id) as students_count')
            ->groupBy('class_id')
            ->pluck('students_count', 'class_id');

        $budget = $this->groupedRowCap();
        $truncated = false;
        $chosen = [];

        foreach ($visibleClasses->whereIn('id', $scopedClassIds) as $schoolClass) {
            $count = (int) ($counts[$schoolClass->getKey()] ?? 0);

            if ($count === 0) {
                continue;
            }

            if ($count > $budget) {
                $truncated = true;
                break;
            }

            $budget -= $count;
            $chosen[] = $schoolClass;
        }

        $chosenIds = array_map(fn (SchoolClass $schoolClass): int => $schoolClass->getKey(), $chosen);

        $rows = $chosenIds === []
            ? collect()
            : $this->matchingEnrollments($scopedClassIds, $status, $term, $organizationId)
                ->whereIn('class_id', $chosenIds)
                ->with(['student.identity'])
                // The roll's own order; the id breaks ties so nothing moves between visits.
                ->orderByRaw('class_number is null')
                ->orderBy('class_number')
                ->orderBy('id')
                ->get();

        // The accompanied-only group: this teacher's accompanied students with no
        // enrolment in ANY turma they teach. Last, and only if it fits whole.
        $accompaniedOnly = new EloquentCollection;

        if ($includeAccompanied && ! $truncated) {
            $query = Student::query()
                ->tap(fn (Builder $accompanied) => $this->access->scopeAccompaniedBy($accompanied, $user))
                ->whereDoesntHave('enrollments', fn (Builder $enrolments) => $enrolments->whereIn('class_id', $visibleClasses->modelKeys()))
                ->when($term !== '', fn (Builder $inner) => $inner->where(
                    fn (Builder $search) => $this->applySearch($search, $term, $organizationId),
                ));

            if ($query->count() > $budget) {
                $truncated = true;
            } else {
                $accompaniedOnly = $query->with('identity')->orderBy('students.id')->get();
            }
        }

        $studentIds = $rows->pluck('student_id')->merge($accompaniedOnly->modelKeys())->unique()->values()->all();

        // One query tells which of THESE students the teacher accompanies today.
        $accompaniedIds = $withAccompaniments && $studentIds !== []
            ? Accompaniment::query()->current()->forProfessional($user)
                ->whereIn('student_id', $studentIds)
                ->pluck('student_id')->flip()
            : collect();

        $writable = $this->writableClassIds($visibleClasses);
        $editableFromAccompaniment = $this->editableFromAccompaniment($accompaniedOnly->modelKeys());

        $groups = [];

        foreach ($chosen as $schoolClass) {
            $inClass = $rows->where('class_id', $schoolClass->getKey());

            // A student re-enrolled in the same turma is ONE person in it: the
            // current enrolment speaks for them, else the last one.
            $perStudent = $inClass->groupBy('student_id')->map(
                fn ($own) => $own->first(fn (Enrollment $enrollment): bool => $enrollment->status->isCurrent()) ?? $own->last(),
            )->values();

            $groups[] = [
                'key' => $schoolClass->ulid,
                'kind' => 'class',
                'class_ulid' => $schoolClass->ulid,
                'label' => $schoolClass->label,
                'subject' => $schoolClass->subject->name,
                'academic_year' => $schoolClass->academicYear->label,
                'count' => $perStudent->count(),
                'students' => $perStudent->map(fn (Enrollment $enrollment): array => [
                    'student_ulid' => $enrollment->student->ulid,
                    'name' => optional($enrollment->student->identity)->display_name ?? __('(sem identidade)'),
                    'pseudonym' => $enrollment->student->pseudonym_code,
                    'photo_url' => $enrollment->student->photoUrl(),
                    'enrollment_ulid' => $enrollment->ulid,
                    'class_number' => $enrollment->class_number,
                    'status_label' => $enrollment->status->label(),
                    'is_current' => $enrollment->status->isCurrent(),
                    'can_edit_identification' => isset($writable[$enrollment->class_id]),
                    'accompaniment_href' => $accompaniedIds->has($enrollment->student_id)
                        ? route('accompaniment.students.show', $enrollment->student->ulid)
                        : null,
                ])->all(),
            ];
        }

        if ($accompaniedOnly->isNotEmpty()) {
            $groups[] = [
                'key' => 'accompanied',
                'kind' => 'accompanied',
                'class_ulid' => null,
                'label' => 'Acompanhados sem turma',
                'subject' => null,
                'academic_year' => null,
                'count' => $accompaniedOnly->count(),
                'students' => $accompaniedOnly->map(fn (Student $student): array => [
                    'student_ulid' => $student->ulid,
                    'name' => $student->identificationLabel(),
                    'pseudonym' => $student->pseudonym_code,
                    'photo_url' => $student->photoUrl(),
                    'enrollment_ulid' => null,
                    'class_number' => null,
                    'status_label' => 'Acompanhado',
                    'is_current' => true,
                    'can_edit_identification' => isset($editableFromAccompaniment[$student->getKey()]),
                    'accompaniment_href' => route('accompaniment.students.show', $student->ulid),
                ])->values()->all(),
            ];
        }

        return Inertia::render('students/Index', [
            'view' => 'class',
            'students' => null,
            'groups' => $groups,
            'truncated' => $truncated,
            'filters' => $filters,
            ...$this->catalogue($visibleClasses),
        ]);
    }

    /**
     * The enrolments the filters leave standing: in these turmas, in this state, of a
     * student the search finds.
     *
     * @param  array<int, int|string>  $classIds
     * @return Builder<Enrollment>
     */
    protected function matchingEnrollments(array $classIds, ?EnrollmentStatus $status, string $term, int $organizationId): Builder
    {
        return Enrollment::query()
            ->whereIn('class_id', $classIds)
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->when($term !== '', fn (Builder $query) => $query->whereIn(
                'student_id',
                Student::query()
                    ->where(fn (Builder $inner) => $this->applySearch($inner, $term, $organizationId))
                    ->select('students.id'),
            ));
    }

    /** The cap of «Por turma», in one place so a test can lower it without 600 fixtures. */
    protected function groupedRowCap(): int
    {
        return self::GROUPED_ROW_CAP;
    }

    /**
     * Corrigir o nome de um aluno a partir do painel. A mesma identidade que a
     * edição pela turma muda (`student_identities`), por isso reflete-se em toda a
     * aplicação; o pseudónimo e o histórico não se tocam.
     */
    public function editIdentification(Request $request, Student $student): Response
    {
        Gate::authorize('renameFromDirectory', $student);

        $student->load('identity');

        return Inertia::render('students/Identification', [
            'student' => [
                'ulid' => $student->ulid,
                'pseudonym' => $student->pseudonym_code,
                'name' => optional($student->identity)->display_name ?? '',
            ],
            'voltar' => $this->returnPath($request),
        ]);
    }

    public function updateIdentification(Request $request, Student $student, UpdateStudentIdentification $update): RedirectResponse
    {
        abort_if($request->session()->has('impersonator_id'), 403, __('Não é possível realizar esta ação durante uma sessão de suporte.'));
        Gate::authorize('renameFromDirectory', $student);

        $validated = $request->validate([
            // As na edição pela turma: obrigatório, até 255.
            'name' => ['required', 'string', 'max:255'],
        ]);

        $update->update($student, $this->user(), 'name', $validated['name']);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Nome atualizado.']);

        return redirect($this->returnPath($request));
    }

    /**
     * A regra do acompanhamento para corrigir a identificação (`StudentPolicy::editIdentification`),
     * perguntada de uma vez para os alunos acompanhados da página: a conta pessoal do próprio e o
     * aluno ainda sem nenhuma inscrição. A autorização de cada pedido continua a ser a da política;
     * isto só decide quando mostrar a ligação, sem uma consulta por linha.
     *
     * @param  array<int, int|string>  $accompaniedStudentIds  os alunos que quem lê acompanha hoje
     * @return array<int|string, true>
     */
    protected function editableFromAccompaniment(array $accompaniedStudentIds): array
    {
        $organization = $this->currentOrganization->get();

        if ($accompaniedStudentIds === [] || $organization->type !== OrganizationType::Personal || ! $this->user()->owns($organization)) {
            return [];
        }

        $withClasses = Enrollment::query()->whereIn('student_id', $accompaniedStudentIds)->distinct()->pluck('student_id')->flip();

        return array_fill_keys(array_values(array_filter($accompaniedStudentIds, fn ($id): bool => ! $withClasses->has($id))), true);
    }

    /**
     * Para onde voltar: SÓ o próprio painel, com a sua pesquisa (`/students` ou
     * `/students?…`). Qualquer outra coisa — outro caminho, um endereço completo,
     * `//host` — cai no painel simples.
     */
    protected function returnPath(Request $request): string
    {
        $candidate = $request->input('voltar', $request->query('voltar'));

        if (is_string($candidate) && preg_match('#^/students(\?[A-Za-z0-9%=&_.\[\]~+,:-]*)?$#', $candidate) === 1) {
            return $candidate;
        }

        return route('students.index', [], false);
    }

    /**
     * How the row names the student. Unchanged for organizations without the area
     * («(sem identidade)» for a student with no identity); with it, a student who
     * has no name — the pseudonym-only student of an accompaniment, or one who
     * only has initials — is shown by what the person who registered them chose.
     */
    protected function nameOf(Student $student, bool $withAccompaniments): string
    {
        if ($withAccompaniments && $student->enrollments->isEmpty()) {
            return $student->identificationLabel();
        }

        return optional($student->identity)->display_name ?? __('(sem identidade)');
    }

    /**
     * «?q=» — the two searches the stored shape actually supports, and no third.
     *
     * The pseudonym is plain text, so a PREFIX is honest and cheap: «ALU-7»
     * narrows to the codes beginning that way. The name is encrypted, so the
     * only thing the database can answer about it is «is it exactly this one?»,
     * through the blind index (ADR-0004, §22.3). Partial name matching would
     * need either an n-gram index or a LIKE over ciphertext — the first leaks
     * the shape of names into a new table, the second matches nothing — and
     * neither is built here. The page's own filter over the rows already loaded
     * is what covers «só me lembro de metade do nome», and it says so on screen.
     *
     * `organization_id` IS STATED HERE, on purpose. `identity` is reached from a
     * Student that is already organization-scoped, and StudentIdentity now
     * carries the same global scope — this is deliberate belt-and-braces so
     * every query in this file still reads as safe on its own terms.
     *
     * @param  Builder<Student>  $query
     */
    protected function applySearch(Builder $query, string $term, int $organizationId): void
    {
        $query
            ->where('pseudonym_code', 'like', self::likePrefix(Str::upper($term)))
            ->orWhereHas('identity', fn (Builder $identity) => $identity
                ->where('organization_id', $organizationId)
                ->where('display_name_index', BlindIndex::of($term)));
    }

    /**
     * A LIKE prefix whose wildcards are the query's and never the user's: a term
     * containing % or _ must match those characters, not everything.
     */
    protected static function likePrefix(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
    }

    /**
     * The «turma» filter, resolved AGAINST WHAT THE TEACHER MAY SEE rather than
     * against the database: a ulid belonging to a colleague's turma — or to
     * another school's — simply does not resolve, and the page answers as if no
     * turma had been asked for. Nothing about that class is confirmed either
     * way, not even that it exists.
     *
     * @param  EloquentCollection<int, SchoolClass>  $visibleClasses
     */
    protected function resolveClassFilter(Request $request, EloquentCollection $visibleClasses): ?SchoolClass
    {
        $ulid = (string) $request->query('class', '');

        return $ulid === '' ? null : $visibleClasses->firstWhere('ulid', $ulid);
    }

    /**
     * The «ano letivo» filter, resolved the same way and from the same place:
     * the years offered are the ones this teacher's own turmas run in, never the
     * organization's full list.
     *
     * @param  EloquentCollection<int, SchoolClass>  $visibleClasses
     */
    protected function resolveYearFilter(Request $request, EloquentCollection $visibleClasses): ?AcademicYear
    {
        $ulid = (string) $request->query('year', '');

        if ($ulid === '') {
            return null;
        }

        return $visibleClasses
            ->map(fn (SchoolClass $schoolClass): AcademicYear => $schoolClass->academicYear)
            ->firstWhere('ulid', $ulid);
    }

    protected function user(): User
    {
        /** @var User $user */
        $user = request()->user();

        return $user;
    }
}
