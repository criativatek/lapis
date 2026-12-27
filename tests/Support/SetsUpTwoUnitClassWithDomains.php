<?php

namespace Tests\Support;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\ClassTeachingStartReason;
use App\Models\Domain;
use App\Models\Instrument;
use App\Models\InstrumentType;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\MigrateClassProfile;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Assessment\RecordScores;
use App\Services\Classes\ClassTeachingHistory;
use App\Services\StudentEnrollmentService;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Carbon;

/**
 * Turma fictícia com duas unidades formais, um perfil de três domínios
 * («Alfa», «Beta», «Gama») e um elemento corrigido em cada unidade, com
 * desempenho diferente por aluno, por domínio e por unidade — para que o
 * resultado isolado, o contínuo e o acumulado dêem números diferentes.
 */
trait SetsUpTwoUnitClassWithDomains
{
    protected User $teacher;

    protected SchoolClass $class;

    protected AssessmentProfile $profile;

    protected AcademicPeriod $firstUnit;

    protected AcademicPeriod $secondUnit;

    /** @var array<string, Instrument> «P1» e «P2» */
    protected array $elements = [];

    protected function setUpTwoUnitClass(): void
    {
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2027-03-20 10:00:00'));

        $this->teacher = User::factory()->create(['email' => (string) config('lapis.demo_teacher_email')]);
        $this->seed(DemoDataSeeder::class);

        $this->inTenant(function (): void {
            $year = AcademicYear::where('label', '2026/2027')->firstOrFail();
            $this->firstUnit = $year->periods()->where('sequence', 1)->firstOrFail();
            $this->secondUnit = $year->periods()->where('sequence', 2)->firstOrFail();

            $profile = app(ProfileBuilder::class)->create(
                ['academic_year_id' => $year->id, 'subject_id' => Subject::where('code', 'PT7')->firstOrFail()->id, 'name' => 'Perfil fictício de três domínios', 'description' => null],
                Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id,
                [['name' => 'Alfa', 'weight' => 40], ['name' => 'Beta', 'weight' => 30], ['name' => 'Gama', 'weight' => 30]],
                ['8.º'],
            );
            $version = app(ActivateProfileVersion::class)->activate($profile->draftVersion(), $this->teacher);
            $this->profile = $profile->refresh();

            $this->class = SchoolClass::create([
                'academic_year_id' => $year->id,
                'subject_id' => $profile->subject_id,
                'label' => '8.º Y',
                'grade_level' => '8.º',
                'status' => 'active',
                'assessment_profile_version_id' => $version->id,
            ]);
            app(ClassTeachingHistory::class)->starting(
                ClassTeachingStartReason::ClassCreated,
                $this->teacher,
                fn () => $this->class->teachers()->attach($this->teacher, ['role' => 'owner']),
            );
            foreach ([1, 2, 3] as $number) {
                app(StudentEnrollmentService::class)->enrollNew($this->class, ['name' => "Aluno Fictício {$number}", 'class_number' => $number, 'enrolled_on' => '2026-09-14']);
            }

            $this->elements['P1'] = $this->element('P1', $this->firstUnit, [1 => [0.9, 0.8, 0.5], 2 => [0.6, 0.5, 0.9], 3 => [0.4, 0.7, 0.6]]);
            $this->elements['P2'] = $this->element('P2', $this->secondUnit, [1 => [0.95, 0.3, 0.8], 2 => [0.8, 0.2, 0.7], 3 => [0.7, 0.4, 0.5]]);
        });
    }

    /**
     * Q1 só Alfa, Q2 só Beta, Q3 só Gama e Q4 repartida (33,3333 % Beta, o resto Alfa).
     *
     * @param  array<int, array{float, float, float}>  $performance  número => [Alfa, Beta, Gama]
     */
    protected function element(string $title, AcademicPeriod $unit, array $performance): Instrument
    {
        $d = $this->domainIds();
        $class = SchoolClass::query()->whereKey($this->class->id)->firstOrFail();

        $instrument = app(InstrumentBuilder::class)->create($class, [
            'academic_period_id' => $unit->id,
            'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
            'title' => $title,
            'applied_on' => $unit->starts_on->copy()->addDays(20)->toDateString(),
            'status' => 'in_correction',
            'counts_toward_classification' => true,
            'purpose' => 'summative',
            'total_points' => 100,
        ], [
            ['code' => 'Q1', 'points_possible' => 30, 'domains' => [['domain_id' => $d['Alfa'], 'allocation_percent' => 100]]],
            ['code' => 'Q2', 'points_possible' => 20, 'domains' => [['domain_id' => $d['Beta'], 'allocation_percent' => 100]]],
            ['code' => 'Q3', 'points_possible' => 20, 'domains' => [['domain_id' => $d['Gama'], 'allocation_percent' => 100]]],
            ['code' => 'Q4', 'points_possible' => 30, 'domains' => [
                ['domain_id' => $d['Alfa'], 'allocation_percent' => 66.6667],
                ['domain_id' => $d['Beta'], 'allocation_percent' => 33.3333],
            ]],
        ]);

        $items = $instrument->items->keyBy('code');
        $cells = [];
        foreach ($class->enrollments()->get() as $enrollment) {
            [$alpha, $beta, $gamma] = $performance[$enrollment->class_number];
            foreach (['Q1' => 30 * $alpha, 'Q2' => 20 * $beta, 'Q3' => 20 * $gamma, 'Q4' => 30 * ($alpha + $beta) / 2] as $code => $points) {
                $cells[] = ['enrollment_id' => $enrollment->id, 'instrument_item_id' => $items[$code]->id, 'result_state' => ResultState::Assessed->value, 'points_earned' => round($points * 2) / 2];
            }
        }
        app(RecordScores::class)->save($instrument, $cells, $this->teacher);

        return $instrument->refresh();
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    protected function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    protected function freshClass(): SchoolClass
    {
        return $this->inTenant(fn (): SchoolClass => SchoolClass::whereKey($this->class->id)->with('profileVersion')->firstOrFail());
    }

    /** @return array<string, int> */
    protected function domainIds(): array
    {
        return $this->inTenant(fn (): array => Domain::whereIn('name', ['Alfa', 'Beta', 'Gama'])->pluck('id', 'name')->map(fn ($id): int => (int) $id)->all());
    }

    /** A versão 2 do perfil, sem o domínio «Beta». */
    protected function versionWithoutBeta(): AssessmentProfileVersion
    {
        return $this->inTenant(function (): AssessmentProfileVersion {
            $profile = AssessmentProfile::whereKey($this->profile->id)->firstOrFail();
            app(ProfileBuilder::class)->update(
                $profile,
                ['subject_id' => $profile->subject_id, 'name' => $profile->name, 'description' => null, 'academic_year_id' => $profile->academic_year_id],
                $profile->currentVersion->scale_id,
                [['name' => 'Alfa', 'weight' => 50], ['name' => 'Gama', 'weight' => 50]],
                ['8.º'],
            );

            return app(ActivateProfileVersion::class)->activate($profile->refresh()->draftVersion(), $this->teacher);
        });
    }

    protected function migrateTo(AssessmentProfileVersion $version): void
    {
        $this->inTenant(fn () => app(MigrateClassProfile::class)->migrate($this->freshClass(), $version, 'Teste: retirar um domínio.', $this->teacher));
    }
}
