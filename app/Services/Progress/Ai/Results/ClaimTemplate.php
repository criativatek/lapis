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
            self::Strength => 'o resultado mais recente do assunto está no nível positivo',
            self::Progressed => 'um facto citado mostra uma subida do assunto, e nenhum facto do assunto mostra descida',
            self::Consolidate => 'o resultado mais recente do assunto está abaixo do nível positivo',
            self::Confirm => 'um facto citado dá um resultado do assunto',
            self::Irregular => 'um facto citado diz que o percurso é variável',
            self::Stable => 'um facto citado diz que há estabilidade',
            self::Persisting => 'um facto citado diz que o assunto está abaixo do nível positivo em momentos seguidos',
            self::Extend => 'o resultado mais recente do assunto está no nível positivo e nenhum facto do assunto mostra descida',
        };
    }

    /** The sentence, written by the application. */
    public function sentence(string $subject): string
    {
        return $subject.': '.match ($this) {
            self::Strength => 'o resultado mais recente está no nível positivo.',
            self::Progressed => 'os resultados subiram entre momentos comparáveis.',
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

        return match ($this) {
            self::Strength => $evidence->latestSide($subject) === 'positive',
            self::Progressed => $shows('up') && ! $evidence->fell($subject),
            self::Consolidate => $evidence->latestSide($subject) === 'negative',
            self::Confirm => array_filter(array_column($cited, 'side')) !== [],
            self::Irregular => $shows('variable'),
            self::Stable => $shows('stable'),
            self::Persisting => in_array('persistent', array_column($cited, 'kind'), true),
            self::Extend => $evidence->latestSide($subject) === 'positive' && ! $evidence->fell($subject),
        };
    }
}
