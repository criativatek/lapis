<?php

namespace Tests\Feature\Students\Concerns;

use App\Actions\Students\MergeStudents;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\StudentItemScore;
use App\Models\StudentMerge;
use App\Models\User;
use App\Services\Students\PlanStudentMerge;
use App\Services\Students\StudentMergePlan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;

/**
 * O andaime dos testes da unificação de alunos (§10.25). SÓ DADOS FICTÍCIOS.
 */
trait BuildsStudentMergeFixtures
{
    use BuildsAccompanimentFixtures, InsertsRowsFromSchema;

    protected function plan(Organization $organization, Student $kept, Student $absorbed): StudentMergePlan
    {
        return $this->inTenant($organization, fn (): StudentMergePlan => app(PlanStudentMerge::class)->plan($kept->fresh(), $absorbed->fresh()));
    }

    /**
     * @param  array<string, string>  $choices  as escolhas de identificação; o que não vier fica com o registo mantido
     */
    protected function merge(User $actor, Organization $organization, Student $kept, Student $absorbed, string $nameFrom = 'kept', ?string $signature = null, array $choices = []): StudentMerge
    {
        $signature ??= $this->plan($organization, $kept, $absorbed)->signature;
        $choices += ['process_number' => 'kept', 'birth_date' => 'kept', 'photo' => 'kept'];

        return $this->inTenant($organization, fn (): StudentMerge => app(MergeStudents::class)->execute($actor, $kept->fresh(), $absorbed->fresh(), $nameFrom, $signature, $choices));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function identify(Organization $organization, Student $student, string $name, array $attributes = []): StudentIdentity
    {
        return $this->inTenant($organization, function () use ($organization, $student, $name, $attributes): StudentIdentity {
            $identity = StudentIdentity::query()->where('student_id', $student->id)->first();

            if ($identity === null) {
                return StudentIdentity::create(['student_id' => $student->id, 'organization_id' => $organization->id, 'display_name' => $name] + $attributes);
            }

            $identity->forceFill(['display_name' => $name] + $attributes)->save();

            return $identity;
        });
    }

    protected function scoreOf(Organization $organization, SchoolClass $class, Enrollment $enrollment, int $points = 5): StudentItemScore
    {
        return $this->inTenant($organization, function () use ($organization, $class, $enrollment, $points): StudentItemScore {
            $instrument = Instrument::factory()->recycle($organization)->for($class, 'schoolClass')->create();

            return StudentItemScore::factory()->recycle($organization)->create([
                'instrument_id' => $instrument->id,
                'instrument_item_id' => InstrumentItem::factory()->for($instrument)->create()->id,
                'enrollment_id' => $enrollment->id,
                'points_earned' => $points,
            ]);
        });
    }

    protected function enrollmentOf(Student $student, SchoolClass $class): Enrollment
    {
        return Enrollment::withoutGlobalScope('organization')->where('student_id', $student->id)->where('class_id', $class->id)->orderBy('id')->firstOrFail();
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function rowOf(string $table, int $id): ?array
    {
        $row = DB::table($table)->where('id', $id)->first();

        return $row === null ? null : (array) $row;
    }

    protected function studentExists(Student $student): bool
    {
        return Student::withoutGlobalScopes()->whereKey($student->id)->exists();
    }
}
