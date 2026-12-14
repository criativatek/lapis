<?php

namespace Tests\Feature\Accompaniment\Concerns;

use App\Models\AcademicYear;
use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\Enrollment;
use App\Models\EvaluationAdaptationCode;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\Subject;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\SubscribesOrganizations;

/**
 * O andaime dos testes do acompanhamento (E13, incremento C): organizações com
 * a chave `accompaniment` concedida por override, turmas, alunos com e sem
 * inscrição, e acompanhamentos. SÓ DADOS FICTÍCIOS.
 *
 * `Carbon::setTestNow` é fixado ANTES de criar dados (`freezeToday`): um teste
 * que cria primeiro e viaja depois deixa as datas dos dados no futuro do relógio.
 */
trait BuildsAccompanimentFixtures
{
    use SubscribesOrganizations;

    protected function freezeToday(string $date = '2026-10-15'): void
    {
        $this->travelTo(Carbon::parse($date.' 10:00:00'));
    }

    protected function inTenant(Organization $organization, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization, $callback);
    }

    /**
     * Concede o módulo `accompaniment` à organização pelo mecanismo existente
     * (organization_module_overrides, ADR-0015) — nenhum plano o contém.
     */
    protected function grantAccompaniment(Organization $organization, bool $enabled = true): void
    {
        $this->overrideModule($organization, 'accompaniment', $enabled);
    }

    /**
     * Uma exceção por organização (organization_module_overrides): concede ou bloqueia
     * uma capacidade, seja qual for o plano.
     */
    protected function overrideModule(Organization $organization, string $moduleKey, bool $enabled): void
    {
        OrganizationModuleOverride::withoutGlobalScope('organization')->updateOrCreate(
            [
                'organization_id' => $organization->getKey(),
                'module_id' => Module::where('key', $moduleKey)->firstOrFail()->getKey(),
            ],
            ['enabled' => $enabled, 'reason' => 'Teste de concessão.'],
        );

        app(Entitlements::class)->flush();
    }

    /**
     * Uma conta pessoal com a área concedida.
     *
     * @return array{User, Organization}
     */
    protected function personalAccount(string $name = 'Professora Pessoal'): array
    {
        $user = User::factory()->create(['name' => $name]);
        $organization = $user->personalOrganization();
        $this->grantAccompaniment($organization);

        return [$user, $organization];
    }

    /**
     * Uma instituição com o responsável e os membros indicados, com a área
     * concedida.
     *
     * @param  list<User>  $members
     */
    protected function institution(User $head, array $members = []): Organization
    {
        $organization = Organization::factory()->institutional()->create(['owner_id' => $head->id]);
        $organization->members()->attach(
            collect([$head, ...$members])->mapWithKeys(fn (User $user): array => [$user->id => ['joined_at' => now()]])->all(),
        );
        $this->subscribeOrganizationTo($organization, 'institutional');
        $this->grantAccompaniment($organization);

        return $organization;
    }

    protected function plainUser(string $name): User
    {
        return User::factory()->withoutOrganization()->create(['name' => $name]);
    }

    /**
     * @param  array<int, string>  $teachers  user id => role (`owner`, `co_teacher`, `observer`)
     */
    protected function makeClass(Organization $organization, string $label, array $teachers = []): SchoolClass
    {
        return $this->inTenant($organization, function () use ($organization, $label, $teachers): SchoolClass {
            $year = AcademicYear::query()->where('label', '2026/2027')->first()
                ?? AcademicYear::factory()->recycle($organization)->create([
                    'label' => '2026/2027', 'starts_on' => '2026-09-14', 'ends_on' => '2027-06-30',
                ]);
            $subject = Subject::factory()->recycle($organization)->create();

            $class = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $year->getKey(),
                'subject_id' => $subject->getKey(),
                'label' => $label,
            ]);

            foreach ($teachers as $userId => $role) {
                $class->teachers()->attach($userId, ['role' => $role]);
            }

            return $class;
        });
    }

    /**
     * Um aluno inscrito na turma, com nome (ou sem identidade, se `$name` for null).
     */
    protected function enrolled(Organization $organization, SchoolClass $class, ?string $name, string $status = 'active', ?int $number = null): Student
    {
        return $this->inTenant($organization, function () use ($organization, $class, $name, $status, $number): Student {
            $student = Student::factory()->recycle($organization)->create();

            if ($name !== null) {
                StudentIdentity::create(['student_id' => $student->id, 'organization_id' => $organization->id, 'display_name' => $name]);
            }

            Enrollment::factory()->recycle($organization)->create([
                'class_id' => $class->id, 'student_id' => $student->id, 'status' => $status, 'class_number' => $number,
            ]);

            return $student;
        });
    }

    /**
     * Um aluno SEM inscrição (como o criado diretamente num acompanhamento). `$identity` acrescenta
     * campos à identificação (n.º de processo, data de nascimento, fotografia).
     *
     * @param  array<string, mixed>  $identity
     */
    protected function unenrolled(Organization $organization, ?string $name = null, array $identity = []): Student
    {
        return $this->inTenant($organization, function () use ($organization, $name, $identity): Student {
            $student = Student::factory()->recycle($organization)->create();

            if ($name !== null) {
                StudentIdentity::create(['student_id' => $student->id, 'organization_id' => $organization->id, 'display_name' => $name] + $identity);
            }

            return $student;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function accompany(Organization $organization, Student $student, User $professional, User $assigner, array $attributes = []): Accompaniment
    {
        return $this->inTenant($organization, fn (): Accompaniment => Accompaniment::factory()->recycle($organization)->create($attributes + [
            'student_id' => $student->id,
            'user_id' => $professional->id,
            'assigned_by' => $assigner->id,
            'responsibility' => AccompanimentResponsibility::DirectSupport,
            'starts_on' => '2026-09-14',
            'ends_on' => null,
        ]));
    }

    protected function actAs(User $user, Organization $organization): static
    {
        return $this->actingAs($user)->withSession(['organization_id' => $organization->id]);
    }

    /**
     * Uma medida de apoio (ou, com `adaptation`, uma adaptação à avaliação) do
     * aluno, registada na turma dele. O texto livre leva marcas reconhecíveis
     * para os testes de fuga.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function measureFor(Organization $organization, SchoolClass $class, Student $student, User $author, array $attributes = []): Intervention
    {
        return $this->inTenant($organization, function () use ($class, $student, $author, $attributes): Intervention {
            $enrollment = Enrollment::query()->where('class_id', $class->id)->where('student_id', $student->id)->firstOrFail();

            $base = [
                'class_id' => $class->id,
                'enrollment_id' => $enrollment->id,
                'target_type' => InterventionTargetType::Student,
                'domain_relation' => InterventionDomainRelation::None,
                'title' => 'TITULO-LIVRE-DA-MEDIDA',
                'description' => 'DESCRICAO-LIVRE-DA-MEDIDA',
                'objective' => 'OBJETIVO-LIVRE-DA-MEDIDA',
                'motive_label' => 'MOTIVO-LIVRE-DA-MEDIDA',
                'description_source' => InterventionDescriptionSource::Manual,
                'status' => InterventionStatus::InProgress,
                'started_on' => '2026-09-20',
                'created_by' => $author->id,
            ];

            $measure = isset($attributes['evaluation_adaptation_code'])
                ? []
                : [
                    'support_measure_level' => SupportMeasureLevel::Selective,
                    'support_measure_code' => SupportMeasureCode::TutorialSupport,
                ];

            $intervention = Intervention::create(array_merge($base, $measure, $attributes));
            $intervention->participants()->attach($enrollment->id);

            return $intervention;
        });
    }

    protected function adaptationFor(Organization $organization, SchoolClass $class, Student $student, User $author): Intervention
    {
        return $this->measureFor($organization, $class, $student, $author, [
            'evaluation_adaptation_code' => EvaluationAdaptationCode::ExtraTime,
        ]);
    }

    /**
     * As propriedades da página Inertia, em JSON SEM escapes de Unicode nem de
     * barras: é o que o navegador lê, e o que um teste de «isto não chegou lá»
     * tem de procurar — no HTML bruto os acentos e as barras vêm escapados e uma
     * ausência passaria sempre.
     */
    protected function propsJson(TestResponse $response): string
    {
        return (string) json_encode(
            AssertableInertia::fromTestResponse($response)->toArray()['props'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }
}
