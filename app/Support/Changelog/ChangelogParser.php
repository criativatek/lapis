<?php

namespace App\Support\Changelog;

/**
 * Reads CHANGELOG.md's Keep a Changelog entries — one `## [version] — date`
 * heading per release, each with `### Category` subsections of `- ` bullets —
 * for the teacher-facing «Novidades» page.
 *
 * A bullet may be hand-wrapped over several physical lines and may carry
 * nested `  - ` sub-bullets or an indented paragraph after a blank line. All
 * of that belongs to the bullet: it is joined into one line, in order, so a
 * sentence never stops at the file's line width.
 *
 * What is technical stays out (Documento Orientador: technical possibility is
 * not a reason to show something to the teacher):
 * - sections whose heading names internal work (`### Interno`, `### Testes`,
 *   `### Infraestrutura (CI)`, `### Notas técnicas`, …);
 * - bullets that open by labelling themselves internal (`Interno: …`,
 *   `**Testes:** …`) inside an otherwise teacher-facing section;
 * - bullets that name an on/off switch (`*_ENABLED`, `*_enabled`, `config()`):
 *   what sits behind one is not announced; and bullets whose sentence depends
 *   on any other `LAPIS_*` variable (a nested sub-bullet that does either is
 *   dropped on its own);
 * - a section left with no bullet, and a release left with no section.
 *
 * Internal references — pull requests and issues, decision numbers, backticked
 * identifiers such as `table.column` — and parenthesised notes about production
 * or a `LAPIS_*` variable are cut out of what is shown, never the bullet around
 * them; the file keeps them.
 *
 * `parse()` can stop after the most recent releases (the file is newest
 * first): the page shows only those, not the whole history.
 */
class ChangelogParser
{
    /**
     * Section headings (lower-cased) whose first words mark them as internal.
     * Matched as a prefix on a word boundary, so `Guardas (…)` and
     * `Migrations (aditivas) e recuperação` are internal while `Dados e
     * migrações` is not.
     */
    protected const INTERNAL_SECTION_PREFIXES = [
        'interno',
        'testes',
        'tests',
        'técnico',
        'notas técnicas',
        'dívida técnica',
        'infraestrutura',
        'guardas',
        'documentação',
        'migrations',
        'migrações',
        'migração',
    ];

    /**
     * First word of a bullet that labels itself internal — `Interno: …`,
     * `**Testes:** …` —, compared case-insensitively.
     */
    protected const INTERNAL_ITEM_LABELS = ['interno', 'testes', 'tests'];

    /**
     * A bullet carrying one of these talks to whoever runs the server, not to
     * the teacher: any `LAPIS_*` variable or switch and configuration keys.
     * `LAPIS_GRID…` and `LAPIS_ITEM_…` are names inside the teacher's spreadsheet.
     */
    protected const TECHNICAL_MARKERS = '/\bLAPIS_(?!(?:GRID|ITEM)(?![A-Z0-9]))[A-Z0-9_]+|[A-Z]_ENABLED\b|\bconfig\(|[a-z]_enabled\b|`lapis\.[a-z_]+\.[a-z_.]+`/u';

    /**
     * A pull request or a decision number. `D1` and `13.5` are not here: they
     * can be a domain code or a real number. `#1` neither: it takes two digits.
     */
    protected const REFERENCE = '(?<![\w-])(?:#\d{2,}|D[RT]?-\d+|DEC-RESP-[\w-]*\w)(?![\w-])';

    /**
     * «PR #500», «issue #214» and lists of them («PRs #121–#139 e #143»): the
     * word goes with the number. Here one digit is enough.
     */
    protected const NAMED_REFERENCE = '(?<![\w-])(?:PRs?|[Ii]ssues?) #\d+(?:(?:, | e | ?[–\/-] ?)#\d+)*(?![\w-])';

    /**
     * A parenthesis that is a note to whoever runs the server: the production
     * environment (not «produção escrita/oral», which is pedagogy) or a
     * `LAPIS_*` variable that is not an on/off switch. It goes whole.
     */
    protected const SERVER_NOTE = '/(?<!\p{L})(?:em|dados de|ambiente de|servidor de) produção(?! (?:escrita|oral|de ))'
        .'|\bLAPIS_(?!(?:GRID|ITEM)(?![A-Z0-9]))[A-Z0-9_]+/iu';

    /** The words that only introduce a reference: «ver #481», «seguimento da #404». */
    protected const REFERENCE_LEAD = '(?:(?:ver|vide|(?:seguimento|continuação|decisão) (?:d[ao]|n[ao])) )?';

    /**
     * A backticked `snake_case` or `dotted.name`: a column, a key, a file in the
     * code. All capitals is a name the teacher reads (`LAPIS_GRID`).
     */
    protected const IDENTIFIER = '`(?=[^`]*[a-z])[A-Za-z][A-Za-z0-9]*(?:[._][A-Za-z0-9]+)+`';

    /**
     * At most `$limit` releases with something to show, counted from the top
     * (null: all of them).
     *
     * @return list<ChangelogEntry>
     */
    public function parse(string $path, ?int $limit = null): array
    {
        if (! is_file($path)) {
            return [];
        }

        $content = file_get_contents($path);

        if ($content === false) {
            return [];
        }

        $content = str_replace("\r\n", "\n", $content);

        preg_match_all('/^## \[(.+?)\] — (.+)$/m', $content, $headings, PREG_OFFSET_CAPTURE);

        $entries = [];
        $count = count($headings[0]);

        for ($index = 0; $index < $count; $index++) {
            if ($limit !== null && count($entries) >= $limit) {
                break;
            }

            $start = $headings[0][$index][1] + strlen($headings[0][$index][0]);
            $end = $index + 1 < $count ? $headings[0][$index + 1][1] : strlen($content);

            $sections = $this->parseSections(substr($content, $start, $end - $start));

            if ($sections === []) {
                continue;
            }

            $entries[] = new ChangelogEntry(
                version: $headings[1][$index][0],
                date: $headings[2][$index][0],
                sections: $sections,
            );
        }

        return $entries;
    }

    /**
     * @return list<array{category: string, items: list<string>}>
     */
    protected function parseSections(string $body): array
    {
        preg_match_all('/^### (.+)$/m', $body, $headings, PREG_OFFSET_CAPTURE);

        $sections = [];
        $count = count($headings[0]);

        for ($index = 0; $index < $count; $index++) {
            $category = trim($headings[1][$index][0]);

            if ($this->isInternalSection($category)) {
                continue;
            }

            $start = $headings[0][$index][1] + strlen($headings[0][$index][0]);
            $end = $index + 1 < $count ? $headings[0][$index + 1][1] : strlen($body);

            $items = array_values(array_map($this->withoutReferences(...), array_filter(
                $this->parseItems(substr($body, $start, $end - $start)),
                fn (string $item): bool => ! $this->isInternalItem($item),
            )));

            if ($items === []) {
                continue;
            }

            $sections[] = [
                'category' => $this->withoutReferences($this->withoutServerNotes($category, keepSwitches: false)),
                'items' => $items,
            ];
        }

        return $sections;
    }

    /**
     * A top-level `- ` line opens a bullet. An indented line — a wrapped
     * continuation, a nested `- ` sub-bullet, or an indented paragraph after
     * a blank line — is appended to it. Anything else at column 0 (a
     * blockquote, a paragraph) closes it.
     *
     * @return list<string>
     */
    protected function parseItems(string $sectionBody): array
    {
        $items = [];
        // The open bullet, cut at each nested sub-bullet.
        $current = [];

        foreach (explode("\n", $sectionBody) as $line) {
            if (preg_match('/^- (.*)$/u', $line, $match) === 1) {
                $items[] = $this->joinSegments($current);
                $current = [trim($match[1])];

                continue;
            }

            if (trim($line) === '') {
                continue;
            }

            if ($current !== [] && preg_match('/^\s+([-*] )?(.*)$/u', $line, $match) === 1) {
                $continuation = trim($match[2]);

                if ($match[1] !== '') {
                    $current[] = $continuation;
                } elseif ($continuation !== '') {
                    $last = array_key_last($current);
                    $current[$last] = trim($current[$last].' '.$continuation);
                }

                continue;
            }

            $items[] = $this->joinSegments($current);
            $current = [];
        }

        $items[] = $this->joinSegments($current);

        return array_values(array_filter($items, fn (string $item): bool => $item !== ''));
    }

    /**
     * The bullet and its sub-bullets as one text, without the sub-bullets that
     * talk about the server. The bullet's own text is judged by the caller.
     *
     * @param  list<string>  $segments
     */
    protected function joinSegments(array $segments): string
    {
        $shown = array_filter(
            array_map(fn (string $segment): string => $this->withoutServerNotes($segment), $segments),
            fn (string $segment, int $index): bool => $segment !== ''
                && ($index === 0 || preg_match(self::TECHNICAL_MARKERS, $segment) !== 1),
            ARRAY_FILTER_USE_BOTH,
        );

        return implode(' ', $shown);
    }

    /**
     * Drops the parentheses that are server notes, before the bullet is judged:
     * what is left of it decides whether it is technical. A parenthesis naming
     * an `*_ENABLED` switch stays in a bullet, so that the whole bullet is hidden;
     * a heading hides nothing by itself and loses that one too.
     */
    protected function withoutServerNotes(string $text, bool $keepSwitches = true): string
    {
        return (string) preg_replace_callback(
            '/ ?\\([^()]*\\)/u',
            fn (array $match): string => preg_match(self::SERVER_NOTE, $match[0]) === 1
                && ! ($keepSwitches && str_contains($match[0], '_ENABLED')) ? '' : $match[0],
            $text,
        );
    }

    protected function isInternalSection(string $category): bool
    {
        $normalized = mb_strtolower($category);

        foreach (self::INTERNAL_SECTION_PREFIXES as $prefix) {
            if (preg_match('/^'.preg_quote($prefix, '/').'(?![\p{L}\p{N}])/u', $normalized) === 1) {
                return true;
            }
        }

        return false;
    }

    protected function isInternalItem(string $item): bool
    {
        $labels = implode('|', array_map(
            fn (string $label): string => preg_quote($label, '/'),
            self::INTERNAL_ITEM_LABELS,
        ));

        return preg_match('/^(?:\*\*)?(?:'.$labels.')(?:\*\*)?\s*[:.]/iu', $item) === 1
            || preg_match(self::TECHNICAL_MARKERS, $item) === 1;
    }

    /**
     * Cuts the internal fragments out of a bullet: identifiers that stand apart
     * (alone in brackets, or closing a clause after a comma — in the middle of a
     * sentence they stay, or the sentence would break), the references inside a
     * parenthesis (the rest of it stays), and a trailing «; seguimento da #404»
     * outside one.
     */
    protected function withoutReferences(string $item): string
    {
        $item = (string) preg_replace('/ ?\\('.self::IDENTIFIER.'(?:(?:, | e )'.self::IDENTIFIER.')*\\)/u', '', $item);
        $item = (string) preg_replace('/, '.self::IDENTIFIER.'(?=[.;:)]|$)/u', '', $item);

        $item = (string) preg_replace_callback(
            '/ ?\\(([^()]*)\\)/u',
            function (array $match): string {
                $content = $this->parenthesisWithoutReferences($match[1]);

                if ($content === $match[1]) {
                    return $match[0];
                }

                return $content === '' ? '' : ' ('.$content.')';
            },
            $item,
        );

        // A named reference only leaves a sentence when something sets it apart
        // («; issue #214», «, seguimento da PR #404»): «Substitui a PR #170»
        // stays whole rather than becoming «Substitui a».
        $item = (string) preg_replace(
            '/(?:[;,] '.self::REFERENCE_LEAD.'| (?:ver|vide|(?:seguimento|continuação|decisão) (?:d[ao]|n[ao])) )'
                .self::NAMED_REFERENCE.'(?=[.;,]|$)/u',
            '',
            $item,
        );

        return (string) preg_replace(
            '/(?<!PR|PRs|issue|issues| e)[;,]? '.self::REFERENCE_LEAD.self::REFERENCE.'(?=[.;,]|$)/u',
            '',
            $item,
        );
    }

    /**
     * What a parenthesis says once its references are out. A part that was only
     * a reference («ver #481», «DEC-RESP-…-C e -D») goes whole, and so does a
     * lone batch code such as `B2`. Untouched text comes back as it was. A
     * pull request or issue that is part of a sentence («da issue #199») takes
     * the whole parenthesis with it.
     */
    protected function parenthesisWithoutReferences(string $content): string
    {
        $onlyReference = '/^\s*'.self::REFERENCE_LEAD.self::REFERENCE.'(?:(?: e | ?\/ ?)(?:'.self::REFERENCE.'|-[A-Z]))*\s*$/u';

        $withoutLead = (string) preg_replace('/(?:ver|vide|(?:seguimento|continuação|decisão) (?:d[ao]|n[ao])) (?=PR|[Ii]ssue)/u', '', $content);

        if (preg_match('/(?<!\p{L})(?:a|o|as|os|da|do|das|dos|na|no|nas|nos|à|ao|pela|pelo) '.self::NAMED_REFERENCE.'/iu', $withoutLead) === 1) {
            return '';
        }

        $unnamed = (string) preg_replace('/ ?'.self::REFERENCE_LEAD.self::NAMED_REFERENCE.'/u', '', $content);
        $clauses = [];

        foreach (explode(';', $unnamed) as $clause) {
            $parts = [];

            foreach (explode(',', $clause) as $part) {
                if (trim($part) !== '' && preg_match($onlyReference, $part) !== 1) {
                    $parts[] = (string) preg_replace('/ ?'.self::REFERENCE_LEAD.self::REFERENCE.'/u', '', $part);
                }
            }

            if ($parts !== []) {
                $clauses[] = implode(',', $parts);
            }
        }

        $kept = implode(';', $clauses);

        if (preg_match('/^\s*B\d+\s*$/u', $kept) === 1) {
            return '';
        }

        return $kept === $content ? $content : trim($kept, ' ,');
    }
}
