<?php

namespace Tests\Feature\Reports\Handover;

use App\Domain\Reporting\SectionKey;
use App\Models\AcademicPeriod;
use App\Models\AcademicPeriodKind;
use App\Models\AcademicPeriodStatus;
use App\Models\Lesson;
use App\Models\LessonSummary;
use App\Models\Organization;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\ReportTemplate;
use App\Models\ReportType;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Ai\Providers\FakeAiTextProvider;
use Database\Seeders\ReportTemplatesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * QUEM prepara, lê, edita e finaliza a síntese de passagem de testemunho (E15-6), pelas
 * rotas de Relatórios — sem nenhum mecanismo novo: prepara quem leciona a turma sem ser
 * observador; lê quem leciona a turma (é isso que a faz chegar ao substituto); edita e
 * finaliza só o autor. E o que o motor lhe recusa: modelos e IA.
 */
class ClassHandoverAccessTest extends TestCase
{
    use BuildsAccompanimentFixtures, RefreshDatabase;

    private User $head;

    private User $titular;

    private User $coTeacher;

    private User $observer;

    private User $colleague;

    private User $stranger;

    private Organization $school;

    private SchoolClass $class;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio pára ANTES de qualquer dado: 15 de outubro de 2026, 10:00.
        $this->freezeToday('2026-10-15');

        $this->head = $this->plainUser('Diretora Helena');
        $this->titular = $this->plainUser('Professora Titular');
        $this->coTeacher = $this->plainUser('Professor Coadjuvante');
        $this->observer = $this->plainUser('Professora Observadora');
        $this->colleague = $this->plainUser('Colega Sem Turma');
        $this->stranger = User::factory()->create(['name' => 'Professora De Fora']);

        $this->school = $this->institution($this->head, [$this->titular, $this->coTeacher, $this->observer, $this->colleague]);
        $this->class = $this->makeClass($this->school, '8.º B', [
            $this->titular->id => 'owner',
            $this->coTeacher->id => 'co_teacher',
            $this->observer->id => 'observer',
        ]);
        $this->enrolled($this->school, $this->class, 'Aluna Marta', 'active', 1);
    }

    private function prepare(User $user, array $payload = [], ?Organization $organization = null, ?SchoolClass $class = null): Report
    {
        $organization ??= $this->school;

        $this->actAs($user, $organization)
            ->post('/reports', ['type' => 'class_handover', 'class_id' => ($class ?? $this->class)->id, ...$payload])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        return $this->inTenant($organization, fn (): Report => Report::query()->where('type', ReportType::ClassHandover->value)->latest('id')->firstOrFail());
    }

    private function sectionOf(Report $report, SectionKey $key, ?Organization $organization = null): ReportSection
    {
        return $this->inTenant($organization ?? $this->school, fn (): ReportSection => $report->sections()->where('key', $key->value)->firstOrFail());
    }

    // -------------------------------------------------------------- preparar

    #[Test]
    public function the_creation_screen_offers_the_type_without_templates_and_only_the_classes_one_may_prepare_it_for(): void
    {
        $this->actAs($this->titular, $this->school)->get('/reports/novo?type=class_handover')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('reports/Create')
                ->where('type', 'class_handover')
                ->where('availableTypes', fn ($types) => collect($types)->contains(fn ($type) => $type['value'] === 'class_handover' && $type['label'] === 'Passagem de testemunho'))
                ->where('catalogue', fn ($catalogue) => collect($catalogue)->pluck('key')->all() === [
                    'handover_scope', 'handover_class', 'handover_work', 'handover_assessment',
                    'handover_measures', 'handover_students', 'handover_pending', 'handover_note',
                ])
                ->where('templates', [])
                ->where('preferredTemplate', null)
                ->where('today', '2026-10-15')
                ->where('classes.0.can_handover', true));

        $this->actAs($this->observer, $this->school)->get('/reports/novo?type=class_handover')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('classes.0.can_handover', false));
    }

    #[Test]
    public function the_titular_prepares_it_and_by_default_it_covers_the_year_so_far(): void
    {
        $report = $this->prepare($this->titular);

        $this->assertSame(ReportType::ClassHandover, $report->type);
        $this->assertSame((int) $this->titular->id, (int) $report->created_by);
        $this->assertSame('2026-09-14', $report->starts_on->toDateString(), 'o início do ano letivo');
        $this->assertSame('2026-10-15', $report->ends_on->toDateString(), 'hoje, no relógio da organização');
        $this->assertSame('Passagem de testemunho · 8.º B · de 14/09/2026 a 15/10/2026', $report->title);
        $this->assertTrue($report->isDraft());

        $this->actAs($this->titular, $this->school)->get("/reports/{$report->ulid}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('reports/Show')
                ->where('report.is_handover', true)
                ->where('report.type_label', 'Passagem de testemunho')
                // O cabeçalho do documento: o nome, e por baixo a turma e o intervalo, sem
                // repetir nenhum dos dois.
                ->where('heading.title', 'Passagem de testemunho')
                ->where('heading.subtitle', fn (string $subtitle) => str_starts_with($subtitle, '8.º B · ') && str_ends_with($subtitle, ' · De 14/09/2026 a 15/10/2026'))
                ->where('can.update', true)
                ->where('can.finalize', true)
                ->where('canSaveTemplate', ['personal' => false, 'institutional' => false])
                ->where('comparison', null)
                ->where('library', null)
                ->where('enrollments', [])
                ->where('characterisation.available', false));
    }

    #[Test]
    public function a_coteacher_prepares_one_too(): void
    {
        $report = $this->prepare($this->coTeacher);

        $this->assertSame((int) $this->coTeacher->id, (int) $report->created_by);
    }

    #[Test]
    public function an_observer_reads_the_one_the_teacher_prepared_but_never_prepares_edits_finalizes_or_derives(): void
    {
        $this->actAs($this->observer, $this->school)
            ->post('/reports', ['type' => 'class_handover', 'class_id' => $this->class->id])
            ->assertForbidden();
        $this->assertSame(0, $this->inTenant($this->school, fn (): int => Report::query()->count()));

        $report = $this->prepare($this->titular);

        // Enquanto é rascunho, é só do autor (decisão de 2026-12-12): o observador nem o abre.
        $this->actAs($this->observer, $this->school)->get("/reports/{$report->ulid}")->assertForbidden();
        $this->actAs($this->observer, $this->school)->put("/reports/{$report->ulid}", ['teacher_input' => ['handover_note' => 'NOTA-DO-OBSERVADOR']])->assertForbidden();
        $this->actAs($this->observer, $this->school)->post("/reports/{$report->ulid}/finalizar")->assertForbidden();
        $this->actAs($this->observer, $this->school)->post("/reports/{$report->ulid}/derivar")->assertForbidden();

        $this->assertTrue($this->inTenant($this->school, fn (): bool => $report->fresh()->isDraft()));

        // Finalizada pelo autor, lê-a — e continua sem preparar, editar ou derivar.
        $this->actAs($this->titular, $this->school)->post("/reports/{$report->ulid}/finalizar")->assertRedirect();
        $this->actAs($this->observer, $this->school)->get("/reports/{$report->ulid}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.update', false)->where('can.finalize', false));
        $this->actAs($this->observer, $this->school)->post("/reports/{$report->ulid}/derivar")->assertForbidden();
    }

    #[Test]
    public function a_member_who_does_not_teach_the_class_neither_prepares_nor_opens_it(): void
    {
        $report = $this->prepare($this->titular);

        foreach ([$this->colleague, $this->head] as $member) {
            $this->actAs($member, $this->school)
                ->post('/reports', ['type' => 'class_handover', 'class_id' => $this->class->id])
                ->assertForbidden();
            $this->actAs($member, $this->school)->get("/reports/{$report->ulid}")->assertForbidden();
            $this->actAs($member, $this->school)->get("/reports/{$report->ulid}/pdf")->assertForbidden();
            $this->actAs($member, $this->school)->get('/reports')
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('reports', []));
        }
    }

    #[Test]
    public function another_organization_cannot_name_the_class_nor_reach_the_document(): void
    {
        $report = $this->prepare($this->titular);
        $elsewhere = $this->stranger->personalOrganization();

        $this->actAs($this->stranger, $elsewhere)
            ->post('/reports', ['type' => 'class_handover', 'class_id' => $this->class->id])
            ->assertSessionHasErrors('class_id');
        $this->actAs($this->stranger, $elsewhere)->get("/reports/{$report->ulid}")->assertNotFound();
        $this->actAs($this->stranger, $elsewhere)->get("/reports/{$report->ulid}/pdf")->assertNotFound();

        $this->assertSame(1, Report::withoutGlobalScope('organization')->count());
    }

    // ------------------------------------------------- ler, editar, finalizar

    #[Test]
    public function whoever_teaches_the_class_reads_it_and_only_the_author_edits_and_finalizes(): void
    {
        $report = $this->prepare($this->titular, ['handover_note' => 'A turma responde bem a trabalho de pares.']);

        $this->assertSame('A turma responde bem a trabalho de pares.', $this->sectionOf($report, SectionKey::HandoverNote)->body);

        // Enquanto é rascunho, é só do autor (decisão de 2026-12-12): o coprofessor não a
        // lista nem a abre.
        $this->actAs($this->coTeacher, $this->school)->get('/reports')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('reports', []));
        $this->actAs($this->coTeacher, $this->school)->get("/reports/{$report->ulid}")->assertForbidden();
        $this->actAs($this->coTeacher, $this->school)->put("/reports/{$report->ulid}", ['teacher_input' => ['handover_note' => 'REESCRITA-POR-OUTRO']])->assertForbidden();
        $this->actAs($this->coTeacher, $this->school)->post("/reports/{$report->ulid}/finalizar")->assertForbidden();
        $section = $this->sectionOf($report, SectionKey::HandoverScope);
        $this->actAs($this->coTeacher, $this->school)->put("/reports/{$report->ulid}/seccoes/{$section->ulid}", ['body' => 'REESCRITA-POR-OUTRO'])->assertForbidden();

        // O autor reescreve a nota e pede os nomes: guardar regenera.
        $this->actAs($this->titular, $this->school)
            ->put("/reports/{$report->ulid}", ['teacher_input' => ['handover_note' => 'Nota revista pelo autor.'], 'name_students' => true])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame('Nota revista pelo autor.', $this->sectionOf($report, SectionKey::HandoverNote)->body);
        $this->assertTrue($this->inTenant($this->school, fn (): bool => $report->fresh()->namesStudents()));

        $this->actAs($this->titular, $this->school)->post("/reports/{$report->ulid}/finalizar")->assertRedirect();
        $this->assertTrue($this->inTenant($this->school, fn (): bool => $report->fresh()->isFinalized()));

        // Finalizada: o coprofessor — e, numa substituição, quem passa a lecionar a turma — lê-a.
        $this->actAs($this->coTeacher, $this->school)->get('/reports')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('reports.0.ulid', $report->ulid)->where('reports.0.type_label', 'Passagem de testemunho'));
        $this->actAs($this->coTeacher, $this->school)->get("/reports/{$report->ulid}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.update', false)->where('can.finalize', false)->where('can.export', true));
    }

    #[Test]
    public function the_interval_is_the_two_dates_or_the_period_and_never_ends_after_today(): void
    {
        $period = $this->inTenant($this->school, fn (): AcademicPeriod => AcademicPeriod::create([
            'academic_year_id' => $this->class->academic_year_id, 'label' => '1.º Período', 'kind' => AcademicPeriodKind::Term,
            'sequence' => 1, 'starts_on' => '2026-09-14', 'ends_on' => '2026-12-17', 'status' => AcademicPeriodStatus::Open,
        ]));

        $explicit = $this->prepare($this->titular, ['starts_on' => '2026-09-21', 'ends_on' => '2026-10-09']);
        $this->assertSame(['2026-09-21', '2026-10-09'], [$explicit->starts_on->toDateString(), $explicit->ends_on->toDateString()]);
        $this->assertSame('De 21/09/2026 a 09/10/2026', $explicit->scope_label);

        // Um período que ainda decorre lê-se até hoje.
        $ongoing = $this->prepare($this->titular, ['academic_period_id' => $period->id]);
        $this->assertSame(['2026-09-14', '2026-10-15'], [$ongoing->starts_on->toDateString(), $ongoing->ends_on->toDateString()]);
        $this->assertNull($ongoing->academic_period_id, 'o âmbito é o intervalo de datas, não o período');

        $before = $this->inTenant($this->school, fn (): int => Report::query()->count());

        $this->actAs($this->titular, $this->school)
            ->post('/reports', ['type' => 'class_handover', 'class_id' => $this->class->id, 'ends_on' => '2026-10-16'])
            ->assertSessionHasErrors('ends_on');
        $this->actAs($this->titular, $this->school)
            ->post('/reports', ['type' => 'class_handover', 'class_id' => $this->class->id, 'starts_on' => '2026-10-10', 'ends_on' => '2026-10-01'])
            ->assertSessionHasErrors('ends_on');
        $this->actAs($this->titular, $this->school)
            ->post('/reports', ['type' => 'class_handover', 'class_id' => $this->class->id, 'starts_on' => '2026-10-16'])
            ->assertSessionHasErrors('starts_on');

        $this->assertSame($before, $this->inTenant($this->school, fn (): int => Report::query()->count()));
    }

    #[Test]
    public function today_is_the_organizations_day_not_the_servers(): void
    {
        // 00:30 de 16/10 em Lisboa ainda é 15/10 em UTC: o intervalo termina a 16.
        $this->travelTo(Carbon::parse('2026-10-15 23:30:00', 'UTC'));

        $report = $this->prepare($this->titular);

        $this->assertSame('2026-10-16', $report->ends_on->toDateString());
        $this->assertStringContainsString('são os de 16/10/2026', (string) $this->sectionOf($report, SectionKey::HandoverScope)->body);
    }

    // ------------------------------------------------------- finalização e hash

    #[Test]
    public function finalizing_freezes_the_document_with_its_hash_and_later_changes_do_not_reach_it(): void
    {
        $lesson = $this->inTenant($this->school, function (): Lesson {
            $lesson = Lesson::create([
                'class_id' => $this->class->id, 'starts_at' => '2026-10-08 09:30:00', 'ends_at' => '2026-10-08 10:20:00',
                'status' => 'taught', 'outcome' => 'taught', 'lesson_number' => 7, 'created_by' => $this->titular->id,
            ]);
            LessonSummary::create(['lesson_id' => $lesson->id, 'content' => 'SUMARIO-ANTES-DE-FINALIZAR']);

            return $lesson;
        });

        $report = $this->prepare($this->titular, ['handover_note' => 'NOTA-FINALIZADA']);
        $this->actAs($this->titular, $this->school)->post("/reports/{$report->ulid}/finalizar")->assertRedirect();

        $finalized = $this->inTenant($this->school, fn (): Report => $report->fresh());
        $hash = $finalized->document_hash;

        $this->assertTrue($finalized->isFinalized());
        $this->assertTrue($finalized->isIntact());
        $this->assertSame(Report::hashFor($finalized->document), $hash);
        $this->assertSame('class_handover', data_get($finalized->document, 'report.type'));
        $this->assertSame('8.º B', data_get($finalized->document, 'context.class.label'));
        $this->assertSame('NOTA-FINALIZADA', data_get($finalized->document, 'teacher_input.handover_note'));
        $frozen = (string) json_encode($finalized->document, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('SUMARIO-ANTES-DE-FINALIZAR', $frozen);
        $this->assertStringContainsString('NOTA-FINALIZADA', $frozen);

        // O mundo muda; o documento não.
        $this->inTenant($this->school, function () use ($lesson): void {
            $lesson->summary->update(['content' => 'SUMARIO-MUDADO-DEPOIS']);
            $this->class->update(['label' => '8.º Z']);
        });

        $this->actAs($this->titular, $this->school)->get("/reports/{$report->ulid}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('report.status', 'finalized')
                ->where('can.update', false)
                ->where('sections', fn ($sections) => str_contains((string) json_encode($sections, JSON_UNESCAPED_UNICODE), 'SUMARIO-ANTES-DE-FINALIZAR')
                    && ! str_contains((string) json_encode($sections, JSON_UNESCAPED_UNICODE), 'SUMARIO-MUDADO-DEPOIS')));

        // Finalizado não se reescreve, nem pelo autor.
        $this->actAs($this->titular, $this->school)->put("/reports/{$report->ulid}", ['teacher_input' => ['handover_note' => 'OUTRA']])->assertForbidden();
        $this->actAs($this->titular, $this->school)->post("/reports/{$report->ulid}/gerar")->assertForbidden();
        $this->actAs($this->titular, $this->school)->delete("/reports/{$report->ulid}")->assertForbidden();

        $after = $this->inTenant($this->school, fn (): Report => $report->fresh());
        $this->assertSame($hash, $after->document_hash);
        $this->assertTrue($after->isIntact());

        // Corrige-se criando uma nova a partir dela: mesmo intervalo, a nota herdada.
        $this->actAs($this->titular, $this->school)->post("/reports/{$report->ulid}/derivar")->assertRedirect();
        $derived = $this->inTenant($this->school, fn (): Report => Report::query()->where('based_on_report_id', $report->id)->sole());

        $this->assertTrue($derived->isDraft());
        $this->assertSame(ReportType::ClassHandover, $derived->type);
        $this->assertSame([$after->starts_on->toDateString(), $after->ends_on->toDateString()], [$derived->starts_on->toDateString(), $derived->ends_on->toDateString()]);
        $this->assertSame('NOTA-FINALIZADA', $derived->input('handover_note'));
        $this->assertStringContainsString('SUMARIO-MUDADO-DEPOIS', (string) json_encode($this->sectionOf($derived, SectionKey::HandoverWork)->data, JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function the_document_exports_to_pdf_and_word_for_whoever_reads_it(): void
    {
        $report = $this->prepare($this->titular, ['handover_note' => 'Nota para imprimir.']);

        // O rascunho só o autor exporta; finalizada, quem a lê.
        $this->actAs($this->titular, $this->school)->get("/reports/{$report->ulid}/pdf")->assertOk();
        $this->actAs($this->coTeacher, $this->school)->get("/reports/{$report->ulid}/pdf")->assertForbidden();
        $this->actAs($this->titular, $this->school)->post("/reports/{$report->ulid}/finalizar")->assertRedirect();

        foreach ([$this->titular, $this->coTeacher, $this->observer] as $reader) {
            $pdf = $this->actAs($reader, $this->school)->get("/reports/{$report->ulid}/pdf")->assertOk();
            $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
        }

        $this->actAs($this->titular, $this->school)->get("/reports/{$report->ulid}/word")->assertOk();
    }

    // ---------------------------------------------------- turma arquivada

    #[Test]
    public function an_archived_class_keeps_its_handover_readable_and_exportable_and_follows_the_reports_rule_for_new_ones(): void
    {
        $report = $this->prepare($this->titular, ['handover_note' => 'Antes do arquivo.']);
        $this->actAs($this->titular, $this->school)->post("/reports/{$report->ulid}/finalizar")->assertRedirect();

        $this->inTenant($this->school, fn () => $this->class->update(['archived_at' => now()]));

        // Consulta e exportação continuam, para quem leciona a turma.
        $this->actAs($this->titular, $this->school)->get("/reports/{$report->ulid}")->assertOk();
        $this->actAs($this->coTeacher, $this->school)->get("/reports/{$report->ulid}")->assertOk();
        $this->actAs($this->titular, $this->school)->get("/reports/{$report->ulid}/pdf")->assertOk();

        // Gerar segue a regra dos relatórios da turma: um relatório é do autor, não uma
        // escrita na turma — continua possível a quem a leciona sem ser observador.
        $again = $this->prepare($this->titular);
        $this->assertNotSame($report->id, $again->id);
        $this->assertTrue($again->isDraft());
        $this->actAs($this->observer, $this->school)
            ->post('/reports', ['type' => 'class_handover', 'class_id' => $this->class->id])
            ->assertForbidden();
    }

    // ------------------------------------------------------- conta pessoal

    #[Test]
    public function a_personal_account_on_the_base_plan_prepares_finalizes_and_exports_it(): void
    {
        $personal = $this->stranger->personalOrganization();
        $this->subscribeOrganizationTo($personal, 'base');
        $class = $this->makeClass($personal, '5.º C', [$this->stranger->id => 'owner']);
        $this->enrolled($personal, $class, 'Aluno Tiago', 'active', 1);

        $report = $this->prepare($this->stranger, ['handover_note' => 'Para quem me substituir em janeiro.'], $personal, $class);

        $keys = $this->inTenant($personal, fn (): array => $report->sections()->pluck('key')->all());
        $this->assertContains('handover_scope', $keys);
        $this->assertContains('handover_note', $keys);

        $this->actAs($this->stranger, $personal)->get("/reports/{$report->ulid}")->assertOk();
        $this->actAs($this->stranger, $personal)->post("/reports/{$report->ulid}/finalizar")->assertRedirect();
        $this->assertTrue($this->inTenant($personal, fn (): bool => $report->fresh()->isIntact()));
        $this->actAs($this->stranger, $personal)->get("/reports/{$report->ulid}/pdf")->assertOk();
        $this->actAs($this->stranger, $personal)->get("/reports/{$report->ulid}/word")->assertOk();

        // Nada foi transmitido a ninguém: o documento existe só na conta de quem o fez.
        $this->assertSame(1, Report::withoutGlobalScope('organization')->count());
    }

    // -------------------------------------------------------- modelos e IA

    #[Test]
    public function it_has_no_templates_of_any_kind(): void
    {
        $this->seed(ReportTemplatesSeeder::class);
        $this->assertSame(0, ReportTemplate::withoutGlobalScope('organization')->where('report_type', ReportType::ClassHandover->value)->count());
        $this->assertSame(4, ReportTemplate::withoutGlobalScope('organization')->whereNull('organization_id')->count(), 'os quatro modelos de sempre');

        $report = $this->prepare($this->titular);

        $this->actAs($this->head, $this->school)
            ->post('/reports/modelos', ['kind' => 'institutional', 'report_type' => 'class_handover', 'name' => 'Modelo de passagem'])
            ->assertSessionHasErrors('report_type');
        $this->actAs($this->titular, $this->school)
            ->post("/reports/{$report->ulid}/guardar-modelo", ['kind' => 'personal', 'name' => 'Modelo de passagem'])
            ->assertNotFound();
        $this->actAs($this->titular, $this->school)->get('/reports/modelos')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('reportTypes', fn ($types) => ! collect($types)->contains(fn ($type) => $type['value'] === 'class_handover')));

        $this->assertSame(0, ReportTemplate::withoutGlobalScope('organization')->where('report_type', ReportType::ClassHandover->value)->count());
    }

    #[Test]
    public function the_writing_assistant_is_never_offered_and_never_called_for_any_section(): void
    {
        config(['lapis.ai.driver' => 'fake']);
        $engine = new FakeAiTextProvider('modelo-de-teste');
        $this->app->instance(FakeAiTextProvider::class, $engine);

        $report = $this->prepare($this->titular, ['handover_note' => 'NOTA-QUE-NUNCA-SAI-PARA-UM-MOTOR', 'name_students' => true]);

        $this->actAs($this->titular, $this->school)->get("/reports/{$report->ulid}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('ai.available', false)
                ->where('sections', fn ($sections) => collect($sections)->every(fn ($section) => $section['can_rewrite'] === false)));

        $sections = $this->inTenant($this->school, fn () => $report->sections()->get());

        foreach ($sections as $section) {
            $this->actAs($this->titular, $this->school)
                ->post("/reports/{$report->ulid}/seccoes/{$section->ulid}/aperfeicoar", ['mode' => 'clearer'])
                ->assertRedirect()
                ->assertSessionHas('rewriteError')
                ->assertSessionMissing('rewrite');
        }

        $this->assertSame([], $engine->received, 'nenhum pedido chegou ao motor');
        $this->assertSame(0, DB::table('ai_usage_events')->count());
    }
}
