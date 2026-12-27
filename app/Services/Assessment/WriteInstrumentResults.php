<?php

namespace App\Services\Assessment;

use App\Domain\Assessment\NotApplicableReason;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\ResultState;
use App\Models\StudentItemScore;
use App\Services\Assessment\Analysis\BuildResultsAnalysis;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

/**
 * The corrected grid as a spreadsheet: what each student was given on each
 * question, and what that adds up to.
 *
 * It is the COUNTERPART of WriteLapisGrid, not a variant of it. That one is the
 * blank form a teacher fills in offline and brings back, and its result cells
 * are empty on purpose; this one carries the saved results out and is never
 * read back in.
 *
 * NOTHING HERE IS CALCULATED. Question marks are the stored scores; the domain
 * points, percentages and the final classification are the cells the grid on
 * screen shows, taken from the same BuildResultsAnalysis::officialCells() path,
 * so the file cannot disagree with the screen. They are written as values and
 * not as SUM() formulas: a formula would be a second copy of the engine's
 * allocation, eligibility and absence rules, and the first time they differed
 * the workbook would be the one telling the teacher the wrong number.
 *
 * «POR AVALIAR» IS WRITTEN, AND A ZERO IS A ZERO. A state that carries no
 * value (absent, exempt, not applicable…) is written as its label, so it is
 * neither of those — and a question nobody decided yet says «Por avaliar»
 * rather than being left blank (13.6: each state keeps its identity).
 *
 * NOT APPLICABLE SAYS WHY (13.6). A student the element does not apply to on
 * its date — joined later, had already left, was not attending the subject
 * (NotApplicableReason) — gets «Não aplicável — <motivo>» in every question,
 * never a blank. A mark the teacher typed for such a student stays as it was
 * (the number is not touched) and carries a cell note saying it does not
 * count: that is the engine's rule today (Q1 is a decision still pending).
 * A partial result says «parcial» beside its mention, as on screen. No
 * number in the file changes.
 */
class WriteInstrumentResults
{
    public const SHEET = 'Resultados';

    /** A nota das colunas de percentagem: o valor guardado é o exato; o Excel arredonda o que mostra. */
    public const EXACT_VALUES_NOTE = 'As percentagens estão guardadas com o valor exato. O Excel arredonda o que mostra com uma casa decimal; o Lapispro corta (72,35 % aparece como 72,3 % no ecrã e como 72,4 % aqui). Para ver o valor exato, aumente as casas decimais da célula.';

    /** A classificação do elemento: pontuação obtida / cotação aplicável × 100. */
    public const ELEMENT_HEADING = 'Classificação do elemento — %';

    /** O indicador complementar da grelha, com os pesos do perfil. */
    public const WEIGHTED_HEADING = 'Média ponderada dos domínios — %';

    public const WEIGHTED_NOTE = 'Indicador complementar, calculado com os pesos dos domínios do perfil da turma. Não é a classificação do elemento nem a classificação do período.';

    private const HEADER_ROW = 1;

    private const MAX_ROW = 2;

    private const FIRST_STUDENT_ROW = 3;

    private const FIRST_ITEM_COLUMN = 3;

    public function __construct(protected BuildResultsAnalysis $analysis) {}

    /**
     * Writes the workbook to `$absolutePath` and returns it.
     */
    public function write(Instrument $instrument, string $absolutePath): string
    {
        $instrument->loadMissing([
            'items' => fn ($query) => $query->orderBy('sequence'),
            'items.domainAllocations.domain',
            'schoolClass',
        ]);

        $official = $this->analysis->officialCells($instrument);
        // A apreciação DO ELEMENTO (a da sua classificação), nunca «oficial»: não é a do período e não entra
        // na pauta por si — e um elemento sem domínios nem sequer chega à pauta.
        $label = $instrument->status->isConcluded() ? 'Apreciação do elemento — correção concluída' : 'Apreciação do elemento — provisória';

        $enrollments = Enrollment::query()
            ->where('class_id', $instrument->class_id)
            ->with('student.identity')
            ->inClassOrder()
            ->get();

        $scores = StudentItemScore::query()
            ->where('instrument_id', $instrument->id)
            ->get()
            ->keyBy(fn (StudentItemScore $score): string => $score->enrollment_id.':'.$score->instrument_item_id);

        $windows = ClassCohort::windowsFor($enrollments->map(fn (Enrollment $enrollment): int => (int) $enrollment->getKey()));

        $spreadsheet = new Spreadsheet;

        try {
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle(self::SHEET);

            $items = $instrument->items->values();
            $domains = $official['domains'];
            $firstDomainColumn = self::FIRST_ITEM_COLUMN + $items->count();
            $globalColumn = $firstDomainColumn + count($domains) * 3;

            // A média ponderada dos domínios, como na grelha (indicador complementar), só quando há
            // pelo menos dois domínios: com um, é o próprio domínio.
            $weightedColumn = count($domains) >= 2 ? $globalColumn + 2 : null;

            $this->headings($sheet, $items, $domains, $firstDomainColumn, $globalColumn, $label, $weightedColumn);

            // Coluna própria, e só quando alguém faltou a tudo: os números continuam numéricos.
            $participationColumn = null;

            if (array_filter(array_column($official['students'], 'full_absence')) !== []) {
                $participationColumn = ($weightedColumn ?? $globalColumn + 1) + 1;
                $this->text($sheet, $participationColumn, self::HEADER_ROW, 'Participação');
            }

            $row = self::FIRST_STUDENT_ROW;
            foreach ($enrollments as $enrollment) {
                $this->studentRow($sheet, $row, $instrument, $enrollment, $items, $scores, $official, $domains, $firstDomainColumn, $globalColumn, InstrumentCompleteness::notApplicableReason($enrollment, $instrument, $windows), $weightedColumn);

                if ($participationColumn !== null && ($official['students'][$enrollment->id]['full_absence'] ?? null) !== null) {
                    $this->text($sheet, $participationColumn, $row, FullAbsence::LABEL);
                }

                $row++;
            }

            $this->presentation($sheet, $items->count(), count($domains), $globalColumn, $row - 1, $participationColumn ?? $weightedColumn);

            (new XlsxWriter($spreadsheet))->save($absolutePath);

            return $absolutePath;
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    public function filename(Instrument $instrument): string
    {
        $parts = array_filter([
            'Resultados',
            $instrument->schoolClass->label ?? null,
            $instrument->title,
        ]);

        $name = (string) preg_replace('/[^\p{L}\p{N} \-.º]+/u', ' ', implode(' — ', $parts));
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        return ($name === '' ? 'Resultados Lapispro' : $name).'.xlsx';
    }

    /**
     * @param  Collection<int, InstrumentItem>  $items
     * @param  list<array{key: string, id: int, name: string}>  $domains
     */
    protected function headings(Worksheet $sheet, $items, array $domains, int $firstDomainColumn, int $globalColumn, string $classificationLabel, ?int $weightedColumn = null): void
    {
        $this->text($sheet, 1, self::HEADER_ROW, 'N.º');
        $this->text($sheet, 2, self::HEADER_ROW, 'Nome');
        $this->text($sheet, 2, self::MAX_ROW, 'Pontuação máxima');

        foreach ($items as $index => $item) {
            $column = self::FIRST_ITEM_COLUMN + $index;
            $this->text($sheet, $column, self::HEADER_ROW, $this->itemHeading($item));

            $max = $this->decimal($item->points_possible);
            if ($item->is_bonus && $max === 0.0) {
                $this->text($sheet, $column, self::MAX_ROW, 'desconto');
            } else {
                $this->number($sheet, $column, self::MAX_ROW, $max);
            }
        }

        foreach ($domains as $index => $domain) {
            $column = $firstDomainColumn + $index * 3;
            $this->text($sheet, $column, self::HEADER_ROW, $domain['name'].' — pontos obtidos');
            $this->text($sheet, $column + 1, self::HEADER_ROW, $domain['name'].' — pontos possíveis');
            $this->text($sheet, $column + 2, self::HEADER_ROW, $domain['name'].' — %');
            $this->note($sheet, $column + 2, self::HEADER_ROW, self::EXACT_VALUES_NOTE);
        }

        // A classificação do elemento: pontuação obtida sobre a cotação aplicável (DEC-RESP-20261227-S).
        $this->text($sheet, $globalColumn, self::HEADER_ROW, self::ELEMENT_HEADING);
        // A1/N4: o ficheiro guarda o valor EXATO; o ecrã corta à primeira casa e o Excel ARREDONDA o que mostra.
        // Dito na própria folha, para 72,35 % lido como «72,4 %» no Excel não parecer outro número.
        $this->note($sheet, $globalColumn, self::HEADER_ROW, self::EXACT_VALUES_NOTE);
        $this->text($sheet, $globalColumn + 1, self::HEADER_ROW, $classificationLabel);

        if ($weightedColumn !== null) {
            $this->text($sheet, $weightedColumn, self::HEADER_ROW, self::WEIGHTED_HEADING);
            $this->note($sheet, $weightedColumn, self::HEADER_ROW, self::WEIGHTED_NOTE);
        }
    }

    protected function itemHeading(InstrumentItem $item): string
    {
        $label = trim((string) ($item->label ?? '')) ?: (string) $item->code;
        $identity = $label === $item->code ? (string) $item->code : $item->code.' · '.$label;
        $domains = $item->domainAllocations
            ->map(fn ($allocation): string => mb_strtoupper((string) $allocation->domain->name))
            ->implode(' + ');

        return ($domains === '' ? '' : $domains."\n").$identity.($item->is_bonus ? ' (bónus)' : '');
    }

    /**
     * @param  Collection<int, InstrumentItem>  $items
     * @param  Collection<string, StudentItemScore>  $scores
     * @param  array{domains: list<array{key: string, id: int, name: string}>, students: array<int, array<string, mixed>>}  $official
     * @param  list<array{key: string, id: int, name: string}>  $domains
     */
    protected function studentRow(
        Worksheet $sheet,
        int $row,
        Instrument $instrument,
        Enrollment $enrollment,
        $items,
        $scores,
        array $official,
        array $domains,
        int $firstDomainColumn,
        int $globalColumn,
        ?NotApplicableReason $notApplicable = null,
        ?int $weightedColumn = null,
    ): void {
        if ($enrollment->class_number !== null) {
            $this->number($sheet, 1, $row, (float) $enrollment->class_number, '0');
        }

        $this->text($sheet, 2, $row, optional($enrollment->student->identity)->display_name ?? '(sem identidade)');

        // Numa ausência integral o bónus não se aplica (B2) e a conclusão nunca o pede: em branco, não
        // está por avaliar.
        $bonusOff = InstrumentCompleteness::isFullAbsence(array_values($items
            ->reject(fn (InstrumentItem $item): bool => (bool) $item->is_bonus)
            ->map(fn (InstrumentItem $item): ResultState => $scores->get($enrollment->id.':'.$item->id)->result_state ?? ResultState::Pending)
            ->all()));

        foreach ($items as $index => $item) {
            $column = self::FIRST_ITEM_COLUMN + $index;
            $score = $scores->get($enrollment->id.':'.$item->id);
            $state = $score->result_state ?? ResultState::Pending;

            if ($state === ResultState::Assessed && $score?->points_earned !== null) {
                $this->number($sheet, $column, $row, $this->decimal($score->points_earned));

                // Q1: o valor fica como foi lançado, mas o motor não o conta — o elemento não se aplica.
                if ($notApplicable !== null) {
                    $this->note($sheet, $column, $row, 'Não conta: o elemento não se aplica a este aluno nesta data ('.$notApplicable->detail().').');
                }

                continue;
            }

            if ($notApplicable !== null && ($state === ResultState::Pending || $state === ResultState::NotApplicable)) {
                // Nunca lhe foi aplicado: não está «por avaliar», e diz-se porquê.
                $this->text($sheet, $column, $row, $notApplicable->label());
            } elseif ($state === ResultState::Pending) {
                $this->text($sheet, $column, $row, $bonusOff && $item->is_bonus ? NotApplicableReason::LABEL : ResultState::Pending->label());
            } else {
                $this->text($sheet, $column, $row, $state->label());
            }
        }

        $cells = $official['students'][$enrollment->id] ?? null;

        foreach ($domains as $index => $domain) {
            $column = $firstDomainColumn + $index * 3;
            $cell = $cells['domains'][$domain['key']] ?? null;

            if ($cell === null || $cell['exact'] === null) {
                continue;
            }

            if (($cell['points_earned'] ?? null) !== null && ($cell['points_possible'] ?? null) !== null) {
                $this->number($sheet, $column, $row, $this->decimal($cell['points_earned']));
                $this->number($sheet, $column + 1, $row, $this->decimal($cell['points_possible']));
            }

            $this->percent($sheet, $column + 2, $row, $cell);
            $this->partialNote($sheet, $column + 2, $row, $cell);
        }

        if ($cells === null) {
            if ($notApplicable !== null) {
                $this->text($sheet, $globalColumn + 1, $row, $notApplicable->label());
            }

            return;
        }

        $global = $cells['global'];

        if ($global['exact'] !== null) {
            $this->percent($sheet, $globalColumn, $row, $global);
            $this->partialNote($sheet, $globalColumn, $row, $global);
            // A14: «parcial» no texto, como no ecrã; o número fica como está.
            $this->text($sheet, $globalColumn + 1, $row, ($global['band']['label'] ?? '—').(($global['is_partial'] ?? false) === true ? ' (parcial)' : ''));
        } else {
            $this->text($sheet, $globalColumn + 1, $row, (string) $cells['status_label']);
        }

        $weighted = $cells['weighted'] ?? null;

        if ($weightedColumn !== null && is_array($weighted) && $weighted['exact'] !== null) {
            $this->percent($sheet, $weightedColumn, $row, $weighted);
        }
    }

    /**
     * A14: um resultado parcial (há questões por avaliar) diz-o numa nota da célula; o número não muda.
     *
     * @param  array<string, mixed>  $cell
     */
    protected function partialNote(Worksheet $sheet, int $column, int $row, array $cell): void
    {
        if (($cell['is_partial'] ?? false) === true) {
            $this->note($sheet, $column, $row, 'Parcial: ainda há questões por avaliar.');
        }
    }

    protected function note(Worksheet $sheet, int $column, int $row, string $text): void
    {
        $sheet->getComment($this->coordinate($column, $row))->getText()->createText($text);
    }

    /**
     * The exact percentage as a number, shown with the precision the screen
     * shows: one decimal, or two when the screen needed two to stay on the
     * right side of a band or the threshold.
     *
     * @param  array<string, mixed>  $cell
     */
    protected function percent(Worksheet $sheet, int $column, int $row, array $cell): void
    {
        $this->number(
            $sheet,
            $column,
            $row,
            (float) $cell['exact'] / 100,
            $cell['value_precise'] !== null ? '0.00%' : '0.0%',
        );
    }

    protected function presentation(Worksheet $sheet, int $itemCount, int $domainCount, int $globalColumn, int $lastRow, ?int $participationColumn = null): void
    {
        $lastColumn = $participationColumn ?? $globalColumn + 1;
        $sheet->getColumnDimensionByColumn(1)->setWidth(6);
        $sheet->getColumnDimensionByColumn(2)->setWidth(32);

        for ($column = self::FIRST_ITEM_COLUMN; $column <= $lastColumn; $column++) {
            $sheet->getColumnDimensionByColumn($column)->setWidth(16);
        }

        $heading = $sheet->getStyle($this->coordinate(1, self::HEADER_ROW).':'.$this->coordinate($lastColumn, self::MAX_ROW));
        $heading->getFont()->setBold(true);
        $heading->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension(self::HEADER_ROW)->setRowHeight(48);

        $bandStart = self::FIRST_ITEM_COLUMN + $itemCount;
        if ($domainCount > 0 || $itemCount > 0) {
            $sheet->getStyle($this->coordinate($bandStart, self::HEADER_ROW).':'.$this->coordinate($lastColumn, self::HEADER_ROW))
                ->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE7E6E6');
            $sheet->getStyle($this->coordinate($bandStart, self::HEADER_ROW).':'.$this->coordinate($bandStart, $lastRow))
                ->getBorders()->getLeft()->setBorderStyle(Border::BORDER_MEDIUM);
        }

        $sheet->getStyle($this->coordinate(self::FIRST_ITEM_COLUMN, self::MAX_ROW).':'.$this->coordinate($itemCount + self::FIRST_ITEM_COLUMN - 1, self::MAX_ROW))
            ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        $sheet->freezePane($this->coordinate(self::FIRST_ITEM_COLUMN, self::FIRST_STUDENT_ROW));
    }

    protected function coordinate(int $column, int $row): string
    {
        return Coordinate::stringFromColumnIndex($column).$row;
    }

    protected function text(Worksheet $sheet, int $column, int $row, string $value): void
    {
        $sheet->setCellValueExplicit($this->coordinate($column, $row), $value, DataType::TYPE_STRING);
    }

    protected function number(Worksheet $sheet, int $column, int $row, float $value, string $format = '0.##'): void
    {
        $coordinate = $this->coordinate($column, $row);
        $sheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_NUMERIC);
        $sheet->getStyle($coordinate)->getNumberFormat()->setFormatCode($format);
    }

    protected function decimal(mixed $value): float
    {
        return (float) $value;
    }
}
