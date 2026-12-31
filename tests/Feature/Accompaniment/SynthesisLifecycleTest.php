<?php

namespace Tests\Feature\Accompaniment;

use App\Domain\Reporting\SectionCatalogue;
use App\Domain\Reporting\SectionKey;
use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\Report;
use App\Models\ReportType;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\TimetableActivity;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsMysqlRejection;
use Tests\Feature\Accompaniment\Concerns\BuildsSynthesisFixtures;
use Tests\TestCase;

/**
 * A VIDA DE UMA SÍNTESE DE AVALIAÇÃO (E13, contributo 1, decisão 1) no motor de
 * relatórios: preparar (rascunho composto dos registos), rever e editar, finalizar
 * (congela: o diário pode mudar depois e o documento não), criar uma nova versão por
 * derivação, exportar PDF e Word (auditado sem nomes). Nenhuma secção é reescrevível
 * pela IA.
 */
class SynthesisLifecycleTest extends TestCase
{
    use AssertsMysqlRejection;
    use BuildsSynthesisFixtures;
    use RefreshDatabase;

    private User $author;

    private Organization $personal;

    private Student $student;

    private Accompaniment $accompaniment;

    private TimetableActivity $activity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        [$this->author, $this->personal] = $this->personalAccount('Professora Fictícia Síntese');
        $class = $this->makeClass($this->personal, '5.º B', [$this->author->id => 'owner']);
        $this->student = $this->enrolled($this->personal, $class, 'NOME-DO-ALUNO-FICTICIO', number: 4);
        $this->accompaniment = $this->accompany($this->personal, $this->student, $this->author, $this->author);

        $this->activity = $this->support($this->author, $this->personal);
        $this->join($this->personal, $this->activity, $this->student);
        $this->sessionRow($this->personal, $this->author, $this->activity->id, $this->student, '2026-10-06', ['next_steps' => 'PASSOS-ANTIGOS'], ['presence' => 'present', 'observation' => 'OBS-ANTES-DE-FINALIZAR']);
    }

    #[Test]
    public function preparing_composes_a_draft_from_the_records_with_every_section(): void
    {
        $this->prepareSynthesis($this->author, $this->personal, $this->student)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $report = $this->inTenant($this->personal, fn () => $this->latestSynthesis($this->personal)->load('sections'));

        $this->assertSame(ReportType::AccompanimentSynthesis, $report->type);
        $this->assertTrue($report->isDraft());
        $this->assertNull($report->class_id);
        $this->assertNull($report->enrollment_id);
        $this->assertSame($this->student->id, (int) $report->student_id);
        $this->assertSame($this->accompaniment->id, (int) $report->accompaniment_id);
        $this->assertSame('2026-09-14', $report->starts_on?->toDateString());
        $this->assertSame('2026-10-15', $report->ends_on?->toDateString());
        // O título vai para a lista e para o nome do ficheiro: nunca o nome do aluno.
        $this->assertStringNotContainsString('NOME-DO-ALUNO', $report->title);
        $this->assertSame(
            ['synthesis_scope', 'synthesis_interventions', 'synthesis_activities', 'synthesis_goals', 'synthesis_measures', 'synthesis_observations', 'synthesis_next_steps'],
            $report->sections->sortBy('position')->pluck('key')->values()->all(),
        );
        $this->assertStringContainsString('OBS-ANTES-DE-FINALIZAR', (string) $this->sectionBody($report, 'synthesis_observations'));
        $this->assertStringContainsString('PASSOS-ANTIGOS', (string) $this->sectionBody($report, 'synthesis_next_steps'));

        $this->actAs($this->author, $this->personal)->get("/acompanhamento/sinteses/{$report->ulid}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('accompaniment/Synthesis')
                ->where('synthesis.status', 'draft')
                ->where('can.update', true)
                ->where('can.finalize', true)
                ->has('sections', 7)
                ->where('sections.1.key', 'synthesis_interventions')
                ->has('sections.1.tables'));

        // A lista do aluno mostra-a, com o intervalo e o autor.
        $this->actAs($this->author, $this->personal)->get("/acompanhamento/alunos/{$this->student->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('syntheses', 1)
                ->where('syntheses.0.ulid', $report->ulid)
                ->where('syntheses.0.starts_on', '2026-09-14')
                ->where('syntheses.0.author', $this->author->name)
                ->has('synthesisPresets'));
    }

    #[Test]
    public function the_form_without_a_choice_sends_a_null_selection_and_prepares_with_everything(): void
    {
        // É o que o formulário envia quando ninguém abre «Escolher as medidas e os objetivos».
        $this->prepareSynthesis($this->author, $this->personal, $this->student, ['preset' => 'custom', 'starts_on' => '2026-09-14', 'ends_on' => '2026-10-15', 'selection' => null])
            ->assertSessionHasNoErrors()
            ->assertRedirect();
        $this->assertArrayNotHasKey('selection', $this->latestSynthesis($this->personal)->options ?? []);

        // Em JSON, como o envia o Inertia.
        $this->actAs($this->author, $this->personal)->withHeaders(['X-Inertia' => 'true'])
            ->postJson("/acompanhamento/alunos/{$this->student->ulid}/sinteses", ['preset' => 'last_30_days', 'starts_on' => '', 'ends_on' => '', 'selection' => null, 'exception_notes' => false])
            ->assertSessionHasNoErrors();
    }

    #[Test]
    public function the_professional_edits_and_regenerating_keeps_what_they_wrote(): void
    {
        $report = $this->synthesisBy($this->author, $this->personal, $this->student);
        $steps = $report->sections->firstWhere('key', 'synthesis_next_steps');
        $url = "/acompanhamento/sinteses/{$report->ulid}";

        $this->actAs($this->author, $this->personal)->put("{$url}/seccoes/{$steps->ulid}", ['body' => 'O MEU TEXTO'])->assertRedirect();
        $this->sessionRow($this->personal, $this->author, $this->activity->id, $this->student, '2026-10-13', ['next_steps' => 'PASSOS-NOVOS'], ['presence' => 'present']);
        $this->actAs($this->author, $this->personal)->post("{$url}/gerar")->assertRedirect();

        $fresh = $this->inTenant($this->personal, fn () => Report::query()->with('sections')->findOrFail($report->id));
        $this->assertSame('O MEU TEXTO', $this->sectionBody($fresh, 'synthesis_next_steps'));
        $this->assertTrue($fresh->sections->firstWhere('key', 'synthesis_next_steps')->edited);
        // O texto composto acompanhou os registos; o editado ficou.
        $this->assertStringContainsString('PASSOS-NOVOS', (string) $fresh->sections->firstWhere('key', 'synthesis_next_steps')->generated_body);

        $this->actAs($this->author, $this->personal)->post("{$url}/seccoes/{$steps->ulid}/restaurar")->assertRedirect();
        $restored = $this->inTenant($this->personal, fn () => Report::query()->with('sections')->findOrFail($report->id));
        $this->assertStringContainsString('PASSOS-NOVOS', (string) $this->sectionBody($restored, 'synthesis_next_steps'));

        // Excluir uma secção tira-a do documento.
        $this->actAs($this->author, $this->personal)->put("{$url}/seccoes/{$steps->ulid}", ['included' => false])->assertRedirect();
        $this->assertFalse($this->inTenant($this->personal, fn () => $steps->fresh()->included));
    }

    #[Test]
    public function finalizing_freezes_the_document_and_later_diary_edits_change_nothing(): void
    {
        $report = $this->synthesisBy($this->author, $this->personal, $this->student);
        $url = "/acompanhamento/sinteses/{$report->ulid}";

        $this->actAs($this->author, $this->personal)->post("{$url}/finalizar")->assertRedirect();

        $finalized = $this->inTenant($this->personal, fn () => Report::query()->findOrFail($report->id));
        $this->assertTrue($finalized->isFinalized());
        $this->assertTrue($finalized->isIntact());
        $hash = $finalized->document_hash;

        // O diário muda depois: uma observação nova no intervalo e a antiga reescrita.
        $this->inTenant($this->personal, function (): void {
            $row = TimetableActivitySessionParticipant::query()->where('student_id', $this->student->id)->firstOrFail();
            $row->forceFill(['observation' => 'OBS-REESCRITA-DEPOIS'])->save();
        });
        $this->sessionRow($this->personal, $this->author, $this->activity->id, $this->student, '2026-10-13', [], ['presence' => 'present', 'observation' => 'OBS-NOVA-DEPOIS']);

        // Já não se regenera nem se edita.
        $this->actAs($this->author, $this->personal)->post("{$url}/gerar")->assertForbidden();
        $section = $report->sections->firstWhere('key', 'synthesis_observations');
        $this->actAs($this->author, $this->personal)->put("{$url}/seccoes/{$section->ulid}", ['body' => 'X'])->assertForbidden();

        $page = $this->propsJson($this->actAs($this->author, $this->personal)->get($url)->assertOk());
        $this->assertStringContainsString('OBS-ANTES-DE-FINALIZAR', $page);
        $this->assertStringNotContainsString('OBS-REESCRITA-DEPOIS', $page);
        $this->assertStringNotContainsString('OBS-NOVA-DEPOIS', $page);

        $pdf = $this->actAs($this->author, $this->personal)->get("{$url}/pdf")->assertOk();
        $this->assertSame($hash, $this->inTenant($this->personal, fn () => Report::query()->findOrFail($report->id)->document_hash));
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));

        // O documento congelado identifica o aluno como estava.
        $this->assertSame('NOME-DO-ALUNO-FICTICIO', data_get($finalized->document, 'context.student.identification'));
    }

    #[Test]
    public function a_new_version_is_only_ever_a_derivation_that_keeps_the_edited_text(): void
    {
        $report = $this->synthesisBy($this->author, $this->personal, $this->student);
        $url = "/acompanhamento/sinteses/{$report->ulid}";
        $steps = $report->sections->firstWhere('key', 'synthesis_next_steps');

        $this->actAs($this->author, $this->personal)->put("{$url}/seccoes/{$steps->ulid}", ['body' => 'TEXTO-DA-PROFISSIONAL'])->assertRedirect();
        $this->actAs($this->author, $this->personal)->post("{$url}/finalizar")->assertRedirect();
        $this->sessionRow($this->personal, $this->author, $this->activity->id, $this->student, '2026-10-13', [], ['presence' => 'present', 'observation' => 'OBS-DEPOIS-DA-PRIMEIRA']);

        $response = $this->actAs($this->author, $this->personal)->post("{$url}/derivar")->assertRedirect();

        $derived = $this->inTenant($this->personal, fn () => $this->latestSynthesis($this->personal)->load('sections'));
        $this->assertNotSame($report->id, $derived->id);
        $response->assertRedirect("/acompanhamento/sinteses/{$derived->ulid}");
        $this->assertTrue($derived->isDraft());
        $this->assertSame($report->id, (int) $derived->based_on_report_id);
        $this->assertSame($report->starts_on?->toDateString(), $derived->starts_on?->toDateString());
        $this->assertSame((int) $report->student_id, (int) $derived->student_id);
        $this->assertSame('TEXTO-DA-PROFISSIONAL', $this->sectionBody($derived, 'synthesis_next_steps'));
        $this->assertStringContainsString('OBS-DEPOIS-DA-PRIMEIRA', (string) $this->sectionBody($derived, 'synthesis_observations'));

        // O original não mudou.
        $original = $this->inTenant($this->personal, fn () => Report::query()->findOrFail($report->id));
        $this->assertTrue($original->isFinalized());
        $this->assertTrue($original->isIntact());
    }

    #[Test]
    public function exporting_produces_pdf_and_word_and_is_audited_without_names(): void
    {
        $report = $this->synthesisBy($this->author, $this->personal, $this->student);
        $url = "/acompanhamento/sinteses/{$report->ulid}";

        $pdf = $this->actAs($this->author, $this->personal)->get("{$url}/pdf")->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
        $this->assertStringNotContainsString('NOME-DO-ALUNO', (string) $pdf->headers->get('Content-Disposition'));
        $this->assertStringContainsString('private', (string) $pdf->headers->get('Cache-Control'));

        $docx = $this->actAs($this->author, $this->personal)->get("{$url}/word")->assertOk();
        $this->assertStringStartsWith('PK', (string) $docx->getContent());
        $this->assertStringNotContainsString('NOME-DO-ALUNO', (string) $docx->headers->get('Content-Disposition'));

        $events = $this->inTenant($this->personal, fn () => AuditEvent::query()->where('event', 'accompaniment.synthesis.exported')->get());
        $this->assertCount(2, $events);

        foreach ($events as $event) {
            $trail = json_encode([$event->summary, $event->properties], JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('NOME-DO-ALUNO', (string) $trail);
            $this->assertStringNotContainsString('OBS-ANTES', (string) $trail);
        }

        // Nenhum evento do motor leva o nome do aluno.
        $all = $this->inTenant($this->personal, fn () => AuditEvent::query()->where('subject_type', 'Report')->get(['summary', 'properties']));
        $this->assertStringNotContainsString('NOME-DO-ALUNO', (string) json_encode($all, JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function no_section_of_a_synthesis_is_rewritable_by_the_ai(): void
    {
        $this->assertSame([], SectionCatalogue::rewritableKeysFor(ReportType::AccompanimentSynthesis));

        foreach (SectionCatalogue::for(ReportType::AccompanimentSynthesis) as $definition) {
            $this->assertFalse(SectionCatalogue::isRewritable($definition->key), $definition->key->value);
            $this->assertStringStartsWith('synthesis_', $definition->key->value);
        }

        $this->assertFalse(SectionCatalogue::isRewritable(SectionKey::SynthesisGoals));
    }

    #[Test]
    public function the_schema_keeps_the_anchor_and_refuses_a_synthesis_with_a_class(): void
    {
        $report = $this->synthesisBy($this->author, $this->personal, $this->student);

        // A chave `restrict`: o acompanhamento e o aluno de uma síntese não se apagam por baixo dela.
        $this->assertRejected(fn () => DB::table('accompaniments')->where('id', $this->accompaniment->id)->delete(), 'apagar o acompanhamento de uma síntese');

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('A CHECK do âmbito só existe em MySQL (corre no ensaio em MySQL 8.0 e na CI).');
        }

        $classId = $this->inTenant($this->personal, fn () => SchoolClass::query()->value('id'));
        $this->assertRejected(fn () => DB::table('reports')->where('id', $report->id)->update(['class_id' => $classId]), 'uma síntese com turma');
        $this->assertRejected(fn () => DB::table('reports')->where('id', $report->id)->update(['accompaniment_id' => null]), 'uma síntese sem acompanhamento');
    }

    #[Test]
    public function the_overview_offers_to_prepare_a_synthesis_for_the_students_accompanied_today(): void
    {
        $this->actAs($this->author, $this->personal)->get('/acompanhamento')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('synthesisStudents.0.ulid', $this->student->ulid)
                ->has('synthesisPresets'));
    }
}
