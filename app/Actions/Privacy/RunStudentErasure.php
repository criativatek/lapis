<?php

namespace App\Actions\Privacy;

use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;

/**
 * Uma operação de apagamento (retirar a identificação, ou eliminar numa unidade), com o relatório do
 * que faria e, só com `$apply`, a execução. Usada pelo comando direto e pela reaplicação após restauro.
 */
class RunStudentErasure
{
    public const IDENTITY = 'identity';

    public const UNIT = 'unit';

    public function __construct(
        private CurrentOrganization $tenancy,
        private EraseStudentIdentification $identification,
        private DeleteStudentFromUnit $unitDeletion,
    ) {}

    /**
     * `status`: `dry_run` (há o que fazer), `applied`, `nothing` (já feito), `missing` (não existe nesta
     * base) ou `blocked` (parar e tratar à mão). `details` traz só ids e contagens.
     *
     * @return array{status: string, reason: string|null, details: array<string, mixed>}
     */
    public function handle(
        Organization $organization,
        string $studentUlid,
        ?string $unitUlid,
        bool $apply,
        ?User $operator = null,
        ?int $instructedBy = null,
        string $reference = '',
        bool $includeSchool = false,
    ): array {
        return $this->tenancy->runFor($organization, function () use ($studentUlid, $unitUlid, $apply, $operator, $instructedBy, $reference, $includeSchool): array {
            $student = Student::query()->where('ulid', $studentUlid)->first();
            if ($student === null) {
                return self::result('missing', 'O estudante não existe nesta organização.');
            }

            if ($unitUlid !== null) {
                $class = SchoolClass::query()->where('ulid', $unitUlid)->first();
                if ($class === null || ! $class->academicYear?->isHigherEducation()) {
                    return self::result('missing', 'A unidade curricular não existe nesta organização.');
                }

                $found = $this->unitDeletion->inspect($student, $class);
                if ($found['enrollments'] === []) {
                    return self::result('nothing', 'Sem inscrição nesta unidade (já eliminada?).', $found);
                }
                if ($found['unknown'] !== []) {
                    return self::result('blocked', 'Há dependências não previstas: tratar à mão.', $found);
                }
                if (! $apply) {
                    return self::result('dry_run', null, $found);
                }

                $this->unitDeletion->apply($student, $class, self::required($operator), (int) $instructedBy, $reference);

                return self::result('applied', null, $found);
            }

            $found = $this->identification->inspect($student);
            if ($found['higher_enrollments'] === 0) {
                return self::result('blocked', 'O estudante não está inscrito no Ensino Superior: este procedimento não se aplica.', $found);
            }
            if (! $found['identity'] || $found['photo']) {
                return self::result('blocked', 'Sem identidade ou com fotografia: tratar à parte.', $found);
            }
            if ($this->identification->isDone($found)) {
                return self::result('nothing', 'A identificação já foi retirada.', $found);
            }
            if ($found['school_enrollments'] > 0 && ! $includeSchool) {
                return self::result('blocked', 'Também está numa turma da escola, onde o nome mudaria. Confirme com o titular e use --include-school.', $found);
            }
            if (! $apply) {
                return self::result('dry_run', null, $found);
            }

            $this->identification->apply($student, self::required($operator), (int) $instructedBy, $reference);

            return self::result('applied', null, $found);
        });
    }

    private static function required(?User $operator): User
    {
        return $operator ?? throw new \LogicException('Aplicar exige um operador.');
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array{status: string, reason: string|null, details: array<string, mixed>}
     */
    private static function result(string $status, ?string $reason, array $details = []): array
    {
        return ['status' => $status, 'reason' => $reason, 'details' => $details];
    }
}
