<?php

namespace Tests\Feature\DataImports;

use App\Http\Controllers\DataImportController;
use App\Models\AcademicYear;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\DataImportStatus;
use App\Models\Enrollment;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Import\Backup\RestoreLimits;
use App\Support\Entitlements\Entitlements;
use App\Support\Limits\LimitKey;
use App\Support\Limits\Limits;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\PublishesPlanVersions;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;
use ZipArchive;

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
                ->where('plan.blocking', fn ($blocking): bool => collect($blocking)->contains(fn (string $reason): bool => str_contains($reason, 'A conta tem 2 turma(s) ativa(s), o limite do plano é 4 e este restauro acrescenta 3') && str_contains($reason, 'A cópia tem 3 turma(s) ativa(s).') && ! str_contains($reason, 'anos anteriores'))));

        $this->actingAs($teacher)->withSession(['organization_id' => $destination->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasErrors('import');

        $this->assertSame(2, $this->classCount($destination));
        $this->assertSame(DataImportStatus::Validated, $import->fresh()->status, 'Uma recusa não é uma falha: a importação continua confirmável.');
    }

    #[Test]
    public function an_older_copy_that_does_not_say_which_classes_were_archived_explains_what_to_do(): void
    {
        [$source, $sourceOrganization] = $this->teacherOn('pro');
        $this->activeClasses($sourceOrganization, $source, 3, '9.º');
        $file = $this->withoutArchiveState($this->backupOf($sourceOrganization, $source));

        [$teacher, $destination] = $this->teacherOn('base');
        $this->contractNewLimitsFor($destination, 'base', ['active_classes' => 2]);
        $import = $this->upload($destination, $teacher, $file);

        $this->actingAs($teacher)->withSession(['organization_id' => $destination->id])
            ->get("/data-imports/{$import->ulid}")
            ->assertInertia(fn ($page) => $page->where('plan.blocking', fn ($blocking): bool => str_contains((string) collect($blocking)->first(), 'A cópia tem 3 turma(s) ativa(s).')
                && str_contains((string) collect($blocking)->first(), 'arquivar as de anos anteriores')));
    }

    /** A mesma cópia como a escrevia uma versão anterior: turmas sem `archived_at`. */
    private function withoutArchiveState(UploadedFile $file): UploadedFile
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file->getPathname()));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->close();

        foreach ($json['classes'] as $index => $class) {
            unset($json['classes'][$index]['archived_at']);
        }

        return UploadedFile::fake()->createWithContent('backup-lapis.json', (string) json_encode($json, JSON_UNESCAPED_UNICODE));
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

    #[Test]
    public function archived_classes_in_the_copy_take_no_place_and_come_back_archived(): void
    {
        [$source, $sourceOrganization] = $this->teacherOn('pro');
        $classes = $this->activeClasses($sourceOrganization, $source, 5, '9.º');
        SchoolClass::withoutGlobalScope('organization')->whereKey(array_map(fn (SchoolClass $class): int => $class->id, array_slice($classes, 2)))
            ->update(['archived_at' => now()]);
        $file = $this->backupOf($sourceOrganization, $source);

        [$teacher, $destination] = $this->teacherOn('base');
        // Quatro lugares de alunos: sem excluir os das turmas arquivadas, a cópia (5) não cabia.
        $this->contractNewLimitsFor($destination, 'base', ['active_classes' => 4, 'active_students' => 4]);
        $this->activeClasses($destination, $teacher, 2, '8.º', '2025/2026');

        $import = $this->upload($destination, $teacher, $file);

        $this->actingAs($teacher)->withSession(['organization_id' => $destination->id])
            ->get("/data-imports/{$import->ulid}")
            ->assertInertia(fn ($page) => $page->where('plan.blocking', [])->where('plan.can_confirm', true));

        $this->actingAs($teacher)->withSession(['organization_id' => $destination->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertSessionHasNoErrors();

        $this->assertSame(7, $this->classCount($destination));
        $this->assertSame(3, SchoolClass::withoutGlobalScope('organization')->where('organization_id', $destination->id)->whereNotNull('archived_at')->count());
        $this->assertSame(4, app(Limits::class)->usageFor($destination->fresh(), LimitKey::ActiveClasses));
        // Os alunos das três turmas arquivadas não contam: só os das quatro ativas.
        $this->assertSame(4, app(Limits::class)->usageFor($destination->fresh(), LimitKey::ActiveStudents));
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

        $this->assertStringContainsString('Este restauro acrescenta 2 alunos ativos e o limite do plano é 1', (string) session('errors')->first('import'));

        $this->assertSame(0, $this->classCount($destination));
        $this->assertSame(DataImportStatus::Validated, $import->fresh()->status);
    }

    #[Test]
    public function an_account_over_the_limit_still_restores_what_does_not_count(): void
    {
        [$source, $sourceOrganization] = $this->teacherOn('pro');
        $classes = $this->activeClasses($sourceOrganization, $source, 2, '9.º');
        $first = $this->backupOf($sourceOrganization, $source);

        [$teacher, $destination] = $this->teacherOn('pro');
        $import = $this->upload($destination, $teacher, $first);
        $this->actingAs($teacher)->withSession(['organization_id' => $destination->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertSessionHasNoErrors();

        // Pro → Base, com um limite que a conta já ultrapassa (2 turmas ativas para 1).
        $this->contractNewLimitsFor($destination, 'base', ['active_classes' => 1]);

        // Na conta de origem, um registo novo numa turma que já foi restaurada.
        app(CurrentOrganization::class)->runFor($sourceOrganization, fn () => EvidenceRecord::create([
            'class_id' => $classes[0]->id, 'occurred_at' => '2026-10-21 09:00:00', 'kind' => EvidenceKind::Note,
            'description' => 'Registo da turma.', 'created_by' => $source->id,
        ]));
        $second = $this->backupOf($sourceOrganization, $source);

        $again = $this->upload($destination, $teacher, $second);
        $this->actingAs($teacher)->withSession(['organization_id' => $destination->id])
            ->get("/data-imports/{$again->ulid}")
            ->assertInertia(fn ($page) => $page->where('plan.blocking', [])->where('plan.can_confirm', true));

        $this->actingAs($teacher)->withSession(['organization_id' => $destination->id])
            ->post("/data-imports/{$again->ulid}/confirm")->assertSessionHasNoErrors();

        $this->assertSame(DataImportStatus::Imported, $again->fresh()->status);
        $this->assertSame(1, EvidenceRecord::withoutGlobalScope('organization')->where('organization_id', $destination->id)->count());
        $this->assertSame(2, $this->classCount($destination));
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
                'student_pedagogical_profiles' => ['new' => 1],
            ]);
        });

        $this->assertCount(2, $notices);
        $this->assertStringContainsString('«Aulas e Sumários»', $notices[0]);
        $this->assertStringContainsString('«Educação Especial e Inclusão»', $notices[1]);
        $this->assertStringContainsString('5 registo(s)', $notices[0]);
    }
}
