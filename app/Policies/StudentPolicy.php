<?php

namespace App\Policies;

use App\Models\EnrollmentStatus;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\Student;
use App\Models\User;
use App\Services\Accompaniment\StudentNotebookReader;
use App\Support\Accompaniment\StudentAccess;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;

/**
 * A student has no single "owning" class — they may be enrolled in several.
 * Viewing their photo is authorized if the teacher teaches at least one class
 * this student is currently, actively enrolled in. History is kept forever
 * (§ historical data is never deleted), so a student who transferred out or
 * left must not leave that teacher with indefinite access to their photo —
 * hence the Active filter, not just "some enrollment exists."
 *
 * A fotografia NÃO se abre por acompanhamento: a identificação necessária de
 * quem acompanha não inclui a imagem do aluno (E13, D6).
 */
class StudentPolicy
{
    public function viewPhoto(User $user, Student $student): bool
    {
        return $student->enrollments()
            ->inSchool()
            ->where('status', EnrollmentStatus::Active)
            ->whereHas('schoolClass.teachers', fn ($query) => $query->whereKey($user->getKey()))
            ->exists();
    }

    /**
     * Unir dois registos do mesmo aluno (docs/domain-model.md §10.25) e decidir que dois registos
     * são alunos diferentes. Uma decisão sobre a organização inteira, não sobre uma turma:
     * numa conta pessoal quem pode é o dono; numa instituição só o responsável da organização —
     * um professor não une alunos de colegas. A todos os outros a página responde como se não
     * existisse (404).
     */
    public function merge(User $user): Response
    {
        return $user->ownsCurrentOrganization()
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * Abrir a ficha contextualizada de um aluno ACOMPANHADO: só com um
     * acompanhamento vigente. Quem não o tem recebe 404 — um professor da turma
     * (que lê o aluno pela «Evolução do aluno»), o responsável da organização, um
     * colega ou um aluno de outra organização são todos indistinguíveis de um
     * aluno que não existe. O acesso não se cacheia: terminar o acompanhamento, ou
     * o seu fim passar, retira-o no pedido seguinte.
     *
     * O que se LÊ depois, por tipo de informação, é a StudentReadingTable.
     */
    public function viewAccompanied(User $user, Student $student): Response
    {
        return app(StudentAccess::class)->currentAccompaniment($user, $student) !== null
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * Medidas ancoradas no aluno (E13, incremento F): ver a lista e criar uma medida
     * nova. Quem tem hoje um acompanhamento vigente do aluno; a todos os outros — o
     * responsável da instituição, os professores das turmas, quem já o acompanhou —
     * responde como se o aluno não existisse. O que cada medida permite depois
     * decide-o StudentMeasureAccess.
     */
    public function manageMeasures(User $user, Student $student): Response
    {
        return app(StudentAccess::class)->currentAccompaniment($user, $student) !== null
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * O perfil pedagógico do aluno (interesses, potencialidades, atividades externas;
     * docs/domain-model.md §10.20): ler e escrever. Quem tem HOJE uma relação com o aluno
     * (StudentAccess::keepsPedagogicalProfile) — leciona uma turma atual dele sem ser como
     * observador, ou acompanha-o hoje. A todos os outros — quem já o acompanhou, os
     * observadores, o responsável que não leciona, um colega, outra organização — responde
     * como se o aluno não existisse (404).
     */
    public function keepPedagogicalProfile(User $user, Student $student): Response
    {
        return app(StudentAccess::class)->keepsPedagogicalProfile($user, $student)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * Abrir a CADERNETA PEDAGÓGICA do aluno (docs/domain-model.md §10.22): quem trabalha hoje com
     * ele (StudentAccess::writesStudentNotebook) ou quem lá tem registos seus — esse lê só os
     * seus (StudentNotebookReader). A todos os outros — o responsável que não leciona, os
     * observadores, um colega, outra organização — responde como se o aluno não existisse (404).
     */
    public function openStudentNotebook(User $user, Student $student): Response
    {
        return app(StudentNotebookReader::class)->mayOpen($user, $student)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * Escrever um registo novo na caderneta: só quem tem HOJE uma relação com o aluno — leciona
     * uma turma atual dele sem ser observador, ou acompanha-o hoje. 404 aos outros.
     */
    public function writeStudentNotebook(User $user, Student $student): Response
    {
        return app(StudentAccess::class)->writesStudentNotebook($user, $student)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * Pode ser objeto de um acompanhamento criado pelo próprio (conta pessoal):
     * um aluno de uma turma que o utilizador leciona e, sendo ele o dono da conta
     * pessoal, qualquer aluno da sua própria conta — com ou sem turma (um aluno
     * criado em «EE/Inclusão» pode ainda não ter nenhuma). Numa instituição quem
     * escolhe o aluno é o responsável, que não passa por aqui.
     */
    public function accompany(User $user, Student $student): Response
    {
        if (app(StudentAccess::class)->teaches($user, $student)) {
            return Response::allow();
        }

        $organization = Organization::query()->find($student->organization_id);

        return $organization !== null && $organization->type === OrganizationType::Personal && $user->owns($organization)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * Corrigir a identificação de um aluno criado dentro de um acompanhamento
     * (pseudónimo, iniciais ou nome), E13. A mesma competência de CRIAR (conta
     * pessoal, o próprio) e a relação de quem acompanha hoje o aluno. Um aluno que
     * tem inscrições edita-se onde os alunos se editam hoje — não se abre um segundo
     * caminho — e numa instituição o aluno é da organização, não de quem acompanha.
     */
    public function editIdentification(User $user, Student $student): Response
    {
        $organization = Organization::query()->findOrFail($student->organization_id);

        $allowed = $organization->type === OrganizationType::Personal
            && $user->owns($organization)
            && app(StudentAccess::class)->currentAccompaniment($user, $student) !== null;

        if (! $allowed) {
            return Response::denyAsNotFound();
        }

        return $student->enrollments()->exists()
            ? Response::deny((string) __('Este aluno tem turmas: a identificação corrige-se na turma, onde os alunos se editam.'))
            : Response::allow();
    }

    /**
     * Corrigir o NOME de um aluno a partir do painel «Alunos»: exatamente quem já o corrige pela
     * turma (`SchoolClassPolicy::manageRoster` — leciona, sem ser como observador, uma turma NÃO
     * ARQUIVADA em que o aluno tem inscrição, seja qual for o estado dela). Nenhum poder novo: é a
     * mesma pergunta feita pelo aluno e não pela turma. Quem não pode responde como se o aluno não
     * existisse (404). Não dá o que `editIdentification` dá (voltar a «só o pseudónimo»): pela turma
     * o nome nunca se remove, e aqui também não.
     */
    public function renameFromClass(User $user, Student $student): Response
    {
        $allowed = $student->enrollments()
            ->inSchool()
            ->whereHas('schoolClass', fn (Builder $classes) => $classes
                ->whereNull('archived_at')
                ->whereHas('teachers', fn (Builder $teachers) => $teachers
                    ->whereKey($user->getKey())
                    ->where('class_teachers.role', '!=', 'observer')))
            ->exists();

        return $allowed ? Response::allow() : Response::denyAsNotFound();
    }

    /**
     * Corrigir o NOME a partir do painel «Alunos»: quem o corrige pela turma (`renameFromClass`)
     * OU quem o corrige a partir do acompanhamento (`editIdentification`: o dono da conta pessoal
     * que acompanha hoje um aluno ainda sem turmas). Nenhum poder novo — a união das duas regras
     * que já existem, para o aluno «Acompanhado sem turma» também poder ser corrigido no painel.
     * Quem não cumpre nenhuma responde como se o aluno não existisse (404).
     */
    public function renameFromDirectory(User $user, Student $student): Response
    {
        if ($this->renameFromClass($user, $student)->allowed() || $this->editIdentification($user, $student)->allowed()) {
            return Response::allow();
        }

        return Response::denyAsNotFound();
    }
}
