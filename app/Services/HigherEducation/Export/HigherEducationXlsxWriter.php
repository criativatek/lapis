<?php

namespace App\Services\HigherEducation\Export;

use DateTimeInterface;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * A pauta do Ensino Superior em Excel — documento de trabalho do docente, uma folha por unidade curricular.
 *
 * NÃO CALCULA NADA. Recebe as props que a página da unidade já mostra (`HigherEducationUnitView::propsFor`,
 * que lê o motor `HigherEducationResults` e decide a conclusão): o ficheiro e o ecrã dizem sempre o mesmo.
 *
 * NÚMEROS COMO NÚMEROS, ESTADOS COMO TEXTO. Cada valor decimal vai como número real, com o número de casas
 * com que o servidor o guardou (2 ou 3). Vazio não é zero: sem valor a célula fica vazia e uma coluna de
 * estado diz porquê («por lançar», «falta», «não se aplica»…). Um resultado que ainda pode mudar por uma
 * decisão pendente NUNCA aparece na coluna «Resultado»: vai para «Resultado provisório», e a conclusão
 * diz «Provisório — falta decidir…».
 */
class HigherEducationXlsxWriter
{
    public const TITLE = 'Pauta de avaliação — Ensino Superior';

    /** O aviso uniforme da pauta e do Excel (decisão de 23/12): texto exato, igual em todas as superfícies. */
    public const DISCLAIMER = 'Documento de apoio à avaliação. Não substitui a pauta oficial da instituição.';

    private const HEADER_FILL = 'E5E7EB';

    private const BORDER = 'D1D5DB';

    private const STRIPE = 'F7F8FA';

    private const SEASONS = ['normal' => 'Época normal', 'appeal' => 'Recurso', 'special' => 'Especial'];

    private const SCORE_STATUSES = ['recorded' => 'Registada', 'absent' => 'Falta', 'alternative' => 'Realização alternativa autorizada'];

    private const CONCLUSIONS = [
        'concluded' => 'Concluído',
        'provisional' => 'Provisório',
        'insufficient' => 'Informação insuficiente',
        'exam_pending' => 'Segue para exame',
        'not_approved' => 'Não aprovado',
    ];

    /**
     * @param  list<array<string, mixed>>  $units  as props de cada unidade (`propsFor`), pela ordem das folhas
     */
    public function write(array $units, DateTimeInterface $generatedAt): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getProperties()->setTitle(self::TITLE)->setSubject('Pauta do Ensino Superior')->setCreator('Lapispro');
        $spreadsheet->removeSheetByIndex(0);

        $titles = [];
        $this->appendUnits($spreadsheet, $units, $generatedAt, $titles);

        if ($units === []) {
            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle('Sem unidades');
            $sheet->setCellValueExplicit('A1', self::TITLE, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('A2', self::DISCLAIMER, DataType::TYPE_STRING);
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $this->render($spreadsheet);
    }

    /**
     * Acrescenta a um livro já aberto uma folha por unidade — a mesma folha do `write()`, célula
     * a célula. É o que a exportação pessoal («Exportar os meus dados») usa para levar a pauta
     * do Ensino Superior no seu `Exportacao-Lapispro.xlsx`, sem um segundo gerador que pudesse
     * divergir deste.
     *
     * @param  list<array<string, mixed>>  $units  as props de cada unidade (`propsFor`), pela ordem das folhas
     * @param  array<string, true>  $taken  os títulos já usados no livro, em minúsculas; atualizado
     * @param  string  $prefix  antes do título de cada folha (por exemplo «ES »), para a distinguir das do livro
     */
    public function appendUnits(Spreadsheet $spreadsheet, array $units, DateTimeInterface $generatedAt, array &$taken, string $prefix = ''): void
    {
        foreach ($units as $unit) {
            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle($this->sheetTitle($unit, $taken, $prefix));
            $this->writeUnit($sheet, $unit, $generatedAt);
        }
    }

    public function contentType(): string
    {
        return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    }

    /**
     * @param  array<string, mixed>  $unit
     */
    private function writeUnit(Worksheet $sheet, array $unit, DateTimeInterface $generatedAt): void
    {
        /** @var array<string, mixed> $identity */
        $identity = $unit['unit'];
        /** @var array<string, mixed>|null $regime */
        $regime = $unit['regime'];
        $components = $this->plain($regime['components'] ?? []);
        /** @var list<array<string, mixed>> $results */
        $results = $unit['results'];
        $resultsByEnrollment = [];

        foreach ($results as $result) {
            $resultsByEnrollment[(string) $result['enrollment']] = $result;
        }

        $this->text($sheet, 1, 1, self::TITLE);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $this->text($sheet, 1, 2, self::DISCLAIMER);
        $sheet->getStyle('A2')->getFont()->setItalic(true);

        $this->text($sheet, 1, 4, 'Unidade curricular');
        $this->text($sheet, 2, 4, trim($identity['name'].($identity['code'] ? " ({$identity['code']})" : '')));
        $this->text($sheet, 1, 5, 'Turma');
        $this->text($sheet, 2, 5, (string) $identity['label']);
        $this->text($sheet, 1, 6, 'Ano letivo');
        $this->text($sheet, 2, 6, (string) $identity['year_label']);
        $this->text($sheet, 1, 7, 'Instituição');
        $this->text($sheet, 2, 7, (string) ($identity['institution_name'] ?? ''));
        $sheet->getStyle('A4:A7')->getFont()->setBold(true);

        $headerRow = 9;
        $columns = $this->header($sheet, $headerRow, $components);

        $row = $headerRow + 1;
        $stripe = false;

        $students = $this->plain($unit['students']);

        foreach ($students as $student) {
            $enrollment = (string) $student['enrollment'];
            /** @var array<string, array<string, mixed>> $scores */
            $scores = (array) ($unit['scores']->{$enrollment} ?? []);
            $this->writeStudent($sheet, $row, $student, $components, $scores, $resultsByEnrollment[$enrollment] ?? null);

            if ($stripe) {
                $sheet->getStyle([1, $row, $columns, $row])->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::STRIPE);
            }

            $stripe = ! $stripe;
            $row++;
        }

        $sheet->getStyle([1, $headerRow, $columns, max($row - 1, $headerRow)])->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB(self::BORDER);

        if ($row > $headerRow + 1) {
            $sheet->setAutoFilter([1, $headerRow, $columns, $row - 1]);
        }

        $sheet->freezePane([3, $headerRow + 1]);
        $sheet->getColumnDimensionByColumn(2)->setWidth(32);
        $sheet->getColumnDimensionByColumn(1)->setWidth(8);

        for ($column = 3; $column <= $columns; $column++) {
            $sheet->getColumnDimensionByColumn($column)->setWidth(16);
        }

        $this->footer($sheet, $row + 1, $regime, $components, $generatedAt);
    }

    /**
     * As props trazem coleções onde o ecrã trazia listas: aqui lêem-se como listas.
     *
     * @return list<array<string, mixed>>
     */
    private function plain(mixed $rows): array
    {
        /** @var list<array<string, mixed>> $list */
        $list = $rows instanceof Collection ? array_values($rows->all()) : array_values((array) $rows);

        return $list;
    }

    /**
     * @param  list<array<string, mixed>>  $components
     * @return int o número de colunas
     */
    private function header(Worksheet $sheet, int $row, array $components): int
    {
        $labels = ['N.º', 'Nome'];

        foreach ($components as $component) {
            $labels[] = (string) $component['label'];
        }

        array_push(
            $labels,
            'Estado das provas', 'M (média)', 'Acréscimo atribuído', 'Estado do acréscimo', 'Acréscimo aplicado', 'R (média com acréscimo)',
            'Avaliação contínua', 'Estado da avaliação contínua', 'Exame (tentativas)', 'Estado do exame',
            'Resultado', 'Resultado provisório', 'Conclusão',
        );

        foreach ($labels as $index => $label) {
            $this->text($sheet, $index + 1, $row, $label);
        }

        $range = [1, $row, count($labels), $row];
        $sheet->getStyle($range)->getFont()->setBold(true);
        $sheet->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::HEADER_FILL);
        $sheet->getStyle($range)->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);

        return count($labels);
    }

    /**
     * @param  array<string, mixed>  $student
     * @param  list<array<string, mixed>>  $components
     * @param  array<string, mixed>  $scores
     * @param  array<string, mixed>|null  $result
     */
    private function writeStudent(Worksheet $sheet, int $row, array $student, array $components, array $scores, ?array $result): void
    {
        $number = $student['number'] ?? null;

        if (is_string($number) && ctype_digit($number) && ! str_starts_with($number, '0')) {
            $sheet->setCellValue([1, $row], (int) $number);
        } elseif ($number !== null && $number !== '') {
            $this->text($sheet, 1, $row, (string) $number);
        }

        $this->text($sheet, 2, $row, (string) $student['name']);

        $column = 3;
        $notRecorded = [];

        foreach ($components as $component) {
            $recorded = (array) ($scores[(string) $component['ulid']] ?? []);
            /** @var array<string, mixed> $score */
            $score = $recorded;

            if ($score === []) {
                $notRecorded[] = "{$component['label']}: por lançar";
            } else {
                $this->decimal($sheet, $column, $row, $score['score'] ?? null);

                if (($score['status'] ?? null) !== 'recorded') {
                    $notRecorded[] = "{$component['label']}: ".mb_strtolower(self::SCORE_STATUSES[(string) $score['status']] ?? (string) $score['status']);
                }
            }

            $column++;
        }

        $this->text($sheet, $column++, $row, implode('; ', $notRecorded));

        if ($result === null) {
            return;
        }

        $this->decimal($sheet, $column++, $row, $result['average']);

        $assigned = in_array($result['improvement_state'], ['assigned', 'zero'], true) ? $result['improvement'] : null;
        $this->decimal($sheet, $column++, $row, $assigned);
        $this->text($sheet, $column++, $row, $this->improvementState($result));
        $this->decimal($sheet, $column++, $row, $result['improvement_applied']);
        $this->decimal($sheet, $column++, $row, $result['adjusted']);

        if ($result['periodic_final'] !== null) {
            $sheet->setCellValue([$column, $row], (int) $result['periodic_final']);
            $sheet->getStyle([$column, $row])->getNumberFormat()->setFormatCode('0');
        }

        $this->text($sheet, $column + 1, $row, $this->periodicState($result));
        $column += 2;

        $this->text($sheet, $column++, $row, $this->attempts($result));
        $this->text($sheet, $column++, $row, $this->examState($result));

        $conclusion = (string) $result['conclusion'];
        $final = $result['simulated_final'];

        if ($final !== null) {
            // Só o que está concluído é «Resultado»; o que ainda depende de uma decisão vai para a coluna provisória.
            $target = $conclusion === 'concluded' ? $column : $column + 1;

            if ($conclusion === 'concluded' || $conclusion === 'provisional') {
                $sheet->setCellValue([$target, $row], (int) $final);
                $sheet->getStyle([$target, $row])->getNumberFormat()->setFormatCode('0');
            }
        } elseif ($conclusion === 'provisional' && $result['periodic_final'] !== null) {
            $sheet->setCellValue([$column + 1, $row], (int) $result['periodic_final']);
            $sheet->getStyle([$column + 1, $row])->getNumberFormat()->setFormatCode('0');
        }

        $this->text($sheet, $column + 2, $row, $this->conclusion($result));
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function conclusion(array $result): string
    {
        $label = self::CONCLUSIONS[(string) $result['conclusion']] ?? (string) $result['conclusion'];

        return match ($result['conclusion']) {
            'provisional' => $label.' — '.($result['exam_state'] === 'teacher_decision' ? 'falta decidir a tentativa de exame que conta' : 'falta decidir a melhoria'),
            'insufficient' => $label.' — há provas por lançar',
            default => $label,
        };
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function improvementState(array $result): string
    {
        return match ($result['improvement_state']) {
            'not_offered' => 'O regime não tem acréscimo',
            'awaiting_scores' => 'Por lançar (faltam provas)',
            'pending' => 'Por decidir',
            'zero' => 'Sem acréscimo',
            'assigned' => 'Atribuído',
            'not_applicable' => 'Não se aplica',
            default => (string) $result['improvement_state'],
        };
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function periodicState(array $result): string
    {
        return match ($result['periodic_state']) {
            'approved' => $result['improvement_state'] === 'pending' ? 'Aprovado · melhoria por decidir' : 'Aprovado',
            'open' => 'Provas por lançar',
            'open_below_global' => 'Abaixo do limiar · melhoria por decidir',
            'exam_required' => in_array('global_minimum', (array) $result['reasons'], true) ? 'Não aprovado na avaliação contínua — segue para exame' : 'Segue para exame',
            default => (string) $result['periodic_state'],
        };
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function examState(array $result): string
    {
        return match ($result['exam_state']) {
            'not_needed' => 'Não é necessário',
            'not_applicable_yet' => 'Não se aplica ainda',
            'pending' => 'Por realizar',
            'approved' => 'Aprovado em exame',
            'not_approved' => 'Não aprovado em exame',
            'teacher_decision' => 'Tentativa a decidir pelo docente',
            default => (string) $result['exam_state'],
        };
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function attempts(array $result): string
    {
        $parts = [];

        foreach ((array) $result['exam_attempts'] as $attempt) {
            $season = self::SEASONS[(string) $attempt['season']] ?? (string) $attempt['season'];
            $value = $attempt['status'] === 'absent' ? 'faltou' : ($attempt['score'] === null ? 'sem nota' : str_replace('.', ',', (string) $attempt['score']));
            $mark = ($result['considered_attempt'] ?? null) === $attempt['ulid'] ? ' (a que conta)' : '';
            $parts[] = "{$season}: {$value}{$mark}";
        }

        return implode('; ', $parts);
    }

    /**
     * @param  array<string, mixed>|null  $regime
     * @param  list<array<string, mixed>>  $components
     */
    private function footer(Worksheet $sheet, int $row, ?array $regime, array $components, DateTimeInterface $generatedAt): void
    {
        $this->text($sheet, 1, $row, 'Regras do regime de avaliação');
        $sheet->getStyle([1, $row])->getFont()->setBold(true);
        $row++;

        if ($regime === null) {
            $this->text($sheet, 1, $row++, 'Esta unidade ainda não tem regime de avaliação configurado.');
        } else {
            $rule = fn (string $value): string => str_replace('.', ',', $value);
            $lines = [
                'Limiar global de aprovação: '.$rule((string) $regime['global_minimum']),
                'Acréscimo de melhoria máximo: '.$rule((string) $regime['improvement_max']),
                'Exame — mínimo: '.$rule((string) $regime['exam_minimum']).' em '.$rule((string) $regime['exam_max_score']),
                'Máximo da carteira: '.$rule((string) $regime['portfolio_cap']),
            ];

            foreach ($components as $component) {
                $lines[] = "Prova {$component['label']}: peso ".$rule((string) $component['weight']).' %, cotação '.$rule((string) $component['max_score'])
                    .($component['minimum_value'] === null ? ', sem mínimo' : ', mínimo '.$rule((string) $component['minimum_value']).' em '.$rule((string) $component['minimum_base']))
                    .($component['allows_portfolio'] ? ', admite portefólio' : '');
            }

            foreach ((array) $regime['criteria'] as $criterion) {
                $lines[] = 'Critério: '.$criterion;
            }

            $lines[] = 'Revisão do regime: '.$regime['revision'];

            foreach ($lines as $line) {
                $this->text($sheet, 1, $row++, $line);
            }
        }

        $this->text($sheet, 1, $row, 'Exportado em '.$generatedAt->format('d/m/Y H:i'));
    }

    /**
     * @param  array<string, mixed>  $unit
     * @param  array<string, true>  $taken
     */
    private function sheetTitle(array $unit, array &$taken, string $prefix = ''): string
    {
        /** @var array<string, mixed> $identity */
        $identity = $unit['unit'];
        $base = trim((string) preg_replace('/[\[\]\:\*\?\/\\\\]/u', ' ', ($identity['code'] ?: $identity['name']).' '.$identity['label']));
        // O Excel aceita 31 caracteres num título: o prefixo conta, e o sufixo « 2» também.
        $room = 28 - mb_strlen($prefix);
        $base = $prefix.mb_substr($base === '' ? 'Unidade' : $base, 0, $room);
        $title = $base;
        $suffix = 2;

        while (isset($taken[mb_strtolower($title)])) {
            $title = mb_substr($base, 0, 26).' '.$suffix++;
        }

        $taken[mb_strtolower($title)] = true;

        return $title;
    }

    private function text(Worksheet $sheet, int $column, int $row, string $value): void
    {
        if ($value !== '') {
            // Explicitamente texto: um nome que comece por «=» nunca é uma fórmula.
            $sheet->setCellValueExplicit([$column, $row], $value, DataType::TYPE_STRING);
        }
    }

    /** Um decimal do servidor («9.50», «9.495»), como número real com as casas com que foi guardado. Vazio fica vazio. */
    private function decimal(Worksheet $sheet, int $column, int $row, mixed $value): void
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return;
        }

        $places = str_contains((string) $value, '.') ? strlen(substr((string) $value, (int) strpos((string) $value, '.') + 1)) : 0;
        $sheet->setCellValueExplicit([$column, $row], (float) $value, DataType::TYPE_NUMERIC);
        $sheet->getStyle([$column, $row])->getNumberFormat()->setFormatCode($places === 0 ? '0' : '0.'.str_repeat('0', $places));
    }

    private function render(Spreadsheet $spreadsheet): string
    {
        if (! ob_start()) {
            throw new RuntimeException('Não foi possível preparar o ficheiro Excel da pauta do Ensino Superior.');
        }

        try {
            (new Xlsx($spreadsheet))->save('php://output');
        } finally {
            $contents = ob_get_clean();
            $spreadsheet->disconnectWorksheets();
        }

        return $contents === false ? '' : $contents;
    }
}
