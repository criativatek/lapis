<?php

namespace Tests\Feature\DataImports;

use App\Models\AssessmentMoment;
use App\Models\User;
use App\Services\Assessment\Moments\AnnulAssessmentMoment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsAssessmentMomentBackups;
use Tests\Concerns\SubscribesOrganizations;
use Tests\Concerns\WithoutLegacyConversionOnRestore;
use Tests\TestCase;

/**
 * The same world and the same round trip as BackupAssessmentMomentsMysqlTest, on SQLite (the suite):
 * it proves the fixture and the assertions, and the MySQL test then proves what only a real server
 * decides (the JSON column, the hashes after rereading it, the CHECKs).
 */
class AssessmentMomentsRoundTripTest extends TestCase
{
    use BuildsAssessmentMomentBackups;
    use RefreshDatabase;
    use SubscribesOrganizations;
    use WithoutLegacyConversionOnRestore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutLegacyConversionOnRestore();

        Storage::fake('local');
        $this->teacher = User::factory()->create();
    }

    #[Test]
    public function a_chain_with_a_superseded_and_a_valid_version_round_trips_with_every_hash_intact(): void
    {
        $this->momentWorld($this->teacher);
        $origin = $this->momentsOf($this->teacher->personalOrganization());

        $this->assertSame(['superseded', 'valid'], array_column($origin['moments'], 'status'));
        $this->assertTrue($origin['intact']);

        $other = User::factory()->create();
        $destination = $other->personalOrganization();
        $this->confirmImport($this->uploadInto($this->exportBackup($this->teacher, $this->teacher->personalOrganization()), $other, $destination), $other, $destination);

        $restored = $this->momentsOf($destination);

        $this->assertSame($origin['moments'], $restored['moments']);
        $this->assertSame($origin['sheets'], $restored['sheets']);
        $this->assertTrue($restored['intact']);
        $this->assertSame([null], $restored['authors']);
        $this->assertSame([1, 2], array_column($restored['moments'], 'version'));
        $this->assertSame([null, 1], array_column($restored['moments'], 'rectifies_version'));
    }

    #[Test]
    public function an_annulled_chain_round_trips_with_the_annulment_and_no_valid_version(): void
    {
        $this->momentWorld($this->teacher);
        $organization = $this->teacher->personalOrganization();
        $this->inTenant($organization, function (): void {
            $valid = AssessmentMoment::query()->where('status', 'valid')->orderByDesc('id')->firstOrFail();
            app(AnnulAssessmentMoment::class)->annul($valid, $this->teacher, 'Guardado por engano, não vale.');
        });
        $origin = $this->momentsOf($organization);

        $this->assertSame(['superseded', 'annulled'], array_column($origin['moments'], 'status'));

        $other = User::factory()->create();
        $destination = $other->personalOrganization();
        $this->confirmImport($this->uploadInto($this->exportBackup($this->teacher, $organization), $other, $destination), $other, $destination);

        $restored = $this->momentsOf($destination);

        $this->assertSame($origin['moments'], $restored['moments']);
        $this->assertSame('Guardado por engano, não vale.', $restored['moments'][1]['annulment_reason']);
        $this->assertTrue($restored['intact']);
        $this->assertSame(0, $this->inTenant($destination, fn (): int => AssessmentMoment::query()->where('status', 'valid')->count()));
    }
}
