<?php

namespace Tests\Feature\HigherEducation\Concerns;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Actions\HigherEducation\AcceptHigherEducationConditions;
use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\HigherEducationComponent;
use App\Models\HigherEducationRegime;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\HigherEducation\Conditions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;

/**
 * Uma unidade curricular do Ensino Superior montada pelo MESMO percurso HTTP que a docente
 * usa (ano → unidade → modelo de regime → estudantes), com dados fictícios. As classificações
 * e as melhorias entram pelo `PUT …/classificacoes` e os resultados leem-se nas props Inertia da
 * página da unidade — o que a docente vê.
 */
trait BuildsHigherEducationUnits
{
    use BuildsAccompanimentFixtures;

    protected User $heTeacher;

    protected Organization $heOrganization;

    protected SchoolClass $heClass;

    /** @var list<HigherEducationComponent> */
    protected array $heComponents = [];

    /** @var list<Enrollment> */
    protected array $heEnrollments = [];

    /**
     * Cria a unidade com o regime-modelo (duas provas 50/50, mínimo 8 em 20, limiar 9,50,
     * melhoria até 1,50, exame mínimo 9,50 em 20). Com `$maxScores`, regrava o regime
     * mantendo tudo exceto a cotação de cada prova.
     *
     * @param  list<string>|null  $maxScores
     */
    protected function higherUnit(int $students = 1, ?array $maxScores = null): void
    {
        $this->withoutVite();
        [$this->heTeacher, $this->heOrganization] = $this->personalAccount('Docente Fictícia Superior');
        $this->grantHigherEducation();

        $this->heAct()->post('/superior/anos', ['label' => '2026/2027 Fictício', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'institution_name' => 'Instituição Fictícia'])->assertSessionHasNoErrors();
        $year = $this->inTenant($this->heOrganization, fn () => AcademicYear::query()->where('education_level', EducationLevel::Higher)->sole());
        $this->heAct()->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Unidade Fictícia', 'code' => 'UF01', 'label' => 'Turma Fictícia'])->assertSessionHasNoErrors();
        $this->heClass = $this->inTenant($this->heOrganization, fn () => SchoolClass::query()->where('academic_year_id', $year->id)->sole());
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/regime/modelo", ['template' => 'two_exams_minimums_improvement'])->assertSessionHasNoErrors();

        if ($maxScores !== null) {
            $this->saveRegime(['components' => array_map(fn (string $max, int $index): array => [
                'ulid' => $this->componentsFromDatabase()[$index]->ulid,
                'label' => 'PE'.($index + 1), 'weight' => '50.00', 'minimum_value' => '8.00', 'minimum_base' => '20.00',
                'max_score' => $max, 'allows_portfolio' => true,
            ], $maxScores, array_keys($maxScores))])->assertSessionHasNoErrors();
        }

        for ($index = 1; $index <= $students; $index++) {
            $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/estudantes", ['name' => "Estudante Fictício {$index}", 'number' => "F0{$index}"])->assertSessionHasNoErrors();
        }

        $this->heComponents = $this->componentsFromDatabase();
        $this->heEnrollments = $this->inTenant($this->heOrganization, fn () => $this->heClass->enrollments()->orderBy('id')->get()->all());
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function saveRegime(array $overrides): TestResponse
    {
        return $this->heAct()->put("/superior/unidades/{$this->heClass->ulid}/regime", [
            'revision' => $this->heRegimeRevision(),
            'global_minimum' => '9.50', 'improvement_max' => '1.50', 'exam_minimum' => '9.50', 'exam_max_score' => '20.00',
            'portfolio_cap' => '5.00', 'criteria' => [], ...$overrides,
        ]);
    }

    /**
     * Lança as duas provas do estudante `$student` e, se indicado, a melhoria.
     *
     * @param  array{value: string|null, justification: string|null}|null  $improvement
     */
    protected function grade(?string $first, ?string $second, ?array $improvement = null, int $student = 0, string $secondStatus = 'recorded'): TestResponse
    {
        $enrollment = $this->heEnrollments[$student]->ulid;
        $payload = [
            'scores' => [
                ['enrollment' => $enrollment, 'component' => $this->heComponents[0]->ulid, 'score' => $first, 'status' => 'recorded', 'portfolio_points' => null, 'revision' => $this->heRevision($student, 'component_id', $this->heComponents[0]->id)],
                ['enrollment' => $enrollment, 'component' => $this->heComponents[1]->ulid, 'score' => $second, 'status' => $secondStatus, 'portfolio_points' => null, 'revision' => $this->heRevision($student, 'component_id', $this->heComponents[1]->id)],
            ],
            'improvements' => $improvement === null ? [] : [['enrollment' => $enrollment, 'revision' => $this->heRevision($student, 'subject', 'improvement'), ...$improvement]],
        ];

        return $this->heAct()->put("/superior/unidades/{$this->heClass->ulid}/classificacoes", $payload);
    }

    protected function examAttempt(?string $score, int $student = 0): TestResponse
    {
        return $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames", [
            'enrollment' => $this->heEnrollments[$student]->ulid, 'season' => 'normal', 'taken_on' => '2027-01-20', 'score' => $score, 'status' => 'recorded',
        ]);
    }

    /**
     * As props da página da unidade, tal como chegam ao navegador.
     *
     * @return array<string, mixed>
     */
    protected function unitProps(): array
    {
        $response = $this->heAct()->get("/superior/unidades/{$this->heClass->ulid}")->assertOk();

        return json_decode((string) json_encode(AssertableInertia::fromTestResponse($response)->toArray()['props']), true);
    }

    /**
     * @return array<string, mixed>
     */
    protected function resultFor(int $student = 0): array
    {
        $props = $this->unitProps();

        foreach ($props['results'] as $result) {
            if ($result['enrollment'] === $this->heEnrollments[$student]->ulid) {
                return $result;
            }
        }

        $this->fail('Sem resultado para o estudante.');
    }

    /**
     * A revisão atual (E1): o pedido é feito sobre o que a docente vê agora, como faz a página.
     */
    protected function heRevision(int $student, string $column, int|string $value): ?int
    {
        $revision = DB::table('higher_education_score_events')
            ->where('enrollment_id', $this->heEnrollments[$student]->id)
            ->where($column, $value)
            ->max('id');

        return $revision === null ? null : (int) $revision;
    }

    protected function heRegimeRevision(): ?int
    {
        $revision = DB::table('higher_education_regimes')->where('class_id', $this->heClass->id)->value('revision');

        return $revision === null ? null : (int) $revision;
    }

    protected function heAct(): static
    {
        return $this->actAs($this->heTeacher, $this->heOrganization);
    }

    /**
     * @return list<HigherEducationComponent>
     */
    private function componentsFromDatabase(): array
    {
        return $this->inTenant($this->heOrganization, fn () => HigherEducationRegime::query()->where('class_id', $this->heClass->id)->sole()->components()->get()->all());
    }

    private function grantHigherEducation(): void
    {
        $this->heTeacher->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($this->heOrganization, $this->heTeacher, ['higher_education'], 90, 'Piloto fictício');
        $this->heTeacher->forceFill(['is_platform_admin' => false])->save();
        app(Entitlements::class)->flush();
        // A docente já aceitou as condições em vigor; sem isso a área é só de consulta.
        app(AcceptHigherEducationConditions::class)->handle($this->heOrganization, $this->heTeacher, Conditions::SYNTHETIC);
    }
}
