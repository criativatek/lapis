<?php

namespace App\Support\Import;

use RuntimeException;

/**
 * A refusal to import, phrased for the teacher.
 *
 * Every message here explains what is missing and what to do; none of them
 * quotes the file, names a student or repeats a mark. These exceptions travel
 * into logs and error reports, and the files behind them are full of children's
 * names (§26).
 */
class CorrectionImportException extends RuntimeException
{
    public static function notEntitled(): self
    {
        return new self(__('A importação de resultados de outras plataformas está disponível no plano Pro.'));
    }

    public static function notReady(): self
    {
        return new self(__('Esta importação ainda não está pronta para ser confirmada. Reveja os passos anteriores.'));
    }

    public static function alreadyImported(): self
    {
        return new self(__('Esta importação já foi confirmada.'));
    }

    public static function nothingParsed(): self
    {
        return new self(__('Não há nada lido deste ficheiro para importar.'));
    }

    public static function blockedByErrors(int $count): self
    {
        return new self(trans_choice(
            '{1}Há 1 problema por resolver antes de importar.|[2,*]Há :count problemas por resolver antes de importar.',
            $count,
            ['count' => $count],
        ));
    }

    public static function missingPoints(int $count): self
    {
        return new self(trans_choice(
            '{1}Falta definir a cotação de 1 pergunta.|[2,*]Falta definir a cotação de :count perguntas.',
            $count,
            ['count' => $count],
        ));
    }

    public static function studentsNotDecided(int $count): self
    {
        return new self(trans_choice(
            '{1}Falta decidir a correspondência de 1 aluno do ficheiro.|[2,*]Falta decidir a correspondência de :count alunos do ficheiro.',
            $count,
            ['count' => $count],
        ));
    }

    public static function itemsNotMapped(int $count): self
    {
        return new self(trans_choice(
            '{1}Falta indicar a que pergunta do elemento de avaliação corresponde 1 pergunta do ficheiro.|[2,*]Faltam indicar a que perguntas do elemento de avaliação correspondem :count perguntas do ficheiro.',
            $count,
            ['count' => $count],
        ));
    }

    public static function instrumentNotEligible(string $statusLabel): self
    {
        return new self(__('Não é possível importar para um elemento de avaliação no estado «:estado». Reabra a correção primeiro, se for esse o caso.', ['estado' => $statusLabel]));
    }

    /**
     * Rows mapped to students who no longer attend the class and have no
     * exceptional authorization (E09). A count, never a name (§26): the teacher
     * either leaves those rows out of the mapping or asks for the authorization
     * on the class page.
     */
    public static function studentsNoLongerAttending(int $count): self
    {
        return new self($count === 1
            ? __('Um dos alunos associados já não frequenta a turma e não aceita novas avaliações. Ignore essa linha ou peça uma autorização excecional na página da turma.')
            : __(':count dos alunos associados já não frequentam a turma e não aceitam novas avaliações. Ignore essas linhas ou peça uma autorização excecional na página da turma.', ['count' => $count]));
    }

    public static function instrumentNotChosen(): self
    {
        return new self(__('Escolha o elemento de avaliação a que os resultados se destinam.'));
    }

    public static function instrumentNotInClass(): self
    {
        return new self(__('O elemento de avaliação escolhido não pertence a esta turma.'));
    }

    /**
     * Only ever raised for an instrument that counts. A global result allocated
     * to no domain would enter no domain's calculation at all — legitimate in
     * the model, but almost never what a teacher importing a classification
     * means, and silent if it were allowed through (§6).
     */
    public static function overallDomainNotChosen(): self
    {
        return new self(__('Selecione o domínio avaliado. É ele que diz para onde conta este resultado.'));
    }

    public static function overallTargetNotChosen(): self
    {
        return new self(__('Indique qual a pergunta da avaliação que recebe o resultado global.'));
    }

    /**
     * The teacher asked to import a classification the platform never produced.
     * Refusing beats importing a column of dashes as a column of zeros.
     */
    public static function noOverallResults(): self
    {
        return new self(__('Este ficheiro não traz uma classificação por aluno. Importe o detalhe das perguntas.'));
    }

    /**
     * A section of the test that counts but assesses nothing named. Same rule as
     * the global result, applied group by group (§25).
     */
    public static function groupsWithoutDomain(int $count): self
    {
        return new self(trans_choice(
            '{1}Falta indicar o domínio avaliado por 1 grupo.|[2,*]Falta indicar o domínio avaliado por :count grupos.',
            $count,
            ['count' => $count],
        ));
    }

    public static function noGroupsInSource(): self
    {
        return new self(__('Este ficheiro não traz grupos. Importe o resultado global ou o detalhe das perguntas.'));
    }

    /**
     * Writing grouped results onto somebody else's instrument would mean
     * guessing which of its questions each group corresponds to.
     */
    public static function groupsNeedANewInstrument(): self
    {
        return new self(__('Os resultados por grupos só podem criar uma avaliação nova. Para uma avaliação existente, use o resultado global ou o detalhe das perguntas.'));
    }
}
