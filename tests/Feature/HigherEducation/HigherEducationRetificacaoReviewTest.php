<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\HigherEducation\SaveHigherEducationExamAttempt;
use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\HigherEducationExamAttempt;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\Feature\HigherEducation\Concerns\RestoresHigherEducationBackups;
use Tests\TestCase;

/** Achados da revisão da retificação: segundo restauro, permissões, repetição de unidades e anuladas. */
class HigherEducationRetificacaoReviewTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsHigherEducationUnits;
    use RefreshDatabase;
    use RestoresHigherEducationBackups;

    private function attempt(): HigherEducationExamAttempt
    {
        return $this->inTenant($this->heOrganization, fn () => HigherEducationExamAttempt::query()->sole());
    }

    private function revision(): int
    {
        return (int) DB::table('higher_education_score_events')->where('organization_id', $this->heOrganization->id)->where('subject', 'exam')->max('id');
    }

    private function unitUrl(): string
    {
        return "/superior/unidades/{$this->heClass->ulid}";
    }

    /** @return array<string, string> */
    private function seenUnit(): array
    {
        $unit = $this->unitProps()['unit'];

        return ['seen_name' => $unit['name'], 'seen_code' => $unit['code'], 'seen_label' => $unit['label']];
    }

    private function addUnit(string $name, ?string $code, string $label): SchoolClass
    {
        $year = $this->inTenant($this->heOrganization, fn () => $this->heClass->academicYear);
        $this->heAct()->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => $name, 'code' => $code, 'label' => $label])->assertSessionHasNoErrors();

        return $this->inTenant($this->heOrganization, fn () => SchoolClass::query()->orderByDesc('id')->first());
    }

    /** @return array<string, array{string}> */
    public static function changesInTheDestination(): array
    {
        return ['anulada' => ['annul'], 'corrigida' => ['correct']];
    }

    #[Test]
    #[DataProvider('changesInTheDestination')]
    public function restoring_the_same_file_again_never_adds_a_second_attempt(string $change): void
    {
        Storage::fake('local');
        $this->higherUnit(1);
        $this->grade('4', '4')->assertSessionHasNoErrors();
        $this->examAttempt('15')->assertSessionHasNoErrors();
        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);

        // A origem continua a existir: no destino, a tentativa nasce com um identificador novo.
        [$actor, $destination] = $this->cleanDestination('Destino');
        $this->actAs($actor, $destination);
        [$this->heTeacher, $this->heOrganization] = [$actor, $destination];
        $this->grantHigherEducation();
        $this->confirmImport($this->uploadBackup($file, $actor, $destination), $actor, $destination);
        $this->heClass = $this->inTenant($destination, fn () => SchoolClass::query()->sole());
        $this->heEnrollments = $this->inTenant($destination, fn () => $this->heClass->enrollments()->get()->all());
        $attempt = $this->attempt();
        if ($change === 'annul') {
            $this->heAct()->post("/superior/exames/{$attempt->ulid}/anular", ['revision' => $this->revision()])->assertSessionHasNoErrors();
        } else {
            $this->heAct()->put("/superior/exames/{$attempt->ulid}", ['score' => '11', 'status' => 'recorded', 'revision' => $this->revision()])->assertSessionHasNoErrors();
        }
        $expected = $this->resultFor()['simulated_final'];

        $this->confirmImport($this->uploadBackup($file, $actor, $destination), $actor, $destination);

        $this->assertSame(1, DB::table('higher_education_exam_attempts')->where('organization_id', $destination->id)->count());
        $this->assertSame($expected, $this->resultFor()['simulated_final']);
    }

    /** @return array<string, array{list<array<string, string>>, bool}> */
    public static function movesInTheDestination(): array
    {
        return [
            'data corrigida' => [[['taken_on' => '2027-03-01']], false],
            'época corrigida' => [[['season' => 'appeal']], false],
            'data corrigida e depois anulada' => [[['taken_on' => '2027-03-01']], true],
        ];
    }

    /** @param  list<array<string, string>>  $corrections */
    #[Test]
    #[DataProvider('movesInTheDestination')]
    public function an_attempt_moved_to_another_date_or_season_is_still_the_same_one(array $corrections, bool $annul): void
    {
        Storage::fake('local');
        $this->higherUnit(1);
        $this->grade('4', '4')->assertSessionHasNoErrors();
        $this->examAttempt('15')->assertSessionHasNoErrors();
        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);

        [$actor, $destination] = $this->cleanDestination('Destino');
        $this->actAs($actor, $destination);
        [$this->heTeacher, $this->heOrganization] = [$actor, $destination];
        $this->grantHigherEducation();
        $this->confirmImport($this->uploadBackup($file, $actor, $destination), $actor, $destination);
        $this->heClass = $this->inTenant($destination, fn () => SchoolClass::query()->sole());
        $this->heEnrollments = $this->inTenant($destination, fn () => $this->heClass->enrollments()->get()->all());
        $attempt = $this->attempt();
        foreach ($corrections as $correction) {
            $this->heAct()->put("/superior/exames/{$attempt->ulid}", ['score' => '15', 'status' => 'recorded', ...$correction, 'revision' => $this->revision()])->assertSessionHasNoErrors();
        }
        if ($annul) {
            $this->heAct()->post("/superior/exames/{$attempt->ulid}/anular", ['revision' => $this->revision()])->assertSessionHasNoErrors();
        }
        $expected = $this->resultFor()['simulated_final'];
        $statuses = fn (): array => DB::table('higher_education_exam_attempts')->where('organization_id', $destination->id)->pluck('status')->all();
        $before = $statuses();

        $this->confirmImport($this->uploadBackup($file, $actor, $destination), $actor, $destination);

        $this->assertSame($before, $statuses());
        $this->assertSame($expected, $this->resultFor()['simulated_final']);
    }

    #[Test]
    public function an_outer_space_in_the_stored_name_does_not_make_an_edition_change_a_rename(): void
    {
        $this->higherUnit(1);
        DB::table('subjects')->where('id', $this->heClass->subject_id)->update(['name' => "Nome Com NBSP\u{00A0}"]);
        // Usada fora do superior: renomear é recusado, mudar a edição não.
        DB::table('domains')->insert(['ulid' => (string) Str::ulid(), 'organization_id' => $this->heOrganization->id, 'subject_id' => $this->heClass->subject_id, 'name' => 'Domínio', 'code' => 'D1', 'sequence' => 1, 'is_active' => true]);
        $seen = $this->seenUnit();

        $this->heAct()->put($this->unitUrl(), ['name' => 'Nome Com NBSP', 'code' => $seen['seen_code'], 'label' => 'Outra edição', ...$seen])->assertSessionHasNoErrors();

        $this->assertSame('Outra edição', $this->unitProps()['unit']['label']);
    }

    #[Test]
    public function a_member_without_permission_over_the_subject_only_changes_the_edition(): void
    {
        $head = User::factory()->create(['name' => 'Responsável Fictícia']);
        $member = User::factory()->create(['name' => 'Membro Fictício']);
        $school = $this->institution($head, [$member]);
        $this->overrideModule($school, 'higher_education', true);
        $this->acceptHigherEducationConditions($school);
        app(Entitlements::class)->flush();
        $this->actAs($head, $school)->post('/superior/anos', ['label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'institution_name' => 'Instituição Fictícia'])->assertSessionHasNoErrors();
        $year = $this->inTenant($school, fn () => AcademicYear::query()->where('education_level', EducationLevel::Higher)->sole());
        $subject = $this->inTenant($school, fn () => Subject::create(['name' => 'Disciplina Da Instituição', 'code' => 'DI01']));
        [$this->heTeacher, $this->heOrganization] = [$member, $school];
        $this->heAct()->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Disciplina Da Instituição', 'code' => 'DI01', 'label' => 'T'])->assertSessionHasNoErrors();
        $this->heClass = $this->inTenant($school, fn () => SchoolClass::query()->sole());

        $this->heAct()->put($this->unitUrl(), ['name' => 'Renomeada Pelo Membro', 'code' => 'DI01', 'label' => 'T', ...$this->seenUnit()])->assertSessionHasErrors('name');
        $this->assertSame('Disciplina Da Instituição', DB::table('subjects')->where('id', $subject->id)->value('name'));
        $this->heAct()->put($this->unitUrl(), ['name' => 'Disciplina Da Instituição', 'code' => 'DI01', 'label' => 'T2', ...$this->seenUnit()])->assertSessionHasNoErrors();
    }

    #[Test]
    public function correcting_uses_the_same_comparison_as_creating(): void
    {
        $this->higherUnit(1);
        $this->addUnit('Álgebra', 'ALG1', 'T');

        // Só o acento de diferença: a criação recusa, a correção também.
        $this->heAct()->put($this->unitUrl(), ['name' => 'Outra', 'code' => 'ÁLG1', 'label' => 'T', ...$this->seenUnit()])->assertSessionHasErrors('code');
        $this->heAct()->put($this->unitUrl(), ['name' => 'Outra', 'code' => 'ALG2', 'label' => 'T', ...$this->seenUnit()])->assertSessionHasNoErrors();
    }

    #[Test]
    public function only_the_code_of_a_unit_with_a_homonym_can_be_changed(): void
    {
        $this->higherUnit(1);
        $name = $this->unitProps()['unit']['name'];
        $this->addUnit($name, 'HOM2', $this->unitProps()['unit']['label']);

        $this->heAct()->put($this->unitUrl(), ['name' => $name, 'code' => 'HOM3', 'label' => $this->unitProps()['unit']['label'], ...$this->seenUnit()])->assertSessionHasNoErrors();
        $this->assertSame('HOM3', $this->unitProps()['unit']['code']);
    }

    #[Test]
    public function a_unit_stored_with_a_non_breaking_space_can_still_be_corrected(): void
    {
        $this->higherUnit(1);
        DB::table('subjects')->where('id', $this->heClass->subject_id)->update(['name' => "Nome Com NBSP\u{00A0}"]);

        $this->heAct()->put($this->unitUrl(), ['name' => 'Nome Certo', 'code' => 'NC1', 'label' => 'T', ...$this->seenUnit()])->assertSessionHasNoErrors();
    }

    /** @return array<string, array{string}> */
    public static function attemptActions(): array
    {
        return ['corrigir' => ['update'], 'anular' => ['annul'], 'repor' => ['restore']];
    }

    #[Test]
    #[DataProvider('attemptActions')]
    public function an_attempt_is_never_changed_for_an_enrolment_annulled_meanwhile(string $action): void
    {
        $this->higherUnit(1);
        $this->grade('4', '4')->assertSessionHasNoErrors();
        $this->examAttempt('15')->assertSessionHasNoErrors();
        if ($action === 'restore') {
            $this->heAct()->post("/superior/exames/{$this->attempt()->ulid}/anular", ['revision' => $this->revision()])->assertSessionHasNoErrors();
        }
        $attempt = $this->attempt();
        $revision = $this->revision();
        $this->heAct()->post("{$this->unitUrl()}/estudantes/{$this->heEnrollments[0]->ulid}/anular")->assertSessionHasNoErrors();

        // O controlador já viu a inscrição ativa: quem recusa tem de ser a ação, dentro da transação.
        $this->expectException(ValidationException::class);
        $this->inTenant($this->heOrganization, function () use ($action, $attempt, $revision): void {
            $exams = app(SaveHigherEducationExamAttempt::class);
            match ($action) {
                'update' => $exams->update($this->heClass, $attempt, ['score' => '3', 'status' => 'recorded', 'revision' => $revision], $this->heTeacher),
                'annul' => $exams->annul($this->heClass, $attempt, $revision, $this->heTeacher),
                'restore' => $exams->restore($this->heClass, $attempt, $revision, $this->heTeacher),
            };
        });
    }
}
