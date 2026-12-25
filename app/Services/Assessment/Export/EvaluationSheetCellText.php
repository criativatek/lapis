<?php

namespace App\Services\Assessment\Export;

use App\Services\Assessment\DecisionScaleReader;
use App\Services\Assessment\FullAbsence;
use App\Support\Assessment\PercentageDisplay;
use Illuminate\Support\Carbon;

/**
 * O TEXTO DE CADA CÉLULA DA PAUTA, escrito uma só vez.
 *
 * O CSV e o Excel dizem o mesmo sobre cada aluno — o que o Lapispro propôs, o
 * que o professor decidiu e de onde veio cada coisa —, e diziam-no cada um com
 * a sua cópia das mesmas regras. Duas cópias de uma regra que distingue uma
 * proposta de uma decisão (§3.3) acabam por divergir, e a divergência só se vê
 * quando alguém compara dois ficheiros. Aqui está a única leitura; quem escreve
 * o ficheiro decide só a FORMA (texto, negrito, número).
 *
 * LÊ-SE O MODELO DE LEITURA, NÃO SE CALCULA NADA. Nenhum método consulta a
 * escala de hoje nem a base de dados: recebem a linha tal como a pauta (ou a
 * fotografia guardada) a trouxe, e uma chave que falte numa fotografia antiga
 * quer dizer exatamente que ninguém se pronunciou.
 */
final class EvaluationSheetCellText
{
    /**
     * O ESTADO DE PARTICIPAÇÃO da linha, para a coluna própria: «Faltou» quando faltou a tudo,
     * «Faltou: Leitura» quando foi a todos os elementos só de alguns domínios, vazio no resto.
     * Lê só o que a pauta (ou a fotografia) traz; uma fotografia antiga não tem a chave.
     *
     * @param  array<string, mixed>  $student
     * @param  list<array<string, mixed>>  $domains
     */
    public static function participation(array $student, array $domains): string
    {
        if (($student['overall']['full_absence'] ?? null) !== null) {
            return FullAbsence::LABEL;
        }

        $absent = [];

        foreach ($student['domains'] ?? [] as $studentDomain) {
            if (($studentDomain['full_absence'] ?? null) === null) {
                continue;
            }

            foreach ($domains as $domain) {
                if ((int) $domain['domain_id'] === (int) $studentDomain['domain_id']) {
                    $absent[] = (string) $domain['name'];
                }
            }
        }

        return $absent === [] ? '' : FullAbsence::LABEL.': '.implode('; ', $absent);
    }

    /**
     * A percentagem do motor com uma casa decimal TRUNCADA (49,46 nunca se lê 49,5 ao lado
     * de uma menção cujo limiar é 49,5), VAZIA quando não há valor.
     *
     * Nunca «0»: sem elementos não é zero (§13.3), e uma célula vazia é a única
     * escrita que não convida uma folha de cálculo a somar a ausência. O
     * separador decimal é de quem escreve: ponto no CSV, vírgula no papel.
     */
    public static function percentage(mixed $value, string $decimalSeparator = '.'): string
    {
        $text = PercentageDisplay::truncate($value);

        return $text === null ? '' : str_replace('.', $decimalSeparator, $text);
    }

    /**
     * UMA DATA DO CABEÇALHO, como se lê em Portugal: «15/12/2026». O valor
     * guardado não muda; muda só a forma de o escrever no ficheiro. Um texto que
     * não se reconheça como data sai tal como veio, em vez de se inventar outro.
     */
    public static function date(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) === 1) {
            return "{$parts[3]}/{$parts[2]}/{$parts[1]}";
        }

        return $value;
    }

    /**
     * O MOMENTO EM QUE A PAUTA FOI GUARDADA, na hora de Portugal: «16/12/2026,
     * 10:30» — a mesma forma da impressão. Guarda-se em UTC; escreve-se na hora
     * em que o professor a guardou.
     */
    public static function dateTime(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        try {
            return Carbon::parse($value)->timezone((string) config('app.timezone'))->format('d/m/Y, H:i');
        } catch (\Throwable) {
            return $value;
        }
    }

    /**
     * O VALOR NA ESCALA com o separador decimal de quem escreve. Os dígitos são os
     * guardados; um valor que não é número sai tal como veio.
     */
    public static function scaleValue(mixed $value, string $decimalSeparator = '.'): string
    {
        $text = (string) ($value ?? '');

        return is_numeric($text) ? str_replace('.', $decimalSeparator, $text) : $text;
    }

    /**
     * O nível PROPOSTO de uma linha da pauta (um domínio ou o global): o código
     * da escala, ou a etiqueta quando não há código. Vazio sem linha.
     *
     * @param  array<string, mixed>|null  $row
     */
    public static function level(?array $row): string
    {
        if ($row === null) {
            return '';
        }

        return (string) ($row['scale_level_code'] ?? $row['scale_level_label'] ?? '');
    }

    /**
     * A decisão do professor sobre um domínio, vazia quando não existe.
     *
     * Uma fotografia guardada antes de esta decisão existir não traz estas
     * chaves, e a ausência delas é exatamente o que significa: ninguém se
     * pronunciou. O ficheiro histórico continua a dizer o que dizia.
     *
     * @param  array<string, mixed>|null  $row
     */
    public static function decidedLevel(?array $row): string
    {
        if ($row === null) {
            return '';
        }

        return (string) ($row['decided_scale_level_code'] ?? $row['decided_scale_level_label'] ?? '');
    }

    /**
     * A proposta do Lapispro para a classificação do período, na escala — nunca
     * a percentagem normalizada que a produziu, e nunca na coluna da decisão.
     *
     * @param  array<string, mixed>|null  $classification
     */
    public static function proposed(?array $classification): string
    {
        if ($classification === null) {
            return '';
        }

        $proposed = $classification['proposed_scale_level_code']
            ?? $classification['proposed_scale_level_label']
            ?? $classification['proposed_value'];

        return $proposed === null ? '' : (string) $proposed;
    }

    /**
     * A DECISÃO DO PROFESSOR sobre a classificação do período, e só ela, com a
     * origem dita por palavras.
     *
     * O valor fica vazio enquanto ninguém decidiu — e a origem diz isso, em vez
     * de deixar uma proposta a passar por nota (§3.3).
     *
     * @param  array<string, mixed>|null  $classification
     * @return array{string, string} o valor decidido e a sua origem
     */
    public static function decided(?array $classification): array
    {
        if ($classification === null) {
            return ['', 'Sem classificação registada'];
        }

        $final = $classification['final_scale_level_code']
            ?? $classification['final_scale_level_label']
            ?? $classification['final_value'];

        if ($final !== null) {
            // Um valor decidido numa escala de percentagem lê-se como percentagem:
            // 65 é 65%, nunca o nível 65.
            $isPercentage = ($classification['final_scale_level_code'] ?? $classification['final_scale_level_label'] ?? null) === null
                && ($classification['final_value_is_percentage'] ?? false) === true;

            return [$isPercentage ? DecisionScaleReader::percentText((string) $final) : (string) $final, 'Decisão do professor'];
        }

        $proposed = $classification['proposed_scale_level_code']
            ?? $classification['proposed_scale_level_label']
            ?? $classification['proposed_value'];

        return ['', $proposed === null
            ? 'Sem classificação registada'
            : 'Proposta do Lapispro (não decidida)'];
    }
}
