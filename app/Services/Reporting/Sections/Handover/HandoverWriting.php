<?php

namespace App\Services\Reporting\Sections\Handover;

use App\Services\Reporting\Sections\Synthesis\SynthesisWriting;

/**
 * As peças de texto da síntese de passagem de testemunho (E15-6). Como nas sínteses de
 * avaliação: números em algarismos e datas «dd/mm/aaaa», para se conferirem contra a
 * tabela ao lado; texto registado citado entre «»; nenhum adjetivo de apreciação.
 *
 * O QUE NUNCA SE ESCREVE AQUI: uma conclusão sobre a turma ou sobre um aluno. A síntese
 * diz o que está registado e o que falta registar; quem recebe a turma tira as conclusões.
 */
final class HandoverWriting
{
    /** «2026-10-02» → «02/10/2026». */
    public static function date(?string $isoDate): string
    {
        return SynthesisWriting::date($isoDate);
    }

    /** «0 aulas», «1 aula», «3 aulas». */
    public static function count(int $number, string $singular, string $plural): string
    {
        return $number.' '.($number === 1 ? $singular : $plural);
    }

    public static function students(int $number): string
    {
        return self::count($number, 'aluno', 'alunos');
    }

    /** Texto registado, citado: «…». */
    public static function quote(string $text): string
    {
        return SynthesisWriting::quote($text);
    }

    /** Fecha a frase com ponto final, sem duplicar a pontuação de um texto citado. */
    public static function sentence(string $text): string
    {
        return SynthesisWriting::sentence($text);
    }

    public static function cell(?string $value): string
    {
        return SynthesisWriting::cell($value);
    }

    /**
     * Uma tabela no formato neutro dos renderizadores (SectionTables::composed).
     *
     * @param  list<string>  $headers
     * @param  array<int, array<int, string>>  $rows
     * @return array{caption: string|null, headers: list<string>, rows: list<list<string>>}
     */
    public static function table(?string $caption, array $headers, array $rows): array
    {
        return SynthesisWriting::table($caption, $headers, $rows);
    }

    /**
     * O corpo de uma secção: parágrafos não vazios, separados por uma linha em branco.
     *
     * @param  list<string|null>  $paragraphs
     */
    public static function body(array $paragraphs): string
    {
        return implode("\n\n", array_values(array_filter(
            array_map(fn (?string $paragraph): string => trim((string) $paragraph), $paragraphs),
            fn (string $paragraph): bool => $paragraph !== '',
        )));
    }

    /**
     * Só as tabelas que têm linhas.
     *
     * @param  list<array{caption: string|null, headers: list<string>, rows: list<list<string>>}>  $tables
     * @return array{tables: list<array{caption: string|null, headers: list<string>, rows: list<list<string>>}>}|array{}
     */
    public static function data(array $tables): array
    {
        $tables = array_values(array_filter($tables, fn (array $table): bool => $table['rows'] !== []));

        return $tables === [] ? [] : ['tables' => $tables];
    }
}
