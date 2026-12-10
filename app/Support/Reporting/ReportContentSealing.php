<?php

namespace App\Support\Reporting;

use App\Models\ReportType;
use Illuminate\Support\Facades\DB;

/**
 * A conversão EM BLOCO do conteúdo dos relatórios entre as duas formas (§10.20): cifrar
 * as linhas antigas, ainda em claro (`lapis:reports-seal`), ou devolvê-las a claro antes de
 * voltar a uma versão que não lê a forma cifrada (`lapis:reports-unseal`).
 *
 * PELA TABELA, SEM O MODELO, como as reparações de dados: corre em todas as organizações
 * de uma vez (o âmbito da organização recusaria, e bem), e um relatório finalizado recusa
 * qualquer escrita pelo modelo (é o que o protege). Só mudam as colunas do conteúdo —
 * nunca o hash, o estado, as datas nem `updated_at`: o hash é sobre o documento em claro,
 * e a forma guardada não o muda.
 *
 * IDEMPOTENTE: o que já está na forma pedida conta-se e não se toca. Uma cifra que não
 * abre com a chave desta instalação nunca se reescreve (conta-se como «ilegível»). Por
 * blocos de `chunk` linhas, cada bloco numa transação.
 *
 * SÓ CONTAGENS: nunca um título, um texto ou o nome de um aluno.
 */
final class ReportContentSealing
{
    public const REPORT_COLUMNS = ['document' => 'json', 'teacher_input' => 'json'];

    public const SECTION_COLUMNS = ['body' => 'text', 'generated_body' => 'text', 'data' => 'json'];

    /**
     * @return array{reports: array{rows: int, changed_rows: int, changed_values: int, already: int, unreadable: int, skipped_syntheses: int}, report_sections: array{rows: int, changed_rows: int, changed_values: int, already: int, unreadable: int, skipped_syntheses: int}}
     */
    public function seal(bool $dryRun = false, int $chunk = 200): array
    {
        return [
            'reports' => $this->run('reports', self::REPORT_COLUMNS, 'seal', $dryRun, $chunk, false),
            'report_sections' => $this->run('report_sections', self::SECTION_COLUMNS, 'seal', $dryRun, $chunk, false),
        ];
    }

    /**
     * As sínteses de avaliação ficam cifradas, a não ser que se peça o contrário: guardam-se
     * cifradas desde que existem, e todas as versões que as conhecem leem essa forma.
     *
     * @return array{reports: array{rows: int, changed_rows: int, changed_values: int, already: int, unreadable: int, skipped_syntheses: int}, report_sections: array{rows: int, changed_rows: int, changed_values: int, already: int, unreadable: int, skipped_syntheses: int}}
     */
    public function unseal(bool $dryRun = false, int $chunk = 200, bool $includeSyntheses = false): array
    {
        return [
            'reports' => $this->run('reports', self::REPORT_COLUMNS, 'unseal', $dryRun, $chunk, ! $includeSyntheses),
            'report_sections' => $this->run('report_sections', self::SECTION_COLUMNS, 'unseal', $dryRun, $chunk, ! $includeSyntheses),
        ];
    }

    /**
     * @param  'reports'|'report_sections'  $table
     * @param  array<string, 'json'|'text'>  $columns
     * @param  'seal'|'unseal'  $direction
     * @return array{rows: int, changed_rows: int, changed_values: int, already: int, unreadable: int, skipped_syntheses: int}
     */
    private function run(string $table, array $columns, string $direction, bool $dryRun, int $chunk, bool $skipSyntheses): array
    {
        $counts = ['rows' => 0, 'changed_rows' => 0, 'changed_values' => 0, 'already' => 0, 'unreadable' => 0, 'skipped_syntheses' => 0];
        $synthesisIds = $skipSyntheses ? $this->synthesisIds() : [];

        DB::table($table)
            ->select(['id', ...array_keys($columns), ...($table === 'reports' ? ['type'] : ['report_id'])])
            ->orderBy('id')
            ->chunkById(max(1, $chunk), function ($rows) use ($table, $columns, $direction, $dryRun, $synthesisIds, &$counts): void {
                $updates = [];

                foreach ($rows as $row) {
                    $reportId = (int) ($table === 'reports' ? $row->id : $row->report_id);

                    if (isset($synthesisIds[$reportId])) {
                        $counts['skipped_syntheses']++;

                        continue;
                    }

                    $counts['rows']++;
                    $changes = [];

                    foreach ($columns as $column => $mode) {
                        $raw = $row->{$column};

                        if ($raw === null || $raw === '') {
                            continue;
                        }

                        $outcome = $this->convert((string) $raw, $mode, $direction);

                        match ($outcome['state']) {
                            'already' => $counts['already']++,
                            'unreadable' => $counts['unreadable']++,
                            'changed' => $changes[$column] = $outcome['value'],
                            default => null,
                        };
                    }

                    if ($changes !== []) {
                        $counts['changed_rows']++;
                        $counts['changed_values'] += count($changes);
                        $updates[(int) $row->id] = $changes;
                    }
                }

                if ($dryRun || $updates === []) {
                    return;
                }

                DB::transaction(function () use ($table, $updates): void {
                    foreach ($updates as $id => $changes) {
                        DB::table($table)->where('id', $id)->update($changes);
                    }
                });
            });

        return $counts;
    }

    /**
     * @param  'json'|'text'  $mode
     * @param  'seal'|'unseal'  $direction
     * @return array{state: 'already'|'unreadable'|'changed'|'ignored', value: string|null}
     */
    private function convert(string $raw, string $mode, string $direction): array
    {
        $sealed = $mode === 'json' ? SealedReportContent::isSealedJson($raw) : SealedReportContent::isSealedText($raw);

        if ($direction === 'seal') {
            if ($sealed) {
                return ['state' => 'already', 'value' => null];
            }

            if ($mode === 'text') {
                return ['state' => 'changed', 'value' => SealedReportContent::sealText($raw)];
            }

            // Só um JSON em claro que é um objeto ou uma lista (a forma do cast); um `null`
            // JSON, ou outra coisa, fica como está.
            return is_array(json_decode($raw, true))
                ? ['state' => 'changed', 'value' => SealedReportContent::sealJsonText($raw)]
                : ['state' => 'ignored', 'value' => null];
        }

        if (! $sealed) {
            return ['state' => 'already', 'value' => null];
        }

        $opened = $mode === 'json'
            ? SealedReportContent::openJsonText($raw)
            : (SealedReportContent::openText($raw) === $raw ? null : SealedReportContent::openText($raw));

        return $opened === null
            ? ['state' => 'unreadable', 'value' => null]
            : ['state' => 'changed', 'value' => $opened];
    }

    /** @return array<int, true> */
    private function synthesisIds(): array
    {
        $ids = [];

        foreach (DB::table('reports')->where('type', ReportType::AccompanimentSynthesis->value)->pluck('id') as $id) {
            $ids[(int) $id] = true;
        }

        return $ids;
    }
}
