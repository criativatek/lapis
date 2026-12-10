<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Support\Reporting\SealedReportContent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSynthesisFixtures;
use Tests\TestCase;

/**
 * O CONTEÚDO DE UMA SÍNTESE GUARDA-SE CIFRADO (E13; docs/domain-model.md §10.17). Os
 * objetivos, as observações e os próximos passos só existem cifrados no acompanhamento; a
 * síntese que os copia não os pode deixar em claro em `report_sections` nem em `reports`.
 *
 * A prova é a consulta crua à tabela — sem o modelo —, e corre em SQLite e em MySQL (o
 * documento é uma coluna JSON: a forma cifrada tem de continuar a ser JSON válido). Desde
 * a cifra dos relatórios (§10.21) os relatórios de turma guardam-se da mesma forma.
 */
class SynthesisEncryptionAtRestTest extends TestCase
{
    use BuildsSynthesisFixtures;
    use RefreshDatabase;

    private const MARKERS = [
        'NOME-DO-ALUNO-CIFRA',
        'OBJETIVO-EM-CLARO-NAO',
        'ESTRATEGIA-EM-CLARO-NAO',
        'NOTA-DE-OBJETIVO-EM-CLARO-NAO',
        'OBS-DE-SESSAO-EM-CLARO-NAO',
        'PASSOS-EM-CLARO-NAO',
    ];

    private User $author;

    private Organization $personal;

    private SchoolClass $class;

    private Student $student;

    private Accompaniment $accompaniment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        [$this->author, $this->personal] = $this->personalAccount('Professora Fictícia Cifra');
        $this->class = $this->makeClass($this->personal, '6.º C', [$this->author->id => 'owner']);
        $this->student = $this->enrolled($this->personal, $this->class, 'NOME-DO-ALUNO-CIFRA', number: 7);
        $this->accompaniment = $this->accompany($this->personal, $this->student, $this->author, $this->author);

        $goal = $this->goalOn($this->personal, $this->accompaniment, attributes: [
            'description' => 'OBJETIVO-EM-CLARO-NAO', 'strategies' => 'ESTRATEGIA-EM-CLARO-NAO', 'indicator_type' => 'qualitative_scale',
        ]);
        $this->observationOn($this->personal, $goal, $this->author, ['observed_on' => '2026-10-05', 'scale_level' => 'developing', 'note' => 'NOTA-DE-OBJETIVO-EM-CLARO-NAO']);

        $support = $this->support($this->author, $this->personal);
        $this->join($this->personal, $support, $this->student);
        $this->sessionRow($this->personal, $this->author, $support->id, $this->student, '2026-10-06', ['next_steps' => 'PASSOS-EM-CLARO-NAO'], ['presence' => 'present', 'observation' => 'OBS-DE-SESSAO-EM-CLARO-NAO']);
    }

    /** As linhas cruas da síntese, como a base de dados as guarda. */
    private function rawRows(Report $report): string
    {
        return (string) json_encode([
            DB::table('reports')->where('id', $report->id)->get(),
            DB::table('report_sections')->where('report_id', $report->id)->get(),
        ], JSON_UNESCAPED_UNICODE);
    }

    private function assertNothingInClear(Report $report): void
    {
        $raw = $this->rawRows($report);

        foreach (self::MARKERS as $marker) {
            $this->assertStringNotContainsString($marker, $raw, "{$marker} ficou em claro na base de dados.");
        }
    }

    #[Test]
    public function a_draft_keeps_its_sections_text_and_fact_tables_encrypted(): void
    {
        $report = $this->synthesisBy($this->author, $this->personal, $this->student);

        // Pelo modelo, o texto está lá (a síntese juntou-o mesmo).
        $read = (string) json_encode($report->sections->map->only(['body', 'generated_body', 'data']), JSON_UNESCAPED_UNICODE);
        foreach (['OBJETIVO-EM-CLARO-NAO', 'NOTA-DE-OBJETIVO-EM-CLARO-NAO', 'OBS-DE-SESSAO-EM-CLARO-NAO', 'PASSOS-EM-CLARO-NAO'] as $marker) {
            $this->assertStringContainsString($marker, $read, $marker);
        }

        // Na tabela, não.
        $this->assertNothingInClear($report);

        $goals = DB::table('report_sections')->where('report_id', $report->id)->where('key', 'synthesis_goals')->first();
        $this->assertNotNull($goals);
        $this->assertStringStartsWith(SealedReportContent::PREFIX, (string) $goals->body);
        $this->assertStringStartsWith(SealedReportContent::PREFIX, (string) $goals->generated_body);
        // A coluna JSON continua a guardar JSON válido: uma string, a cifrada.
        $this->assertStringStartsWith(SealedReportContent::PREFIX, (string) json_decode((string) $goals->data, true));
    }

    #[Test]
    public function an_edited_section_is_encrypted_too(): void
    {
        $report = $this->synthesisBy($this->author, $this->personal, $this->student);
        $section = $report->sections->firstWhere('key', 'synthesis_next_steps');

        $this->actAs($this->author, $this->personal)
            ->put("/acompanhamento/sinteses/{$report->ulid}/seccoes/{$section->ulid}", ['body' => 'TEXTO-ESCRITO-PASSOS-EM-CLARO-NAO'])
            ->assertRedirect();

        $this->assertNothingInClear($report);
        $this->assertSame('TEXTO-ESCRITO-PASSOS-EM-CLARO-NAO', $this->inTenant($this->personal, fn () => ReportSection::query()->findOrFail($section->id)->body));
    }

    #[Test]
    public function the_finalized_document_is_encrypted_and_its_hash_still_proves_the_content(): void
    {
        $report = $this->synthesisBy($this->author, $this->personal, $this->student);
        $this->actAs($this->author, $this->personal)->post("/acompanhamento/sinteses/{$report->ulid}/finalizar")->assertRedirect();

        $finalized = $this->inTenant($this->personal, fn () => Report::query()->findOrFail($report->id));
        $this->assertTrue($finalized->isFinalized());

        // O hash é o do documento em claro: verificável, e igual ao que se recalcula.
        $this->assertTrue($finalized->isIntact());
        $this->assertSame(Report::hashFor((array) $finalized->document), $finalized->document_hash);
        $this->assertStringContainsString('OBS-DE-SESSAO-EM-CLARO-NAO', (string) json_encode($finalized->document, JSON_UNESCAPED_UNICODE));
        $this->assertSame('NOME-DO-ALUNO-CIFRA', data_get($finalized->document, 'context.student.identification'));

        $this->assertNothingInClear($finalized);
        $this->assertTrue(SealedReportContent::isSealedJson(DB::table('reports')->where('id', $report->id)->value('document')));

        // Mudar o título (o único campo editável depois de finalizar) não toca no documento.
        $before = DB::table('reports')->where('id', $report->id)->value('document');
        $this->inTenant($this->personal, fn () => $finalized->forceFill(['title' => 'Outro título'])->save());
        $this->assertSame($before, DB::table('reports')->where('id', $report->id)->value('document'));

        // E abre-se, exporta-se, deriva-se como antes.
        $this->actAs($this->author, $this->personal)->get("/acompanhamento/sinteses/{$report->ulid}/pdf")->assertOk();
        $this->actAs($this->author, $this->personal)->post("/acompanhamento/sinteses/{$report->ulid}/derivar")->assertRedirect();
        $derived = $this->latestSynthesis($this->personal);
        $this->assertNotSame($report->id, $derived->id);
        $this->assertNothingInClear($derived);
    }

    #[Test]
    public function a_class_report_is_sealed_the_same_way_and_a_legacy_one_still_reads(): void
    {
        // Desde a cifra dos relatórios (§10.21) todos os tipos se guardam cifrados.
        $report = $this->inTenant($this->personal, fn (): Report => Report::factory()->finalized(['sections' => [['key' => 'k', 'body' => 'TEXTO-DE-TURMA-EM-CLARO']]])->create([
            'class_id' => $this->class->id,
            'created_by' => $this->author->id,
        ]));
        $section = $this->inTenant($this->personal, function () use ($report): ReportSection {
            $section = new ReportSection;
            $section->forceFill([
                'report_id' => $report->id, 'key' => 'summary', 'heading' => 'Síntese', 'position' => 1,
                'body' => 'CORPO-DE-TURMA', 'generated_body' => 'CORPO-DE-TURMA', 'data' => ['tables' => ['X']],
            ])->save();

            return $section;
        });

        $row = DB::table('report_sections')->where('id', $section->id)->first();
        $this->assertNotNull($row);
        $this->assertStringStartsWith(SealedReportContent::PREFIX, (string) $row->body);
        $this->assertTrue(SealedReportContent::isSealedJson($row->data));
        $this->assertTrue(SealedReportContent::isSealedJson(DB::table('reports')->where('id', $report->id)->value('document')));
        $this->assertTrue(Report::withoutGlobalScope('organization')->findOrFail($report->id)->isIntact());

        // A forma antiga, em claro, continua a ler-se.
        DB::table('report_sections')->where('id', $section->id)->update(['body' => 'CORPO-ANTIGO', 'data' => json_encode(['tables' => ['Y']])]);
        $legacy = ReportSection::withoutGlobalScope('organization')->findOrFail($section->id);
        $this->assertSame('CORPO-ANTIGO', $legacy->body);
        $this->assertSame(['tables' => ['Y']], $legacy->data);
    }
}
