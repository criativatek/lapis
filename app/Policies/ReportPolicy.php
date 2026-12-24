<?php

namespace App\Policies;

use App\Models\Accompaniment;
use App\Models\Report;
use App\Models\ReportType;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Support\Accompaniment\StudentAccess;

/**
 * Who may read, write, finish and export a report (§63, §64).
 *
 * BUILT ON THE PERMISSIONS THAT EXIST, NOT ON NEW ONES. This project has
 * exactly two distinctions in its schema: whether a user teaches a class
 * (`class_teachers`) and whether they own the organization
 * (`organizations.owner_id`). SchoolClassPolicy already reads the first;
 * OrganizationPolicy already reads the second. This uses both and invents
 * neither — no roles, no permission matrix, no «coordenador» that the database
 * has no column for (§78).
 *
 * READING follows the class — FOR A FINISHED DOCUMENT. A teacher of the class may
 * read the FINALIZED reports about that class and its students, whoever wrote them:
 * they already see every grade in it, and a report is a summary of what they can see.
 *
 * A DRAFT IS ITS AUTHOR'S ALONE (decisão de 2026-12-12). Um rascunho é alguém ainda a
 * pensar: não é um documento, e ninguém mais o lê — nem o coprofessor, nem quem
 * substitui o titular, nem o responsável da organização. Não o abre, não o exporta, não
 * deriva dele e não o encontra na lista (ReportListing::visibleTo diz o mesmo em SQL).
 * Finalizado, passa a ler-se pela regra da turma. É assim que a «Passagem de testemunho»
 * chega a quem assume a turma: finalizada, nunca a meio.
 *
 * WRITING follows authorship. A report is a signed document with a named
 * author (§56) — a second teacher rewriting somebody else's draft and leaving
 * their name on it is the one outcome worth ruling out. Deriving a new report
 * from theirs is always available and is the honest way to disagree (§32).
 *
 * THE SCHOOL REPORT IS THE OWNER'S. It aggregates across colleagues, so it
 * needs an authority above a single teacher, and `owner_id` is the only one
 * this application has. Recorded as a debt in docs/adr rather than papered over
 * with an invented role.
 *
 * A SÍNTESE DE AVALIAÇÃO (E13, D6–D8; adenda de 2026-12-09, C1) segue outra pergunta,
 * sempre lida da base de dados — QUEM A ABRE ACOMPANHA HOJE O ALUNO? —, com uma exceção:
 *
 *  - quem acompanha hoje o aluno (o autor e os outros profissionais) abre, exporta e
 *    deriva todas as sínteses do aluno — EXCETO o rascunho de outro autor cuja âncora já
 *    terminou: um rascunho não é um documento e nunca passa para quem chega depois
 *    (continuidade, §10.19; StudentReadingTable::CONTINUITY_NEVER_TRANSFERRED);
 *  - O AUTOR CUJO ACOMPANHAMENTO TERMINOU continua a abrir as SUAS, só para ler, enquanto
 *    a história dos acompanhamentos do aluno lhe for visível
 *    (StudentAccess::mayReadAccompanimentHistory — hoje, enquanto leciona uma turma do
 *    aluno). Exporta só as finalizadas; não deriva (uma nova versão precisa de um
 *    acompanhamento vigente que a ancore);
 *  - escrever e finalizar o rascunho — só o autor, e só enquanto o acompanhamento em que
 *    o preparou estiver em vigor. Terminado esse acompanhamento, o rascunho fica só de
 *    leitura;
 *  - eliminar o rascunho — o autor, enquanto o puder abrir, também depois de o
 *    acompanhamento terminar: um rascunho não é um documento assinado, ninguém mais o
 *    pode concluir, e apagá-lo é guardar menos dados sobre o aluno.
 *
 * Os antigos profissionais que não são autores, os professores das turmas e o responsável
 * da organização nunca abrem uma síntese. As rotas respondem 404
 * (AccompanimentSynthesisController).
 *
 * Tenant isolation is NOT enforced here. It is enforced one level down by the
 * global scope, which throws rather than leaking; a report from another
 * organization never reaches a policy method at all.
 */
class ReportPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Report $report): bool
    {
        if ($report->isHigherEducation()) {
            return false;
        }

        if ($report->isAccompanimentSynthesis()) {
            if ($this->untransferredDraft($user, $report)) {
                return false;
            }

            return $this->accompaniesStudentOf($user, $report) || $this->authorReadsHistory($user, $report);
        }

        if ($this->authored($user, $report)) {
            return true;
        }

        // O rascunho de outro autor é privado, seja qual for o tipo e a relação com a turma.
        if ($report->isDraft()) {
            return false;
        }

        return match ($report->type) {
            // A passagem de testemunho (E15-6) lê-se como qualquer relatório da turma: é
            // isso que a faz chegar a quem assume a turma, sem mecanismo novo.
            ReportType::SchoolClass, ReportType::Student, ReportType::Records, ReportType::ClassHandover => $this->teachesSubjectOf($user, $report),

            ReportType::School => $this->ownsOrganization($user),
            ReportType::AccompanimentSynthesis => false,
        };
    }

    public function create(User $user): bool
    {
        return true;
    }

    /**
     * Editing content, characterising, regenerating a section, reordering.
     *
     * A finalized report is not updatable by anyone, including its author. That
     * is the whole meaning of finalizing (§37), and the model enforces it too —
     * this only makes the refusal a 403 instead of an exception.
     */
    public function update(User $user, Report $report): bool
    {
        if ($report->isHigherEducation()) {
            return false;
        }

        return $report->isDraft() && $this->authored($user, $report) && $this->anchorStillCurrentIfSynthesis($user, $report);
    }

    public function finalize(User $user, Report $report): bool
    {
        if ($report->isHigherEducation()) {
            return false;
        }

        return $report->isDraft() && $this->authored($user, $report) && $this->anchorStillCurrentIfSynthesis($user, $report);
    }

    /**
     * Deleting a DRAFT only.
     *
     * A finalized report is never deleted (§55). The project has no soft-delete
     * or archival pattern for signed documents, and inventing one — or worse,
     * hard-deleting — would destroy history that a school may be required to
     * keep. Until there is a decision about retention, the safe behaviour is to
     * refuse.
     */
    public function delete(User $user, Report $report): bool
    {
        if ($report->isAccompanimentSynthesis()) {
            return $report->isDraft() && $this->authored($user, $report) && $this->view($user, $report);
        }

        return $report->isDraft() && $this->authored($user, $report);
    }

    /**
     * Whoever may read it may take it away as a file. A síntese: quem acompanha hoje o
     * aluno, qualquer uma; o autor que já não acompanha, só as suas finalizadas.
     */
    public function export(User $user, Report $report): bool
    {
        if ($report->isAccompanimentSynthesis()) {
            if ($this->untransferredDraft($user, $report)) {
                return false;
            }

            return $this->accompaniesStudentOf($user, $report)
                || ($report->isFinalized() && $this->authorReadsHistory($user, $report));
        }

        return $this->view($user, $report);
    }

    /**
     * Deriving a new report from this one (§31, §32). Reading is enough: the
     * original is never touched, and what comes out is the reader's own draft.
     */
    public function derive(User $user, Report $report): bool
    {
        // A nova versão de uma síntese ancora-se no acompanhamento vigente de quem deriva.
        if ($report->isAccompanimentSynthesis()) {
            return ! $this->untransferredDraft($user, $report) && $this->accompaniesStudentOf($user, $report);
        }

        return $this->view($user, $report);
    }

    protected function authored(User $user, Report $report): bool
    {
        return (int) $report->created_by === (int) $user->getKey();
    }

    /**
     * Um acompanhamento VIGENTE do aluno da síntese (a mesma regra de StudentAccess e de
     * StudentGoalPolicy). Lida no pedido, sem cache: terminar retira o acesso logo.
     */
    protected function accompaniesStudentOf(User $user, Report $report): bool
    {
        return $report->student_id !== null && Accompaniment::query()
            ->current()
            ->forProfessional($user)
            ->where('student_id', $report->student_id)
            ->exists();
    }

    /**
     * O autor de uma síntese, já sem acompanhamento vigente do aluno, que ainda lê a
     * história dos acompanhamentos dele (adenda C1: a mesma regra, lida de StudentAccess).
     */
    protected function authorReadsHistory(User $user, Report $report): bool
    {
        if (! $this->authored($user, $report) || $report->student_id === null) {
            return false;
        }

        $student = Student::query()->find($report->student_id);

        return $student instanceof Student && app(StudentAccess::class)->mayReadAccompanimentHistory($user, $student);
    }

    /**
     * O RASCUNHO DE OUTRO AUTOR CUJA ÂNCORA TERMINOU não passa para ninguém (continuidade,
     * §10.19): enquanto a âncora vigora, quem acompanha com o autor lê-o, como sempre; depois,
     * só o autor. Uma finalizada continua a ler-se por quem acompanha hoje o aluno.
     */
    protected function untransferredDraft(User $user, Report $report): bool
    {
        if (! $report->isDraft() || $this->authored($user, $report)) {
            return false;
        }

        return $report->accompaniment_id === null || ! Accompaniment::query()
            ->current()
            ->whereKey($report->accompaniment_id)
            ->exists();
    }

    /**
     * O rascunho de uma síntese só se escreve enquanto o acompanhamento em que foi
     * preparado (a âncora) estiver em vigor e for de quem escreve.
     */
    protected function anchorStillCurrentIfSynthesis(User $user, Report $report): bool
    {
        if (! $report->isAccompanimentSynthesis()) {
            return true;
        }

        return $report->accompaniment_id !== null && Accompaniment::query()
            ->current()
            ->forProfessional($user)
            ->whereKey($report->accompaniment_id)
            ->exists();
    }

    protected function teachesSubjectOf(User $user, Report $report): bool
    {
        $class = $report->schoolClass;

        return $class instanceof SchoolClass
            && $class->teachers()->whereKey($user->getKey())->exists();
    }

    protected function ownsOrganization(User $user): bool
    {
        return $user->ownsCurrentOrganization();
    }
}
