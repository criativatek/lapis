<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\GoalStatus;
use App\Models\Organization;
use App\Models\ReportLibraryEntry;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\StudentGoalObservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsGoalFixtures;
use Tests\TestCase;

/**
 * Escrever objetivos individuais (E13, EE10, EE11): só a descrição é obrigatória; cada
 * tipo de indicador aceita só os valores que fazem sentido (422 em português, com o nome
 * do campo); o estado e as revisões nunca mudam sozinhos; observação em dois toques;
 * responsáveis só entre quem acompanha; sugestões da biblioteca no âmbito certo; auditoria
 * sem texto.
 */
class StudentGoalWritingTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsGoalFixtures;
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    private Student $student;

    private Accompaniment $accompaniment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        [$this->teacher, $this->organization] = $this->personalAccount('Professora de Apoio');
        $this->student = $this->unenrolled($this->organization, 'A. B.');
        $this->accompaniment = $this->accompany($this->organization, $this->student, $this->teacher, $this->teacher);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function store(array $data): TestResponse
    {
        return $this->actAs($this->teacher, $this->organization)->post("/acompanhamento/alunos/{$this->student->ulid}/objetivos", $data);
    }

    private function onlyGoal(): StudentGoal
    {
        return $this->inTenant($this->organization, fn (): StudentGoal => StudentGoal::query()->with('responsibles')->sole());
    }

    // --- Só a descrição -----------------------------------------------------------

    #[Test]
    public function a_goal_is_created_with_only_a_description(): void
    {
        $this->store(['description' => 'Ler instruções curtas de forma autónoma.'])->assertRedirect();

        $goal = $this->onlyGoal();

        $this->assertSame('Ler instruções curtas de forma autónoma.', $goal->description);
        $this->assertSame(GoalStatus::InProgress, $goal->status);
        $this->assertSame('narrative', $goal->indicator_type->value);
        $this->assertSame('2026-10-15', $goal->starts_on->toDateString());
        $this->assertSame((int) $this->accompaniment->id, (int) $goal->accompaniment_id);
        $this->assertSame((int) $this->teacher->id, (int) $goal->created_by);
        $this->assertFalse($goal->share_with_class_teachers);
        // The accompanying professional is the responsible by default.
        $this->assertSame([(int) $this->teacher->id], $goal->responsibles->pluck('id')->map(fn ($id): int => (int) $id)->all());
    }

    #[Test]
    public function without_a_description_the_goal_is_refused_in_portuguese(): void
    {
        $this->store(['description' => '   ', 'area' => 'reading'])->assertSessionHasErrors(['description' => 'O campo descrição é obrigatório.']);
        $this->store([])->assertSessionHasErrors(['description' => 'O campo descrição é obrigatório.']);

        $this->assertSame(0, $this->inTenant($this->organization, fn (): int => StudentGoal::query()->count()));
    }

    #[Test]
    public function the_area_is_a_closed_list_and_the_deadline_cannot_precede_the_start(): void
    {
        $this->store(['description' => 'x', 'area' => 'diagnostico'])->assertSessionHasErrors('area');
        $this->store(['description' => 'x', 'starts_on' => '2026-10-10', 'due_on' => '2026-10-01'])
            ->assertSessionHasErrors(['due_on' => 'O prazo não pode ser anterior ao início do objetivo.']);
    }

    // --- Indicadores ---------------------------------------------------------------

    #[Test]
    public function the_unit_and_the_target_belong_only_to_the_indicators_that_use_them(): void
    {
        $this->store(['description' => 'x', 'indicator_type' => 'narrative', 'indicator_unit' => 'vezes'])
            ->assertSessionHasErrors(['indicator_unit' => 'A unidade só se indica num indicador de frequência.']);
        $this->store(['description' => 'x', 'indicator_type' => 'qualitative_scale', 'indicator_target' => 3])
            ->assertSessionHasErrors(['indicator_target' => 'O valor-alvo só se indica num indicador numérico (frequência, percentagem ou duração).']);
        $this->store(['description' => 'x', 'indicator_type' => 'percentage', 'indicator_target' => 120])
            ->assertSessionHasErrors(['indicator_target' => 'A percentagem tem de estar entre 0 e 100.']);
        $this->store(['description' => 'x', 'indicator_type' => 'frequency', 'indicator_target' => 2.5])
            ->assertSessionHasErrors(['indicator_target' => 'A frequência regista-se em números inteiros.']);
        $this->store(['description' => 'x', 'indicator_type' => 'duration', 'indicator_target' => 'muito'])
            ->assertSessionHasErrors(['indicator_target' => 'O campo valor-alvo tem de ser um número.']);
        $this->store(['description' => 'x', 'indicator_type' => 'pontuacao'])->assertSessionHasErrors('indicator_type');

        $this->store(['description' => 'Pedir ajuda pelas palavras.', 'indicator_type' => 'frequency', 'indicator_unit' => 'vezes por sessão', 'indicator_target' => 3])
            ->assertSessionHasNoErrors();

        $goal = $this->onlyGoal();
        $this->assertSame('frequency', $goal->indicator_type->value);
        $this->assertSame('vezes por sessão', $goal->indicator_unit);
        $this->assertSame('3.00', $goal->indicator_target);
    }

    /**
     * @return array<string, array{string, array<string, mixed>, string, string}>
     */
    public static function meaninglessValues(): array
    {
        return [
            'a number on a narrative goal' => ['narrative', ['value' => 3], 'value', 'Este objetivo não tem um indicador numérico: o valor não se regista. Use os níveis ou uma nota.'],
            'a number on a scale goal' => ['qualitative_scale', ['value' => 3], 'value', 'Este objetivo não tem um indicador numérico: o valor não se regista. Use os níveis ou uma nota.'],
            'a scale level on a numeric goal' => ['frequency', ['scale_level' => 'emerging'], 'scale_level', 'O nível da escala só se regista num objetivo com indicador de escala qualitativa.'],
            'a scale level on an autonomy goal' => ['autonomy_level', ['scale_level' => 'emerging'], 'scale_level', 'O nível da escala só se regista num objetivo com indicador de escala qualitativa.'],
            'a percentage above 100' => ['percentage', ['value' => 101], 'value', 'A percentagem tem de estar entre 0 e 100.'],
            'a negative percentage' => ['percentage', ['value' => -1], 'value', 'A percentagem tem de estar entre 0 e 100.'],
            'a fractional frequency' => ['frequency', ['value' => 1.5], 'value', 'A frequência regista-se em números inteiros.'],
            'a fractional duration' => ['duration', ['value' => 12.5], 'value', 'A duração regista-se em minutos inteiros.'],
            'a duration above a day' => ['duration', ['value' => 1441], 'value', 'A duração tem de estar entre 0 e 1440 minutos.'],
            'an unknown autonomy level' => ['narrative', ['autonomy_level' => 'sozinho'], 'autonomy_level', 'O valor selecionado em autonomia é inválido.'],
            'an unknown performance' => ['narrative', ['performance' => 'excelente'], 'performance', 'O valor selecionado em desempenho é inválido.'],
            'nothing at all' => ['narrative', ['note' => '  '], 'note', 'Registe pelo menos um valor, um nível ou uma nota.'],
            'a future date' => ['narrative', ['autonomy_level' => 'independent', 'observed_on' => '2026-10-16'], 'observed_on', 'Uma observação não pode ter uma data futura.'],
        ];
    }

    #[Test]
    #[DataProvider('meaninglessValues')]
    public function each_indicator_accepts_only_the_values_that_mean_something(string $type, array $payload, string $field, string $message): void
    {
        $goal = $this->goalOn($this->organization, $this->accompaniment, attributes: ['indicator_type' => $type]);

        $this->actAs($this->teacher, $this->organization)
            ->post("/acompanhamento/objetivos/{$goal->ulid}/observacoes", $payload)
            ->assertSessionHasErrors([$field => $message]);

        $this->assertSame(0, $this->inTenant($this->organization, fn (): int => StudentGoalObservation::query()->count()));
    }

    /**
     * @return array<string, array{string, array<string, mixed>, string, string|null}>
     */
    public static function meaningfulValues(): array
    {
        return [
            'narrative: a note' => ['narrative', ['note' => 'Leu o enunciado sozinho.'], 'note', null],
            'scale: a level' => ['qualitative_scale', ['scale_level' => 'developing'], 'scale_level', 'developing'],
            'frequency: a count' => ['frequency', ['value' => 4], 'value', '4.00'],
            'percentage: a share' => ['percentage', ['value' => 62.5], 'value', '62.50'],
            'duration: minutes' => ['duration', ['value' => 15], 'value', '15.00'],
            'autonomy: the level is the indicator' => ['autonomy_level', ['autonomy_level' => 'frequent_support'], 'autonomy_level', 'frequent_support'],
            'any type: performance alone' => ['frequency', ['performance' => 'as_expected'], 'performance', 'as_expected'],
        ];
    }

    #[Test]
    #[DataProvider('meaningfulValues')]
    public function a_meaningful_observation_is_recorded_in_one_request(string $type, array $payload, string $field, ?string $stored): void
    {
        $goal = $this->goalOn($this->organization, $this->accompaniment, attributes: ['indicator_type' => $type]);

        $this->actAs($this->teacher, $this->organization)
            ->post("/acompanhamento/objetivos/{$goal->ulid}/observacoes", $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $observation = $this->inTenant($this->organization, fn (): StudentGoalObservation => StudentGoalObservation::query()->sole());
        $this->assertSame('2026-10-15', $observation->observed_on->toDateString());
        $raw = $observation->getAttribute($field);
        $this->assertSame($stored ?? 'Leu o enunciado sozinho.', $raw instanceof \BackedEnum ? $raw->value : $raw);
    }

    #[Test]
    public function autonomy_performance_and_value_are_kept_apart_in_one_observation(): void
    {
        $goal = $this->goalOn($this->organization, $this->accompaniment, attributes: ['indicator_type' => 'percentage']);

        $this->actAs($this->teacher, $this->organization)->post("/acompanhamento/objetivos/{$goal->ulid}/observacoes", [
            'value' => 80, 'autonomy_level' => 'full_support', 'performance' => 'above_expected',
        ])->assertSessionHasNoErrors();

        $observation = $this->inTenant($this->organization, fn (): StudentGoalObservation => StudentGoalObservation::query()->sole());
        $this->assertSame('80.00', $observation->value);
        $this->assertSame('full_support', $observation->autonomy_level?->value);
        $this->assertSame('above_expected', $observation->performance?->value);

        // No score, no average: the page shows the three readings, separately.
        $props = AssertableInertia::fromTestResponse($this->actAs($this->teacher, $this->organization)->get("/acompanhamento/objetivos/{$goal->ulid}"))->toArray()['props'];
        $row = $props['goal']['observations'][0];
        $this->assertSame('80 %', $row['value_label']);
        $this->assertSame('Apoio total', $row['autonomy_label']);
        $this->assertSame('Acima do esperado', $row['performance_label']);
        $this->assertArrayNotHasKey('score', $props['goal']);
        $this->assertArrayNotHasKey('average', $props['goal']);
    }

    #[Test]
    public function the_indicator_type_does_not_change_once_values_were_recorded(): void
    {
        $goal = $this->goalOn($this->organization, $this->accompaniment, attributes: ['indicator_type' => 'frequency']);
        $this->observationOn($this->organization, $goal, $this->teacher, ['value' => 3]);

        $this->actAs($this->teacher, $this->organization)
            ->put("/acompanhamento/objetivos/{$goal->ulid}", ['description' => 'x', 'indicator_type' => 'percentage'])
            ->assertSessionHasErrors(['indicator_type' => 'O tipo de indicador não muda depois de haver valores registados. Para medir de outra forma, crie um objetivo novo.']);

        // Without recorded values it may change.
        $other = $this->goalOn($this->organization, $this->accompaniment, attributes: ['indicator_type' => 'frequency']);
        $this->observationOn($this->organization, $other, $this->teacher, ['value' => null, 'autonomy_level' => 'independent']);
        $this->actAs($this->teacher, $this->organization)
            ->put("/acompanhamento/objetivos/{$other->ulid}", ['description' => 'x', 'indicator_type' => 'percentage'])
            ->assertSessionHasNoErrors();
    }

    // --- Nada é automático -----------------------------------------------------------

    #[Test]
    public function observations_deadlines_and_reviews_never_change_the_state(): void
    {
        $goal = $this->goalOn($this->organization, $this->accompaniment, attributes: ['indicator_type' => 'percentage', 'indicator_target' => 80, 'due_on' => '2026-10-01']);

        // A value above the target and a passed deadline: still «em curso».
        $this->actAs($this->teacher, $this->organization)->post("/acompanhamento/objetivos/{$goal->ulid}/observacoes", ['value' => 100])->assertSessionHasNoErrors();

        foreach (['conclude', 'suspend', 'reformulate', 'keep'] as $decision) {
            $this->actAs($this->teacher, $this->organization)
                ->post("/acompanhamento/objetivos/{$goal->ulid}/revisoes", ['decision' => $decision, 'grounds' => 'Fundamento fictício.'])
                ->assertSessionHasNoErrors();
        }

        $fresh = $this->inTenant($this->organization, fn (): StudentGoal => $goal->fresh());
        $this->assertSame(GoalStatus::InProgress, $fresh->status);
        $this->assertNull($fresh->status_changed_on);
        $this->assertSame(4, $this->inTenant($this->organization, fn (): int => $fresh->reviews()->count()));
    }

    #[Test]
    public function the_state_changes_only_by_its_own_request_with_its_date(): void
    {
        $goal = $this->goalOn($this->organization, $this->accompaniment);

        $this->actAs($this->teacher, $this->organization)
            ->put("/acompanhamento/objetivos/{$goal->ulid}/estado", ['status' => 'partially_achieved', 'status_changed_on' => '2026-10-12'])
            ->assertSessionHasNoErrors();

        $fresh = $this->inTenant($this->organization, fn (): StudentGoal => $goal->fresh());
        $this->assertSame(GoalStatus::PartiallyAchieved, $fresh->status);
        $this->assertSame('2026-10-12', $fresh->status_changed_on?->toDateString());
        $this->assertSame((int) $this->teacher->id, (int) $fresh->status_changed_by);

        $this->actAs($this->teacher, $this->organization)
            ->put("/acompanhamento/objetivos/{$goal->ulid}/estado", ['status' => 'achieved', 'status_changed_on' => '2026-10-20'])
            ->assertSessionHasErrors('status_changed_on');
        $this->actAs($this->teacher, $this->organization)
            ->put("/acompanhamento/objetivos/{$goal->ulid}/estado", ['status' => 'finished'])
            ->assertSessionHasErrors('status');
    }

    #[Test]
    public function a_review_needs_a_decision_from_the_closed_list(): void
    {
        $goal = $this->goalOn($this->organization, $this->accompaniment);

        $this->actAs($this->teacher, $this->organization)->post("/acompanhamento/objetivos/{$goal->ulid}/revisoes", [])
            ->assertSessionHasErrors(['decision' => 'O campo decisão é obrigatório.']);
        $this->actAs($this->teacher, $this->organization)->post("/acompanhamento/objetivos/{$goal->ulid}/revisoes", ['decision' => 'renovar'])
            ->assertSessionHasErrors('decision');
    }

    // --- Responsáveis ----------------------------------------------------------------

    #[Test]
    public function responsibles_are_only_professionals_who_accompany_the_student_today(): void
    {
        $head = $this->plainUser('Responsável');
        $colleague = $this->plainUser('Colega Que Acompanha');
        $stranger = $this->plainUser('Colega Que Não Acompanha');
        $school = $this->institution($head, [$colleague, $stranger]);
        $student = $this->unenrolled($school, 'C. D.');
        $this->accompany($school, $student, $colleague, $head);
        $this->accompany($school, $student, $head, $head);

        $this->actAs($head, $school)->post("/acompanhamento/alunos/{$student->ulid}/objetivos", ['description' => 'x', 'responsibles' => [$stranger->id]])
            ->assertSessionHasErrors(['responsibles' => 'Só pode indicar profissionais que acompanham hoje este aluno.']);

        $this->actAs($head, $school)->post("/acompanhamento/alunos/{$student->ulid}/objetivos", ['description' => 'x', 'responsibles' => [$colleague->id, $head->id]])
            ->assertSessionHasNoErrors();

        $goal = $this->inTenant($school, fn (): StudentGoal => StudentGoal::query()->with('responsibles')->sole());
        $this->assertEqualsCanonicalizing([(int) $colleague->id, (int) $head->id], $goal->responsibles->pluck('id')->map(fn ($id): int => (int) $id)->all());
    }

    // --- Observações --------------------------------------------------------------------

    #[Test]
    public function only_the_author_removes_an_observation_and_the_audit_keeps_no_text(): void
    {
        $goal = $this->goalOn($this->organization, $this->accompaniment);
        $this->actAs($this->teacher, $this->organization)->post("/acompanhamento/objetivos/{$goal->ulid}/observacoes", ['autonomy_level' => 'independent', 'note' => 'NOTA-SECRETA-AUDITORIA'])->assertSessionHasNoErrors();
        $observation = $this->inTenant($this->organization, fn (): StudentGoalObservation => StudentGoalObservation::query()->sole());

        $this->actAs($this->teacher, $this->organization)->delete("/acompanhamento/objetivos/{$goal->ulid}/observacoes/{$observation->ulid}")->assertRedirect();
        $this->assertSame(0, $this->inTenant($this->organization, fn (): int => StudentGoalObservation::query()->count()));

        $events = $this->inTenant($this->organization, fn () => AuditEvent::query()->where('event', 'like', 'student_goal.%')->get());
        $this->assertEqualsCanonicalizing(['student_goal.observation_added', 'student_goal.observation_removed'], $events->pluck('event')->all());

        foreach ($events as $event) {
            $this->assertStringNotContainsString('NOTA-SECRETA-AUDITORIA', (string) json_encode($event->toArray(), JSON_UNESCAPED_UNICODE));
        }
    }

    #[Test]
    public function the_audit_records_creation_edits_state_and_reviews_without_any_text(): void
    {
        $this->store(['description' => 'TEXTO-SECRETO-AUDITORIA', 'strategies' => 'ESTRATEGIA-SECRETA-AUDITORIA'])->assertSessionHasNoErrors();
        $goal = $this->onlyGoal();

        $this->actAs($this->teacher, $this->organization)->put("/acompanhamento/objetivos/{$goal->ulid}", ['description' => 'OUTRO-TEXTO-SECRETO', 'share_with_class_teachers' => true])->assertSessionHasNoErrors();
        $this->actAs($this->teacher, $this->organization)->put("/acompanhamento/objetivos/{$goal->ulid}/estado", ['status' => 'achieved'])->assertSessionHasNoErrors();
        $this->actAs($this->teacher, $this->organization)->post("/acompanhamento/objetivos/{$goal->ulid}/revisoes", ['decision' => 'conclude', 'grounds' => 'FUNDAMENTO-SECRETO'])->assertSessionHasNoErrors();

        $events = $this->inTenant($this->organization, fn () => AuditEvent::query()->where('event', 'like', 'student_goal.%')->get());
        $this->assertEqualsCanonicalizing(['student_goal.created', 'student_goal.updated', 'student_goal.status_changed', 'student_goal.reviewed'], $events->pluck('event')->all());
        $this->assertEquals(['from' => 'in_progress', 'to' => 'achieved'], $events->firstWhere('event', 'student_goal.status_changed')?->properties);
        $this->assertSame('conclude', $events->firstWhere('event', 'student_goal.reviewed')?->properties['decision'] ?? null);

        $all = (string) json_encode($events->toArray(), JSON_UNESCAPED_UNICODE);
        foreach (['TEXTO-SECRETO-AUDITORIA', 'ESTRATEGIA-SECRETA-AUDITORIA', 'OUTRO-TEXTO-SECRETO', 'FUNDAMENTO-SECRETO', 'A. B.'] as $marker) {
            $this->assertStringNotContainsString($marker, $all, $marker);
        }
    }

    // --- Biblioteca -----------------------------------------------------------------------

    #[Test]
    public function the_suggestions_come_from_the_library_of_this_organization_and_the_system_only(): void
    {
        [$otherTeacher, $otherOrganization] = $this->personalAccount('Outra Professora');

        ReportLibraryEntry::query()->withoutGlobalScopes()->create(['organization_id' => null, 'kind' => ReportLibraryEntry::KIND_OBJECTIVE, 'code' => 'sys-obj', 'label' => 'OBJETIVO-DO-SISTEMA', 'tags' => ['reading']]);
        ReportLibraryEntry::query()->withoutGlobalScopes()->create(['organization_id' => $this->organization->id, 'kind' => ReportLibraryEntry::KIND_OBJECTIVE, 'code' => 'own-obj', 'label' => 'OBJETIVO-PROPRIO']);
        ReportLibraryEntry::query()->withoutGlobalScopes()->create(['organization_id' => $otherOrganization->id, 'kind' => ReportLibraryEntry::KIND_OBJECTIVE, 'code' => 'other-obj', 'label' => 'OBJETIVO-DE-OUTRA-ORGANIZACAO']);
        ReportLibraryEntry::query()->withoutGlobalScopes()->create(['organization_id' => null, 'kind' => ReportLibraryEntry::KIND_STRATEGY, 'code' => 'sys-str', 'label' => 'Uma estratégia', 'objective' => 'OBJETIVO-DE-UMA-ESTRATEGIA', 'related_code' => 'writing_planning']);
        ReportLibraryEntry::query()->withoutGlobalScopes()->create(['organization_id' => null, 'kind' => ReportLibraryEntry::KIND_OBJECTIVE, 'code' => 'sys-off', 'label' => 'OBJETIVO-INATIVO', 'active' => false]);

        $texts = fn (string $query = ''): array => array_column(
            AssertableInertia::fromTestResponse($this->actAs($this->teacher, $this->organization)->get("/acompanhamento/alunos/{$this->student->ulid}/objetivos/novo{$query}"))->toArray()['props']['suggestions'],
            'text',
        );

        $all = $texts();
        $this->assertContains('OBJETIVO-DO-SISTEMA', $all);
        $this->assertContains('OBJETIVO-PROPRIO', $all);
        $this->assertContains('OBJETIVO-DE-UMA-ESTRATEGIA', $all);
        $this->assertNotContains('OBJETIVO-DE-OUTRA-ORGANIZACAO', $all);
        $this->assertNotContains('OBJETIVO-INATIVO', $all);
        // The organization's own entries come first.
        $this->assertSame('OBJETIVO-PROPRIO', $all[0]);

        // By area: the tagged objective and the untagged own one; the writing strategy is out.
        $reading = $texts('?area=reading');
        $this->assertContains('OBJETIVO-DO-SISTEMA', $reading);
        $this->assertContains('OBJETIVO-PROPRIO', $reading);
        $this->assertNotContains('OBJETIVO-DE-UMA-ESTRATEGIA', $reading);
        $this->assertContains('OBJETIVO-DE-UMA-ESTRATEGIA', $texts('?area=writing'));

        // By text, ignoring case and accents.
        $this->assertSame(['OBJETIVO-DE-UMA-ESTRATEGIA'], $texts('?q=estrategia'));

        // Another organization never sees this one's entries either.
        $otherStudent = $this->unenrolled($otherOrganization);
        $this->accompany($otherOrganization, $otherStudent, $otherTeacher, $otherTeacher);
        $theirs = array_column(AssertableInertia::fromTestResponse($this->actAs($otherTeacher, $otherOrganization)->get("/acompanhamento/alunos/{$otherStudent->ulid}/objetivos/novo"))->toArray()['props']['suggestions'], 'text');
        $this->assertNotContains('OBJETIVO-PROPRIO', $theirs);
        $this->assertContains('OBJETIVO-DE-OUTRA-ORGANIZACAO', $theirs);
    }

    #[Test]
    public function choosing_a_suggestion_copies_the_text_and_never_links_it(): void
    {
        $entry = ReportLibraryEntry::query()->withoutGlobalScopes()->create(['organization_id' => $this->organization->id, 'kind' => ReportLibraryEntry::KIND_OBJECTIVE, 'code' => 'own-obj', 'label' => 'Texto da biblioteca']);

        $this->store(['description' => 'Texto da biblioteca'])->assertSessionHasNoErrors();
        $entry->forceFill(['label' => 'Texto reescrito mais tarde'])->save();

        $this->assertSame('Texto da biblioteca', $this->onlyGoal()->description);
    }

    #[Test]
    public function the_goal_and_its_lists_cost_a_constant_number_of_queries(): void
    {
        $count = function (string $uri): int {
            $queries = 0;
            DB::listen(function () use (&$queries): void {
                $queries++;
            });
            $this->actAs($this->teacher, $this->organization)->get($uri)->assertOk();
            DB::flushQueryLog();

            return $queries;
        };

        $populate = function (int $howMany): void {
            for ($index = 0; $index < $howMany; $index++) {
                $student = $this->unenrolled($this->organization, "Aluno {$index}");
                $accompaniment = $this->accompany($this->organization, $student, $this->teacher, $this->teacher);
                $goal = $this->goalOn($this->organization, $accompaniment, attributes: ['due_on' => '2026-10-20']);
                $this->observationOn($this->organization, $goal, $this->teacher);
                $this->reviewOn($this->organization, $goal, $this->teacher);
            }
        };

        $populate(2);
        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento/objetivos')->assertOk();
        $few = $count('/acompanhamento/objetivos');

        $populate(10);
        $many = $count('/acompanhamento/objetivos');

        $this->assertSame($few, $many, "A lista dos objetivos cresceu com os alunos: {$few} → {$many} consultas.");
    }
}
