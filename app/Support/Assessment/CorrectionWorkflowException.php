<?php

namespace App\Support\Assessment;

use RuntimeException;

/**
 * Refusals in the correction workflow — always a readable message for the
 * teacher, never a database error or a 500.
 */
class CorrectionWorkflowException extends RuntimeException
{
    /**
     * The count comes from InstrumentCompleteness, so it means exactly what the
     * progress column on the Avaliações page means.
     */
    public static function stillPending(int $pending): self
    {
        return new self($pending === 1
            ? __('Ainda existe 1 classificação por registar.')
            : __('Ainda existem :count classificações por registar.', ['count' => $pending]));
    }

    /**
     * Mandatory questions still to decide. Counts STUDENTS, and says so — the
     * old sentence said «classificações» while counting students (lapis-31).
     */
    public static function mandatoryPending(int $students, int $underReview = 0): self
    {
        $message = $students === 1
            ? __('Ainda existe 1 aluno com questões obrigatórias por corrigir.')
            : __('Ainda existem :count alunos com questões obrigatórias por corrigir.', ['count' => $students]);

        return new self($underReview > 0
            ? $message.' '.trans_choice('{1}1 aluno tem uma classificação em revisão.|[2,*]:count alunos têm classificações em revisão.', $underReview, ['count' => $underReview])
            : $message);
    }

    public static function onlyBonusPending(int $students): self
    {
        return new self(trans_choice(
            '{1}Falta decidir o bónus de 1 aluno. Confirme que conclui sem atribuir bónus.|[2,*]Falta decidir o bónus de :count alunos. Confirme que conclui sem atribuir bónus.',
            $students,
            ['count' => $students],
        ));
    }

    public static function bonusChangedSinceConfirmation(): self
    {
        return new self(__('As células de bónus mudaram desde a confirmação. Reveja a correção e volte a concluir.'));
    }

    public static function alreadyCompleted(): self
    {
        return new self(__('A correção deste elemento de avaliação já está concluída.'));
    }

    public static function notInCorrection(string $status): self
    {
        return new self(__(
            'Só é possível concluir a correção de um elemento de avaliação em correção. Estado atual: :status.',
            ['status' => $status],
        ));
    }

    public static function notCompleted(string $status): self
    {
        return new self(__(
            'Só é possível reabrir a correção de um elemento de avaliação concluído. Estado atual: :status.',
            ['status' => $status],
        ));
    }

    public static function cannotCompleteCancelled(): self
    {
        return new self(__('Um elemento de avaliação anulado não pode ser concluído.'));
    }

    public static function cannotReopenCancelled(): self
    {
        return new self(__('Um elemento de avaliação anulado não pode ser reaberto.'));
    }

    /**
     * Raised when a save would change a correction that is already closed.
     */
    public static function correctionIsClosed(): self
    {
        return new self(__('A correção deste elemento de avaliação está concluída. Reabra a correção para fazer alterações.'));
    }

    /**
     * Guards RecordScores::save() specifically — distinct from notInCorrection()
     * (which guards concluding), because "prepare the grid first" is a different
     * instruction than "this is already concluded, reopen it".
     */
    public static function notReadyForScoring(string $status): self
    {
        return new self(__(
            'Só é possível lançar resultados numa grelha preparada ou em correção. Estado atual: :status.',
            ['status' => $status],
        ));
    }
}
