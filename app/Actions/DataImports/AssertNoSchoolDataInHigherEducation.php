<?php

namespace App\Actions\DataImports;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Support\Import\Backup\UnresolvedRestoreReferenceException;

/**
 * O1, à escrita — o par de `WriteHigherEducation::assertHigherEducationClass()` no sentido inverso.
 *
 * O plano já recusa os dados de modelo escolar cuja turma, inscrição ou ano de destino é do Ensino Superior.
 * Esta verificação não confia nele: depois de gravados os anos, as turmas e as inscrições, e antes de qualquer
 * dado escolar, lê o NÍVEL REAL do ano de cada destino e, se uma linha a gravar cair num ano ou numa unidade
 * do superior, o restauro falha e a transação reverte — nada fica gravado a meio.
 */
final class AssertNoSchoolDataInHigherEducation
{
    /** Domínios que não são dados de modelo escolar (ou que já foram gravados e são o próprio destino). */
    private const NOT_SCHOOL = ['academic_years', 'subjects', 'classes', 'students', 'enrollments'];

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     * @param  array<string, int>  $classIdsByUlid
     * @param  array<string, int>  $enrollmentIdsByUlid
     * @param  array<string, int>  $academicYearIdsByUlid
     */
    public function assert(array $rows, array $classIdsByUlid, array $enrollmentIdsByUlid, array $academicYearIdsByUlid): void
    {
        $higherYearIds = array_flip(AcademicYear::query()->forHigherEducation()->pluck('id')->all());

        if ($higherYearIds === []) {
            return;
        }

        $higherClassIds = array_flip(SchoolClass::query()->whereIn('academic_year_id', array_keys($higherYearIds))->pluck('id')->all());
        $higherEnrollmentIds = $higherClassIds === [] ? [] : array_flip(Enrollment::query()->whereIn('class_id', array_keys($higherClassIds))->pluck('id')->all());

        foreach ($rows as $domain => $domainRows) {
            if (in_array($domain, self::NOT_SCHOOL, true) || str_starts_with($domain, 'higher_education_')) {
                continue;
            }

            foreach ($domainRows as $row) {
                if (! in_array($row['classification'] ?? null, ['new', 'recover'], true)) {
                    continue;
                }

                $classId = $this->id($row, 'class', $classIdsByUlid);
                $enrollmentId = $this->id($row, 'enrollment', $enrollmentIdsByUlid);
                $yearId = $this->id($row, 'academic_year', $academicYearIdsByUlid);

                if (($classId !== null && isset($higherClassIds[$classId]))
                    || ($enrollmentId !== null && isset($higherEnrollmentIds[$enrollmentId]))
                    || ($yearId !== null && isset($higherYearIds[$yearId]))) {
                    throw UnresolvedRestoreReferenceException::for("destino escolar de {$domain} (é do Ensino Superior)");
                }

                // Os participantes de uma estratégia de grupo são inscrições também: o plano já retira os das
                // unidades do superior (com aviso); aqui não se confia nisso.
                foreach ($this->participantIds($row, $enrollmentIdsByUlid) as $participantId) {
                    if (isset($higherEnrollmentIds[$participantId])) {
                        throw UnresolvedRestoreReferenceException::for("participante de {$domain} (é do Ensino Superior)");
                    }
                }
            }
        }
    }

    /**
     * The classes of the restore that are NOT higher education units, for the writers whose class is only an
     * optional reference (a support activity, a session, a notebook entry): with a unit, the reference is left
     * out — the record is the teacher's own, and never hangs from a unit.
     *
     * @param  array<string, int>  $classIdsByUlid
     * @return array<string, int>
     */
    public function schoolClasses(array $classIdsByUlid): array
    {
        if ($classIdsByUlid === []) {
            return [];
        }

        $higherClassIds = array_flip(SchoolClass::query()->whereIn('id', array_values($classIdsByUlid))
            ->whereIn('academic_year_id', AcademicYear::query()->forHigherEducation()->select('academic_years.id'))->pluck('id')->all());

        return array_filter($classIdsByUlid, fn (int $id): bool => ! isset($higherClassIds[$id]));
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, int>  $enrollmentIdsByUlid
     * @return list<int>
     */
    private function participantIds(array $row, array $enrollmentIdsByUlid): array
    {
        $ulids = $row['participant_enrollment_ulids'] ?? null;

        if (! is_array($ulids)) {
            return [];
        }

        $ids = [];
        foreach ($ulids as $ulid) {
            if (is_string($ulid) && isset($enrollmentIdsByUlid[$ulid])) {
                $ids[] = $enrollmentIdsByUlid[$ulid];
            }
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, int>  $idsByUlid
     */
    private function id(array $row, string $reference, array $idsByUlid): ?int
    {
        $id = $row["{$reference}_id"] ?? null;

        if (is_int($id) || (is_string($id) && ctype_digit($id))) {
            return (int) $id;
        }

        $ulid = $row["{$reference}_ulid"] ?? null;

        return is_string($ulid) && isset($idsByUlid[$ulid]) ? $idsByUlid[$ulid] : null;
    }
}
