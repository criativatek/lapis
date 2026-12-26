<?php

namespace Tests\Feature\HigherEducation;

use App\Models\HigherEducationCorrection;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationScoreEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

class HigherEducationUnitAndExamCorrectionTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    private function attempt(): HigherEducationExamAttempt
    {
        return $this->inTenant($this->heOrganization, fn () => HigherEducationExamAttempt::query()->sole());
    }

    /** @return array<string, string> */
    private function seenUnit(): array
    {
        $unit = $this->unitProps()['unit'];

        return ['seen_name' => $unit['name'], 'seen_code' => $unit['code'], 'seen_label' => $unit['label']];
    }

    private function revision(): int
    {
        return $this->inTenant($this->heOrganization, fn () => (int) HigherEducationScoreEvent::query()->where('subject', 'exam')->max('id'));
    }

    #[Test]
    public function the_unit_name_code_and_edition_are_corrected_with_the_previous_values_kept(): void
    {
        $this->higherUnit(1);
        $url = "/superior/unidades/{$this->heClass->ulid}";

        $this->heAct()->put($url, ['name' => 'Nome Certo', 'code' => 'NC01', 'label' => '2.º semestre', ...$this->seenUnit()])->assertSessionHasNoErrors();

        $unit = $this->unitProps()['unit'];
        $this->assertSame(['Nome Certo', 'NC01', '2.º semestre'], [$unit['name'], $unit['code'], $unit['label']]);
        $correction = $this->inTenant($this->heOrganization, fn () => HigherEducationCorrection::query()->where('kind', 'unit')->sole());
        $this->assertSame($this->heTeacher->id, $correction->recorded_by);
        $this->assertNotSame('Nome Certo', $correction->previous['name']);
    }

    #[Test]
    public function a_code_of_another_unit_is_refused(): void
    {
        $this->higherUnit(1);
        $year = $this->inTenant($this->heOrganization, fn () => $this->heClass->academicYear);
        $this->heAct()->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Segunda', 'code' => 'UF02', 'label' => 'T'])->assertSessionHasNoErrors();

        $this->heAct()->put("/superior/unidades/{$this->heClass->ulid}", ['name' => 'Qualquer', 'code' => 'uf02', 'label' => 'T', ...$this->seenUnit()])->assertSessionHasErrors('code');
        $this->assertSame(0, $this->inTenant($this->heOrganization, fn () => HigherEducationCorrection::query()->count()));
    }

    #[Test]
    public function an_annulled_exam_attempt_stops_counting_and_can_be_restored(): void
    {
        $this->higherUnit(1);
        $this->grade('4', '4')->assertSessionHasNoErrors();
        $before = $this->resultFor();
        $this->examAttempt('15')->assertSessionHasNoErrors();
        $with = $this->resultFor();
        $this->assertNotSame($before['simulated_final'], $with['simulated_final']);
        $attempt = $this->attempt();

        $this->heAct()->post("/superior/exames/{$attempt->ulid}/anular", ['revision' => $this->revision()])->assertSessionHasNoErrors();

        $this->assertSame($before['simulated_final'], $this->resultFor()['simulated_final']);
        $this->assertSame([], $this->resultFor()['exam_attempts']);
        $this->assertSame('annulled', $this->attempt()->status);
        $this->assertSame('15.00', $this->attempt()->score);
        $this->heAct()->put("/superior/exames/{$attempt->ulid}", ['score' => '16', 'status' => 'recorded', 'revision' => $this->revision()])->assertSessionHasErrors();

        $this->heAct()->post("/superior/exames/{$attempt->ulid}/repor", ['revision' => $this->revision()])->assertSessionHasNoErrors();
        $this->assertSame('recorded', $this->attempt()->status);
        $this->assertSame($with['simulated_final'], $this->resultFor()['simulated_final']);
    }

    #[Test]
    public function annulling_and_restoring_an_attempt_keeps_the_choice_of_which_one_counts(): void
    {
        $this->higherUnit(1);
        $this->grade('6', '7')->assertSessionHasNoErrors();
        $this->examAttempt('12')->assertSessionHasNoErrors();
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames", ['enrollment' => $this->heEnrollments[0]->ulid, 'season' => 'appeal', 'taken_on' => '2027-02-05', 'score' => '15', 'status' => 'recorded'])->assertSessionHasNoErrors();
        $low = $this->inTenant($this->heOrganization, fn () => HigherEducationExamAttempt::query()->where('score', '12.00')->sole());
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames/decisao", ['enrollment' => $this->heEnrollments[0]->ulid, 'attempt' => $low->ulid, 'reason' => 'Motivo fictício'])->assertSessionHasNoErrors();
        $before = $this->resultFor();
        $this->assertSame(12, $before['simulated_final']);
        $last = fn (): int => (int) HigherEducationScoreEvent::query()->withoutGlobalScopes()->where('exam_attempt_id', $low->id)->where('subject', 'exam')->max('id');

        $this->heAct()->post("/superior/exames/{$low->ulid}/anular", ['revision' => $last()])->assertSessionHasNoErrors();
        $this->heAct()->post("/superior/exames/{$low->ulid}/repor", ['revision' => $last()])->assertSessionHasNoErrors();

        $this->assertSame(12, $this->resultFor()['simulated_final']);
        // Corrigir a tentativa continua a desatualizar a decisão.
        $this->heAct()->put("/superior/exames/{$low->ulid}", ['score' => '13', 'status' => 'recorded', 'revision' => $last()])->assertSessionHasNoErrors();
        $this->assertNull($this->resultFor()['simulated_final']);
    }

    #[Test]
    public function the_exam_of_an_annulled_enrolment_cannot_be_changed(): void
    {
        $this->higherUnit(1);
        $this->grade('4', '4')->assertSessionHasNoErrors();
        $this->examAttempt('15')->assertSessionHasNoErrors();
        $attempt = $this->attempt();
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/estudantes/{$this->heEnrollments[0]->ulid}/anular")->assertSessionHasNoErrors();

        $this->heAct()->put("/superior/exames/{$attempt->ulid}", ['score' => '3', 'status' => 'recorded', 'revision' => $this->revision()])->assertNotFound();
        $this->assertSame('15.00', $this->attempt()->score);
    }

    #[Test]
    public function a_stale_form_or_a_name_used_elsewhere_is_refused(): void
    {
        $this->higherUnit(1);
        $url = "/superior/unidades/{$this->heClass->ulid}";
        $seen = $this->seenUnit();

        $this->heAct()->put($url, ['name' => 'X', 'code' => 'X1', 'label' => 'T', ...$seen, 'seen_name' => 'Outro Nome'])->assertSessionHasErrors('name');

        DB::table('domains')->insert(['ulid' => (string) Str::ulid(), 'organization_id' => $this->heOrganization->id, 'subject_id' => $this->heClass->subject_id, 'name' => 'Domínio', 'code' => 'D1', 'sequence' => 1, 'is_active' => true]);
        $this->heAct()->put($url, ['name' => 'X', 'code' => 'X1', 'label' => 'T', ...$seen])->assertSessionHasErrors('name');
    }

    #[Test]
    public function an_old_revision_or_another_account_cannot_annul(): void
    {
        $this->higherUnit(1);
        $this->grade('4', '4')->assertSessionHasNoErrors();
        $this->examAttempt('15')->assertSessionHasNoErrors();
        $attempt = $this->attempt();
        $url = "/superior/exames/{$attempt->ulid}/anular";

        $this->heAct()->post($url)->assertSessionHasErrors();

        [$owner, $ownerOrganization] = [$this->heTeacher, $this->heOrganization];
        [$other, $otherOrganization] = $this->personalAccount('Outra Docente Fictícia');
        [$this->heTeacher, $this->heOrganization] = [$other, $otherOrganization];
        $this->grantHigherEducation();
        $this->heAct()->post($url)->assertNotFound();
        $this->heAct()->put("/superior/unidades/{$this->heClass->ulid}", ['name' => 'X', 'label' => 'Y'])->assertNotFound();

        [$this->heTeacher, $this->heOrganization] = [$owner, $ownerOrganization];
        $this->assertSame('recorded', $this->attempt()->status);
    }
}
