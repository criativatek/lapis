<?php

namespace App\Models;

/**
 * The kinds of report the module produces (§3).
 *
 * Deliberately a small, closed set with a common core rather than four separate
 * engines: each case names WHAT the report is about, and everything else — how
 * it is generated, edited, finalized and exported — is the same machinery.
 *
 * No `default` arm anywhere below: adding a case without deciding its scope or
 * its label fails in tests rather than falling back to something plausible.
 */
enum ReportType: string
{
    case SchoolClass = 'class';
    case Student = 'student';
    case Records = 'records';
    case School = 'school';

    /**
     * A SÍNTESE DE AVALIAÇÃO de um aluno acompanhado (E13, contributo 1, decisão 1;
     * docs/domain-model.md §10.17). Ancorada no aluno e no acompanhamento de quem a
     * prepara — nunca numa turma. Vive na área «Acompanhamento» (rotas próprias, módulo
     * `accompaniment`) e nunca aparece em Relatórios: a lista, a criação, os modelos e as
     * rotas `reports/{report}` não a alcançam. Sem IA em nenhuma secção.
     */
    case AccompanimentSynthesis = 'accompaniment_synthesis';

    /**
     * A SÍNTESE DE PASSAGEM DE TESTEMUNHO de uma turma (E15-6; docs/domain-model.md
     * §10.8): o que quem assume a turma precisa de saber, composto sem IA a partir do
     * que está registado, com uma nota livre de quem a passa. Um relatório de Relatórios
     * como os outros (lê quem leciona a turma; edita e finaliza o autor), ancorado na
     * turma e num intervalo de datas. Sem modelos e sem nenhuma secção reescrevível.
     */
    case ClassHandover = 'class_handover';

    public function label(): string
    {
        return match ($this) {
            self::SchoolClass => __('Relatório de turma'),
            self::Student => __('Relatório individual'),
            self::Records => __('Relatório por registos'),
            self::School => __('Relatório de escola'),
            self::AccompanimentSynthesis => __('Síntese de avaliação'),
            self::ClassHandover => __('Passagem de testemunho'),
        };
    }

    /** What the report is about, in one word, for a listing column. */
    public function subjectLabel(): string
    {
        return match ($this) {
            self::SchoolClass => __('Turma'),
            self::Student => __('Aluno'),
            self::Records => __('Registos'),
            self::School => __('Escola'),
            self::AccompanimentSynthesis => __('Aluno acompanhado'),
            self::ClassHandover => __('Turma'),
        };
    }

    /**
     * The capability a school must hold to produce this type at all.
     *
     * Three of the four are Base — a descriptive report is part of the core
     * offer (§4). The school-wide one aggregates across teachers, which is what
     * `institution_reports` already means; it is not a new plan structure.
     */
    public function module(): string
    {
        return match ($this) {
            // A passagem de testemunho segue o plano mínimo dos relatórios da turma.
            self::SchoolClass, self::Student, self::Records, self::ClassHandover => 'reports',
            self::School => 'institution_reports',
            // Pertence à área do acompanhamento, não ao plano de relatórios.
            self::AccompanimentSynthesis => 'accompaniment',
        };
    }

    /**
     * Criado, listado e aberto em Relatórios? Tudo menos a síntese de avaliação, que só
     * existe na área «Acompanhamento» (e nunca chega às rotas, à lista nem aos modelos
     * de Relatórios).
     */
    public function belongsToReports(): bool
    {
        return $this !== self::AccompanimentSynthesis;
    }

    /**
     * Tem modelos (do sistema, pessoais, institucionais)? Os quatro relatórios de
     * sempre. A síntese de avaliação e a passagem de testemunho têm estrutura fixa: não
     * se semeiam, não se criam nem se guardam modelos para elas.
     */
    public function hasTemplates(): bool
    {
        return match ($this) {
            self::SchoolClass, self::Student, self::Records, self::School => true,
            self::AccompanimentSynthesis, self::ClassHandover => false,
        };
    }

}
