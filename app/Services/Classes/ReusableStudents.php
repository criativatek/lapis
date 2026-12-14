<?php

namespace App\Services\Classes;

use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\Students\PossibleStudents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * OS ALUNOS QUE UM PROFESSOR PODE INSCREVER NUMA TURMA DE APOIO — sem os criar
 * de novo.
 *
 * O ÂMBITO É O QUE O PRODUTO JÁ AUTORIZA, e não um novo. Um aluno é visível a
 * um professor quando tem uma inscrição ATIVA numa turma que esse professor
 * leciona — é exatamente a regra de StudentPolicy::viewPhoto(). Aqui junta-se
 * mais duas condições: a turma de origem não está arquivada e é do MESMO ANO
 * LETIVO da turma de apoio. Nunca «todos os alunos da organização»: numa
 * escola com vários professores, isso daria a cada um os nomes das turmas dos
 * colegas (§23, «só as minhas turmas»). Outra organização nem chega a entrar —
 * o scope de tenant já a esconde (ADR-0002).
 *
 * A PESQUISA É FEITA EM PHP, DE PROPÓSITO. O nome está cifrado em repouso
 * (ADR-0004) e o índice cego só serve para igualdade exata; uma pesquisa
 * progressiva por «joã» não existe em SQL. O conjunto decifrado está limitado
 * às turmas deste professor neste ano — dezenas ou poucas centenas de linhas —
 * e o browser recebe no máximo MAX_RESULTS, nunca a lista inteira.
 *
 * NUNCA ESCOLHE. Dois «João Silva» aparecem os dois, cada um com as suas
 * turmas e o seu n.º; é o professor quem diz qual é (§3.3).
 */
class ReusableStudents
{
    public const MAX_RESULTS = 20;

    public const MINIMUM_QUERY_LENGTH = 2;

    /**
     * As inscrições ativas que tornam um aluno reutilizável por este professor
     * para esta turma. A pergunta existe uma vez, aqui, e serve à pesquisa e à
     * verificação do servidor quando o ULID volta.
     *
     * @return Builder<Enrollment>
     */
    public function authorizingEnrollments(SchoolClass $supportClass, User $teacher): Builder
    {
        return Enrollment::query()
            ->active()
            ->where('class_id', '!=', $supportClass->getKey())
            ->whereHas('schoolClass', fn (Builder $classes) => $classes
                ->where('academic_year_id', $supportClass->academic_year_id)
                ->whereNull('archived_at')
                ->whereHas('teachers', fn (Builder $teachers) => $teachers->whereKey($teacher->getKey())));
    }

    /**
     * O aluno com este ULID, se — e só se — este professor o pode inscrever
     * nesta turma. Null em todos os outros casos, sem distinguir «não existe»
     * de «não é seu»: a resposta não confirma a existência de ninguém.
     */
    public function find(SchoolClass $supportClass, User $teacher, string $studentUlid): ?Student
    {
        return Student::query()
            ->where('ulid', $studentUlid)
            ->whereIn('id', $this->authorizingEnrollments($supportClass, $teacher)->select('student_id'))
            ->with('identity')
            ->first();
    }

    /**
     * @return list<array{ulid: string, name: string, process_number: string|null, photo_url: string|null, origins: list<array{label: string, class_number: int|null}>, already_in_class: bool}>
     */
    public function search(SchoolClass $supportClass, User $teacher, string $query): array
    {
        $needle = $this->normalize($query);

        if (mb_strlen($needle) < self::MINIMUM_QUERY_LENGTH) {
            return [];
        }

        /** @var Collection<int, Enrollment> $origins */
        $origins = $this->authorizingEnrollments($supportClass, $teacher)
            ->with(['schoolClass:id,label', 'student.identity'])
            ->get();

        $alreadyInClass = array_flip(array_map(
            intval(...),
            $supportClass->activeEnrollments()->pluck('student_id')->all(),
        ));

        return array_values($origins
            ->groupBy('student_id')
            ->map(function (Collection $enrollments) use ($alreadyInClass): array {
                /** @var Enrollment $first */
                $first = $enrollments->first();
                $student = $first->student;

                return [
                    'ulid' => $student->ulid,
                    'name' => $student->identity->display_name ?? '',
                    'process_number' => $student->processNumber(),
                    'photo_url' => $student->photoUrl(),
                    'origins' => array_values($enrollments
                        ->map(fn (Enrollment $enrollment): array => [
                            'label' => $enrollment->schoolClass->label,
                            'class_number' => $enrollment->class_number,
                        ])
                        ->sortBy('label')
                        ->all()),
                    'already_in_class' => isset($alreadyInClass[$student->id]),
                ];
            })
            ->filter(fn (array $row): bool => $row['name'] !== '' && (
                str_contains($this->normalize($row['name']), $needle)
                || ($row['process_number'] !== null && str_contains($this->normalize($row['process_number']), $needle))
            ))
            ->sortBy(fn (array $row): string => $this->normalize($row['name']))
            ->take(self::MAX_RESULTS)
            ->all());
    }

    /**
     * A pesquisa de «Adicionar aluno existente» em QUALQUER turma: os alunos das
     * turmas do professor (`search`) e, a seguir, os que ele acompanha hoje e —
     * numa conta pessoal de que é dono — os da conta que nunca tiveram turma
     * (PossibleStudents). Nunca mais do que MAX_RESULTS, e sem repetir ninguém.
     *
     * @return list<array<string, mixed>>
     */
    public function searchEverywhere(SchoolClass $class, User $teacher, string $query): array
    {
        $rows = $this->search($class, $teacher, $query);
        $seen = array_flip(array_column($rows, 'ulid'));

        foreach (app(PossibleStudents::class)->search($teacher, $query, $class) as $row) {
            if (isset($seen[$row['ulid']]) || ! ($row['accompanied'] || $row['without_class'])) {
                continue;
            }

            $rows[] = [
                'ulid' => $row['ulid'],
                'name' => $row['name'],
                'process_number' => $row['process_number'],
                'photo_url' => $row['photo_url'],
                'origins' => $row['origins'],
                'already_in_class' => $row['already_in_class'],
                'accompanied' => $row['accompanied'],
            ];
        }

        usort($rows, fn (array $a, array $b): int => $this->normalize($a['name']) <=> $this->normalize($b['name']));

        return array_slice($rows, 0, self::MAX_RESULTS);
    }

    /**
     * O aluno que este professor pode inscrever nesta turma: um dos das suas
     * turmas (`find`) ou um dos que o âmbito de PossibleStudents lhe dá.
     */
    public function findEverywhere(SchoolClass $class, User $teacher, string $studentUlid): ?Student
    {
        return $this->find($class, $teacher, $studentUlid) ?? app(PossibleStudents::class)->find($teacher, $studentUlid);
    }

    /**
     * DE ONDE VEM CADA ALUNO DE UMA TURMA DE APOIO — a turma e o n.º dele lá.
     *
     * O mesmo âmbito da pesquisa (`authorizingEnrollments`): inscrição ativa,
     * mesmo ano letivo, turma não arquivada e lecionada por este professor. Uma
     * turma de um colega nunca aparece, nem sequer pelo nome. E só turmas
     * regulares: outra turma de apoio onde o aluno também está não é «origem».
     *
     * SÓ LEITURA. O n.º mostrado é o da inscrição de origem e fica lá; a
     * inscrição na turma de apoio tem o seu, que não é tocado. Um aluno com
     * duas origens mostra as duas — escolher uma seria inventar.
     *
     * @param  list<int>  $studentIds
     * @return array<int, list<array{label: string, class_number: int|null}>>
     */
    public function originsFor(SchoolClass $supportClass, User $teacher, array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        return $this->authorizingEnrollments($supportClass, $teacher)
            ->whereIn('student_id', $studentIds)
            ->whereHas('schoolClass', fn (Builder $classes) => $classes->where('is_support_class', false))
            ->with('schoolClass:id,label')
            ->get()
            ->groupBy('student_id')
            ->map(fn (Collection $enrollments): array => array_values($enrollments
                ->map(fn (Enrollment $enrollment): array => [
                    'label' => $enrollment->schoolClass->label,
                    'class_number' => $enrollment->class_number,
                ])
                ->sortBy('label')
                ->all()))
            ->all();
    }

    /**
     * TRAZER ALUNOS DE UMA TURMA ANTERIOR — as turmas de onde se pode trazer.
     *
     * Só turmas que ESTE professor leciona e em que escreve (um observador não
     * traz alunos de uma turma que só consulta), de anos letivos ANTERIORES ao
     * da turma de destino, regulares e da mesma organização (o scope de tenant
     * trata das outras, ADR-0002). Pode estar arquivada: é o estado normal de
     * uma turma do ano passado. É o contrário do âmbito de `authorizingEnrollments`
     * (turmas de apoio: o mesmo ano) e por isso é uma pergunta à parte — não
     * altera nada do que a turma de apoio vê.
     *
     * @return Builder<SchoolClass>
     */
    public function previousClassesQuery(SchoolClass $target, User $teacher): Builder
    {
        return SchoolClass::query()
            ->writtenBy($teacher)
            ->where('is_support_class', false)
            ->whereKeyNot($target->getKey())
            ->whereHas('academicYear', fn (Builder $years) => $years
                ->where('starts_on', '<', $target->academicYear->starts_on->toDateString()));
    }

    /**
     * A turma de origem com este ULID, se — e só se — se pode trazer alunos dela
     * para esta turma. Null em todos os outros casos, sem distinguir «não existe»
     * de «não é sua».
     */
    public function findPreviousClass(SchoolClass $target, User $teacher, string $ulid): ?SchoolClass
    {
        return $this->previousClassesQuery($target, $teacher)->where('ulid', $ulid)->first();
    }

    /**
     * @return list<array{ulid: string, label: string, academic_year: string, students_count: int}>
     */
    public function previousClasses(SchoolClass $target, User $teacher): array
    {
        return $this->previousClassesQuery($target, $teacher)
            ->with('academicYear:id,label,starts_on')
            ->withCount(['enrollments as students_count' => fn (Builder $enrollments) => $enrollments->active()])
            ->get()
            ->sortBy([
                fn (SchoolClass $a, SchoolClass $b): int => $b->academicYear->starts_on <=> $a->academicYear->starts_on,
                ['label', 'asc'],
            ])
            ->map(fn (SchoolClass $class): array => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'academic_year' => $class->academicYear->label,
                'students_count' => (int) $class->students_count,
            ])
            ->values()
            ->all();
    }

    /**
     * Os alunos ATIVOS da turma de origem, para o professor escolher — só leitura.
     * Quem já está ativo na turma de destino vem marcado e não se pode escolher
     * (nunca duplicar uma inscrição ativa).
     *
     * @return list<array{ulid: string, name: string, class_number: int|null, process_number: string|null, photo_url: string|null, already_in_class: bool}>
     */
    public function previousClassStudents(SchoolClass $source, SchoolClass $target): array
    {
        $alreadyInClass = array_flip(array_map(
            intval(...),
            $target->activeEnrollments()->pluck('student_id')->all(),
        ));

        return $source->activeEnrollments()
            ->with('student.identity')
            ->inClassOrder()
            ->get()
            ->map(fn (Enrollment $enrollment): array => [
                'ulid' => $enrollment->student->ulid,
                'name' => $enrollment->student->identity->display_name ?? '(sem identidade)',
                'class_number' => $enrollment->class_number,
                'process_number' => $enrollment->student->processNumber(),
                'photo_url' => $enrollment->student->photoUrl(),
                'already_in_class' => isset($alreadyInClass[$enrollment->student_id]),
            ])
            ->values()
            ->all();
    }

    /**
     * Os alunos escolhidos, verificados de novo: só os que têm hoje uma inscrição
     * ATIVA na turma de origem. Um ULID de outra turma, de outra organização ou
     * forjado simplesmente não volta.
     *
     * @param  list<string>  $studentUlids
     * @return Collection<int, Student>
     */
    public function findInPreviousClass(SchoolClass $source, array $studentUlids): Collection
    {
        return Student::query()
            ->whereIn('ulid', $studentUlids)
            ->whereIn('id', $source->activeEnrollments()->select('student_id'))
            ->with('identity')
            ->get();
    }

    /**
     * «João» encontra «joao» e vice-versa: sem acentos, minúsculas, espaços
     * comprimidos.
     */
    protected function normalize(string $value): string
    {
        return Str::of($value)->ascii()->lower()->squish()->toString();
    }
}
