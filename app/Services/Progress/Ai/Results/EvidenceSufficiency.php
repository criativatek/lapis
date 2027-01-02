<?php

namespace App\Services\Progress\Ai\Results;

/**
 * How far the evidence behind ONE domain or ONE learning can be leaned on.
 *
 * NO INVENTED THRESHOLD. The only line used is the one the teacher's own scale
 * draws (the positive level), and the only count is the one that separates a
 * description from a comparison: something seen on a single day.
 *
 *  - «limitada»:    everything was gathered on one day;
 *  - «a confirmar»: two or more days that do not agree (positive on one,
 *                   below on another), a day whose level cannot be told, or
 *                   questions still to be marked;
 *  - «consistente»: two or more days, all on the same side of the positive
 *                   level, with nothing left to mark.
 *
 * It says nothing about whether the learning was achieved: «consistente, abaixo
 * do nível positivo» is as consistent as the opposite.
 */
final class EvidenceSufficiency
{
    public const LIMITED = 'limited';

    public const TO_CONFIRM = 'to_confirm';

    public const CONSISTENT = 'consistent';

    public const LABELS = [
        self::LIMITED => 'Evidência limitada',
        self::TO_CONFIRM => 'A confirmar',
        self::CONSISTENT => 'Evidência consistente',
    ];

    /**
     * @param  list<array{date: string, negative: bool|null}>  $occasions  one per element with a marked question
     * @param  bool  $unmarked  some question is still to be marked or under review
     * @return array{level: string, label: string, reason: string, days: int}
     */
    public static function of(array $occasions, bool $unmarked): array
    {
        $days = count(array_unique(array_column($occasions, 'date')));
        $sides = array_column($occasions, 'negative');

        [$level, $reason] = match (true) {
            $days < 2 => [self::LIMITED, 'Recolhida num só dia.'],
            $unmarked => [self::TO_CONFIRM, 'Há questões por avaliar ou em revisão.'],
            in_array(null, $sides, true) => [self::TO_CONFIRM, 'Nem todos os resultados têm nível na escala.'],
            count(array_unique($sides)) > 1 => [self::TO_CONFIRM, 'Há resultados no nível positivo e abaixo dele.'],
            default => [self::CONSISTENT, $sides[0] === true
                ? 'Em dias diferentes, sempre abaixo do nível positivo.'
                : 'Em dias diferentes, sempre no nível positivo.'],
        };

        return ['level' => $level, 'label' => self::LABELS[$level], 'reason' => $reason, 'days' => $days];
    }
}
