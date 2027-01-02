<?php

namespace App\Services\Progress\Ai\Results;

/**
 * Everything that may be SAID about the student, as a closed list.
 *
 * The engine picks a template, a subject and the facts it rests on; the
 * application checks the three against each other and writes the sentence. No
 * sentence about the student is ever the engine's, so there is no cause,
 * judgement, forecast or wrong figure for it to write.
 */
enum ClaimTemplate: string
{
    case Strength = 'ponto_forte';
    case Progressed = 'progrediu';
    case Declined = 'desceu';
    case Consolidate = 'convem_consolidar';
    case Confirm = 'convem_confirmar';
    case Irregular = 'percurso_irregular';
    case Stable = 'estavel';
    case Persisting = 'dificuldade_mantida';
    case Extend = 'pode_aprofundar';

    /** What the cited facts have to show, said to the engine. */
    public function rule(): string
    {
        return match ($this) {
            self::Strength => 'o facto do resultado mais recente do assunto está citado e está no nível positivo',
            self::Progressed => 'um facto citado mostra uma subida do assunto, e nenhum facto do assunto mostra descida',
            self::Declined => 'um facto citado mostra uma descida do assunto, e nenhum facto do assunto mostra subida',
            self::Consolidate => 'o facto do resultado mais recente do assunto está citado e está abaixo do nível positivo',
            self::Confirm => 'um facto citado dá um resultado do assunto',
            self::Irregular => 'um facto citado diz que o percurso é variável e os factos do assunto mostram uma subida e uma descida',
            self::Stable => 'um facto citado diz que há estabilidade',
            self::Persisting => 'um facto citado diz que o assunto está abaixo do nível positivo em momentos seguidos',
            self::Extend => 'o facto do resultado mais recente do assunto está citado, está no nível positivo e nenhum facto do assunto mostra descida',
        };
    }

    /** The sentence, written by the application. */
    public function sentence(string $subject): string
    {
        return $subject.': '.match ($this) {
            self::Strength => 'o resultado mais recente está no nível positivo.',
            // Completed by the application with how far and between which moments.
            self::Progressed => 'os resultados subiram entre momentos comparáveis.',
            self::Declined => 'os resultados desceram entre momentos comparáveis.',
            self::Consolidate => 'convém consolidar.',
            self::Confirm => 'convém confirmar com nova evidência.',
            self::Irregular => 'o percurso é irregular, sem um sentido único.',
            self::Stable => 'os resultados têm-se mantido estáveis.',
            self::Persisting => 'o resultado mantém-se abaixo do nível positivo em momentos seguidos.',
            self::Extend => 'há base para propor aprofundamento.',
        };
    }

    /**
     * Whether these facts, all about this subject, bear the template out.
     *
     * @param  list<string>  $factIds
     */
    public function holds(string $subject, array $factIds, ResultsEvidence $evidence): bool
    {
        $cited = [];

        foreach ($factIds as $id) {
            $fact = $evidence->meta[$id] ?? null;

            if ($fact === null || $fact['subject'] !== $subject) {
                return false;
            }

            $cited[] = $fact;
        }

        if ($cited === []) {
            return false;
        }

        $shows = fn (string $direction): bool => in_array($direction, array_column($cited, 'direction'), true);

        // A reading of where the subject stands now has to cite the fact that says so.
        $current = in_array($evidence->latestFact($subject), $factIds, true) ? $evidence->latestSide($subject) : null;

        return match ($this) {
            self::Strength => $current === 'positive',
            self::Progressed => $shows('up') && ! $evidence->fell($subject),
            self::Declined => $shows('down') && ! $evidence->rose($subject),
            self::Consolidate => $current === 'negative',
            self::Confirm => array_filter(array_column($cited, 'side')) !== [],
            // A rise followed by a pause is still a rise: irregular takes both a rise and a fall.
            self::Irregular => $shows('variable') && $evidence->rose($subject) && $evidence->fell($subject),
            self::Stable => $shows('stable'),
            self::Persisting => in_array('persistent', array_column($cited, 'kind'), true),
            self::Extend => $current === 'positive' && ! $evidence->fell($subject),
        };
    }
}
