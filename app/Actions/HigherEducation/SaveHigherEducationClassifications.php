<?php

namespace App\Actions\HigherEducation;

use App\Domain\HigherEducation\DecimalString;
use App\Models\HigherEducationComponent;
use App\Models\HigherEducationComponentScore;
use App\Models\HigherEducationImprovement;
use App\Models\HigherEducationRegime;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Grava, de uma vez, as classificações das provas e as melhorias de uma
 * unidade curricular. Tudo ou nada: uma linha inválida desfaz o lote.
 *
 * Vazio não é zero: uma classificação «registada» sem valor apaga a linha em
 * vez de gravar um zero; uma falta nunca tem classificação.
 */
class SaveHigherEducationClassifications
{
    private const DECIMAL_SCALE = 2;

    /**
     * @param  array<int, array<string, mixed>>  $scores
     * @param  array<int, array<string, mixed>>  $improvements
     */
    public function execute(SchoolClass $class, array $scores, array $improvements, User $recorder): void
    {
        $regime = HigherEducationRegime::query()->where('class_id', $class->id)->firstOrFail();

        DB::transaction(function () use ($class, $regime, $scores, $improvements, $recorder): void {
            foreach ($scores as $row) {
                $this->saveScore($class, $regime, $row, $recorder);
            }
            foreach ($improvements as $row) {
                $this->saveImprovement($class, $regime, $row, $recorder);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function saveScore(SchoolClass $class, HigherEducationRegime $regime, array $row, User $recorder): void
    {
        $enrollment = $class->enrollments()->where('ulid', $row['enrollment'])->firstOrFail();
        $component = $regime->components()->where('ulid', $row['component'])->firstOrFail();
        $score = $row['score'] ?? null;
        $portfolioPoints = $row['portfolio_points'] ?? null;

        if ($row['status'] === 'absent' && $score !== null) {
            throw ValidationException::withMessages(['scores' => __('Uma falta não pode ter classificação.')]);
        }
        if ($score !== null && bccomp(DecimalString::from($score), $component->max_score, self::DECIMAL_SCALE) > 0) {
            throw ValidationException::withMessages(['scores' => __('A classificação excede a cotação máxima da prova.')]);
        }
        if ($portfolioPoints !== null && ! $this->portfolioPointsAreValid($component, $regime, $portfolioPoints, $score)) {
            throw ValidationException::withMessages(['scores' => __('Os pontos de carteira não são válidos para esta prova.')]);
        }

        $keys = ['component_id' => $component->id, 'enrollment_id' => $enrollment->id];

        if ($row['status'] === 'recorded' && $score === null) {
            HigherEducationComponentScore::query()->where($keys)->delete();

            return;
        }

        HigherEducationComponentScore::updateOrCreate($keys, [
            'score' => $score,
            'status' => $row['status'],
            'portfolio_points' => $portfolioPoints,
            'recorded_by' => $recorder->id,
        ]);
    }

    /**
     * Os pontos de carteira só existem em provas que os admitem, dentro do teto
     * do regime e sem passar da classificação da própria prova.
     */
    private function portfolioPointsAreValid(HigherEducationComponent $component, HigherEducationRegime $regime, mixed $portfolioPoints, mixed $score): bool
    {
        if (! $component->allows_portfolio || $regime->portfolio_cap === null) {
            return false;
        }

        $points = DecimalString::from($portfolioPoints);

        if (bccomp($points, $regime->portfolio_cap, self::DECIMAL_SCALE) > 0) {
            return false;
        }

        return $score === null || bccomp($points, DecimalString::from($score), self::DECIMAL_SCALE) <= 0;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function saveImprovement(SchoolClass $class, HigherEducationRegime $regime, array $row, User $recorder): void
    {
        $enrollment = $class->enrollments()->where('ulid', $row['enrollment'])->firstOrFail();
        $value = $row['value'] ?? null;

        if ($value === null) {
            HigherEducationImprovement::query()->where('enrollment_id', $enrollment->id)->delete();

            return;
        }

        if (bccomp(DecimalString::from($value), $regime->improvement_max, self::DECIMAL_SCALE) > 0 || blank($row['justification'] ?? null)) {
            throw ValidationException::withMessages(['improvements' => __('A melhoria exige justificação e não pode exceder o máximo definido.')]);
        }

        HigherEducationImprovement::updateOrCreate(['enrollment_id' => $enrollment->id], [
            'class_id' => $class->id,
            'value' => $value,
            'justification' => $row['justification'],
            'recorded_by' => $recorder->id,
        ]);
    }
}
