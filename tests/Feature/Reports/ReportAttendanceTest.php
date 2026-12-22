<?php

namespace Tests\Feature\Reports;

use App\Domain\Reporting\SectionCatalogue;
use App\Domain\Reporting\SectionKey;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AttendanceStatus;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LessonAttendance;
use App\Models\LessonStatus;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\ReportType;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Reporting\CreateReport;
use App\Services\Reporting\Export\DocxRenderer;
use App\Services\Reporting\Export\ReportDocumentBuilder;
use App\Services\Reporting\Export\SectionTables;
use App\Services\Reporting\FinalizeReport;
use App\Services\Reporting\Narrative\Absence;
use App\Services\Reporting\ReportCapabilities;
use App\Services\Reporting\Sections\StudentAttendanceAbsences;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use ZipArchive;

/**
 * As secções «Assiduidade» do módulo de relatórios — turma e individual (§ do
 * briefing de assiduidade).
 *
 * TRÊS ESTADOS, NUNCA DOIS: presença, falta e «não registada» são sempre
 * contados à parte, tal como no cartão de Evolução do Aluno e na página da
 * aula. E NÃO REESCREVÍVEL: a secção é uma contagem, e
 * `SectionCatalogue::isRewritable()` deve continuar a dizer que não.
 */
class ReportAttendanceTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected Organization $organization;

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
        $this->givePlan('pro');
    }

    private function givePlan(string $key): void
    {
        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->organization->id],
            [
                'plan_id' => Plan::where('key', $key)->firstOrFail()->id,
                'status' => SubscriptionStatus::Active,
                'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
                'ends_at' => null,
            ],
        );

        app(Entitlements::class)->flush();
    }

    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    private function schoolClass(): SchoolClass
    {
        return $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    private function period(int $sequence): AcademicPeriod
    {
        return $this->asTenant(fn (): AcademicPeriod => $this->schoolClass()->academicYear->periods()->where('sequence', $sequence)->firstOrFail());
    }

    private function enrollment(int $classNumber = 1): Enrollment
    {
        return $this->asTenant(fn (): Enrollment => $this->schoolClass()->enrollments()->where('class_number', $classNumber)->firstOrFail());
    }

    /**
     * Uma aula consolidada (1 presença, 1 falta) dentro do 1.º período, mais
     * uma lecionada sem registo — ambas dentro das datas do período.
     */
    private function seedAttendance(): void
    {
        $this->asTenant(function (): void {
            $class = $this->schoolClass();
            $present = $this->enrollment(1);
            $absent = $this->enrollment(2);

            $recorded = Lesson::create([
                'class_id' => $class->id,
                'starts_at' => $this->period(1)->starts_on->copy()->addDays(5)->setTime(9, 30),
                'ends_at' => $this->period(1)->starts_on->copy()->addDays(5)->setTime(10, 20),
                'lesson_number' => 1,
                'status' => LessonStatus::Taught,
                'attendance_recorded_at' => now(),
                'attendance_recorded_by' => $this->teacher->id,
                'created_by' => $this->teacher->id,
            ]);

            LessonAttendance::create([
                'lesson_id' => $recorded->id,
                'enrollment_id' => $present->id,
                'student_id' => $present->student_id,
                'status' => AttendanceStatus::Present,
                'updated_by' => $this->teacher->id,
            ]);

            LessonAttendance::create([
                'lesson_id' => $recorded->id,
                'enrollment_id' => $absent->id,
                'student_id' => $absent->student_id,
                'status' => AttendanceStatus::Absent,
                'updated_by' => $this->teacher->id,
            ]);

            Lesson::create([
                'class_id' => $class->id,
                'starts_at' => $this->period(1)->starts_on->copy()->addDays(10)->setTime(9, 30),
                'ends_at' => $this->period(1)->starts_on->copy()->addDays(10)->setTime(10, 20),
                'lesson_number' => 2,
                'status' => LessonStatus::Taught,
                'attendance_recorded_at' => null,
                'created_by' => $this->teacher->id,
            ]);

            // Fora do período — nunca deve entrar na contagem escopada.
            Lesson::create([
                'class_id' => $class->id,
                'starts_at' => $this->period(1)->ends_on->copy()->addMonths(6)->setTime(9, 30),
                'ends_at' => $this->period(1)->ends_on->copy()->addMonths(6)->setTime(10, 20),
                'lesson_number' => 3,
                'status' => LessonStatus::Taught,
                'attendance_recorded_at' => null,
                'created_by' => $this->teacher->id,
            ]);
        });
    }

    private function sectionOf(Report $report, SectionKey $key): ?object
    {
        return $this->asTenant(fn () => $report->sections()->where('key', $key->value)->first());
    }

    // ----------------------------------------------------------- catálogo

    #[Test]
    public function neither_attendance_section_is_offered_to_the_writing_assistant(): void
    {
        $this->assertFalse(SectionCatalogue::isRewritable(SectionKey::ClassAttendance));
        $this->assertFalse(SectionCatalogue::isRewritable(SectionKey::StudentAttendance));

        $this->assertNotContains(
            SectionKey::ClassAttendance->value,
            SectionCatalogue::rewritableKeysFor(ReportType::SchoolClass),
        );
        $this->assertNotContains(
            SectionKey::StudentAttendance->value,
            SectionCatalogue::rewritableKeysFor(ReportType::Student),
        );
    }

    #[Test]
    public function a_base_plan_does_not_offer_either_attendance_section(): void
    {
        $this->givePlan('base');

        $classKeys = $this->asTenant(fn () => array_map(
            fn ($definition) => $definition->key,
            app(ReportCapabilities::class)->sectionsFor(ReportType::SchoolClass),
        ));
        $studentKeys = $this->asTenant(fn () => array_map(
            fn ($definition) => $definition->key,
            app(ReportCapabilities::class)->sectionsFor(ReportType::Student),
        ));

        $this->assertNotContains(SectionKey::ClassAttendance, $classKeys);
        $this->assertNotContains(SectionKey::StudentAttendance, $studentKeys);
    }

    // ----------------------------------------------------- relatório de turma

    #[Test]
    public function the_class_report_lists_present_absent_and_not_recorded_per_student(): void
    {
        $this->seedAttendance();

        $report = $this->asTenant(fn (): Report => app(CreateReport::class)->forClass(
            class: $this->schoolClass(),
            author: $this->teacher,
            period: $this->period(1),
            sectionKeys: [SectionKey::ClassIdentification->value, SectionKey::ClassAttendance->value],
        ));

        $section = $this->sectionOf($report, SectionKey::ClassAttendance);

        $this->assertNotNull($section);
        $this->assertNotNull($section->body);

        $rows = collect($section->data['rows']);
        $present = $rows->firstWhere('enrollment_id', $this->enrollment(1)->id);
        $absent = $rows->firstWhere('enrollment_id', $this->enrollment(2)->id);

        $this->assertSame(1, $present['present']);
        $this->assertSame(0, $present['absent']);
        // Não regista nada da aula #2 (sem consolidação): conta como
        // «não registada», nunca como presença.
        $this->assertSame(1, $present['not_recorded']);

        $this->assertSame(0, $absent['present']);
        $this->assertSame(1, $absent['absent']);
        $this->assertSame(1, $absent['not_recorded']);

        $this->assertNotContains(SectionKey::ClassAttendance->value, $section->sources ?? [], 'sources é uma coluna diferente');
    }

    #[Test]
    public function the_class_attendance_scope_never_includes_lessons_outside_the_period(): void
    {
        $this->seedAttendance();

        $report = $this->asTenant(fn (): Report => app(CreateReport::class)->forClass(
            class: $this->schoolClass(),
            author: $this->teacher,
            period: $this->period(1),
            sectionKeys: [SectionKey::ClassIdentification->value, SectionKey::ClassAttendance->value],
        ));

        $section = $this->sectionOf($report, SectionKey::ClassAttendance);
        $rows = collect($section->data['rows']);

        // Cada aluno elegível ganha exatamente UMA aula «não registada» — a
        // #2, dentro do período. A #3, seis meses depois do fim do período,
        // nunca conta para ninguém — daí o máximo de 1, nunca 2.
        $this->assertTrue($rows->every(fn (array $row) => $row['not_recorded'] <= 1));
        $this->assertGreaterThan(0, $rows->sum('not_recorded'));
    }

    // -------------------------------------------------- relatório individual

    #[Test]
    public function the_student_report_narrows_to_that_enrollments_own_attendance(): void
    {
        $this->seedAttendance();
        $absentEnrollment = $this->enrollment(2);

        $report = $this->asTenant(fn (): Report => app(CreateReport::class)->forStudent(
            enrollment: $absentEnrollment,
            author: $this->teacher,
            period: $this->period(1),
            sectionKeys: [SectionKey::StudentIdentification->value, SectionKey::StudentAttendance->value],
        ));

        $section = $this->sectionOf($report, SectionKey::StudentAttendance);

        $this->assertNotNull($section);
        $this->assertSame(1, $section->data['totals']['recorded']);
        $this->assertSame(0, $section->data['totals']['present']);
        $this->assertSame(1, $section->data['totals']['absent']);
        $this->assertSame(1, $section->data['totals']['not_recorded']);
        $this->assertCount(2, $section->data['rows']);
    }

    #[Test]
    public function a_student_with_no_taught_lessons_gets_the_absence_sentence_not_a_zero(): void
    {
        // Um aluno de uma turma diferente, sem nenhuma aula lecionada.
        $otherClass = $this->asTenant(fn (): SchoolClass => SchoolClass::factory()
            ->recycle($this->organization)
            ->create(['academic_year_id' => $this->schoolClass()->academic_year_id]));

        $enrollment = $this->asTenant(function () use ($otherClass): Enrollment {
            $student = Student::factory()->recycle($this->organization)->create();
            StudentIdentity::create([
                'student_id' => $student->id,
                'organization_id' => $this->organization->id,
                'display_name' => 'Sem Aulas',
            ]);

            return Enrollment::create([
                'class_id' => $otherClass->id,
                'student_id' => $student->id,
                'enrolled_on' => '2026-09-01',
                'status' => 'active',
                'is_late_entry' => false,
            ]);
        });

        $report = $this->asTenant(fn (): Report => app(CreateReport::class)->forStudent(
            enrollment: $enrollment,
            author: $this->teacher,
            period: null,
            sectionKeys: [SectionKey::StudentIdentification->value, SectionKey::StudentAttendance->value],
        ));

        $section = $this->sectionOf($report, SectionKey::StudentAttendance);

        $this->assertNotNull($section->body);
        $this->assertSame(StudentAttendanceAbsences::NO_RECORDS, $section->body);
    }

    // ------------------------------------- assiduidade individual: só as faltas

    /**
     * Uma aula consolidada no dia dado, com o estado dado para a inscrição.
     */
    private function consolidatedLesson(Enrollment $enrollment, int $dayOffset, int $hour, int $number, AttendanceStatus $status): void
    {
        $this->asTenant(function () use ($enrollment, $dayOffset, $hour, $number, $status): void {
            $start = $this->period(1)->starts_on->copy()->addDays($dayOffset)->setTime($hour, 0);

            $lesson = Lesson::create([
                'class_id' => $this->schoolClass()->id,
                'starts_at' => $start,
                'ends_at' => $start->copy()->addMinutes(50),
                'lesson_number' => $number,
                'status' => LessonStatus::Taught,
                'attendance_recorded_at' => now(),
                'attendance_recorded_by' => $this->teacher->id,
                'created_by' => $this->teacher->id,
            ]);

            LessonAttendance::create([
                'lesson_id' => $lesson->id,
                'enrollment_id' => $enrollment->id,
                'student_id' => $enrollment->student_id,
                'status' => $status,
                'updated_by' => $this->teacher->id,
            ]);
        });
    }

    private function studentAttendanceSection(Enrollment $enrollment): object
    {
        $report = $this->asTenant(fn (): Report => app(CreateReport::class)->forStudent(
            enrollment: $enrollment,
            author: $this->teacher,
            period: $this->period(1),
            sectionKeys: [SectionKey::StudentIdentification->value, SectionKey::StudentAttendance->value],
        ));

        return $this->sectionOf($report, SectionKey::StudentAttendance);
    }

    #[Test]
    public function several_absences_on_the_same_day_count_individually_and_group_under_one_date(): void
    {
        $enrollment = $this->enrollment(3);

        // Três faltas no mesmo dia, uma noutro, duas presenças e uma aula sem registo.
        $this->consolidatedLesson($enrollment, 3, 9, 14, AttendanceStatus::Absent);
        $this->consolidatedLesson($enrollment, 3, 10, 15, AttendanceStatus::Absent);
        $this->consolidatedLesson($enrollment, 3, 11, 16, AttendanceStatus::Absent);
        $this->consolidatedLesson($enrollment, 7, 9, 17, AttendanceStatus::Absent);
        $this->consolidatedLesson($enrollment, 8, 9, 18, AttendanceStatus::Present);
        $this->consolidatedLesson($enrollment, 9, 9, 19, AttendanceStatus::Present);
        $this->asTenant(fn () => Lesson::create([
            'class_id' => $this->schoolClass()->id,
            'starts_at' => $this->period(1)->starts_on->copy()->addDays(12)->setTime(9, 0),
            'ends_at' => $this->period(1)->starts_on->copy()->addDays(12)->setTime(9, 50),
            'lesson_number' => 20,
            'status' => LessonStatus::Taught,
            'attendance_recorded_at' => null,
            'created_by' => $this->teacher->id,
        ]));

        $section = $this->studentAttendanceSection($enrollment);

        // Cada falta conta uma vez; a aula sem registo não é presença nem falta, mas o total de faltas pode estar incompleto.
        $this->assertSame(
            'Constam 4 faltas nos registos de assiduidade disponíveis. '
            .'Existe uma aula lecionada sem registo de assiduidade, pelo que o total de faltas pode estar incompleto.',
            $section->body,
        );

        $tables = SectionTables::for(SectionKey::StudentAttendance->value, $section->data);

        // Duas datas com falta, por ordem cronológica; presenças e «sem registo» ficam de fora.
        $this->assertSame([[
            'caption' => null,
            'headers' => ['Data', 'Faltas'],
            'rows' => [[$this->dayOfFirstPeriod(3), '3'], [$this->dayOfFirstPeriod(7), '1']],
            'numeric' => [1],
        ]], $tables);
        $this->assertSame(4, array_sum(array_column($tables[0]['rows'], 1)));
    }

    private function dayOfFirstPeriod(int $offset): string
    {
        return $this->asTenant(fn (): string => $this->period(1)->starts_on->copy()->addDays($offset)->format('d/m/Y'));
    }

    #[Test]
    public function one_absence_is_written_in_the_singular(): void
    {
        $enrollment = $this->enrollment(3);
        $this->consolidatedLesson($enrollment, 3, 9, 14, AttendanceStatus::Absent);
        $this->consolidatedLesson($enrollment, 4, 9, 15, AttendanceStatus::Present);

        $section = $this->studentAttendanceSection($enrollment);

        $this->assertSame('O aluno registou uma falta durante o período em análise.', $section->body);
        $this->assertSame([[$this->dayOfFirstPeriod(3), '1']], SectionTables::for(SectionKey::StudentAttendance->value, $section->data)[0]['rows']);
    }

    #[Test]
    public function absences_outside_the_period_or_of_another_student_are_never_counted(): void
    {
        $enrollment = $this->enrollment(3);
        $this->consolidatedLesson($enrollment, 3, 9, 14, AttendanceStatus::Absent);
        // Antes do início do período e muito depois do fim.
        $this->consolidatedLesson($enrollment, -10, 9, 1, AttendanceStatus::Absent);
        $this->consolidatedLesson($enrollment, 300, 9, 90, AttendanceStatus::Absent);
        $this->consolidatedLesson($this->enrollment(4), 5, 9, 15, AttendanceStatus::Absent);

        $section = $this->studentAttendanceSection($enrollment);

        $this->assertSame('O aluno registou uma falta durante o período em análise.', $section->body);
        $this->assertSame([[$this->dayOfFirstPeriod(3), '1']], SectionTables::for(SectionKey::StudentAttendance->value, $section->data)[0]['rows']);
    }

    #[Test]
    public function recorded_attendance_without_absences_says_the_student_has_none(): void
    {
        $enrollment = $this->enrollment(4);
        $this->consolidatedLesson($enrollment, 3, 9, 14, AttendanceStatus::Present);
        $this->consolidatedLesson($enrollment, 4, 9, 15, AttendanceStatus::Present);

        $section = $this->studentAttendanceSection($enrollment);

        $this->assertSame('O aluno não registou faltas durante o período em análise.', $section->body);
        $this->assertSame([], SectionTables::for(SectionKey::StudentAttendance->value, $section->data));
    }

    #[Test]
    public function lessons_taught_without_consolidated_attendance_say_there_are_no_attendance_records(): void
    {
        $enrollment = $this->enrollment(5);
        $this->asTenant(fn () => Lesson::create([
            'class_id' => $this->schoolClass()->id,
            'starts_at' => $this->period(1)->starts_on->copy()->addDays(3)->setTime(9, 0),
            'ends_at' => $this->period(1)->starts_on->copy()->addDays(3)->setTime(9, 50),
            'lesson_number' => 1,
            'status' => LessonStatus::Taught,
            'attendance_recorded_at' => null,
            'created_by' => $this->teacher->id,
        ]));

        $section = $this->studentAttendanceSection($enrollment);

        $this->assertSame(
            ['recorded' => 0, 'present' => 0, 'absent' => 0, 'not_recorded' => 1],
            $section->data['totals'],
        );
        // Nunca fundida com «não registou faltas».
        $this->assertSame(StudentAttendanceAbsences::NO_RECORDS, $section->body);
        $this->assertSame([], SectionTables::for(SectionKey::StudentAttendance->value, $section->data));
    }

    // ------------------------------------------------ três estados da frase

    #[Test]
    public function the_sentence_has_three_states_with_agreement(): void
    {
        $incomplete = ' Existe uma aula lecionada sem registo de assiduidade, pelo que o total de faltas pode estar incompleto.';

        // Completa.
        $this->assertSame('O aluno registou 3 faltas durante o período em análise.', StudentAttendanceAbsences::sentence(['recorded' => 5, 'absent' => 3, 'not_recorded' => 0]));
        $this->assertSame('O aluno registou uma falta durante o período em análise.', StudentAttendanceAbsences::sentence(['recorded' => 5, 'absent' => 1, 'not_recorded' => 0]));
        $this->assertSame('O aluno não registou faltas durante o período em análise.', StudentAttendanceAbsences::sentence(['recorded' => 5, 'absent' => 0, 'not_recorded' => 0]));

        // Incompleta, no singular e no plural.
        $this->assertSame('Constam 3 faltas nos registos de assiduidade disponíveis.'.$incomplete, StudentAttendanceAbsences::sentence(['recorded' => 5, 'absent' => 3, 'not_recorded' => 1]));
        $this->assertSame('Consta uma falta nos registos de assiduidade disponíveis.'.$incomplete, StudentAttendanceAbsences::sentence(['recorded' => 5, 'absent' => 1, 'not_recorded' => 1]));
        $this->assertSame('Não constam faltas nos registos de assiduidade disponíveis.'.$incomplete, StudentAttendanceAbsences::sentence(['recorded' => 5, 'absent' => 0, 'not_recorded' => 1]));
        $this->assertSame(
            'Constam 2 faltas nos registos de assiduidade disponíveis. '
            .'Existem 4 aulas lecionadas sem registo de assiduidade, pelo que o total de faltas pode estar incompleto.',
            StudentAttendanceAbsences::sentence(['recorded' => 5, 'absent' => 2, 'not_recorded' => 4]),
        );

        // Sem registos.
        $this->assertSame(StudentAttendanceAbsences::NO_RECORDS, StudentAttendanceAbsences::sentence(['recorded' => 0, 'absent' => 0, 'not_recorded' => 3]));
    }

    #[Test]
    public function the_new_table_declares_its_numeric_column_and_sums_to_the_sentence(): void
    {
        $enrollment = $this->enrollment(3);
        $this->consolidatedLesson($enrollment, 3, 9, 14, AttendanceStatus::Absent);
        $this->consolidatedLesson($enrollment, 3, 10, 15, AttendanceStatus::Absent);
        $this->consolidatedLesson($enrollment, 5, 9, 16, AttendanceStatus::Absent);

        $section = $this->studentAttendanceSection($enrollment);
        $table = $section->data['tables'][0];

        $this->assertSame([1], $table['numeric']);
        $this->assertSame([1], SectionTables::numericColumns(SectionTables::for(SectionKey::StudentAttendance->value, $section->data)[0]));
        $this->assertSame(3, array_sum(array_column($table['rows'], 1)));
        $this->assertSame('O aluno registou 3 faltas durante o período em análise.', $section->body);
    }

    #[Test]
    public function the_pdf_aligns_the_absences_column_right_including_its_header(): void
    {
        $document = [
            'title' => 'Relatório individual', 'subtitle' => '', 'draft_note' => null, 'notices' => [],
            'identity' => ['name' => 'Escola', 'header_lines' => [], 'footer_note' => null, 'logo' => null],
            'sections' => [[
                'heading' => 'Assiduidade',
                'blocks' => [],
                'tables' => [['caption' => null, 'headers' => ['Data', 'Faltas'], 'rows' => [['01/10/2027', '2']], 'numeric' => [1]]],
            ]],
            'meta' => ['status' => 'draft', 'author' => 'Docente', 'signature_caption' => 'Docente responsável', 'closing' => null],
        ];

        $html = View::make('reports.document', ['document' => $document])->render();

        $this->assertStringContainsString('<th class="">Data</th>', $html);
        $this->assertStringContainsString('<th class="n">Faltas</th>', $html);
        $this->assertStringContainsString('<td class="n">2</td>', $html);
        $this->assertStringContainsString('<td class="">01/10/2027</td>', $html);
    }

    #[Test]
    public function the_word_file_aligns_only_the_declared_numeric_column_right(): void
    {
        $document = [
            'title' => 'Relatório individual', 'subtitle' => '', 'draft_note' => null, 'notices' => [],
            'identity' => ['name' => 'Escola', 'header_lines' => [], 'footer_note' => null, 'logo' => null],
            'sections' => [[
                'heading' => 'Assiduidade',
                'blocks' => [],
                'tables' => [['caption' => null, 'headers' => ['Data', 'Faltas'], 'rows' => [['01/10/2027', '2'], ['02/10/2027', '1']], 'numeric' => [1]]],
            ]],
            'meta' => ['status' => 'draft', 'author' => 'Docente', 'signature_caption' => 'Docente responsável', 'closing' => null],
        ];

        $xml = $this->docxXml($document);

        // Cabeçalho e duas linhas da coluna «Faltas»; a coluna «Data» fica como estava.
        $this->assertSame(3, substr_count($xml, '<w:jc w:val="right"/>'));

        $document['sections'][0]['tables'][0]['numeric'] = [];
        $this->assertSame(0, substr_count($this->docxXml($document), '<w:jc w:val="right"/>'));
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function docxXml(array $document): string
    {
        $path = tempnam(sys_get_temp_dir(), 'lapis-test-docx-');
        file_put_contents($path, app(DocxRenderer::class)->render($document));
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        unlink($path);

        return $xml;
    }

    // ------------------------------------------- relatórios gravados por versões anteriores

    private const OLD_BODY = 'Registaram-se uma presença e duas faltas em 3 aulas com assiduidade consolidada no 1.º Semestre.';

    /**
     * Um rascunho como as versões anteriores o gravaram: frase com presenças e a tabela de três
     * colunas (0.323.0–0.325.0) ou sem tabela (até à 0.322.0), com `rows` e `totals`.
     *
     * @return array{0: Report, 1: array<string, mixed>}
     */
    private function legacyReport(bool $withTables = true): array
    {
        $enrollment = $this->enrollment(6);
        $this->consolidatedLesson($enrollment, 3, 9, 14, AttendanceStatus::Absent);
        $this->consolidatedLesson($enrollment, 3, 10, 15, AttendanceStatus::Absent);
        $this->consolidatedLesson($enrollment, 4, 9, 16, AttendanceStatus::Present);

        $section = $this->studentAttendanceSection($enrollment);
        $data = ['rows' => $section->data['rows'], 'totals' => $section->data['totals']];

        if ($withTables) {
            $data['tables'] = [['caption' => 'Faltas por data', 'headers' => ['Data', 'Faltas', 'Disciplina e aula'], 'rows' => [['x', '2', 'y']]]];
        }

        $this->asTenant(fn () => $section->update(['body' => self::OLD_BODY, 'generated_body' => self::OLD_BODY, 'data' => $data]));

        return [$this->asTenant(fn (): Report => $section->report), $data];
    }

    /**
     * Assina o rascunho antigo tal como estava (o documento fica com o gravado em `$data`).
     *
     * @param  array<string, mixed>  $data
     */
    private function signedAsStored(Report $report, array $data): Report
    {
        $this->asTenant(fn () => app(FinalizeReport::class)->finalize($report->fresh(), $this->teacher));

        return $this->asTenant(function () use ($report, $data): Report {
            $finalized = $report->fresh();
            $document = (array) $finalized->document;

            foreach ($document['sections'] as &$section) {
                if ($section['key'] === SectionKey::StudentAttendance->value) {
                    $section['body'] = self::OLD_BODY;
                    $section['edited'] = false;
                    $section['data'] = $data;
                }
            }
            unset($section);

            $finalized->forceFill(['document' => $document, 'document_hash' => Report::hashFor($document)])->saveQuietly();

            return $finalized->fresh();
        });
    }

    /**
     * O `document` e o `document_hash` tal como estão na BD.
     *
     * @return array{0: mixed, 1: mixed}
     */
    private function rawDocument(Report $report): array
    {
        $row = $this->asTenant(fn () => DB::table('reports')->where('id', $report->id)->first(['document', 'document_hash']));

        return [$row->document, $row->document_hash];
    }

    /**
     * Corre a leitura e as exportações de um finalizado e devolve as instruções de escrita vistas.
     *
     * @return list<string>
     */
    private function writesWhileReading(Report $report): array
    {
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });

        $this->screenSection($report);
        $document = $this->asTenant(fn (): array => app(ReportDocumentBuilder::class)->build($report->fresh()));
        View::make('reports.document', ['document' => $document])->render();
        $this->docxXml($document);

        return $writes;
    }

    private function exportedText(Report $report): string
    {
        return $this->asTenant(fn (): string => (string) json_encode(
            array_column(app(ReportDocumentBuilder::class)->build($report->fresh())['sections'], null, 'heading')['Assiduidade'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));
    }

    /**
     * O que o ecrã recebe do controlador para a assiduidade.
     *
     * @return array<string, mixed>
     */
    private function screenSection(Report $report): array
    {
        $sections = null;

        $this->actingAs($this->teacher)
            ->get(route('reports.show', $report))
            ->assertOk()
            ->assertInertia(function ($page) use (&$sections): void {
                $sections = $page->toArray()['props']['sections'];
            });

        return collect($sections)->firstWhere('key', SectionKey::StudentAttendance->value);
    }

    private function assertShowsOnlyAbsences(string $text): void
    {
        $this->assertStringContainsString('O aluno registou 2 faltas durante o período em análise.', $text);
        $this->assertStringContainsString('["Data","Faltas"]', $text);
        $this->assertStringContainsString('["'.$this->dayOfFirstPeriod(3).'","2"]', $text);
        $this->assertStringContainsString('"numeric":[1]', $text);
        $this->assertStringNotContainsString('presença', $text);
        $this->assertStringNotContainsString('Disciplina e aula', $text);
        $this->assertStringNotContainsString($this->dayOfFirstPeriod(4), $text);
    }

    #[Test]
    public function an_older_draft_is_recomposed_on_reading_and_signs_the_new_model(): void
    {
        [$report] = $this->legacyReport();
        $stored = fn (): ReportSection => $this->asTenant(fn () => $report->sections()->where('key', SectionKey::StudentAttendance->value)->firstOrFail());
        $before = $stored()->getAttributes();

        $this->assertShowsOnlyAbsences($this->exportedText($report));

        $screen = $this->screenSection($report);
        $this->assertSame('O aluno registou 2 faltas durante o período em análise.', $screen['body']);
        $this->assertSame(['Data', 'Faltas'], $screen['data']['tables'][0]['headers']);
        $this->assertSame([1], $screen['data']['tables'][0]['numeric']);

        // Nada do que está gravado no rascunho é reescrito.
        $this->assertSame($before, $stored()->getAttributes());

        // Assinado agora: o documento guarda o que o ecrã mostrava (modelo atual).
        $this->asTenant(fn () => app(FinalizeReport::class)->finalize($report->fresh(), $this->teacher));
        $document = $this->asTenant(fn (): array => (array) $report->fresh()->document);
        $section = collect($document['sections'])->firstWhere('key', SectionKey::StudentAttendance->value);

        $this->assertSame('O aluno registou 2 faltas durante o período em análise.', $section['body']);
        $this->assertSame(['Data', 'Faltas'], $section['data']['tables'][0]['headers']);
        $this->assertSame([1], $section['data']['tables'][0]['numeric']);
        $this->assertShowsOnlyAbsences($this->exportedText($report));
    }

    #[Test]
    public function an_older_draft_with_unrecorded_lessons_reads_as_incomplete(): void
    {
        [$report, $data] = $this->legacyReport();
        $data['totals']['not_recorded'] = 2;
        $this->asTenant(fn () => $report->sections()->where('key', SectionKey::StudentAttendance->value)->firstOrFail()->update(['data' => $data]));

        $this->assertSame(
            'Constam 2 faltas nos registos de assiduidade disponíveis. '
            .'Existem 2 aulas lecionadas sem registo de assiduidade, pelo que o total de faltas pode estar incompleto.',
            $this->screenSection($report)['body'],
        );
    }

    #[Test]
    public function a_signed_report_shows_exactly_what_was_stored_on_every_medium(): void
    {
        [$report, $data] = $this->legacyReport();
        $signed = $this->signedAsStored($report, $data);
        $rawBefore = $this->rawDocument($signed);

        // Ecrã: o texto e a tabela de três colunas gravados, sem `numeric`.
        $screen = $this->screenSection($signed);
        $this->assertSame(self::OLD_BODY, $screen['body']);
        $this->assertSame($data['tables'], $screen['data']['tables']);
        $this->assertCount(3, $screen['data']['tables'][0]['headers']);
        $this->assertSame('Faltas por data', $screen['data']['tables'][0]['caption']);

        // Impressão e PDF (o mesmo HTML) e Word.
        $document = $this->asTenant(fn (): array => app(ReportDocumentBuilder::class)->build($signed->fresh()));
        $html = View::make('reports.document', ['document' => $document])->render();
        $this->assertStringContainsString('Registaram-se uma presença e duas faltas', $html);
        $this->assertStringContainsString('Faltas por data', $html);
        $this->assertStringContainsString('Disciplina e aula', $html);
        $this->assertStringNotContainsString('O aluno registou', $html);

        $xml = $this->docxXml($document);
        $this->assertStringContainsString('Registaram-se uma presença e duas faltas', $xml);
        $this->assertStringContainsString('Disciplina e aula', $xml);
        $this->assertStringContainsString('Faltas por data', $xml);
        // A tabela antiga mantém o alinhamento que tinha (a heurística de colunas numéricas, 3 colunas).
        $this->assertSame(SectionTables::numericColumns($data['tables'][0]), SectionTables::numericColumns(SectionTables::for(SectionKey::StudentAttendance->value, $data)[0]));

        // Nada foi reescrito na base de dados: nem `document`, nem `document_hash`, e o selo mantém-se.
        $this->assertSame([], $this->writesWhileReading($signed));
        $this->assertSame($rawBefore, $this->rawDocument($signed));
        $this->assertTrue($this->asTenant(fn (): bool => $signed->fresh()->isIntact()));
    }

    #[Test]
    public function a_signed_report_keeps_the_teachers_own_text(): void
    {
        [$report, $data] = $this->legacyReport();
        $signed = $this->signedAsStored($report, $data);
        $document = (array) $signed->document;

        foreach ($document['sections'] as &$section) {
            if ($section['key'] === SectionKey::StudentAttendance->value) {
                $section['body'] = 'Texto escrito pelo professor.';
                $section['edited'] = true;
            }
        }
        unset($section);

        $this->asTenant(fn () => $signed->forceFill(['document' => $document, 'document_hash' => Report::hashFor($document)])->saveQuietly());

        $this->assertSame('Texto escrito pelo professor.', $this->screenSection($signed->fresh())['body']);
        $this->assertStringContainsString('Texto escrito pelo professor.', $this->exportedText($signed));
    }

    #[Test]
    public function a_signed_report_stored_without_tables_derives_the_old_three_column_table(): void
    {
        [$report, $data] = $this->legacyReport(withTables: false);
        $signed = $this->signedAsStored($report, $data);
        $rawBefore = $this->rawDocument($signed);

        $screen = $this->screenSection($signed);
        $this->assertSame(self::OLD_BODY, $screen['body']);

        $table = $screen['data']['tables'][0];
        $this->assertSame('Faltas por data', $table['caption']);
        $this->assertSame(['Data', 'Faltas', 'Disciplina e aula'], $table['headers']);
        $this->assertSame($this->dayOfFirstPeriod(3), $table['rows'][0][0]);
        $this->assertSame('2', $table['rows'][0][1]);
        $this->assertArrayNotHasKey('numeric', $table);

        $text = $this->exportedText($signed);
        $this->assertStringContainsString('Registaram-se uma presença e duas faltas', $text);
        $this->assertStringContainsString('Disciplina e aula', $text);
        $this->assertStringNotContainsString('"numeric"', $text);

        $this->assertSame([], $this->writesWhileReading($signed));
        $this->assertSame($rawBefore, $this->rawDocument($signed));
        $this->assertTrue($this->asTenant(fn (): bool => $signed->fresh()->isIntact()));
    }

    #[Test]
    public function text_the_teacher_wrote_is_never_recomposed(): void
    {
        [$report] = $this->legacyReport();
        $this->asTenant(fn () => $report->sections()->where('key', SectionKey::StudentAttendance->value)->firstOrFail()
            ->update(['body' => 'Texto escrito pelo professor.', 'edited' => true]));

        $this->assertStringContainsString('Texto escrito pelo professor.', $this->exportedText($report));
    }

    #[Test]
    public function an_older_sentence_for_a_student_without_lessons_reads_as_no_records(): void
    {
        $this->assertSame(
            StudentAttendanceAbsences::NO_RECORDS,
            StudentAttendanceAbsences::body(SectionKey::StudentAttendance->value, null, Absence::noAttendance(), false),
        );
        // Sem contagens e com outra frase (avaliação intercalar) fica como está.
        $this->assertSame(
            Absence::noData('assiduidade'),
            StudentAttendanceAbsences::body(SectionKey::StudentAttendance->value, null, Absence::noData('assiduidade'), false),
        );
        // O relatório de turma não muda.
        $this->assertSame(
            Absence::noAttendance(),
            StudentAttendanceAbsences::body(SectionKey::ClassAttendance->value, null, Absence::noAttendance(), false),
        );
    }

    // --------------------------------------------------- isolamento entre organizações

    #[Test]
    public function attendance_from_another_organization_never_leaks_into_this_ones_report(): void
    {
        $this->seedAttendance();

        $otherTeacher = User::factory()->create(['email' => 'outra@lapis.test']);
        $otherOrganization = $otherTeacher->personalOrganization();

        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $otherOrganization->id],
            [
                'plan_id' => Plan::where('key', 'pro')->firstOrFail()->id,
                'status' => SubscriptionStatus::Active,
                'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
                'ends_at' => null,
            ],
        );
        app(Entitlements::class)->flush();

        $otherClass = app(CurrentOrganization::class)->runFor($otherOrganization, function () use ($otherOrganization, $otherTeacher): SchoolClass {
            $class = SchoolClass::factory()->recycle($otherOrganization)->create([
                'academic_year_id' => AcademicYear::factory()->recycle($otherOrganization)->create([
                    'starts_on' => '2026-09-01', 'ends_on' => '2027-06-30',
                ])->id,
            ]);
            $class->teachers()->attach($otherTeacher, ['role' => 'owner']);

            return $class;
        });

        $otherEnrollment = app(CurrentOrganization::class)->runFor($otherOrganization, function () use ($otherOrganization, $otherClass): Enrollment {
            $student = Student::factory()->recycle($otherOrganization)->create();
            StudentIdentity::create([
                'student_id' => $student->id,
                'organization_id' => $otherOrganization->id,
                'display_name' => 'De Outra Escola',
            ]);

            return Enrollment::create([
                'class_id' => $otherClass->id,
                'student_id' => $student->id,
                'enrolled_on' => '2026-09-01',
                'status' => 'active',
                'is_late_entry' => false,
            ]);
        });

        $report = app(CurrentOrganization::class)->runFor($otherOrganization, fn (): Report => app(CreateReport::class)->forStudent(
            enrollment: $otherEnrollment,
            author: $otherTeacher,
            period: null,
            sectionKeys: [SectionKey::StudentIdentification->value, SectionKey::StudentAttendance->value],
        ));

        $section = app(CurrentOrganization::class)->runFor($otherOrganization, fn () => $report->sections()->where('key', SectionKey::StudentAttendance->value)->first());

        $this->assertNotNull($section);
        // Nenhuma aula lecionada nesta turma nova — a mesma frase de
        // ausência de `StudentAttendanceComposer`, nunca um total emprestado
        // da organização de origem.
        $this->assertSame(StudentAttendanceAbsences::NO_RECORDS, $section->body);
        $this->assertNull($section->data);
    }

    #[Test]
    public function consulting_and_exporting_a_signed_report_through_the_real_routes_never_changes_the_stored_document(): void
    {
        $enrollment = $this->enrollment(6);
        $this->consolidatedLesson($enrollment, 3, 9, 14, AttendanceStatus::Absent);
        $this->consolidatedLesson($enrollment, 3, 10, 15, AttendanceStatus::Absent);
        $this->consolidatedLesson($enrollment, 4, 9, 16, AttendanceStatus::Present);

        $section = $this->studentAttendanceSection($enrollment);
        $report = $this->asTenant(fn (): Report => $section->report);
        $this->asTenant(fn () => app(FinalizeReport::class)->finalize($report->fresh(), $this->teacher));
        $signed = $this->asTenant(fn (): Report => $report->fresh());

        // O documento congelado já traz a tabela Data | Faltas do modelo atual.
        $frozen = collect(((array) $signed->document)['sections'])->firstWhere('key', SectionKey::StudentAttendance->value);
        $this->assertSame(['Data', 'Faltas'], $frozen['data']['tables'][0]['headers']);
        $this->assertSame([1], $frozen['data']['tables'][0]['numeric']);

        $rawBefore = $this->rawDocument($signed);

        $reportWrites = [];
        DB::listen(function ($query) use (&$reportWrites): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b.*\b(reports|report_sections)\b/is', $query->sql)) {
                $reportWrites[] = $query->sql;
            }
        });

        $this->actingAs($this->teacher)->get(route('reports.show', $signed))->assertOk();

        $pdf = $this->actingAs($this->teacher)->get(route('reports.export.pdf', $signed))->assertOk();
        $this->assertStringStartsWith('%PDF', (string) $pdf->baseResponse->getContent());

        $word = $this->actingAs($this->teacher)->get(route('reports.export.docx', $signed))->assertOk();
        $this->assertStringStartsWith('PK', (string) $word->baseResponse->getContent());

        // Nem o corpo, nem as tabelas congeladas, nem o hash: nada no relatório foi escrito.
        $this->assertSame([], $reportWrites);
        $this->assertSame($rawBefore, $this->rawDocument($signed));
        $this->assertTrue($this->asTenant(fn (): bool => $signed->fresh()->isIntact()));
    }
}
