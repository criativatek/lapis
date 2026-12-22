<?php

namespace Tests\Feature\Reports;

use App\Domain\Reporting\SectionKey;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\ReportStatus;
use App\Models\ReportTemplate;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Reporting\ReportContentSealing;
use App\Support\Reporting\SealedReportContent;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A CIFRA DOS RELATÓRIOS (docs/domain-model.md §10.21). Todos os tipos guardam o conteúdo
 * cifrado — `reports.document`, `.teacher_input`, `report_sections.body`, `.generated_body`
 * e `.data` —, e uma linha antiga, em claro, continua a funcionar em todos os sítios que
 * leem relatórios: o ecrã, a edição, a regeneração, a finalização, o PDF e o Word, a
 * comparação com o relatório de origem, a derivação, «Guardar como modelo» e a lista.
 *
 * A prova da cifra é a consulta crua à tabela, sem o modelo; a prova da tolerância é
 * devolver as linhas a claro (`lapis:reports-unseal`, ou uma escrita crua) e usar tudo.
 * Corre em SQLite e em MySQL (as colunas JSON continuam a guardar JSON válido).
 */
class ReportEncryptionAtRestTest extends TestCase
{
    use RefreshDatabase;

    private const SECTION_MARKER = 'TEXTO-DA-TURMA-CIFRA';

    private const OBSERVATION_MARKER = 'OBSERVACAO-DA-TURMA-CIFRA';

    private const STUDENT_NOTE_MARKER = 'NOTA-SOBRE-ALUNO-CIFRA';

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        // Dados criados com o relógio fixo, antes do avanço mais abaixo: com o relógio
        // real, o created_at ficaria no futuro quando a data real passasse a do avanço.
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->organization = $this->teacher->personalOrganization();

        $this->travelTo(Carbon::parse('2027-06-30 12:00:00'));

        $this->seed(EntitlementsSeeder::class);
        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->organization->id],
            [
                'plan_id' => Plan::where('key', 'pro')->firstOrFail()->id,
                'status' => SubscriptionStatus::Active,
                'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
                'ends_at' => null,
            ],
        );
        app(Entitlements::class)->flush();
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    /** Um relatório de turma com texto do professor numa secção e na caracterização. */
    private function writtenReport(): Report
    {
        $class = $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
        $period = $this->asTenant(fn () => $class->academicYear->periods()->where('sequence', 1)->firstOrFail());
        $enrollment = $this->asTenant(fn (): Enrollment => Enrollment::query()->where('class_id', $class->id)->orderBy('id')->firstOrFail());

        $this->actingAs($this->teacher)->post('/reports', [
            'type' => 'class',
            'class_id' => $class->id,
            'academic_period_id' => $period->id,
        ])->assertRedirect();

        $report = $this->asTenant(fn (): Report => Report::query()->latest('id')->firstOrFail());

        $this->actingAs($this->teacher)->put("/reports/{$report->ulid}", [
            'teacher_input' => [
                'observation' => self::OBSERVATION_MARKER,
                'students_requiring_attention' => [['enrollment_id' => $enrollment->id, 'note' => self::STUDENT_NOTE_MARKER]],
            ],
        ])->assertRedirect();

        $section = $this->section($report, SectionKey::OverallAssessment);
        $this->actingAs($this->teacher)
            ->put("/reports/{$report->ulid}/seccoes/{$section->ulid}", ['body' => self::SECTION_MARKER])
            ->assertRedirect();

        return $this->asTenant(fn (): Report => $report->fresh(['sections']) ?? $report);
    }

    private function section(Report $report, SectionKey $key): ReportSection
    {
        return $this->asTenant(fn (): ReportSection => $report->sections()->where('key', $key->value)->firstOrFail());
    }

    /** As linhas cruas do relatório, como a base de dados as guarda. */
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

        foreach ([self::SECTION_MARKER, self::OBSERVATION_MARKER, self::STUDENT_NOTE_MARKER] as $marker) {
            $this->assertStringNotContainsString($marker, $raw, "{$marker} ficou em claro na base de dados.");
        }
    }

    private function unsealEverything(): void
    {
        app(ReportContentSealing::class)->unseal(includeSyntheses: true);
    }

    #[Test]
    public function a_class_report_is_stored_encrypted_and_reads_in_clear(): void
    {
        $report = $this->writtenReport();

        $this->assertNothingInClear($report);

        // Pelo modelo, tudo em claro.
        $this->assertSame(self::OBSERVATION_MARKER, $report->input('observation'));
        $this->assertSame(self::STUDENT_NOTE_MARKER, data_get($report->teacher_input, 'students_requiring_attention.0.note'));
        $this->assertSame(self::SECTION_MARKER, $this->section($report, SectionKey::OverallAssessment)->body);

        $raw = DB::table('reports')->where('id', $report->id)->first();
        $this->assertNotNull($raw);
        $this->assertTrue(SealedReportContent::isSealedJson($raw->teacher_input));

        // Cada secção com conteúdo: texto cifrado; as tabelas de factos, uma string JSON cifrada.
        foreach (DB::table('report_sections')->where('report_id', $report->id)->get() as $row) {
            foreach (['body', 'generated_body'] as $column) {
                if ($row->{$column} !== null && $row->{$column} !== '') {
                    $this->assertStringStartsWith(SealedReportContent::PREFIX, (string) $row->{$column}, "{$row->key}.{$column}");
                }
            }

            if ($row->data !== null) {
                $this->assertTrue(SealedReportContent::isSealedJson($row->data), "{$row->key}.data");
            }
        }

        // Finalizado: o documento congelado guarda-se cifrado, e o hash prova o texto em claro.
        $this->actingAs($this->teacher)->post("/reports/{$report->ulid}/finalizar")->assertRedirect();
        $finalized = $this->asTenant(fn (): Report => Report::query()->findOrFail($report->id));

        $this->assertTrue($finalized->isFinalized());
        $this->assertTrue($finalized->isIntact());
        $this->assertSame(Report::hashFor((array) $finalized->document), $finalized->document_hash);
        $this->assertStringContainsString(self::SECTION_MARKER, (string) json_encode($finalized->document, JSON_UNESCAPED_UNICODE));
        $this->assertTrue(SealedReportContent::isSealedJson(DB::table('reports')->where('id', $report->id)->value('document')));
        $this->assertNothingInClear($finalized);

        // Mudar o título (o único campo editável depois de finalizar) não toca no documento.
        $before = DB::table('reports')->where('id', $report->id)->value('document');
        $this->asTenant(fn () => $finalized->forceFill(['title' => 'Outro título'])->save());
        $this->assertSame($before, DB::table('reports')->where('id', $report->id)->value('document'));
    }

    #[Test]
    public function writing_the_same_text_again_keeps_the_stored_form(): void
    {
        $report = $this->writtenReport();
        $section = $this->section($report, SectionKey::OverallAssessment);
        $before = DB::table('report_sections')->where('id', $section->id)->first();
        $teacherInput = DB::table('reports')->where('id', $report->id)->value('teacher_input');

        // A mesma frase: nem a cifra nem a linha mudam (a cifra tem um vetor aleatório).
        $this->asTenant(function () use ($section, $report): void {
            $section->body = self::SECTION_MARKER;
            $this->assertFalse($section->isDirty('body'));
            $report->teacher_input = $report->teacher_input;
            $this->assertFalse($report->isDirty('teacher_input'));
        });

        // Regenerar não reescreve o que não mudou.
        $this->actingAs($this->teacher)->post("/reports/{$report->ulid}/gerar")->assertRedirect();

        $after = DB::table('report_sections')->where('id', $section->id)->first();
        $this->assertNotNull($before);
        $this->assertNotNull($after);
        $this->assertSame($before->body, $after->body);
        $this->assertSame($before->generated_body, $after->generated_body);
        $this->assertSame($teacherInput, DB::table('reports')->where('id', $report->id)->value('teacher_input'));
    }

    #[Test]
    public function a_legacy_draft_in_plaintext_works_everywhere_and_is_sealed_on_its_next_write(): void
    {
        $report = $this->writtenReport();
        $this->unsealEverything();

        $raw = $this->rawRows($report);
        $this->assertStringContainsString(self::SECTION_MARKER, $raw);
        $this->assertStringContainsString(self::OBSERVATION_MARKER, $raw);
        $this->assertStringNotContainsString(SealedReportContent::PREFIX, $raw);

        // O ecrã lê-o em claro.
        $this->actingAs($this->teacher)->get("/reports/{$report->ulid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('reports/Show')
                ->where('sections', fn ($sections) => collect($sections)->contains(fn ($section) => $section['body'] === self::SECTION_MARKER)));

        // PDF e Word de um rascunho antigo.
        $this->actingAs($this->teacher)->get("/reports/{$report->ulid}/pdf")->assertOk();
        $this->actingAs($this->teacher)->get("/reports/{$report->ulid}/word")->assertOk();

        // A lista.
        $this->actingAs($this->teacher)->get('/reports')->assertOk();

        // «Guardar como modelo» (só a estrutura).
        $this->actingAs($this->teacher)->post("/reports/{$report->ulid}/guardar-modelo", ['kind' => 'personal', 'name' => 'Modelo da turma'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, $this->asTenant(fn (): int => ReportTemplate::query()->where('name', 'Modelo da turma')->count()));

        // A caracterização antiga lê-se e acrescenta-se: a escrita cifra-a, sem perder nada.
        $this->actingAs($this->teacher)->put("/reports/{$report->ulid}", ['teacher_input' => ['final_note' => 'NOTA-FINAL-CIFRA']])->assertRedirect();
        $fresh = $this->asTenant(fn (): Report => Report::query()->findOrFail($report->id));
        $this->assertSame(self::OBSERVATION_MARKER, $fresh->input('observation'));
        $this->assertSame('NOTA-FINAL-CIFRA', $fresh->input('final_note'));
        $this->assertTrue(SealedReportContent::isSealedJson(DB::table('reports')->where('id', $report->id)->value('teacher_input')));

        // Regenerar uma secção antiga: a secção editada fica, e passa a cifrada.
        $section = $this->section($report, SectionKey::OverallAssessment);
        $this->actingAs($this->teacher)->post("/reports/{$report->ulid}/gerar")->assertRedirect();
        $this->assertSame(self::SECTION_MARKER, $this->section($report, SectionKey::OverallAssessment)->body);
        $this->assertStringStartsWith(SealedReportContent::PREFIX, (string) DB::table('report_sections')->where('id', $section->id)->value('body'));

        // Finalizar a partir de secções antigas: o documento sai em claro pelo modelo, cifrado na tabela.
        $this->unsealEverything();
        $this->actingAs($this->teacher)->post("/reports/{$report->ulid}/finalizar")->assertRedirect();
        $finalized = $this->asTenant(fn (): Report => Report::query()->findOrFail($report->id));
        $this->assertTrue($finalized->isIntact());
        $this->assertStringContainsString(self::SECTION_MARKER, (string) json_encode($finalized->document, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString(self::SECTION_MARKER, (string) DB::table('reports')->where('id', $report->id)->value('document'));
        $this->assertTrue(SealedReportContent::isSealedJson(DB::table('reports')->where('id', $report->id)->value('document')));

        // O que a finalização não reescreve (a caracterização, as linhas das secções) fica
        // como estava até à próxima escrita — ou até `lapis:reports-seal`.
        $this->artisan('lapis:reports-seal')->assertSuccessful();
        $this->assertNothingInClear($finalized);
        $this->assertTrue($this->asTenant(fn (): bool => Report::query()->findOrFail($report->id)->isIntact()));
    }

    /**
     * Em claro, a coluna JSON do MySQL devolve as chaves por outra ordem: um relatório
     * intacto tem de continuar a dizê-lo, e um alterado tem de se notar. A ordem trocada é
     * escrita aqui à mão para o caso valer em qualquer motor.
     */
    #[Test]
    public function the_integrity_check_ignores_key_order_and_still_notices_a_changed_value(): void
    {
        $report = $this->writtenReport();
        $this->actingAs($this->teacher)->post("/reports/{$report->ulid}/finalizar")->assertRedirect();
        $this->unsealEverything();

        $intact = fn (): bool => $this->asTenant(fn (): bool => Report::query()->findOrFail($report->id)->isIntact());
        $store = fn (array $document): int => DB::table('reports')->where('id', $report->id)->update(['document' => json_encode($document)]);
        $document = $this->asTenant(fn (): array => (array) Report::query()->findOrFail($report->id)->document);

        $this->assertTrue($intact(), 'Tal como ficou na base de dados.');

        krsort($document);
        $store($document);
        $this->assertTrue($intact(), 'A ordem das chaves não é conteúdo.');

        $document['sections'][0]['body'] = 'Texto trocado por fora.';
        $store($document);
        $this->assertFalse($intact());
    }

    #[Test]
    public function a_legacy_finalized_report_in_plaintext_opens_exports_and_derives(): void
    {
        $report = $this->writtenReport();
        $this->actingAs($this->teacher)->post("/reports/{$report->ulid}/finalizar")->assertRedirect();
        $this->unsealEverything();

        $this->assertStringContainsString(self::SECTION_MARKER, (string) DB::table('reports')->where('id', $report->id)->value('document'));

        $legacy = $this->asTenant(fn (): Report => Report::query()->findOrFail($report->id));
        $this->assertSame(ReportStatus::Finalized, $legacy->status);
        $this->assertTrue($legacy->isIntact(), 'O hash é sobre o documento em claro: devolver a claro não o muda.');

        $this->actingAs($this->teacher)->get("/reports/{$report->ulid}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('reports/Show')
                ->where('sections', fn ($sections) => collect($sections)->contains(fn ($section) => $section['body'] === self::SECTION_MARKER)));
        $this->actingAs($this->teacher)->get("/reports/{$report->ulid}/pdf")->assertOk();
        $this->actingAs($this->teacher)->get("/reports/{$report->ulid}/word")->assertOk();

        // Mudar o título de um finalizado antigo: o documento antigo fica exatamente como estava.
        $before = DB::table('reports')->where('id', $report->id)->value('document');
        $this->asTenant(fn () => $legacy->forceFill(['title' => 'Título corrigido'])->save());
        $this->assertSame($before, DB::table('reports')->where('id', $report->id)->value('document'));

        // Derivar: o rascunho novo parte do texto antigo, e guarda-se cifrado; a página do
        // derivado compara-se com o antigo (a comparação lê a origem em claro).
        $this->actingAs($this->teacher)->post("/reports/{$report->ulid}/derivar")->assertRedirect();
        $derived = $this->asTenant(fn (): Report => Report::query()->latest('id')->firstOrFail());
        $this->assertNotSame($report->id, $derived->id);
        $this->assertSame($report->id, $derived->based_on_report_id);
        $this->assertSame(self::SECTION_MARKER, $this->section($derived, SectionKey::OverallAssessment)->body);
        $this->assertNothingInClear($derived);
        $this->actingAs($this->teacher)->get("/reports/{$derived->ulid}")->assertOk();
    }

    #[Test]
    public function a_row_written_in_plaintext_straight_into_the_table_still_reads(): void
    {
        $report = $this->writtenReport();
        $section = $this->section($report, SectionKey::OverallAssessment);

        // A forma de sempre, escrita à mão: texto, JSON de um objeto, JSON de uma caracterização.
        DB::table('report_sections')->where('id', $section->id)->update([
            'body' => 'CORPO-ANTIGO', 'generated_body' => 'CORPO-ANTIGO', 'data' => json_encode(['tables' => ['X']]),
        ]);
        DB::table('reports')->where('id', $report->id)->update(['teacher_input' => json_encode(['observation' => 'OBS-ANTIGA'])]);

        $this->asTenant(function () use ($section, $report): void {
            $fresh = ReportSection::query()->findOrFail($section->id);
            $this->assertSame('CORPO-ANTIGO', $fresh->body);
            $this->assertSame(['tables' => ['X']], $fresh->data);
            $this->assertSame('OBS-ANTIGA', Report::query()->findOrFail($report->id)->input('observation'));

            // Gravar a secção por outra razão (a inclusão) cifra o que estava em claro.
            $fresh->update(['included' => false]);
        });

        $row = DB::table('report_sections')->where('id', $section->id)->first();
        $this->assertNotNull($row);
        $this->assertStringStartsWith(SealedReportContent::PREFIX, (string) $row->body);
        $this->assertTrue(SealedReportContent::isSealedJson($row->data));
        $this->assertSame(['tables' => ['X']], $this->asTenant(fn () => ReportSection::query()->findOrFail($section->id)->data));
    }
}
