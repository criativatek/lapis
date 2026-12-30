<?php

namespace Tests\Feature\Characterisation;

use App\Models\AcademicYear;
use App\Models\ClassCharacterisation;
use App\Models\Enrollment;
use App\Models\EnrollmentCharacterisation;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SupportMeasureCode;
use App\Models\User;
use App\Services\StudentEnrollmentService;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * SESSÃO DE SUPORTE TÉCNICO: quem dá suporte vê a caracterização pedagógica como a pessoa a
 * vê, mas não escreve por ela. A caracterização da turma, a do aluno (necessidades, barreiras
 * e restantes secções), as medidas registadas a partir dela e a importação recusam com 403
 * enquanto a sessão tiver `impersonator_id`, e nada fica gravado. Fora dessa sessão, o
 * professor continua a escrever como sempre. SÓ DADOS FICTÍCIOS.
 */
class CharacterisationWritesDuringSupportSessionTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private SchoolClass $class;

    private Enrollment $enrollment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->teacher = User::factory()->create();
        $organization = $this->teacher->personalOrganization();

        $context = app(CurrentOrganization::class)->runFor($organization, fn (): array => [
            'year' => AcademicYear::factory()->recycle($organization)
                ->create(['starts_on' => '2026-09-14', 'ends_on' => '2027-06-30'])->id,
            'subject' => Subject::factory()->recycle($organization)->create()->id,
        ]);

        $this->actingAs($this->teacher)->post('/classes', [
            'label' => '7.º A',
            'academic_year_id' => $context['year'],
            'subject_id' => $context['subject'],
        ]);

        $this->class = SchoolClass::withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('label', '7.º A')
            ->firstOrFail();

        $this->enrollment = app(CurrentOrganization::class)->runFor(
            $organization,
            fn (): Enrollment => app(StudentEnrollmentService::class)->enrollNew($this->class, ['name' => 'Aluna Fictícia Suporte']),
        );

        // Texto já escrito pelo professor: o que uma escrita em sessão de suporte apagaria.
        $this->actingAs($this->teacher)
            ->put("/classes/{$this->class->ulid}/characterisation", ['summary' => 'Resumo do professor.'])
            ->assertRedirect();
        $this->actingAs($this->teacher)
            ->put("/classes/{$this->class->ulid}/students/{$this->enrollment->ulid}/characterisation", [
                'needs' => 'Necessidades escritas pelo professor.',
                'barriers' => 'Barreiras escritas pelo professor.',
            ])
            ->assertRedirect();
    }

    /**
     * @return list<array{string, string, array<string, mixed>}> [método, endereço, dados]
     */
    private function writeRoutes(): array
    {
        $class = $this->class->ulid;
        $enrollment = $this->enrollment->ulid;

        return [
            ['put', "/classes/{$class}/characterisation", ['summary' => 'Escrito em sessão de suporte.']],
            ['put', "/classes/{$class}/students/{$enrollment}/characterisation", [
                'needs' => 'Escrito em sessão de suporte.',
                'barriers' => 'Escrito em sessão de suporte.',
                'strengths' => 'Escrito em sessão de suporte.',
            ]],
            ['post', "/classes/{$class}/students/{$enrollment}/characterisation/measures", [
                'support_measure_code' => SupportMeasureCode::TutorialSupport->value,
            ]],
            ['post', "/classes/{$class}/characterisation-imports/preview", [
                'pasted_text' => "Nome\tPotencialidades\nAluna Fictícia Suporte\tEscrito em sessão de suporte.",
            ]],
            ['post', "/classes/{$class}/characterisation-imports", [
                'source_kind' => 'paste',
                'decisions' => [[
                    'enrollment_ulid' => $enrollment,
                    'sections' => ['strengths' => 'Escrito em sessão de suporte.'],
                    'measure_codes' => [SupportMeasureCode::NonSignificantCurricularAdaptation->value],
                    'raw_tokens' => [SupportMeasureCode::NonSignificantCurricularAdaptation->value => 'ACNS'],
                ]],
            ]],
        ];
    }

    /**
     * O que estas escritas poderiam mudar, linha a linha.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function snapshot(): array
    {
        $tables = [
            'class_characterisations',
            'enrollment_characterisations',
            'characterisation_revisions',
            'characterisation_import_batches',
            'enrollment_characterisation_source_measures',
            'interventions',
        ];

        return collect($tables)->mapWithKeys(fn (string $table): array => [
            $table => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->values()->all(),
        ])->all();
    }

    #[Test]
    public function every_characterisation_write_is_refused_during_a_support_session_and_nothing_changes(): void
    {
        $before = $this->snapshot();

        foreach ($this->writeRoutes() as [$method, $url, $data]) {
            $this->actingAs($this->teacher)
                ->withSession(['impersonator_id' => $this->teacher->id + 1000])
                ->{$method}($url, $data)
                ->assertForbidden();
        }

        $this->assertSame($before, $this->snapshot());
    }

    #[Test]
    public function reading_the_characterisation_is_still_allowed_during_a_support_session(): void
    {
        $this->actingAs($this->teacher)
            ->withSession(['impersonator_id' => $this->teacher->id + 1000])
            ->get("/classes/{$this->class->ulid}/characterisation")
            ->assertOk();
    }

    #[Test]
    public function outside_a_support_session_the_teacher_still_writes(): void
    {
        $this->actingAs($this->teacher)
            ->put("/classes/{$this->class->ulid}/characterisation", ['summary' => 'Resumo revisto.'])
            ->assertRedirect();
        $this->assertSame('Resumo revisto.', ClassCharacterisation::withoutGlobalScope('organization')->firstOrFail()->summary);

        $this->actingAs($this->teacher)
            ->put("/classes/{$this->class->ulid}/students/{$this->enrollment->ulid}/characterisation", [
                'needs' => 'Necessidades revistas.',
                'barriers' => 'Barreiras revistas.',
            ])
            ->assertRedirect();
        $characterisation = EnrollmentCharacterisation::withoutGlobalScope('organization')->firstOrFail();
        $this->assertSame('Necessidades revistas.', $characterisation->needs);
        $this->assertSame('Barreiras revistas.', $characterisation->barriers);

        $this->actingAs($this->teacher)
            ->post("/classes/{$this->class->ulid}/students/{$this->enrollment->ulid}/characterisation/measures", [
                'support_measure_code' => SupportMeasureCode::TutorialSupport->value,
            ])
            ->assertRedirect();
        $this->assertDatabaseHas('interventions', [
            'enrollment_id' => $this->enrollment->getKey(),
            'support_measure_code' => SupportMeasureCode::TutorialSupport->value,
        ]);
    }
}
