<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\ClassTeachingStartReason;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Classes\ClassTeachingHistory;
use App\Support\Limits\LimitKey;
use App\Support\Limits\Limits;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates a class and records its creator as the owning teacher (class_teachers),
 * in one transaction. The class_teachers link is the basis of the sidebar's
 * "only my classes" principle.
 *
 * This is the ONE product path that creates a turma (§Lote 3), so the
 * `active_classes` quota is enforced here. The other way usage can grow is a
 * turma that did not count starting to count (restored from the archive, or
 * activated from a closed status): those go through `reopening()`.
 */
class ClassService
{
    public function __construct(
        protected Limits $limits,
        protected CurrentOrganization $currentOrganization,
        protected ClassTeachingHistory $teachingHistory,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes, User $owner): SchoolClass
    {
        return DB::transaction(function () use ($attributes, $owner): SchoolClass {
            // Row-locked BEFORE counting usage and deciding: this is what
            // serializes two concurrent requests for the same organization
            // (§Lote 3) — the same Organization-lock pattern already used by
            // RequestPersonalAccountClosure/ExecuteDataImport, reused rather
            // than a new lock mechanism.
            $organization = Organization::query()
                ->whereKey($this->currentOrganization->id())
                ->lockForUpdate()
                ->firstOrFail();

            // Decisão específica do piloto do Ensino Superior (23/12), não comercial: as unidades
            // curriculares não consomem o limite de turmas da escola. Não altera planos nem preços.
            if (! $this->isHigherEducationUnit($attributes)) {
                $this->limits->assertCanIncreaseFor($organization, LimitKey::ActiveClasses);
            }

            $class = SchoolClass::create($attributes);

            // O histórico da responsabilidade regista que a turma nasceu com este titular.
            $this->teachingHistory->starting(
                ClassTeachingStartReason::ClassCreated,
                $owner,
                fn () => $class->teachers()->attach($owner, ['role' => 'owner']),
            );

            return $class;
        });
    }

    /**
     * Uma alteração que pode fazer uma turma, ou os seus alunos, voltar a contar para os limites
     * (restaurar do arquivo, ativar). Se passarem a contar e o plano não tiver lugar, a alteração é
     * desfeita e recusada. O que já contava não é verificado: uma conta acima do limite não fica presa.
     *
     * @param  Closure(): void  $change
     */
    public function reopening(SchoolClass $class, Closure $change, string $classRefusal, ?string $studentRefusal = null): void
    {
        DB::transaction(function () use ($class, $change, $classRefusal, $studentRefusal): void {
            // O mesmo bloqueio de `create()`: dois pedidos em simultâneo não ocupam o mesmo lugar.
            $organization = Organization::query()
                ->whereKey($this->currentOrganization->id())
                ->lockForUpdate()
                ->firstOrFail();

            $counted = $this->countsTowardsLimit($class);
            $studentsBefore = $studentRefusal === null ? null : $this->limits->usageFor($organization, LimitKey::ActiveStudents);

            $change();

            if (! $counted && $this->countsTowardsLimit($class)) {
                $limit = $this->limits->limitFor($organization, LimitKey::ActiveClasses);

                if (! $limit->isUnlimited() && $this->limits->usageFor($organization, LimitKey::ActiveClasses) > $limit->value()) {
                    throw ValidationException::withMessages([
                        'limit' => __($classRefusal, ['label' => $class->label, 'limit' => (string) $limit->value()]),
                    ]);
                }
            }

            // Só reativar do arquivo muda quem conta: os alunos que só estavam nesta turma voltam a contar.
            // Ativar não muda essa contagem, e por isso não traz mensagem para ela.
            if ($studentRefusal === null) {
                return;
            }

            $students = $this->limits->usageFor($organization, LimitKey::ActiveStudents);
            $studentLimit = $this->limits->limitFor($organization, LimitKey::ActiveStudents);

            if ($students > $studentsBefore && ! $studentLimit->isUnlimited() && $students > $studentLimit->value()) {
                throw ValidationException::withMessages([
                    'limit' => __($studentRefusal, [
                        'label' => $class->label,
                        'limit' => (string) $studentLimit->value(),
                        'used' => (string) $studentsBefore,
                        'adds' => (string) ($students - $studentsBefore),
                    ]),
                ]);
            }
        });
    }

    private function countsTowardsLimit(SchoolClass $class): bool
    {
        return SchoolClass::query()->whereKey($class->getKey())->countingTowardsLimit()->exists();
    }

    /**
     * Uma unidade curricular do ensino superior: uma turma num ano do superior.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function isHigherEducationUnit(array $attributes): bool
    {
        $yearId = $attributes['academic_year_id'] ?? null;

        return $yearId !== null && AcademicYear::query()->whereKey($yearId)->forHigherEducation()->exists();
    }
}
