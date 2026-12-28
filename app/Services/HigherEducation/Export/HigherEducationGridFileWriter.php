<?php

namespace App\Services\HigherEducation\Export;

use App\Models\HigherEducationGridCell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * A grelha de correção em Excel ou CSV, a partir de `GridSheet`. Números como números, estados como
 * texto («B» em branco, «N/A» não aplicável, vazio por corrigir). O texto escrito pelo docente nunca
 * é lido como fórmula.
 */
class HigherEducationGridFileWriter
{
    /** @param  array<string, mixed>  $sheet */
    public function xlsx(array $sheet): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getProperties()->setTitle('Grelha de correção — Ensino Superior')->setCreator('Lapispro');
        $page = $spreadsheet->getActiveSheet();
        $page->setTitle('Grelha');

        $row = 0;
        $columns = 1;
        $header = 1;
        foreach ($this->rows($sheet) as $line) {
            $row++;
            if (($line[0] ?? null) === 'Número') {
                $header = $row;
            }
            foreach ($line as $column => $value) {
                $cell = Coordinate::stringFromColumnIndex($column + 1).$row;
                if ($value === null || $value === '') {
                    continue;
                }
                // Formato «Geral»: mostra 10 e 7,5 sem vírgulas soltas.
                if (is_array($value)) {
                    $page->setCellValueExplicit($cell, (float) $value['number'], DataType::TYPE_NUMERIC);

                    continue;
                }
                $page->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
            }
            $columns = max($columns, count($line));
        }

        // Um só intervalo, não célula a célula, e só da tabela para baixo: o título e o aviso não quebram.
        $page->getStyle("A{$header}:".Coordinate::stringFromColumnIndex($columns).max($row, 1))->getAlignment()->setVertical(Alignment::VERTICAL_TOP)->setWrapText(true);

        $page->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $page->getColumnDimension('A')->setWidth(14);
        $page->getColumnDimension('B')->setWidth(32);

        $path = tempnam(sys_get_temp_dir(), 'lapis-grid-');
        if ($path === false) {
            throw new RuntimeException('Não foi possível criar o ficheiro temporário.');
        }

        try {
            (new Xlsx($spreadsheet))->save($path);

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
            $spreadsheet->disconnectWorksheets();
        }
    }

    /**
     * Separado por «;» e com vírgula decimal, com BOM, para abrir diretamente no Excel em português.
     *
     * @param  array<string, mixed>  $sheet
     */
    public function csv(array $sheet): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new RuntimeException('Não foi possível gerar o ficheiro CSV.');
        }

        foreach ($this->rows($sheet) as $line) {
            fputcsv($handle, array_map(function (mixed $value): string {
                if (is_array($value)) {
                    return str_replace('.', ',', $this->trimmed($value['number']));
                }
                $text = (string) $value;

                // O Excel lê como fórmula o que começa por estes sinais: um apóstrofo mantém-no texto.
                return $text !== '' && str_contains("=+-@\t\r", $text[0]) ? "'".$text : $text;
            }, $line), ';', '"', '');
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return "\xEF\xBB\xBF".$csv;
    }

    private function trimmed(string $number): string
    {
        return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
    }

    /**
     * As linhas do documento: texto como string, números como `['number' => '12.50']`.
     *
     * @param  array<string, mixed>  $sheet
     * @return list<list<string|array{number: string}|null>>
     */
    private function rows(array $sheet): array
    {
        $number = fn (?string $value): ?array => $value === null ? null : ['number' => $value];
        /** @var list<array<string, mixed>> $items */
        $items = $sheet['items'];
        /** @var list<array<string, mixed>> $groups */
        $groups = $sheet['groups'];
        /** @var list<array<string, mixed>> $students */
        $students = $sheet['students'];
        $withComments = array_filter($students, fn (array $student): bool => $student['comment'] !== null) !== [];

        $rows = [
            ['Grelha de correção — '.$sheet['title']],
            ['Unidade curricular', $sheet['unit']],
            ['Turma', $sheet['class_label']],
            ['Ano letivo', $sheet['year_label']],
            ['Data da prova', $sheet['applied_on']],
            ['Cotação total', $number($sheet['total'])],
            ['Classificação em', $number($sheet['scale'])],
            [HigherEducationXlsxWriter::DISCLAIMER],
            [],
        ];

        $header = ['Número', 'Nome'];
        $maxima = [null, 'Cotação'];
        foreach ($items as $item) {
            $header[] = $item['group'] === null ? $item['label'] : $item['group'].' · '.$item['label'];
            $maxima[] = $number($item['max_points']);
        }
        foreach ($groups as $group) {
            array_push($header, 'Subtotal '.$group['label'], 'Aplicável '.$group['label']);
            array_push($maxima, $number($group['max_points']), null);
        }
        array_push($header, 'Total obtido', 'Cotação aplicável', 'Classificação pela grelha', 'Estado da correção', 'Na pauta', 'Estado na pauta');
        array_push($maxima, $number($sheet['total']), null, $number($sheet['scale']), null, $number($sheet['scale']), null);
        if ($withComments) {
            $header[] = 'Comentário';
        }
        $rows[] = $header;
        $rows[] = $maxima;

        foreach ($students as $student) {
            $line = [$student['number'], $student['name']];
            foreach ($student['cells'] as $cell) {
                $line[] = match ($cell['state']) {
                    HigherEducationGridCell::STATE_SCORED => $number($cell['points']),
                    HigherEducationGridCell::STATE_BLANK => 'B',
                    HigherEducationGridCell::STATE_NOT_APPLICABLE => 'N/A',
                    default => null,
                };
            }
            foreach ($student['subtotals'] as $subtotal) {
                array_push($line, $number($subtotal['obtained'] ?? null), $number($subtotal['applicable'] ?? null));
            }
            array_push($line, $number($student['obtained']), $number($student['applicable']), $number($student['value']), $student['status'], $number($student['record_value']), $student['record_status']);
            if ($withComments) {
                $line[] = $student['comment'];
            }
            $rows[] = $line;
        }

        $criteria = array_filter($items, fn (array $item): bool => $item['criterion'] !== null);
        if ($criteria !== []) {
            $rows[] = [];
            $rows[] = ['Critérios de correção'];
            foreach ($criteria as $item) {
                $rows[] = [$item['group'] === null ? $item['label'] : $item['group'].' · '.$item['label'], $item['criterion']];
            }
        }

        return $rows;
    }
}
