<?php

namespace App\Support\Accompaniment;

use App\Models\Accompaniment;
use App\Models\GoalArea;
use App\Models\GoalAutonomyLevel;
use App\Models\GoalIndicatorType;
use App\Models\GoalPerformance;
use App\Models\GoalScaleLevel;
use App\Models\PedagogicalResource;
use App\Models\StudentGoal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as ValidatorInstance;

/**
 * A validação dos objetivos individuais e das suas observações (E13), num só sítio.
 *
 * SÓ A DESCRIÇÃO É OBRIGATÓRIA. Tudo o resto é opcional e, quando vem, tem de fazer
 * sentido para o tipo de indicador: um valor numérico só num indicador numérico, um
 * nível da escala só numa escala qualitativa, uma unidade só numa frequência. A recusa é
 * um 422 com a frase em português e o nome do campo de `lang/pt_PT/validation.php`.
 *
 * Corre DEPOIS da autorização (o controlador autoriza primeiro): quem não pode ver o
 * objetivo recebe 404, nunca um 422 que confirme que ele existe.
 */
final class StudentGoalRules
{
    public const TEXT_MAX = 2000;

    /**
     * @return array<string, mixed>
     */
    public static function goal(Request $request, ?StudentGoal $existing = null): array
    {
        $type = GoalIndicatorType::tryFrom((string) $request->input('indicator_type', GoalIndicatorType::Narrative->value)) ?? GoalIndicatorType::Narrative;

        $validator = Validator::make($request->all(), [
            'description' => ['required', 'string', 'max:'.self::TEXT_MAX],
            'area' => ['nullable', Rule::enum(GoalArea::class)],
            'initial_situation' => ['nullable', 'string', 'max:'.self::TEXT_MAX],
            'expected_outcome' => ['nullable', 'string', 'max:'.self::TEXT_MAX],
            'starts_on' => ['nullable', 'date'],
            'due_on' => ['nullable', 'date'],
            'strategies' => ['nullable', 'string', 'max:'.self::TEXT_MAX],
            'monitoring_criteria' => ['nullable', 'string', 'max:'.self::TEXT_MAX],
            'indicator_type' => ['nullable', Rule::enum(GoalIndicatorType::class)],
            'indicator_unit' => ['nullable', 'string', 'max:40'],
            'indicator_target' => ['nullable', 'numeric'],
            'share_with_class_teachers' => ['nullable', 'boolean'],
            'responsibles' => ['nullable', 'array', 'max:20'],
            'responsibles.*' => ['integer'],
            // Banco de recursos e estratégias (EE17): os recursos referidos (ausente = não mexer).
            'resources' => ['sometimes', 'array', 'max:'.PedagogicalResource::LINKS_MAX],
            'resources.*' => ['string', 'size:26'],
        ]);

        $validator->after(function (ValidatorInstance $validator) use ($request, $type, $existing): void {
            $startsOn = (string) ($request->input('starts_on') ?: ($existing?->starts_on?->toDateString() ?? ''));
            $dueOn = (string) $request->input('due_on', '');

            if ($startsOn !== '' && $dueOn !== '' && ! $validator->errors()->has('due_on') && strtotime($dueOn) !== false && strtotime($startsOn) !== false && $dueOn < substr($startsOn, 0, 10)) {
                $validator->errors()->add('due_on', (string) __('O prazo não pode ser anterior ao início do objetivo.'));
            }

            if (trim((string) $request->input('indicator_unit', '')) !== '' && $type !== GoalIndicatorType::Frequency) {
                $validator->errors()->add('indicator_unit', (string) __('A unidade só se indica num indicador de frequência.'));
            }

            $target = $request->input('indicator_target');

            if ($target !== null && $target !== '' && ! $validator->errors()->has('indicator_target')) {
                if (! $type->isNumeric()) {
                    $validator->errors()->add('indicator_target', (string) __('O valor-alvo só se indica num indicador numérico (frequência, percentagem ou duração).'));
                } else {
                    self::checkNumber($validator, 'indicator_target', $target, $type);
                }
            }

            // O tipo de indicador não muda depois de haver valores registados: os valores
            // antigos deixariam de ter sentido. Reformula-se com um objetivo novo.
            if ($existing !== null && $existing->indicator_type !== $type
                && $existing->observations()->where(fn ($query) => $query->whereNotNull('value')->orWhereNotNull('scale_level'))->exists()) {
                $validator->errors()->add('indicator_type', (string) __('O tipo de indicador não muda depois de haver valores registados. Para medir de outra forma, crie um objetivo novo.'));
            }
        });

        return $validator->validate();
    }

    /**
     * @return array<string, mixed>
     */
    public static function observation(Request $request, StudentGoal $goal): array
    {
        $type = $goal->indicator_type;

        $validator = Validator::make($request->all(), [
            'observed_on' => ['nullable', 'date'],
            'value' => ['nullable', 'numeric'],
            'scale_level' => ['nullable', Rule::enum(GoalScaleLevel::class)],
            'autonomy_level' => ['nullable', Rule::enum(GoalAutonomyLevel::class)],
            'performance' => ['nullable', Rule::enum(GoalPerformance::class)],
            'note' => ['nullable', 'string', 'max:'.self::TEXT_MAX],
        ]);

        $validator->after(function (ValidatorInstance $validator) use ($request, $type): void {
            $value = $request->input('value');
            $hasValue = $value !== null && $value !== '';

            if ($hasValue && ! $validator->errors()->has('value')) {
                if (! $type->isNumeric()) {
                    $validator->errors()->add('value', (string) __('Este objetivo não tem um indicador numérico: o valor não se regista. Use os níveis ou uma nota.'));
                } else {
                    self::checkNumber($validator, 'value', $value, $type);
                }
            }

            $hasScale = (string) $request->input('scale_level', '') !== '';

            if ($hasScale && $type !== GoalIndicatorType::QualitativeScale && ! $validator->errors()->has('scale_level')) {
                $validator->errors()->add('scale_level', (string) __('O nível da escala só se regista num objetivo com indicador de escala qualitativa.'));
            }

            $empty = ! $hasValue && ! $hasScale
                && (string) $request->input('autonomy_level', '') === ''
                && (string) $request->input('performance', '') === ''
                && trim((string) $request->input('note', '')) === '';

            if ($empty) {
                $validator->errors()->add('note', (string) __('Registe pelo menos um valor, um nível ou uma nota.'));
            }

            $observedOn = (string) $request->input('observed_on', '');

            if ($observedOn !== '' && ! $validator->errors()->has('observed_on') && strtotime($observedOn) !== false
                && substr($observedOn, 0, 10) > Accompaniment::tenantToday()->toDateString()) {
                $validator->errors()->add('observed_on', (string) __('Uma observação não pode ter uma data futura.'));
            }
        });

        return $validator->validate();
    }

    /**
     * O número de um indicador, dentro dos limites do tipo (inteiro na frequência e na
     * duração; 0 a 100 na percentagem).
     */
    private static function checkNumber(ValidatorInstance $validator, string $field, mixed $raw, GoalIndicatorType $type): void
    {
        $bounds = $type->numericBounds();

        if ($bounds === null || ! is_numeric($raw)) {
            return;
        }

        $number = (float) $raw;

        if ($bounds['integer'] && floor($number) !== $number) {
            $validator->errors()->add($field, $type === GoalIndicatorType::Duration
                ? (string) __('A duração regista-se em minutos inteiros.')
                : (string) __('A frequência regista-se em números inteiros.'));

            return;
        }

        if ($number < $bounds['min'] || $number > $bounds['max']) {
            $validator->errors()->add($field, match ($type) {
                GoalIndicatorType::Percentage => (string) __('A percentagem tem de estar entre 0 e 100.'),
                GoalIndicatorType::Duration => (string) __('A duração tem de estar entre 0 e 1440 minutos.'),
                default => (string) __('A frequência tem de estar entre 0 e 9999.'),
            });
        }
    }
}
