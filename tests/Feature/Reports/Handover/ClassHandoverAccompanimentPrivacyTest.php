<?php

namespace Tests\Feature\Reports\Handover;

use App\Models\Accompaniment;
use App\Models\EvaluationAdaptationCode;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\Organization;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\ReportType;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\StudentNotebookEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * NADA DO ACOMPANHAMENTO INDIVIDUAL entra numa síntese de passagem de testemunho (E15-6,
 * E15-4 categoria d): o que é do acompanhamento de um aluno segue as regras do
 * acompanhamento, e não as da turma — mesmo quando quem prepara a síntese é a mesma pessoa
 * que acompanha o aluno e, portanto, poderia ler tudo.
 *
 * O caso é o pior possível de propósito: uma conta pessoal em que a professora da turma é
 * também quem acompanha a aluna, com os nomes pedidos.
 */
class ClassHandoverAccompanimentPrivacyTest extends TestCase
{
    use BuildsAccompanimentFixtures, RefreshDatabase;

    private User $teacher;

    private Organization $personal;

    private SchoolClass $class;

    private Student $student;

    private Accompaniment $accompaniment;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio pára ANTES de qualquer dado: 15 de outubro de 2026, 10:00.
        $this->freezeToday('2026-10-15');

        [$this->teacher, $this->personal] = $this->personalAccount('Professora Que Também Acompanha');
        $this->class = $this->makeClass($this->personal, '7.º A', [$this->teacher->id => 'owner']);
        $this->student = $this->enrolled($this->personal, $this->class, 'Aluna Acompanhada', 'active', 3);
        $this->accompaniment = $this->accompany($this->personal, $this->student, $this->teacher, $this->teacher);
    }

    /** Uma medida ANCORADA NO ALUNO, no acompanhamento — não é uma medida da turma. */
    private function anchored(array $attributes): Intervention
    {
        return $this->inTenant($this->personal, function () use ($attributes): Intervention {
            $intervention = new Intervention;
            $intervention->forceFill($attributes + [
                'class_id' => null,
                'student_id' => $this->accompaniment->student_id,
                'accompaniment_id' => $this->accompaniment->id,
                'target_type' => InterventionTargetType::Student,
                'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => InterventionType::PsychopedagogicalSupport,
                'title' => 'TITULO-DA-MEDIDA-ANCORADA',
                'description' => 'DESCRICAO-DA-MEDIDA-ANCORADA',
                'description_source' => InterventionDescriptionSource::Manual,
                'status' => InterventionStatus::InProgress,
                'started_on' => '2026-09-20',
                // De propósito: mesmo «disponível para relatórios», uma medida do
                // acompanhamento não é da turma e não entra.
                'available_for_reports' => true,
                'include_in_report' => true,
                'created_by' => $this->teacher->id,
            ])->save();

            return $intervention;
        });
    }

    /** Tudo o que a síntese diz, em rascunho e depois de finalizada, com os nomes pedidos. */
    private function everythingAHandoverSays(): string
    {
        $this->actAs($this->teacher, $this->personal)
            ->post('/reports', ['type' => 'class_handover', 'class_id' => $this->class->id, 'name_students' => true])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $read = fn (): string => $this->inTenant($this->personal, function (): string {
            $report = Report::query()->where('type', ReportType::ClassHandover->value)->with('sections')->latest('id')->firstOrFail();

            return (string) json_encode([
                $report->title, $report->teacher_input, $report->document,
                $report->sections->map(fn (ReportSection $section): array => [$section->body, $section->generated_body, $section->data])->all(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });

        $draft = $read();
        $ulid = $this->inTenant($this->personal, fn (): string => Report::query()->latest('id')->firstOrFail()->ulid);
        $this->actAs($this->teacher, $this->personal)->post("/reports/{$ulid}/finalizar")->assertRedirect();

        return $draft.$read();
    }

    #[Test]
    public function measures_anchored_on_the_student_in_an_accompaniment_never_enter(): void
    {
        // A medida DA TURMA entra, pela designação — é o controlo.
        $this->measureFor($this->personal, $this->class, $this->student, $this->teacher, ['intervention_type' => 'tutorial_support']);
        $this->adaptationFor($this->personal, $this->class, $this->student, $this->teacher);

        $this->anchored([]);
        $this->anchored(['intervention_type' => InterventionType::Other, 'evaluation_adaptation_code' => EvaluationAdaptationCode::SeparateRoom]);

        $everything = $this->everythingAHandoverSays();

        $this->assertStringContainsString('Aluna Acompanhada', $everything, 'com a opção, a aluna aparece pelas medidas da turma');
        $this->assertStringContainsString('Apoio tutorial', $everything);
        $this->assertStringContainsString(EvaluationAdaptationCode::ExtraTime->label(), $everything);

        $this->assertStringNotContainsString(InterventionType::PsychopedagogicalSupport->label(), $everything, 'a designação da medida ancorada');
        $this->assertStringNotContainsString(EvaluationAdaptationCode::SeparateRoom->label(), $everything, 'a adaptação ancorada');
        $this->assertStringNotContainsString('TITULO-DA-MEDIDA-ANCORADA', $everything);
        $this->assertStringNotContainsString('DESCRICAO-DA-MEDIDA-ANCORADA', $everything);
    }

    #[Test]
    public function the_students_goals_never_enter(): void
    {
        $this->actAs($this->teacher, $this->personal)
            ->post("/acompanhamento/alunos/{$this->student->ulid}/objetivos", ['description' => 'OBJETIVO-DO-ACOMPANHAMENTO-SECRETO', 'strategies' => 'ESTRATEGIA-DO-OBJETIVO-SECRETA'])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, $this->inTenant($this->personal, fn (): int => StudentGoal::query()->count()), 'o objetivo existe');

        $everything = $this->everythingAHandoverSays();

        $this->assertStringNotContainsString('OBJETIVO-DO-ACOMPANHAMENTO-SECRETO', $everything);
        $this->assertStringNotContainsString('ESTRATEGIA-DO-OBJETIVO-SECRETA', $everything);
    }

    #[Test]
    public function the_students_notebook_never_enters_even_when_written_in_the_context_of_this_class(): void
    {
        $url = "/acompanhamento/alunos/{$this->student->ulid}/caderneta";

        $this->actAs($this->teacher, $this->personal)->from($url)->post($url, [
            'kind' => 'difficulty', 'body' => 'CADERNETA-DO-ALUNO-SECRETA', 'occurred_on' => '2026-10-15', 'context' => 'general', 'scope' => 'private',
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->inTenant($this->personal, fn (): int => StudentNotebookEntry::query()->count()), 'a anotação existe');

        $everything = $this->everythingAHandoverSays();

        $this->assertStringNotContainsString('CADERNETA-DO-ALUNO-SECRETA', $everything);
    }

    #[Test]
    public function the_document_does_not_say_that_a_student_is_accompanied(): void
    {
        $everything = $this->everythingAHandoverSays();

        $this->assertStringNotContainsStringIgnoringCase('acompanhamento individual', $everything);
        $this->assertStringNotContainsStringIgnoringCase('acompanhad', $everything, 'nem o nome da aluna aparece: sem medidas da turma nem alertas, ninguém é nomeado');
        $this->assertStringNotContainsString($this->accompaniment->ulid, $everything);
    }
}
