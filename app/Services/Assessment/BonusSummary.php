<?php

namespace App\Services\Assessment;

use App\Domain\Assessment\Bc;

/**
 * O bónus de UM aluno num elemento, como o motor v1.2 o explicou, para as superfícies que o
 * mostram (a grelha de correção). Só lê a explicação; nada se recalcula aqui.
 *
 * - `awarded` / `applied`: o conjunto atribuído e o aplicado (BONUS-2, sem repartir por item:
 *   não há ordem que o justifique).
 * - `items`: o que cada questão de bónus atribuiu, somadas as frações dos domínios de uma
 *   questão repartida, pela ordem em que o motor as recebeu.
 * - `adjustment`: o que a regra tirou à soma simples das células (≤ 0, ou > 0 quando o piso
 *   absorveu um desconto). Pontos lançados + `adjustment` = os pontos que contam.
 * - `states`: as razões por que um bónus não se aplicou por inteiro (`pending_mandatory`,
 *   `absent`, `no_normal_points`), sem repetições.
 * - `floored_at_zero`: um desconto não levou um domínio abaixo de 0 (DEC-D, B1).
 * - `without_domain`: questões de bónus ou desconto que não chegam a nenhum domínio do perfil e
 *   por isso não têm efeito; o que lançaram sai também do `adjustment`.
 *
 * null quando o aluno não tem bónus nem desconto neste elemento.
 */
final class BonusSummary
{
    /**
     * @param  array<string, mixed>  $explanation  CalculationOutcome::$explanation
     * @return array{awarded: string, applied: string, adjustment: string, deductions: string, items: list<array{item: string, awarded: string}>, states: list<string>, floored_at_zero: bool, without_domain: list<string>}|null
     */
    public static function fromExplanation(array $explanation): ?array
    {
        $awarded = '0';
        $applied = '0';
        $adjustment = '0';
        $deductions = '0';
        $items = [];
        $states = [];
        $floored = false;
        $found = false;

        foreach ($explanation['domains'] ?? [] as $domain) {
            foreach ($domain['bonus'] ?? [] as $entry) {
                $found = true;
                $awarded = Bc::add($awarded, Bc::of((string) $entry['awarded']));
                $applied = Bc::add($applied, Bc::of((string) $entry['applied']));
                $adjustment = Bc::add($adjustment, Bc::of((string) ($entry['adjustment'] ?? '0')));
                $deductions = Bc::add($deductions, Bc::of((string) ($entry['deductions'] ?? '0')));
                $floored = $floored || (bool) ($entry['floored_at_zero'] ?? false);

                $status = (string) ($entry['status'] ?? 'none');
                if (! in_array($status, ['applied', 'none'], true) && ! in_array($status, $states, true)) {
                    $states[] = $status;
                }

                foreach ($entry['items'] ?? [] as $item) {
                    $code = (string) $item['item'];
                    $items[$code] = Bc::add($items[$code] ?? '0', Bc::of((string) $item['awarded']));
                }
            }
        }

        // O que não chegou a nenhum domínio do perfil (sem domínio, ou num domínio que o perfil
        // já não pesa) não conta no motor, mas está nas células: sai também dos pontos que contam.
        $withoutDomain = [];
        foreach ($explanation['bonus_without_domain'] ?? [] as $entry) {
            $withoutDomain[] = (string) $entry['item'];
            $adjustment = Bc::sub($adjustment, Bc::of((string) ($entry['unrouted'] ?? '0')));
        }
        $withoutDomain = array_values(array_unique($withoutDomain));

        if (! $found && $withoutDomain === []) {
            return null;
        }

        return [
            'awarded' => Bc::truncate($awarded, 4),
            'applied' => Bc::truncate($applied, 4),
            // 6 casas, como o `normalized` do motor: a grelha soma-o às células e decide a menção.
            'adjustment' => Bc::truncate($adjustment, 6),
            'deductions' => Bc::truncate($deductions, 4),
            'items' => array_map(
                fn (int|string $code, string $value): array => ['item' => (string) $code, 'awarded' => Bc::truncate($value, 4)],
                array_keys($items),
                array_values($items),
            ),
            'states' => $states,
            'floored_at_zero' => $floored,
            'without_domain' => $withoutDomain,
        ];
    }
}
