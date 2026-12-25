<?php

namespace Tests\Feature\DataExports;

use App\Actions\DataExports\GenerateDataExport;
use App\Models\AcademicPeriod;
use App\Models\ClassificationScope;
use App\Models\DataExport;
use App\Models\EvaluationSheetExport;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Hashing\CanonicalPayload;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Uma exportação que deixa de fora as Pautas guardadas e os momentos (excederiam
 * os limites do restauro) nunca é apresentada como cópia integral: o facto fica
 * no registo da exportação, no aviso ao gerar e na lista. Tudo fictício.
 */
class ExportOmissionNoticeTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Carbon::setTestNow('2026-01-15 10:00:00');
        $this->teacher = User::factory()->create();
    }

    private function world(): void
    {
        $organization = $this->teacher->personalOrganization();

        app(CurrentOrganization::class)->runFor($organization, function () use ($organization): void {
            $class = SchoolClass::factory()->recycle($organization)->create(['label' => '7.º A Aviso']);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);
            $period = $class->academicYear->periods()->first() ?? AcademicPeriod::factory()->recycle($organization)->for($class->academicYear)->create();
            $payload = ['version' => 1, 'students' => []];
            EvaluationSheetExport::create([
                'class_id' => $class->id, 'academic_period_id' => $period->id, 'scope' => ClassificationScope::Period,
                'adapter' => 'snapshot', 'moment_label' => 'Pauta fictícia', 'effective_at' => '2026-01-10',
                'payload' => $payload, 'payload_hash' => CanonicalPayload::hash($payload), 'warning_count' => 0,
                'exported_with_warnings' => false, 'file_disk' => 'local', 'exported_by' => $this->teacher->id,
                'exported_at' => Carbon::now(),
            ]);
        });
    }

    #[Test]
    public function a_file_that_fits_carries_no_omission_and_says_nothing_about_it(): void
    {
        $this->world();

        $this->actingAs($this->teacher)->post('/data-exports')->assertRedirect('/data-exports')
            ->assertSessionHas('inertia.flash_data', fn ($flash) => ($flash['toast']['type'] ?? null) === 'success');

        $export = DataExport::withoutGlobalScopes()->latest('id')->firstOrFail();
        $this->assertFalse($export->evaluation_sheets_omitted);

        $page = $this->actingAs($this->teacher)->get('/data-exports')->viewData('page');
        $this->assertFalse($page['props']['exports'][0]['evaluation_sheets_omitted']);
        // A data diz-se em pt-PT (dd/mm/aaaa hh:mm), não no formato técnico da base de dados.
        $this->assertMatchesRegularExpression('/^\d{2}\/\d{2}\/\d{4} \d{2}:\d{2}$/', (string) $page['props']['exports'][0]['created_at']);
    }

    #[Test]
    public function a_file_that_leaves_the_pautas_out_records_it_and_the_list_and_the_toast_say_so(): void
    {
        config(['lapis.backup.max_uncompressed_bytes' => 1000]);
        $this->world();

        $this->actingAs($this->teacher)->post('/data-exports')->assertRedirect('/data-exports')
            ->assertSessionHas('inertia.flash_data', fn ($flash) => ($flash['toast']['type'] ?? null) === 'warning'
                && str_contains($flash['toast']['message'] ?? '', 'NÃO inclui o histórico das pautas guardadas'));

        $export = DataExport::withoutGlobalScopes()->latest('id')->firstOrFail();
        $this->assertTrue($export->evaluation_sheets_omitted);
        $this->assertTrue($export->isReady());

        $page = $this->actingAs($this->teacher)->get('/data-exports')->viewData('page');
        $this->assertTrue($page['props']['exports'][0]['evaluation_sheets_omitted']);
        $this->assertTrue($page['props']['exports'][0]['ready']);
    }

    #[Test]
    public function the_generator_returns_the_flag_on_the_record(): void
    {
        config(['lapis.backup.max_uncompressed_bytes' => 1000]);
        $this->world();
        $organization = $this->teacher->personalOrganization();

        $export = app(CurrentOrganization::class)->runFor($organization, fn (): DataExport => app(GenerateDataExport::class)->generate($organization, $this->teacher));

        $this->assertTrue($export->evaluation_sheets_omitted);
    }
}
