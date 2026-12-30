<?php

namespace Tests\Feature\Interventions;

use App\Models\Intervention;
use App\Models\InterventionStatus;
use App\Models\InterventionType;
use App\Models\SchoolClass;
use App\Models\SupportMeasureLevel;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * SESSÃO DE SUPORTE TÉCNICO: quem dá suporte vê as medidas da turma como o professor as vê,
 * mas não as regista, edita, muda de estado, revê nem remove por ele — medidas seletivas e
 * adicionais incluídas. Cada escrita recusa com 403 enquanto a sessão tiver `impersonator_id`,
 * e nada fica gravado. Fora dessa sessão, o professor continua a escrever. SÓ DADOS FICTÍCIOS.
 */
class ClassMeasureWritesDuringSupportSessionTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private SchoolClass $class;

    /** @var list<int> */
    private array $enrollments;

    private Intervention $measure;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        [$this->class, $this->enrollments] = $this->inTenant(function (): array {
            $class = SchoolClass::where('label', '7.º A')->firstOrFail();

            return [$class, $class->enrollments()->orderBy('class_number')->pluck('id')->all()];
        });

        // Uma medida seletiva registada pelo professor: o que uma escrita em sessão de suporte mudaria.
        $this->postMeasure([
            'enrollment_ids' => [$this->enrollments[0]],
            'legal_framing' => 'manual',
            'support_measure_level' => 'selective',
            'support_measure_code' => 'anticipation_learning_reinforcement',
        ])->assertRedirect();

        $this->measure = $this->inTenant(fn (): Intervention => Intervention::latest('id')->firstOrFail());
    }

    private function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'target_type' => 'student',
            'enrollment_ids' => [],
            'intervention_type' => InterventionType::WritingOrganizationSupport->value,
            'domain_relation' => 'none',
            'description' => null,
            'started_on' => '2026-10-01',
            'available_for_reports' => true,
            'legal_framing' => null,
            'confirm_suggested_framing' => false,
            'support_measure_level' => null,
            'support_measure_code' => null,
            'evaluation_adaptation_code' => null,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return TestResponse<Response>
     */
    private function postMeasure(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->teacher)->post("/classes/{$this->class->ulid}/interventions", $this->payload($overrides));
    }

    /**
     * @return list<array{string, string, array<string, mixed>}> [método, endereço, dados]
     */
    private function writeRoutes(): array
    {
        $measure = $this->measure->ulid;

        return [
            ['post', "/classes/{$this->class->ulid}/interventions", $this->payload([
                'enrollment_ids' => [$this->enrollments[1]],
                'legal_framing' => 'manual',
                'support_measure_level' => 'additional',
                'support_measure_code' => 'significant_curricular_adaptation',
            ])],
            ['post', "/classes/{$this->class->ulid}/interventions/bulk-status", ['from' => 'new', 'to' => 'cancelled', 'ids' => [$this->measure->id]]],
            ['put', "/interventions/{$measure}", $this->payload([
                'enrollment_ids' => [$this->enrollments[0]],
                'description' => 'Alterada em sessão de suporte.',
            ])],
            ['patch', "/interventions/{$measure}", ['status' => 'concluded']],
            ['post', "/interventions/{$measure}/reviews", [
                'reviewed_on' => '2026-11-15',
                'effectiveness' => 'partially_effective',
                'notes' => 'Revista em sessão de suporte.',
            ]],
            ['delete', "/interventions/{$measure}", []],
            ['delete', "/interventions/{$measure}/batch", []],
        ];
    }

    /**
     * O que estas escritas poderiam mudar, linha a linha.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function snapshot(): array
    {
        $tables = ['interventions', 'intervention_enrollment', 'intervention_reviews', 'intervention_support_measures'];

        return collect($tables)->mapWithKeys(fn (string $table): array => [
            $table => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->values()->all(),
        ])->all();
    }

    #[Test]
    public function every_class_measure_write_is_refused_during_a_support_session_and_nothing_changes(): void
    {
        $before = $this->snapshot();

        foreach ($this->writeRoutes() as [$method, $url, $data]) {
            $this->actingAs($this->teacher)
                ->withSession(['impersonator_id' => $this->teacher->id + 1000])
                ->{$method}($url, $data)
                ->assertForbidden();
        }

        $this->assertSame($before, $this->snapshot());
        $this->assertNotSoftDeleted('interventions', ['id' => $this->measure->id]);
    }

    #[Test]
    public function reading_the_class_measures_is_still_allowed_during_a_support_session(): void
    {
        $this->withoutVite();

        $this->actingAs($this->teacher)
            ->withSession(['impersonator_id' => $this->teacher->id + 1000])
            ->get("/classes/{$this->class->ulid}/interventions")
            ->assertOk();
    }

    #[Test]
    public function outside_a_support_session_the_teacher_still_writes(): void
    {
        $this->postMeasure([
            'enrollment_ids' => [$this->enrollments[1]],
            'legal_framing' => 'manual',
            'support_measure_level' => 'additional',
            'support_measure_code' => 'significant_curricular_adaptation',
        ])->assertRedirect();
        $this->assertSame(1, $this->inTenant(fn (): int => Intervention::bySupportMeasureLevel(SupportMeasureLevel::Additional)->count()));

        $this->actingAs($this->teacher)->patch("/interventions/{$this->measure->ulid}", ['status' => 'concluded'])->assertRedirect();
        $this->assertSame(InterventionStatus::Concluded, $this->inTenant(fn () => $this->measure->refresh()->status));

        $this->actingAs($this->teacher)->delete("/interventions/{$this->measure->ulid}")->assertRedirect();
        $this->assertSoftDeleted('interventions', ['id' => $this->measure->id]);
    }
}
