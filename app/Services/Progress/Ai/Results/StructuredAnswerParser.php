<?php

namespace App\Services\Progress\Ai\Results;

/**
 * Reads the engine's answer, which is data and not prose.
 *
 * A claim that the facts do not bear out is dropped and counted; a field the
 * application does not ask for is never read, so nothing written into one can
 * reach the screen. An answer that is not the expected object is refused whole.
 */
final class StructuredAnswerParser
{
    public const MAX_STRATEGIES = 3;

    public const NEXT_OBSERVATION = [
        'proxima_aula' => 'Na próxima aula',
        'proximo_elemento' => 'No próximo elemento de avaliação',
        'data_a_escolher' => 'Numa data a escolher pelo professor',
    ];

    /** The free fields of a suggestion; objective and activity are required. */
    private const FIELDS = [
        'objetivo' => 'aim',
        'atividade' => 'activity',
        'diferenciacao' => 'differentiation',
        'recursos' => 'resources',
        'verificacao' => 'check',
    ];

    public static function parse(string $text, ResultsEvidence $evidence): ?IndividualResultsAnalysis
    {
        // A fenced block around the object («```json») is not part of it.
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        $answer = $start === false || $end === false ? null : json_decode(substr($text, $start, $end - $start + 1), true);

        if (! is_array($answer)) {
            return null;
        }

        $said = [];
        $sections = [];
        // What was refused, by what it would have said: a conclusion already on screen elsewhere is
        // not «without basis», and the ceiling of a section is a ceiling, not a lack of basis.
        $unfounded = [];
        $over = [];
        $visible = [];

        // First what holds, section by section; the ceilings only afterwards, so that an action the
        // engine put low in the synthesis still reaches its section before the synthesis is cut.
        foreach (AnalysisSection::cases() as $section) {
            $lines = [];

            foreach (self::items($answer[$section->value] ?? []) as $item) {
                $template = ClaimTemplate::tryFrom(self::text($item['modelo'] ?? null));
                $subject = self::text($item['sujeito'] ?? null);
                $facts = self::facts($item['fact_ids'] ?? null);
                $claim = ($template->value ?? '').'|'.$subject;

                if ($template === null || ! in_array($template, $section->templates(), true)
                    || ! $section->admits($template, $subject, $evidence)
                    || ! $template->holds($subject, $facts, $evidence)
                    || isset($said[$section->value.'|'.$claim])) {
                    $unfounded[] = $claim;

                    continue;
                }

                $said[$section->value.'|'.$claim] = true;
                $lines[] = ['subject' => $subject, 'template' => $template, 'facts' => $facts];
            }

            $sections[$section->value] = $lines;
        }

        // A conclusion to act on that the engine put only in the synthesis goes to its section too.
        foreach ($sections[AnalysisSection::Synthesis->value] as $line) {
            foreach ([AnalysisSection::Progress, AnalysisSection::Consolidate] as $section) {
                $key = $section->value.'|'.$line['template']->value.'|'.$line['subject'];

                if (in_array($line['template'], $section->templates(), true) && ! isset($said[$key])) {
                    $said[$key] = true;
                    $sections[$section->value][] = $line;
                }
            }
        }

        foreach (AnalysisSection::cases() as $section) {
            [$sections[$section->value], $cut] = self::withinCeiling($section, $sections[$section->value], $evidence);

            foreach ($sections[$section->value] as $line) {
                $visible[$line['template']->value.'|'.$line['subject']] = true;
            }

            foreach ($cut as $line) {
                $over[] = $line['template']->value.'|'.$line['subject'];
            }
        }

        $strategies = [];
        $refused = 0;
        $extra = 0;

        foreach (self::items($answer['estrategias'] ?? []) as $item) {
            $strategy = self::strategy($item, $evidence);

            if ($strategy === null) {
                $refused++;

                continue;
            }

            // The same proposal twice is one proposal, and it is on screen.
            $same = mb_strtolower($strategy['subject'].'|'.$strategy['aim'].'|'.$strategy['activity']);

            if (isset($said[$same])) {
                continue;
            }

            if (count($strategies) >= self::MAX_STRATEGIES) {
                $extra++;

                continue;
            }

            $said[$same] = true;
            $strategies[] = $strategy;
        }

        if (array_merge(...array_values($sections)) === [] && $strategies === []) {
            return null;
        }

        $notShown = fn (array $keys): int => count(array_filter($keys, fn (string $key): bool => ! isset($visible[$key])));

        return new IndividualResultsAnalysis($sections, $strategies, $notShown($unfounded) + $refused, $notShown($over) + $extra);
    }

    /**
     * Three per section. In «O que consolidar» a subject in difficulty does not take one of the
     * three — no difficulty is left out for want of room — and everything else does.
     *
     * @param  list<array{subject: string, template: ClaimTemplate, facts: list<string>}>  $lines
     * @return array{list<array{subject: string, template: ClaimTemplate, facts: list<string>}>, list<array{subject: string, template: ClaimTemplate, facts: list<string>}>} shown, cut
     */
    private static function withinCeiling(AnalysisSection $section, array $lines, ResultsEvidence $evidence): array
    {
        $shown = [];
        $cut = [];
        // Subjects, not entries: movement and action about one subject are one line on screen.
        $places = [];

        foreach ($lines as $line) {
            $subject = $line['subject'];
            $free = $section === AnalysisSection::Consolidate && $evidence->inDifficulty($subject);
            $place = $section === AnalysisSection::Consolidate ? $subject : $line['template']->value.'|'.$subject;

            if (! $free && ! isset($places[$place]) && count($places) >= AnalysisSection::MAX_CLAIMS) {
                $cut[] = $line;

                continue;
            }

            if (! $free) {
                $places[$place] = true;
            }

            $shown[] = $line;
        }

        return [$shown, $cut];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    private static function strategy(array $item, ResultsEvidence $evidence): ?array
    {
        $subject = self::text($item['sujeito'] ?? null);
        $facts = self::facts($item['fact_ids'] ?? null);

        // Bound to facts about what it is meant to work on.
        if ($facts === [] || array_filter($facts, fn (string $id): bool => ($evidence->meta[$id]['subject'] ?? null) !== $subject) !== []) {
            return null;
        }

        $strategy = ['subject' => $subject, 'facts' => $facts];

        foreach (self::FIELDS as $field => $key) {
            $value = self::text($item[$field] ?? null);
            // A field that breaks a rule is left out on its own.
            $strategy[$key] = SuggestionGuard::allows($value) && ! $evidence->namesAnUnknownReference($value) ? $value : null;
        }

        $strategy['next'] = self::NEXT_OBSERVATION[self::text($item['nova_observacao'] ?? null)] ?? null;

        return $strategy['aim'] === null || $strategy['activity'] === null ? null : $strategy;
    }

    /** @return list<array<string, mixed>> */
    private static function items(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim((string) preg_replace('/\s+/u', ' ', $value)) : '';
    }

    /**
     * The ids cited, all of them or none: a made up one makes the claim unfounded.
     *
     * @return list<string>
     */
    private static function facts(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $ids = array_values(array_unique(array_filter($value, fn (mixed $id): bool => is_string($id) && preg_match('/^F\d+$/', $id) === 1)));

        return count($ids) === count(array_unique($value, SORT_REGULAR)) ? $ids : [];
    }
}
