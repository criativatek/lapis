<?php

namespace Tests\Feature\Console;

use App\Models\Organization;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Reporting\SealedReportContent;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSynthesisFixtures;
use Tests\TestCase;

/**
 * `lapis:reports-seal` e `lapis:reports-unseal` (docs/domain-model.md §10.20): cifrar as
 * linhas antigas que ainda estão em claro, e devolvê-las a claro antes de repor uma versão
 * que não lê a forma cifrada. Idempotentes, por blocos, `--dry-run` só conta, NUNCA
 * mostram conteúdo — e o hash de um documento finalizado continua a provar o texto depois
 * de cifrar → decifrar → cifrar.
 */
class ReportsSealCommandsTest extends TestCase
{
    use BuildsSynthesisFixtures;
    use RefreshDatabase;

    private const MARKERS = ['DOCUMENTO-DE-TURMA-CIFRA', 'CARACTERIZACAO-CIFRA', 'SECCAO-DE-TURMA-CIFRA', 'OBS-DA-SINTESE-CIFRA'];

    private User $author;

    private Organization $personal;

    private Report $classReport;

    private ReportSection $classSection;

    private Report $synthesis;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        [$this->author, $this->personal] = $this->personalAccount('Professora Fictícia Comandos');
        $class = $this->makeClass($this->personal, '8.º B', [$this->author->id => 'owner']);
        $student = $this->enrolled($this->personal, $class, 'Aluno Fictício', number: 3);
        $accompaniment = $this->accompany($this->personal, $student, $this->author, $this->author);
        $support = $this->support($this->author, $this->personal);
        $this->join($this->personal, $support, $student);
        $this->sessionRow($this->personal, $this->author, $support->id, $student, '2026-10-06', [], ['presence' => 'present', 'observation' => 'OBS-DA-SINTESE-CIFRA']);

        $this->classReport = $this->classReportOn($class);
        $this->classSection = $this->inTenant($this->personal, function (): ReportSection {
            $section = new ReportSection;
            $section->forceFill([
                'report_id' => $this->classReport->id, 'key' => 'overall_assessment', 'heading' => 'Apreciação global', 'position' => 10,
                'body' => 'SECCAO-DE-TURMA-CIFRA', 'generated_body' => 'SECCAO-DE-TURMA-CIFRA', 'data' => ['tables' => ['SECCAO-DE-TURMA-CIFRA']],
            ])->save();

            return $section;
        });

        $this->synthesis = $this->synthesisBy($this->author, $this->personal, $student);
        $this->actAs($this->author, $this->personal)->post("/acompanhamento/sinteses/{$this->synthesis->ulid}/finalizar")->assertRedirect();
    }

    private function classReportOn(SchoolClass $class): Report
    {
        return $this->inTenant($this->personal, fn (): Report => Report::factory()->recycle($this->personal)
            ->finalized(['version' => 1, 'sections' => [['key' => 'overall_assessment', 'body' => 'DOCUMENTO-DE-TURMA-CIFRA']]])
            ->create([
                'class_id' => $class->id,
                'created_by' => $this->author->id,
                'teacher_input' => ['observation' => 'CARACTERIZACAO-CIFRA'],
            ]));
    }

    private function rawTables(): string
    {
        return (string) json_encode([DB::table('reports')->get(), DB::table('report_sections')->get()], JSON_UNESCAPED_UNICODE);
    }

    private function rawOfClassReport(): string
    {
        return (string) json_encode([
            DB::table('reports')->where('id', $this->classReport->id)->get(),
            DB::table('report_sections')->where('report_id', $this->classReport->id)->get(),
        ], JSON_UNESCAPED_UNICODE);
    }

    private function rawOfSynthesis(): string
    {
        return (string) json_encode([
            DB::table('reports')->where('id', $this->synthesis->id)->get(),
            DB::table('report_sections')->where('report_id', $this->synthesis->id)->get(),
        ], JSON_UNESCAPED_UNICODE);
    }

    /** O que o comando escreveu no ecrã, e a prova de que não leva conteúdo. */
    private function runQuietly(string $command, array $parameters = []): string
    {
        $exit = Artisan::call($command, $parameters);
        $output = Artisan::output();

        foreach ([...self::MARKERS, 'Aluno Fictício', SealedReportContent::PREFIX] as $marker) {
            $this->assertStringNotContainsString($marker, $output, "O comando mostrou {$marker}.");
        }

        $this->assertContains($exit, [0, 1]);

        return $output;
    }

    private function assertIntact(): void
    {
        $this->inTenant($this->personal, function (): void {
            foreach ([$this->classReport->id, $this->synthesis->id] as $id) {
                $report = Report::query()->findOrFail($id);
                $this->assertTrue($report->isIntact(), "O relatório {$id} deixou de estar íntegro.");
                $this->assertSame(Report::hashFor((array) $report->document), $report->document_hash);
            }

            $this->assertSame('CARACTERIZACAO-CIFRA', Report::query()->findOrFail($this->classReport->id)->input('observation'));
            $section = ReportSection::query()->findOrFail($this->classSection->id);
            $this->assertSame('SECCAO-DE-TURMA-CIFRA', $section->body);
            $this->assertSame(['tables' => ['SECCAO-DE-TURMA-CIFRA']], $section->data);
        });
    }

    #[Test]
    public function new_rows_are_already_sealed_and_sealing_again_changes_nothing(): void
    {
        foreach (self::MARKERS as $marker) {
            $this->assertStringNotContainsString($marker, $this->rawTables(), $marker);
        }

        $before = $this->rawTables();
        $output = $this->runQuietly('lapis:reports-seal');

        $this->assertStringContainsString('linhas cifradas: 0', $output);
        $this->assertSame($before, $this->rawTables());
    }

    #[Test]
    public function unseal_returns_the_class_reports_to_plaintext_and_leaves_the_syntheses_sealed(): void
    {
        $output = $this->runQuietly('lapis:reports-unseal');

        $this->assertStringContainsString('deixadas cifradas', $output);
        $this->assertStringContainsString('DOCUMENTO-DE-TURMA-CIFRA', $this->rawOfClassReport());
        $this->assertStringContainsString('CARACTERIZACAO-CIFRA', $this->rawOfClassReport());
        $this->assertStringContainsString('SECCAO-DE-TURMA-CIFRA', $this->rawOfClassReport());
        $this->assertStringNotContainsString(SealedReportContent::PREFIX, $this->rawOfClassReport());
        $this->assertStringNotContainsString('OBS-DA-SINTESE-CIFRA', $this->rawOfSynthesis());
        $this->assertIntact();

        // Idempotente: uma segunda vez não muda nada.
        $before = $this->rawTables();
        $this->assertStringContainsString('linhas devolvidas a claro: 0', $this->runQuietly('lapis:reports-unseal'));
        $this->assertSame($before, $this->rawTables());

        // Com `--include-syntheses`, também as sínteses.
        $this->runQuietly('lapis:reports-unseal', ['--include-syntheses' => true]);
        $this->assertStringContainsString('OBS-DA-SINTESE-CIFRA', $this->rawOfSynthesis());
        $this->assertStringNotContainsString(SealedReportContent::PREFIX, $this->rawTables());
        $this->assertIntact();
    }

    #[Test]
    public function the_dry_run_only_counts(): void
    {
        $this->runQuietly('lapis:reports-unseal', ['--include-syntheses' => true]);
        $plain = $this->rawTables();

        $output = $this->runQuietly('lapis:reports-seal', ['--dry-run' => true]);

        $this->assertStringContainsString('simulação', $output);
        $this->assertMatchesRegularExpression('/reports: linhas lidas: 2; linhas a cifrar: 2/', $output);
        $this->assertSame($plain, $this->rawTables(), 'Um --dry-run escreveu na base de dados.');

        $output = $this->runQuietly('lapis:reports-unseal', ['--dry-run' => true]);
        $this->assertStringContainsString('linhas a devolver a claro: 0', $output);
    }

    #[Test]
    public function seal_unseal_seal_keeps_every_document_intact_and_the_last_seal_is_complete(): void
    {
        $documentBefore = $this->inTenant($this->personal, fn () => Report::query()->findOrFail($this->classReport->id)->document);
        $hashes = DB::table('reports')->orderBy('id')->pluck('document_hash', 'id')->all();

        $this->runQuietly('lapis:reports-unseal', ['--include-syntheses' => true]);
        $this->assertIntact();

        $output = $this->runQuietly('lapis:reports-seal', ['--chunk' => 1]);
        $this->assertMatchesRegularExpression('/reports: linhas lidas: 2; linhas cifradas: 2/', $output);
        $this->assertIntact();

        foreach (self::MARKERS as $marker) {
            $this->assertStringNotContainsString($marker, $this->rawTables(), $marker);
        }

        $this->assertSame($hashes, DB::table('reports')->orderBy('id')->pluck('document_hash', 'id')->all(), 'Os hashes nunca mudam.');
        $this->assertSame($documentBefore, $this->inTenant($this->personal, fn () => Report::query()->findOrFail($this->classReport->id)->document));

        // Idempotente.
        $before = $this->rawTables();
        $this->assertStringContainsString('linhas cifradas: 0', $this->runQuietly('lapis:reports-seal'));
        $this->assertSame($before, $this->rawTables());

        // E a síntese continua a abrir-se e a exportar-se.
        $this->actAs($this->author, $this->personal)->get("/acompanhamento/sinteses/{$this->synthesis->ulid}")->assertOk();
        $this->actAs($this->author, $this->personal)->get("/acompanhamento/sinteses/{$this->synthesis->ulid}/pdf")->assertOk();
    }

    #[Test]
    public function a_value_sealed_with_another_key_is_never_rewritten(): void
    {
        $foreign = SealedReportContent::PREFIX.(new Encrypter(random_bytes(32), 'aes-256-cbc'))->encryptString('DE-OUTRA-CHAVE');
        DB::table('report_sections')->where('id', $this->classSection->id)->update(['body' => $foreign]);

        $output = $this->runQuietly('lapis:reports-unseal');

        $this->assertStringContainsString('ilegíveis: 1', $output);
        $this->assertSame(1, Artisan::call('lapis:reports-unseal'));
        $this->assertSame($foreign, DB::table('report_sections')->where('id', $this->classSection->id)->value('body'));
    }
}
