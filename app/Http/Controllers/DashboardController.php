<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\AssessmentProfile;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\User;
use App\Services\Dashboard\DashboardComposer;
use App\Support\Retention\AcademicYearRetentionClassifier;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The teacher's home (§23.2): the day, what still needs a decision, what got
 * done, how the classes are — everything read by DashboardComposer, plus the
 * two adoption checklists. It only surfaces work already created elsewhere;
 * it decides nothing.
 */
class DashboardController extends Controller
{
    public function __invoke(AcademicYearRetentionClassifier $retentionClassifier, DashboardComposer $composer): Response
    {
        $teacher = $this->user();

        $academicYears = AcademicYear::query()->get();
        $currentAcademicYear = $retentionClassifier->currentYearFor($academicYears);
        $hasSubjects = Subject::query()->exists();

        // A prontidão do ano e os primeiros passos leem TODAS as turmas do
        // professor (uma turma arquivada já foi criada); o painel do dia lê
        // as não arquivadas, no DashboardComposer.
        $classes = SchoolClass::query()
            ->whereHas('teachers', fn ($query) => $query->whereKey($teacher->getKey()))
            ->with(['subject', 'academicYear'])
            ->orderByDesc('created_at')
            ->get();

        $currentAcademicYearClasses = $currentAcademicYear === null
            ? collect()
            : $classes->where('academic_year_id', $currentAcademicYear->id)->values();

        return Inertia::render('Dashboard', [
            'teacherName' => $teacher->name,
            'readiness' => $this->readiness(
                $academicYears,
                $currentAcademicYear,
                $currentAcademicYearClasses,
                $hasSubjects,
            ),
            'firstSteps' => $this->firstSteps($teacher, $currentAcademicYearClasses, $academicYears->isNotEmpty(), $hasSubjects),
            // O dia, a semana, a fila, o arrumado, as turmas e o período — só
            // factos, já gated pelos módulos legíveis (0.180.0).
            'dashboard' => $composer->compose($teacher),
        ]);
    }

    /**
     * @param  Collection<int, AcademicYear>  $academicYears
     * @param  Collection<int, SchoolClass>  $currentAcademicYearClasses
     * @return array{is_ready: bool, items: list<array{id: string, name: string, description: string, completed: bool, is_next: bool, cta: array{label: string, href: string}|null}>}
     */
    private function readiness(
        Collection $academicYears,
        ?AcademicYear $currentAcademicYear,
        Collection $currentAcademicYearClasses,
        bool $hasSubjects,
    ): array {
        $hasActiveAcademicYear = $academicYears->contains(
            fn (AcademicYear $academicYear): bool => $academicYear->status === AcademicYearStatus::Active
        );
        // Só um perfil com versão disponível serve a uma turma: um perfil ainda
        // «em preparação» não conclui o passo, mas diz-se que existe.
        $yearProfiles = fn () => AssessmentProfile::query()->where('academic_year_id', $currentAcademicYear?->id);
        $hasAssessmentProfile = $currentAcademicYear !== null
            && $yearProfiles()->whereNotNull('current_version_id')->exists();
        $hasProfileInPreparation = $currentAcademicYear !== null && ! $hasAssessmentProfile
            && $yearProfiles()->exists();
        $hasClass = $currentAcademicYearClasses->isNotEmpty();
        $classWithProfile = $currentAcademicYearClasses->first(
            fn (SchoolClass $class): bool => $class->assessment_profile_version_id !== null
        );

        $draftAcademicYear = $currentAcademicYear?->status === AcademicYearStatus::Draft
            ? $currentAcademicYear
            : $academicYears->first(fn (AcademicYear $academicYear): bool => $academicYear->status === AcademicYearStatus::Draft);
        $classForProfile = $currentAcademicYearClasses->first();

        // Cada botão só aparece a quem pode fazer o que ele leva a fazer
        // (as mesmas políticas de firstClassStep()): um membro de instituição
        // que não é o responsável acabaria num 403 ou numa página só de
        // leitura, e por isso vê a quem pedir.
        $teacher = $this->user();
        $yearCta = $draftAcademicYear === null
            ? ($teacher->can('create', AcademicYear::class)
                ? ['label' => 'Criar ano letivo', 'href' => route('academic-years.create')]
                : null)
            : ($teacher->can('update', $draftAcademicYear)
                ? ['label' => 'Ativar ano letivo', 'href' => route('academic-years.edit', $draftAcademicYear)]
                : null);
        $subjectsCta = $teacher->can('create', Subject::class)
            ? ['label' => 'Configurar disciplinas', 'href' => route('subjects.index')]
            : null;
        $profileCta = $teacher->can('create', AssessmentProfile::class)
            ? ['label' => $hasProfileInPreparation ? 'Tornar perfil disponível' : 'Criar ou reutilizar perfil', 'href' => route('assessment-profiles.index')]
            : null;

        $items = collect([
            [
                'id' => 'academic_year',
                'name' => 'Ano letivo ativo',
                'description' => $hasActiveAcademicYear
                    ? 'O ano letivo está ativo.'
                    : ($yearCta === null ? 'Ainda não há um ano letivo ativo. Peça ao responsável da organização que o crie ou ative.' : 'Crie ou ative o ano letivo.'),
                'completed' => $hasActiveAcademicYear,
                'cta' => $yearCta,
            ],
            [
                'id' => 'subjects',
                'name' => 'Disciplinas configuradas',
                'description' => $hasSubjects
                    ? 'As disciplinas estão configuradas.'
                    : ($subjectsCta === null ? 'Ainda não existem disciplinas. Peça ao responsável da organização que as adicione.' : 'Adicione as disciplinas que leciona.'),
                'completed' => $hasSubjects,
                'cta' => $subjectsCta,
            ],
            [
                'id' => 'assessment_profile',
                'name' => 'Perfil de avaliação para este ano',
                'description' => $hasAssessmentProfile
                    ? 'Já existe um perfil disponível para este ano.'
                    : ($hasProfileInPreparation
                        ? ($profileCta === null
                            ? 'Já existe um perfil para este ano, mas ainda está em preparação. Peça ao responsável da organização que o torne disponível.'
                            : 'Já existe um perfil para este ano, mas ainda está em preparação. Torne-o disponível para o poder usar nas turmas.')
                        : ($profileCta === null ? 'Ainda não existe um perfil para este ano. Peça ao responsável da organização que o crie ou reutilize.' : 'Crie ou reutilize um perfil para este ano.')),
                'completed' => $hasAssessmentProfile,
                'cta' => $profileCta,
            ],
            [
                'id' => 'class',
                'name' => 'Turma criada',
                'description' => $hasClass ? 'Já tem uma turma neste ano.' : 'Crie a primeira turma deste ano.',
                'completed' => $hasClass,
                'cta' => ['label' => 'Criar turma', 'href' => route('classes.create')],
            ],
            [
                'id' => 'class_profile',
                'name' => 'Perfil associado a uma turma',
                'description' => $classWithProfile !== null ? 'Uma turma já tem um perfil associado.' : 'Associe um perfil a uma das suas turmas.',
                'completed' => $classWithProfile !== null,
                'cta' => $classForProfile === null
                    ? null
                    : ['label' => 'Associar perfil', 'href' => route('classes.show', $classForProfile)],
            ],
        ]);

        $nextItemIndex = $items->search(fn (array $item): bool => ! $item['completed']);

        /** @param array{id: string, name: string, description: string, completed: bool, cta: array{label: string, href: string}|null} $item */
        $items = $items->map(function (array $item, int $index) use ($nextItemIndex): array {
            $isNext = $nextItemIndex !== false && $index === $nextItemIndex;

            return [
                ...$item,
                'is_next' => $isNext,
                'cta' => $isNext ? $item['cta'] : null,
            ];
        });

        return [
            'is_ready' => $nextItemIndex === false,
            'items' => array_values($items->all()),
        ];
    }

    /**
     * "Primeiros passos" (A1a, Onboarding & Help) — whether this teacher has
     * actually STARTED USING the app, not whether the account is configured.
     * A deliberately different question from readiness() above, kept in its
     * own method/prop/ids so the two never influence one another — item 1
     * happens to read the same underlying fact as readiness()'s own `class`
     * item (reusing the collection already computed in __invoke(), not a
     * second query), but that is the only thing they share.
     *
     * Same principle as readiness(): every item is derived live from whether
     * the real thing already exists, never a stored checkbox. The one piece
     * of state this feature persists at all — `onboarding_dismissed_at` — only
     * ever says whether the card is hidden; it is never read to decide
     * whether a step is complete.
     *
     * @param  Collection<int, SchoolClass>  $currentAcademicYearClasses
     * @return array{dismissed: bool, all_done: bool, items: list<array{id: string, name: string, description: string, completed: bool, cta: array{label: string, href: string}|null}>}
     */
    private function firstSteps(User $teacher, Collection $currentAcademicYearClasses, bool $hasAcademicYear, bool $hasSubjects): array
    {
        $hasClass = $currentAcademicYearClasses->isNotEmpty();
        // Numa instituição, «já começou» é sobre o trabalho do próprio
        // professor: um aluno, um elemento ou um resultado de um colega não
        // contam. Na conta pessoal só há um professor, e a leitura fica como
        // era (toda a organização).
        $taughtClassIds = app(CurrentOrganization::class)->get()->isPersonal()
            ? null
            : SchoolClass::query()->taughtBy($teacher)->select('classes.id');
        $enrollments = Enrollment::query()->active()
            ->when($taughtClassIds !== null, fn ($query) => $query->whereIn('class_id', $taughtClassIds));
        $instruments = Instrument::query()
            ->when($taughtClassIds !== null, fn ($query) => $query->whereIn('class_id', $taughtClassIds));
        $scores = StudentItemScore::query()
            ->when($taughtClassIds !== null, fn ($query) => $query->whereIn(
                'enrollment_id',
                Enrollment::query()->select('enrollments.id')->whereIn('class_id', $taughtClassIds),
            ));

        $hasStudent = $enrollments->exists();
        $hasInstrument = $instruments->exists();
        $hasResult = $scores->exists();

        // Only fetched when actually needed for a CTA target below — never to
        // decide completeness, which the exists() checks above already settled.
        $classForEnrollment = $hasClass && ! $hasStudent ? $currentAcademicYearClasses->first() : null;
        $instrumentForResult = $hasInstrument && ! $hasResult ? (clone $instruments)->latest('id')->first() : null;

        [$classDescription, $classCta] = $hasClass
            ? ['Já criou a sua primeira turma.', null]
            : $this->firstClassStep($teacher, $hasAcademicYear, $hasSubjects);

        $items = [
            [
                'id' => 'class',
                'name' => 'Turma criada',
                'description' => $classDescription,
                'completed' => $hasClass,
                'cta' => $classCta,
            ],
            [
                'id' => 'student',
                'name' => 'Aluno inscrito',
                'description' => $hasStudent ? 'Já tem pelo menos um aluno inscrito.' : 'Inscreva o primeiro aluno numa turma.',
                'completed' => $hasStudent,
                'cta' => $classForEnrollment === null
                    ? null
                    : ['label' => 'Inscrever aluno', 'href' => route('classes.show', $classForEnrollment)],
            ],
            [
                'id' => 'instrument',
                'name' => 'Elemento de avaliação criado',
                'description' => $hasInstrument
                    ? 'Já criou um elemento de avaliação.'
                    : ($hasClass ? 'Crie o primeiro elemento de avaliação.' : 'Um elemento de avaliação pertence a uma turma: crie primeiro a turma.'),
                'completed' => $hasInstrument,
                // Sem turma, a escolha de turma do elemento não tem para onde ir.
                'cta' => $hasInstrument || ! $hasClass ? null : ['label' => 'Criar elemento de avaliação', 'href' => route('instruments.create-picker')],
            ],
            [
                'id' => 'result',
                'name' => 'Resultado registado',
                'description' => $hasResult ? 'Já registou pelo menos um resultado.' : 'Registe o primeiro resultado na grelha de correção.',
                'completed' => $hasResult,
                'cta' => $instrumentForResult === null
                    ? null
                    : ['label' => 'Registar resultado', 'href' => route('instruments.show', $instrumentForResult)],
            ],
        ];

        return [
            'dismissed' => $teacher->hasDismissedOnboarding(),
            'all_done' => collect($items)->every(fn (array $item): bool => $item['completed']),
            'items' => $items,
        ];
    }

    /**
     * A class belongs to an academic year and a subject, so «Criar turma» is
     * only the right next step once both exist — otherwise the form opens with
     * two empty required selects. Same order as readiness(): year, then
     * subjects. Only the organization's owner can create either (the policies),
     * so for anyone else the step says whom to ask instead of offering a
     * button that ends in a 403.
     *
     * @return array{0: string, 1: array{label: string, href: string}|null}
     */
    private function firstClassStep(User $teacher, bool $hasAcademicYear, bool $hasSubjects): array
    {
        if (! $hasAcademicYear) {
            return $teacher->can('create', AcademicYear::class)
                ? ['Antes da primeira turma, crie o ano letivo.', ['label' => 'Criar ano letivo', 'href' => route('academic-years.create')]]
                : ['Ainda não existe um ano letivo. Peça ao responsável da organização que o crie.', null];
        }

        if (! $hasSubjects) {
            return $teacher->can('create', Subject::class)
                ? ['Antes da primeira turma, adicione as disciplinas que leciona.', ['label' => 'Adicionar disciplina', 'href' => route('subjects.index')]]
                : ['Ainda não existem disciplinas. Peça ao responsável da organização que as adicione.', null];
        }

        return ['O primeiro passo: crie a sua primeira turma.', ['label' => 'Criar turma', 'href' => route('classes.create')]];
    }

    protected function user(): User
    {
        /** @var User $user */
        $user = request()->user();

        return $user;
    }
}
