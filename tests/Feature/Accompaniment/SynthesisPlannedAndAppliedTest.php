<?php

namespace Tests\Feature\Accompaniment;

use App\Models\AcademicPeriod;
use App\Models\Accompaniment;
use App\Models\AssessmentAdaptationException;
use App\Models\EvaluationAdaptationCode;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\Intervention;
use App\Models\Organization;
use App\Models\Report;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSynthesisFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * EE21 na síntese de avaliação: em cada medida o previsto, o registado sobre a aplicação e a
 * apreciação da eficácia, sempre separados; as exceções só do autor que leciona a turma, e sem a
 * nota se ele não a pedir; a escolha de medidas e objetivos; e a data dos dados (M5).
 */
class SynthesisPlannedAndAppliedTest extends TestCase
{
    use BuildsSynthesisFixtures, RefreshDatabase;

    private const NOTE = 'NOTA-DA-EXCECAO';

    private const INTERVAL = ['preset' => 'custom', 'starts_on' => '2026-09-14', 'ends_on' => '2026-10-15'];

    private User $author;

    private User $teacher;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Accompaniment $anchor;

    private Intervention $measure;

    private Intervention $other;

    private StudentGoal $goal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();
        $head = $this->plainUser('Responsável Fictícia');
        $this->author = $this->plainUser('Autora Fictícia');
        $this->teacher = $this->plainUser('Professor Fictício');
        $this->school = $this->institution($head, [$this->author, $this->teacher]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->teacher->id => 'owner']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluna Fictícia', number: 3);
        $this->anchor = $this->accompany($this->school, $this->student, $this->author, $head);
        $this->measure = $this->anchoredMeasure($this->school, $this->anchor, ['evaluation_adaptation_code' => EvaluationAdaptationCode::ExtraTime, 'strategy_label' => null]);
        $this->other = $this->anchoredMeasure($this->school, $this->anchor, ['strategy_label' => 'OUTRA-ESTRATEGIA', 'started_on' => '2026-09-25']);
        $this->goal = $this->goalOn($this->school, $this->anchor, attributes: ['description' => 'LER-TEXTOS-CURTOS']);
    }

    private function exception(Intervention $measure, string $title, string $on, InstrumentStatus $status = InstrumentStatus::InCorrection): void
    {
        $this->inTenant($this->school, function () use ($measure, $title, $on, $status): void {
            $period = $this->class->academicYear->periods()->first() ?? AcademicPeriod::factory()->recycle($this->school)->create(['academic_year_id' => $this->class->academic_year_id]);
            $element = Instrument::factory()->recycle($this->school)->create(['class_id' => $this->class->id, 'academic_period_id' => $period->id, 'title' => $title, 'applied_on' => $on, 'status' => $status->value]);
            AssessmentAdaptationException::create([
                'instrument_id' => $element->id, 'enrollment_id' => $this->student->enrollments()->sole()->id, 'intervention_id' => $measure->id,
                'adaptation_code' => 'extra_time', 'outcome' => 'not_applied', 'note' => self::NOTE, 'created_by' => $this->teacher->id,
            ]);
        });
    }

    private function teaches(): void
    {
        $this->inTenant($this->school, fn () => $this->class->teachers()->attach($this->author->id, ['role' => 'co_teacher']));
    }

    private function body(Report $report): string
    {
        return (string) $this->sectionBody($report, 'synthesis_measures');
    }

    #[Test]
    public function without_any_record_nothing_is_said_to_have_been_applied_nor_assessed(): void
    {
        $this->teaches();
        $body = $this->body($this->synthesisBy($this->author, $this->school, $this->student));

        $this->assertSame(2, substr_count($body, "\n— Previsto: "));
        $this->assertSame(2, substr_count($body, "\n— Registado sobre a aplicação: Sem informação registada sobre a aplicação.\n"));
        $this->assertSame(2, substr_count($body, '— Apreciação da eficácia: Não avaliada.'));
    }

    #[Test]
    public function the_author_who_teaches_the_class_gets_the_fact_and_the_note_only_when_asked(): void
    {
        $this->teaches();
        $this->exception($this->measure, 'Teste de leitura', '2026-10-08');
        $this->exception($this->measure, 'Fora do intervalo', '2026-10-16');
        $this->exception($this->measure, 'Anulado', '2026-10-09', InstrumentStatus::Cancelled);
        $this->measureReview($this->school, $this->measure, $this->author, ['implementation' => 'partially', 'effectiveness' => 'partially_effective', 'notes' => 'FUNDAMENTO']);

        $report = $this->synthesisBy($this->author, $this->school, $this->student);
        $body = $this->body($report);
        $this->assertStringContainsString('— Registado sobre a aplicação: Revisão de 10/10/2026: implementação — Parcialmente. «Teste de leitura», de 08/10/2026: Não foi aplicada.', $body);
        $this->assertStringContainsString('— Apreciação da eficácia: Revisão de 10/10/2026: apreciação — Evolução parcial observada; adequação — Continua adequada às necessidades; decisão — Manter; fundamento: «FUNDAMENTO».', $body);
        $this->assertStringNotContainsString('Fora do intervalo', $body);
        $this->assertStringNotContainsString('Anulado', $body);
        $this->assertStringNotContainsString('%', $body, 'Nenhuma percentagem de aplicação.');
        $this->assertStringNotContainsString(self::NOTE, (string) json_encode($report->sections->toArray()));

        $with = $this->synthesisBy($this->author, $this->school, $this->student, self::INTERVAL + ['exception_notes' => true]);
        $this->assertStringContainsString('Não foi aplicada; nota: «'.self::NOTE.'».', $this->body($with));
    }

    /** A mesma frase com e sem exceções: quem só acompanha não fica a saber se existem. */
    #[Test]
    public function who_only_accompanies_reads_a_neutral_sentence_that_reveals_nothing(): void
    {
        $before = $this->body($this->synthesisBy($this->author, $this->school, $this->student));
        $this->exception($this->measure, 'Teste de leitura', '2026-10-08');
        $after = $this->body($this->synthesisBy($this->author, $this->school, $this->student, self::INTERVAL + ['exception_notes' => true]));

        $this->assertSame($before, $after);
        $this->assertStringContainsString('Sem informação sobre a aplicação nas revisões. O que se regista sobre a aplicação em elementos de avaliação é de quem leciona a turma e não se inclui.', $after);
        // Numa medida que não é uma adaptação não há exceções possíveis: nada a ressalvar.
        $this->assertSame(1, substr_count($after, 'Sem informação registada sobre a aplicação.'));
    }

    #[Test]
    public function the_choice_is_read_filtered_kept_and_stated_as_partial(): void
    {
        $choices = $this->actAs($this->author, $this->school)->getJson("/acompanhamento/alunos/{$this->student->ulid}/sinteses/opcoes?".http_build_query(self::INTERVAL))->assertOk()->json();
        $this->assertSame([$this->measure->ulid, $this->other->ulid], array_column($choices['measures'], 'ulid'));
        $this->assertSame([['ulid' => $this->goal->ulid, 'label' => 'LER-TEXTOS-CURTOS']], $choices['goals']);

        $report = $this->synthesisBy($this->author, $this->school, $this->student, self::INTERVAL + ['selection' => ['measures' => [$this->measure->ulid], 'goals' => []]]);
        $all = (string) json_encode($report->sections->toArray(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Síntese parcial, por escolha de quem a preparou: inclui 1 de 2 medidas e 0 de 1 objetivo do intervalo.', $all);
        $this->assertStringNotContainsString('LER-TEXTOS-CURTOS', $all);
        $this->assertStringNotContainsString('OUTRA-ESTRATEGIA', $all);

        // Atualizar os factos e criar uma nova versão mantêm a escolha.
        $this->actAs($this->author, $this->school)->post("/acompanhamento/sinteses/{$report->ulid}/gerar")->assertRedirect();
        $this->actAs($this->author, $this->school)->post("/acompanhamento/sinteses/{$report->ulid}/finalizar")->assertRedirect();
        $this->actAs($this->author, $this->school)->post("/acompanhamento/sinteses/{$report->ulid}/derivar")->assertRedirect();
        $derived = $this->inTenant($this->school, fn (): Report => $this->latestSynthesis($this->school)->load('sections'));
        $this->assertNotSame($report->id, $derived->id);
        $this->assertStringNotContainsString('OUTRA-ESTRATEGIA', (string) json_encode($derived->sections->toArray()));

        $frozen = $this->inTenant($this->school, fn (): Report => $report->refresh());
        $this->assertSame(['Emitido a 15/10/2026, com os dados dessa data.', 'Síntese parcial: inclui só as medidas e os objetivos escolhidos por quem a preparou.'], $frozen->document['notices']);
    }

    #[Test]
    public function choosing_everything_is_not_a_choice_and_an_unknown_or_empty_choice_is_refused(): void
    {
        $everything = ['measures' => [$this->measure->ulid, $this->other->ulid], 'goals' => [$this->goal->ulid]];
        $report = $this->synthesisBy($this->author, $this->school, $this->student, self::INTERVAL + ['selection' => $everything]);
        $this->assertArrayNotHasKey('selection', $report->options);
        $this->assertStringNotContainsString('parcial', (string) $this->sectionBody($report, 'synthesis_scope'));

        $this->prepareSynthesis($this->author, $this->school, $this->student, self::INTERVAL + ['selection' => ['measures' => ['01ARZ3NDEKTSV4RRFFQ69G5FAV'], 'goals' => []]])->assertSessionHasErrors('selection');
        $this->prepareSynthesis($this->author, $this->school, $this->student, self::INTERVAL + ['selection' => ['measures' => [], 'goals' => []]])->assertSessionHasErrors('selection');

        $this->actAs($this->teacher, $this->school)->getJson("/acompanhamento/alunos/{$this->student->ulid}/sinteses/opcoes?".http_build_query(self::INTERVAL))->assertNotFound();
        $this->actAs($this->author, $this->school)->getJson("/acompanhamento/alunos/{$this->student->ulid}/sinteses/opcoes?preset=custom&starts_on=2026-10-10&ends_on=2026-10-01")->assertUnprocessable();
    }

    #[Test]
    public function the_date_of_the_data_is_on_the_screen_the_word_file_and_frozen_when_signed(): void
    {
        $report = $this->synthesisBy($this->author, $this->school, $this->student);
        $this->freezeToday('2026-10-20');

        $this->assertStringContainsString('Calculado com os dados de 15/10/2026.', $this->word($report));
        $this->assertStringContainsString('Calculado com os dados de 15/10/2026.', $this->propsJson($this->actAs($this->author, $this->school)->get("/acompanhamento/sinteses/{$report->ulid}")->assertOk()));
        $this->actAs($this->author, $this->school)->get("/acompanhamento/sinteses/{$report->ulid}/pdf")->assertOk();

        // Finalizada noutro dia sem atualizar: os dados continuam a ser os do dia em que se leram.
        $this->actAs($this->author, $this->school)->post("/acompanhamento/sinteses/{$report->ulid}/finalizar")->assertRedirect();
        $this->freezeToday('2026-11-02');
        $this->assertStringContainsString('Emitido a 20/10/2026, com os dados de 15/10/2026.', $this->word($report));
    }

    /** Um documento finalizado antes desta versão não se reescreve: a linha só aparece no ecrã. */
    #[Test]
    public function a_document_signed_before_this_opens_as_it_was(): void
    {
        $report = $this->synthesisBy($this->author, $this->school, $this->student);
        $this->actAs($this->author, $this->school)->post("/acompanhamento/sinteses/{$report->ulid}/finalizar")->assertRedirect();
        $this->inTenant($this->school, function () use ($report): void {
            $old = $report->refresh()->document;
            unset($old['notices']);
            $old['sections'][4]['body'] = 'TEXTO-DE-UM-SO-PARAGRAFO';
            $signed = new Report;
            $signed->setRawAttributes($report->getAttributes());
            $signed->forceFill(['document' => $old]);
            Report::withoutEvents(fn () => Report::query()->whereKey($report->id)->update(['document' => $signed->getAttributes()['document'], 'document_hash' => Report::hashFor($old)]));
        });

        $word = $this->word($report);
        $this->assertStringContainsString('TEXTO-DE-UM-SO-PARAGRAFO', $word);
        $this->assertStringNotContainsString('Emitido a', $word);
        $this->assertStringContainsString('Emitido a 15/10/2026, com os dados registados até essa data.', $this->propsJson($this->actAs($this->author, $this->school)->get("/acompanhamento/sinteses/{$report->ulid}")->assertOk()));
        $this->assertTrue($this->inTenant($this->school, fn (): bool => $report->refresh()->isIntact()));
    }

    private function word(Report $report): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'lapis-ee21');
        file_put_contents($path, (string) $this->actAs($this->author, $this->school)->get("/acompanhamento/sinteses/{$report->ulid}/word")->assertOk()->getContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $text = strip_tags((string) $zip->getFromName('word/document.xml'));
        $zip->close();
        unlink($path);

        return html_entity_decode($text);
    }
}
