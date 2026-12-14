<?php

namespace App\Support\Accompaniment;

/**
 * O MOMENTO de um pedido de colaboração (E14-3), tal como chega de um formulário: o dia e,
 * opcionalmente, o intervalo de horas — as duas horas juntas, e só com o dia. As mesmas regras nos
 * pedidos internos, nos externos e nos diretos entre contas pessoais.
 */
final class CollaborationMoment
{
    /**
     * `$today` impõe «não anterior a hoje» (na criação; na alteração confere-o a ação, com a linha
     * bloqueada).
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(?string $today): array
    {
        return [
            'moment_on' => ['nullable', 'date_format:Y-m-d', 'required_with:moment_starts_at,moment_ends_at', ...($today === null ? [] : ['after_or_equal:'.$today])],
            'moment_starts_at' => ['nullable', 'date_format:H:i', 'required_with:moment_ends_at'],
            'moment_ends_at' => ['nullable', 'date_format:H:i', 'required_with:moment_starts_at', 'after:moment_starts_at'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'moment_on.after_or_equal' => (string) __('O momento não pode ser anterior a hoje.'),
            'moment_on.required_with' => (string) __('Indique o dia do momento.'),
            'moment_starts_at.required_with' => (string) __('Indique a hora de início.'),
            'moment_ends_at.required_with' => (string) __('Indique a hora de fim.'),
            'moment_ends_at.after' => (string) __('A hora de fim tem de ser depois da de início.'),
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{on: string, starts_at: string|null, ends_at: string|null}|null
     */
    public static function from(array $validated): ?array
    {
        if (($validated['moment_on'] ?? null) === null) {
            return null;
        }

        return [
            'on' => (string) $validated['moment_on'],
            'starts_at' => ($validated['moment_starts_at'] ?? null) === null ? null : (string) $validated['moment_starts_at'],
            'ends_at' => ($validated['moment_ends_at'] ?? null) === null ? null : (string) $validated['moment_ends_at'],
        ];
    }
}
