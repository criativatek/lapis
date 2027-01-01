<?php

namespace Tests\Feature\DataImports;

use App\Models\DataImportStatus;
use App\Models\Instrument;
use App\Models\Organization;
use App\Models\StudentItemScore;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsCompleteBackupScenario;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * O restauro normal (só inserção) nunca escreve pontuações numa turma em que quem restaura não pode
 * escrever — também com um ficheiro sem as linhas das turmas, em que as pontuações apontam
 * diretamente para inscrições e questões que já existem na conta.
 */
class RestoreNeverWritesScoresInClassesNotWritableTest extends TestCase
{
    use BuildsCompleteBackupScenario;
    use RefreshDatabase;
    use SubscribesOrganizations;

    /**
     * A file whose `classes` collection was emptied by hand, restored by $actor into the teacher's
     * organization after the scores were deleted there.
     */
    private function restoreWithoutClassRows(User $teacher, Organization $organization, User $actor): int
    {
        $this->subscribeOrganizationTo($organization, 'pro');
        $backup = $this->exportZip($teacher, $organization);
        $this->inOrganization($organization, fn () => StudentItemScore::query()->delete());

        $json = array_merge($this->backupJson($backup), ['classes' => []]);
        $path = tempnam(sys_get_temp_dir(), 'forjada').'.json';
        file_put_contents($path, json_encode($json));

        $import = $this->uploadBackup(new UploadedFile($path, 'backup.json', 'application/json', null, true), $organization, $actor);
        $this->actingAs($actor)->withSession(['organization_id' => $organization->id])->post("/data-imports/{$import->ulid}/confirm", []);
        // The restore itself ran: a count of zero proves nothing if something refused it earlier.
        $this->assertSame(DataImportStatus::Imported, $this->inOrganization($organization, fn () => $import->fresh()?->status), 'O restauro correu.');

        return $this->inOrganization($organization, fn (): int => StudentItemScore::query()->count());
    }

    #[Test]
    public function an_observer_of_the_class_writes_no_score(): void
    {
        $teacher = $this->scenarioTeacher();
        $organization = $teacher->personalOrganization();
        $class = $this->buildCompleteScenario($teacher);
        $this->inOrganization($organization, fn () => Instrument::query()->update(['status' => 'in_correction']));

        $observer = User::factory()->create();
        $organization->members()->attach($observer, ['joined_at' => now()]);
        $this->inOrganization($organization, fn () => $class->teachers()->attach($observer, ['role' => 'observer']));

        $this->assertSame(0, $this->restoreWithoutClassRows($teacher, $organization, $observer));
    }

    #[Test]
    public function the_teacher_writes_no_score_in_an_archived_class(): void
    {
        $teacher = $this->scenarioTeacher();
        $organization = $teacher->personalOrganization();
        $class = $this->buildCompleteScenario($teacher);
        $this->inOrganization($organization, fn () => Instrument::query()->update(['status' => 'in_correction']));
        $this->inOrganization($organization, fn () => $class->forceFill(['status' => 'archived', 'archived_at' => now()])->save());

        $this->assertSame(0, $this->restoreWithoutClassRows($teacher, $organization, $teacher));
    }

    /** The control: the teacher of the class, with the same forged file, gets the scores back. */
    #[Test]
    public function the_teacher_of_the_class_gets_the_scores_back(): void
    {
        $teacher = $this->scenarioTeacher();
        $organization = $teacher->personalOrganization();
        $this->buildCompleteScenario($teacher);
        $this->inOrganization($organization, fn () => Instrument::query()->update(['status' => 'in_correction']));

        $this->assertSame(6, $this->restoreWithoutClassRows($teacher, $organization, $teacher));
    }
}
