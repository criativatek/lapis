<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\ClassNotebookEntry;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\Intervention;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Models\User;
use App\Support\Accompaniment\StudentReadingTable;
use App\Support\Entitlements\Entitlements;
use App\Support\Interventions\LegalFrameworkResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A TABELA DE LEITURA, tipo a tipo (E13, D6 e D7): para cada tipo de informação,
 * o que quem ACOMPANHA lê (e o que não lê) e o que lê um professor da turma. Cada
 * tipo da `StudentReadingTable` tem aqui o seu teste — permitido ou negado.
 *
 * Quem acompanha NÃO leciona nenhuma turma do aluno; foi isso que se escolheu como
 * cenário, porque é o caso em que a tabela decide sozinha.
 */
class StudentReadingTableTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $colleague;

    private User $professional;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Accompaniment $mine;

    private Accompaniment $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professora Titular Fictícia');
        $this->colleague = $this->plainUser('Colega de Apoio Fictícia');
        $this->professional = $this->plainUser('Profissional de Apoio Fictícia');

        $this->school = $this->institution($this->head, [$this->teacher, $this->colleague, $this->professional]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->teacher->id => 'owner']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluno Fictício Tabela', number: 4);

        $this->measureFor($this->school, $this->class, $this->student, $this->teacher);
        $this->adaptationFor($this->school, $this->class, $this->student, $this->teacher);

        $this->mine = $this->accompany($this->school, $this->student, $this->professional, $this->head, [
            'purpose' => 'FINALIDADE-DE-QUEM-ACOMPANHA',
            'shared_note' => 'NOTA-PARTILHADA-PELA-PROFISSIONAL',
        ]);
        $this->other = $this->accompany($this->school, $this->student, $this->colleague, $this->head, [
            'purpose' => 'FINALIDADE-DE-OUTRO-PROFISSIONAL',
            'shared_note' => 'NOTA-PARTILHADA-PELO-COLEGA',
        ]);

        // O que os professores da turma escreveram — nada disto pode chegar a quem acompanha.
        $this->inTenant($this->school, function (): void {
            $enrollment = $this->student->enrollments()->firstOrFail();

            EvidenceRecord::create([
                'class_id' => $this->class->id, 'enrollment_id' => $enrollment->id, 'kind' => EvidenceKind::Difficulty,
                'occurred_at' => '2026-10-01', 'description' => 'REGISTO-DA-TURMA-SECRETO', 'created_by' => $this->teacher->id,
            ]);
            ClassNotebookEntry::create([
                'class_id' => $this->class->id, 'author_id' => $this->teacher->id, 'title' => 'CADERNO', 'body' => 'CADERNO-PRIVADO-SECRETO',
            ]);
        });
    }

    private function page(): string
    {
        return $this->propsJson($this->actAs($this->professional, $this->school)
            ->get("/acompanhamento/alunos/{$this->student->ulid}")
            ->assertOk());
    }

    // ------------------------------------------------------- the table itself

    #[Test]
    public function the_table_is_explicit_for_every_information_type(): void
    {
        $types = array_keys(StudentReadingTable::TABLE);

        foreach ([
            StudentReadingTable::IDENTIFICATION, StudentReadingTable::CLASSES, StudentReadingTable::ACTIVE_MEASURES,
            StudentReadingTable::OWN_ACCOMPANIMENT, StudentReadingTable::OTHER_ASSIGNMENTS, StudentReadingTable::SHARED_NOTES,
        ] as $allowed) {
            $this->assertTrue(StudentReadingTable::accompanyingMayRead($allowed), "{$allowed} devia ser lido por quem acompanha.");
            $this->assertContains($allowed, $types);
        }

        foreach ([
            StudentReadingTable::MEASURE_DETAIL, StudentReadingTable::OTHERS_PURPOSE, StudentReadingTable::CLASSIFICATIONS,
            StudentReadingTable::RESULTS, StudentReadingTable::GRIDS, StudentReadingTable::COMMENTS, StudentReadingTable::REPORTS,
            StudentReadingTable::RECORDS, StudentReadingTable::CHARACTERISATION, StudentReadingTable::NOTEBOOK,
            StudentReadingTable::REMINDERS, StudentReadingTable::PHOTO,
        ] as $denied) {
            $this->assertFalse(StudentReadingTable::accompanyingMayRead($denied), "{$denied} nunca devia ser lido só por acompanhar.");
        }

        // Nobody reads another person's notebook, reminders or purpose.
        foreach ([StudentReadingTable::NOTEBOOK, StudentReadingTable::REMINDERS, StudentReadingTable::OTHERS_PURPOSE] as $private) {
            $this->assertFalse(StudentReadingTable::classTeacherMayRead($private));
        }
    }

    // ------------------------------------------- D6 — what who accompanies reads

    #[Test]
    public function identification_is_read_as_it_was_chosen(): void
    {
        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")
            ->assertInertia(fn ($page) => $page
                ->where('student.identification', 'Aluno Fictício Tabela')
                ->where('student.pseudonym', $this->student->pseudonym_code));
    }

    #[Test]
    public function the_classes_of_the_student_are_read_with_their_teachers_names(): void
    {
        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")
            ->assertInertia(fn ($page) => $page
                ->has('classes', 1)
                ->where('classes.0.label', '7.º A')
                ->where('classes.0.teachers.0', 'Professora Titular Fictícia')
                // Does not teach it: no link into the class' own reading.
                ->where('classes.0.evolution_href', null));
    }

    #[Test]
    public function active_measures_and_adaptations_are_read_by_designation_level_status_and_dates(): void
    {
        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")
            ->assertInertia(fn ($page) => $page
                ->has('measures', 2)
                ->where('measures.0.status_label', 'Em curso')
                ->where('measures.0.started_on', '2026-09-20')
                ->has('measures.0.measures.0.label')
                ->where('measures.0.measures.0.level', 'Medida seletiva')
                ->where('measures.1.adaptation', fn ($label) => is_string($label) && $label !== ''));
    }

    #[Test]
    public function the_motive_and_the_objective_of_a_measure_are_not_read_without_teaching_the_class(): void
    {
        $body = $this->page();

        foreach (['MOTIVO-LIVRE-DA-MEDIDA', 'OBJETIVO-LIVRE-DA-MEDIDA', 'DESCRICAO-LIVRE-DA-MEDIDA', 'TITULO-LIVRE-DA-MEDIDA'] as $secret) {
            $this->assertStringNotContainsString($secret, $body, "{$secret} chegou a quem só acompanha.");
        }
    }

    #[Test]
    public function the_motive_and_the_objective_are_read_when_the_viewer_also_teaches_that_class(): void
    {
        $this->inTenant($this->school, fn () => $this->class->teachers()->attach($this->professional->id, ['role' => 'co_teacher']));

        $body = $this->page();

        $this->assertStringContainsString('MOTIVO-LIVRE-DA-MEDIDA', $body);
        $this->assertStringContainsString('OBJETIVO-LIVRE-DA-MEDIDA', $body);
        // Description and title are not part of the designation, even then.
        $this->assertStringNotContainsString('DESCRICAO-LIVRE-DA-MEDIDA', $body);
        $this->assertStringContainsString("/classes/{$this->class->ulid}/evolucao/", $body);
    }

    #[Test]
    public function a_suspended_or_concluded_measure_is_history_and_is_not_read(): void
    {
        $this->inTenant($this->school, fn () => Intervention::query()->update(['status' => InterventionStatus::Concluded]));

        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")
            ->assertInertia(fn ($page) => $page->has('measures', 0));
    }

    #[Test]
    public function a_group_measure_the_student_does_not_belong_to_is_not_listed(): void
    {
        $other = $this->enrolled($this->school, $this->class, 'Outro Aluno do Grupo', number: 8);
        $group = $this->measureFor($this->school, $this->class, $other, $this->teacher, [
            'target_type' => InterventionTargetType::Group,
            'enrollment_id' => null,
            'title' => 'MEDIDA-DE-GRUPO',
            'support_measure_code' => SupportMeasureCode::AcademicFocusSmallGroup,
        ]);

        $this->assertNotNull($group->ulid);
        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")
            ->assertInertia(fn ($page) => $page->has('measures', 2));
        $this->actAs($this->professional, $this->school)->get('/acompanhamento/medidas')
            ->assertInertia(fn ($page) => $page->has('groups.0.measures', 2));
    }

    #[Test]
    public function a_group_measure_the_student_participates_in_is_listed_and_a_class_wide_one_reaches_everyone(): void
    {
        $group = $this->measureFor($this->school, $this->class, $this->student, $this->teacher, [
            'target_type' => InterventionTargetType::Group,
            'enrollment_id' => null,
            'support_measure_code' => SupportMeasureCode::AcademicFocusSmallGroup,
        ]);
        $this->assertNotNull($group->ulid);
        $this->measureFor($this->school, $this->class, $this->student, $this->teacher, [
            'target_type' => InterventionTargetType::SchoolClass,
            'enrollment_id' => null,
        ]);

        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")
            ->assertInertia(fn ($page) => $page->has('measures', 4));
    }

    #[Test]
    public function a_measure_whose_validity_has_ended_is_not_listed_and_the_validity_is_shown_when_present(): void
    {
        Intervention::query()->withoutGlobalScopes()->oldest('id')->first()->update(['expected_end_on' => '2026-10-01']);
        Intervention::query()->withoutGlobalScopes()->latest('id')->first()->update(['expected_end_on' => '2027-01-31']);

        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")
            ->assertInertia(fn ($page) => $page->has('measures', 1)->where('measures.0.expected_end_on', '2027-01-31'));
    }

    #[Test]
    public function each_measure_is_read_in_the_wording_of_its_own_start_date_with_its_stored_level(): void
    {
        $other = $this->enrolled($this->school, $this->class, 'Aluno do Enquadramento', number: 9);
        $this->measureFor($this->school, $this->class, $other, $this->teacher, [
            'started_on' => '2027-01-10',
            'support_measure_level' => SupportMeasureLevel::Selective,
            'support_measure_code' => SupportMeasureCode::PsychopedagogicalTutoring,
        ]);
        $this->accompany($this->school, $other, $this->professional, $this->head);

        $framework = app(LegalFrameworkResolver::class)->for($this->school, Carbon::parse('2027-01-10'));

        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$other->ulid}")
            ->assertInertia(fn ($page) => $page
                ->has('measures', 1)
                ->where('measures.0.measures.0.label', $framework->measureLabel(SupportMeasureCode::PsychopedagogicalTutoring))
                ->where('measures.0.measures.0.level', 'Medida seletiva'));
    }

    #[Test]
    public function an_active_strategy_without_legal_framing_is_listed_by_its_type_and_never_by_its_free_text(): void
    {
        $other = $this->enrolled($this->school, $this->class, 'Aluno Sem Enquadramento', number: 7);
        $this->measureFor($this->school, $this->class, $other, $this->teacher, [
            'support_measure_level' => null,
            'support_measure_code' => null,
            'intervention_type' => InterventionType::TutorialSupport,
            'status' => InterventionStatus::New,
            'title' => 'TITULO-LIVRE-SEM-ENQUADRAMENTO',
        ]);
        $this->accompany($this->school, $other, $this->professional, $this->head);

        $response = $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$other->ulid}");
        $response->assertInertia(fn ($page) => $page
            ->has('measures', 1)
            ->where('measures.0.measures.0.label', InterventionType::TutorialSupport->label())
            ->where('measures.0.measures.0.level', null)
            ->where('measures.0.status', 'new'));

        $json = $this->propsJson($response);
        foreach (['TITULO-LIVRE-SEM-ENQUADRAMENTO', 'MOTIVO-LIVRE-DA-MEDIDA', 'OBJETIVO-LIVRE-DA-MEDIDA', 'DESCRICAO-LIVRE-DA-MEDIDA'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }

        $this->actAs($this->professional, $this->school)->get('/acompanhamento/medidas')
            ->assertInertia(fn ($page) => $page->has('groups', 2));
    }

    #[Test]
    public function a_planned_measure_that_starts_in_the_future_is_listed_with_its_start_date(): void
    {
        Intervention::query()->withoutGlobalScopes()->update(['status' => InterventionStatus::Concluded]);
        $this->measureFor($this->school, $this->class, $this->student, $this->teacher, [
            'status' => InterventionStatus::New,
            'started_on' => '2026-11-20',
            'support_measure_level' => null,
            'support_measure_code' => null,
            'intervention_type' => InterventionType::TutorialSupport,
        ]);

        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")
            ->assertInertia(fn ($page) => $page->has('measures', 1)->where('measures.0.started_on', '2026-11-20')->where('measures.0.status_label', 'Planeada'));
    }

    #[Test]
    public function the_own_accompaniment_is_read_in_full(): void
    {
        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")
            ->assertInertia(fn ($page) => $page
                ->where('own.purpose', 'FINALIDADE-DE-QUEM-ACOMPANHA')
                ->where('own.shared_note', 'NOTA-PARTILHADA-PELA-PROFISSIONAL'));
    }

    #[Test]
    public function other_assignments_and_their_shared_notes_are_read_but_never_their_purpose(): void
    {
        $body = $this->page();

        $this->assertStringContainsString('Colega de Apoio Fictícia', $body);
        $this->assertStringContainsString('NOTA-PARTILHADA-PELO-COLEGA', $body);
        $this->assertStringNotContainsString('FINALIDADE-DE-OUTRO-PROFISSIONAL', $body);
    }

    #[Test]
    public function what_the_class_teachers_wrote_is_never_in_the_page(): void
    {
        $body = $this->page();

        $this->assertStringNotContainsString('REGISTO-DA-TURMA-SECRETO', $body, 'registos');
        $this->assertStringNotContainsString('CADERNO-PRIVADO-SECRETO', $body, 'caderno');
    }

    /**
     * Resultados, classificações, grelhas, comentários, relatórios, registos e
     * caracterização vivem em rotas da turma, que continuam a pedir que se leccione
     * a turma: quem só acompanha não passa em nenhuma.
     */
    #[Test]
    public function the_routes_of_the_class_stay_closed_to_who_only_accompanies(): void
    {
        $class = $this->class->ulid;
        $enrollment = $this->inTenant($this->school, fn () => $this->student->enrollments()->firstOrFail()->ulid);

        $routes = [
            'classificações e evolução' => "/classes/{$class}/evolucao/{$enrollment}",
            'resultados' => "/classes/{$class}/results",
            'pauta' => "/classes/{$class}/pauta-avaliacao",
            'registos' => "/classes/{$class}/records",
            'caracterização' => "/classes/{$class}/characterisation",
            'caderno' => "/classes/{$class}/notebook",
            'a própria turma' => "/classes/{$class}",
        ];

        foreach ($routes as $type => $uri) {
            $status = $this->actAs($this->professional, $this->school)->get($uri)->getStatusCode();

            $this->assertContains($status, [403, 404], "{$type} ({$uri}) abriu-se a quem só acompanha: {$status}.");
        }
    }

    #[Test]
    public function the_directory_does_not_open_the_class_of_the_accompanied_student(): void
    {
        $this->actAs($this->professional, $this->school)->get('/students')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('students.data', 1)
                ->where('students.data.0.enrollments', [])
                ->where('students.data.0.origins', ['accompaniment']));
    }

    // ------------------------------------------------------ D7 — the class teacher

    #[Test]
    public function the_class_teacher_reads_the_discreet_block_with_the_shared_notes_and_never_the_purpose(): void
    {
        $enrollment = $this->inTenant($this->school, fn () => $this->student->enrollments()->firstOrFail());

        $response = $this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}");
        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('accompaniments', 2)
            ->where('accompaniments.0.professional', 'Profissional de Apoio Fictícia')
            ->where('accompaniments.0.responsibility_label', 'Apoio direto')
            ->where('accompaniments.0.shared_note', 'NOTA-PARTILHADA-PELA-PROFISSIONAL'));

        $body = $this->propsJson($response);
        $this->assertStringNotContainsString('FINALIDADE-DE-QUEM-ACOMPANHA', $body);
        $this->assertStringNotContainsString('FINALIDADE-DE-OUTRO-PROFISSIONAL', $body);
    }

    #[Test]
    public function the_block_carries_only_current_accompaniments(): void
    {
        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->other->ulid}/terminar")->assertRedirect();
        $enrollment = $this->inTenant($this->school, fn () => $this->student->enrollments()->firstOrFail());

        $this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}")
            ->assertInertia(fn ($page) => $page->has('accompaniments', 1));
    }

    #[Test]
    public function an_observer_of_the_class_reads_the_block_too(): void
    {
        $observer = $this->plainUser('Observadora Fictícia');
        $this->school->members()->attach($observer->id, ['joined_at' => now()]);
        $this->inTenant($this->school, fn () => $this->class->teachers()->attach($observer->id, ['role' => 'observer']));
        $enrollment = $this->inTenant($this->school, fn () => $this->student->enrollments()->firstOrFail());

        $this->actAs($observer, $this->school)->get("/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('accompaniments', 2));
    }

    #[Test]
    public function without_the_module_the_class_page_has_no_block_at_all(): void
    {
        OrganizationModuleOverride::withoutGlobalScope('organization')->where('organization_id', $this->school->id)->delete();
        app(Entitlements::class)->flush();
        $enrollment = $this->inTenant($this->school, fn () => $this->student->enrollments()->firstOrFail());

        $this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->missing('accompaniments'));
    }

    #[Test]
    public function a_student_nobody_accompanies_has_no_block(): void
    {
        $alone = $this->enrolled($this->school, $this->class, 'Aluno Sem Acompanhamento', number: 9);
        $enrollment = $this->inTenant($this->school, fn () => $alone->enrollments()->firstOrFail());

        $this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}")
            ->assertInertia(fn ($page) => $page->missing('accompaniments'));
    }

    // ------------------------------------------------- D8 — the newcomer's history

    #[Test]
    public function a_new_professional_reads_the_non_private_history_of_the_previous_accompaniments(): void
    {
        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->mine->ulid}/terminar")->assertRedirect();

        $newcomer = $this->plainUser('Nova Profissional Fictícia');
        $this->school->members()->attach($newcomer->id, ['joined_at' => now()]);
        $this->accompany($this->school, $this->student, $newcomer, $this->head, ['responsibility' => AccompanimentResponsibility::Consultation]);

        $response = $this->actAs($newcomer, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}");
        $response->assertOk();

        $body = $this->propsJson($response);
        // The assignment data and the shared note of the previous accompaniment: yes.
        $this->assertStringContainsString('Profissional de Apoio Fictícia', $body);
        $this->assertStringContainsString('NOTA-PARTILHADA-PELA-PROFISSIONAL', $body);
        // Its purpose: never.
        $this->assertStringNotContainsString('FINALIDADE-DE-QUEM-ACOMPANHA', $body);
        $this->assertStringNotContainsString('FINALIDADE-DE-OUTRO-PROFISSIONAL', $body);
    }
}
