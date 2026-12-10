<?php

namespace App\Services\Reporting\Sections\Synthesis;

use App\Services\Reporting\Narrative\Phrase;

/**
 * As peças de texto das sínteses de avaliação (E13, contributo 1, decisão 1). Números em
 * algarismos e datas «dd/mm/aaaa»: uma síntese conta e data o que foi registado, e um
 * algarismo confere-se contra a tabela ao lado sem tradução.
 *
 * O QUE NUNCA SE ESCREVE AQUI: adjetivos de apreciação, «progresso», «melhoria»,
 * «eficaz», «sucesso» — nada que os registos não digam. A palavra de apreciação, quando
 * existe, é a que o profissional registou (o rótulo guardado), citada tal como está.
 * SynthesisCompositionTest afirma-o com uma lista de palavras proibidas.
 */
final class SynthesisWriting
{
    /** «2026-10-02» → «02/10/2026». */
    public static function date(?string $isoDate): string
    {
        if ($isoDate === null || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $isoDate, $parts)) {
            return '—';
        }

        return $parts[3].'/'.$parts[2].'/'.$parts[1];
    }

    /** «nenhuma sessão», «1 sessão», «3 sessões» (feminino por omissão). */
    public static function count(int $number, string $singular, string $plural, bool $feminine = true): string
    {
        return match (true) {
            $number === 0 => ($feminine ? 'nenhuma ' : 'nenhum ').$singular,
            $number === 1 => '1 '.$singular,
            default => $number.' '.$plural,
        };
    }

    public static function sessions(int $number): string
    {
        return self::count($number, 'sessão', 'sessões');
    }

    /** Texto registado, citado: «…». */
    public static function quote(string $text): string
    {
        return '«'.trim($text).'»';
    }

    /**
     * Fecha uma frase com ponto final, SEM DUPLICAR A PONTUAÇÃO de um texto citado que já a
     * traz: «fundamento: «Aplicada.»» fica assim, e não «fundamento: «Aplicada.».». Conta o
     * que está antes das aspas de fecho: «.», «!», «?» ou «…».
     */
    public static function sentence(string $text): string
    {
        $text = rtrim($text);
        $bare = (string) preg_replace('/[»"”’\']+$/u', '', $text);

        return preg_match('/[.!?…]$/u', $bare) === 1 ? $text : $text.'.';
    }

    /**
     * @param  list<string>  $items
     */
    public static function items(array $items): string
    {
        return Phrase::items(array_values(array_filter($items, fn (string $item): bool => trim($item) !== '')));
    }

    /**
     * Uma tabela no formato neutro dos renderizadores (SectionTables).
     *
     * @param  list<string>  $headers
     * @param  array<int, array<int, string>>  $rows
     * @return array{caption: string|null, headers: list<string>, rows: list<list<string>>}
     */
    public static function table(?string $caption, array $headers, array $rows): array
    {
        return ['caption' => $caption, 'headers' => $headers, 'rows' => array_values(array_map(fn (array $row): array => array_values($row), $rows))];
    }

    /**
     * @param  array<int, string>  $items
     * @return list<string>
     */
    public static function lines(array $items): array
    {
        return array_values($items);
    }

    public static function cell(?string $value): string
    {
        return $value === null || trim($value) === '' ? '—' : trim($value);
    }
}
