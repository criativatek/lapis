<?php

namespace App\Services\Progress\Ai\Results;

use Closure;

/**
 * What is known about one student's assessment results, as numbered facts.
 *
 * TWO VOCABULARIES, ON PURPOSE. Facts and limitations are written with neutral
 * references («Momento 2», «Domínio 1», «Aprendizagem 3», «Elemento 4») wherever
 * the real name was typed by a teacher. That is the only form that may leave the
 * application. `reveal()` puts the real names back, here, for the teacher who
 * wrote them — nothing outside this process ever sees the map.
 */
final readonly class ResultsEvidence
{
    /**
     * What is never read, said to the teacher. NOT SENT: naming to an engine
     * what was left out would be inviting it to guess about it.
     */
    public const SCOPE_NOTE = 'Só são analisados resultados de avaliação: não entram registos, medidas, intervenções, observações nem autoavaliação.';

    /**
     * A WELL-FORMED reference and nothing more: «Momento 2», or an enumeration
     * after a plural («momentos 1, 2 e 3»). Whatever else a sentence says about
     * numbers stays a figure, and is checked as one.
     */
    private const REFERENCES = '/\b(?:(?:momentos|dom[ií]nios|aprendizagens|elementos)\s+\d+(?:\s*,\s*\d+)*\s+e\s+\d+(?!\d|[,.]\d|\s*(?:%|pontos|por cento|em cem|valores))|(?:momento|dom[ií]nio|aprendizagem|elemento)\s+\d+(?!\d|[,.]\d|\s*%))/iu';

    private const KINDS = ['mom' => 'Momento', 'dom' => 'Domínio', 'apr' => 'Aprendizagem', 'ele' => 'Elemento'];

    /**
     * @param  array<string, string>  $facts  «F1» => neutral sentence
     * @param  list<string>  $limitations  neutral sentences
     * @param  array<string, string>  $references  neutral reference => the name on screen
     * @param  list<array{reference: string, title: string, type: string, applied_on: string, result: string|null}>  $elements
     * @param  bool  $filtered  the teacher restricted the periods or domains
     * @param  string  $scope  what was chosen, in the teacher's words; never sent
     * @param  array{elements: list<array<string, mixed>>, domains: list<array<string, mixed>>, learnings: list<array<string, mixed>>}  $table  the checkable evidence; never sent
     * @param  array<string, list<string>>  $sources  fact id => element ulids; never sent
     * @param  bool  $oscillates  the elements go up and down: nothing is «continuous»
     * @param  string  $selection  a fingerprint of the choice; never sent
     * @param  list<string>  $learningKeys  the choice of learnings that was obeyed; never sent
     * @param  list<string>  $oscillating  the subjects whose own figures go up and down; never sent
     * @param  array<string, array{kind: string, subject: string, side: string|null, direction: string|null, moment: int|null, from?: int, points?: string, value?: string, level?: int|null, level_name?: string|null, single?: string, partial?: bool, comparable?: bool}>  $meta  what each fact is about; never sent
     * @param  list<string>  $stale  the subjects with no result at the most recent moment
     */
    public function __construct(
        public ?string $subject,
        public ?string $gradeLevel,
        public array $facts,
        public array $limitations,
        public array $references,
        public array $elements,
        public int $elementsWithResult,
        public int $comparableMoments,
        public bool $filtered = false,
        public string $scope = '',
        public array $table = ['elements' => [], 'domains' => [], 'learnings' => []],
        public array $sources = [],
        public bool $oscillates = false,
        public string $selection = '',
        public array $learningKeys = [],
        public array $meta = [],
        public array $oscillating = [],
        public array $stale = [],
    ) {}

    /** A subject's comparable results, moment by moment, read into the pedagogical categories. */
    public function trajectory(string $subject): LearningTrajectory
    {
        $points = [];

        foreach ($this->meta as $fact) {
            if ($fact['subject'] === $subject && $fact['kind'] === 'value' && isset($fact['value']) && ($fact['comparable'] ?? true)) {
                $points[] = [
                    'moment' => (int) ($fact['moment'] ?? 0),
                    'value' => (string) $fact['value'],
                    'negative' => $fact['side'] === null ? null : $fact['side'] === 'negative',
                    'level' => $fact['level'] ?? null,
                    'level_name' => $fact['level_name'] ?? null,
                    'partial' => (bool) ($fact['partial'] ?? false),
                ];
            }
        }

        usort($points, fn (array $first, array $second): int => $first['moment'] <=> $second['moment']);

        return new LearningTrajectory($points, in_array($subject, $this->stale, true));
    }

    /** @return list<string> the facts that give each result of a subject */
    public function valueFacts(string $subject): array
    {
        return array_keys(array_filter($this->meta, fn (array $fact): bool => $fact['subject'] === $subject && $fact['kind'] === 'value'));
    }

    /** @return list<string> every subject some fact is about */
    public function subjects(): array
    {
        return array_values(array_unique(array_column($this->meta, 'subject')));
    }

    /** The side of the positive level of the MOST RECENT result of a subject, or null when it cannot be told. */
    public function latestSide(string $subject): ?string
    {
        $side = null;
        $latest = -1;

        foreach ($this->meta as $fact) {
            if ($fact['subject'] === $subject && $fact['kind'] === 'value' && ($fact['moment'] ?? 0) > $latest) {
                $latest = $fact['moment'] ?? 0;
                $side = $fact['side'];
            }
        }

        return $side;
    }

    /** The fact that gives the MOST RECENT result of a subject, or null. */
    public function latestFact(string $subject): ?string
    {
        $found = null;
        $latest = -1;

        foreach ($this->meta as $id => $fact) {
            if ($fact['subject'] === $subject && $fact['kind'] === 'value' && ($fact['moment'] ?? 0) > $latest) {
                $latest = $fact['moment'] ?? 0;
                $found = $id;
            }
        }

        return $found;
    }

    /** The most recent moment of the reading that has a result of a line. */
    public function latestMoment(): int
    {
        $moments = array_column(array_filter($this->meta, fn (array $fact): bool => $fact['kind'] === 'value' && ! isset($fact['single'])), 'moment');

        return $moments === [] ? 0 : (int) max($moments);
    }

    /**
     * Whether a subject is one element, or one learning of one element, from a moment before the
     * most recent one: what it shows is no longer the present.
     *
     * @param  list<string>  $kinds  'element', 'learning'
     */
    public function isPast(string $subject, array $kinds = ['element', 'learning']): bool
    {
        foreach ($this->meta as $fact) {
            if ($fact['subject'] === $subject && in_array($fact['single'] ?? null, $kinds, true)) {
                return (int) ($fact['moment'] ?? 0) < $this->latestMoment();
            }
        }

        return false;
    }

    /**
     * Below the positive level at the most recent result, or in regression. A fall that stayed at the
     * positive level, or was recovered from, is not a current difficulty.
     */
    public function inDifficulty(string $subject): bool
    {
        return ! $this->isPast($subject, ['element'])
            && ($this->latestSide($subject) === 'negative' || $this->trajectory($subject)->regression());
    }

    /** @return list<string> the facts that give each step of a subject's line */
    public function movementFacts(string $subject): array
    {
        return array_keys(array_filter($this->meta, fn (array $fact): bool => $fact['subject'] === $subject && $fact['kind'] === 'movement'));
    }

    /** Whether this subject's own figures go up and down. */
    public function oscillatesFor(string $subject): bool
    {
        return in_array($subject, $this->oscillating, true);
    }

    /** Whether any fact shows this subject going up. */
    public function rose(string $subject): bool
    {
        return array_filter($this->meta, fn (array $fact): bool => $fact['subject'] === $subject && $fact['direction'] === 'up') !== [];
    }

    /** Whether any fact shows this subject going down. */
    public function fell(string $subject): bool
    {
        return array_filter($this->meta, fn (array $fact): bool => $fact['subject'] === $subject && $fact['direction'] === 'down') !== [];
    }

    /** One element with a result is enough for a descriptive reading. */
    public function hasEvidence(): bool
    {
        return $this->elementsWithResult > 0;
    }

    /** Progress and regressions need two moments that may be compared. */
    public function allowsProgress(): bool
    {
        return $this->comparableMoments >= 2;
    }

    /** A trend needs three, the same rule the rest of the application reads. */
    public function allowsTrend(): bool
    {
        return $this->comparableMoments >= 3;
    }

    /** The class is only spoken of when a class figure is among the facts. */
    public function mentionsClass(): bool
    {
        return array_filter($this->facts, fn (string $fact): bool => str_starts_with($fact, 'Média da turma')) !== [];
    }

    /** One sentence saying how far this evidence can be read. */
    public function reach(): string
    {
        return match (true) {
            ! $this->hasEvidence() && $this->filtered => 'Não há elementos de avaliação com resultado nesta seleção.',
            ! $this->hasEvidence() => 'Ainda não há elementos de avaliação com resultado para este aluno.',
            $this->elementsWithResult === 1 => 'Há um elemento com resultado: só é possível uma leitura descritiva desse elemento.',
            $this->comparableMoments < 2 => 'Há vários elementos num só momento: é possível ver padrões, ainda não evolução.',
            $this->comparableMoments === 2 => 'Há 2 momentos comparáveis: é possível comparar, ainda não falar de tendência.',
            default => 'Há '.$this->comparableMoments.' momentos comparáveis: é possível ler a evolução.',
        };
    }

    /** What a fact is about — «Resultado global» or a domain reference — when it is about one line of results. */
    public function subjectOf(string $factId): ?string
    {
        $fact = $this->facts[$factId] ?? '';

        return preg_match('/^(?!Média|No |Elemento |Aprendizagem )(.+?)(?: no Momento \d+:|: )/u', $fact, $match) === 1 ? $match[1] : null;
    }

    /** Neutral references back to the names the teacher knows, «Momentos 1 e 3» included. */
    public function reveal(string $text): string
    {
        return $this->mapReferences($text, function (array $keys, string $written): string {
            $names = array_map(fn (string $key): string => $this->references[$key] ?? $key, $keys);

            // Nothing of the teacher's to put back (a standard domain): leave the sentence as it was written.
            if ($names === $keys) {
                return $written;
            }

            $last = (string) array_pop($names);

            return $names === [] ? $last : implode(', ', $names).' e '.$last;
        });
    }

    /** Whether the text names a «Momento», «Domínio», «Aprendizagem» or «Elemento» that does not exist here. */
    public function namesAnUnknownReference(string $text): bool
    {
        return preg_match('/\b(momentos?|dom[ií]nios?|aprendizage(m|ns)|elementos?)\s+\d+(?!\d|[,.]\d|\s*%)/iu', $this->withoutReferences($text)) === 1;
    }

    /** The text without its references, so that what is left of its numbers are figures. */
    public function withoutReferences(string $text): string
    {
        return $this->mapReferences($text, fn (): string => ' ');
    }

    /**
     * Only a reference that exists in this evidence is one: «Elemento 87» in a
     * sentence is a number nobody gave, and is treated as such.
     *
     * @param  Closure(list<string>, string): string  $replace
     */
    private function mapReferences(string $text, Closure $replace): string
    {
        $known = $this->references;

        foreach ([...array_values($this->facts), ...$this->limitations] as $sentence) {
            preg_match_all('/\b(?:Momento|Domínio|Aprendizagem|Elemento) \d+\b/u', $sentence, $found);
            $known += array_fill_keys($found[0], true);
        }

        return (string) preg_replace_callback(self::REFERENCES, function (array $match) use ($known, $replace): string {
            $kind = self::KINDS[mb_strtolower(mb_substr($match[0], 0, 3))] ?? null;
            preg_match_all('/\d+/', $match[0], $numbers);
            $keys = array_map(fn (string $number): string => $kind.' '.$number, $numbers[0]);

            foreach ($keys as $key) {
                if (! isset($known[$key])) {
                    return $match[0];
                }
            }

            return $replace($keys, $match[0]);
        }, $text);
    }

    /**
     * A step is shown to the teacher as a variation and its two values, with no judgement: whether
     * it is progress or a regression is a reading of the whole line, never of one step. The fact
     * itself, which is what travels, is left as it is.
     */
    private function onScreen(string $id, string $text): string
    {
        $step = $this->meta[$id] ?? null;

        // Nor is a repeated sense, by itself, «consistent» progress or regression.
        if ($step !== null && $step['kind'] === 'trend' && in_array($step['direction'], ['up', 'down'], true)) {
            return sprintf(
                '%s: sentido %s dos resultados por momento, ao longo de %d momentos comparáveis.',
                $step['subject'],
                $step['direction'] === 'up' ? 'ascendente' : 'descendente',
                $this->trajectory($step['subject'])->count(),
            );
        }

        if ($step === null || $step['kind'] !== 'movement') {
            return $text;
        }

        $values = [];

        foreach ($this->trajectory($step['subject'])->points as $point) {
            $values[$point['moment']] = str_replace('.', ',', $point['value']).' %';
        }

        $from = (int) ($step['from'] ?? 0);
        $to = (int) ($step['moment'] ?? 0);
        $points = str_replace('.', ',', (string) preg_replace('/\.0+$/', '', (string) ($step['points'] ?? '0')));

        if (! isset($values[$from], $values[$to])) {
            return $text;
        }

        return sprintf(
            '%s: do Momento %d para o Momento %d, %s → %s (%s).',
            $step['subject'],
            $from,
            $to,
            $values[$from],
            $values[$to],
            $step['direction'] === 'flat' ? 'sem alteração' : ($step['direction'] === 'up' ? 'mais ' : 'menos ').$points.($points === '1' ? ' ponto' : ' pontos'),
        );
    }

    /**
     * What the screen shows, with or without an answer from an engine: the
     * facts grouped by what they are about.
     *
     * @return array{table: array<string, mixed>, groups: list<array{title: string, facts: list<array{id: string, text: string, sources: list<string>}>}>, limitations: list<string>, elements: list<array{reference: string, title: string, type: string, applied_on: string, result: string|null}>, reach: string, has_evidence: bool, scope: string, selection: string}
     */
    public function forScreen(): array
    {
        // The overall line first, then one group per domain, what compares domains, elements and learnings.
        $overall = [];
        $domains = [];
        $between = [];
        $elements = [];
        $learnings = [];

        foreach ($this->facts as $id => $text) {
            $fact = ['id' => $id, 'text' => $this->reveal($this->onScreen($id, $text)), 'sources' => $this->sources[$id] ?? []];
            $subject = $this->subjectOf($id);

            match (true) {
                str_starts_with($text, 'Resultado global'), str_starts_with($text, 'Média da turma no ') => $overall[] = $fact,
                str_starts_with($text, 'Elemento ') => $elements[] = $fact,
                str_starts_with($text, 'Aprendizagem ') => $learnings[] = $fact,
                $subject !== null => $domains[$subject][] = $fact,
                preg_match('/^Média da turma em (.+?) no Momento/u', $text, $match) === 1 => $domains[$match[1]][] = $fact,
                default => $between[] = $fact,
            };
        }

        $groups = [['title' => 'Resultado global', 'facts' => $overall]];

        foreach ($domains as $domain => $facts) {
            $groups[] = ['title' => $this->reveal((string) $domain), 'facts' => $facts];
        }

        $groups[] = ['title' => 'Entre domínios', 'facts' => $between];
        $groups[] = ['title' => 'Elementos de avaliação', 'facts' => $elements];
        $groups[] = ['title' => 'Aprendizagens', 'facts' => $learnings];
        $shown = array_values(array_filter($groups, fn (array $group): bool => $group['facts'] !== []));

        return [
            'groups' => $shown,
            'limitations' => array_map($this->reveal(...), $this->limitations),
            'elements' => $this->elements,
            'table' => $this->table,
            'reach' => $this->reach(),
            'has_evidence' => $this->hasEvidence(),
            'scope' => $this->scope,
            'selection' => $this->selection,
        ];
    }
}
