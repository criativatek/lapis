<?php

namespace App\Services\Progress\Ai\Results;

use App\Models\InstrumentItem;
use Illuminate\Support\Str;

/**
 * Whether the «Conteúdo ou aprendizagem» line of a question says something about
 * learning, or is a label an import (or a numbering habit) put there.
 *
 * A REFUSAL, NEVER A REWRITE. What is not a designation is simply not read as a
 * learning; the question stays in the evidence table with whatever it says.
 */
final class LearningDesignation
{
    /** «Item 1», «Q3», «Pergunta 2», «Grupo II», «1.2», «a)»: numbering, not content. */
    private const NUMBERING = '/^(?:(?:item|q|quest[aã]o|pergunta|exerc[ií]cio|al[ií]nea|crit[eé]rio|grupo|parte|sec[cç][aã]o)\s*\.?\s*(?:\d+(?:\.\d+)*|[ivxl]+|[a-z])?|\d+(?:\.\d+)*\s*[a-z]?|[a-z]|[ivxl]+)\s*[.)\-:]?$/iu';

    /** What a whole-element import writes where a question should be. */
    private const WHOLE_ELEMENT = ['resultado global', 'classificação global', 'classificação', 'total', 'nota', 'nota final'];

    /**
     * The designation to read, or null.
     *
     * @param  bool  $questionText  the element came from an export whose labels are the text of each question
     */
    public static function of(InstrumentItem $item, ?string $groupName, bool $questionText = false): ?string
    {
        $label = trim((string) preg_replace('/\s+/u', ' ', (string) $item->label));
        $key = self::key($label);

        if ($label === ''
            || $key === self::key((string) $item->code)
            || $key === self::key((string) $groupName)
            || $key === self::key((string) $item->source_group_label)
            || in_array($key, self::WHOLE_ELEMENT, true)
            || preg_match(self::NUMBERING, $label) === 1) {
            return null;
        }

        // In such an export only what still LOOKS like the question is left out (it ends in «?» or «…»,
        // or opens with the option's letter): a teacher who replaced it wrote content.
        if ($questionText && preg_match('/(\?|…|\.\.\.)$|^[a-z0-9]{1,3}[.)]\s/iu', $label) === 1) {
            return null;
        }

        return $label;
    }

    /** How two spellings of one designation are told to be the same WRITING. */
    public static function key(string $label): string
    {
        return Str::lower(trim((string) preg_replace('/\s+/u', ' ', $label)));
    }
}
