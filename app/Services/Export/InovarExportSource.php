<?php

namespace App\Services\Export;

/**
 * WHERE the mentions written into an INOVAR grid come from.
 *
 * The grid, the matching by process number, the exact domain mapping, the
 * filling, the fidelity checks, the download and the cleanup are all identical
 * whether a school is exporting the end of a period or a moment kept along the
 * way. THE ONLY DIFFERENCE IS THE SOURCE OF THE VALUES — so that is the only
 * thing behind an interface, and everything else stays exactly where it was.
 *
 * The one implementation is ContinuousResultsSource: the continuous assessment
 * by domain up to the unit being exported (product-direction §3.10). The
 * photograph of a kept moment and the accumulated performance are never a
 * source of what is exported.
 */
interface InovarExportSource
{
    /** «Final do 1.º Semestre», «Avaliação intercalar de novembro». */
    public function label(): string;

    /** A reference date when the source has one; null for the reading as it stands. */
    public function referenceLabel(): ?string;

    /**
     * Which reading is written, and which formal units entered it.
     *
     * @return array{kind: string, through_label: string, statement: string, units: list<array{period_id: int, sequence: int, label: string}>}
     */
    public function reading(): array;

    /**
     * Per enrolment and domain: the mention, its INOVAR code, and why the
     * result was partial if it was.
     *
     * `decided_by_teacher` diz se aquela célula é a DECISÃO do professor sobre o
     * domínio ou a leitura do Lapispro. É apresentação e nunca cálculo: o campo
     * escrito no ficheiro é o mesmo `inovar_code` em qualquer dos casos. Uma
     * fonte que não saiba responder omite-o — uma fotografia guardada não
     * distingue as duas coisas porque, no dia em que foi tirada, o que estava no
     * ecrã já era uma coisa só.
     *
     * @return array<int, array<int, array{
     *     band_label: string|null,
     *     inovar_code: string|null,
     *     coverage_warning: bool,
     *     coverage_elements: list<array<string, mixed>>,
     *     decided_by_teacher?: bool,
     *     decision_kind?: string|null,
     *     units?: list<int>,
     *     full_absence?: string,
     * }>>
     *
     * `full_absence` (D-6): só quando o aluno faltou a tudo no domínio na leitura que a fonte dá. Não
     * muda o que se escreve — muda só o que a pré-visualização diz ao lado da menção (ou da célula vazia).
     */
    public function cells(): array;

    /**
     * Whether every band this source can produce has an INOVAR correspondence.
     *
     * All of them, not merely the ones this class happens to have reached: a
     * scale is exportable or it is not, and discovering halfway through that a
     * band cannot be written is discovering it too late.
     */
    public function isExportable(): bool;

    /**
     * The bands with no correspondence, named for the refusal message.
     *
     * @return list<string>
     */
    public function missingBands(): array;
}
