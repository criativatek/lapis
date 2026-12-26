<?php

namespace Tests\Feature\HigherEducation;

use App\Models\AuditEvent;
use App\Models\HigherEducationCorrection;
use App\Models\SchoolClass;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

class HigherEducationStudentCorrectionTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    private function url(string $suffix = ''): string
    {
        return "/superior/unidades/{$this->heClass->ulid}/estudantes{$suffix}";
    }

    private function students(): int
    {
        return $this->inTenant($this->heOrganization, fn () => Student::query()->count());
    }

    private function secondUnit(): SchoolClass
    {
        $year = $this->inTenant($this->heOrganization, fn () => $this->heClass->academicYear);
        $this->heAct()->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Segunda Unidade', 'code' => 'UF02', 'label' => 'T'])->assertSessionHasNoErrors();

        return $this->inTenant($this->heOrganization, fn () => SchoolClass::query()->whereKeyNot($this->heClass->id)->sole());
    }

    #[Test]
    public function the_name_and_number_are_corrected_with_the_previous_value_kept_and_results_unchanged(): void
    {
        $this->higherUnit(1);
        $enrollment = $this->heEnrollments[0];
        $before = $this->unitProps()['results'];

        $this->heAct()->put($this->url("/{$enrollment->ulid}"), ['name' => 'Nome Certo', 'number' => 'F99', 'seen_name' => 'Estudante Fictício 1', 'seen_number' => 'F01'])->assertSessionHasNoErrors()->assertRedirect();

        $identity = $this->inTenant($this->heOrganization, fn () => $enrollment->student->identity()->sole());
        $this->assertSame(['Nome Certo', 'F99'], [$identity->display_name, $identity->school_number]);
        $correction = $this->inTenant($this->heOrganization, fn () => HigherEducationCorrection::query()->sole());
        $this->assertSame(['name' => 'Estudante Fictício 1', 'number' => 'F01'], $correction->previous);
        $this->assertSame($this->heTeacher->id, $correction->recorded_by);
        $this->assertStringNotContainsString('Estudante', (string) DB::table('higher_education_corrections')->value('previous'), 'O valor anterior fica cifrado.');
        $audit = $this->inTenant($this->heOrganization, fn () => AuditEvent::query()->where('event', 'higher_education.student_corrected')->sole());
        $this->assertSame(['name', 'number'], $audit->properties['fields']);
        $this->assertStringNotContainsString('Nome Certo', (string) json_encode($audit->properties));
        $after = $this->unitProps()['results'];
        $this->assertSame(array_column($before, 'simulated_final'), array_column($after, 'simulated_final'));
        $this->assertSame('Nome Certo', $after[0]['name']);
    }

    #[Test]
    public function a_number_of_another_student_is_refused_and_nothing_changes(): void
    {
        $this->higherUnit(2);

        $this->heAct()->put($this->url("/{$this->heEnrollments[0]->ulid}"), ['name' => 'Estudante Fictício 1', 'number' => 'f02', 'seen_name' => 'Estudante Fictício 1', 'seen_number' => 'F01'])->assertSessionHasErrors('number');
        $this->assertSame(0, DB::table('higher_education_corrections')->count());
    }

    #[Test]
    public function another_account_cannot_correct_and_an_enrolment_of_another_unit_is_not_found(): void
    {
        $this->higherUnit(1);
        $enrollment = $this->heEnrollments[0];
        $second = $this->secondUnit();

        $this->heAct()->put("/superior/unidades/{$second->ulid}/estudantes/{$enrollment->ulid}", ['name' => 'X Y', 'number' => null, 'seen_name' => 'Estudante Fictício 1', 'seen_number' => 'F01'])->assertNotFound();

        [$other, $otherOrganization] = $this->personalAccount('Outra Docente Fictícia');
        $this->heTeacher = $other;
        $this->heOrganization = $otherOrganization;
        $this->grantHigherEducation();
        $this->heAct()->put($this->url("/{$enrollment->ulid}"), ['name' => 'Intruso', 'number' => null, 'seen_name' => 'Estudante Fictício 1', 'seen_number' => 'F01'])->assertNotFound();
        $this->assertSame(0, DB::table('higher_education_corrections')->count());
    }

    #[Test]
    public function a_correction_over_data_changed_meanwhile_or_in_an_archived_unit_is_refused(): void
    {
        $this->higherUnit(1);
        $url = $this->url("/{$this->heEnrollments[0]->ulid}");

        $this->heAct()->put($url, ['name' => 'Outro', 'number' => 'F01', 'seen_name' => 'Nome Antigo', 'seen_number' => 'F01'])->assertSessionHasErrors('name');

        $second = $this->secondUnit();
        $this->heAct()->post("/superior/unidades/{$second->ulid}/estudantes", ['name' => 'Estudante Fictício 1', 'number' => 'F01', 'resolution' => 'same']);
        DB::table('classes')->where('id', $second->id)->update(['archived_at' => now()]);
        $this->heAct()->put($url, ['name' => 'Outro', 'number' => 'F01', 'seen_name' => 'Estudante Fictício 1', 'seen_number' => 'F01'])->assertSessionHasErrors('name');
        $this->assertSame(0, DB::table('higher_education_corrections')->count());
    }

    #[Test]
    public function a_name_stored_with_an_invisible_character_can_still_be_corrected(): void
    {
        $this->higherUnit(1);
        $enrollment = $this->heEnrollments[0];
        $stored = "\u{200B}Nome Invisível\u{200B}";
        $this->inTenant($this->heOrganization, fn () => $enrollment->student->identity()->sole()->update(['display_name' => $stored]));

        // O TrimStrings apara o `seen_name` que o navegador devolve.
        $this->heAct()->put($this->url("/{$enrollment->ulid}"), ['name' => 'Nome Certo', 'number' => 'F01', 'seen_name' => $stored, 'seen_number' => 'F01'])->assertSessionHasNoErrors();
    }

    #[Test]
    public function adding_by_hand_a_student_that_already_has_a_record_proposes_it_and_creates_nothing(): void
    {
        $this->higherUnit(1);
        $second = $this->secondUnit();
        $url = "/superior/unidades/{$second->ulid}/estudantes";

        $this->heAct()->post($url, ['name' => 'Estudante Fictício 1', 'number' => 'F01'])->assertSessionHasErrors(['duplicate', 'duplicate_options' => 'same']);
        $this->assertSame(1, $this->students());

        $this->heAct()->post($url, ['name' => 'Estudante Fictício 1', 'number' => 'F01', 'resolution' => 'same'])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->students());
        $this->assertSame(1, $this->inTenant($this->heOrganization, fn () => $second->enrollments()->count()));
    }

    #[Test]
    public function a_homonym_without_a_number_asks_before_creating_a_second_record(): void
    {
        $this->higherUnit(1);

        $this->heAct()->post($this->url(), ['name' => 'estudante fictício 1'])->assertSessionHasErrors(['duplicate', 'duplicate_options' => 'other']);
        $this->assertSame(1, $this->students());

        $this->heAct()->post($this->url(), ['name' => 'estudante fictício 1', 'resolution' => 'other'])->assertSessionHasNoErrors();
        $this->assertSame(2, $this->students());
    }

    #[Test]
    public function a_number_that_belongs_to_a_record_with_another_name_is_refused(): void
    {
        $this->higherUnit(1);
        $second = $this->secondUnit();

        $this->heAct()->post("/superior/unidades/{$second->ulid}/estudantes", ['name' => 'Nome Diferente', 'number' => 'F01', 'resolution' => 'other'])->assertSessionHasErrors('number');
        $this->assertSame(1, $this->students());
    }
}
