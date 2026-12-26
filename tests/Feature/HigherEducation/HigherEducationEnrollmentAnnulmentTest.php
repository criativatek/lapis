<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\HigherEducation\SaveHigherEducationExamAttempt;
use App\Models\AcademicYear;
use App\Models\AuditEvent;
use App\Models\EnrollmentStatus;
use App\Models\HigherEducationComponentScore;
use App\Models\HigherEducationCorrection;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\StudentEnrollmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

class HigherEducationEnrollmentAnnulmentTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    private function url(string $suffix): string
    {
        return "/superior/unidades/{$this->heClass->ulid}/estudantes/{$suffix}";
    }

    private function secondUnit(): SchoolClass
    {
        $year = $this->inTenant($this->heOrganization, fn () => $this->heClass->academicYear);
        $this->heAct()->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Segunda Unidade', 'code' => 'UF02', 'label' => 'T'])->assertSessionHasNoErrors();

        return $this->inTenant($this->heOrganization, fn () => SchoolClass::query()->whereKeyNot($this->heClass->id)->sole());
    }

    #[Test]
    public function an_annulled_enrolment_leaves_the_sheet_keeps_its_grades_and_can_be_restored(): void
    {
        $this->higherUnit(2);
        $this->grade('14', '12')->assertSessionHasNoErrors();
        $enrollment = $this->heEnrollments[0];
        $before = $this->resultFor();

        $this->heAct()->post($this->url("{$enrollment->ulid}/anular"))->assertSessionHasNoErrors();
        $this->heAct()->post($this->url("{$enrollment->ulid}/anular"))->assertSessionHasNoErrors();

        $props = $this->unitProps();
        $this->assertCount(1, $props['students']);
        $this->assertCount(1, $props['results']);
        $this->assertSame([$enrollment->ulid], array_column($props['annulled'], 'enrollment'));
        $this->assertSame(2, $this->inTenant($this->heOrganization, fn () => HigherEducationComponentScore::query()->where('enrollment_id', $enrollment->id)->count()));
        $this->assertSame(1, $this->inTenant($this->heOrganization, fn () => HigherEducationCorrection::query()->where('kind', 'enrollment')->count()));
        $this->grade('15', null)->assertSessionHasErrors();

        $this->heAct()->post($this->url("{$enrollment->ulid}/repor"))->assertSessionHasNoErrors();
        $this->assertSame(EnrollmentStatus::Active, $this->inTenant($this->heOrganization, fn () => $enrollment->fresh()->status));
        $this->assertEquals($before, $this->resultFor());
        $this->assertSame(1, $this->inTenant($this->heOrganization, fn () => AuditEvent::query()->where('event', 'higher_education.enrollment_restored')->count()));
    }

    #[Test]
    public function an_enrolment_in_the_wrong_unit_moves_to_the_right_one_with_the_same_record(): void
    {
        $this->higherUnit(1);
        $second = $this->secondUnit();

        $this->heAct()->post($this->url("{$this->heEnrollments[0]->ulid}/anular"), ['target' => $second->ulid])->assertSessionHasNoErrors();

        $this->assertSame(1, $this->inTenant($this->heOrganization, fn () => Student::query()->count()));
        $this->assertSame(1, $this->inTenant($this->heOrganization, fn () => $second->enrollments()->notAnnulled()->count()));
        $this->assertSame(0, $this->inTenant($this->heOrganization, fn () => $this->heClass->enrollments()->notAnnulled()->count()));
    }

    #[Test]
    public function adding_an_annulled_student_again_asks_to_restore_instead_of_duplicating(): void
    {
        $this->higherUnit(1);
        $this->heAct()->post($this->url("{$this->heEnrollments[0]->ulid}/anular"))->assertSessionHasNoErrors();

        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/estudantes", ['name' => 'Estudante Fictício 1', 'number' => 'F01'])
            ->assertSessionHasErrors(['duplicate', 'duplicate_options' => 'restore,other']);
        $this->assertSame(1, $this->inTenant($this->heOrganization, fn () => Student::query()->count()));
    }

    #[Test]
    public function an_annulled_enrolment_never_blocks_the_right_person_nor_the_correction_of_a_number(): void
    {
        $this->higherUnit(2);
        $annulled = $this->heEnrollments[0];
        $this->heAct()->post($this->url("{$annulled->ulid}/anular"))->assertSessionHasNoErrors();
        $url = "/superior/unidades/{$this->heClass->ulid}/estudantes";

        $this->heAct()->postJson("{$url}/lista/pre-visualizar", ['text' => "Número\tNome\nF01\tEstudante Fictício 1\nF01\tMaria Dona"])
            ->assertOk()->assertJsonPath('rows.0.annulled_enrollment', $annulled->ulid)->assertJsonPath('rows.0.action', 'none');
        $this->heAct()->put("{$url}/{$this->heEnrollments[1]->ulid}", ['name' => 'Estudante Fictício 2', 'number' => 'F01', 'seen_name' => 'Estudante Fictício 2', 'seen_number' => 'F02'])->assertSessionHasNoErrors();
        // Com o número agora ocupado, repor é recusado até se corrigir um dos dois.
        $this->heAct()->post($this->url("{$annulled->ulid}/repor"))->assertSessionHasErrors('target');
        $this->heAct()->put("{$url}/{$annulled->ulid}", ['name' => 'Estudante Fictício 1', 'number' => 'F09', 'seen_name' => 'Estudante Fictício 1', 'seen_number' => 'F01'])->assertSessionHasNoErrors();
        $this->heAct()->post($this->url("{$annulled->ulid}/repor"))->assertSessionHasNoErrors();
    }

    #[Test]
    public function the_person_who_really_has_the_number_of_an_annulled_one_can_be_added(): void
    {
        $this->higherUnit(1);
        $this->heAct()->post($this->url("{$this->heEnrollments[0]->ulid}/anular"))->assertSessionHasNoErrors();

        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/estudantes", ['name' => 'Maria Dona', 'number' => 'F01'])->assertSessionHasNoErrors();

        $this->assertSame(1, $this->inTenant($this->heOrganization, fn () => $this->heClass->enrollments()->notAnnulled()->count()));
    }

    #[Test]
    public function another_person_with_the_number_of_an_annulled_one_is_added_with_a_warning(): void
    {
        $this->higherUnit(1);
        $this->heAct()->post($this->url("{$this->heEnrollments[0]->ulid}/anular"))->assertSessionHasNoErrors();

        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/estudantes", ['name' => 'Maria Dona', 'number' => 'F01'])->assertSessionHasNoErrors();

        $this->assertSame('warning', session('inertia.flash_data.toast.type'));
        $this->assertStringContainsString('inscrição anulada', (string) session('inertia.flash_data.toast.message'));
    }

    #[Test]
    public function associating_an_existing_record_with_the_number_of_an_annulled_one_also_warns(): void
    {
        $this->higherUnit(1);
        $this->heAct()->post($this->url("{$this->heEnrollments[0]->ulid}/anular"))->assertSessionHasNoErrors();
        $second = $this->secondUnit();
        $this->inTenant($this->heOrganization, fn () => app(StudentEnrollmentService::class)->enrollNew($second, ['name' => 'Maria Dona', 'school_number' => 'F01']));

        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/estudantes", ['name' => 'Maria Dona', 'number' => 'F01', 'resolution' => 'same'])->assertSessionHasNoErrors();

        $this->assertSame(2, $this->inTenant($this->heOrganization, fn () => Student::query()->count()));
        $this->assertSame('warning', session('inertia.flash_data.toast.type'));
        $this->assertStringContainsString('inscrição anulada', (string) session('inertia.flash_data.toast.message'));
    }

    #[Test]
    public function a_name_stored_with_outer_spaces_can_still_be_corrected(): void
    {
        $this->higherUnit(1);
        $enrollment = $this->heEnrollments[0];
        $this->inTenant($this->heOrganization, fn () => $enrollment->student->identity()->sole()->update(['display_name' => ' Nome Com Espaços ']));

        // O que o navegador devolve: o TrimStrings apara o `seen_name`.
        $this->heAct()->put($this->url($enrollment->ulid), ['name' => 'Nome Certo', 'number' => 'F01', 'seen_name' => ' Nome Com Espaços ', 'seen_number' => 'F01'])->assertSessionHasNoErrors();
    }

    #[Test]
    public function an_exam_is_never_recorded_for_an_enrolment_annulled_meanwhile(): void
    {
        $this->higherUnit(1);
        $enrollment = $this->heEnrollments[0];
        $stale = $this->inTenant($this->heOrganization, fn () => $enrollment->fresh());
        $this->heAct()->post($this->url("{$enrollment->ulid}/anular"))->assertSessionHasNoErrors();

        $this->expectException(ValidationException::class);
        $this->inTenant($this->heOrganization, fn () => app(SaveHigherEducationExamAttempt::class)->create($this->heClass, $stale, ['season' => 'normal', 'score' => '10', 'status' => 'recorded'], $this->heTeacher));
    }

    #[Test]
    public function the_record_never_moves_to_another_institution(): void
    {
        $this->higherUnit(1);
        $this->heAct()->post('/superior/anos', ['label' => '2028/2029', 'starts_on' => '2028-09-01', 'ends_on' => '2029-07-31', 'institution_name' => 'Outra Instituição Fictícia'])->assertSessionHasNoErrors();
        $year = $this->inTenant($this->heOrganization, fn () => AcademicYear::query()->orderByDesc('id')->first());
        $this->heAct()->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Noutra Casa', 'code' => 'NC1', 'label' => 'T'])->assertSessionHasNoErrors();
        $other = $this->inTenant($this->heOrganization, fn () => SchoolClass::query()->whereKeyNot($this->heClass->id)->sole());

        $this->assertSame([], $this->unitProps()['otherUnits']);
        $this->heAct()->post($this->url("{$this->heEnrollments[0]->ulid}/anular"), ['target' => $other->ulid])->assertSessionHasErrors('target');
        $this->assertSame(1, $this->inTenant($this->heOrganization, fn () => $this->heClass->enrollments()->notAnnulled()->count()));
    }

    #[Test]
    public function a_real_unit_of_another_account_is_never_a_target(): void
    {
        $this->higherUnit(1);
        [$owner, $ownerOrganization, $ownerClass, $enrollment] = [$this->heTeacher, $this->heOrganization, $this->heClass, $this->heEnrollments[0]];
        [$other, $otherOrganization] = $this->personalAccount('Outra Docente Fictícia');
        [$this->heTeacher, $this->heOrganization] = [$other, $otherOrganization];
        $this->grantHigherEducation();
        $this->heAct()->post('/superior/anos', ['label' => '2027/2028', 'starts_on' => '2027-09-01', 'ends_on' => '2028-07-31'])->assertSessionHasNoErrors();
        $year = $this->inTenant($otherOrganization, fn () => AcademicYear::query()->sole());
        $this->heAct()->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Alheia', 'code' => 'AL1', 'label' => 'T'])->assertSessionHasNoErrors();
        $foreign = $this->inTenant($otherOrganization, fn () => SchoolClass::query()->sole());

        [$this->heTeacher, $this->heOrganization] = [$owner, $ownerOrganization];
        $this->heAct()->post("/superior/unidades/{$ownerClass->ulid}/estudantes/{$enrollment->ulid}/anular", ['target' => $foreign->ulid])->assertNotFound();
        $this->assertSame(0, DB::table('enrollments')->where('class_id', $foreign->id)->count());
        $this->assertSame(1, $this->inTenant($ownerOrganization, fn () => $ownerClass->enrollments()->notAnnulled()->count()));
    }

    #[Test]
    public function another_account_cannot_annul(): void
    {
        $this->higherUnit(1);
        $enrollment = $this->heEnrollments[0];
        $url = $this->url("{$enrollment->ulid}/anular");
        $ownerOrganization = $this->heOrganization;

        [$other, $otherOrganization] = $this->personalAccount('Outra Docente Fictícia');
        [$this->heTeacher, $this->heOrganization] = [$other, $otherOrganization];
        $this->grantHigherEducation();
        $this->heAct()->post($url)->assertNotFound();

        $this->assertSame(1, $this->inTenant($ownerOrganization, fn () => $this->heClass->enrollments()->notAnnulled()->count()));
    }
}
