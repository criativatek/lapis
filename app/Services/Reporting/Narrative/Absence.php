<?php

namespace App\Services\Reporting\Narrative;

/**
 * WHAT TO SAY WHEN THERE IS NOTHING TO SAY (§41).
 *
 * The single most dangerous sentence a report generator can write is a
 * confident one about data it does not have. Three distinct absences get three
 * distinct sentences here, and none of them is a reassurance:
 *
 *  - no data at all → «não existem dados suficientes», never «0%»;
 *  - no logbook entries → «não foram encontrados registos», never «não houve
 *    problemas». Nobody wrote anything down; that is not the same as nothing
 *    having happened, and a report that conflates them is inventing;
 *  - no interventions registered → «não foram registadas intervenções», never
 *    «não foram necessárias intervenções». The system knows what was recorded.
 *    It does not know what was needed.
 *
 * The distinction runs through the whole module: blank ≠ zero, no score ≠
 * absence, absence ≠ failure. These sentences are where it becomes visible to
 * the reader.
 */
class Absence
{
    /** O nome da janela temporal quando o relatório não diz outro: a de um relatório normal. */
    public const ANALYSED_PERIOD = 'período analisado';

    /** Nothing at all could be read for this section. */
    public static function noData(?string $about = null, string $window = self::ANALYSED_PERIOD): string
    {
        return Phrase::sentence(
            'Não existem dados suficientes',
            $about === null ? null : 'sobre '.$about,
            'no '.$window,
        );
    }

    /**
     * Nothing was written in the logbook.
     *
     * NEVER «não houve ocorrências». The absence is of records, not of events.
     */
    public static function noRecords(?string $kind = null, string $window = self::ANALYSED_PERIOD): string
    {
        // The product's name is not in the sentence. A report is about a class,
        // not about the software that printed it (§21), and «registos» already
        // carries the distinction that matters: what was written down.
        return Phrase::sentence(
            'Não foram encontrados registos',
            $kind === null ? null : 'de '.$kind,
            'relativos ao '.$window,
        );
    }

    /**
     * No lesson was taught in the scope — there is nothing to consolidate,
     * which is not the same as a class with only absences.
     */
    public static function noLessons(string $window = self::ANALYSED_PERIOD): string
    {
        return 'Não existem aulas previstas no '.$window.'.';
    }

    public static function noAttendance(string $window = self::ANALYSED_PERIOD): string
    {
        return 'Não existem aulas lecionadas no '.$window.'.';
    }

    /** No intervention was registered. Not: none was needed. */
    public static function noInterventions(string $window = self::ANALYSED_PERIOD): string
    {
        return 'Não foram registadas intervenções no '.$window.'.';
    }

    /** Nobody has been graded yet. Not: everybody failed. */
    public static function noClassifications(string $window = self::ANALYSED_PERIOD): string
    {
        return 'Ainda não foram atribuídas classificações no '.$window.'.';
    }

    /** There is no earlier moment to compare against. Not: nothing changed. */
    public static function noComparison(): string
    {
        return 'Não existe um momento anterior com que comparar os resultados.';
    }

    /** The student answered nothing. Not: the student has no opinion. */
    public static function noSelfAssessment(string $window = self::ANALYSED_PERIOD): string
    {
        return 'Não foi registada autoavaliação no '.$window.'.';
    }

    /**
     * The teacher was asked and did not answer. Distinct from every absence
     * above: the data was never expected from the system in the first place
     * (§8), so the sentence names who has not spoken yet.
     */
    public static function notCharacterised(string $what): string
    {
        return Phrase::sentence('Não foi registada caracterização', 'de '.$what);
    }

    /**
     * Faltou a tudo e o resultado existe por regra (faltas a contar como zero): entra na média, e
     * diz-se que foi falta — não se confunde com quem entregou em branco (B2).
     */
    public static function studentsAbsentCounted(int $count): ?string
    {
        if ($count <= 0) {
            return null;
        }

        return $count === 1
            ? '1 aluno faltou e entra nas médias com 0%, por aplicação da regra de avaliação das faltas.'
            : $count.' alunos faltaram e entram nas médias com 0%, por aplicação da regra de avaliação das faltas.';
    }

    /** Faltou a tudo e as faltas não contribuem: não há classificação nenhuma. */
    public static function studentsAbsentWithoutResult(int $count, string $window = self::ANALYSED_PERIOD): ?string
    {
        if ($count <= 0) {
            return null;
        }

        return $count === 1
            ? '1 aluno faltou no '.$window.' e não tem resultado, pelo que não entra nas médias apresentadas.'
            : $count.' alunos faltaram no '.$window.' e não têm resultado, pelo que não entram nas médias apresentadas.';
    }

    /** Leitura acumulada: faltou só neste período e entra na média do período com o 0 % da regra. */
    public static function studentsAbsentInPeriodCounted(int $count, string $window = self::ANALYSED_PERIOD): ?string
    {
        if ($count <= 0) {
            return null;
        }

        return $count === 1
            ? '1 aluno faltou no '.$window.' e entra na média deste período com 0%, por aplicação da regra de avaliação das faltas.'
            : $count.' alunos faltaram no '.$window.' e entram na média deste período com 0%, por aplicação da regra de avaliação das faltas.';
    }

    /** Leitura acumulada: faltou só neste período — fora da média do período, dentro da acumulada. */
    public static function studentsAbsentInPeriodWithoutResult(int $count, string $window = self::ANALYSED_PERIOD): ?string
    {
        if ($count <= 0) {
            return null;
        }

        return $count === 1
            ? '1 aluno faltou no '.$window.' e não tem resultado deste período: não entra na média do período, mas entra na Média Ponderada Acumulada com os resultados anteriores.'
            : $count.' alunos faltaram no '.$window.' e não têm resultado deste período: não entram na média do período, mas entram na Média Ponderada Acumulada com os resultados anteriores.';
    }

    /**
     * Part of a class has no result. Said as a count of students, never folded
     * into an average as if it were a low score (§7 of the assessment rules).
     */
    public static function studentsWithoutResult(int $count, string $window = self::ANALYSED_PERIOD): ?string
    {
        if ($count <= 0) {
            return null;
        }

        return $count === 1
            ? '1 aluno não tem ainda resultado apurado no '.$window.', pelo que não entra nas médias apresentadas.'
            : $count.' alunos não têm ainda resultado apurado no '.$window.', pelo que não entram nas médias apresentadas.';
    }
}
