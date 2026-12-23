<?php

namespace Tests\Feature\Reports;

use App\Domain\Reporting\SectionCatalogue;
use App\Domain\Reporting\SectionKey;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\ReportStatus;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Assessment\BuildClassStatistics;
use App\Services\Assessment\BuildClassSynopsis;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Reporting\Export\SectionTables;
use App\Services\Reporting\Narrative\Phrase;
use App\Services\Reporting\Source\ClassReportSource;
use App\Services\Reporting\Source\StudentReportSource;
use App\Support\Hashing\CanonicalPayload;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;
use ZipArchive;

/**
 * A avaliação contínua que o final do ano congelou chega ao relatório (E08 + M5).
 *
 * O relógio fixa-se ANTES de qualquer dado; o momento «final do ano» cria-se pelo fluxo real
 * (guardar a Pauta do último período com o título do ano). Só o que simula um registo
 * adulterado ou antigo se reescreve por SQL. Os alunos são os fictícios da demonstração.
 */
class YearEndReportTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-04 09:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test', 'name' => 'Ana Martins']);
        $this->seed(DemoDataSeeder::class);
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    private function as(): static
    {
        return $this->actingAs($this->teacher)->withSession(['organization_id' => $this->teacher->personalOrganization()->id]);
    }

    private function schoolClass(): SchoolClass
    {
        return $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    /** O momento «final do ano», criado ao guardar a Pauta do 2.º período com o título do ano. */
    private function yearFinal(): AssessmentMoment
    {
        $this->travelTo(Carbon::parse('2027-06-20 10:00:00'));

        $class = $this->schoolClass();
        $period = $this->asTenant(fn () => $class->academicYear->periods()->where('sequence', 2)->firstOrFail());
        $title = $this->asTenant(fn (): string => app(CaptureEvaluationSheet::class)->yearFinalTitle($class->academicYear));

        $this->as()->post("/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}/guardar", [
            'moment_label' => $title,
            'effective_at' => '2027-06-16',
            'scope' => 'period',
            'consolidate_also' => true,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return $this->latestYearFinal();
    }

    private function latestYearFinal(): AssessmentMoment
    {
        return $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()
            ->where('kind', AssessmentMomentKind::YearFinal)->orderByDesc('id')->firstOrFail());
    }

    private function fresh(AssessmentMoment $moment): AssessmentMoment
    {
        return $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->findOrFail($moment->id));
    }

    /** @param  array<string, mixed>  $extra */
    private function reportOn(AssessmentMoment $moment, array $sections, string $type = 'class', array $extra = []): Report
    {
        $this->as()->post('/reports', [
            'type' => $type,
            'class_id' => $this->schoolClass()->id,
            'moment' => $moment->ulid,
            'sections' => $sections,
            ...$extra,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return $this->asTenant(fn (): Report => Report::query()->latest('id')->firstOrFail());
    }

    private function classReport(AssessmentMoment $moment): Report
    {
        return $this->reportOn($moment, ['year_end_continuous', 'year_end_students'], 'class', ['name_students' => true]);
    }

    private function section(Report $report, SectionKey $key): ReportSection
    {
        return $this->asTenant(fn (): ReportSection => ReportSection::query()
            ->where('report_id', $report->id)->where('key', $key->value)->firstOrFail());
    }

    /**
     * @return list<array{caption: string|null, headers: list<string>, rows: list<list<string>>}>
     */
    private function tables(Report $report, SectionKey $key): array
    {
        return (array) ($this->section($report, $key)->data['tables'] ?? []);
    }

    private function table(Report $report, SectionKey $key, string $caption): array
    {
        foreach ($this->tables($report, $key) as $table) {
            if ($table['caption'] === $caption) {
                return $table;
            }
        }

        $this->fail("Sem a tabela «{$caption}».");
    }

    /** @return list<string> */
    private function cells(Report $report, SectionKey $key): array
    {
        return collect($this->tables($report, $key))->flatMap(fn (array $table) => collect($table['rows'])->flatten())->all();
    }

    /** Reescreve a síntese como um registo antigo ou adulterado, com ou sem selo novo. */
    private function rewriteSynthesis(AssessmentMoment $moment, callable $change, bool $reseal): void
    {
        $synthesis = $change($moment->synthesis);

        DB::table('assessment_moments')->where('id', $moment->id)->update([
            'synthesis' => json_encode($synthesis),
            'synthesis_hash' => $reseal ? CanonicalPayload::hash($synthesis) : $moment->synthesis_hash,
        ]);
    }

    private function enrollmentOf(string $name): int
    {
        return (int) collect($this->latestYearFinal()->synthesis['students'])->firstWhere('name', $name)['enrollment_id'];
    }

    private function correctAScore(): void
    {
        $this->asTenant(fn (): int => StudentItemScore::query()->where('result_state', 'assessed')->orderBy('id')->firstOrFail()->update(['points_earned' => 0]));
    }

    private function rectify(AssessmentMoment $moment): AssessmentMoment
    {
        $class = $this->schoolClass();
        $this->correctAScore();

        $this->as()->post("/classes/{$class->ulid}/momentos/{$moment->ulid}/retificar", ['reason' => 'Corrigi um lançamento.'])
            ->assertSessionHasNoErrors();

        return $this->latestYearFinal();
    }

    // ------------------------------------------------------------ os factos

    #[Test]
    public function the_class_facts_mirror_the_frozen_synthesis_exactly_and_never_call_the_engine(): void
    {
        $moment = $this->yearFinal();

        $statistics = Mockery::mock(BuildClassStatistics::class);
        $statistics->shouldReceive('for')->never();
        $synopsis = Mockery::mock(BuildClassSynopsis::class);
        $synopsis->shouldReceive('for')->never();
        $this->app->instance(BuildClassStatistics::class, $statistics);
        $this->app->instance(BuildClassSynopsis::class, $synopsis);

        $report = $this->classReport($moment);
        $this->as()->get("/reports/{$report->ulid}")->assertOk();
        $this->as()->post("/reports/{$report->ulid}/gerar")->assertRedirect();

        $facts = $this->asTenant(fn (): array => app(ClassReportSource::class)->factsFor($report->fresh()));
        $yearEnd = $facts['year_end'];

        $this->assertTrue($yearEnd['available']);
        $this->assertSame($moment->synthesis['students'], $yearEnd['students']);
        $this->assertSame($moment->synthesis['units'], $yearEnd['provenance']['units']);
        $this->assertSame($moment->synthesis['domains'], $yearEnd['provenance']['domains']);
        $this->assertSame($moment->label, $yearEnd['provenance']['label']);
        $this->assertSame(1, $yearEnd['provenance']['version']);
        $this->assertSame(substr($moment->synthesis_hash, 0, 12), $yearEnd['provenance']['hash_prefix']);
        $this->assertNull($yearEnd['original']);
    }

    #[Test]
    public function the_student_report_inherits_the_same_year_end_facts(): void
    {
        $moment = $this->yearFinal();
        $enrollmentId = $this->enrollmentOf('Carolina Nunes');
        $report = $this->reportOn($moment, ['student_year_end'], 'student', ['enrollment_id' => $enrollmentId]);

        $facts = $this->asTenant(fn (): array => app(StudentReportSource::class)->factsFor($report->fresh()));

        $this->assertSame($moment->synthesis['students'], $facts['year_end']['students']);
    }

    // ------------------------------------------------- as secções e a exportação

    #[Test]
    public function the_sections_are_composed_with_tables_and_the_exports_carry_them(): void
    {
        $moment = $this->yearFinal();
        $report = $this->classReport($moment);
        $carolina = collect($moment->synthesis['students'])->firstWhere('name', 'Carolina Nunes');

        $overview = $this->section($report, SectionKey::YearEndContinuous);
        // A versão e a data abrem a secção; o indicador vem logo a seguir e o método fica numa nota, no fim.
        $this->assertStringStartsWith('A turma tem 6 alunos; no encerramento do ano letivo (16/06/2027), 6 tinham avaliação contínua anual registada.', (string) $overview->body);
        $this->assertStringEndsWith('Não é a média das classificações finais.', (string) $overview->body);
        $this->assertStringContainsString('Os semestres não tinham pesos definidos.', (string) $overview->body);
        // Sem pesos declarados e sem decisões confirmadas, só o indicador anual e os domínios (com cobertura) são tabela.
        $this->assertSame(['Indicador anual da turma', 'Avaliação contínua anual por domínio (de 6 alunos com avaliação contínua anual)'], array_column($this->tables($report, SectionKey::YearEndContinuous), 'caption'));
        $this->assertSame(['Domínio', 'Média da avaliação contínua', 'Alunos com resultado', 'Sem resultado'], $this->table($report, SectionKey::YearEndContinuous, 'Avaliação contínua anual por domínio (de 6 alunos com avaliação contínua anual)')['headers']);

        $perStudent = $this->table($report, SectionKey::YearEndStudents, 'Por aluno');
        $this->assertSame(['N.º', 'Nome', 'Avaliação contínua', 'Proposta', 'Classificação no encerramento', 'Notas'], $perStudent['headers']);
        $row = collect($perStudent['rows'])->firstWhere(1, 'Carolina Nunes');
        $this->assertNotNull($row);
        $this->assertSame(Phrase::percentage($carolina['value']) ?? 'Sem resultado', $row[2]);

        $byDomain = $this->table($report, SectionKey::YearEndStudents, 'Por domínio');
        $this->assertSame(['N.º', 'Nome', ...array_column($moment->synthesis['domains'], 'name')], $byDomain['headers']);

        // O ecrã, o PDF e o Word leem as mesmas linhas.
        foreach ([SectionKey::YearEndContinuous, SectionKey::YearEndStudents] as $key) {
            $section = $this->section($report, $key);
            $this->assertSame($this->tables($report, $key), SectionTables::for($key->value, $section->data));
        }

        $this->as()->get("/reports/{$report->ulid}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $word = $this->as()->get("/reports/{$report->ulid}/word");
        $word->assertOk();
        $bytes = $word->baseResponse instanceof StreamedResponse ? $word->streamedContent() : (string) $word->getContent();
        $path = tempnam(sys_get_temp_dir(), 'lapis-yearend-');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        @unlink($path);

        $this->assertStringContainsString('Carolina Nunes', $xml);
        $this->assertStringContainsString('Classificação no encerramento', $xml);
    }

    #[Test]
    public function a_tampered_synthesis_is_reported_as_unverifiable_and_shows_no_values(): void
    {
        $moment = $this->yearFinal();
        $this->rewriteSynthesis($moment, function (array $synthesis): array {
            $synthesis['students'][0]['value'] = '99.0';

            return $synthesis;
        }, reseal: false);

        $report = $this->classReport($this->fresh($moment));

        foreach ([SectionKey::YearEndContinuous, SectionKey::YearEndStudents] as $key) {
            $section = $this->section($report, $key);
            $this->assertSame('Não foi possível verificar a integridade dos dados da avaliação anual. A informação não é apresentada.', $section->body);
            $this->assertSame([], $this->tables($report, $key));
            $this->assertStringNotContainsString('99', (string) $section->body);
        }

        $facts = $this->asTenant(fn (): array => app(ClassReportSource::class)->factsFor($report->fresh()));
        $this->assertSame(['available' => false, 'reason' => 'not_intact'], $facts['year_end']);
    }

    #[Test]
    public function a_year_final_without_synthesis_says_it_was_not_recorded(): void
    {
        $moment = $this->yearFinal();
        DB::table('assessment_moments')->where('id', $moment->id)->update(['synthesis' => null, 'synthesis_hash' => null]);

        $report = $this->classReport($this->fresh($moment));

        $this->assertSame('A avaliação contínua anual não ficou registada no encerramento do ano letivo.', $this->section($report, SectionKey::YearEndContinuous)->body);
        $this->assertSame([], $this->tables($report, SectionKey::YearEndContinuous));
    }

    #[Test]
    public function a_rectified_moment_shows_the_differences_against_the_original_but_never_the_reason(): void
    {
        $original = $this->yearFinal();
        $rectified = $this->rectify($original);

        $this->assertSame(2, $rectified->version);

        $report = $this->classReport($rectified);
        $body = (string) $this->section($report, SectionKey::YearEndContinuous)->body;

        // Numa versão retificada, nada se diz «no encerramento» no passado: é a versão retificada, no presente.
        $this->assertStringContainsString('na versão retificada do encerramento do ano letivo (20/06/2027), 6 têm avaliação contínua anual registada.', $body);
        $this->assertStringContainsString('Nesta versão, nenhuma decisão do professor está confirmada', $body);
        $this->assertStringNotContainsString('No encerramento,', $body);
        $this->assertStringContainsString('Os semestres não têm pesos definidos.', $body);
        $this->assertStringContainsString('O registo do encerramento do ano letivo foi retificado (versão 2, de 20/06/2027).', $body);
        $this->assertStringNotContainsString('Corrigi um lançamento', $body);

        $original = $this->asTenant(fn (): array => app(ClassReportSource::class)->factsFor($report->fresh()))['year_end']['original'];
        $differences = $original['differences'];

        // O motivo livre da retificação não sai da leitura: é do histórico interno.
        $this->assertArrayNotHasKey('reason', $original);
        $this->assertStringNotContainsString('Corrigi um lançamento', json_encode($original, JSON_UNESCAPED_UNICODE));
        $this->assertSame(count($differences), $original['affected_count']);
        $this->assertNotEmpty($differences);

        $changes = $this->table($report, SectionKey::YearEndStudents, 'Alterações face à versão original');
        $this->assertSame(['N.º', 'Nome', 'Campo', 'Versão original', 'Esta versão'], $changes['headers']);
        $this->assertSame(array_sum(array_map(fn (array $difference): int => count($difference['changes']), $differences)), count($changes['rows']));

        // Uma mudança de nível diz-se pelo nível; o valor bruto da escala não a repete.
        foreach ($differences as $difference) {
            $fields = array_column($difference['changes'], 'field');
            if (in_array('level', $fields, true)) {
                $this->assertNotContains('proposal', $fields);
            }
        }

        // Contagens por extenso e no feminino, no presente da versão retificada: «nenhuma decisão… e seis estão por confirmar».
        $this->assertMatchesRegularExpression('/Nesta versão, (nenhuma decisão do professor está confirmada|uma decisão do professor está confirmada|\S+ decisões do professor estão confirmadas) e (nenhuma|\S+) est(á|ão) por confirmar\./u', $body);
        $this->assertStringNotContainsString('0 decisões', $body);
    }

    // ----------------------------------------------------------- integridade

    #[Test]
    public function a_finalized_report_is_unchanged_by_a_later_rectification_opening_and_exporting(): void
    {
        $original = $this->yearFinal();
        $report = $this->classReport($original);

        $this->as()->post("/reports/{$report->ulid}/finalizar")->assertRedirect();
        $report = $this->asTenant(fn (): Report => Report::query()->findOrFail($report->id));
        $this->assertSame(ReportStatus::Finalized, $report->status);
        $this->assertTrue($report->isIntact());

        $snapshot = fn (): array => $this->asTenant(fn (): array => ReportSection::query()
            ->where('report_id', $report->id)->orderBy('id')->get()
            ->map(fn (ReportSection $section): array => ['key' => $section->key, 'body' => $section->body, 'data' => $section->data])->all());
        $before = $snapshot();
        $this->assertNotEmpty($this->tables($report, SectionKey::YearEndStudents));

        $this->rectify($original);

        $this->as()->get("/reports/{$report->ulid}")->assertOk();
        $this->as()->get("/reports/{$report->ulid}/pdf")->assertOk();
        $this->as()->get("/reports/{$report->ulid}/word")->assertOk();

        $this->assertSame($before, $snapshot());

        $after = $this->asTenant(fn (): Report => Report::query()->findOrFail($report->id));
        $this->assertTrue($after->isIntact());
        $this->assertSame($report->document_hash, $after->document_hash);
        $this->assertSame($report->document, $after->document);
    }

    // ------------------------------------------------------------ fora do âmbito

    #[Test]
    public function a_moment_that_is_not_the_year_final_has_no_year_end_sections_at_all(): void
    {
        $this->yearFinal();
        $periodFinal = $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->where('kind', AssessmentMomentKind::PeriodFinal)->firstOrFail());

        $report = $this->classReport($periodFinal);

        // As secções do fecho do ano nem sequer existem num relatório sobre outro momento.
        foreach ([SectionKey::YearEndContinuous, SectionKey::YearEndStudents] as $key) {
            $this->assertSame(0, $this->asTenant(fn (): int => ReportSection::query()->where('report_id', $report->id)->where('key', $key->value)->count()), $key->value);
        }

        $facts = $this->asTenant(fn (): array => app(ClassReportSource::class)->factsFor($report->fresh()));
        $this->assertSame(['available' => false, 'reason' => 'not_year_final'], $facts['year_end']);
    }

    #[Test]
    public function the_class_year_end_sections_without_naming_students_carry_no_names(): void
    {
        $moment = $this->yearFinal();
        $report = $this->reportOn($moment, ['year_end_continuous', 'year_end_students']);

        $this->assertSame([], $this->tables($report, SectionKey::YearEndStudents));
        $this->assertSame('A identificação individual não foi incluída neste relatório.', $this->section($report, SectionKey::YearEndStudents)->body);
        $this->assertNotContains('Carolina Nunes', $this->cells($report, SectionKey::YearEndContinuous));
    }

    // ------------------------------------------------------ o relatório do aluno

    #[Test]
    public function the_student_report_shows_the_students_stored_row(): void
    {
        $moment = $this->yearFinal();
        $row = collect($moment->synthesis['students'])->firstWhere('name', 'Carolina Nunes');
        $report = $this->reportOn($moment, ['student_year_end'], 'student', ['enrollment_id' => $row['enrollment_id']]);

        $section = $this->section($report, SectionKey::StudentYearEnd);

        $this->assertStringContainsString('No encerramento do ano letivo (16/06/2027), a avaliação contínua do aluno era de ', (string) $section->body);

        $units = $this->table($report, SectionKey::StudentYearEnd, 'Contribuição de cada semestre');
        // Sem pesos declarados e com todas as unidades contadas, só ficam o semestre e o resultado.
        $this->assertSame(['Semestre', 'Resultado'], $units['headers']);
        $this->assertSame(array_column($row['units'], 'label'), array_column($units['rows'], 0));
        // Os domínios com resultado na tabela; os sem resultado numa frase — nenhum se perde.
        $withResult = array_column(array_filter($row['domains'], fn (array $domain): bool => $domain['value'] !== null), 'name');
        $without = array_column(array_filter($row['domains'], fn (array $domain): bool => $domain['value'] === null), 'name');
        $this->assertSame(array_values($withResult), array_column($this->table($report, SectionKey::StudentYearEnd, 'Por domínio')['rows'], 0));
        $this->assertNotSame([], $without);
        foreach ($without as $name) {
            $this->assertStringContainsString($name, (string) $section->body);
        }
        $this->assertStringContainsString('Sem resultado em ', (string) $section->body);
        $this->assertSame(array_column($moment->synthesis['domains'], 'name'), array_column($row['domains'], 'name'));
    }

    #[Test]
    public function a_student_missing_from_the_synthesis_gets_the_explicit_sentence_and_no_reconstruction(): void
    {
        $moment = $this->yearFinal();
        $enrollmentId = $this->enrollmentOf('Carolina Nunes');
        $this->rewriteSynthesis($moment, function (array $synthesis) use ($enrollmentId): array {
            $synthesis['students'] = array_values(array_filter($synthesis['students'], fn (array $student): bool => $student['enrollment_id'] !== $enrollmentId));

            return $synthesis;
        }, reseal: true);

        $moment = $this->fresh($moment);
        $studentReport = $this->reportOn($moment, ['student_year_end'], 'student', ['enrollment_id' => $enrollmentId]);

        $this->assertSame(
            'Este aluno não tem avaliação contínua registada no encerramento do ano letivo.',
            $this->section($studentReport, SectionKey::StudentYearEnd)->body,
        );
        $this->assertSame([], $this->tables($studentReport, SectionKey::StudentYearEnd));

        // E, no relatório da turma, é contado e listado (com nomes só quando se escolheu nomeá-los).
        $classReport = $this->classReport($moment);
        $this->assertStringContainsString('A turma tem 6 alunos; no encerramento do ano letivo (16/06/2027), 5 tinham avaliação contínua anual registada.', (string) $this->section($classReport, SectionKey::YearEndContinuous)->body);
        $this->assertContains('Carolina Nunes', array_column($this->table($classReport, SectionKey::YearEndStudents, 'Sem avaliação contínua registada')['rows'], 1));
        $this->assertNotContains('Carolina Nunes', $this->cells($classReport, SectionKey::YearEndContinuous));
    }

    #[Test]
    public function an_unconfirmed_decision_is_never_presented_as_final(): void
    {
        $moment = $this->yearFinal();
        $enrollmentId = $this->enrollmentOf('Carolina Nunes');
        $this->rewriteSynthesis($moment, function (array $synthesis) use ($enrollmentId): array {
            foreach ($synthesis['students'] as &$student) {
                if ($student['enrollment_id'] === $enrollmentId) {
                    $student['decision'] = ['status' => 'proposed', 'level' => null, 'value' => null];
                }
            }

            return $synthesis;
        }, reseal: true);

        $moment = $this->fresh($moment);
        $report = $this->reportOn($moment, ['student_year_end'], 'student', ['enrollment_id' => $enrollmentId]);

        $body = (string) $this->section($report, SectionKey::StudentYearEnd)->body;
        $this->assertStringContainsString('À data do encerramento, a classificação final ainda não estava confirmada pelo professor.', $body);
        $this->assertStringNotContainsString('A classificação final atribuída pelo professor foi', $body);

        $classReport = $this->classReport($moment);
        $row = collect($this->table($classReport, SectionKey::YearEndStudents, 'Por aluno')['rows'])->firstWhere(1, 'Carolina Nunes');
        $this->assertSame('Por confirmar', $row[4]);
        $this->assertSame('—', $row[5], '«Por confirmar» já está na coluna da decisão, não nas notas.');
    }

    #[Test]
    public function a_unit_without_a_result_reads_sem_resultado_and_never_zero(): void
    {
        $moment = $this->yearFinal();
        $enrollmentId = $this->enrollmentOf('Carolina Nunes');
        $this->rewriteSynthesis($moment, function (array $synthesis) use ($enrollmentId): array {
            foreach ($synthesis['students'] as &$student) {
                if ($student['enrollment_id'] === $enrollmentId) {
                    $student['units'][0]['value'] = null;
                    $student['units'][0]['counted'] = false;
                }
            }

            return $synthesis;
        }, reseal: true);

        $moment = $this->fresh($moment);
        $report = $this->reportOn($moment, ['student_year_end'], 'student', ['enrollment_id' => $enrollmentId]);

        $firstUnit = $this->table($report, SectionKey::StudentYearEnd, 'Contribuição de cada semestre')['rows'][0];
        // «Sem resultado» já diz que a unidade não contou: a coluna «Contou» não se repete.
        $this->assertSame(['Semestre', 'Resultado'], $this->table($report, SectionKey::StudentYearEnd, 'Contribuição de cada semestre')['headers']);
        $this->assertSame('Sem resultado', $firstUnit[1]);
        $this->assertNotContains('0', $firstUnit);
        $this->assertNotContains('0%', $firstUnit);

        $classReport = $this->classReport($moment);
        $row = collect($this->table($classReport, SectionKey::YearEndStudents, 'Por aluno')['rows'])->firstWhere(1, 'Carolina Nunes');
        $this->assertStringContainsString('sem resultado no 1.º Semestre', $row[5]);
    }

    // ---------------------------------------------------------- o catálogo

    #[Test]
    public function the_year_end_sections_are_never_offered_to_the_writing_assistant(): void
    {
        foreach ([SectionKey::YearEndContinuous, SectionKey::YearEndStudents, SectionKey::StudentYearEnd] as $key) {
            $this->assertFalse(SectionCatalogue::isRewritable($key), $key->value);
        }
    }
}
