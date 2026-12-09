<?php

namespace App\Services\Accompaniment;

use App\Models\GoalArea;
use App\Models\ReportLibraryEntry;
use Illuminate\Support\Str;

/**
 * Sugestões de texto para um objetivo individual, tiradas da BIBLIOTECA PEDAGÓGICA que já
 * existe (ReportLibraryEntry, §16) — não há segunda biblioteca.
 *
 * O QUE SE SUGERE: as entradas do tipo «objetivo» (`KIND_OBJECTIVE`) e o objetivo que cada
 * estratégia declara servir (`objective` das estratégias). O âmbito é o da biblioteca: as
 * entradas comuns do sistema e as da organização corrente (pessoais ou institucionais),
 * nunca as de outra organização — o âmbito global do modelo garante-o.
 *
 * ESCOLHER COPIA, NUNCA LIGA. O texto escolhido vai para a descrição do objetivo; reescrever
 * a biblioteca depois não muda nenhum objetivo (o mesmo princípio de ReportLibraryProvider).
 *
 * Uma consulta, filtrada em memória por área (pelas dificuldades a que as estratégias
 * respondem, ou pelas etiquetas de uma entrada de objetivo) e por texto.
 */
final class GoalSuggestions
{
    public const LIMIT = 30;

    /**
     * @return list<array{text: string, source: string}>
     */
    public function for(?GoalArea $area, string $query = ''): array
    {
        $entries = ReportLibraryEntry::query()
            ->where('active', true)
            ->where(fn ($inner) => $inner
                ->where('kind', ReportLibraryEntry::KIND_OBJECTIVE)
                ->orWhere(fn ($strategies) => $strategies
                    ->where('kind', ReportLibraryEntry::KIND_STRATEGY)
                    ->whereNotNull('objective')))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $codes = $area?->libraryDifficultyCodes() ?? [];
        $needle = $this->fold($query);
        $seen = [];
        $rows = [];

        foreach ($entries as $entry) {
            $isObjective = $entry->kind === ReportLibraryEntry::KIND_OBJECTIVE;
            $text = trim((string) ($isObjective ? $entry->label : $entry->objective));

            if ($text === '') {
                continue;
            }

            if ($area !== null && ! $this->servesArea($entry, $area, $codes, $isObjective)) {
                continue;
            }

            if ($needle !== '' && ! str_contains($this->fold($text), $needle)) {
                continue;
            }

            $key = $this->fold($text);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $rows[] = [
                'text' => $text,
                'source' => $entry->isSystem() ? (string) __('Biblioteca comum') : (string) __('Biblioteca da organização'),
                // As da própria organização e as entradas «objetivo» primeiro.
                'rank' => ($entry->isSystem() ? '1' : '0').($isObjective ? '0' : '1'),
            ];
        }

        usort($rows, fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);

        return array_map(
            fn (array $row): array => ['text' => $row['text'], 'source' => $row['source']],
            array_slice($rows, 0, self::LIMIT),
        );
    }

    /**
     * Uma área sem correspondência na biblioteca não esconde nada; uma entrada «objetivo»
     * sem etiqueta nem dificuldade serve todas as áreas.
     *
     * @param  list<string>  $codes
     */
    private function servesArea(ReportLibraryEntry $entry, GoalArea $area, array $codes, bool $isObjective): bool
    {
        if ($isObjective) {
            $tags = array_map('strval', $entry->tags ?? []);

            if ($tags === [] && $entry->related_code === null) {
                return true;
            }

            return in_array($area->value, $tags, true) || in_array((string) $entry->related_code, $codes, true);
        }

        return $codes === [] || in_array((string) $entry->related_code, $codes, true);
    }

    private function fold(string $text): string
    {
        return Str::lower(Str::ascii(trim($text)));
    }
}
