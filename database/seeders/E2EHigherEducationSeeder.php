<?php

namespace Database\Seeders;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Actions\HigherEducation\AcceptHigherEducationConditions;
use App\Actions\HigherEducation\SaveHigherEducationRegime;
use App\Domain\HigherEducation\RegimeTemplate;
use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\EducationLevel;
use App\Models\Subject;
use App\Models\User;
use App\Services\ClassService;
use App\Services\StudentEnrollmentService;
use App\Support\Entitlements\Entitlements;
use App\Support\HigherEducation\Conditions;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Uma docente fictícia do Ensino Superior, à parte do cenário escolar: uma unidade curricular com o
 * regime-modelo e doze estudantes fictícios, para os testes no browser da grelha de correção.
 * Só corre no ambiente dos testes no browser.
 */
class E2EHigherEducationSeeder extends Seeder
{
    public const UNIT_CODE = 'UF01';

    public function run(): void
    {
        if (! (app()->environment('e2e') && app()->environmentFile() === '.env.e2e'
            && Env::get('E2E_SEEDER_ALLOWED') == '1' && config('database.default') === 'sqlite')) {
            throw new RuntimeException('O E2EHigherEducationSeeder só corre no ambiente de testes (e2e).');
        }

        /** @var array{password: string, lecturer: string} $settings */
        $settings = json_decode((string) file_get_contents(base_path('tests/e2e/support/settings.json')), true, flags: JSON_THROW_ON_ERROR);

        $lecturer = User::factory()->create([
            'name' => 'Docente Fictícia do Superior',
            'email' => $settings['lecturer'],
            'password' => Hash::make($settings['password']),
        ]);
        $lecturer->forceFill(['privacy_notice_dismissed_at' => now()])->save();
        $organization = $lecturer->personalOrganization();

        $lecturer->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($organization, $lecturer, ['higher_education'], 90, 'Cenário fictício dos testes');
        $lecturer->forceFill(['is_platform_admin' => false])->save();
        app(Entitlements::class)->flush();

        // Sem a aceitação das condições a área fica só para consulta. A aceitação vale para os documentos
        // em vigor nos pedidos, que o servidor dos testes atende à data real: não à data fixa do cenário.
        $seedNow = Carbon::getTestNow();
        Carbon::setTestNow();
        app(AcceptHigherEducationConditions::class)->handle($organization, $lecturer, Conditions::SYNTHETIC);
        Carbon::setTestNow($seedNow);

        app(CurrentOrganization::class)->runFor($organization, function () use ($lecturer): void {
            Auth::setUser($lecturer);
            $year = AcademicYear::create([
                'label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'institution_name' => 'Instituição Fictícia',
                'education_level' => EducationLevel::Higher, 'country_code' => 'PT', 'status' => AcademicYearStatus::Active,
            ]);
            $subject = Subject::create(['name' => 'Fundamentos de Exemplo', 'code' => self::UNIT_CODE]);
            $class = app(ClassService::class)->create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'grade_level' => null,
                'assessment_profile_version_id' => null, 'label' => 'Turma A', 'status' => 'preparation',
            ], $lecturer);
            app(SaveHigherEducationRegime::class)->applyTemplate($class, RegimeTemplate::attributes('two_exams_minimums_improvement'), false, null);

            $names = ['Ana Exemplo', 'Bruno Exemplo', 'Carla Exemplo', 'Diogo Exemplo', 'Eva Exemplo', 'Filipe Exemplo',
                'Gabriela Exemplo', 'Hugo Exemplo', 'Inês Exemplo', 'João Exemplo', 'Lara Exemplo', 'Mário Exemplo'];
            foreach ($names as $index => $name) {
                app(StudentEnrollmentService::class)->enrollNew($class, ['name' => $name, 'school_number' => (string) (20260001 + $index)]);
            }
            Auth::forgetUser();
        });
    }
}
