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
 * - bullets that name an environment variable or a configuration key;
 * - a section left with no bullet, and a release left with no section.
 *
 * Internal references in parentheses — pull requests and decision numbers,
 * `(#493)`, `(D-6)` — are dropped from what is shown; the file keeps them.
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
     * the teacher: `LAPIS_*`, `*_ENABLED`, `config(…)`, `*_enabled`.
     */
    protected const TECHNICAL_MARKERS = '/\bLAPIS_[A-Z]|[A-Z]_ENABLED\b|\bconfig\(|[a-z]_enabled\b/u';

    /** One internal reference: `#493`, `D-6`, `DR-5`, `DT-16`, `D1`, `13.2`. */
    protected const REFERENCE = '(?:#\d+|D[RT]?-\d+|D\d+|13\.\d+)';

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
        $current = null;

        foreach (explode("\n", $sectionBody) as $line) {
            if (preg_match('/^- (.*)$/u', $line, $match) === 1) {
                if ($current !== null) {
                    $items[] = $current;
                }

                $current = trim($match[1]);

                continue;
            }

            if (trim($line) === '') {
                continue;
            }

            if ($current !== null && preg_match('/^\s+(?:[-*] )?(.*)$/u', $line, $match) === 1) {
                $continuation = trim($match[1]);

                if ($continuation !== '') {
                    $current = $current === '' ? $continuation : $current.' '.$continuation;
                }

                continue;
            }

            if ($current !== null) {
                $items[] = $current;
                $current = null;
            }
        }

        if ($current !== null) {
            $items[] = $current;
        }

        return array_values(array_filter($items, fn (string $item): bool => $item !== ''));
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
     * Drops a parenthesis made only of internal references, with the space
     * before it. A parenthesis that says anything else stays as written.
     */
    protected function withoutReferences(string $item): string
    {
        return (string) preg_replace('/ \((?:'.self::REFERENCE.')(?:(?:, | e )'.self::REFERENCE.')*\)/u', '', $item);
    }
}
