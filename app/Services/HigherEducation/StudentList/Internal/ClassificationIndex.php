<?php

namespace App\Services\HigherEducation\StudentList\Internal;

use App\Services\HigherEducation\StudentList\StudentListNormalizer;

/**
 * Índices por número, nome e número sem zeros à esquerda, para o classificador
 * não ser quadrático (uso interno).
 */
final class ClassificationIndex
{
    /** @var array<string, list<ListEntry>> */
    public array $entriesByNumber = [];

    /** @var array<string, list<ListEntry>> */
    public array $entriesByName = [];

    /** @var array<string, list<ListEntry>> */
    public array $entriesByCore = [];

    /** @var array<string, list<KnownStudent>> */
    public array $knownByNumber = [];

    /** @var array<string, list<KnownStudent>> */
    public array $knownByName = [];

    /** @var array<string, list<KnownStudent>> */
    public array $knownByCore = [];

    /**
     * @param  list<ListEntry>  $entries
     * @param  list<KnownStudent>  $enrolled
     * @param  list<KnownStudent>  $records
     */
    public function __construct(array $entries, public readonly array $enrolled, public readonly array $records, StudentListNormalizer $normalizer)
    {
        foreach ($entries as $entry) {
            if (! $entry->isValid()) {
                continue;
            }
            $this->entriesByName[$entry->nameKey][] = $entry;
            if ($entry->hasNumber()) {
                $this->entriesByNumber[$entry->numberKey][] = $entry;
                $this->entriesByCore[$normalizer->numberCore($entry->numberKey)][] = $entry;
            }
        }
        foreach ([...$enrolled, ...$records] as $known) {
            $this->knownByName[$known->nameKey][] = $known;
            if ($known->hasNumber()) {
                $this->knownByNumber[$known->numberKey][] = $known;
                $this->knownByCore[$normalizer->numberCore($known->numberKey)][] = $known;
            }
        }
    }
}
