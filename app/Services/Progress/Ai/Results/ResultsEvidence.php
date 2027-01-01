<?php

namespace App\Services\Progress\Ai\Results;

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
     * «Momento 2», «momentos 1 e 3», «Elemento 4»: numbers that name something,
     * not figures. A number followed by a decimal or a percent sign is a figure
     * and is never taken as part of the list.
     */
    public const REFERENCES = '/\b(?:momentos?|dom[ií]nios?|aprendizage(?:m|ns)|elementos?)\s+\d+(?!\d|[,.]\d|\s*%)(?:\s*(?:,|\be\b)\s*\d+(?!\d|[,.]\d|\s*%))*/iu';

    /**
     * @param  array<string, string>  $facts  «F1» => neutral sentence
     * @param  list<string>  $limitations  neutral sentences
     * @param  array<string, string>  $references  neutral reference => the name on screen
     * @param  list<array{reference: string, title: string, type: string, applied_on: string, result: string|null}>  $elements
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
    ) {}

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

    /** One sentence saying how far this evidence can be read. */
    public function reach(): string
    {
        return match (true) {
            ! $this->hasEvidence() => 'Ainda não há elementos de avaliação com resultado para este aluno.',
            $this->elementsWithResult === 1 => 'Há um elemento com resultado: só é possível uma leitura descritiva desse elemento.',
            $this->comparableMoments < 2 => 'Há vários elementos num só momento: é possível ver padrões, ainda não evolução.',
            $this->comparableMoments === 2 => 'Há 2 momentos comparáveis: é possível comparar, ainda não falar de tendência.',
            default => 'Há '.$this->comparableMoments.' momentos comparáveis: é possível ler a evolução.',
        };
    }

    /** Neutral references back to the names the teacher knows, «Momentos 1 e 3» included. */
    public function reveal(string $text): string
    {
        return (string) preg_replace_callback(self::REFERENCES, function (array $match): string {
            $kind = ['mom' => 'Momento', 'dom' => 'Domínio', 'apr' => 'Aprendizagem'][mb_strtolower(mb_substr($match[0], 0, 3))] ?? null;

            if ($kind === null) {
                return $match[0];
            }

            preg_match_all('/\d+/', $match[0], $numbers);
            $names = [];

            foreach ($numbers[0] as $number) {
                $reference = $kind.' '.$number;

                // A standard domain kept its own name: a number nobody assigned stays as written.
                if (! isset($this->references[$reference])) {
                    return $match[0];
                }

                $names[] = $this->references[$reference];
            }

            $last = array_pop($names);

            return $names === [] ? (string) $last : implode(', ', $names).' e '.$last;
        }, $text);
    }

    /**
     * What the screen shows, with or without an answer from an engine.
     *
     * @return array{facts: list<array{id: string, text: string}>, limitations: list<string>, elements: list<array{reference: string, title: string, type: string, applied_on: string, result: string|null}>, reach: string}
     */
    public function forScreen(): array
    {
        $facts = [];

        foreach ($this->facts as $id => $text) {
            $facts[] = ['id' => $id, 'text' => $this->reveal($text)];
        }

        return [
            'facts' => $facts,
            'limitations' => array_map($this->reveal(...), $this->limitations),
            'elements' => $this->elements,
            'reach' => $this->reach(),
        ];
    }
}
