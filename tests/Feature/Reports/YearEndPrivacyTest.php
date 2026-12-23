<?php

namespace Tests\Feature\Reports;

use App\Domain\Reporting\SectionKey;
use App\Models\AssessmentMoment;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\RectificationReason;
use App\Models\Report;
use App\Models\ReportType;
use App\Services\Reporting\Export\ReportDocumentBuilder;
use App\Services\Reporting\FinalizeReport;
use App\Services\Reporting\Source\ClassReportSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\Reports\Concerns\BuildsYearEndReports;
use Tests\TestCase;
use ZipArchive;

/**
 * O relatório do fim do ano não expõe ninguém a ninguém.
 *
 * Três cenários, com alunos e nomes fictícios: uma cadeia de retificações (A muda na versão 2,
 * B na 3, C nunca) com motivos que citam terceiros; e uma classificação alterada depois do
 * encerramento SEM retificar o registo. O que se verifica é o que ficou ESCRITO nas secções
 * (texto e dados), que é o que o ecrã, o PDF e o Word leem.
 */
class YearEndPrivacyTest extends TestCase
{
    use BuildsYearEndReports;
    use RefreshDatabase;

    private const REASON_ONE = 'Corrigido a pedido da mãe do Rui Inventado.';

    private const REASON_TWO = 'A Marta Fictícia reclamou; ver também o caso do Tomé Imaginário.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpYearEnd();
    }

    /**
     * v1 (o encerramento) → v2 (A mudou) → v3 (B mudou); C nunca mudou. As sínteses são
     * reescritas para o cenário ser exato, com o selo recalculado.
     *
     * @return array{moment: AssessmentMoment, a: array<string, mixed>, b: array<string, mixed>, c: array<string, mixed>, d: array<string, mixed>}
     */
    private function chain(): array
    {
        $first = $this->yearFinal();
        $second = $this->rectifyWith($first, self::REASON_ONE, 0);
        $third = $this->rectifyWith($second, self::REASON_TWO, 1);
        $this->assertSame(3, $third->version);

        $base = $this->synthesisStudents($this->fresh($first));
        [$a, $b, $c, $d] = [$base[0], $base[1], $base[2], $base[3]];

        $changeStudent = function (array $synthesis, array $student, string $value): array {
            foreach ($synthesis['students'] as &$row) {
                if ($row['enrollment_id'] === $student['enrollment_id']) {
                    $row['value'] = $value;
                }
            }

            return $synthesis;
        };

        $original = $this->fresh($first)->synthesis;
        $afterSecond = $changeStudent($original, $a, '12.3');
        $afterThird = $changeStudent($afterSecond, $b, '87.6');

        $this->rewriteSynthesis($this->fresh($first), fn (array $synthesis): array => $original);
        $this->rewriteSynthesis($this->fresh($second), fn (array $synthesis): array => $afterSecond);
        $this->rewriteSynthesis($this->fresh($third), fn (array $synthesis): array => $afterThird);

        return ['moment' => $this->fresh($third), 'a' => $a, 'b' => $b, 'c' => $c, 'd' => $d];
    }

    private function facts(Report $report): array
    {
        return $this->asTenant(fn (): array => app(ClassReportSource::class)->factsFor($report->fresh()));
    }

    // -------------------------------------------------- retificações sucessivas

    #[Test]
    public function a_students_report_only_carries_that_students_own_rectification(): void
    {
        ['moment' => $moment, 'a' => $a, 'b' => $b, 'c' => $c] = $this->chain();
        $sections = $this->everySection(ReportType::Student);

        // Comparou-se o ENCERRAMENTO ORIGINAL (v1) com a versão em que o relatório assenta (v3).
        $differences = $this->facts($this->reportOn($moment, ['year_end_continuous'], 'class'))['year_end']['original']['differences'];
        $this->assertEqualsCanonicalizing([$a['enrollment_id'], $b['enrollment_id']], array_column($differences, 'enrollment_id'));

        $reportA = $this->reportOn($moment, $sections, 'student', ['enrollment_id' => $a['enrollment_id']]);
        $reportC = $this->reportOn($moment, $sections, 'student', ['enrollment_id' => $c['enrollment_id']]);

        // A foi afetado: a frase diz-lho, e a tabela traz só as suas alterações.
        $bodyA = (string) $this->section($reportA, SectionKey::StudentYearEnd)->body;
        $this->assertStringContainsString('Os resultados deste aluno foram retificados depois do encerramento, a 20/06/2027 (versão 3)', $bodyA);
        // O valor é o da versão retificada e diz-se como tal: nunca «no encerramento, era de» (o caso do Filipe).
        $this->assertStringStartsWith('Na versão retificada do encerramento do ano letivo (20/06/2027), a avaliação contínua do aluno é de 12,3%.', $bodyA);
        $this->assertStringNotContainsString('No encerramento', $bodyA);
        $recapA = (string) $this->section($reportA, SectionKey::FinalSynthesis)->body;
        $this->assertStringStartsWith('Em síntese, na versão retificada do encerramento do ano letivo, a avaliação contínua anual é de 12,3%', $recapA);
        $changes = collect($this->tables($reportA, SectionKey::StudentYearEnd))->firstWhere('caption', 'Alterações face à versão original');
        $this->assertNotNull($changes);
        $this->assertSame('12,3%', $changes['rows'][0][2]);

        $writtenA = $this->everythingWritten($reportA);
        $this->assertStringNotContainsString('87,6%', $writtenA, 'A alteração de B apareceu no relatório de A.');
        $this->assertStringNotContainsString($b['name'], $writtenA);
        $this->assertStringNotContainsString($c['name'], $writtenA);

        // C não foi afetado: só a proveniência, sem nada que sugira que o resultado mudou.
        $bodyC = (string) $this->section($reportC, SectionKey::StudentYearEnd)->body;
        $this->assertStringStartsWith('Na versão retificada do encerramento do ano letivo (20/06/2027), a avaliação contínua do aluno é de ', $bodyC);
        $this->assertStringNotContainsString('foram retificados', $bodyC);
        $this->assertStringNotContainsString('retificação', $bodyC);
        $this->assertNotContains('Alterações face à versão original', $this->captions($reportC, SectionKey::StudentYearEnd));

        $writtenC = $this->everythingWritten($reportC);
        foreach (['12,3%', '87,6%', $a['name'], $b['name']] as $foreign) {
            $this->assertStringNotContainsString($foreign, $writtenC);
        }

        // E o motivo, texto livre do histórico interno, não está em lado nenhum.
        foreach ([$writtenA, $writtenC] as $written) {
            foreach (['Rui Inventado', 'Marta Fictícia', 'Tomé Imaginário', 'a pedido da mãe', 'reclamou'] as $fragment) {
                $this->assertStringNotContainsString($fragment, $written);
            }
        }
    }

    #[Test]
    public function the_class_report_without_names_counts_the_affected_students_and_never_names_anyone(): void
    {
        ['moment' => $moment] = $this->chain();

        // Todas as secções que o catálogo da turma oferece, sem identificação nominal.
        $report = $this->reportOn($moment, $this->everySection(ReportType::SchoolClass), 'class');
        $written = $this->everythingWritten($report);

        $body = (string) $this->section($report, SectionKey::YearEndContinuous)->body;
        $this->assertStringContainsString('O registo do encerramento do ano letivo foi retificado (versão 3, de 20/06/2027). A retificação alterou os resultados de dois alunos.', $body);

        foreach ($this->classNames() as $name) {
            $this->assertStringNotContainsString($name, $written, "«{$name}» aparece num relatório de turma sem identificação nominal.");
        }

        foreach (['Rui Inventado', 'Marta Fictícia', 'Tomé Imaginário', 'a pedido da mãe', 'reclamou'] as $fragment) {
            $this->assertStringNotContainsString($fragment, $written);
        }

        $this->assertSame('A identificação individual não foi incluída neste relatório.', $this->section($report, SectionKey::YearEndStudents)->body);
    }

    #[Test]
    public function the_nominal_section_lists_the_changes_with_names_but_never_the_reason(): void
    {
        ['moment' => $moment, 'a' => $a, 'b' => $b, 'c' => $c] = $this->chain();

        $report = $this->reportOn($moment, ['year_end_continuous', 'year_end_students'], 'class', ['name_students' => true]);

        $changes = collect($this->tables($report, SectionKey::YearEndStudents))->firstWhere('caption', 'Alterações face à versão original');
        $names = array_unique(array_column($changes['rows'], 1));
        $this->assertEqualsCanonicalizing([$a['name'], $b['name']], $names);
        $this->assertNotContains($c['name'], $names);

        $written = $this->everythingWritten($report);
        foreach (['Rui Inventado', 'Marta Fictícia', 'Tomé Imaginário', 'a pedido da mãe', 'reclamou', 'Motivo'] as $fragment) {
            $this->assertStringNotContainsString($fragment, $written);
        }
    }

    // --------------------------------------- alterações depois do encerramento

    /**
     * Uma classificação do último período mudada DEPOIS do encerramento, sem retificar o registo
     * do encerramento: ou retificada (a decisão antiga fica substituída, como no fluxo real), ou
     * simplesmente confirmada mais tarde. A demonstração não traz classificações, por isso criam-se.
     */
    private function changeClassificationAfterClosing(AssessmentMoment $moment, int $enrollmentId, bool $rectified, ?string $levelCode = null): void
    {
        $closedAt = $moment->confirmed_at;

        $this->asTenant(function () use ($moment, $enrollmentId, $rectified, $closedAt, $levelCode): void {
            $class = $this->schoolClass();
            $levels = $class->profileVersion->scale->levels()->orderBy('sequence')->get();
            $level = $levelCode === null ? $levels->last() : $levels->firstWhere('code', $levelCode);
            $common = [
                'enrollment_id' => $enrollmentId,
                'academic_period_id' => $moment->academic_period_id,
                'scope' => ClassificationScope::Period,
                'assessment_profile_version_id' => $class->profileVersion->id,
                'final_value' => (string) $level->code,
                'final_scale_level_id' => $level->id,
                'confirmed_by' => $this->teacher->id,
            ];

            if (! $rectified) {
                Classification::create([...$common, 'status' => ClassificationStatus::Confirmed, 'confirmed_at' => $closedAt->copy()->addDays(3)]);

                return;
            }

            $original = Classification::create([...$common, 'status' => ClassificationStatus::Confirmed, 'confirmed_at' => $closedAt->copy()->subDay()]);
            $original->forceFill(['status' => ClassificationStatus::Superseded, 'superseded_by_id' => $original->getKey()])->save();

            $new = (new Classification)->forceFill([
                ...$common,
                'organization_id' => $original->organization_id,
                'status' => ClassificationStatus::Published,
                'confirmed_at' => $closedAt->copy()->addDays(3),
                'published_at' => $closedAt->copy()->addDays(3),
                'rectifies_id' => $original->getKey(),
                'rectification_reason' => RectificationReason::EntryError,
                'rectified_by' => $this->teacher->id,
                'rectified_at' => $closedAt->copy()->addDays(3),
                'lock_version' => 0,
            ]);
            $new->save();

            $original->forceFill(['superseded_by_id' => $new->getKey()])->save();
        });
    }

    #[Test]
    public function a_classification_changed_after_closing_without_rectifying_it_is_a_third_category_for_that_student_only(): void
    {
        $moment = $this->yearFinal();
        $students = $this->synthesisStudents($moment);
        [$changed, $untouched] = [$students[3], $students[4]];

        $this->changeClassificationAfterClosing($moment, (int) $changed['enrollment_id'], rectified: true);

        // Aggregado: só a contagem, sem nomes.
        $classReport = $this->reportOn($moment, ['year_end_continuous', 'year_end_students'], 'class');
        $body = (string) $this->section($classReport, SectionKey::YearEndContinuous)->body;
        $this->assertStringContainsString('Depois do encerramento, uma classificação foi retificada; o registo do encerramento não foi retificado (consulta de 20/06/2027).', $body);
        $this->assertStringNotContainsString('foi retificado (versão', $body, 'O registo do encerramento NÃO foi retificado.');
        $this->assertStringNotContainsString($changed['name'], $this->everythingWritten($classReport));

        // Nominal: a tabela própria, só com este aluno.
        $nominal = $this->reportOn($moment, ['year_end_continuous', 'year_end_students'], 'class', ['name_students' => true]);
        $later = collect($this->tables($nominal, SectionKey::YearEndStudents))->firstWhere('caption', 'Alterações posteriores ao encerramento');
        $this->assertNotNull($later);
        $this->assertSame(['N.º', 'Nome', 'Alteração', 'Data', 'No encerramento', 'Atual'], $later['headers']);
        $this->assertCount(1, $later['rows']);
        $this->assertSame($changed['name'], $later['rows'][0][1]);
        $this->assertSame('Retificada', $later['rows'][0][2]);

        // No quadro dos alunos, a classificação congelada fica intacta e só ganha a marca; o quadro das
        // alterações posteriores vem logo a seguir, antes do detalhe por domínio.
        $captions = array_column($this->tables($nominal, SectionKey::YearEndStudents), 'caption');
        $this->assertLessThan(array_search('Por domínio', $captions, true), array_search('Alterações posteriores ao encerramento', $captions, true));
        $perStudent = collect($this->tables($nominal, SectionKey::YearEndStudents))->firstWhere('caption', 'Por aluno');
        $this->assertSame('Classificação no encerramento', $perStudent['headers'][4]);
        $marked = array_values(array_filter($perStudent['rows'], fn (array $row): bool => str_ends_with((string) $row[4], ' *')));
        $this->assertCount(1, $marked);
        $this->assertSame($changed['name'], $marked[0][1]);
        $this->assertSame('Por confirmar *', $marked[0][4], 'A marca não substitui o que o encerramento guardou.');
        $this->assertStringContainsString('assinala os alunos com decisão posterior', (string) $this->section($nominal, SectionKey::YearEndStudents)->body);
        $this->assertSame('23/06/2027', $later['rows'][0][3]);

        // O aluno vê a sua; o outro não vê nada.
        $own = $this->reportOn($moment, ['student_year_end'], 'student', ['enrollment_id' => $changed['enrollment_id']]);
        $ownBody = (string) $this->section($own, SectionKey::StudentYearEnd)->body;
        $this->assertStringContainsString('Depois do encerramento, a classificação final deste aluno foi retificada a 23/06/2027', $ownBody);
        $this->assertStringContainsString('Essa decisão é posterior e não altera os resultados acima, que são os do registo do encerramento', $ownBody);

        $other = $this->reportOn($moment, ['student_year_end'], 'student', ['enrollment_id' => $untouched['enrollment_id']]);
        $otherBody = (string) $this->section($other, SectionKey::StudentYearEnd)->body;
        $this->assertStringNotContainsString('Depois do encerramento', $otherBody);
        $this->assertStringNotContainsString('retifica', $otherBody);
    }

    #[Test]
    public function the_four_natures_of_a_later_change_are_told_apart(): void
    {
        $moment = $this->yearFinal();
        $levels = $this->asTenant(fn () => $this->schoolClass()->profileVersion->scale->levels()->orderBy('sequence')->get()->keyBy('code'));
        $label = fn (string $code): string => $levels[$code]->label;

        $withProposal = array_values(array_filter($this->synthesisStudents($moment), fn (array $student): bool => ($student['level']['code'] ?? null) !== null));
        [$same, $different, $redecided, $rectified] = $withProposal;
        $otherThan = fn (string ...$codes): string => (string) $levels->keys()->first(fn ($code): bool => ! in_array((string) $code, $codes, true));

        // Um aluno já tinha a classificação final decidida no encerramento.
        $decidedCode = $otherThan($redecided['level']['code']);
        $this->rewriteSynthesis($moment, function (array $synthesis) use ($redecided, $decidedCode, $label): array {
            foreach ($synthesis['students'] as &$student) {
                if ($student['enrollment_id'] === $redecided['enrollment_id']) {
                    $student['decision'] = ['status' => 'confirmed', 'level' => ['code' => $decidedCode, 'label' => $label($decidedCode)], 'value' => $decidedCode];
                }
            }

            return $synthesis;
        });
        $moment = $this->fresh($moment);

        $differentCode = $otherThan($different['level']['code']);
        $redecidedCode = $otherThan($decidedCode);
        $rectifiedCode = $otherThan($rectified['level']['code']);

        $this->changeClassificationAfterClosing($moment, (int) $same['enrollment_id'], rectified: false, levelCode: (string) $same['level']['code']);
        $this->changeClassificationAfterClosing($moment, (int) $different['enrollment_id'], rectified: false, levelCode: $differentCode);
        $this->changeClassificationAfterClosing($moment, (int) $redecided['enrollment_id'], rectified: false, levelCode: $redecidedCode);
        $this->changeClassificationAfterClosing($moment, (int) $rectified['enrollment_id'], rectified: true, levelCode: $rectifiedCode);

        // Turma sem nomes: só contagens por natureza.
        $classReport = $this->reportOn($moment, ['year_end_continuous', 'year_end_students'], 'class');
        $body = (string) $this->section($classReport, SectionKey::YearEndContinuous)->body;
        $this->assertStringContainsString('Depois do encerramento, uma classificação foi confirmada, uma classificação foi confirmada com alteração da proposta, uma classificação foi alterada e uma classificação foi retificada; o registo do encerramento não foi retificado', $body);
        $this->assertStringNotContainsString($same['name'], $this->everythingWritten($classReport));

        // Nominal: a natureza, o que o encerramento tinha e o que está agora.
        $nominal = $this->reportOn($moment, ['year_end_continuous', 'year_end_students'], 'class', ['name_students' => true]);
        $later = collect($this->tables($nominal, SectionKey::YearEndStudents))->firstWhere('caption', 'Alterações posteriores ao encerramento');
        $rows = collect($later['rows'])->keyBy(1);

        $this->assertSame(['Confirmada', $label((string) $same['level']['code'])], [$rows[$same['name']][2], $rows[$same['name']][5]]);
        $this->assertSame('Por confirmar (proposta: '.$label((string) $same['level']['code']).')', $rows[$same['name']][4]);
        $this->assertSame(['Confirmada com alteração da proposta', 'Por confirmar (proposta: '.$label((string) $different['level']['code']).')', $label($differentCode)], [$rows[$different['name']][2], $rows[$different['name']][4], $rows[$different['name']][5]]);
        $this->assertSame(['Alterada', $label($decidedCode), $label($redecidedCode)], [$rows[$redecided['name']][2], $rows[$redecided['name']][4], $rows[$redecided['name']][5]]);
        $this->assertSame(['Retificada', $label($rectifiedCode)], [$rows[$rectified['name']][2], $rows[$rectified['name']][5]]);

        // O aluno vê só a sua, com o texto da sua natureza.
        $text = fn (array $student): string => (string) $this->section($this->reportOn($moment, ['student_year_end'], 'student', ['enrollment_id' => $student['enrollment_id']]), SectionKey::StudentYearEnd)->body;

        $this->assertStringContainsString('foi confirmada pelo professor a 23/06/2027: '.$label((string) $same['level']['code']).'.', $text($same));
        $this->assertStringContainsString('foi confirmada pelo professor a 23/06/2027 com alteração da proposta ('.$label((string) $different['level']['code']).' → '.$label($differentCode).').', $text($different));
        $this->assertStringContainsString('foi alterada pelo professor a 23/06/2027 ('.$label($decidedCode).' → '.$label($redecidedCode).').', $text($redecided));
        $this->assertStringContainsString('foi retificada a 23/06/2027 ('.$label((string) $rectified['level']['code']).' → '.$label($rectifiedCode).').', $text($rectified));
    }

    #[Test]
    public function confirming_again_the_value_already_decided_at_closing_is_not_a_change(): void
    {
        $moment = $this->yearFinal();
        $student = $this->synthesisStudents($moment)[0];
        $code = (string) $student['level']['code'];
        $label = $this->asTenant(fn () => $this->schoolClass()->profileVersion->scale->levels()->where('code', $code)->firstOrFail()->label);

        $this->rewriteSynthesis($moment, function (array $synthesis) use ($student, $code, $label): array {
            foreach ($synthesis['students'] as &$row) {
                if ($row['enrollment_id'] === $student['enrollment_id']) {
                    $row['decision'] = ['status' => 'confirmed', 'level' => ['code' => $code, 'label' => $label], 'value' => $code];
                }
            }

            return $synthesis;
        });
        $moment = $this->fresh($moment);
        $this->changeClassificationAfterClosing($moment, (int) $student['enrollment_id'], rectified: false, levelCode: $code);

        $report = $this->reportOn($moment, ['year_end_continuous', 'year_end_students'], 'class', ['name_students' => true]);

        $this->assertStringNotContainsString('Depois do encerramento', (string) $this->section($report, SectionKey::YearEndContinuous)->body);
        $this->assertNotContains('Alterações posteriores ao encerramento', $this->captions($report, SectionKey::YearEndStudents));
    }

    #[Test]
    public function without_later_changes_nothing_is_said_about_them(): void
    {
        $moment = $this->yearFinal();

        $report = $this->reportOn($moment, ['year_end_continuous', 'year_end_students'], 'class', ['name_students' => true]);

        $this->assertStringNotContainsString('Depois do encerramento', (string) $this->section($report, SectionKey::YearEndContinuous)->body);
        $this->assertNotContains('Alterações posteriores ao encerramento', $this->captions($report, SectionKey::YearEndStudents));
    }
    // ------------------------------- a retificação que não é deste aluno, por todas as vias

    private const FOREIGN_REASON = 'Corrigido por pedido do encarregado de educação; o caso do Gonçalo Fictício explica a diferença.';

    /**
     * O que um relatório mostra, por cada via: o que ficou escrito (criação), as propriedades do
     * ecrã, o texto regenerado secção a secção, o documento finalizado, o HTML que o PDF imprime
     * (e o pedido do PDF) e o `word/document.xml` do Word. @return array<string, string>
     */
    private function everySurface(Report $report): array
    {
        $surfaces = ['criação' => $this->everythingWritten($report)];

        $props = null;
        $this->as()->get("/reports/{$report->ulid}")->assertOk()
            ->assertInertia(function ($page) use (&$props): void {
                $props = $page->toArray()['props'];
            });
        $surfaces['ecrã'] = (string) json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        foreach ($this->asTenant(fn () => $report->sections()->get()) as $section) {
            $this->as()->post("/reports/{$report->ulid}/seccoes/{$section->ulid}/gerar")->assertSessionHasNoErrors();
        }
        $surfaces['regeneração'] = $this->everythingWritten($report);

        $this->as()->get("/reports/{$report->ulid}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $surfaces['PDF'] = html_entity_decode($this->asTenant(fn (): string => View::make('reports.document', ['document' => app(ReportDocumentBuilder::class)->build($report->fresh())])->render()), ENT_QUOTES | ENT_HTML5);

        $word = $this->as()->get("/reports/{$report->ulid}/word");
        $word->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'lapis-privacy-');
        file_put_contents($path, $word->baseResponse instanceof StreamedResponse ? $word->streamedContent() : (string) $word->getContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $surfaces['Word'] = html_entity_decode((string) $zip->getFromName('word/document.xml'), ENT_QUOTES | ENT_XML1);
        $zip->close();
        @unlink($path);

        $final = $this->asTenant(fn (): Report => app(FinalizeReport::class)->finalize($report->fresh(), $this->teacher));
        $surfaces['documento finalizado'] = (string) json_encode($final->document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $surfaces;
    }

    #[Test]
    public function a_rectification_of_another_student_never_reaches_this_students_report_by_any_path(): void
    {
        $first = $this->yearFinal();
        $everyone = $this->classNames();
        $moment = $this->rectifyWith($first, self::FOREIGN_REASON.' '.implode(', ', $everyone), 0);

        // A retificação mudou UM aluno (como o Filipe da demonstração); outro é o dono do relatório.
        $differences = $this->facts($this->reportOn($moment, ['year_end_continuous'], 'class'))['year_end']['original']['differences'];
        $this->assertCount(1, $differences);
        $affected = $differences[0];
        $owner = collect($this->synthesisStudents($moment))->first(fn (array $student): bool => $student['enrollment_id'] !== $affected['enrollment_id']);

        $report = $this->reportOn($moment, $this->everySection(ReportType::Student), 'student', ['enrollment_id' => $owner['enrollment_id']]);

        $forbidden = [
            'Gonçalo Fictício', 'por pedido do encarregado', 'explica a diferença',
            'foram retificados', 'Alterações face à versão original', 'Os resultados deste aluno foram',
            ...array_values(array_diff($everyone, [$owner['name']])),
        ];

        foreach ($this->everySurface($report) as $via => $written) {
            foreach ($forbidden as $fragment) {
                $this->assertStringNotContainsString($fragment, $written, "«{$fragment}» apareceu no relatório individual por «{$via}».");
            }
            $this->assertStringContainsString($owner['name'], $written, "O próprio aluno devia aparecer por «{$via}».");
        }
    }

    #[Test]
    public function the_class_report_without_names_never_shows_the_reason_or_any_name_by_any_path(): void
    {
        $first = $this->yearFinal();
        $everyone = $this->classNames();
        $moment = $this->rectifyWith($first, self::FOREIGN_REASON.' '.implode(', ', $everyone), 0);

        $report = $this->reportOn($moment, $this->everySection(ReportType::SchoolClass), 'class');

        foreach ($this->everySurface($report) as $via => $written) {
            foreach (['Gonçalo Fictício', 'por pedido do encarregado', 'explica a diferença', ...$everyone] as $fragment) {
                $this->assertStringNotContainsString($fragment, $written, "«{$fragment}» apareceu no relatório da turma por «{$via}».");
            }
        }
    }

    #[Test]
    public function the_nominal_class_report_names_the_rectified_student_by_every_path_but_never_the_reason(): void
    {
        $first = $this->yearFinal();
        $moment = $this->rectifyWith($first, self::FOREIGN_REASON, 0);

        $report = $this->reportOn($moment, ['year_end_continuous', 'year_end_students'], 'class', ['name_students' => true]);
        $name = $this->facts($report)['year_end']['original']['differences'][0]['name'];

        foreach ($this->everySurface($report) as $via => $written) {
            $this->assertStringContainsString($name, $written, "O aluno retificado devia estar na tabela nominal por «{$via}».");
            foreach (['Gonçalo Fictício', 'por pedido do encarregado', 'explica a diferença'] as $fragment) {
                $this->assertStringNotContainsString($fragment, $written, "«{$fragment}» apareceu por «{$via}».");
            }
        }

        // E a nota «retificado» diz-se ao lado do nome, sem motivo.
        $row = collect($this->table($report, 'Por aluno'))->firstWhere(1, $name);
        $this->assertSame('retificado', $row[5]);
    }

    /** @return list<list<string>> */
    private function table(Report $report, string $caption): array
    {
        return collect($this->tables($report, SectionKey::YearEndStudents))->firstWhere('caption', $caption)['rows'];
    }
}
