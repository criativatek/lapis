<?php

namespace Tests\Feature\HigherEducation;

use App\Models\HigherEducationCorrection;
use App\Models\SchoolClass;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\Feature\HigherEducation\Concerns\RestoresHigherEducationBackups;
use Tests\TestCase;

/** Esquema 58: o que se anulou continua anulado depois do restauro, e o histórico das retificações vai junto. */
class HigherEducationBackup58Test extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;
    use RestoresHigherEducationBackups;

    #[Test]
    public function an_annulled_enrolment_stays_annulled_and_the_history_travels(): void
    {
        Storage::fake('local');
        $this->higherUnit(2);
        $this->grade('14', '12')->assertSessionHasNoErrors();
        $url = "/superior/unidades/{$this->heClass->ulid}/estudantes";
        $this->heAct()->put("{$url}/{$this->heEnrollments[1]->ulid}", ['name' => 'Nome Corrigido', 'number' => 'F02', 'seen_name' => 'Estudante Fictício 2', 'seen_number' => 'F02'])->assertSessionHasNoErrors();
        $this->heAct()->post("{$url}/{$this->heEnrollments[0]->ulid}/anular")->assertSessionHasNoErrors();

        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);
        $json = $this->backupJson($file);
        $this->assertSame(58, $json['schema_version']);
        $this->assertContains('annulled_by_mistake', array_column($json['enrollments'], 'status_reason'));
        $this->assertCount(2, $json['higher_education_corrections']);

        [$actor, $destination] = $this->cleanDestination('Destino');
        $this->actAs($actor, $destination);
        [$this->heTeacher, $this->heOrganization] = [$actor, $destination];
        $this->grantHigherEducation();
        $this->confirmImport($this->uploadBackup($file, $actor, $destination), $actor, $destination);

        $this->heClass = $this->inTenant($destination, fn () => SchoolClass::query()->sole());
        $props = $this->unitProps();
        $this->assertSame(['Nome Corrigido'], array_column($props['students'], 'name'));
        $this->assertSame(['Estudante Fictício 1'], array_column($props['annulled'], 'name'));
        $previous = $this->inTenant($destination, fn () => HigherEducationCorrection::query()->where('kind', 'student')->sole()->previous);
        $this->assertSame('Estudante Fictício 2', $previous['name']);
        $this->assertSame(4, DB::table('higher_education_corrections')->count());

        // Restaurar o mesmo ficheiro outra vez não duplica o histórico.
        $this->confirmImport($this->uploadBackup($file, $actor, $destination), $actor, $destination);
        $this->assertSame(2, DB::table('higher_education_corrections')->where('organization_id', $destination->id)->count());
    }
}
