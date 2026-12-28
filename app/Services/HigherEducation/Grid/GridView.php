<?php

namespace App\Services\HigherEducation\Grid;

use App\Domain\HigherEducation\DecimalString;
use App\Models\ClassGroup;
use App\Models\EducationLevel;
use App\Models\HigherEducationGrid;
use App\Models\HigherEducationGridCell;
use App\Models\HigherEducationGridStudent;
use App\Models\SchoolClass;
use App\Support\Entitlements\Entitlements;
use App\Support\HigherEducation\Conditions;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

/** As props das três páginas da grelha: questões, correção e conferência. */
class GridView
{
    public function __construct(private readonly GridState $state, private readonly GridReview $review) {}

    /**
     * @return array<string, mixed>
     */
    public function correction(HigherEducationGrid $grid): array
    {
        $grid->load('items', 'schoolClass.subject', 'schoolClass.academicYear');
        $class = $grid->schoolClass;
        $enrollments = $this->state->enrollments($class);
        $enrollmentUlids = $enrollments->pluck('ulid', 'id');
        $itemUlids = $grid->items->pluck('ulid', 'id');

        $cells = [];
        foreach ($grid->cells()->toBase()->get(['enrollment_id', 'item_id', 'state', 'points', 'version']) as $cell) {
            $enrollment = $enrollmentUlids->get($cell->enrollment_id);
            if ($enrollment !== null && $itemUlids->has($cell->item_id)) {
                $cells["{$enrollment}:{$itemUlids->get($cell->item_id)}"] = [
                    'state' => $cell->state,
                    'points' => $cell->points === null ? null : bcadd(DecimalString::from($cell->points), '0', 2),
                    'version' => (int) $cell->version,
                ];
            }
        }
        $commentsEnabled = (bool) config('lapis.higher_education.grid_comments');
        $statuses = [];
        $comments = [];
        foreach ($this->state->students($grid) as $enrollmentId => $student) {
            $enrollment = $enrollmentUlids->get($enrollmentId);
            if ($enrollment !== null) {
                $statuses[$enrollment] = ['status' => $student->status, 'version' => $student->version];
                if ($commentsEnabled && $student->comment_version > 0) {
                    $comments[$enrollment] = ['comment' => $student->comment, 'version' => $student->comment_version];
                }
            }
        }

        $groups = $class->classGroups()->active()->with('memberships')->get();

        return [
            ...$this->header($grid),
            'items' => $this->items($grid),
            'students' => $enrollments->map(fn ($enrollment): array => [
                'enrollment' => $enrollment->ulid,
                'name' => $enrollment->student->identity->display_name ?? '',
                'number' => $enrollment->student->identity?->school_number,
                'groups' => $groups->filter(fn (ClassGroup $group): bool => $group->memberships->contains(fn ($membership): bool => $membership->enrollment_id === $enrollment->id && $membership->effective_until === null))
                    ->pluck('ulid')->values()->all(),
            ])->values()->all(),
            'groups' => $groups->map(fn (ClassGroup $group): array => ['ulid' => $group->ulid, 'name' => $group->label])->values()->all(),
            'cells' => (object) $cells,
            'statuses' => (object) $statuses,
            'commentsEnabled' => $commentsEnabled,
            'comments' => (object) $comments,
            'scope' => [
                'organizationUlid' => app(CurrentOrganization::class)->get()->ulid,
                'userId' => auth()->id(),
                'instrumentUlid' => $grid->ulid,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function structure(HigherEducationGrid $grid): array
    {
        $grid->load('items', 'schoolClass.subject', 'schoolClass.academicYear');
        $withData = HigherEducationGridCell::query()->where('grid_id', $grid->id)->where('state', '!=', HigherEducationGridCell::STATE_PENDING)->distinct()->pluck('item_id')->all();

        return [
            ...$this->header($grid),
            'items' => array_map(
                fn (array $item, $model): array => [...$item, 'has_scores' => in_array($model->id, $withData, false)],
                $this->items($grid),
                $grid->items->all(),
            ),
            'deletable' => $withData === [] && ! $grid->students()->where(fn ($query) => $query->where('status', '!=', HigherEducationGridStudent::STATUS_PENDING)
                ->orWhereNotNull('transferred_event_id')->orWhereNotNull('transferred_attempt_id')->orWhereNotNull('comment'))->exists(),
            // Só numa grelha ainda sem questões: copiar por cima de questões gravadas não é o que se quer.
            'sources' => $grid->items->isEmpty() && $this->canEdit($grid->schoolClass) ? $this->sources($grid) : [],
        ];
    }

    /**
     * As estruturas que o docente pode reutilizar: as grelhas com questões das unidades do Ensino
     * Superior em que é docente com escrita (não como observador), nesta organização. O filtro vai na
     * consulta, antes do limite. Só questões, cotações e critérios; nada de estudantes.
     *
     * @return list<array{ulid: string, title: string, items: list<array{group: string|null, label: string, max_points: string, criterion: string|null}>}>
     */
    private function sources(HigherEducationGrid $grid): array
    {
        $grids = HigherEducationGrid::query()
            ->whereKeyNot($grid->getKey())
            ->whereHas('items')
            ->whereHas('schoolClass', fn ($query) => $query
                ->whereHas('academicYear', fn ($year) => $year->where('education_level', EducationLevel::Higher))
                ->whereHas('teachers', fn ($teachers) => $teachers->whereKey(auth()->id())->where('class_teachers.role', '!=', 'observer')))
            ->with(['items', 'component', 'schoolClass.subject', 'schoolClass.academicYear'])
            ->latest('id')
            ->limit(200)
            ->get();

        return array_values($grids->map(fn (HigherEducationGrid $source): array => [
            'ulid' => $source->ulid,
            'title' => "{$source->title()} · {$source->schoolClass->subject->name} ({$source->schoolClass->label}, {$source->schoolClass->academicYear->label})",
            'items' => array_map(fn (array $item): array => [
                'group' => $item['group'], 'label' => $item['label'], 'max_points' => $item['max_points'], 'criterion' => $item['criterion'],
            ], $this->items($source)),
        ])->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function review(HigherEducationGrid $grid): array
    {
        $grid->load('items', 'schoolClass.subject', 'schoolClass.academicYear');

        return [
            ...$this->header($grid),
            'rows' => array_map(
                fn (array $row): array => Arr::except($row, ['enrollment_id', 'attempt_id', 'portfolio_points', 'ambiguous', 'on_sheet']),
                $this->review->rows($grid),
            ),
            'closed' => $this->state->closedReason($grid->schoolClass),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function header(HigherEducationGrid $grid): array
    {
        $class = $grid->schoolClass;

        return [
            'unit' => [
                'ulid' => $class->ulid,
                'name' => $class->subject->name,
                'code' => $class->subject->code,
                'label' => $class->label,
                'year_label' => $class->academicYear->label,
            ],
            'grid' => [
                'ulid' => $grid->ulid,
                'title' => $grid->title(),
                'exam' => $grid->isExam(),
                'applied_on' => $grid->applied_on?->toDateString(),
                'revision' => $grid->revision,
                'total' => $this->state->total($grid),
                'scale' => $this->review->scale($grid),
                'confirmed_at' => $grid->confirmed_at?->toIso8601String(),
            ],
            'canEdit' => $this->canEdit($class),
            'conditionsNotice' => $this->conditionsNotice($class),
        ];
    }

    /**
     * @return list<array{ulid: string, group: string|null, label: string, max_points: string, criterion: string|null}>
     */
    private function items(HigherEducationGrid $grid): array
    {
        return array_values($grid->items->map(fn ($item): array => [
            'ulid' => $item->ulid,
            'group' => $item->group_label,
            'label' => $item->label,
            'max_points' => $item->max_points,
            'criterion' => $item->criterion_note,
        ])->all());
    }

    private function canEdit(SchoolClass $class): bool
    {
        return Gate::allows('manageAssessmentMoments', $class) && app(Entitlements::class)->allows('higher_education')
            && $this->conditionsNotice($class) === null;
    }

    /** O motivo do portão das condições, para quem escreveria nesta unidade e agora não pode. */
    private function conditionsNotice(SchoolClass $class): ?string
    {
        $user = auth()->user();
        if ($user === null || ! Gate::allows('manageAssessmentMoments', $class)) {
            return null;
        }
        $organization = app(CurrentOrganization::class)->get();

        return Conditions::canWrite($organization, $user) ? null : Conditions::refusal($organization, $user);
    }
}
