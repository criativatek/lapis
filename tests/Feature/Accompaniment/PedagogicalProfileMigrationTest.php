<?php

namespace Tests\Feature\Accompaniment;

use App\Models\StudentExternalActivity;
use App\Models\StudentPedagogicalProfile;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A migração do perfil pedagógico (§10.20) nunca perde o que se escreveu: com um perfil ou uma
 * atividade gravados a reversão recusa-se (o rollback é só de código); sem eles desfaz-se, e
 * `up()` corre duas vezes sem erro. Em MySQL as listas fechadas valem na base.
 */
class PedagogicalProfileMigrationTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private function migration(): object
    {
        return require base_path('database/migrations/2026_12_21_000100_create_student_pedagogical_profiles_tables.php');
    }

    /**
     * @return array{StudentPedagogicalProfile, int}
     */
    private function profileWithActivity(): array
    {
        $this->freezeToday();
        [$owner, $organization] = $this->personalAccount();
        $student = $this->unenrolled($organization, 'Aluno Fictício Migração');

        return $this->inTenant($organization, function () use ($owner, $student): array {
            $profile = new StudentPedagogicalProfile;
            $profile->forceFill(['student_id' => $student->id, 'interests' => 'Leitura', 'created_by' => $owner->id])->save();
            $activity = new StudentExternalActivity;
            $activity->forceFill([
                'student_pedagogical_profile_id' => $profile->id, 'kind' => 'extracurricular', 'label' => 'Natação', 'created_by' => $owner->id,
            ])->save();

            return [$profile, (int) $owner->id];
        });
    }

    #[Test]
    public function the_reversal_refuses_when_a_profile_exists(): void
    {
        $this->profileWithActivity();

        try {
            $this->migration()->down();
            $this->fail('A reversão devia recusar-se com perfis gravados.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('não é reversível com dados', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasTable('student_pedagogical_profiles'));
        $this->assertTrue(Schema::hasTable('student_external_activities'));
    }

    #[Test]
    public function the_reversal_works_on_empty_tables_and_up_is_idempotent(): void
    {
        $migration = $this->migration();

        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasTable('student_pedagogical_profiles'));
        $this->assertFalse(Schema::hasTable('student_external_activities'));

        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumn('student_pedagogical_profiles', 'lock_version'));
        $this->assertTrue(Schema::hasColumn('student_external_activities', 'kind'));
    }

    #[Test]
    public function on_mysql_the_database_refuses_another_kind_and_incoherent_times(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('As restrições CHECK só existem em MySQL.');
        }

        [$profile, $owner] = $this->profileWithActivity();
        $base = [
            'organization_id' => $profile->organization_id,
            'student_pedagogical_profile_id' => $profile->id, 'label' => 'x', 'created_by' => $owner,
            'created_at' => now(), 'updated_at' => now(),
        ];

        foreach ([
            'tipo reservado' => ['kind' => 'technical_intervention'],
            'dia fora da semana' => ['kind' => 'extracurricular', 'weekday' => 9],
            'horas sem dia' => ['kind' => 'extracurricular', 'starts_at' => '17:00', 'ends_at' => '18:00'],
            'fim antes do início' => ['kind' => 'extracurricular', 'weekday' => 2, 'starts_at' => '18:00', 'ends_at' => '17:00'],
            'só o início' => ['kind' => 'extracurricular', 'weekday' => 2, 'starts_at' => '18:00'],
        ] as $label => $row) {
            try {
                DB::table('student_external_activities')->insert($row + $base + ['ulid' => Str::lower((string) Str::ulid())]);
                $this->fail("A base aceitou: {$label}.");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
