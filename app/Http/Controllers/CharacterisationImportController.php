<?php

namespace App\Http\Controllers;

use App\Actions\Characterisation\ApplyCharacterisationImport;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\SchoolClass;
use App\Models\SupportMeasureCode;
use App\Services\Audit\AuditLog;
use App\Services\Characterisation\Import\BuildCharacterisationPreview;
use App\Services\Characterisation\Import\CharacterisationImportRegime;
use App\Services\Characterisation\Import\CharacterisationPreview;
use App\Services\Characterisation\Import\Extraction\DocxTableExtractor;
use App\Services\Characterisation\Import\Extraction\ExtractedCell;
use App\Services\Characterisation\Import\Extraction\ExtractedRow;
use App\Services\Characterisation\Import\Extraction\ExtractedRowKind;
use App\Services\Characterisation\Import\Extraction\ExtractedTable;
use App\Services\Characterisation\Import\Extraction\ExtractedTableSource;
use App\Services\Characterisation\Import\ReadCharacterisationTable;
use App\Services\Characterisation\Import\TableGrid;
use App\Services\Import\Tabular\UnreadableSpreadsheet;
use App\Support\Characterisation\CharacterisationSection;
use App\Support\Interventions\InterventionLegalFramework;
use App\Support\Usage\UsageEventType;
use App\Support\Usage\UsageRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Importing a characterisation: propose, then — separately — write.
 *
 * TWO ENDPOINTS, AND THE FIRST ONE CANNOT WRITE. `preview` reads the file in
 * the request that carried it, proposes, and forgets it: no staging folder, no
 * row in an intermediate state, no token naming a copy of thirty children's
 * text sitting on disk until someone remembers to prune it. `store` accepts
 * only explicit per-row decisions and re-verifies every one of them against the
 * class.
 *
 * That split is why «nada é gravado antes de confirmar» is not a promise this
 * controller has to keep — it is a shape it cannot break.
 *
 * Numa sessão de suporte técnico ambos recusam com 403
 * (RefusesDuringImpersonation): a pré-visualização é o primeiro passo de uma
 * escrita e não tem uso próprio para quem dá suporte.
 */
class CharacterisationImportController extends Controller
{
    use RefusesDuringImpersonation;

    /**
     * Named to match the message DocxTableExtractor throws when the same
     * limit is crossed — stated here too so the validator's own message
     * tells the teacher the number before the extractor is ever reached.
     */
    private const MAX_DOCX_UPLOAD_KILOBYTES = 8 * 1024;

    private const MAX_SPREADSHEET_UPLOAD_KILOBYTES = 5120;

    /**
     * Mirrors NormaliseExtractedTable::MAX_ROWS/MAX_COLUMNS/MAX_CELLS. The
     * `extracted_table` payload is CLIENT JSON built by an OCR run this
     * server never saw — hostile input by default — so it is bounded here,
     * at the validator, before a single ExtractedCell object is built from
     * it, exactly as strictly as the extractors that read a file already are.
     */
    private const MAX_EXTRACTED_TABLE_ROWS = 500;

    private const MAX_EXTRACTED_TABLE_COLUMNS = 40;

    private const MAX_EXTRACTED_CELL_TEXT_LENGTH = 2000;

    public function __construct(
        private readonly ReadCharacterisationTable $reader,
        private readonly BuildCharacterisationPreview $builder,
        private readonly ApplyCharacterisationImport $importer,
        private readonly AuditLog $audit,
        private readonly DocxTableExtractor $docxExtractor,
        private readonly CharacterisationImportRegime $regimes,
    ) {}

    /**
     * Read, match, resolve, propose. Writes nothing.
     */
    public function preview(Request $request, SchoolClass $class): JsonResponse
    {
        $this->refuseDuringImpersonation($request);

        // `update`, not `view`: this produces a proposal to change the class,
        // and someone who may only read it has no business generating one.
        Gate::authorize('update', $class);

        $data = $request->validate([
            'pasted_text' => ['nullable', 'string', 'max:200000'],
            // Clipboard HTML from Word/Excel/Google Sheets (§8) — a second,
            // richer alternative to pasted_text, never both read at once.
            'pasted_html' => ['nullable', 'string', 'max:2000000'],
            'file' => [
                'nullable',
                'file',
                // The bigger of the two ceilings at the validator level: a
                // .docx over its own 8 MB limit is refused by the callback
                // rule below with the number named, before this generic size
                // rule would otherwise produce a less specific message.
                'max:'.self::MAX_DOCX_UPLOAD_KILOBYTES,
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! $value instanceof UploadedFile) {
                        return;
                    }

                    $extension = strtolower((string) $value->getClientOriginalExtension());

                    if ($extension === 'docx') {
                        // .docx is itself a zip, so the extension proves
                        // nothing — Laravel's mimes: rule is unreliable for
                        // it. The extractor's own supports() does the real
                        // check: opens it as OOXML, not just as a zip.
                        if (! $this->docxExtractor->supports($value)) {
                            $fail(__('Este ficheiro não é um documento Word (.docx) válido.'));
                        }

                        return;
                    }

                    if (! in_array($extension, ['csv', 'txt', 'xlsx'], true)) {
                        $fail(__('Só é possível importar ficheiros CSV, Excel (.xlsx) ou Word (.docx).'));

                        return;
                    }

                    if ($value->getSize() > self::MAX_SPREADSHEET_UPLOAD_KILOBYTES * 1024) {
                        $fail(__('O ficheiro é demasiado grande.'));
                    }
                },
            ],
            // Escolha de tabela dentro de um .docx com mais do que uma —
            // ausente na primeira chamada, presente depois de o professor
            // escolher no seletor.
            'table_index' => ['nullable', 'integer', 'min:0'],
            // Produzido inteiramente no browser por OCR (nunca a imagem em
            // si — ver a nota de privacidade em
            // characterisation-image-extraction.ts). JSON, não um array
            // aninhado no corpo do pedido, porque chega como um campo de
            // FormData ao lado de um possível ficheiro — descodificado
            // manualmente a seguir, e cada limite aqui espelha
            // NormaliseExtractedTable::MAX_ROWS/MAX_COLUMNS/MAX_CELLS.
            'extracted_table' => ['nullable', 'string', 'max:2000000'],
            // §39: when `extracted_table` is a CORRECTED table sent back from
            // the structural review step for a .docx/pasted-HTML source
            // (never for OCR, which has no filename of its own to lose), the
            // original filename would otherwise be lost — the request no
            // longer carries the original `file`, only the corrected table.
            'original_filename' => ['nullable', 'string', 'max:255'],
            // §19: acceptances of a suggested correction — raw token as it
            // appeared in the source => the token the teacher accepted in its
            // place. Never a shortcut around LegalCodeResolver: see
            // BuildCharacterisationPreview::applyCorrections()'s own comment.
            //
            // F4: a JSON STRING, not a `corrections[key]=value` form field —
            // the same reason `extracted_table` is one. A raw token can
            // itself contain `[`, `]` or `.`, which PHP's own form-key
            // parser (`parse_str`) treats as array-nesting syntax: a token
            // like "MU[1]" silently became a DIFFERENT, shorter key once it
            // crossed the wire, and the correction landed on the wrong
            // token — or on none at all. A JSON object has no such
            // collision: whatever the token is, it round-trips as a plain
            // string key. Decoded and validated in parseCorrectionsPayload().
            'corrections' => ['nullable', 'string', 'max:8000'],
            // The wording the teacher chose for the measure letters, when the
            // file reads differently under each (see CharacterisationImportRegime).
            // Absent on the first call: the server suggests one.
            'framework_code' => ['nullable', 'string', 'max:64'],
        ]);

        $requestedFramework = null;

        if (filled($data['framework_code'] ?? null)) {
            $requestedFramework = $this->regimes->find($class, (string) $data['framework_code']);

            if ($requestedFramework === null) {
                throw ValidationException::withMessages([
                    'framework_code' => __('Escolha uma das datas de documento indicadas.'),
                ]);
            }
        }

        $pastedHtml = $data['pasted_html'] ?? null;
        $pastedText = $data['pasted_text'] ?? null;
        $hasFile = $request->hasFile('file');
        $extractedTableJson = $data['extracted_table'] ?? null;

        if (blank($pastedText) && blank($pastedHtml) && ! $hasFile && blank($extractedTableJson)) {
            throw ValidationException::withMessages([
                'pasted_text' => __('Cole a tabela ou escolha um ficheiro.'),
            ]);
        }

        $errorField = $hasFile
            ? 'file'
            : ($extractedTableJson !== null && $extractedTableJson !== '' ? 'extracted_table' : ($pastedHtml !== null && $pastedHtml !== '' ? 'pasted_html' : 'pasted_text'));

        try {
            if (! blank($extractedTableJson)) {
                $extracted = $this->parseExtractedTablePayload((string) $extractedTableJson);
                $grid = $this->reader->fromExtractedTable($extracted);
                // §39: a "corrected" source resubmits as the ORIGINAL kind
                // (docx/pasted_html) — the teacher confirmed a Word/pasted
                // table, not a synthetic new source, and `store()`'s own
                // source_kind enum (and the confirmation copy the dialog
                // shows) only knows those two words, never "corrected_*".
                $sourceKind = match ($extracted->sourceType) {
                    ExtractedTableSource::CorrectedDocx => 'docx',
                    ExtractedTableSource::CorrectedPastedHtml => 'pasted_html',
                    default => $extracted->sourceType->value,
                };
            } elseif ($hasFile) {
                $file = $request->file('file');
                $isDocx = strtolower((string) $file->getClientOriginalExtension()) === 'docx';

                if ($isDocx) {
                    $resolved = $this->resolveDocxTable($file, $data['table_index'] ?? null);

                    // Not yet one table: hand the teacher the chooser list
                    // instead of guessing (scope item 3). No preview key on
                    // this shape — that is how the dialog tells the two
                    // responses apart.
                    if (is_array($resolved)) {
                        return response()->json($resolved);
                    }

                    $grid = $this->reader->fromExtractedTable($resolved);
                    $sourceKind = 'docx';
                } else {
                    $grid = $this->reader->fromUploadedFile($file);
                    $sourceKind = strtolower($file->getClientOriginalExtension()) === 'xlsx' ? 'xlsx' : 'csv';
                }
            } elseif (! blank($pastedHtml)) {
                $grid = $this->reader->fromPastedHtml((string) $pastedHtml);
                $sourceKind = 'pasted_html';
            } else {
                $grid = $this->reader->fromPastedText((string) $pastedText);
                $sourceKind = 'paste';
            }
        } catch (UnreadableSpreadsheet $exception) {
            // The reader's messages say what to DO about it, so they are shown
            // as they are rather than replaced by a generic failure.
            throw ValidationException::withMessages([
                $errorField => $exception->getMessage(),
            ]);
        }

        $corrections = blank($data['corrections'] ?? null)
            ? []
            : $this->parseCorrectionsPayload((string) $data['corrections']);

        [$preview, $regime] = $this->previewUnderRegime($class, $grid, $corrections, $requestedFramework);

        return response()->json([
            'preview' => $preview->toArray(),
            // The wording the measure letters were read by, the date they
            // were read on, and — when the file reads differently under each
            // wording — the choice to offer. Null only where the organization
            // has no legal framework with letters to read.
            'regime' => $regime,
            'source_kind' => $sourceKind,
            'original_filename' => $request->file('file')?->getClientOriginalName() ?? ($data['original_filename'] ?? null),
            // Populated only on the pasted-HTML/.docx paths, which go through
            // NormaliseExtractedTable — the csv/xlsx/plain-paste readers
            // never drop a row, so they have nothing to warn about.
            'warnings' => $this->reader->lastWarnings(),
            // §38: the whole recognised table — header rows and dropped
            // Group/Legend rows included — for "Rever tabela reconhecida".
            // `show_structural_step` is the ONE trigger rule, decided here so
            // the dialog never has to re-derive it: .docx and image/OCR
            // sources always show it; a plain CSV/text paste never does (no
            // merge information exists to review); pasted HTML AND .xlsx
            // show it only when the source actually had a merged cell — most
            // Excel/Google Sheets pastes and plain spreadsheets have none,
            // and forcing every one of them through an extra step to review
            // nothing would be the "spreadsheet, not a minimum" this scope
            // explicitly warns against (§39's own framing).
            //
            // F2: .xlsx used to be excluded outright, on the theory that a
            // spreadsheet needs no review because it has no OCR/parsing
            // uncertainty. That missed that .xlsx can carry merged cells too
            // — a left "spine" column merged down the sheet, or a subdivided
            // header — and a merge is exactly the shape that can fold a real
            // student row into the header (see
            // NormaliseExtractedTable::headerLevels()'s own comment on the
            // spine case). An .xlsx that HAD merged cells is exactly as
            // ambiguous as pasted HTML that did, so it is keyed on the same
            // `hadMergedCells` signal rather than a blanket source-kind
            // exclusion.
            'structural' => [
                'headers' => $this->reader->lastStructuralHeaders(),
                'rows' => $this->reader->lastStructuralRows(),
            ],
            // §39: a table resubmitted from the structural step itself never
            // shows that step a second time — the teacher already reviewed
            // and corrected the structure once; re-showing it on the very
            // response that carries her corrections would be a loop, not a
            // review.
            'show_structural_step' => ! $this->reader->lastWasPreClassified()
                && (in_array($sourceKind, ['docx', 'pasted_image', 'image_upload'], true)
                    || (in_array($sourceKind, ['pasted_html', 'xlsx'], true) && $this->reader->lastHadMergedCells())),
            'sections' => array_map(
                fn (CharacterisationSection $section) => [
                    'key' => $section->value,
                    'label' => $section->label(),
                ],
                CharacterisationSection::cases(),
            ),
        ]);
    }

    /**
     * Reads the file by every wording of the law and decides which reading
     * the teacher is shown.
     *
     * A characterisation document does not say when it was written, and the
     * measure letters mean different measures in each wording. So the file is
     * read by all of them and the rows compared:
     *
     *  - nothing reads differently → nothing is asked, and the file is read as
     *    it always was: by the wording in force today, dated today;
     *  - some row reads differently → the teacher chooses, for the whole
     *    import, when the document is from; until then the wording in force at
     *    the start of the class's school year is suggested and shown.
     *
     * Either way the answer says which wording and which date were used, and
     * carries a token binding them to this class, which the confirmation must
     * return unchanged.
     *
     * @param  array<string, string>  $corrections
     * @return array{0: CharacterisationPreview, 1: array<string, mixed>|null}
     */
    private function previewUnderRegime(SchoolClass $class, TableGrid $grid, array $corrections, ?InterventionLegalFramework $requested): array
    {
        $versions = $this->regimes->versions($class);

        if ($versions === []) {
            return [$this->builder->build($class, $grid, $corrections), null];
        }

        $previews = [];

        foreach ($versions as $version) {
            $previews[$version->code()] = $this->builder->build(
                $class,
                $grid,
                $corrections,
                $this->regimes->readingDate($class, $version),
            );
        }

        $divergentRows = $this->regimes->divergentRows($previews);
        $needsChoice = $divergentRows !== [];
        $suggested = $this->regimes->suggested($class) ?? $versions[array_key_last($versions)];
        $today = CarbonImmutable::today();

        if ($requested !== null) {
            $chosen = $requested;
            $readingDate = $this->regimes->readingDate($class, $chosen);
        } elseif ($needsChoice) {
            $chosen = $suggested;
            $readingDate = $this->regimes->readingDate($class, $chosen);
        } else {
            $chosen = $this->regimes->inForceToday($class) ?? $suggested;
            $readingDate = $chosen->coversDate($today) ? $today : $this->regimes->readingDate($class, $chosen);
        }

        $readingDateString = $readingDate->toDateString();

        return [$previews[$chosen->code()], [
            'code' => $chosen->code(),
            'label' => $this->regimes->optionLabel($chosen),
            'wording' => $chosen->wording(),
            'reading_date' => $readingDateString,
            'reading_date_label' => $readingDate->format('d/m/Y'),
            'needs_choice' => $needsChoice,
            'divergent_row_count' => count($divergentRows),
            'suggested_code' => $needsChoice ? $suggested->code() : null,
            // Why that one is suggested: the start of the class's school year,
            // or — when the year has not begun yet — today.
            'suggested_because' => $this->regimes->schoolYearHasStarted($class) ? 'school_year_start' : 'today',
            'options' => $needsChoice
                ? array_map(fn (InterventionLegalFramework $version): array => [
                    'code' => $version->code(),
                    'label' => $this->regimes->optionLabel($version),
                ], $versions)
                : [],
            'without_equivalent' => $this->regimes->withoutEquivalent($previews[$chosen->code()]),
            'token' => $this->regimes->token($class, $chosen->code(), $readingDateString),
        ]];
    }

    /**
     * Reads every table out of the .docx. With exactly one, or once the
     * teacher has picked an index, returns that ExtractedTable so the caller
     * proceeds straight to the preview. With more than one and no explicit
     * choice yet, returns the chooser payload instead — a list to show the
     * teacher, never a silent guess (scope item 3).
     *
     * @return ExtractedTable|array<string, mixed>
     */
    private function resolveDocxTable(UploadedFile $file, ?int $tableIndex): ExtractedTable|array
    {
        $tables = $this->reader->tablesFromUploadedFile($file);

        if ($tables === []) {
            throw new UnreadableSpreadsheet(__('Não foi possível reconhecer nenhuma tabela neste documento Word.'));
        }

        if (count($tables) === 1) {
            return $tables[0];
        }

        if ($tableIndex === null) {
            return [
                'tables' => array_map(
                    fn (ExtractedTable $table, int $index): array => [
                        'index' => $index,
                        'row_count' => $table->rowCount(),
                        'column_count' => $table->columnCount(),
                        'label' => __('Tabela :number — :rows linhas × :columns colunas', [
                            'number' => $index + 1,
                            'rows' => $table->rowCount(),
                            'columns' => $table->columnCount(),
                        ]),
                    ],
                    $tables,
                    array_keys($tables),
                ),
            ];
        }

        if (! array_key_exists($tableIndex, $tables)) {
            throw ValidationException::withMessages([
                'table_index' => __('Escolha uma das tabelas encontradas no documento.'),
            ]);
        }

        return $tables[$tableIndex];
    }

    /**
     * F4: decodes and validates the JSON `corrections` field — raw token (as
     * it appeared in the source) => the token the teacher accepted in its
     * place. Trims every key here, once, so a token that arrived with
     * incidental whitespace (an OCR artefact, most often) still matches the
     * cell text it came from: BuildCharacterisationPreview::applyCorrections()
     * builds a `\b…\b`-bounded regex out of each key, and a leading/trailing
     * space inside that pattern can never sit next to a word boundary,
     * making the whole correction a silent no-op. An empty key or an empty
     * accepted value is refused outright rather than silently ignored (an
     * empty accepted value used to delete the token from the cell instead of
     * replacing it — see the same method's own comment).
     *
     * @return array<string, string>
     */
    private function parseCorrectionsPayload(string $json): array
    {
        try {
            $decoded = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ValidationException::withMessages([
                'corrections' => __('Não foi possível ler as correções aceites.'),
            ]);
        }

        if (! is_array($decoded)) {
            throw ValidationException::withMessages([
                'corrections' => __('Não foi possível ler as correções aceites.'),
            ]);
        }

        if (count($decoded) > 50) {
            throw ValidationException::withMessages([
                'corrections' => __('Demasiadas correções aceites de uma vez.'),
            ]);
        }

        $corrections = [];

        foreach ($decoded as $original => $accepted) {
            if (! is_string($original) || ! is_string($accepted)) {
                throw ValidationException::withMessages([
                    'corrections' => __('Não foi possível ler as correções aceites.'),
                ]);
            }

            $original = trim($original);
            $accepted = trim($accepted);

            if ($original === '' || $accepted === '') {
                throw ValidationException::withMessages([
                    'corrections' => __('Uma correção aceite não pode ficar em branco.'),
                ]);
            }

            if (mb_strlen($original) > 64 || mb_strlen($accepted) > 64) {
                throw ValidationException::withMessages([
                    'corrections' => __('Uma correção aceite é demasiado longa.'),
                ]);
            }

            $corrections[$original] = $accepted;
        }

        return $corrections;
    }

    /**
     * Turns the client-built OCR — or §39 structural-correction — payload
     * into an ExtractedTable, refusing anything that does not match the shape
     * ExtractedTable/ExtractedRow/ExtractedCell expect. A malformed or
     * oversized `extracted_table` is refused HERE, before
     * NormaliseExtractedTable ever sees it, because this JSON came from
     * client-side code the server never witnessed and is hostile input by
     * construction (see the MAX_EXTRACTED_TABLE_* constants) — true of an
     * OCR run exactly as it is true of a teacher's manual row/cell edits.
     */
    private function parseExtractedTablePayload(string $json): ExtractedTable
    {
        try {
            $decoded = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ValidationException::withMessages([
                'extracted_table' => __('Não foi possível ler o resultado do reconhecimento da imagem.'),
            ]);
        }

        if (! is_array($decoded) || ! is_array($decoded['rows'] ?? null)) {
            throw ValidationException::withMessages([
                'extracted_table' => __('Não foi possível ler o resultado do reconhecimento da imagem.'),
            ]);
        }

        $sourceType = ExtractedTableSource::tryFrom((string) ($decoded['source_type'] ?? ''));

        // The two OCR variants, PLUS the two §39 "corrected" variants — never
        // ::Docx or ::PastedHtml themselves, which stay reserved for a
        // genuine server-side read of the original file (see
        // ExtractedTableSource::CorrectedDocx's own docblock and
        // CharacterisationImportExtractedTableTest::an_invalid_source_type_is_refused).
        $allowed = [
            ExtractedTableSource::PastedImage,
            ExtractedTableSource::ImageUpload,
            ExtractedTableSource::CorrectedDocx,
            ExtractedTableSource::CorrectedPastedHtml,
        ];

        if (! in_array($sourceType, $allowed, true)) {
            throw ValidationException::withMessages([
                'extracted_table' => __('Origem da tabela reconhecida inválida.'),
            ]);
        }

        $rawRows = array_values($decoded['rows']);

        if (count($rawRows) > self::MAX_EXTRACTED_TABLE_ROWS) {
            throw ValidationException::withMessages([
                'extracted_table' => __('A imagem tem :count linhas — mais do que esta importação aceita de uma vez.', [
                    'count' => count($rawRows),
                ]),
            ]);
        }

        $rows = [];

        foreach ($rawRows as $rowIndex => $rawRow) {
            if (! is_array($rawRow) || ! is_array($rawRow['cells'] ?? null)) {
                throw ValidationException::withMessages([
                    'extracted_table' => __('Não foi possível ler o resultado do reconhecimento da imagem.'),
                ]);
            }

            $rawCells = array_values($rawRow['cells']);

            if (count($rawCells) > self::MAX_EXTRACTED_TABLE_COLUMNS) {
                throw ValidationException::withMessages([
                    'extracted_table' => __('A imagem tem colunas a mais para ser lida com segurança.'),
                ]);
            }

            $cells = [];

            foreach ($rawCells as $columnIndex => $rawCell) {
                if (! is_array($rawCell) || ! is_string($rawCell['text'] ?? null)) {
                    throw ValidationException::withMessages([
                        'extracted_table' => __('Não foi possível ler o resultado do reconhecimento da imagem.'),
                    ]);
                }

                $text = $rawCell['text'];

                if (mb_strlen($text) > self::MAX_EXTRACTED_CELL_TEXT_LENGTH) {
                    throw ValidationException::withMessages([
                        'extracted_table' => __('Uma célula reconhecida tem texto a mais para ser lida com segurança.'),
                    ]);
                }

                // F5: a cell's extraction confidence is a claim about how
                // uncertain a RECOGNITION step was — never meaningful for
                // ::CorrectedDocx/::CorrectedPastedHtml, whose text was read
                // EXACTLY out of the original file by this server's own
                // extractors (§18: "a cell read exactly has no reading
                // confidence to report"). Trusting whatever the client sent
                // for those two source types would let a hostile or merely
                // buggy client fabricate a LOW confidence for a token the
                // school's own document genuinely wrote, which is the one
                // thing suggestionsFor() is gated on: it would offer — and
                // let a teacher silently accept — an "ACN5 → ACNS"-style
                // rewrite of text nobody misread. Only the two genuine OCR
                // source types (`pasted_image`/`image_upload`) ever get to
                // keep a client-supplied confidence at all.
                $confidence = in_array($sourceType, [ExtractedTableSource::PastedImage, ExtractedTableSource::ImageUpload], true)
                    ? ($rawCell['confidence'] ?? null)
                    : null;

                $cells[] = new ExtractedCell(
                    text: $text,
                    // ExtractedCell's row/column are 1-INDEXED (see
                    // HtmlTableExtractor::extractRow, the convention every
                    // other extractor already follows) — the payload's own
                    // row/column are 0-indexed array positions, so +1 here,
                    // not a copy of them.
                    row: (int) $rowIndex + 1,
                    column: (int) $columnIndex + 1,
                    colspan: 1,
                    rowspan: 1,
                    // Extraction confidence — see ExtractedCell's own
                    // docblock: this is never CodeConfidence, and is clamped
                    // rather than trusted verbatim because it came from the
                    // browser, not from tesseract's own report to this server.
                    confidence: is_numeric($confidence) ? max(0.0, min(1.0, (float) $confidence)) : null,
                );
            }

            // §39: a corrected table carries the kind the teacher assigned in
            // the structural review step ('header'/'data'/'group'/'legend') —
            // an unrecognised or absent value falls back to Unknown, exactly
            // as every OCR row always has, so NormaliseExtractedTable keeps
            // classifying it itself rather than trusting a garbage string.
            $kind = ExtractedRowKind::tryFrom((string) ($rawRow['kind'] ?? '')) ?? ExtractedRowKind::Unknown;

            // JANELA L §7: an OCR table may legitimately arrive unclassified
            // — NormaliseExtractedTable is what classifies it. A table coming
            // BACK from the structural review step may not: every row there
            // carries the classification the teacher saw and approved, and
            // that is the entire point of the step. A corrected resubmission
            // whose row carries none has lost the one decision it exists to
            // deliver, and silently re-guessing it is precisely what turns
            // approved student rows into "rodapé ou totais" with nothing on
            // screen to explain why. Named here as a structural error
            // instead, never resolved into a default kind.
            if ($kind === ExtractedRowKind::Unknown
                && in_array($sourceType, [ExtractedTableSource::CorrectedDocx, ExtractedTableSource::CorrectedPastedHtml], true)) {
                throw ValidationException::withMessages([
                    'extracted_table' => __('A linha :number da tabela corrigida chegou sem classificação. Volte a rever a tabela reconhecida e tente de novo.', [
                        'number' => (int) $rowIndex + 1,
                    ]),
                ]);
            }

            // ExtractedRow's own index is 1-indexed too (see
            // HtmlTableExtractor's $rowIndex, which starts at 1).
            $rows[] = new ExtractedRow(index: (int) $rowIndex + 1, cells: $cells, kind: $kind);
        }

        return new ExtractedTable(
            rows: $rows,
            sourceType: $sourceType,
            sourceFilename: is_string($decoded['source_filename'] ?? null) ? $decoded['source_filename'] : null,
        );
    }

    /**
     * Write what the teacher confirmed, and only that.
     */
    public function store(Request $request, SchoolClass $class, UsageRecorder $usage): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        Gate::authorize('update', $class);

        $data = $request->validate([
            // paste/csv/xlsx are the vocabulary that shipped first; the rest
            // are ExtractedTableSource::value strings, so store() speaks the
            // same words preview() already returns as source_kind. Image
            // sources are reserved here — accepted, not yet produced — for
            // the slice that fills extractTableFromImage() in.
            'source_kind' => ['required', 'string', 'in:paste,csv,xlsx,pasted_html,pasted_tsv,docx,pasted_image,image_upload'],
            'original_filename' => ['nullable', 'string', 'max:255'],
            'decisions' => ['required', 'array', 'min:1', 'max:500'],
            'decisions.*.enrollment_ulid' => ['required', 'string', 'size:26'],
            'decisions.*.sections' => ['nullable', 'array'],
            'decisions.*.sections.*' => ['nullable', 'string', 'max:5000'],
            'decisions.*.measure_codes' => ['nullable', 'array', 'max:20'],
            'decisions.*.measure_codes.*' => ['string', 'max:64'],
            'decisions.*.raw_tokens' => ['nullable', 'array'],
            'decisions.*.raw_tokens.*' => ['nullable', 'string', 'max:255'],
            // Shaped to the depth it is actually read at. Left as a bare
            // `array`, this was the one field in the write path with no element
            // rule at all — and it lands in a JSON column, so an unbounded
            // nested structure would be stored verbatim.
            'decisions.*.annotations' => ['nullable', 'array', 'max:20'],
            'decisions.*.annotations.*' => ['array', 'max:12'],
            'decisions.*.annotations.*.*' => ['string', 'max:16'],
            // The reading the preview showed — wording, date and the token
            // that binds them to this class. See confirmedReading().
            'framework_code' => ['nullable', 'string', 'max:64'],
            'reading_date' => ['nullable', 'date_format:Y-m-d'],
            'regime_token' => ['nullable', 'string', 'max:128'],
        ]);

        $reading = $this->confirmedReading($class, $data);

        $result = $this->importer->apply(
            class: $class,
            decisions: $data['decisions'],
            sourceKind: $data['source_kind'],
            originalFilename: $data['original_filename'] ?? null,
            confirmedBy: $request->user(),
            framework: $reading['framework'] ?? null,
            readingDate: $reading['date'] ?? null,
        );

        $this->audit->record(
            'characterisation.imported',
            $class,
            $request->user(),
            "Caracterização importada — {$class->label}.",
            [
                'class_id' => $class->id,
                'batch_ulid' => $result['batch']->ulid,
                'source_kind' => $data['source_kind'],
                'legal_framework_code' => $result['batch']->legal_framework_code,
                // Counts, never contents. What was written about which child is
                // in the characterisation and its history; repeating it here
                // would be a second store of the same sentences.
                'written' => $result['written'],
                'skipped' => $result['skipped'],
            ],
        );

        // Elementos = decisões aplicadas (alunos escritos), só se alguma o foi.
        if ($result['written'] > 0) {
            $usage->action(UsageEventType::CharacterisationImported, $class, $result['written']);
        }

        return redirect()
            ->route('classes.characterisation.show', $class)
            ->with('status', __('Caracterização importada para :count alunos.', ['count' => $result['written']]));
    }

    /**
     * The wording and date the preview read the file by, exactly as it said
     * them — or a refusal.
     *
     * The measure codes in `decisions` were resolved by the preview under one
     * wording. Writing them under another would store a measure by the wrong
     * reading of the letter the school wrote, so the confirmation has to name
     * the wording the preview used, with the token the preview signed for this
     * class. Any difference — a token that does not match, a wording that no
     * longer exists, a date outside it, a code that wording does not name — is
     * refused, and the teacher is asked to preview again. Nothing is read
     * "as of today" in its place.
     *
     * An import that carries no measure at all has nothing to read by a
     * wording, so it may arrive without one (the text is written as it always
     * was). One that does carry measures may not.
     *
     * @param  array<string, mixed>  $data
     * @return array{framework: InterventionLegalFramework, date: CarbonImmutable}|null
     */
    private function confirmedReading(SchoolClass $class, array $data): ?array
    {
        $refusal = ValidationException::withMessages([
            'regime' => __('A leitura das medidas já não corresponde à pré-visualização. Volte a pré-visualizar o ficheiro antes de confirmar.'),
        ]);

        if ($this->regimes->versions($class) === []) {
            // No wording to read letters by — but a preview that named one
            // was made under a framework that is no longer there. Writing
            // its measures now would drop them in silence.
            if (filled($data['regime_token'] ?? null) || filled($data['framework_code'] ?? null)) {
                throw $refusal;
            }

            return null;
        }

        $carriesMeasures = false;

        foreach ($data['decisions'] as $decision) {
            if (($decision['measure_codes'] ?? []) !== []) {
                $carriesMeasures = true;

                break;
            }
        }

        $code = $data['framework_code'] ?? null;
        $date = $data['reading_date'] ?? null;
        $token = $data['regime_token'] ?? null;

        if (blank($code) && blank($date) && blank($token) && ! $carriesMeasures) {
            return null;
        }

        if (! is_string($code) || ! is_string($date) || ! is_string($token) || ! $this->regimes->verify($class, $code, $date, $token)) {
            throw $refusal;
        }

        $framework = $this->regimes->find($class, $code);
        $readingDate = CarbonImmutable::parse($date)->startOfDay();

        if ($framework === null || ! $framework->coversDate($readingDate)) {
            throw $refusal;
        }

        foreach ($data['decisions'] as $decision) {
            foreach (($decision['measure_codes'] ?? []) as $rawCode) {
                $measure = SupportMeasureCode::tryFrom((string) $rawCode);

                if ($measure !== null && $framework->levelFor($measure) === null) {
                    throw ValidationException::withMessages([
                        'regime' => __('A medida «:measure» não existe na redação escolhida (:wording). Volte a pré-visualizar o ficheiro antes de confirmar.', [
                            'measure' => $measure->label(),
                            'wording' => $framework->wording(),
                        ]),
                    ]);
                }
            }
        }

        return ['framework' => $framework, 'date' => $readingDate];
    }
}
