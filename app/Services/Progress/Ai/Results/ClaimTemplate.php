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
    case Consolidated = 'consolidada';
    case Stable = 'estavel';
    case Variation = 'variacao';
    case RepeatedSense = 'sentido_repetido';
    case Indication = 'indicios_progresso';
    case Progressed = 'progresso_consistente';
    case Recovery = 'recuperacao';
    case Regression = 'regressao';
    case Consolidate = 'convem_consolidar';
    case Confirm = 'convem_confirmar';
    case Irregular = 'percurso_irregular';
    case Current = 'dificuldade_atual';
    case Persisting = 'dificuldade_mantida';
    case Isolated = 'dificuldade_pontual';
    case Extend = 'pode_aprofundar';

    /** What the cited facts have to show, said to the engine. */
    public function rule(): string
    {
        return match ($this) {
            self::Strength => 'o facto do resultado mais recente do assunto está citado e está no nível positivo',
            self::Consolidated => 'o resultado mais recente está citado e os três momentos mais recentes estão no nível positivo, sem regressão',
            self::Stable => 'um facto citado diz que há estabilidade',
            self::Variation => 'o assunto tem resultados em pelo menos dois momentos comparáveis (é só uma variação, não é um juízo)',
            self::RepeatedSense => 'os dois passos mais recentes, pelo menos, vão no mesmo sentido, sem passar para outro nível da escala',
            self::Indication => 'o último passo subiu para outro nível da escala e ainda não há segundo passo nem recuperação',
            self::Progressed => 'os dois passos mais recentes, pelo menos, são de subida, com mudança de nível na escala, e não vêm depois de uma descida de nível',
            self::Recovery => 'depois de uma descida de nível ou de um resultado abaixo do nível positivo, os resultados voltaram ao nível positivo, ou subiram de nível em dois passos seguidos',
            self::Regression => 'os dois passos mais recentes, pelo menos, são de descida, com mudança de nível na escala',
            self::Consolidate => 'o facto do resultado mais recente do assunto está citado e está abaixo do nível positivo',
            self::Confirm => 'um facto citado dá um resultado do assunto',
            self::Irregular => 'há subidas e descidas que não sustentam nenhuma das outras categorias de evolução',
            self::Current => 'o facto do resultado mais recente está citado, está abaixo do nível positivo e não há facto de momentos seguidos abaixo; um elemento ou uma aprendizagem só contam se forem do momento mais recente',
            self::Persisting => 'um facto citado diz que o assunto está abaixo do nível positivo em momentos seguidos',
            self::Isolated => 'houve um só resultado abaixo do nível positivo, entre resultados positivos, e os dois momentos mais recentes estão no nível positivo',
            self::Extend => 'o facto do resultado mais recente do assunto está citado, está no nível positivo e o último passo não é de descida',
        };
    }

    /**
     * Whether the sentence is about the subject's line over time, and so rests on all of it and is
     * written from it (`IndividualResultsAnalysis::sentence`).
     */
    public function readsTheLine(): bool
    {
        return in_array($this, [self::Consolidated, self::Variation, self::RepeatedSense, self::Indication, self::Progressed, self::Recovery, self::Regression, self::Isolated], true);
    }

    /** The sentence, written by the application; those that read the line are written with its figures. */
    public function sentence(string $subject): string
    {
        return $subject.': '.match ($this) {
            self::Strength => 'o resultado mais recente está no nível positivo.',
            self::Stable => 'os resultados têm-se mantido estáveis.',
            self::Consolidate => 'convém consolidar.',
            self::Confirm => 'convém confirmar com nova evidência.',
            self::Irregular => 'há variações nos dois sentidos, sem um sentido único.',
            self::Current => 'o resultado mais recente está abaixo do nível positivo.',
            self::Persisting => 'o resultado mantém-se abaixo do nível positivo em momentos seguidos.',
            self::Extend => 'há base para propor aprofundamento.',
            self::Consolidated => 'aprendizagem consolidada.',
            self::Variation => 'houve variação entre momentos comparáveis.',
            self::RepeatedSense => 'os resultados têm ido no mesmo sentido.',
            self::Indication => 'há indícios de progresso.',
            self::Progressed => 'progresso consistente.',
            self::Recovery => 'recuperação.',
            self::Regression => 'regressão.',
            self::Isolated => 'dificuldade pontual.',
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
        $persisting = fn (): bool => array_filter($evidence->meta, fn (array $fact): bool => $fact['subject'] === $subject && $fact['kind'] === 'persistent') !== [];

        // A reading of where the subject stands now has to cite the fact that says so.
        $current = in_array($evidence->latestFact($subject), $factIds, true) ? $evidence->latestSide($subject) : null;
        $line = $evidence->trajectory($subject);

        return match ($this) {
            self::Strength => $current === 'positive',
            self::Consolidated => $current === 'positive' && $line->consolidated(),
            self::Stable => $shows('stable'),
            self::Variation => $line->count() >= 2,
            self::RepeatedSense => $line->repeatedSense() !== null,
            self::Indication => $line->indicationOfProgress(),
            self::Progressed => $line->consistentProgress(),
            self::Recovery => $line->recovery() !== null,
            self::Regression => $line->regression(),
            // A test of an earlier moment is not something to consolidate today.
            self::Consolidate => $current === 'negative' && ! $evidence->isPast($subject, ['element']),
            self::Confirm => array_filter(array_column($cited, 'side')) !== [],
            self::Irregular => $shows('variable') && $evidence->rose($subject) && $evidence->fell($subject)
                && ! $line->consistentProgress() && ! $line->regression() && $line->recovery() === null && ! $line->indicationOfProgress() && $line->repeatedSense() === null,
            self::Current => $current === 'negative' && ! $persisting() && ! $evidence->isPast($subject),
            self::Persisting => in_array('persistent', array_column($cited, 'kind'), true),
            self::Isolated => $line->isolatedDifficulty() !== null,
            self::Extend => $current === 'positive' && $line->run('down') === 0 && $line->recovery() !== LearningTrajectory::RECOVERY_UNCONFIRMED,
        };
    }
}
