<?php

namespace Tests\Feature\DataImports;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsAssessmentMomentBackups;
use Tests\Concerns\SubscribesOrganizations;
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

    protected function setUp(): void
    {
        parent::setUp();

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
}
