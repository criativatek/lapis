<?php

namespace Tests\Feature\Reports\Handover;

use App\Domain\Reporting\SectionKey;
use App\Models\ClassNotebookEntry;
use App\Models\EnrollmentCharacterisation;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\InstrumentStatus;
use App\Models\InstrumentStudentComment;
use App\Models\LessonNotHeldCause;
use App\Models\LessonPlan;
use App\Models\LessonReminder;
use App\Models\LessonSequence;
use App\Models\LessonSummary;
use App\Models\Report;
use App\Models\TeacherAbsenceReason;
use App\Models\TeacherStrikeSituation;
use App\Services\Ai\Providers\FakeAiTextProvider;
use App\Services\Reporting\FinalizeReport;
use App\Services\Reporting\Sections\SectionComposerRegistry;
use App\Services\Reporting\Source\ClassHandoverSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Reports\Handover\Concerns\BuildsHandoverFixtures;
use Tests\TestCase;

/**
 * O QUE NUNCA ENTRA numa síntese de passagem de testemunho (E15-6, E15-4): um teste por
 * tipo privado. Cada um grava o dado com uma marca reconhecível, prepara a síntese COM os
 * nomes pedidos (o caso mais largo), finaliza-a, e procura a marca em tudo o que o
 * documento diz — título, contributos, secções (texto e factos) e documento congelado.
 *
 * O que é do acompanhamento individual tem o seu ficheiro (ClassHandoverAccompanimentPrivacyTest).
 */
class ClassHandoverPrivacyTest extends TestCase
{
    use BuildsHandoverFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // O relógio pára aqui, ANTES de qualquer dado (26/10/2026, 16:40 em Lisboa).
        $this->bootHandoverFixtures();
    }

    /** A síntese mais larga possível — com nomes —, já finalizada: tudo o que ela diz. */
    private function everythingAHandoverSays(): string
    {
        $report = $this->handover(['name_students' => true]);
        $draft = $this->everythingIn($report);

        $this->inTenant($this->organization, fn (): Report => app(FinalizeReport::class)->finalize($report->fresh(), $this->teacher));

        return $draft.$this->everythingIn($report);
    }

    #[Test]
    public function personal_lesson_reminders_never_enter(): void
    {
        $lesson = $this->lessonFor($this->schoolClass, '2026-10-20 10:00:00', 50, ['status' => 'taught', 'outcome' => 'taught', 'lesson_number' => 5]);
        $this->summarise($lesson, 'SUMARIO-PARTILHADO-DA-TURMA');
        $this->inTenant($this->organization, fn () => LessonReminder::create([
            'lesson_id' => $lesson->id, 'user_id' => $this->teacher->id, 'body' => 'LEMBRETE-PESSOAL-SECRETO',
        ]));

        $everything = $this->everythingAHandoverSays();

        $this->assertStringContainsString('SUMARIO-PARTILHADO-DA-TURMA', $everything, 'o sumário é da turma e entra');
        $this->assertStringNotContainsString('LEMBRETE-PESSOAL-SECRETO', $everything);
    }

    #[Test]
    public function the_class_notebook_never_enters(): void
    {
        $this->inTenant($this->organization, fn () => ClassNotebookEntry::create([
            'class_id' => $this->schoolClass->id, 'author_id' => $this->teacher->id, 'title' => 'CADERNO-TITULO-SECRETO', 'body' => 'CADERNO-PRIVADO-SECRETO', 'is_pinned' => true,
        ]));

        $everything = $this->everythingAHandoverSays();

        $this->assertStringNotContainsString('CADERNO-TITULO-SECRETO', $everything);
        $this->assertStringNotContainsString('CADERNO-PRIVADO-SECRETO', $everything);
    }

    #[Test]
    public function private_comments_and_internal_notes_on_assessment_elements_never_enter(): void
    {
        $ana = $this->enroll('Ana Costa', ['class_number' => 1]);
        $instrument = $this->instrumentFor($this->schoolClass, 'Ficha de leitura', '2026-10-20', InstrumentStatus::InCorrection);
        $this->inTenant($this->organization, function () use ($instrument, $ana): void {
            $instrument->update(['internal_notes' => 'NOTA-INTERNA-DO-ELEMENTO-SECRETA']);
            InstrumentStudentComment::create([
                'instrument_id' => $instrument->id, 'enrollment_id' => $ana->id, 'body' => 'COMENTARIO-PRIVADO-SECRETO', 'lock_version' => 1, 'created_by' => $this->teacher->id,
            ]);
        });

        $everything = $this->everythingAHandoverSays();

        $this->assertStringContainsString('Ficha de leitura', $everything, 'o elemento entra pelo título');
        $this->assertStringNotContainsString('COMENTARIO-PRIVADO-SECRETO', $everything);
        $this->assertStringNotContainsString('NOTA-INTERNA-DO-ELEMENTO-SECRETA', $everything);
    }

    #[Test]
    public function personal_lesson_sequences_and_lesson_plans_never_enter(): void
    {
        $future = $this->lessonFor($this->schoolClass, '2026-11-03 10:00:00');
        $past = $this->lessonFor($this->schoolClass, '2026-10-20 10:00:00', 50, ['status' => 'taught', 'outcome' => 'taught']);

        $this->inTenant($this->organization, function () use ($future, $past): void {
            $sequence = LessonSequence::create([
                'user_id' => $this->teacher->id, 'subject_id' => $this->schoolClass->subject_id,
                'academic_year_id' => $this->schoolClass->academic_year_id, 'name' => 'SEQUENCIA-PESSOAL-SECRETA',
            ]);
            $sequence->items()->create(['position' => 1, 'summary' => 'ITEM-DA-SEQUENCIA-SECRETO']);
            LessonPlan::create(['lesson_id' => $future->id, 'planned_summary' => 'PLANO-FUTURO-SECRETO', 'created_by' => $this->teacher->id]);
            LessonPlan::create(['lesson_id' => $past->id, 'planned_summary' => 'PLANO-PASSADO-SECRETO', 'created_by' => $this->teacher->id]);
        });

        $everything = $this->everythingAHandoverSays();

        foreach (['SEQUENCIA-PESSOAL-SECRETA', 'ITEM-DA-SEQUENCIA-SECRETO', 'PLANO-FUTURO-SECRETO', 'PLANO-PASSADO-SECRETO'] as $private) {
            $this->assertStringNotContainsString($private, $everything);
        }
    }

    #[Test]
    public function the_reason_for_an_absence_and_the_cause_of_a_lesson_not_held_never_enter(): void
    {
        $recorded = ['outcome_recorded_at' => '2026-10-23 12:00:00', 'outcome_recorded_by' => $this->teacher->id];

        $this->lessonFor($this->schoolClass, '2026-10-19 10:00:00', 50, $recorded + ['outcome' => 'teacher_absent', 'outcome_reason' => 'training']);
        $this->lessonFor($this->schoolClass, '2026-10-20 10:00:00', 50, $recorded + ['outcome' => 'not_held', 'outcome_cause' => 'strike', 'outcome_teacher_situation' => 'adhered']);
        $this->lessonFor($this->schoolClass, '2026-10-21 10:00:00', 50, $recorded + ['outcome' => 'not_held', 'outcome_cause' => 'other', 'outcome_cause_note' => 'CAUSA-ESCRITA-SECRETA']);
        $this->lessonFor($this->schoolClass, '2026-10-22 10:00:00', 50, $recorded + ['outcome' => 'not_held', 'outcome_cause' => 'weather_closure']);

        $report = $this->handover(['name_students' => true]);
        $everything = $this->everythingIn($report);

        // As quatro contam-se, somadas, sem distinguir a ausência do professor do resto.
        $this->assertContains(['Não lecionadas', '4'], $this->tablesOf($report, SectionKey::HandoverWork)['Aulas no período de referência']);
        $this->assertStringContainsString('4 não lecionadas', $this->bodyOf($report, SectionKey::HandoverWork));

        $this->assertStringNotContainsString('CAUSA-ESCRITA-SECRETA', $everything);
        $this->assertStringNotContainsStringIgnoringCase('greve', $everything);
        $this->assertStringNotContainsStringIgnoringCase('ausente', $everything);
        $this->assertStringNotContainsStringIgnoringCase('ausência', $everything);

        foreach ([...LessonNotHeldCause::cases(), ...TeacherAbsenceReason::cases(), ...TeacherStrikeSituation::cases()] as $case) {
            $this->assertStringNotContainsString($case->label(), $everything, "o rótulo «{$case->label()}» não pode sair");
        }
    }

    #[Test]
    public function only_the_summary_text_of_a_lesson_enters_never_its_resources_homework_or_legacy_notes(): void
    {
        $lesson = $this->lessonFor($this->schoolClass, '2026-10-20 10:00:00', 50, ['status' => 'taught', 'outcome' => 'taught']);
        $this->inTenant($this->organization, function () use ($lesson): void {
            $summary = LessonSummary::create(['lesson_id' => $lesson->id, 'content' => 'SUMARIO-PARTILHADO-DA-TURMA', 'resources' => 'RECURSOS-DA-AULA-SECRETOS', 'homework' => 'TPC-DA-AULA-SECRETO']);
            DB::table('lesson_summaries')->where('id', $summary->id)->update(['private_notes' => 'NOTAS-PRIVADAS-ANTIGAS-SECRETAS']);
        });

        $everything = $this->everythingAHandoverSays();

        $this->assertStringContainsString('SUMARIO-PARTILHADO-DA-TURMA', $everything);

        foreach (['RECURSOS-DA-AULA-SECRETOS', 'TPC-DA-AULA-SECRETO', 'NOTAS-PRIVADAS-ANTIGAS-SECRETAS'] as $private) {
            $this->assertStringNotContainsString($private, $everything);
        }
    }

    #[Test]
    public function free_text_about_a_student_never_enters_even_with_names(): void
    {
        $ana = $this->enroll('Ana Costa', ['class_number' => 1, 'late_entry_note' => 'NOTA-DE-ENTRADA-SECRETA', 'import_note' => 'NOTA-DE-IMPORTACAO-SECRETA']);

        $this->inTenant($this->organization, function () use ($ana): void {
            foreach (['2026-10-01', '2026-10-02', '2026-10-05'] as $date) {
                EvidenceRecord::create(['class_id' => $this->schoolClass->id, 'enrollment_id' => $ana->id, 'occurred_at' => $date, 'kind' => EvidenceKind::Difficulty, 'description' => 'REGISTO-SOBRE-O-ALUNO-SECRETO', 'created_by' => $this->teacher->id]);
            }

            $characterisation = new EnrollmentCharacterisation;
            $characterisation->forceFill(['enrollment_id' => $ana->id, 'strengths' => 'CARACTERIZACAO-DO-ALUNO-SECRETA', 'updated_by' => $this->teacher->id, 'last_updated_at' => now()])->save();
        });
        $this->measure(['motive_label' => 'MOTIVO-LIVRE-DA-MEDIDA', 'strategy_label' => 'ESTRATEGIA-LIVRE-DA-MEDIDA'], [$ana]);

        $everything = $this->everythingAHandoverSays();

        $this->assertStringContainsString('Ana Costa', $everything, 'com a opção, o nome entra na lista das medidas');

        foreach ([
            'NOTA-DE-ENTRADA-SECRETA', 'NOTA-DE-IMPORTACAO-SECRETA', 'REGISTO-SOBRE-O-ALUNO-SECRETO', 'CARACTERIZACAO-DO-ALUNO-SECRETA',
            'TITULO-LIVRE-DA-MEDIDA', 'DESCRICAO-LIVRE-DA-MEDIDA', 'OBJETIVO-LIVRE-DA-MEDIDA', 'MOTIVO-LIVRE-DA-MEDIDA', 'ESTRATEGIA-LIVRE-DA-MEDIDA',

        ] as $private) {
            $this->assertStringNotContainsString($private, $everything);
        }
    }

    #[Test]
    public function composing_and_finalizing_never_touch_an_ai_engine(): void
    {
        config(['lapis.ai.driver' => 'fake']);
        $engine = new FakeAiTextProvider('modelo-de-teste');
        $this->app->instance(FakeAiTextProvider::class, $engine);

        $ana = $this->enroll('Ana Costa');
        $this->measure([], [$ana]);
        $this->summarise($this->lessonFor($this->schoolClass, '2026-10-20 10:00:00', 50, ['status' => 'taught', 'outcome' => 'taught']));

        $this->everythingAHandoverSays();

        $this->assertSame([], $engine->received);
        $this->assertSame(0, DB::table('ai_usage_events')->count());
    }

    #[Test]
    public function the_envelope_carries_no_text_from_the_records(): void
    {
        $ana = $this->enroll('Ana Costa');
        $this->measure([], [$ana]);
        $report = $this->handover(['name_students' => true]);

        $this->inTenant($this->organization, function () use ($report): void {
            $report->update(['teacher_input' => ['handover_note' => 'NOTA-DE-QUEM-PASSA-SECRETA']]);
        });

        // O título e o âmbito vão para a lista, para o separador do browser e para o nome
        // do ficheiro: a turma e as datas, nunca um aluno nem a nota.
        $row = (array) DB::table('reports')->where('id', $report->id)->first();

        $this->assertSame('Passagem de testemunho · 7.º A · de 01/09/2026 a 26/10/2026', $row['title']);
        $this->assertSame('De 01/09/2026 a 26/10/2026', $row['scope_label']);
        $this->assertStringNotContainsString('Ana Costa', (string) json_encode($row, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('NOTA-DE-QUEM-PASSA-SECRETA', (string) json_encode($row, JSON_UNESCAPED_UNICODE));
    }

    /**
     * A GUARDA ESTRUTURAL. Os testes acima provam que cada dado não sai; este prova que o
     * código da síntese nem sequer os nomeia — a fonte e os composers não importam os
     * modelos privados nem leem as colunas reservadas. Quem um dia os acrescentar tem de
     * vir aqui apagar uma linha, e de explicar porquê.
     *
     * @return array<string, array{string}>
     */
    public static function privateThings(): array
    {
        return [
            'lembretes pessoais' => ['LessonReminder'],
            'caderno da turma' => ['ClassNotebookEntry'],
            'comentários privados nos elementos' => ['InstrumentStudentComment'],
            'notas internas dos elementos' => ['internal_notes'],
            'sequências pessoais' => ['LessonSequence'],
            'planos de aula' => ['LessonPlan'],
            'motivo da ausência do professor' => ['outcome_reason'],
            'causa de uma aula não realizada' => ['outcome_cause'],
            'especificação perante a greve' => ['outcome_teacher_situation'],
            'causa agregada das aulas não realizadas' => ["['causes']"],
            'notas antigas do sumário' => ['private_notes'],
            'diário do acompanhamento' => ['SupportSession'],
            'apoios do acompanhamento' => ['StudentSupport'],
            'objetivos do aluno' => ['StudentGoal'],
            'caderneta do aluno' => ['StudentNotebookEntry'],
            'pedidos de colaboração' => ['CollaborationRequest'],
            'perfil pedagógico do aluno' => ['StudentPedagogicalProfile'],
            'acompanhamentos' => ['Accompaniment'],
            'medidas ancoradas no aluno' => ['AnchoredMeasuresForClass'],
            'caracterização por aluno' => ['EnrollmentCharacterisation'],
            'descrição dos registos' => ['EvidenceRecord'],
            'motor de IA' => ['AiGateway'],
            'assistente de redação' => ['ReportWritingAssistant'],
        ];
    }

    #[Test]
    #[DataProvider('privateThings')]
    public function the_source_and_the_composers_never_name_a_private_thing(string $needle): void
    {
        $files = [(string) (new \ReflectionClass(ClassHandoverSource::class))->getFileName()];

        foreach (SectionComposerRegistry::COMPOSERS as $composer) {
            if (str_contains($composer, '\\Handover\\')) {
                $files[] = (string) (new \ReflectionClass($composer))->getFileName();
            }
        }

        $this->assertCount(9, $files, 'a fonte e os oito composers');

        foreach ($files as $file) {
            // Só o código conta: os comentários explicam precisamente o que não se lê.
            $code = implode('', array_map(
                fn ($token): string => is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token,
                token_get_all((string) file_get_contents($file)),
            ));

            $this->assertStringNotContainsString($needle, $code, basename($file).' não pode referir «'.$needle.'»');
        }
    }
}
