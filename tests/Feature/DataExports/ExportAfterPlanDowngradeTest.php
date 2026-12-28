<?php

namespace Tests\Feature\DataExports;

use App\Models\DataExport;
use App\Models\Plan;
use App\Models\User;
use App\Services\Organizations\ChangeOrganizationPlan;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/** Perder um plano não tira trabalho da exportação: a de Base leva as mesmas linhas que a de Pro. */
class ExportAfterPlanDowngradeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_export_after_pro_to_base_carries_the_same_data(): void
    {
        Storage::fake('local');
        $this->withoutVite();
        $teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $organization = $teacher->personalOrganization();
        $this->seed(DemoDataSeeder::class);
        $plans = app(ChangeOrganizationPlan::class);

        $plans->to($organization->fresh(), Plan::where('key', 'pro')->firstOrFail());
        $pro = $this->collectionSizes($teacher);

        $this->travel(1)->days();
        $plans->to($organization->fresh(), Plan::where('key', 'base')->firstOrFail());
        $base = $this->collectionSizes($teacher);

        $this->assertNotEmpty(array_filter($pro));
        $this->assertSame($pro, $base);
    }

    /** @return array<string, int> quantas linhas leva cada coleção da cópia */
    private function collectionSizes(User $teacher): array
    {
        $organization = $teacher->personalOrganization();
        $this->actingAs($teacher)->withSession(['organization_id' => $organization->getKey()])
            ->post('/data-exports')->assertRedirect()->assertSessionHasNoErrors();
        $export = DataExport::query()->withoutGlobalScope('organization')->latest('id')->firstOrFail();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($export->disk_path)) === true);
        $backup = json_decode((string) $zip->getFromName('backup-lapis.json'), true);
        $zip->close();

        $data = $backup['data'] ?? $backup;
        $sizes = [];
        foreach ($data as $name => $rows) {
            if (is_array($rows) && array_is_list($rows)) {
                $sizes[$name] = count($rows);
            }
        }
        ksort($sizes);

        return $sizes;
    }
}
