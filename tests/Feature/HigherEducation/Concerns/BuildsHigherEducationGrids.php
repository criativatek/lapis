<?php

namespace Tests\Feature\HigherEducation\Concerns;

use App\Models\HigherEducationComponentScore;
use App\Models\HigherEducationGrid;
use App\Models\HigherEducationGridItem;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

/** Monta e corrige grelhas pelos pedidos que as páginas fazem. */
trait BuildsHigherEducationGrids
{
    use BuildsHigherEducationUnits;

    /**
     * @param  list<string>  $maxima
     */
    protected function grid(int $component, array $maxima): HigherEducationGrid
    {
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/grelhas", ['component' => $this->heComponents[$component]->ulid])->assertSessionHasNoErrors();
        $grid = $this->inTenant($this->heOrganization, fn () => HigherEducationGrid::query()->where('component_id', $this->heComponents[$component]->id)->sole());
        $this->structure($grid, $maxima)->assertSessionHasNoErrors();

        return $grid;
    }

    /**
     * @param  list<string>  $maxima
     */
    protected function structure(HigherEducationGrid $grid, array $maxima, ?string $expected = null): TestResponse
    {
        $existing = $this->items($grid);
        $items = [];
        foreach ($maxima as $index => $max) {
            $items[] = ['ulid' => $existing[$index]->ulid ?? null, 'group' => null, 'label' => 'Q'.($index + 1), 'max_points' => $max];
        }

        return $this->heAct()->put("/superior/grelhas/{$grid->ulid}/questoes", [
            'revision' => $this->inTenant($this->heOrganization, fn () => $grid->fresh()->revision),
            'applied_on' => '2027-01-12', 'expected_total' => $expected, 'items' => $items,
        ]);
    }

    /** @return list<HigherEducationGridItem> */
    protected function items(HigherEducationGrid $grid): array
    {
        return $this->inTenant($this->heOrganization, fn () => $grid->items()->get()->all());
    }

    /**
     * Grava células sobre a versão atual: `''` limpa, `blank` é resposta em branco, `na` não aplicável.
     *
     * @param  array<int, array<int, string>>  $values  [estudante][questão] => valor
     */
    protected function cells(HigherEducationGrid $grid, array $values): TestResponse
    {
        $items = $this->items($grid);
        $cells = [];
        foreach ($values as $student => $byItem) {
            foreach ($byItem as $item => $value) {
                $version = $this->inTenant($this->heOrganization, fn () => $grid->cells()->where('item_id', $items[$item]->id)
                    ->where('enrollment_id', $this->heEnrollments[$student]->id)->value('version'));
                $cells[] = $this->cell($this->heEnrollments[$student]->ulid, $items[$item]->ulid, $value, (int) $version);
            }
        }

        return $this->heAct()->put("/superior/grelhas/{$grid->ulid}/celulas", ['cells' => $cells, 'students' => []]);
    }

    /** @return array<string, mixed> */
    protected function cellPayload(HigherEducationGrid $grid, int $student, int $item, string $value, int $version): array
    {
        return ['cells' => [$this->cell($this->heEnrollments[$student]->ulid, $this->items($grid)[$item]->ulid, $value, $version)], 'students' => []];
    }

    /** @return array<string, mixed> */
    private function cell(string $enrollment, string $item, string $value, int $version): array
    {
        $state = match ($value) {
            '' => 'pending',
            'blank' => 'blank',
            'na' => 'not_applicable',
            default => 'scored',
        };

        return ['enrollment' => $enrollment, 'item' => $item, 'state' => $state, 'points' => $state === 'scored' ? $value : null, 'version' => $version];
    }

    /**
     * @param  array<int, string>  $statuses  [estudante] => estado
     */
    protected function statuses(HigherEducationGrid $grid, array $statuses): TestResponse
    {
        $students = [];
        foreach ($statuses as $student => $status) {
            $students[] = ['enrollment' => $this->heEnrollments[$student]->ulid, 'status' => $status, 'version' => 0];
        }

        return $this->heAct()->put("/superior/grelhas/{$grid->ulid}/celulas", ['cells' => [], 'students' => $students]);
    }

    /**
     * As linhas da conferência, pela ordem dos estudantes inscritos.
     *
     * @return list<array<string, mixed>>
     */
    protected function reviewRows(HigherEducationGrid $grid): array
    {
        $response = $this->heAct()->get("/superior/grelhas/{$grid->ulid}/conferencia")->assertOk();
        $rows = collect(json_decode((string) json_encode(AssertableInertia::fromTestResponse($response)->toArray()['props']['rows']), true))->keyBy('enrollment');

        return array_map(fn ($enrollment): array => $rows[$enrollment->ulid], $this->heEnrollments);
    }

    /**
     * Confirma as linhas dadas ou, sem elas, tudo o que a conferência marca por omissão (novas e
     * atualizações desta grelha; nunca as substituições de valores lançados à mão).
     *
     * @param  list<array<string, mixed>>|null  $rows
     */
    protected function confirm(HigherEducationGrid $grid, ?array $rows = null): TestResponse
    {
        $rows ??= array_values(array_map(
            fn (array $row): array => ['enrollment' => $row['enrollment'], 'key' => $row['key'], 'revision' => $row['revision']],
            array_filter($this->reviewRows($grid), fn (array $row): bool => in_array($row['action'], ['create', 'update'], true)),
        ));

        return $this->heAct()->post("/superior/grelhas/{$grid->ulid}/confirmar", ['rows' => $rows]);
    }

    protected function componentScore(int $student, int $component = 0): ?HigherEducationComponentScore
    {
        return $this->inTenant($this->heOrganization, fn () => HigherEducationComponentScore::query()
            ->where('component_id', $this->heComponents[$component]->id)->where('enrollment_id', $this->heEnrollments[$student]->id)->first());
    }
}
