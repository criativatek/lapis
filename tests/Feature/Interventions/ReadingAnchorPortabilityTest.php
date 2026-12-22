<?php

namespace Tests\Feature\Interventions;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\AssessmentMoment;
use App\Models\ClassificationScope;
use App\Models\DataImport;
use App\Models\EvaluationSheetExport;
use App\Models\Intervention;
use App\Models\InterventionReadingAnchor;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Assessment\Advanced\BuildAssessmentTimeline;
use App\Services\Assessment\ProposeClassifications;
use App\Support\Entitlements\Entitlements;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsRectificationChainBackups;
use Tests\Concerns\WithoutLegacyConversionOnRestore;
use Tests\TestCase;

/**
 * Esquema v53 (E17, P2): a âncora de leitura de uma medida viaja na exportação e volta no restauro,
 * ligada à mesma medida, ao mesmo momento consolidado e domínio, e com os valores apontados aos
 * alunos do destino. Só se insere, nunca se reescreve; um ficheiro v52 restaura como antes.
 * Exportação, importação e encerramento da conta REAIS.
 */
class ReadingAnchorPortabilityTest extends TestCase
{
    use BuildsRectificationChainBackups;
    use RefreshDatabase;
    use WithoutLegacyConversionOnRestore;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutLegacyConversionOnRestore();

        Storage::fake('local');
        // O relógio acerta-se ANTES de criar os dados.
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->other = User::factory()->create(['email' => 'rui.pinto@lapis.test']);
        $this->subscribe($this->teacher->personalOrganization());

        $this->sourceWorld();
    }

    private function subscribe(Organization $organization): void
    {
        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $organization->id],
            ['plan_id' => Plan::where('key', 'pro')->firstOrFail()->id, 'status' => SubscriptionStatus::Active, 'starts_at' => Carbon::parse('2026-01-01 00:00:00'), 'ends_at' => null],
        );
        app(Entitlements::class)->flush();
    }

    /** Duas medidas com âncora: uma sobre o período ao vivo (num domínio), outra sobre um momento. */
    private function sourceWorld(): void
    {
        $organization = $this->teacher->personalOrganization();

        [$classUlid, $periodUlid, $domainUlid, $ids] = $this->inTenant($organization, function (): array {
            $class = SchoolClass::where('label', '7.º A')->firstOrFail();

            foreach ($class->academicYear->periods()->orderBy('sequence')->get() as $period) {
                app(ProposeClassifications::class)->forPeriod($class, $period);
            }

            return [
                $class->ulid,
                $class->academicYear->periods()->where('sequence', 1)->firstOrFail()->ulid,
                app(BuildAssessmentTimeline::class)->for($class)['domains'][0]['ulid'],
                $class->enrollments()->orderBy('class_number')->pluck('id')->all(),
            ];
        });

        $this->actingAs($this->teacher)->post("/classes/{$classUlid}/pauta-avaliacao/{$periodUlid}/guardar", [
            'moment_label' => 'Momento A', 'effective_at' => '2026-12-15', 'scope' => ClassificationScope::Period->value,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $sheet = $this->inTenant($organization, fn (): string => EvaluationSheetExport::query()
            ->where('moment_label', 'Momento A')->where('scope', ClassificationScope::Period->value)->firstOrFail()->ulid);

        foreach ([['Sobre o período', 'period:'.$periodUlid, $domainUlid], ['Sobre o momento', 'moment:'.$sheet, null]] as [$title, $reading, $domain]) {
            $this->actingAs($this->teacher)->postJson("/classes/{$classUlid}/interventions", [
                'target_type' => 'group',
                'enrollment_ids' => [$ids[0], $ids[1]],
                'intervention_types' => ['pedagogical_differentiation'],
                'domain_relation' => 'none',
                'description' => $title,
                'title' => $title,
                'started_on' => '2026-12-15',
                'available_for_reports' => true,
                'legal_framing' => 'none',
                'reading_anchor' => ['leitura' => $reading, 'criterio' => 'free_selection', 'dominio' => $domain],
            ])->assertRedirect();
        }

        $this->assertSame(2, DB::table('intervention_reading_anchors')->count());
    }

    /**
     * O que uma organização guarda, como uma pessoa o lê — nunca um id.
     *
     * @return list<array<string, mixed>>
     */
    private function anchorsOf(Organization $organization): array
    {
        return $this->inTenant($organization, function (): array {
            return InterventionReadingAnchor::query()
                ->with(['intervention', 'domain', 'assessmentMoment'])
                ->orderBy('id')->get()
                ->map(function (InterventionReadingAnchor $anchor): array {
                    $numbers = SchoolClass::where('label', '7.º A')->firstOrFail()->enrollments()->pluck('class_number', 'ulid');

                    return [
                        'measure' => $anchor->intervention->description,
                        'source' => $anchor->source_kind->value,
                        'criterion' => $anchor->criterion->value,
                        'read_on' => $anchor->read_on->toDateString(),
                        'domain' => $anchor->domain?->name,
                        'moment' => $anchor->assessmentMoment?->basis_hash,
                        // A coluna JSON do MySQL reordena as chaves: compara-se ordenado.
                        'basis' => $anchor->basis === null ? null : [$anchor->basis['point_label'], $anchor->basis['class_students'], $anchor->basis['class_students_with_value']],
                        'values' => $anchor->student_values === null ? null : array_map(
                            fn (array $entry): array => [$numbers[$entry['enrollment_ulid']] ?? null, $entry['value'], $entry['band_label']],
                            $anchor->student_values,
                        ),
                    ];
                })->all();
        });
    }

    private function backup(): UploadedFile
    {
        return $this->exportBackup($this->teacher, $this->teacher->personalOrganization());
    }

    private function restore(UploadedFile $file, User $actor): DataImport
    {
        $organization = $actor->personalOrganization();
        $this->subscribe($organization);
        $import = $this->uploadInto($file, $actor, $organization);
        $this->confirmImport($import, $actor, $organization);

        return $import->refresh();
    }

    #[Test]
    public function the_export_carries_the_anchors_and_only_with_a_measure_that_travels(): void
    {
        $json = $this->backupJson($this->backup());

        $this->assertSame(55, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(55, $json['schema_version']);
        $this->assertContains('intervention_reading_anchors', $json['capabilities']);
        $this->assertSame(['live', 'moment'], array_column($json['intervention_reading_anchors'], 'source_kind'));
        $this->assertNull($json['intervention_reading_anchors'][0]['moment_ulid']);
        $this->assertNotNull($json['intervention_reading_anchors'][1]['moment_ulid']);
        $this->assertNull($json['intervention_reading_anchors'][1]['student_values']);
        $this->assertCount(2, $json['intervention_reading_anchors'][0]['student_values']);

        $this->inTenant($this->teacher->personalOrganization(), fn () => Intervention::query()->orderBy('id')->firstOrFail()->delete());

        $this->assertSame(['moment'], array_column($this->backupJson($this->backup())['intervention_reading_anchors'], 'source_kind'));
    }

    #[Test]
    public function the_restore_brings_them_back_on_the_same_measure_moment_domain_and_students(): void
    {
        $before = $this->anchorsOf($this->teacher->personalOrganization());

        $import = $this->restore($this->backup(), $this->other);

        $this->assertSame(2, $import->summary['intervention_reading_anchors_created']);
        $this->assertSame($before, $this->anchorsOf($this->other->personalOrganization()));
        // A origem não muda.
        $this->assertSame($before, $this->anchorsOf($this->teacher->personalOrganization()));
        // Os valores continuam cifrados.
        $raw = (string) DB::table('intervention_reading_anchors')->where('organization_id', $this->other->personalOrganization()->id)->whereNotNull('student_values')->value('student_values');
        $this->assertStringNotContainsString('enrollment_ulid', $raw);
        $this->inTenant($this->other->personalOrganization(), function (): void {
            $anchor = InterventionReadingAnchor::query()->whereNotNull('assessment_moment_id')->firstOrFail();
            $this->assertSame($this->other->personalOrganization()->id, AssessmentMoment::query()->findOrFail($anchor->assessment_moment_id)->organization_id);
        });
    }

    #[Test]
    public function restoring_over_what_is_there_neither_repeats_nor_overwrites(): void
    {
        $file = $this->backup();
        DB::table('intervention_reading_anchors')->where('source_kind', 'live')->update(['criterion' => 'at_or_above_positive']);

        $this->restore($file, $this->teacher);

        $this->assertSame(
            ['at_or_above_positive', 'free_selection'],
            DB::table('intervention_reading_anchors')->orderBy('id')->pluck('criterion')->all(),
        );
    }

    #[Test]
    public function a_measure_the_destination_holds_without_anchor_receives_the_one_in_the_file(): void
    {
        $before = $this->anchorsOf($this->teacher->personalOrganization());
        $file = $this->backup();
        DB::table('intervention_reading_anchors')->delete();

        $import = $this->restore($file, $this->teacher);

        $this->assertSame(2, $import->summary['intervention_reading_anchors_created']);
        $this->assertSame($before, $this->anchorsOf($this->teacher->personalOrganization()));
    }

    #[Test]
    public function a_v52_file_has_none_and_a_malformed_row_falls_on_its_own(): void
    {
        $older = $this->rewriteBackup($this->backup(), function (array $json): array {
            $json['schema_version'] = 52;
            unset($json['intervention_reading_anchors']);

            return $json;
        });
        $this->restore($older, $this->other);

        $organization = $this->other->personalOrganization();
        $this->assertSame([], $this->anchorsOf($organization));
        $this->assertSame(2, $this->inTenant($organization, fn (): int => Intervention::query()->get()->whereIn('description', ['Sobre o período', 'Sobre o momento'])->count()));

        $third = User::factory()->create(['email' => 'eva.sousa@lapis.test']);
        $malformed = $this->rewriteBackup($this->backup(), function (array $json): array {
            $json['intervention_reading_anchors'][0]['criterion'] = 'inventado';

            return $json;
        });
        $this->restore($malformed, $third);

        $this->assertSame(['moment'], array_column($this->anchorsOf($third->personalOrganization()), 'source'));
    }

    #[Test]
    public function closing_the_account_keeps_the_anchor_like_the_classifications_it_was_read_from(): void
    {
        $before = DB::table('intervention_reading_anchors')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();

        app(AnonymiseClosedAccount::class)->execute($this->teacher);

        $after = DB::table('intervention_reading_anchors')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
        $this->assertSame($before, $after);
    }
}
