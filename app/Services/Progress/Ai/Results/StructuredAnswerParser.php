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

        $withheld = 0;
        $said = [];
        $sections = [];

        foreach (AnalysisSection::cases() as $section) {
            $lines = [];

            foreach (self::items($answer[$section->value] ?? []) as $item) {
                $template = ClaimTemplate::tryFrom(self::text($item['modelo'] ?? null));
                $subject = self::text($item['sujeito'] ?? null);
                $facts = self::facts($item['fact_ids'] ?? null);
                $key = $section->value.'|'.$subject.'|'.($template->value ?? '');

                // The overall result is a figure, not something the student knows how to do.
                if ($section === AnalysisSection::CanDo && $subject === BuildResultsEvidence::OVERALL) {
                    continue;
                }

                if ($template === null || ! in_array($template, $section->templates(), true)
                    || ! $template->holds($subject, $facts, $evidence) || isset($said[$key])
                    || count($lines) >= AnalysisSection::MAX_CLAIMS) {
                    $withheld++;

                    continue;
                }

                $said[$key] = true;
                $lines[] = ['subject' => $subject, 'template' => $template, 'facts' => $facts];
            }

            $sections[$section->value] = $lines;
        }

        $strategies = [];

        foreach (self::items($answer['estrategias'] ?? []) as $item) {
            $strategy = self::strategy($item, $evidence);

            // The same proposal twice is one proposal.
            $same = $strategy === null ? null : mb_strtolower($strategy['subject'].'|'.$strategy['aim'].'|'.$strategy['activity']);

            if ($strategy === null || isset($said[$same]) || count($strategies) >= self::MAX_STRATEGIES) {
                $withheld++;

                continue;
            }

            $said[$same] = true;
            $strategies[] = $strategy;
        }

        if (array_merge(...array_values($sections)) === [] && $strategies === []) {
            return null;
        }

        return new IndividualResultsAnalysis($sections, $strategies, $withheld);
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
