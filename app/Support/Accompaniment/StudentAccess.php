<?php

namespace App\Support\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * O ÚNICO SÍTIO onde se responde a «como se relaciona este utilizador com este
 * aluno?» (docs/domain-model.md §12.4). Lê sempre da base de dados, sem cache:
 * terminar um acompanhamento, ou o seu fim passar, retira o acesso no pedido
 * seguinte.
 *
 * AS DUAS ORIGENS, e só elas:
 *  - leciona uma turma do aluno (a regra de sempre, observadores incluídos, e
 *    qualquer inscrição: uma turma lecionada continua a ser lida depois de o
 *    aluno sair dela, como o diretório já fazia);
 *  - tem um acompanhamento VIGENTE (`Accompaniment::scopeCurrent`).
 *
 * O que NÃO é uma relação: pertencer à organização, ser o seu responsável,
 * ter acompanhado o aluno no passado. O responsável vê a LISTA das atribuições
 * porque as gere (AccompanimentPolicy), nunca o conteúdo.
 *
 * Quem decide o que cada relação PODE LER é a tabela de leitura
 * (StudentReadingTable), não este serviço.
 *
 * Todas as consultas correm dentro da organização resolvida (os modelos levam o
 * âmbito de organização).
 */
final class StudentAccess
{
    public function relation(User $user, Student $student): StudentRelation
    {
        return new StudentRelation(
            teaches: $this->teaches($user, $student),
            accompaniment: $this->currentAccompaniment($user, $student),
        );
    }

    /**
     * Leciona (ou observa) alguma turma em que o aluno tem ou teve inscrição.
     */
    public function teaches(User $user, Student $student): bool
    {
        return $student->enrollments()
            ->inSchool()
            ->whereHas('schoolClass.teachers', fn (Builder $teachers) => $teachers->whereKey($user->getKey()))
            ->exists();
    }

    /**
     * Pode ser participante de um apoio do horário DESTE utilizador (E13, EE08):
     * um aluno com inscrição ATIVA numa turma que o utilizador leciona sem ser
     * como observador (quem observa não escreve na turma), ou um aluno que ele
     * acompanha hoje. É a única regra de «quem pode entrar num apoio» — o
     * servidor valida-a, e quem não a cumpre responde exatamente como um aluno
     * que não existe.
     */
    public function maySupport(User $user, Student $student): bool
    {
        $teachesAsWriter = $student->enrollments()
            ->inSchool()
            ->where('status', EnrollmentStatus::Active)
            ->whereHas('schoolClass.teachers', fn (Builder $teachers) => $teachers
                ->whereKey($user->getKey())
                ->where('class_teachers.role', '!=', 'observer'))
            ->exists();

        return $teachesAsWriter || $this->currentAccompaniment($user, $student) !== null;
    }

    /**
     * Lê e escreve o PERFIL PEDAGÓGICO do aluno (interesses, potencialidades e atividades
     * externas; docs/domain-model.md §10.20, StudentReadingTable::PEDAGOGICAL_PROFILE): quem
     * tem HOJE uma relação com o aluno —
     *  - leciona, sem ser como observador, uma turma NÃO ARQUIVADA em que o aluno tem
     *    inscrição ATIVA (quem observa não escreve na turma; uma turma arquivada só se
     *    consulta; uma inscrição que terminou já não é uma relação de hoje); ou
     *  - acompanha-o hoje (`Accompaniment::scopeCurrent`).
     * Ler e escrever são a mesma porta, de propósito: o perfil é um só registo, de quem
     * trabalha hoje com o aluno. Quem já o acompanhou, os observadores, o responsável da
     * organização que não leciona e os colegas sem relação não o leem.
     */
    public function keepsPedagogicalProfile(User $user, Student $student): bool
    {
        return $this->teachesTodayAsWriter($user, $student) || $this->currentAccompaniment($user, $student) !== null;
    }

    /**
     * Escreve na CADERNETA PEDAGÓGICA do aluno (docs/domain-model.md §10.22) — e lê os registos
     * partilhados com «os professores do aluno»: quem tem HOJE uma relação com ele, a mesma
     * relação do perfil pedagógico (leciona, sem ser como observador, uma turma não arquivada em
     * que o aluno tem inscrição ativa, ou acompanha-o hoje). Avalia-se em cada pedido, sem cache:
     * quem deixa de lecionar o aluno, ou de o acompanhar, deixa de escrever e de ler o que foi
     * partilhado no pedido seguinte — fica-lhe só o que ele próprio escreveu
     * (StudentNotebookReader).
     */
    public function writesStudentNotebook(User $user, Student $student): bool
    {
        return $this->keepsPedagogicalProfile($user, $student);
    }

    /**
     * As turmas que o utilizador leciona HOJE ao aluno, sem ser como observador: não arquivadas,
     * com o aluno inscrito e ativo. São os contextos «turma» em que pode escrever na caderneta.
     *
     * @return Collection<int, SchoolClass>
     */
    public function classesTaughtTodayAsWriter(User $user, Student $student): Collection
    {
        return SchoolClass::query()
            ->inSchool()
            ->whereNull('archived_at')
            ->whereHas('enrollments', fn (Builder $enrollments) => $enrollments
                ->where('student_id', $student->getKey())
                ->where('status', EnrollmentStatus::Active))
            ->whereHas('teachers', fn (Builder $teachers) => $teachers
                ->whereKey($user->getKey())
                ->where('class_teachers.role', '!=', 'observer'))
            ->with('subject:id,name')
            ->orderBy('label')
            ->orderBy('id')
            ->get();
    }

    /**
     * Leciona hoje o aluno, sem ser como observador, numa turma não arquivada em que ele tem
     * inscrição ativa.
     */
    public function teachesTodayAsWriter(User $user, Student $student): bool
    {
        return $student->enrollments()
            ->inSchool()
            ->where('status', EnrollmentStatus::Active)
            ->whereHas('schoolClass', fn (Builder $classes) => $classes
                ->whereNull('archived_at')
                ->whereHas('teachers', fn (Builder $teachers) => $teachers
                    ->whereKey($user->getKey())
                    ->where('class_teachers.role', '!=', 'observer')))
            ->exists();
    }

    /**
     * O acompanhamento vigente do utilizador a este aluno, se houver. Havendo
     * vários (responsabilidades diferentes), o mais antigo — o que dá acesso é o
     * mesmo.
     */
    public function currentAccompaniment(User $user, Student $student): ?Accompaniment
    {
        return Accompaniment::query()
            ->current()
            ->forProfessional($user)
            ->where('student_id', $student->getKey())
            ->orderBy('id')
            ->first();
    }

    /**
     * Pode ler a história dos acompanhamentos ANTERIORES (já terminados) deste
     * aluno nesta organização — quem, com que responsabilidade, de quando a
     * quando, a informação partilhada e o que foi partilhado item a item enquanto
     * vigorava; nunca o `purpose`, o diário nem observações por partilhar
     * (StudentReadingTable::PREVIOUS_ACCOMPANIMENTS).
     *
     * Decisão de 2026-12-09: leem-na os professores das turmas do aluno
     * (observadores incluídos, como em `teaches`) e quem o acompanha HOJE.
     * Pertencer à organização, ser o seu responsável ou ter acompanhado o aluno
     * no passado não basta. Ler a história NUNCA dá o direito de agir sobre ela:
     * editar, terminar ou registar continuam a ser do acompanhamento vigente.
     */
    public function mayReadAccompanimentHistory(User $user, Student $student): bool
    {
        return $this->teaches($user, $student) || $this->currentAccompaniment($user, $student) !== null;
    }

    /**
     * A MESMA REGRA de `mayReadAccompanimentHistory`, para vários alunos de uma vez (duas
     * consultas, seja qual for o número de alunos): os ids dos alunos cuja história o
     * utilizador lê — leciona (ou observa) uma turma em que o aluno tem ou teve inscrição,
     * ou acompanha-o hoje.
     *
     * @param  array<int, int>  $studentIds
     * @return array<int, true> id do aluno → true
     */
    public function readsAccompanimentHistoryOf(User $user, array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        $taught = Enrollment::query()
            ->inSchool()
            ->whereIn('student_id', $studentIds)
            ->whereHas('schoolClass.teachers', fn (Builder $teachers) => $teachers->whereKey($user->getKey()))
            ->pluck('student_id');

        $accompanied = Accompaniment::query()
            ->current()
            ->forProfessional($user)
            ->whereIn('student_id', $studentIds)
            ->pluck('student_id');

        return array_fill_keys(
            $taught->merge($accompanied)->map(fn ($id): int => (int) $id)->unique()->values()->all(),
            true,
        );
    }

    /**
     * Os alunos a que o utilizador chega por acompanhamento vigente — para o
     * diretório e para a lista «Alunos acompanhados».
     *
     * @param  Builder<Student>  $query
     */
    public function scopeAccompaniedBy(Builder $query, User $user): void
    {
        $query->whereIn(
            $query->getModel()->qualifyColumn('id'),
            Accompaniment::query()->current()->forProfessional($user)->select('student_id'),
        );
    }
}
