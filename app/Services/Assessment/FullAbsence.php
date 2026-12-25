<?php

namespace App\Services\Assessment;

use App\Domain\Assessment\ScoreInput;
use App\Models\ResultState;

/**
 * O ESTADO DE PARTICIPAÇÃO «faltou a tudo» (DEC-RESP-20261224-G), à parte do resultado.
 *
 * A regra é uma só — InstrumentCompleteness::isFullAbsence, sobre as questões sem bónus — e aqui só
 * se escolhe sobre que questões se pergunta: o âmbito inteiro, um domínio ou um elemento. Não calcula
 * nada e não altera nenhum número: com faltas a zero o motor continua a dizer 0 %, sem contar
 * continua sem valor; isto só diz que houve falta integral.
 */
final class FullAbsence
{
    /** Há pelo menos uma falta por justificar entre as questões normais. */
    public const ABSENT = 'absent';

    /** Todas as faltas são justificadas. */
    public const JUSTIFIED = 'absent_justified';

    /** A palavra com que o estado se diz em todas as superfícies. */
    public const LABEL = 'Faltou';

    /**
     * @param  list<ResultState>  $normalStates  o estado de cada questão sem bónus
     * @return self::ABSENT|self::JUSTIFIED|null
     */
    public static function of(array $normalStates): ?string
    {
        if (! InstrumentCompleteness::isFullAbsence($normalStates)) {
            return null;
        }

        return in_array(ResultState::Absent, $normalStates, true) ? self::ABSENT : self::JUSTIFIED;
    }

    /**
     * Sobre as mesmas células que o motor recebeu: só as aplicáveis ao aluno e que chegam a um
     * domínio do perfil.
     *
     * @param  list<ScoreInput>  $inputs
     * @param  list<int>  $domainIds  os domínios do perfil
     * @return array{overall: string|null, domains: array<int, string>, elements: array<int, array<int, string>>} os elementos por domínio e instrumento
     */
    public static function fromInputs(array $inputs, array $domainIds): array
    {
        $overall = [];
        $domains = [];
        $elements = [];

        foreach ($inputs as $input) {
            if ($input->isBonus || ! $input->eligible) {
                continue;
            }

            $reached = false;

            foreach ($input->allocations as $allocation) {
                $domainId = (int) $allocation['domain_id'];

                if (in_array($domainId, $domainIds, true)) {
                    $reached = true;
                    $domains[$domainId][] = $input->state;
                    $elements[$domainId][$input->instrumentId][] = $input->state;
                }
            }

            if ($reached) {
                $overall[] = $input->state;
            }
        }

        return [
            'overall' => self::of($overall),
            'domains' => array_filter(array_map(self::of(...), $domains)),
            'elements' => array_filter(array_map(
                fn (array $byInstrument): array => array_filter(array_map(self::of(...), $byInstrument)),
                $elements,
            )),
        ];
    }

    /**
     * A chave do payload: só existe quando houve falta integral, para que quem não faltou (e cada
     * fotografia já guardada) tenha exatamente a forma de antes.
     *
     * @return array<string, string>
     */
    public static function key(?string $state, string $key = 'full_absence'): array
    {
        return $state === null ? [] : [$key => $state];
    }

    /** «Faltou · 0%» quando há resultado, «Faltou» quando não há; sem falta integral, o resultado tal como veio. */
    public static function prefix(mixed $state, string $result): string
    {
        if ($state === null) {
            return $result;
        }

        return $result === '' || $result === '—' ? self::LABEL : self::LABEL.' · '.$result;
    }
}
