<?php

namespace App\Actions\Privacy;

use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\StudentPhotoService;
use App\Support\Students\StudentReferences;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Eliminação assistida e TOTAL de um estudante numa unidade curricular : classificações,
 * exames, acréscimo, histórico, retificações e inscrições. Irreversível fora de uma cópia de segurança.
 * A identidade só sai se nada mais no registo do estudante depender dela.
 * Perante qualquer registo que este procedimento não conheça, para sem escrever nada.
 */
class DeleteStudentFromUnit
{
    public const EVENT = 'privacy.student_unit_deleted';

    /** As tabelas que este procedimento sabe apagar, pela ordem em que as apaga. */
    private const KNOWN = [
        'higher_education_score_events',
        'higher_education_corrections',
        'higher_education_exam_attempts',
        'higher_education_improvements',
        'higher_education_component_scores',
    ];

    /** As tabelas cujas referências se procuram antes de apagar. */
    private const PARENTS = [
        'enrollments',
        'higher_education_exam_attempts',
        'higher_education_component_scores',
        'higher_education_improvements',
    ];

    public function __construct(private AuditLog $audit, private StudentPhotoService $photos) {}

    /**
     * @return array{enrollments: list<string>, other_enrollments: int, rows: array<string, int>, unknown: list<string>,
     *     linked_records: array<string, int>, identity_will_be_deleted: bool, identity_reason: string, photo_will_be_deleted: bool}
     */
    public function inspect(Student $student, SchoolClass $class): array
    {
        // TODAS as inscrições do estudante nesta unidade (uma anulada e outra atual, por exemplo).
        $enrollments = $student->enrollments()->where('class_id', $class->getKey())->orderBy('id')->get();
        $enrollmentIds = $enrollments->pluck('id')->all();

        $ids = ['enrollments' => $enrollmentIds];
        foreach (array_slice(self::PARENTS, 1) as $table) {
            $ids[$table] = DB::table($table)->whereIn('enrollment_id', $enrollmentIds)->pluck('id')->all();
        }

        $rows = [];
        $unknown = [];
        foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false) as $table) {
            foreach (Schema::getForeignKeys($table) as $key) {
                $parent = $key['foreign_table'];
                if (! isset($ids[$parent]) || $ids[$parent] === []) {
                    continue;
                }

                $column = $key['columns'][0];
                $count = DB::table($table)->whereIn($column, $ids[$parent])->count();
                if ($count === 0) {
                    continue;
                }

                $rows["{$table}.{$column}"] = $count;
                if (! in_array($table, self::KNOWN, true)) {
                    $unknown[] = "{$table}.{$column}";
                }
            }
        }

        $otherEnrollments = $student->enrollments()->where('class_id', '!=', $class->getKey())->count();
        $linked = $this->linkedRecords($student);
        $reason = match (true) {
            $student->identity === null => 'no_identity',
            $otherEnrollments > 0 => 'other_enrollments',
            $linked !== [] => 'linked_records',
            default => 'nothing_else_depends_on_it',
        };

        return [
            'enrollments' => array_values($enrollments->pluck('ulid')->all()),
            'other_enrollments' => $otherEnrollments,
            'rows' => $rows,
            'unknown' => $unknown,
            'linked_records' => $linked,
            'identity_will_be_deleted' => $reason === 'nothing_else_depends_on_it',
            'identity_reason' => $reason,
            'photo_will_be_deleted' => $reason === 'nothing_else_depends_on_it' && filled($student->identity->photo_path),
        ];
    }

    /**
     * Registos ligados diretamente ao estudante, fora das inscrições (acompanhamento, caderneta,
     * objetivos, perfil…). O inventário é o de StudentReferences; o rasto de uniões trata-se à parte.
     *
     * @return array<string, int>
     */
    private function linkedRecords(Student $student): array
    {
        $counts = [];
        foreach (array_diff(StudentReferences::known(), ['enrollments', 'student_identities', 'student_merges', 'student_distinctions']) as $table) {
            $count = DB::table($table)->where('student_id', $student->getKey())->count();
            if ($count > 0) {
                $counts[$table] = $count;
            }
        }

        return $counts;
    }

    public function apply(Student $student, SchoolClass $class, User $operator, int $instructedBy, string $reference): void
    {
        $orphanedPhoto = DB::transaction(function () use ($student, $class, $operator, $instructedBy, $reference): ?string {
            $found = $this->inspect($student, $class);

            if ($found['unknown'] !== [] || $found['enrollments'] === []) {
                throw new \RuntimeException('Há registos que este procedimento não conhece, ou não há inscrição: nada foi eliminado.');
            }

            $enrollmentIds = $student->enrollments()->where('class_id', $class->getKey())->pluck('id')->all();
            $deleted = [];
            foreach (self::KNOWN as $table) {
                $deleted[$table] = DB::table($table)
                    ->where('organization_id', $student->organization_id)->whereIn('enrollment_id', $enrollmentIds)->delete();
            }
            $deleted['enrollments'] = DB::table('enrollments')
                ->where('organization_id', $student->organization_id)->whereIn('id', $enrollmentIds)->delete();

            $photo = null;
            if ($found['identity_will_be_deleted']) {
                $photo = $student->identity?->photo_path;
                $student->identity?->delete();
                // O que uma união descartou é identificação do mesmo estudante e sai com ela.
                DB::table('student_merges')->where('organization_id', $student->organization_id)
                    ->where('kept_student_id', $student->getKey())->update(['discarded_identity' => null]);
            }

            $this->audit->record(self::EVENT, $student, $operator,
                'Eliminação assistida das classificações e do histórico de um estudante numa UC, por instrução do titular da conta.',
                [
                    'instructed_by' => $instructedBy,
                    'register_ref' => $reference,
                    'class_id' => $class->getKey(),
                    'class_ulid' => $class->ulid,
                    'enrollment_ulids' => $found['enrollments'],
                    'deleted' => $deleted,
                    'identity_deleted' => $found['identity_will_be_deleted'],
                    'identity_reason' => $found['identity_reason'],
                ]);

            return $photo;
        });

        // Só depois de gravado: um ficheiro apagado não volta se a transação reverter.
        if ($orphanedPhoto !== null) {
            $this->photos->discardOrphan($orphanedPhoto);
        }
    }
}
