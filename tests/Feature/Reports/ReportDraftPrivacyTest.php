<?php

namespace Tests\Feature\Reports;

use App\Actions\DataExports\GenerateDataExport;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\Report;
use App\Models\ReportType;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Reporting\ReportListing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * O RASCUNHO DE UM RELATÓRIO É SÓ DO SEU AUTOR (decisão de 2026-12-12).
 *
 * Um rascunho é alguém ainda a pensar: ninguém mais o lê — nem o coprofessor, nem quem
 * substitui o titular, nem o observador, nem o responsável da organização. Não o abre, não o
 * exporta (PDF, Word), não deriva dele, não o vê na lista nem nas contagens, e não o leva na
 * sua exportação pessoal. FINALIZADO, lê-se pelas regras de sempre: quem leciona a turma; o
 * relatório de escola, o responsável.
 *
 * Um teste por tipo de relatório e por ator. As sínteses de avaliação têm a sua regra própria
 * (SynthesisLifecycleTest) e não mudam.
 */
class ReportDraftPrivacyTest extends TestCase
{
    use BuildsAccompanimentFixtures, RefreshDatabase;

    private User $head;

    private User $author;

    private User $coTeacher;

    /** Quem substitui o titular leciona a turma como qualquer outro professor dela. */
    private User $substitute;

    private User $observer;

    private Organization $school;

    private SchoolClass $class;

    private int $enrollmentId;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio pára antes de qualquer dado.
        $this->freezeToday('2026-10-15');

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->author = $this->plainUser('Professora Titular Fictícia');
        $this->coTeacher = $this->plainUser('Coprofessor Fictício');
        $this->substitute = $this->plainUser('Substituta Fictícia');
        $this->observer = $this->plainUser('Observadora Fictícia');

        $this->school = $this->institution($this->head, [$this->author, $this->coTeacher, $this->substitute, $this->observer]);
        $this->class = $this->makeClass($this->school, '8.º B', [
            $this->author->id => 'owner',
            $this->coTeacher->id => 'co_teacher',
            $this->substitute->id => 'co_teacher',
            $this->observer->id => 'observer',
        ]);
        $student = $this->enrolled($this->school, $this->class, 'Aluna Fictícia', 'active', 1);
        $this->enrollmentId = $this->inTenant($this->school, fn (): int => Enrollment::query()->where('student_id', $student->id)->valueOrFail('id'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function classBoundTypes(): array
    {
        return [
            'relatório de turma' => ['class'],
            'relatório individual' => ['student'],
            'relatório por registos' => ['records'],
            'passagem de testemunho' => ['class_handover'],
        ];
    }

    private function report(string $type, bool $finalized, ?User $by = null, string $title = 'TITULO-DO-RELATORIO'): Report
    {
        return $this->inTenant($this->school, function () use ($type, $finalized, $by, $title): Report {
            $factory = Report::factory()->recycle($this->school);
            $factory = match ($type) {
                'student' => $factory->student(),
                'records' => $factory->records(),
                'school' => $factory->school(),
                default => $factory,
            };

            if ($finalized) {
                $factory = $factory->finalized();
            }

            return $factory->create([
                'title' => $title,
                'created_by' => ($by ?? $this->author)->id,
                ...($type === 'school' ? [] : ['class_id' => $this->class->id]),
                // O CHECK do MySQL exige o âmbito de cada tipo; o SQLite não o impõe.
                ...($type === 'student' ? ['enrollment_id' => $this->enrollmentId] : []),
                ...(in_array($type, ['records', 'school'], true) ? ['academic_year_id' => $this->class->academic_year_id] : []),
                ...($type === 'class_handover' ? ['type' => ReportType::ClassHandover] : []),
            ]);
        });
    }

    /**
     * @return list<string>
     */
    private function listed(User $user): array
    {
        return $this->inTenant($this->school, fn (): array => array_column(app(ReportListing::class)->for($user)['rows'], 'ulid'));
    }

    private function allows(User $user, string $ability, Report $report): bool
    {
        return $this->inTenant($this->school, fn (): bool => Gate::forUser($user)->allows($ability, $report->fresh()));
    }

    // ------------------------------------------------------- o rascunho: só o autor

    #[Test]
    #[DataProvider('classBoundTypes')]
    public function a_draft_is_read_exported_and_derived_only_by_its_author(string $type): void
    {
        $draft = $this->report($type, finalized: false);

        foreach (['view', 'export', 'derive', 'update', 'finalize', 'delete'] as $ability) {
            $this->assertTrue($this->allows($this->author, $ability, $draft), "o autor: {$ability}");
        }

        foreach (['coprofessor' => $this->coTeacher, 'substituto' => $this->substitute, 'observador' => $this->observer, 'responsável' => $this->head] as $who => $user) {
            foreach (['view', 'export', 'derive', 'update', 'finalize', 'delete'] as $ability) {
                $this->assertFalse($this->allows($user, $ability, $draft), "{$who}: {$ability}");
            }

            $this->assertNotContains($draft->ulid, $this->listed($user), "{$who}: lista");
        }

        $this->assertContains($draft->ulid, $this->listed($this->author));
    }

    #[Test]
    #[DataProvider('classBoundTypes')]
    public function the_routes_refuse_somebody_elses_draft_page_pdf_word_and_derivation(string $type): void
    {
        $draft = $this->report($type, finalized: false);

        foreach ([$this->coTeacher, $this->substitute, $this->observer, $this->head] as $user) {
            $this->actAs($user, $this->school)->get("/reports/{$draft->ulid}")->assertForbidden();
            $this->actAs($user, $this->school)->get("/reports/{$draft->ulid}/pdf")->assertForbidden();
            $this->actAs($user, $this->school)->get("/reports/{$draft->ulid}/word")->assertForbidden();
            $this->actAs($user, $this->school)->post("/reports/{$draft->ulid}/derivar")->assertForbidden();
        }

        // Nada nasceu de um rascunho alheio.
        $this->assertSame(1, $this->inTenant($this->school, fn (): int => Report::query()->count()));
    }

    #[Test]
    public function the_reports_page_lists_and_counts_only_own_drafts_and_readable_finished_reports(): void
    {
        $ownDraft = $this->report('class', finalized: false, by: $this->coTeacher, title: 'RASCUNHO-DO-COPROFESSOR');
        $othersDraft = $this->report('class', finalized: false, title: 'RASCUNHO-DA-TITULAR');
        $othersFinished = $this->report('class', finalized: true, title: 'FINALIZADO-DA-TITULAR');

        $response = $this->actAs($this->coTeacher, $this->school)->get('/reports')->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page->where('total', 2)->has('reports', 2));

        $ulids = array_column($response->viewData('page')['props']['reports'], 'ulid');
        $this->assertEqualsCanonicalizing([$ownDraft->ulid, $othersFinished->ulid], $ulids);
        $this->assertStringNotContainsString('RASCUNHO-DA-TITULAR', $this->propsJson($response));

        // O filtro «Rascunho» não é uma porta lateral.
        $this->actAs($this->coTeacher, $this->school)->get('/reports?status=draft')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('total', 1)->where('reports.0.ulid', $ownDraft->ulid));

        // A autora vê os seus dois e o rascunho do colega não.
        $this->assertEqualsCanonicalizing([$othersDraft->ulid, $othersFinished->ulid], $this->listed($this->author));
    }

    // --------------------------------------------- finalizado: as regras de sempre

    #[Test]
    #[DataProvider('classBoundTypes')]
    public function once_finalized_whoever_teaches_the_class_reads_it_as_before(string $type): void
    {
        $finished = $this->report($type, finalized: true);

        foreach (['coprofessor' => $this->coTeacher, 'substituto' => $this->substitute, 'observador' => $this->observer] as $who => $user) {
            $this->assertTrue($this->allows($user, 'view', $finished), "{$who}: ler");
            $this->assertTrue($this->allows($user, 'export', $finished), "{$who}: exportar");
            $this->assertFalse($this->allows($user, 'update', $finished), "{$who}: nunca escreve");
            $this->assertContains($finished->ulid, $this->listed($user), "{$who}: lista");
            $this->actAs($user, $this->school)->get("/reports/{$finished->ulid}")->assertOk();
        }

        // O responsável que não leciona a turma continua a não a ler.
        $this->assertFalse($this->allows($this->head, 'view', $finished));
        $this->assertNotContains($finished->ulid, $this->listed($this->head));
    }

    #[Test]
    public function the_substitute_reads_the_finished_handover_and_never_the_titulars_draft(): void
    {
        // A titular prepara a passagem de testemunho pelo caminho real e ainda não a finalizou.
        $this->actAs($this->author, $this->school)
            ->post('/reports', ['type' => 'class_handover', 'class_id' => $this->class->id, 'handover_note' => 'NOTA-AINDA-A-MEIO'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();
        $handover = $this->inTenant($this->school, fn (): Report => Report::query()->where('type', ReportType::ClassHandover->value)->sole());

        $this->actAs($this->substitute, $this->school)->get("/reports/{$handover->ulid}")->assertForbidden();
        $this->actAs($this->substitute, $this->school)->get("/reports/{$handover->ulid}/pdf")->assertForbidden();
        $list = $this->actAs($this->substitute, $this->school)->get('/reports')->assertOk();
        $list->assertInertia(fn (AssertableInertia $page) => $page->where('reports', [])->where('total', 0));
        $this->assertStringNotContainsString('NOTA-AINDA-A-MEIO', $this->propsJson($list));

        // Finalizada, chega a quem assume a turma — sem mecanismo novo.
        $this->actAs($this->author, $this->school)->post("/reports/{$handover->ulid}/finalizar")->assertRedirect();

        $this->actAs($this->substitute, $this->school)->get("/reports/{$handover->ulid}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.update', false)->where('can.export', true));
        $this->actAs($this->substitute, $this->school)->get('/reports')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('reports.0.ulid', $handover->ulid));
    }

    // ------------------------------------------------------- o relatório de escola

    #[Test]
    public function the_school_report_keeps_its_rule_once_finished_and_its_draft_is_the_authors(): void
    {
        // Um rascunho de escola escrito por outra pessoa que não o responsável (dado de antes
        // da regra, ou de quem deixou de o ser): o responsável não o lê enquanto for rascunho.
        $draft = $this->report('school', finalized: false, by: $this->author);

        $this->assertTrue($this->allows($this->author, 'view', $draft));
        $this->assertFalse($this->allows($this->head, 'view', $draft));
        $this->assertNotContains($draft->ulid, $this->listed($this->head));

        $finished = $this->report('school', finalized: true, by: $this->author);

        $this->assertTrue($this->allows($this->head, 'view', $finished));
        $this->assertContains($finished->ulid, $this->listed($this->head));
        // Quem leciona sem ser responsável continua a não ler o relatório de escola de outro.
        $this->assertFalse($this->allows($this->coTeacher, 'view', $finished));
        $this->assertNotContains($finished->ulid, $this->listed($this->coTeacher));

        // O responsável continua a ler o seu próprio rascunho.
        $own = $this->report('school', finalized: false, by: $this->head);
        $this->assertTrue($this->allows($this->head, 'view', $own));
        $this->assertContains($own->ulid, $this->listed($this->head));
    }

    // ----------------------------------------------------- o relatório de origem

    #[Test]
    public function a_report_derived_from_a_draft_that_is_no_longer_readable_does_not_name_it(): void
    {
        // Dados de antes da regra: o coprofessor derivou do rascunho da titular.
        $origin = $this->report('class', finalized: false, title: 'RASCUNHO-DE-ORIGEM');
        $derived = $this->report('class', finalized: false, by: $this->coTeacher, title: 'Derivado');
        $this->inTenant($this->school, fn () => $derived->forceFill(['based_on_report_id' => $origin->id])->save());

        $page = $this->actAs($this->coTeacher, $this->school)->get("/reports/{$derived->ulid}")->assertOk();
        $page->assertInertia(fn (AssertableInertia $assert) => $assert->where('report.based_on', null)->where('comparison', null));
        $this->assertStringNotContainsString('RASCUNHO-DE-ORIGEM', $this->propsJson($page));

        $list = $this->actAs($this->coTeacher, $this->school)->get('/reports')->assertOk();
        $this->assertStringNotContainsString('RASCUNHO-DE-ORIGEM', $this->propsJson($list));

        // De uma origem finalizada (ou sua), continua a nomear-se.
        $finished = $this->report('class', finalized: true, title: 'ORIGEM-FINALIZADA');
        $this->inTenant($this->school, fn () => $derived->forceFill(['based_on_report_id' => $finished->id])->save());

        $this->actAs($this->coTeacher, $this->school)->get("/reports/{$derived->ulid}")
            ->assertInertia(fn (AssertableInertia $assert) => $assert->where('report.based_on.ulid', $finished->ulid));
    }

    // ------------------------------------------------------- a exportação pessoal

    #[Test]
    public function the_personal_export_lists_own_drafts_and_finished_reports_but_never_somebody_elses_draft(): void
    {
        Storage::fake('local');

        $this->report('class', finalized: false, title: 'RASCUNHO-DA-TITULAR');
        $this->report('class', finalized: true, title: 'FINALIZADO-DA-TITULAR');
        $this->report('class', finalized: false, by: $this->coTeacher, title: 'RASCUNHO-DO-COPROFESSOR');

        $titles = fn (User $user): array => $this->exportedReportTitles($user);

        $this->assertEqualsCanonicalizing(['FINALIZADO-DA-TITULAR', 'RASCUNHO-DO-COPROFESSOR'], $titles($this->coTeacher));
        $this->assertEqualsCanonicalizing(['RASCUNHO-DA-TITULAR', 'FINALIZADO-DA-TITULAR'], $titles($this->author));
    }

    /**
     * Os títulos da folha «Relatórios» do Excel da exportação pessoal de um utilizador.
     *
     * @return list<string>
     */
    private function exportedReportTitles(User $user): array
    {
        $export = $this->inTenant($this->school, fn () => app(GenerateDataExport::class)->generate($this->school, $user));
        $absolute = Storage::disk('local')->path($export->disk_path);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($absolute));

        $bytes = $zip->getFromName('Exportacao-Lapispro.xlsx');
        $zip->close();
        $this->assertNotFalse($bytes, 'o pacote tem o livro de Excel');

        $workbook = tempnam(sys_get_temp_dir(), 'lapis_rel_');
        file_put_contents($workbook, $bytes);

        try {
            $sheet = IOFactory::createReader('Xlsx')->load($workbook)->getSheetByName('Relatórios');
        } finally {
            @unlink($workbook);
        }

        if ($sheet === null) {
            return [];
        }

        $titles = [];

        foreach ($sheet->toArray() as $index => $row) {
            if ($index > 0 && ($row[3] ?? null) !== null) {
                $titles[] = (string) $row[3];
            }
        }

        return $titles;
    }
}
