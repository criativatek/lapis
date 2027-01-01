<?php

namespace App\Actions\DataImports;

use App\Models\Organization;
use App\Models\Student;
use App\Services\StudentEnrollmentService;
use App\Support\Students\AbsorbedStudents;

/**
 * Encontra (ou cria) o aluno de um participante de apoio ao restaurar o schema
 * v34 (E13, incremento D). Pela ordem de `WriteAccompaniments`:
 *
 *  1. um aluno do ficheiro que ESTE restauro escreveu ou encontrou;
 *  2. um aluno do destino com o mesmo ulid — ou, se o ulid pertence a outra
 *     organização, com o mesmo pseudónimo (reimportar reencontra-o);
 *  3. senão, cria-o SEM turma, com a identificação que o ficheiro levava.
 *
 * Uma instância vive o tempo de um restauro: o mesmo aluno que aparece em vários
 * apoios e sessões cria-se uma só vez.
 */
class SupportStudentResolver
{
    /** @var array<string, int> */
    private array $created = [];

    public function __construct(protected StudentEnrollmentService $students) {}

    /**
     * @param  array{ulid: string, pseudonym_code: string, display_name: string|null, birth_date?: string|null}  $embedded
     * @param  array<string, int>  $studentsByUlid  os alunos que este restauro escreveu ou encontrou
     */
    public function resolve(array $embedded, array $studentsByUlid, Organization $organization): int
    {
        $ulid = $embedded['ulid'];

        if (isset($studentsByUlid[$ulid])) {
            return (int) $studentsByUlid[$ulid];
        }

        if (isset($this->created[$ulid])) {
            return $this->created[$ulid];
        }

        // O aluno com este ulid, ou o que o absorveu (MergeStudents): nunca se recria um registo unido.
        $byUlid = AbsorbedStudents::idForUlid((int) $organization->getKey(), $ulid);

        if ($byUlid !== null) {
            return $byUlid;
        }

        $ulidElsewhere = Student::query()->withoutGlobalScopes()->where('ulid', $ulid)->exists();

        if ($ulidElsewhere) {
            $byCode = Student::query()->where('pseudonym_code', $embedded['pseudonym_code'])->value('id');

            if ($byCode !== null) {
                return $this->created[$ulid] = (int) $byCode;
            }
        }

        $taken = Student::query()->where('pseudonym_code', $embedded['pseudonym_code'])->exists();

        $student = new Student;
        $student->forceFill([
            'ulid' => $ulidElsewhere ? null : $ulid,
            'pseudonym_code' => $taken ? $this->students->newPseudonymCode() : $embedded['pseudonym_code'],
        ]);
        $student->save();

        if ($embedded['display_name'] !== null) {
            $student->identity()->create([
                'organization_id' => $organization->getKey(),
                'display_name' => $embedded['display_name'],
                // Schema v62 — absent in an older file.
                'birth_date' => $embedded['birth_date'] ?? null,
            ]);
        }

        return $this->created[$ulid] = (int) $student->getKey();
    }
}
