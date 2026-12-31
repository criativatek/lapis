<?php

namespace Tests\Feature\DataImports;

use App\Http\Controllers\DataImportController;
use App\Models\AcademicYear;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\DataImportStatus;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Import\Backup\RestoreLimits;
use App\Support\Entitlements\Entitlements;
use App\Support\Limits\Limits;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\PublishesPlanVersions;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * O restauro numa conta Base, de ponta a ponta: carregar, pré-visualizar, confirmar e ver os
 * dados — e os limites do plano (turmas e alunos ativos), que um restauro respeita como
 * qualquer outra forma de criar turmas e alunos.
 */
class RestoreOnBasePlanTest extends TestCase
{
    use PublishesPlanVersions;
    use RefreshDatabase;
    use SubscribesOrganizations;

    /** @return array{0: User, 1: Organization} */
    private function teacherOn(string $planKey): array
    {
        $user = User::factory()->create();
        $organization = $user->personalOrganization();
        $this->subscribeOrganizationTo($organization, $planKey);

        return [$user, $organization];
    }

    /**
     * @return list<SchoolClass>
     */
    private function activeClasses(Organization $organization, User $teacher, int $count, string $prefix = '7.º', string $yearLabel = '2026/2027'): array
    {
        return app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $teacher, $count, $prefix, $yearLabel): array {
            $year = AcademicYear::factory()->recycle($organization)->create(['label' => $yearLabel]);
            $subject = Subject::factory()->recycle($organization)->create(['name' => 'Matemática']);
            $classes = [];

            for ($index = 1; $index <= $count; $index++) {
                $class = SchoolClass::factory()->recycle($organization)->create([
                    'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => "{$prefix} {$index}", 'status' => 'active',
                ]);
                $class->teachers()->attach($teacher, ['role' => 'owner']);
                Enrollment::factory()->recycle($organization)->create(['class_id' => $class->id]);
                $classes[] = $class;
            }

            return $classes;
        });
    }

    private function backupOf(Organization $organization, User $user): UploadedFile
    {
        $this->actingAs($user)->withSession(['organization_id' => $organization->id])->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $user->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    private function upload(Organization $destination, User $user, UploadedFile $file): DataImport
    {
        $this->actingAs($user)->withSession(['organization_id' => $destination->id])
            ->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->latest('id')->firstOrFail();
    }

    private function classCount(Organization $organization): int
    {
        return SchoolClass::withoutGlobalScope('organization')->where('organization_id', $organization->id)->count();
    }

    #[Test]
    public function a_base_account_uploads_previews_confirms_and_sees_its_classes(): void
    {
        [$source, $sourceOrganization] = $this->teacherOn('pro');
        $this->activeClasses($sourceOrganization, $source, 2);
        $file = $this->backupOf($sourceOrganization, $source);

        [$teacher, $destination] = $this->teacherOn('base');
        $this->assertFalse(app(Entitlements::class)->allowsFor($destination, 'data_backup_history'));

        $import = $this->upload($destination, $teacher, $file);

        $this->actingAs($teacher)->withSession(['organization_id' => $destination->id])
            ->get("/data-imports/{$import->ulid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('plan.can_confirm', true)->where('plan.blocking', [])->where('plan.counts.classes.new', 2));

        $this->actingAs($teacher)->withSession(['organization_id' => $destination->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(DataImportStatus::Imported, $import->fresh()->status);
        $this->assertSame(2, $this->classCount($destination));

        $restored = SchoolClass::withoutGlobalScope('organization')->where('organization_id', $destination->id)->firstOrFail();
        $this->actingAs($teacher)->withSession(['organization_id' => $destination->id])->get("/classes/{$restored->ulid}")->assertOk();
    }

    #[Test]
    public function the_preview_refuses_a_restore_that_would_pass_the_class_limit_and_nothing_is_written(): void
    {
        [$source, $sourceOrganization] = $this->teacherOn('pro');
        $this->activeClasses($sourceOrganization, $source, 3, '9.º');
        $file = $this->backupOf($sourceOrganization, $source);

        [$teacher, $destination] = $this->teacherOn('base');
        $this->contractNewLimitsFor($destination, 'base', ['active_classes' => 4]);
        $this->activeClasses($destination, $teacher, 2, '8.º', '2025/2026');

        $import = $this->upload($destination, $teacher, $file);

        $this->actingAs($teacher)->withSession(['organization_id' => $destination->id])
            ->get("/data-imports/{$import->ulid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('plan.can_confirm', false)
                ->where('plan.blocking', fn ($blocking): bool => collect($blocking)->contains(fn (string $reason): bool => str_contains($reason, 'acrescenta 3 turma(s) ativa(s)') && str_contains($reason, 'limite de 4 turmas'))));

        $this->actingAs($teacher)->withSession(['organization_id' => $destination->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasErrors('import');

        $this->assertSame(2, $this->classCount($destination));
        $this->assertSame(DataImportStatus::Validated, $import->fresh()->status, 'Uma recusa não é uma falha: a importação continua confirmável.');
    }

    #[Test]
    public function exactly_at_the_limit_the_restore_goes_through(): void
    {
        [$source, $sourceOrganization] = $this->teacherOn('pro');
        $this->activeClasses($sourceOrganization, $source, 2, '9.º');
        $file = $this->backupOf($sourceOrganization, $source);

        [$teacher, $destination] = $this->teacherOn('base');
        $this->contractNewLimitsFor($destination, 'base', ['active_classes' => 4]);
        $this->activeClasses($destination, $teacher, 2, '8.º', '2025/2026');

        $import = $this->upload($destination, $teacher, $file);
        $this->actingAs($teacher)->withSession(['organization_id' => $destination->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(4, $this->classCount($destination));
    }

    /**
     * The preview's estimate counts from below; the confirmation measures the real usage. Here the
     * estimate is made to miss on purpose, and the confirmation still refuses — and rolls back.
     */
    #[Test]
    public function the_confirmation_measures_the_real_usage_and_rolls_everything_back(): void
    {
        [$source, $sourceOrganization] = $this->teacherOn('pro');
        $this->activeClasses($sourceOrganization, $source, 2, '9.º');
        $file = $this->backupOf($sourceOrganization, $source);

        [$teacher, $destination] = $this->teacherOn('base');
        $this->contractNewLimitsFor($destination, 'base', ['active_students' => 1]);

        $import = $this->upload($destination, $teacher, $file);

        // The estimate made to miss: the preview sees nothing to refuse.
        $this->app->instance(RestoreLimits::class, new class(app(Limits::class)) extends RestoreLimits
        {
            public function blocking(array $canonical, array $rows, Organization $destination): array
            {
                return [];
            }
        });

        $this->actingAs($teacher)->withSession(['organization_id' => $destination->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasErrors('import');

        $this->assertStringContainsString('limite de 1 alunos ativos', (string) session('errors')->first('import'));

        $this->assertSame(0, $this->classCount($destination));
        $this->assertSame(DataImportStatus::Validated, $import->fresh()->status);
    }

    #[Test]
    public function restoring_the_same_file_again_adds_nothing_and_is_not_refused_over_the_limit(): void
    {
        [$source, $sourceOrganization] = $this->teacherOn('pro');
        $this->activeClasses($sourceOrganization, $source, 2, '9.º');
        $file = $this->backupOf($sourceOrganization, $source);

        [$teacher, $destination] = $this->teacherOn('pro');
        $first = $this->upload($destination, $teacher, $file);
        $this->actingAs($teacher)->withSession(['organization_id' => $destination->id])
            ->post("/data-imports/{$first->ulid}/confirm")->assertSessionHasNoErrors();

        // Pro → Base com um limite que a conta já ultrapassa: um restauro que não acrescenta
        // nada não é recusado por isso.
        $this->contractNewLimitsFor($destination, 'base', ['active_classes' => 1]);

        $second = $this->upload($destination, $teacher, $file);
        $this->actingAs($teacher)->withSession(['organization_id' => $destination->id])
            ->get("/data-imports/{$second->ulid}")
            ->assertInertia(fn ($page) => $page->where('plan.blocking', []));

        $this->assertSame([], app(RestoreLimits::class)->exceededAfter($destination, app(RestoreLimits::class)->usage($destination)));
    }

    #[Test]
    public function a_suspended_subscription_keeps_the_wizard_closed_to_writes(): void
    {
        [$teacher, $destination] = $this->teacherOn('base');
        OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $destination->id)->update(['status' => 'suspended']);
        app(Entitlements::class)->flush();

        $this->actingAs($teacher)->withSession(['organization_id' => $destination->id])
            ->post('/data-imports', ['file' => UploadedFile::fake()->create('backup.zip', 1, 'application/zip')])
            ->assertForbidden();
    }

    #[Test]
    public function the_preview_says_which_areas_the_plan_does_not_open(): void
    {
        [$teacher, $destination] = $this->teacherOn('base');
        $this->actingAs($teacher);

        $notices = app(CurrentOrganization::class)->runFor($destination, function (): array {
            $controller = app(DataImportController::class);
            $method = new \ReflectionMethod($controller, 'areaNotices');

            return $method->invoke($controller, [
                'lessons' => ['new' => 3, 'existing' => 0],
                'lesson_summaries' => ['new' => 2],
                'classes' => ['new' => 1],
                'higher_education_unit_regimes' => ['new' => 0],
            ]);
        });

        $this->assertCount(1, $notices);
        $this->assertStringContainsString('«Aulas e Sumários»', $notices[0]);
        $this->assertStringContainsString('5 registo(s)', $notices[0]);
    }
}
