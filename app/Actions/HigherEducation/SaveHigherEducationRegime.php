<?php

namespace App\Actions\HigherEducation;

use App\Domain\HigherEducation\DecimalString;
use App\Models\HigherEducationComponent;
use App\Models\HigherEducationGrid;
use App\Models\HigherEducationRegime;
use App\Models\SchoolClass;
use App\Services\HigherEducation\ClassificationRecords;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Grava o regime de avaliação de uma unidade curricular e as suas provas.
 *
 * Depois de haver classificações a estrutura fica congelada: só se podem
 * alterar designações e critérios pedagógicos. Quem decide o que conta é o
 * professor; o sistema só recusa o que deixaria as notas já lançadas sem sentido.
 */
class SaveHigherEducationRegime
{
    /** Comparações exatas: `bccomp` trunca à escala dada, e 20,005 nunca pode passar por 20,00. */
    private const DECIMAL_SCALE = 10;

    private const REGIME_DECIMAL_FIELDS = ['global_minimum', 'improvement_max', 'exam_minimum', 'exam_max_score', 'portfolio_cap'];

    public function __construct(private readonly ClassificationRecords $records) {}

    /**
     * Grava o regime. Quando ele já existe, o pedido tem de trazer a revisão que o docente
     * via: outra janela que tenha gravado entretanto torna o pedido num conflito, e nada
     * se grava. Cada gravação sobe a revisão, que identifica as regras usadas no cálculo.
     *
     * @param  array<string, mixed>  $data  O regime validado, com a lista `components`.
     */
    public function execute(SchoolClass $class, array $data): void
    {
        DB::transaction(function () use ($class, $data): void {
            $regime = HigherEducationRegime::query()->where('class_id', $class->id)->lockForUpdate()->first();

            if ($regime !== null) {
                $this->refuseStaleRevision($regime, $data['revision'] ?? null);
                if ($this->records->existFor($class)) {
                    $this->refuseStructuralChanges($regime, $data);
                }
            }

            $attributes = collect($data)->except(['components', 'revision'])->all();
            if ($regime === null) {
                $regime = HigherEducationRegime::create([...$attributes, 'class_id' => $class->id, 'revision' => 1]);
            } else {
                $regime->update([...$attributes, 'revision' => $regime->revision + 1]);
            }
            $this->syncComponents($regime, $data['components']);
        });
    }

    /**
     * Aplica um modelo. Nunca substitui em silêncio um regime que já existe: só com
     * pedido expresso de substituição, sobre a revisão que o docente via, e sem registos.
     *
     * @param  array<string, mixed>  $template
     */
    public function applyTemplate(SchoolClass $class, array $template, bool $replace, mixed $revision): void
    {
        DB::transaction(function () use ($class, $template, $replace, $revision): void {
            $regime = HigherEducationRegime::query()->where('class_id', $class->id)->lockForUpdate()->first();

            if ($this->records->existFor($class)) {
                throw ValidationException::withMessages([
                    'components' => __('Não é possível alterar a estrutura porque já existem classificações registadas.'),
                ]);
            }
            if ($regime !== null && ! $replace) {
                throw ValidationException::withMessages([
                    'template' => __('Esta unidade já tem um regime de avaliação. Aplicar o modelo substitui-o: confirme a substituição.'),
                ]);
            }
            if ($regime !== null) {
                $this->refuseStaleRevision($regime, $revision);
            }

            // Na mesma transação (ponto de gravação aninhado): ninguém grava entre a verificação e a substituição.
            $this->execute($class, [...$template, 'revision' => $regime?->revision]);
        });
    }

    private function refuseStaleRevision(HigherEducationRegime $regime, mixed $revision): void
    {
        if ($revision === null || (int) $revision !== $regime->revision) {
            throw ValidationException::withMessages([
                'regime' => __('O regime de avaliação foi alterado noutra janela depois de abrir esta página. Atualize a página e volte a fazer a alteração.'),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function refuseStructuralChanges(HigherEducationRegime $regime, array $data): void
    {
        $existing = $regime->components()->orderBy('position')->get()->values();
        $incoming = $data['components'];

        if ($this->regimeThresholdsChanged($regime, $data) || $this->componentsChanged($existing->all(), $incoming)) {
            throw ValidationException::withMessages([
                'components' => __('Já existem classificações: só pode alterar designações e critérios pedagógicos.'),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function regimeThresholdsChanged(HigherEducationRegime $regime, array $data): bool
    {
        foreach (self::REGIME_DECIMAL_FIELDS as $field) {
            $stored = $regime->{$field};
            if ($this->decimalChanged($stored === null ? null : DecimalString::from($stored), $data[$field] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, HigherEducationComponent>  $existing
     * @param  array<int, array<string, mixed>>  $incoming
     */
    private function componentsChanged(array $existing, array $incoming): bool
    {
        if (count($existing) !== count($incoming)) {
            return true;
        }

        foreach ($existing as $index => $component) {
            if ($this->componentChanged($component, $incoming[$index])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $submitted
     */
    private function componentChanged(HigherEducationComponent $component, array $submitted): bool
    {
        return ($submitted['ulid'] ?? null) !== $component->ulid
            || $this->decimalChanged($component->weight, $submitted['weight'])
            || $this->decimalChanged($component->minimum_value, $submitted['minimum_value'] ?? null)
            || $this->decimalChanged($component->minimum_base, $submitted['minimum_base'])
            || $this->decimalChanged($component->max_score, $submitted['max_score'])
            || (bool) $submitted['allows_portfolio'] !== $component->allows_portfolio;
    }

    /**
     * Vazio não é zero: um valor ausente de um lado só é igual a um valor ausente do outro.
     *
     * @param  numeric-string|null  $stored
     */
    private function decimalChanged(?string $stored, mixed $submitted): bool
    {
        if ($stored === null || $submitted === null) {
            return $stored !== $submitted;
        }

        return bccomp(DecimalString::from($submitted), $stored, self::DECIMAL_SCALE) !== 0;
    }

    /**
     * @param  array<int, array<string, mixed>>  $componentsData
     */
    private function syncComponents(HigherEducationRegime $regime, array $componentsData): void
    {
        $keptIds = [];
        foreach ($componentsData as $position => $componentData) {
            $component = isset($componentData['ulid'])
                ? $regime->components()->where('ulid', $componentData['ulid'])->first()
                : null;
            $attributes = [...collect($componentData)->except('ulid')->all(), 'position' => $position + 1];

            if ($component === null) {
                $component = $regime->components()->create($attributes);
            } else {
                $component->update($attributes);
            }
            $keptIds[] = $component->id;
        }

        $removed = $regime->components()->whereNotIn('id', $keptIds);
        if (HigherEducationGrid::query()->whereIn('component_id', (clone $removed)->pluck('id'))->exists()) {
            throw ValidationException::withMessages([
                'components' => __('Uma das provas que ia remover tem uma grelha de correção. Elimine primeiro a grelha.'),
            ]);
        }
        $removed->delete();
    }
}
