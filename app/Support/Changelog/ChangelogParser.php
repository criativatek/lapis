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
 * - bullets that name a switch of the environment or a configuration key (a
 *   nested sub-bullet that does so is dropped on its own);
 * - a section left with no bullet, and a release left with no section.
 *
 * Internal references — pull requests, decision numbers and backticked
 * identifiers such as `table.column` — are cut out of what is shown, never the
 * bullet around them; the file keeps them.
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
     * the teacher. Only the shapes of a switch: `LAPIS_GRID`, a name the
     * teacher sees inside the spreadsheet, is not one.
     */
    protected const TECHNICAL_MARKERS = '/\bLAPIS_[A-Z0-9_]*_(?:ENABLED|DATE|FROM)\b|[A-Z]_ENABLED\b|\bconfig\(|[a-z]_enabled\b/u';

    /**
     * A pull request or a decision number. `D1` and `13.5` are not here: they
     * can be a domain code or a real number. `#1` neither: it takes two digits.
     */
    protected const REFERENCE = '(?<![\w-])(?:#\d{2,}|DT?-\d+|DEC-RESP-[\w-]*\w)(?![\w-])';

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
                'category' => $category,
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
            $segments,
            fn (string $segment, int $index): bool => $segment !== ''
                && ($index === 0 || preg_match(self::TECHNICAL_MARKERS, $segment) !== 1),
            ARRAY_FILTER_USE_BOTH,
        );

        return implode(' ', $shown);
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
     * sentence they stay, or the sentence would break), the clauses of a
     * parenthesis (split at `;`) that carry a reference, and a trailing
     * «; seguimento da #404» outside one.
     */
    protected function withoutReferences(string $item): string
    {
        $item = (string) preg_replace('/ ?\\('.self::IDENTIFIER.'(?:(?:, | e )'.self::IDENTIFIER.')*\\)/u', '', $item);
        $item = (string) preg_replace('/, '.self::IDENTIFIER.'(?=[.;:)]|$)/u', '', $item);

        $item = (string) preg_replace_callback(
            '/ ?\(([^()]*)\)/u',
            function (array $match): string {
                $clauses = explode(';', $match[1]);
                $kept = array_filter(
                    $clauses,
                    fn (string $clause): bool => preg_match('/'.self::REFERENCE.'/u', $clause) !== 1,
                );

                if (count($kept) === count($clauses)) {
                    return $match[0];
                }

                return $kept === [] ? '' : ' ('.trim(implode(';', $kept)).')';
            },
            $item,
        );

        return (string) preg_replace(
            '/[;,]? (?:(?:seguimento|continuação) d[ao] )?'.self::REFERENCE.'(?=[.;,]|$)/u',
            '',
            $item,
        );
    }
}
