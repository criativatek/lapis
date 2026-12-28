<?php

namespace App\Services\HigherEducation\Grid;

use App\Models\HigherEducationGrid;
use App\Models\HigherEducationGridCell;
use App\Models\HigherEducationGridStudent;

/**
 * A grelha como documento: o mesmo conteúdo para o Excel, o CSV e a impressão. Não calcula nada de
 * seu — o total, a classificação e o estado são os da conferência (`GridReview`). Vazio não é zero.
 */
class GridSheet
{
    private const STATUS_LABELS = [
        'complete' => 'Corrigido',
        'incomplete' => 'Por corrigir (em curso)',
        'not_started' => 'Por corrigir',
        HigherEducationGridStudent::STATUS_ABSENT => 'Faltou',
        HigherEducationGridStudent::STATUS_EXCUSED => 'Dispensado',
    ];

    private const RECORD_LABELS = ['recorded' => 'Registada', 'absent' => 'Falta', 'alternative' => 'Realização alternativa autorizada'];

    public function __construct(private readonly GridState $state, private readonly GridReview $review) {}

    /**
     * @return array{
     *     unit: string, class_label: string, year_label: string, title: string, applied_on: string|null,
     *     total: string, scale: string,
     *     items: list<array{group: string|null, label: string, max_points: string, criterion: string|null}>,
     *     groups: list<array{label: string, max_points: string}>,
     *     students: list<array{
     *         number: string|null, name: string,
     *         cells: list<array{state: string, points: string|null}>,
     *         subtotals: list<array{obtained: string, applicable: string}|null>,
     *         obtained: string|null, applicable: string|null, value: string|null,
     *         record_value: string|null, record_status: string,
     *         status: string, comment: string|null
     *     }>
     * }
     */
    public function build(HigherEducationGrid $grid, bool $withComments = false): array
    {
        $grid->load('items', 'schoolClass.subject', 'schoolClass.academicYear');
        $class = $grid->schoolClass;
        $items = $grid->items->values();
        $cells = $this->state->cells($grid);
        $comments = $withComments ? $this->state->students($grid) : collect();

        $groupNames = [];
        if ($items->contains(fn ($item): bool => $item->group_label !== null)) {
            foreach ($items as $item) {
                $name = (string) $item->group_label;
                $groupNames[$name] = bcadd($groupNames[$name] ?? '0', $item->max_points, 2);
            }
        }

        $students = [];
        foreach ($this->review->rows($grid) as $row) {
            $own = $cells[$row['enrollment_id']] ?? [];
            $out = in_array($row['status'], [HigherEducationGridStudent::STATUS_ABSENT, HigherEducationGridStudent::STATUS_EXCUSED], true);

            $subtotals = [];
            foreach (array_keys($groupNames) as $name) {
                $members = $items->filter(fn ($item): bool => (string) $item->group_label === (string) $name);
                $maxima = $members->mapWithKeys(fn ($item): array => [$item->id => $item->max_points])->all();
                $tally = $this->state->tally($maxima, array_intersect_key($own, $maxima));
                // Um grupo por acabar não tem subtotal: um parcial leria-se como o resultado.
                // «Não aplicável» sai da cotação: o subtotal leva a que de facto se aplica.
                $subtotals[] = ! $out && $tally->isComplete() ? ['obtained' => $tally->obtained, 'applicable' => $tally->applicable] : null;
            }

            $record = $row['ambiguous'] ? null : $row['current'];

            $students[] = [
                'number' => $row['number'],
                'name' => $row['name'],
                'cells' => array_values($items->map(fn ($item): array => [
                    'state' => $own[$item->id]->state ?? HigherEducationGridCell::STATE_PENDING,
                    'points' => isset($own[$item->id]) ? $own[$item->id]->points : null,
                ])->all()),
                'subtotals' => $subtotals,
                'obtained' => $row['status'] === 'complete' ? $row['obtained'] : null,
                'applicable' => $row['status'] === 'complete' ? $row['applicable'] : null,
                'value' => $row['value'],
                // O que está mesmo na pauta, que pode não ser o que a grelha dá.
                'record_value' => $record['value'] ?? null,
                'record_status' => match (true) {
                    $row['ambiguous'] => __('Várias tentativas'),
                    $record === null => __('Sem classificação'),
                    default => __(self::RECORD_LABELS[$record['status']] ?? $record['status']),
                },
                'status' => __(self::STATUS_LABELS[$row['status']]),
                'comment' => $comments->get($row['enrollment_id'])?->comment,
            ];
        }

        return [
            'unit' => $class->subject->name,
            'class_label' => $class->label,
            'year_label' => $class->academicYear->label,
            'title' => $grid->title(),
            'applied_on' => $grid->applied_on?->toDateString(),
            'total' => $this->state->total($grid),
            'scale' => $this->review->scale($grid),
            'items' => array_values($items->map(fn ($item): array => [
                'group' => $item->group_label,
                'label' => $item->label,
                'max_points' => $item->max_points,
                'criterion' => $item->criterion_note,
            ])->all()),
            'groups' => array_map(
                fn (string $name, string $max): array => ['label' => $name === '' ? __('Sem grupo') : $name, 'max_points' => $max],
                array_map('strval', array_keys($groupNames)),
                array_values($groupNames),
            ),
            'students' => $students,
        ];
    }
}
