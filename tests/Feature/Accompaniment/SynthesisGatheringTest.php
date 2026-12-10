<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\Report;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\TimetableActivity;
use App\Models\User;
use App\Services\Reporting\Export\ReportDocumentBuilder;
use App\Services\Reporting\Source\AccompanimentSynthesisSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsDiaryTagFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsSynthesisFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * O QUE UMA SÍNTESE JUNTA (E13, contributo 1, decisão 1): por tipo de informação, só o
 * que a tabela de leitura abre a QUEM a prepara — permitido e negado —, dentro do
 * intervalo, e num número constante de consultas.
 *
 * Cenário (hoje 15/10/2026, uma quinta-feira): a autora tem um apoio à terça, a colega
 * um à quinta, ambos com o aluno desde 14/09; a turma do aluno é lecionada por outro
 * professor. As terças do intervalo 14/09–15/10 são 15/09, 22/09, 29/09, 06/10, 13/10;
 * as quintas, 17/09, 24/09, 01/10, 08/10, 15/10.
 */
class SynthesisGatheringTest extends TestCase
{
    use BuildsDiaryTagFixtures;
    use BuildsSynthesisFixtures;
    use RefreshDatabase;

    private User $head;

    private User $author;

    private User $colleague;

    private User $former;

    private User $classTeacher;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Accompaniment $authors;

    private Accompaniment $colleagues;

    private TimetableActivity $authorSupport;

    private TimetableActivity $colleagueSupport;

    private StudentGoal $goal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->author = $this->plainUser('Autora Fictícia');
        $this->colleague = $this->plainUser('Colega Fictícia');
        $this->former = $this->plainUser('Antiga Profissional');
        $this->classTeacher = $this->plainUser('Professor da Turma');

        $this->school = $this->institution($this->head, [$this->author, $this->colleague, $this->former, $this->classTeacher]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->classTeacher->id => 'owner']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluno Fictício Síntese', number: 3);

        $this->authors = $this->accompany($this->school, $this->student, $this->author, $this->head);
        $this->colleagues = $this->accompany($this->school, $this->student, $this->colleague, $this->head, ['responsibility' => 'tutoring']);
        $formers = $this->accompany($this->school, $this->student, $this->former, $this->head);
        $this->inTenant($this->school, fn () => $formers->forceFill(['ends_on' => '2026-10-02', 'ended_at' => now(), 'ended_by' => $this->head->id])->save());

        $this->authorSupport = $this->support($this->author, $this->school);
        $this->join($this->school, $this->authorSupport, $this->student);
        $this->colleagueSupport = $this->support($this->colleague, $this->school, ['day_of_week' => 4, 'title' => 'Apoio da Colega']);
        $this->join($this->school, $this->colleagueSupport, $this->student);

        $this->goal = $this->goalOn($this->school, $this->authors, attributes: ['description' => 'LER-TEXTOS-CURTOS', 'indicator_type' => 'qualitative_scale']);
        $this->observationOn($this->school, $this->goal, $this->author, ['observed_on' => '2026-10-01', 'scale_level' => 'emerging', 'autonomy_level' => 'frequent_support', 'note' => 'NOTA-PRIMEIRA']);
        $this->observationOn($this->school, $this->goal, $this->colleague, ['observed_on' => '2026-10-12', 'scale_level' => 'developing', 'autonomy_level' => 'occasional_support', 'note' => 'NOTA-ULTIMA']);
        $this->observationOn($this->school, $this->goal, $this->author, ['observed_on' => '2026-09-01', 'note' => 'NOTA-FORA-DO-INTERVALO']);
        $this->reviewOn($this->school, $this->goal, $this->author);

        // Um objetivo da antiga profissional, não partilhado: é história de outro autor.
        $history = $this->goalOn($this->school, $formers, attributes: ['description' => 'OBJETIVO-HISTORIA-OUTRO', 'strategies' => 'ESTRATEGIA-HISTORIA-OUTRO']);
        $this->observationOn($this->school, $history, $this->former, ['observed_on' => '2026-09-25', 'note' => 'NOTA-HISTORIA-DE-OUTRO']);

        $mine = $this->personalTag($this->school, $this->author, 'ETIQUETA-DA-AUTORA');
        $hers = $this->personalTag($this->school, $this->colleague, 'ETIQUETA-DA-COLEGA');

        $first = $this->sessionRow($this->school, $this->author, $this->authorSupport->id, $this->student, '2026-09-22', [
            'summary' => 'SUMARIO-DA-AUTORA', 'next_steps' => 'PASSOS-DA-AUTORA-ANTIGOS',
        ], ['presence' => 'present', 'appraisal' => 'with_difficulty', 'observation' => 'OBS-DA-AUTORA']);
        $this->inTenant($this->school, function () use ($first, $mine): void {
            $first->tags()->attach([$mine->id, $this->systemTag('reading_reeducation')->id]);
            $first->workedGoals()->attach($this->goal->id);
        });
        $this->sessionRow($this->school, $this->author, $this->authorSupport->id, $this->student, '2026-09-29', ['status' => 'partial'], ['presence' => 'partial', 'appraisal' => 'with_some_support']);
        $this->sessionRow($this->school, $this->author, $this->authorSupport->id, $this->student, '2026-10-06', ['status' => 'not_held', 'not_held_reason' => 'teacher_absent'], null);
        $last = $this->sessionRow($this->school, $this->author, $this->authorSupport->id, $this->student, '2026-10-13', ['next_steps' => 'PASSOS-DA-AUTORA-RECENTES'], ['presence' => 'absent']);
        $this->inTenant($this->school, fn () => $last->tags()->attach($this->systemTag('reading_reeducation')->id));

        $hersSession = $this->sessionRow($this->school, $this->colleague, $this->colleagueSupport->id, $this->student, '2026-10-08', [
            'summary' => 'SUMARIO-DA-COLEGA', 'next_steps' => 'PASSOS-DA-COLEGA-NAO-PARTILHADOS',
        ], ['presence' => 'present', 'appraisal' => 'as_expected', 'observation' => 'OBS-DA-COLEGA']);
        $this->inTenant($this->school, function () use ($hersSession, $hers): void {
            $hersSession->tags()->attach($hers->id);
            $hersSession->workedGoals()->attach($this->goal->id);
        });
        $this->sessionRow($this->school, $this->colleague, $this->colleagueSupport->id, $this->student, '2026-10-01', ['status' => 'not_held', 'not_held_reason' => 'students_absent'], null);
        // Fora do intervalo.
        $this->sessionRow($this->school, $this->author, null, $this->student, '2026-09-10', [], ['presence' => 'present', 'observation' => 'OBS-FORA-DO-INTERVALO']);

        // Medidas: uma ancorada no aluno (com revisão sem apreciação), e três da turma.
        $anchored = $this->anchoredMeasure($this->school, $this->authors);
        $this->measureReview($this->school, $anchored, $this->author);
        $classMeasure = $this->measureFor($this->school, $this->class, $this->student, $this->classTeacher, [
            'strategy_label' => 'ESTRATEGIA-DA-TURMA', 'available_for_reports' => true,
        ]);
        $this->measureReview($this->school, $classMeasure, $this->classTeacher, ['notes' => 'NOTA-REVISAO-TURMA', 'effectiveness' => 'effective']);
        $this->measureFor($this->school, $this->class, $this->student, $this->classTeacher, [
            'strategy_label' => 'ESTRATEGIA-CONCLUIDA', 'available_for_reports' => true, 'status' => 'concluded', 'concluded_on' => '2026-10-01',
        ]);
        $this->measureFor($this->school, $this->class, $this->student, $this->classTeacher, [
            'strategy_label' => 'ESTRATEGIA-RESERVADA', 'available_for_reports' => false,
        ]);
    }

    private function everything(Report $report): string
    {
        return (string) json_encode($report->sections->map(fn ($section) => [$section->body, $section->data])->all(), JSON_UNESCAPED_UNICODE);
    }

    #[Test]
    public function sessions_presences_and_reasons_are_counted_from_what_the_author_may_read(): void
    {
        $report = $this->synthesisBy($this->author, $this->school, $this->student);
        $facts = $this->inTenant($this->school, fn () => app(AccompanimentSynthesisSource::class)->factsFor($report));

        $this->assertSame(10, $facts['sessions']['foreseen']);
        $this->assertSame(6, $facts['sessions']['recorded']);
        $this->assertSame(['done' => 3, 'partial' => 1, 'not_held' => 2, 'planned' => 0], $facts['sessions']['by_status']);
        // Só o motivo da sessão da PRÓPRIA; o da colega conta-se sem se dizer.
        $this->assertSame([['label' => 'Docente ausente', 'count' => 1]], $facts['sessions']['not_held_reasons']);
        $this->assertSame(1, $facts['sessions']['not_held_reasons_not_shown']);
        $this->assertSame(['present' => 2, 'partial' => 1, 'absent' => 1], $facts['sessions']['presence']);
        // 15/09, 17/09, 24/09 e 15/10 (hoje, por registar) — previstas sem registo.
        $this->assertSame(4, $facts['sessions']['without_record']);
    }

    #[Test]
    public function tags_are_read_only_from_the_authors_own_sessions(): void
    {
        $report = $this->synthesisBy($this->author, $this->school, $this->student);
        $all = $this->everything($report);

        $this->assertStringNotContainsString('ETIQUETA-DA-COLEGA', $all);

        $facts = $this->inTenant($this->school, fn () => app(AccompanimentSynthesisSource::class)->factsFor($report));
        $this->assertSame(2, collect($facts['tags'])->firstWhere('label', 'Reeducação da leitura')['sessions'] ?? null);
        // As do sistema pelo nome; as pessoais só contadas (uma sessão da autora tem uma).
        $this->assertSame(['Reeducação da leitura'], array_column($facts['tags'], 'label'));
        $this->assertSame(1, $facts['personal_tag_sessions']);

        // A colega conta as suas, sem as nomear, e não lê as da autora.
        $hers = $this->everything($this->synthesisBy($this->colleague, $this->school, $this->student));
        $this->assertStringNotContainsString('ETIQUETA-DA-COLEGA', $hers);
        $this->assertStringNotContainsString('ETIQUETA-DA-AUTORA', $hers);
        $this->assertStringContainsString('1 registo com etiquetas pessoais', $hers);
    }

    /**
     * ETIQUETAS PESSOAIS: SÓ O DONO (§10.16). A síntese lê-a quem acompanha o aluno — o nome
     * de uma etiqueta pessoal não chega ao texto, às tabelas, ao PDF, ao Word nem às props
     * da página, nem para a autora nem para a outra profissional; chega a contagem.
     */
    #[Test]
    public function a_personal_tag_is_counted_and_its_name_never_reaches_the_synthesis(): void
    {
        $report = $this->synthesisBy($this->author, $this->school, $this->student);
        $url = "/acompanhamento/sinteses/{$report->ulid}";

        $all = $this->everything($report);
        $this->assertStringNotContainsString('ETIQUETA-DA-AUTORA', $all);
        $this->assertStringContainsString('1 registo com etiquetas pessoais', $all);
        $this->assertStringContainsString('"Registos com etiquetas pessoais","1"', $all);
        $this->assertStringContainsString('Reeducação da leitura', $all);

        $check = function () use ($report, $url): void {
            foreach ([$this->author, $this->colleague] as $reader) {
                $props = $this->propsJson($this->actAs($reader, $this->school)->get($url)->assertOk());
                $this->assertStringNotContainsString('ETIQUETA-DA-AUTORA', $props);
                $this->assertStringContainsString('1 registo com etiquetas pessoais', $props);

                $docx = $this->actAs($reader, $this->school)->get("{$url}/word")->assertOk();
                $xml = $this->docxText((string) $docx->getContent());
                $this->assertStringNotContainsString('ETIQUETA-DA-AUTORA', $xml);
                $this->assertStringContainsString('1 registo com etiquetas pessoais', $xml);

                $this->actAs($reader, $this->school)->get("{$url}/pdf")->assertOk();
            }

            // O PDF imprime o HTML do mesmo documento.
            $html = $this->inTenant($this->school, function () use ($report): string {
                $fresh = Report::query()->with(['sections', 'author', 'student.identity', 'organization.identity'])->findOrFail($report->id);

                return View::make('reports.document', ['document' => app(ReportDocumentBuilder::class)->build($fresh)])->render();
            });
            $this->assertStringNotContainsString('ETIQUETA-DA-AUTORA', $html);
            $this->assertStringContainsString('1 registo com etiquetas pessoais', $html);
        };

        $check();

        // Finalizada (documento congelado), o mesmo.
        $this->actAs($this->author, $this->school)->post("{$url}/finalizar")->assertRedirect();
        $check();
    }

    private function docxText(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sintese');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        @unlink($path);

        return $xml;
    }

    #[Test]
    public function observations_appraisals_and_next_steps_follow_the_student_slice(): void
    {
        $all = $this->everything($this->synthesisBy($this->author, $this->school, $this->student));

        // A fatia do aluno, de qualquer autor (SUPPORT_STUDENT_SLICE, DIARY_APPRAISAL).
        $this->assertStringContainsString('OBS-DA-AUTORA', $all);
        $this->assertStringContainsString('OBS-DA-COLEGA', $all);
        $this->assertStringContainsString('Conforme esperado', $all);
        // Os próximos passos de outro autor só quando partilhados; o sumário nunca.
        $this->assertStringContainsString('PASSOS-DA-AUTORA-RECENTES', $all);
        $this->assertStringNotContainsString('PASSOS-DA-COLEGA-NAO-PARTILHADOS', $all);
        $this->assertStringNotContainsString('SUMARIO-DA-AUTORA', $all);
        $this->assertStringNotContainsString('SUMARIO-DA-COLEGA', $all);
        // Fora do intervalo, nada.
        $this->assertStringNotContainsString('OBS-FORA-DO-INTERVALO', $all);
        $this->assertStringNotContainsString('NOTA-FORA-DO-INTERVALO', $all);

        // A colega não lê os próximos passos não partilhados da autora.
        $hers = $this->everything($this->synthesisBy($this->colleague, $this->school, $this->student));
        $this->assertStringNotContainsString('PASSOS-DA-AUTORA', $hers);
        $this->assertStringContainsString('PASSOS-DA-COLEGA-NAO-PARTILHADOS', $hers);
    }

    #[Test]
    public function a_shared_next_step_of_another_author_is_read(): void
    {
        $this->inTenant($this->school, fn () => DB::table('timetable_activity_sessions')
            ->where('user_id', $this->colleague->id)->whereDate('occurs_on', '2026-10-08')->update(['share_next_steps' => true]));

        $this->assertStringContainsString('PASSOS-DA-COLEGA-NAO-PARTILHADOS', $this->everything($this->synthesisBy($this->author, $this->school, $this->student)));
    }

    #[Test]
    public function goals_active_in_full_and_another_authors_history_without_its_content(): void
    {
        $report = $this->synthesisBy($this->author, $this->school, $this->student);
        $all = $this->everything($report);

        $this->assertStringContainsString('LER-TEXTOS-CURTOS', $all);
        $this->assertStringContainsString('NOTA-PRIMEIRA', $all);
        $this->assertStringContainsString('NOTA-ULTIMA', $all);
        $this->assertStringContainsString('FUNDAMENTO-DA-REVISAO', $all);
        $this->assertStringNotContainsString('OBJETIVO-HISTORIA-OUTRO', $all);
        $this->assertStringNotContainsString('NOTA-HISTORIA-DE-OUTRO', $all);
        $this->assertStringNotContainsString('ESTRATEGIA-HISTORIA-OUTRO', $all);

        $facts = $this->inTenant($this->school, fn () => app(AccompanimentSynthesisSource::class)->factsFor($report));
        $goal = collect($facts['goals'])->firstWhere('description', 'LER-TEXTOS-CURTOS');
        $this->assertSame(2, $goal['sessions_worked']);
        $this->assertSame(['2026-10-01', '2026-10-12'], array_column($goal['observations'], 'date'));
    }

    #[Test]
    public function class_measures_the_author_does_not_teach_appear_only_when_active_and_without_detail(): void
    {
        $report = $this->synthesisBy($this->author, $this->school, $this->student);
        $all = $this->everything($report);

        // A ancorada no aluno: por inteiro, com a revisão e «Não avaliada» sem apreciação.
        $this->assertStringContainsString('ESTRATEGIA-ANCORADA', $all);
        $this->assertStringContainsString('FUNDAMENTO-DA-MEDIDA', $all);
        $this->assertStringContainsString('apreciação — Não avaliada', $all);
        // As da turma: só a ativa, sem estratégia nem revisões; a reservada conta-se.
        $this->assertStringNotContainsString('ESTRATEGIA-DA-TURMA', $all);
        $this->assertStringNotContainsString('NOTA-REVISAO-TURMA', $all);
        $this->assertStringNotContainsString('Evolução favorável observada', $all);
        $this->assertStringNotContainsString('ESTRATEGIA-CONCLUIDA', $all);
        $this->assertStringNotContainsString('ESTRATEGIA-RESERVADA', $all);
        $this->assertStringContainsString('1 medida da turma não está disponível para documentos', $all);

        $facts = $this->inTenant($this->school, fn () => app(AccompanimentSynthesisSource::class)->factsFor($report));
        $this->assertCount(2, $facts['measures']);
        $this->assertSame([true, false], array_column($facts['measures'], 'detail'));
    }

    #[Test]
    public function an_author_who_also_teaches_the_class_reads_its_measures_in_full_as_recorded(): void
    {
        $this->inTenant($this->school, fn () => $this->class->teachers()->attach($this->author->id, ['role' => 'co_teacher']));

        $all = $this->everything($this->synthesisBy($this->author, $this->school, $this->student));

        $this->assertStringContainsString('ESTRATEGIA-DA-TURMA', $all);
        $this->assertStringContainsString('NOTA-REVISAO-TURMA', $all);
        $this->assertStringContainsString('Evolução favorável observada', $all);
        $this->assertStringContainsString('ESTRATEGIA-CONCLUIDA', $all);
        $this->assertStringNotContainsString('ESTRATEGIA-RESERVADA', $all);
    }

    #[Test]
    public function the_interval_boundaries_are_inclusive_dates(): void
    {
        $report = $this->synthesisBy($this->author, $this->school, $this->student, ['preset' => 'custom', 'starts_on' => '2026-09-22', 'ends_on' => '2026-10-08']);
        $facts = $this->inTenant($this->school, fn () => app(AccompanimentSynthesisSource::class)->factsFor($report));

        $this->assertSame(['2026-09-22', '2026-09-29', '2026-10-01', '2026-10-06', '2026-10-08'], array_column($facts['sessions']['rows'], 'date'));
        $goal = collect($facts['goals'])->firstWhere('description', 'LER-TEXTOS-CURTOS');
        $this->assertSame(['2026-10-01'], array_column($goal['observations'], 'date'));
        $this->assertSame(['PASSOS-DA-AUTORA-ANTIGOS'], array_column($facts['next_steps'], 'text'));
    }

    #[Test]
    public function the_interval_is_read_in_the_organizations_timezone(): void
    {
        // 15/10 às 12:00 em UTC já é 16/10 em Kiritimati (UTC+14).
        $this->travelTo(Carbon::parse('2026-10-15 12:00:00', 'UTC'));
        $this->inTenant($this->school, fn () => $this->school->forceFill(['timezone' => 'Pacific/Kiritimati'])->save());

        $page = $this->propsJson($this->actAs($this->author, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertOk());
        $this->assertStringContainsString('"key":"last_30_days","label":"Últimos 30 dias","starts_on":"2026-09-17","ends_on":"2026-10-16"', $page);

        // O dia de hoje da organização é aceite; o seguinte não.
        $this->prepareSynthesis($this->author, $this->school, $this->student, ['preset' => 'custom', 'starts_on' => '2026-10-01', 'ends_on' => '2026-10-16'])
            ->assertSessionHasNoErrors();
        $this->prepareSynthesis($this->author, $this->school, $this->student, ['preset' => 'custom', 'starts_on' => '2026-10-01', 'ends_on' => '2026-10-17'])
            ->assertSessionHasErrors('preset');
        $this->prepareSynthesis($this->author, $this->school, $this->student, ['preset' => 'custom', 'starts_on' => '2026-10-10', 'ends_on' => '2026-10-01'])
            ->assertSessionHasErrors('preset');
    }

    #[Test]
    public function gathering_costs_the_same_number_of_queries_whatever_the_number_of_records(): void
    {
        $report = $this->synthesisBy($this->author, $this->school, $this->student);
        $small = $this->queriesFor($report);

        // Mais sessões (noutro apoio do mesmo dia da semana), objetivos, observações e medidas.
        $more = $this->support($this->author, $this->school, ['title' => 'Segundo apoio']);
        $this->join($this->school, $more, $this->student);

        foreach (['2026-09-15', '2026-09-22', '2026-09-29', '2026-10-13'] as $day) {
            $this->sessionRow($this->school, $this->author, $more->id, $this->student, $day, ['next_steps' => 'MAIS-PASSOS'], ['presence' => 'present', 'appraisal' => 'as_expected', 'observation' => 'MAIS-OBS']);
        }

        foreach (range(1, 3) as $index) {
            $goal = $this->goalOn($this->school, $this->authors, attributes: ['description' => "OBJETIVO-{$index}"]);
            $this->observationOn($this->school, $goal, $this->author, ['observed_on' => '2026-10-0'.$index]);
            $this->reviewOn($this->school, $goal, $this->author);
            $measure = $this->anchoredMeasure($this->school, $this->authors);
            $this->measureReview($this->school, $measure, $this->author);
        }

        $this->assertSame($small, $this->queriesFor($report));
    }

    private function queriesFor(Report $report): int
    {
        return $this->inTenant($this->school, function () use ($report): int {
            $fresh = Report::query()->findOrFail($report->id);
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(AccompanimentSynthesisSource::class)->factsFor($fresh);
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        });
    }
}
