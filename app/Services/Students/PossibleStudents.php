<?php

namespace App\Services\Students;

use App\Models\Accompaniment;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Support\Students\StudentLikeness;
use App\Support\SupportSessions\ReservedAreas;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * «ESTE ALUNO JÁ EXISTE?» — os alunos parecidos com um que se vai criar, e a
 * pesquisa dos alunos a que um utilizador já chega, para os poder usar em vez
 * de criar de novo. Um aluno tem uma identidade única na organização.
 *
 * SUGERE, NUNCA DECIDE. Dois homónimos são duas pessoas; o resultado serve para
 * perguntar ao professor, nunca para escolher por ele (StudentLikeness).
 *
 * O ÂMBITO É O QUE O PRODUTO JÁ AUTORIZA, e não um novo — nunca «todos os
 * alunos da organização» a quem não é dono dela:
 *  - os alunos com inscrição ATIVA numa turma não arquivada que o utilizador
 *    leciona, sem ser como observador;
 *  - os alunos que acompanha HOJE (StudentAccess::currentAccompaniment);
 *  - numa conta pessoal de que é dono, todos os alunos da conta, com e sem
 *    turma. Numa instituição nunca.
 * Outra organização nem chega a entrar: o âmbito de organização esconde-a. Um
 * aluno fora do âmbito responde como um que não existe.
 *
 * O NOME ESTÁ CIFRADO EM REPOUSO (ADR-0004): compara-se em PHP, com os
 * identificadores carregados de uma vez (sem uma consulta por aluno). O âmbito
 * lê-se uma vez por instância e por utilizador; `find()` volta sempre à base de
 * dados, porque é ele que autoriza.
 */
class PossibleStudents
{
    public const MAX_RESULTS = 20;

    public const MINIMUM_QUERY_LENGTH = 2;

    /** @var array<int, Collection<int, array<string, mixed>>> */
    private array $pools = [];

    public function __construct(protected CurrentOrganization $currentOrganization) {}

    /**
     * Os alunos do âmbito do utilizador, parecidos com este. Sem nome, não há
     * nada a comparar (um pseudónimo puro não avisa); um n.º de processo ou uma
     * data de nascimento diferentes separam duas pessoas, seja qual for o nome.
     *
     * Com `$class`, cada linha diz se o aluno já está ativo nessa turma — e
     * nesse caso não se oferece para ser usado.
     *
     * @return list<array<string, mixed>>
     */
    public function candidates(User $user, ?string $name, ?string $processNumber = null, ?string $birthDate = null, ?SchoolClass $class = null, bool $refresh = false): array
    {
        $name = trim((string) $name);

        if ($name === '') {
            return [];
        }

        $inClass = $this->activeIn($class);
        $rows = [];
        $pool = $refresh ? $this->loadPool($user) : $this->pool($user);

        foreach ($pool as $row) {
            if ($row['_name'] === '') {
                continue;
            }

            $likeness = StudentLikeness::compare(
                $name, $row['_name'],
                $processNumber, $row['process_number'],
                $birthDate, $row['_birth_date'],
            );

            if ($likeness === null) {
                continue;
            }

            // Um colega da MESMA turma com um nome só parecido («Ana Costa» e «Ana Rita
            // Costa») são, por regra, duas pessoas: avisar a cada linha de uma lista
            // ensinava a ignorar o aviso. O mesmo nome completo continua a avisar.
            if ($likeness === StudentLikeness::SIMILAR && isset($inClass[$row['_id']])) {
                continue;
            }

            $rows[] = $this->present($row) + [
                'likeness' => $likeness,
                'already_in_class' => isset($inClass[$row['_id']]),
            ];
        }

        usort($rows, fn (array $a, array $b): int => [$a['likeness'] === StudentLikeness::SAME ? 0 : 1, $a['name']] <=> [$b['likeness'] === StudentLikeness::SAME ? 0 : 1, $b['name']]);

        return array_slice($rows, 0, self::MAX_RESULTS);
    }

    /**
     * O aluno com este ULID, se — e só se — este utilizador chega a ele. Null em
     * todos os outros casos, sem distinguir «não existe» de «não é seu».
     */
    public function find(User $user, string $ulid): ?Student
    {
        return $this->scope($user)
            ->where('ulid', $ulid)
            ->with('identity')
            ->first();
    }

    /**
     * Pesquisa por nome, pseudónimo ou n.º de processo (parte, sem acentos nem
     * maiúsculas). Mínimo de duas letras, máximo de vinte resultados.
     *
     * @return list<array<string, mixed>>
     */
    public function search(User $user, string $query, ?SchoolClass $class = null): array
    {
        $needle = $this->normalize($query);

        if (mb_strlen($needle) < self::MINIMUM_QUERY_LENGTH) {
            return [];
        }

        $inClass = $this->activeIn($class);

        return array_values($this->pool($user)
            ->filter(fn (array $row): bool => str_contains($this->normalize($row['_name']), $needle)
                || str_contains($this->normalize($row['pseudonym']), $needle)
                || ($row['process_number'] !== null && str_contains($this->normalize($row['process_number']), $needle)))
            ->sortBy(fn (array $row): string => $this->normalize($row['name']))
            ->take(self::MAX_RESULTS)
            ->map(fn (array $row): array => $this->present($row) + ['already_in_class' => isset($inClass[$row['_id']])])
            ->all());
    }

    /**
     * A pergunta «a que alunos chega este utilizador?», uma vez, como consulta.
     *
     * @return Builder<Student>
     */
    public function scope(User $user): Builder
    {
        $organization = $this->currentOrganization->get();

        // Em acesso técnico, a Educação Especial e Inclusão é reservada: só os alunos que vêm de
        // turmas. Nem os que se leem por um acompanhamento, nem os que só existem por terem um
        // (criados fora de uma turma).
        if (! ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT)) {
            return $this->ownsPersonalAccount($user, $organization)
                ? Student::query()->whereHas('enrollments')
                : Student::query()->whereIn('id', $this->teachingEnrollments($user)->select('student_id'));
        }

        if ($this->ownsPersonalAccount($user, $organization)) {
            return Student::query();
        }

        return Student::query()->where(fn (Builder $students) => $students
            ->whereIn('id', $this->teachingEnrollments($user)->select('student_id'))
            ->orWhereIn('id', Accompaniment::query()->current()->forProfessional($user)->select('student_id')));
    }

    /** Conta pessoal de que o utilizador é dono: vê todos os alunos da conta. */
    public function ownsPersonalAccount(User $user, Organization $organization): bool
    {
        return $organization->type === OrganizationType::Personal && $user->owns($organization);
    }

    /**
     * As inscrições ativas que fazem de um aluno «um aluno que leciono»: turma
     * não arquivada, lecionada sem ser como observador (numa conta pessoal de
     * que é dono, qualquer turma da conta).
     *
     * @return Builder<Enrollment>
     */
    protected function teachingEnrollments(User $user): Builder
    {
        $all = $this->ownsPersonalAccount($user, $this->currentOrganization->get());

        return Enrollment::query()
            ->active()
            ->inSchool()
            ->whereHas('schoolClass', fn (Builder $classes) => $classes
                ->whereNull('archived_at')
                ->when(! $all, fn (Builder $query) => $query->whereHas('teachers', fn (Builder $teachers) => $teachers
                    ->whereKey($user->getKey())
                    ->where('class_teachers.role', '!=', 'observer'))));
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    protected function pool(User $user): Collection
    {
        return $this->pools[$user->getKey()] ??= $this->loadPool($user);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    protected function loadPool(User $user): Collection
    {
        $students = $this->scope($user)->with('identity')->get();
        $ids = $students->modelKeys();

        $enrollments = $this->teachingEnrollments($user)
            ->whereIn('student_id', $ids)
            ->with('schoolClass:id,label')
            ->get()
            ->groupBy('student_id');

        // Os que nunca tiveram uma inscrição: criados fora de uma turma (EE/Inclusão).
        $enrolledAtAll = array_flip(array_map(intval(...), Enrollment::query()
            ->whereIn('student_id', $ids)
            ->distinct()
            ->pluck('student_id')
            ->all()));

        $accompanied = ! ReservedAreas::canRead(ReservedAreas::ACCOMPANIMENT) ? [] : array_flip(array_map(intval(...), Accompaniment::query()
            ->current()
            ->forProfessional($user)
            ->whereIn('student_id', $ids)
            ->pluck('student_id')
            ->all()));

        /** @var array<int, array<string, mixed>> $rows */
        $rows = [];

        foreach ($students as $student) {
            $own = $enrollments->get($student->getKey(), collect());

            $rows[] = [
                '_id' => (int) $student->getKey(),
                '_name' => trim((string) $student->identity?->display_name),
                '_birth_date' => $student->identity?->birth_date?->toDateString(),
                'ulid' => $student->ulid,
                'name' => $student->identificationLabel(),
                'pseudonym' => $student->pseudonym_code,
                'process_number' => $student->processNumber(),
                'photo_url' => $own->isNotEmpty() ? $student->photoUrl() : null,
                'origins' => array_values($own
                    ->map(fn (Enrollment $enrollment): array => [
                        'label' => $enrollment->schoolClass->label,
                        'class_number' => $enrollment->class_number,
                    ])
                    ->sortBy('label')
                    ->all()),
                'accompanied' => isset($accompanied[$student->getKey()]),
                // Nunca teve turma: um aluno criado fora de uma turma.
                'without_class' => ! isset($enrolledAtAll[$student->getKey()]),
            ];
        }

        return collect($rows);
    }

    /**
     * A forma de linha de ReusableStudents, mais o pseudónimo, se o utilizador
     * acompanha o aluno hoje e se nunca teve turma.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function present(array $row): array
    {
        return array_filter($row, fn (string $key): bool => ! str_starts_with($key, '_'), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @return array<int, true>
     */
    protected function activeIn(?SchoolClass $class): array
    {
        if ($class === null) {
            return [];
        }

        return array_fill_keys(array_map(intval(...), $class->activeEnrollments()->pluck('student_id')->all()), true);
    }

    protected function normalize(string $value): string
    {
        return Str::of($value)->ascii()->lower()->squish()->toString();
    }
}
