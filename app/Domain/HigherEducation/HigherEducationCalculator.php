<?php

namespace App\Domain\HigherEducation;

final class HigherEducationCalculator
{
    private const SCALE = 4;

    /**
     * Escala das contas exatas da média: só multiplicações e somas de valores com poucas casas,
     * por isso o resultado é exato (nenhuma divisão intermédia).
     */
    private const EXACT_SCALE = 40;

    public function calculate(RegimeInput $regime, StudentInput $student): StudentResult
    {
        $components = [];
        // A média ponderada guarda-se como uma fração exata (numerador / denominador) e divide-se
        // uma só vez no fim. Truncar cada normalização antes de somar fazia uma média exata de
        // 9,50 (ex.: 14/30 e 14,5/30, pesos iguais) sair 9,4999 — abaixo do limiar.
        $weightedNumerator = '0';
        $weightedDenominator = '1';
        $weights = '0';
        $absent = false;
        $open = false;
        $minimumFailed = false;
        foreach ($regime->components as $component) {
            $input = $student->scores[$component->ulid] ?? new ScoreInput(null, 'recorded');
            $isAbsent = $input->status === 'absent';
            $absent = $absent || $isAbsent;
            $effectiveScore = $isAbsent ? null : $input->score;
            $open = $open || (! $isAbsent && $effectiveScore === null);

            $normalized = null;
            $meetsMinimum = null;
            if ($effectiveScore !== null) {
                // Uma classificação de uma grelha traz a fração exata (obtido ÷ aplicável): é essa que
                // entra nas contas, para nada ser arredondado antes da média.
                [$value, $base] = GridFraction::applies($effectiveScore, $input->rawPoints, $input->rawMax, $component->maxScore)
                    ? [$input->rawPoints, $input->rawMax]
                    : [$effectiveScore, $component->maxScore];
                $normalized = bcdiv(bcmul($value, '20', self::SCALE), $base, self::SCALE);
                if ($component->minimumValue !== null) {
                    $meetsMinimum = bccomp(
                        bcmul($value, $component->minimumBase, self::SCALE),
                        bcmul($component->minimumValue, $base, self::SCALE),
                        self::SCALE,
                    ) >= 0;
                }
                // n/d + peso × nota × 20 / cotação = (n × cotação + peso × nota × 20 × d) / (d × cotação)
                $weightedNumerator = bcadd(
                    bcmul($weightedNumerator, $base, self::EXACT_SCALE),
                    bcmul(bcmul(bcmul($component->weight, $value, self::EXACT_SCALE), '20', self::EXACT_SCALE), $weightedDenominator, self::EXACT_SCALE),
                    self::EXACT_SCALE,
                );
                $weightedDenominator = bcmul($weightedDenominator, $base, self::EXACT_SCALE);
                $weights = bcadd($weights, $component->weight, self::SCALE);
            }
            if ($meetsMinimum === false) {
                $minimumFailed = true;
            }
            $components[] = [
                'ulid' => $component->ulid,
                'label' => $component->label,
                'score' => $effectiveScore === null ? null : $this->display($effectiveScore),
                'normalized' => $normalized === null ? null : $this->display($normalized),
                'status' => $input->status,
                'meets_minimum' => $meetsMinimum,
            ];
        }

        $averageRaw = (! $absent && ! $open && bccomp($weights, '0', self::SCALE) > 0)
            ? bcdiv($weightedNumerator, bcmul($weightedDenominator, $weights, self::EXACT_SCALE), self::SCALE)
            : null;
        $adjustedRaw = null;
        $reasons = [];
        $periodicFinal = null;
        if ($absent) {
            $periodicState = 'exam_required';
            $reasons[] = 'absent';
        } elseif ($open || $averageRaw === null) {
            $periodicState = 'open';
        } elseif ($minimumFailed) {
            $periodicState = 'exam_required';
            $reasons[] = 'component_minimum';
            $adjustedRaw = $averageRaw;
        } else {
            $adjustedRaw = $student->improvement === null ? $averageRaw : bcadd($averageRaw, $student->improvement, self::SCALE);
            if (bccomp($adjustedRaw, '20', self::SCALE) > 0) {
                $adjustedRaw = '20';
            }
            if (bccomp($adjustedRaw, $regime->globalMinimum, self::SCALE) >= 0) {
                $periodicState = 'approved';
                $periodicFinal = $this->integer($adjustedRaw);
            } elseif ($student->improvement === null && ! $this->improvementNotOffered($regime)) {
                $periodicState = 'open_below_global';
            } else {
                $periodicState = 'exam_required';
                $reasons[] = 'global_minimum';
            }
        }

        $examAttempts = [];
        $approvedRounded = [];
        foreach ($student->examAttempts as $attempt) {
            $normalized = $attempt->status === 'absent' || $attempt->score === null
                ? null
                : (GridFraction::applies($attempt->score, $attempt->rawPoints, $attempt->rawMax, $regime->examMaxScore)
                    ? bcdiv(bcmul($attempt->rawPoints, '20', self::SCALE), $attempt->rawMax, self::SCALE)
                    : bcdiv(bcmul($attempt->score, '20', self::SCALE), $regime->examMaxScore, self::SCALE));
            $meets = $normalized !== null && bccomp($normalized, $regime->examMinimum, self::SCALE) >= 0;
            $rounded = $normalized !== null && $meets ? $this->integer($normalized) : null;
            if ($rounded !== null) {
                $approvedRounded[] = $rounded;
            }
            $examAttempts[] = [
                'ulid' => $attempt->ulid,
                'season' => $attempt->season,
                'score' => $attempt->score === null ? null : $this->display($attempt->score),
                'normalized' => $normalized === null ? null : $this->display($normalized),
                'status' => $attempt->status,
                'meets' => $meets,
                'rounded' => $rounded,
            ];
        }
        $unique = array_values(array_unique($approvedRounded));
        $examState = match (true) {
            $periodicState === 'approved' => 'not_needed',
            in_array($periodicState, ['open', 'open_below_global'], true) => 'not_applicable_yet',
            $examAttempts === [] => 'pending',
            $unique === [] => 'not_approved',
            count($unique) === 1 => 'approved',
            default => 'teacher_decision',
        };
        $examFinal = $examState === 'approved' ? $unique[0] : null;

        // Várias tentativas aprovadas com notas diferentes: a regra da UC não diz qual conta, por isso
        // conta a que o docente decidiu, desde que seja uma das aprovadas. Sem decisão, fica pendente.
        $consideredAttempt = null;
        if ($examState === 'teacher_decision' && $student->consideredAttempt !== null) {
            foreach ($examAttempts as $attempt) {
                if ($attempt['ulid'] === $student->consideredAttempt && $attempt['rounded'] !== null) {
                    $examState = 'approved';
                    $examFinal = $attempt['rounded'];
                    $consideredAttempt = $attempt['ulid'];
                }
            }
        }
        $simulated = $periodicFinal ?? $examFinal;

        [$improvementState, $improvementApplied] = $this->improvementOutcome($regime, $student, $absent, $open, $minimumFailed, $averageRaw, $adjustedRaw);

        return new StudentResult(
            $components,
            $averageRaw === null ? null : $this->display($averageRaw),
            $adjustedRaw === null ? null : $this->display($adjustedRaw),
            $periodicState,
            $reasons,
            $periodicFinal,
            $examAttempts,
            $examState,
            $simulated,
            $improvementState,
            $improvementApplied,
            $consideredAttempt,
        );
    }

    /**
     * Onde está o acréscimo de melhoria deste estudante, e quanto foi de facto somado.
     * Só se aplica sem faltas, sem classificações por lançar e com todos os mínimos cumpridos;
     * o teto de 20 pode fazer o aplicado ser menor do que o atribuído.
     *
     * @param  numeric-string|null  $averageRaw
     * @param  numeric-string|null  $adjustedRaw
     * @return array{0: string, 1: string|null}
     */
    private function improvementOutcome(RegimeInput $regime, StudentInput $student, bool $absent, bool $open, bool $minimumFailed, ?string $averageRaw, ?string $adjustedRaw): array
    {
        // Um regime sem acréscimo de melhoria nunca deixa decisões pendentes: a regra das UC locais não se generaliza.
        if ($regime->improvementMax !== null && bccomp($regime->improvementMax, '0', self::SCALE) === 0) {
            return ['not_offered', null];
        }
        if ($absent || $minimumFailed) {
            return ['not_applicable', null];
        }
        if ($open || $averageRaw === null) {
            return ['awaiting_scores', null];
        }
        if ($student->improvement === null) {
            return ['pending', null];
        }

        $applied = $adjustedRaw === null ? '0' : bcsub($adjustedRaw, $averageRaw, self::SCALE);

        return [bccomp($student->improvement, '0', self::SCALE) === 0 ? 'zero' : 'assigned', $this->display($applied)];
    }

    /**
     * Para apresentar, sem nunca arredondar para cima: um valor abaixo de um limiar não
     * pode aparecer como se o atingisse (9,495 não se mostra «9,50» ao lado de «abaixo de
     * 9,5»). Mostra duas casas e, quando há uma terceira, mostra-a também (truncada).
     *
     * @param  numeric-string  $value
     */
    private function display(string $value): string
    {
        $three = bcadd($value, '0', 3);

        return str_ends_with($three, '0') ? substr($three, 0, -1) : $three;
    }

    /**
     * @param  numeric-string  $value
     */
    private function integer(string $value): int
    {
        return (int) bcadd($value, '0.5', 0);
    }

    /**
     * Um regime sem acréscimo de melhoria (máximo 0) não deixa ninguém à espera dessa decisão: abaixo
     * do limiar segue logo para exame, como quem decidiu «sem acréscimo».
     */
    private function improvementNotOffered(RegimeInput $regime): bool
    {
        return $regime->improvementMax !== null && bccomp($regime->improvementMax, '0', self::SCALE) === 0;
    }
}
