<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\AcademicYear;
use App\Models\AuditEvent;
use App\Models\EducationLevel;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationGrid;
use App\Models\HigherEducationGridStudent;
use App\Models\HigherEducationImprovement;
use App\Models\HigherEducationRegime;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

/**
 * B-1 — o encerramento de uma conta pessoal apaga os textos livres do Ensino Superior: a
 * justificação de cada acréscimo de melhoria passa a um marcador fixo cifrado e a justificação
 * e o motivo de cada linha do histórico das classificações ficam vazios. Tudo o resto — notas,
 * faltas, exames, valores dos acréscimos, estados e o histórico (valores, estados, autor, data) —
 * fica exatamente como estava, e a conta de outra pessoa não é tocada. Só dados fictícios.
 */
class HigherEducationAccountClosureTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    private const MARKERS = [
        'JUSTIFICACAO-PRIMEIRA', 'JUSTIFICACAO-CORRIGIDA', 'JUSTIFICACAO-RETIRADA', 'JUSTIFICACAO-QUE-FICA',
        'MOTIVO-DA-DECISAO',
    ];

    private const STRANGER_TEXT = 'JUSTIFICACAO-DE-OUTRA-CONTA';

    /** The tables the closure rewrites, and every other Higher Education table it must leave alone. */
    private const TABLES = [
        'higher_education_regimes', 'higher_education_components', 'higher_education_component_scores',
        'higher_education_improvements', 'higher_education_exam_attempts', 'higher_education_score_events',
    ];

    #[Test]
    public function the_free_texts_go_and_the_grades_absences_exams_states_and_history_stay(): void
    {
        $this->scenario();
        $organization = $this->heOrganization;
        $teacher = $this->heTeacher;

        $before = $this->skeleton($organization);
        $eventsWithText = DB::table('higher_education_score_events')
            ->where('organization_id', $organization->id)
            ->where(fn ($query) => $query->whereNotNull('justification')->orWhereNotNull('reason'))
            ->count();
        $this->assertGreaterThanOrEqual(5, $eventsWithText, 'O cenário tem de deixar textos no histórico.');
        // Two the teacher wrote, plus the zeros of the bulk closing (a fixed system text): all go.
        $improvements = DB::table('higher_education_improvements')->where('organization_id', $organization->id)->count();
        $this->assertGreaterThanOrEqual(3, $improvements);

        $removed = app(AnonymiseClosedAccount::class)->execute($teacher);

        $this->assertSame($improvements, $removed['higher_education_improvement_texts']);
        $this->assertSame($eventsWithText, $removed['higher_education_score_event_texts']);

        // Nenhum texto sobrevive, nem em claro nem dentro de um envelope cifrado.
        $left = $this->everythingLeft($organization);
        foreach (self::MARKERS as $marker) {
            $this->assertStringNotContainsString($marker, $left, $marker);
        }

        // A justificação de um acréscimo é obrigatória: fica o marcador fixo, cifrado em repouso.
        foreach (DB::table('higher_education_improvements')->where('organization_id', $organization->id)->pluck('justification') as $stored) {
            $this->assertNotSame(AnonymiseClosedAccount::ERASED_HIGHER_EDUCATION_JUSTIFICATION, $stored, 'Nunca texto em claro numa coluna cifrada.');
            $this->assertSame(AnonymiseClosedAccount::ERASED_HIGHER_EDUCATION_JUSTIFICATION, Crypt::decryptString((string) $stored));
        }
        $this->assertSame(
            array_fill(0, $improvements, AnonymiseClosedAccount::ERASED_HIGHER_EDUCATION_JUSTIFICATION),
            $this->inTenant($organization, fn () => HigherEducationImprovement::query()->orderBy('id')->pluck('justification')->all()),
            'O modelo continua a ler a linha.',
        );

        $this->assertSame(0, DB::table('higher_education_score_events')
            ->where('organization_id', $organization->id)
            ->where(fn ($query) => $query->whereNotNull('justification')->orWhereNotNull('reason'))
            ->count());

        // O esqueleto: tudo o que não é texto livre fica byte a byte igual.
        $this->assertSame($before, $this->skeleton($organization));
    }

    #[Test]
    public function the_previous_names_and_numbers_of_the_corrections_are_erased_and_the_rows_stay(): void
    {
        $this->higherUnit(1);
        $this->heAct()->put("/superior/unidades/{$this->heClass->ulid}/estudantes/{$this->heEnrollments[0]->ulid}", [
            'name' => 'Nome Corrigido', 'number' => 'F77', 'seen_name' => 'Estudante Fictício 1', 'seen_number' => 'F01',
        ])->assertSessionHasNoErrors();

        $removed = app(AnonymiseClosedAccount::class)->execute($this->heTeacher);

        $this->assertSame(1, $removed['higher_education_correction_texts']);
        $row = DB::table('higher_education_corrections')->sole();
        $this->assertSame([null, null, null], [$row->previous, $row->new, $row->reason]);
    }

    #[Test]
    public function the_comments_about_students_in_the_grids_are_erased(): void
    {
        $this->higherUnit(1);
        $this->inTenant($this->heOrganization, function (): void {
            $grid = HigherEducationGrid::create(['class_id' => $this->heClass->id, 'season' => 'normal']);
            HigherEducationGridStudent::create(['grid_id' => $grid->id, 'enrollment_id' => $this->heEnrollments[0]->id, 'status' => 'pending', 'version' => 0, 'comment' => 'COMENTARIO-FICTICIO', 'comment_version' => 1]);
        });

        $removed = app(AnonymiseClosedAccount::class)->execute($this->heTeacher);

        $this->assertSame(1, $removed['higher_education_grid_comments']);
        $this->assertNull(DB::table('higher_education_grid_students')->sole()->comment);
    }

    #[Test]
    public function another_account_keeps_its_higher_education_texts_untouched(): void
    {
        $this->higherUnit(1);
        $this->grade('12.00', '14.00', ['value' => '0.50', 'justification' => self::STRANGER_TEXT])->assertSessionHasNoErrors();
        $stranger = $this->heOrganization;
        $strangerRows = $this->rawRows($stranger);

        $this->scenario();
        app(AnonymiseClosedAccount::class)->execute($this->heTeacher);

        $this->assertSame($strangerRows, $this->rawRows($stranger), 'A outra conta fica byte a byte como estava.');
        $this->assertSame(self::STRANGER_TEXT, $this->inTenant($stranger, fn () => HigherEducationImprovement::query()->sole()->justification));
        $this->assertSame(self::STRANGER_TEXT, Crypt::decryptString((string) DB::table('higher_education_score_events')
            ->where('organization_id', $stranger->id)->where('subject', 'improvement')->value('justification')));
    }

    #[Test]
    public function the_same_person_teaching_in_an_institution_leaves_the_institutional_data_untouched(): void
    {
        // A conta pessoal com o superior, e a MESMA pessoa como membro de uma instituição onde
        // também lança classificações, acréscimos e decisões de exame do superior.
        $this->scenario();
        $person = $this->heTeacher;
        $personal = $this->heOrganization;

        $head = User::factory()->create(['name' => 'Responsável Fictícia']);
        $school = $this->institution($head, [$person]);
        $this->overrideModule($school, 'higher_education', true);
        app(Entitlements::class)->flush();
        $this->unitIn($school, $head, $person);
        $this->grade('12.00', '14.00', ['value' => '0.50', 'justification' => 'JUSTIFICACAO-INSTITUCIONAL'], 0)->assertSessionHasNoErrors();
        $this->grade('13.00', '15.00', ['value' => '1.00', 'justification' => 'RETIRADA-INSTITUCIONAL'], 1)->assertSessionHasNoErrors();
        $this->grade('13.00', '15.00', ['value' => null, 'justification' => null], 1)->assertSessionHasNoErrors();
        // Reprovado nas provas, para o exame e a decisão sobre a tentativa que conta.
        $this->grade('6.00', '7.00', null, 1)->assertSessionHasNoErrors();
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames", ['enrollment' => $this->heEnrollments[1]->ulid, 'season' => 'normal', 'taken_on' => '2027-01-20', 'score' => '12.00', 'status' => 'recorded'])->assertSessionHasNoErrors();
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames", ['enrollment' => $this->heEnrollments[1]->ulid, 'season' => 'appeal', 'taken_on' => '2027-02-05', 'score' => '15.00', 'status' => 'recorded'])->assertSessionHasNoErrors();
        $attempt = $this->inTenant($school, fn () => HigherEducationExamAttempt::query()->where('score', '15.00')->sole());
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames/decisao", [
            'enrollment' => $this->heEnrollments[1]->ulid, 'attempt' => $attempt->ulid, 'reason' => 'MOTIVO-INSTITUCIONAL',
        ])->assertSessionHasNoErrors();

        $institutional = $this->rawRows($school);
        $this->assertNotEmpty($institutional['higher_education_improvements']);
        $this->assertSame(
            [(int) $person->id],
            array_values(array_unique(array_map(fn (array $row): int => (int) $row['recorded_by'], $institutional['higher_education_score_events']))),
            'Na instituição, o histórico é desta pessoa.',
        );
        $institutionalEnrollments = DB::table('enrollments')->where('organization_id', $school->id)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();

        $removed = app(AnonymiseClosedAccount::class)->execute($person);

        // A conta pessoal perde os textos…
        $this->assertGreaterThan(0, $removed['higher_education_improvement_texts']);
        $this->assertStringNotContainsString('JUSTIFICACAO-PRIMEIRA', $this->everythingLeft($personal));
        $this->assertStringNotContainsString('MOTIVO-DA-DECISAO', $this->everythingLeft($personal));

        // …e a instituição fica byte a byte como estava, textos e autoria incluídos.
        $this->assertSame($institutional, $this->rawRows($school), 'Os dados do superior da instituição não mudam.');
        $this->assertSame($institutionalEnrollments, DB::table('enrollments')->where('organization_id', $school->id)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all());
        $left = $this->everythingLeft($school);
        foreach (['JUSTIFICACAO-INSTITUCIONAL', 'RETIRADA-INSTITUCIONAL', 'MOTIVO-INSTITUCIONAL'] as $marker) {
            $this->assertStringContainsString($marker, $left, $marker);
        }
        $this->assertSame('JUSTIFICACAO-INSTITUCIONAL', $this->inTenant($school, fn () => HigherEducationImprovement::query()->where('enrollment_id', $this->heEnrollments[0]->id)->sole()->justification));
    }

    #[Test]
    public function the_closure_audit_carries_the_counts_and_no_text(): void
    {
        $this->scenario();

        $removed = app(AnonymiseClosedAccount::class)->execute($this->heTeacher);

        $event = AuditEvent::withoutGlobalScopes()->where('event', 'account.closure_executed')->sole();
        $properties = (array) $event->properties;
        $this->assertSame($removed['higher_education_improvement_texts'], $properties['higher_education_improvement_texts']);
        $this->assertGreaterThan(0, $properties['higher_education_improvement_texts']);
        $this->assertSame($removed['higher_education_score_event_texts'], $properties['higher_education_score_event_texts']);
        $this->assertGreaterThan(0, $properties['higher_education_score_event_texts']);

        $all = (string) json_encode(AuditEvent::withoutGlobalScopes()->get()->toArray(), JSON_UNESCAPED_UNICODE);
        foreach ([...self::MARKERS, AnonymiseClosedAccount::ERASED_HIGHER_EDUCATION_JUSTIFICATION] as $marker) {
            $this->assertStringNotContainsString($marker, $all, $marker);
        }
    }

    #[Test]
    public function a_personal_account_without_higher_education_closes_with_zero_counts(): void
    {
        $user = User::factory()->create(['name' => 'Professora Sem Superior']);

        $removed = app(AnonymiseClosedAccount::class)->execute($user);

        $this->assertSame(0, $removed['higher_education_improvement_texts']);
        $this->assertSame(0, $removed['higher_education_score_event_texts']);
    }

    /**
     * Quatro estudantes pelo caminho da docente: notas, uma falta, um acréscimo corrigido, um
     * acréscimo retirado (o motivo do histórico guarda o texto anterior), um que fica, o fecho
     * coletivo, duas tentativas de exame e a decisão sobre a que conta, com o seu motivo.
     */
    private function scenario(): void
    {
        $this->higherUnit(4);
        $this->grade('12.00', '14.00', ['value' => '0.50', 'justification' => 'JUSTIFICACAO-PRIMEIRA'], 0)->assertSessionHasNoErrors();
        $this->grade('12.00', '14.00', ['value' => '0.30', 'justification' => 'JUSTIFICACAO-CORRIGIDA'], 0)->assertSessionHasNoErrors();
        $this->grade('13.00', '15.00', ['value' => '1.00', 'justification' => 'JUSTIFICACAO-RETIRADA'], 1)->assertSessionHasNoErrors();
        $this->grade('13.00', '15.00', ['value' => null, 'justification' => null], 1)->assertSessionHasNoErrors();
        $this->grade('6.00', '7.00', null, 2)->assertSessionHasNoErrors();
        $this->grade('10.00', null, null, 3, 'absent')->assertSessionHasNoErrors();
        $this->grade('10.00', null, ['value' => '1.50', 'justification' => 'JUSTIFICACAO-QUE-FICA'], 3, 'absent')->assertSessionHasNoErrors();

        $this->assertSame(1, DB::table('higher_education_score_events')->where('action', 'improvement_cleared')->count());

        $closing = $this->unitProps()['improvementClosing'];
        if ($closing['pending'] !== []) {
            $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/melhorias/concluir", [
                'operation' => (string) Str::ulid(), 'pending' => $closing['pending'], 'fingerprint' => $closing['fingerprint'],
            ])->assertSessionHasNoErrors();
        }

        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames", ['enrollment' => $this->heEnrollments[2]->ulid, 'season' => 'normal', 'taken_on' => '2027-01-20', 'score' => '12.00', 'status' => 'recorded'])->assertSessionHasNoErrors();
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames", ['enrollment' => $this->heEnrollments[2]->ulid, 'season' => 'appeal', 'taken_on' => '2027-02-05', 'score' => '15.00', 'status' => 'recorded'])->assertSessionHasNoErrors();
        $attempt = $this->inTenant($this->heOrganization, fn () => HigherEducationExamAttempt::query()->where('score', '15.00')->sole());
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames/decisao", [
            'enrollment' => $this->heEnrollments[2]->ulid, 'attempt' => $attempt->ulid, 'reason' => 'MOTIVO-DA-DECISAO',
        ])->assertSessionHasNoErrors();

        $this->assertSame('absent', DB::table('higher_education_component_scores')->where('enrollment_id', $this->heEnrollments[3]->id)->where('component_id', $this->heComponents[1]->id)->value('status'));
    }

    /**
     * Uma unidade do superior numa organização dada (aqui, a instituição), pelo mesmo percurso
     * HTTP da docente, com dois estudantes: o titular `$owner` abre o ano e `$teacher` faz o resto.
     */
    private function unitIn(Organization $organization, User $owner, User $teacher): void
    {
        $this->acceptHigherEducationConditions($organization);
        $this->heTeacher = $teacher;
        $this->heOrganization = $organization;

        // Numa instituição, o ano letivo é do titular (AcademicYearPolicy::create); a unidade
        // cria-a qualquer membro, que fica como seu titular — o modelo de acesso existente.
        $this->actAs($owner, $organization)->post('/superior/anos', ['label' => '2026/2027 Institucional', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'institution_name' => 'Instituição Fictícia'])->assertRedirect()->assertSessionHasNoErrors();
        $year = $this->inTenant($organization, fn () => AcademicYear::query()->where('education_level', EducationLevel::Higher)->sole());
        // A disciplina também é do titular (SubjectPolicy::create): existe já, como numa instituição
        // a sério, e o membro abre a sua unidade sobre ela.
        $this->inTenant($organization, fn () => Subject::create(['name' => 'Unidade Institucional', 'code' => 'UI01']));
        $this->heAct()->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Unidade Institucional', 'code' => 'UI01', 'label' => 'Turma Institucional'])->assertRedirect()->assertSessionHasNoErrors();
        $this->heClass = $this->inTenant($organization, fn () => SchoolClass::query()->where('academic_year_id', $year->id)->sole());
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/regime/modelo", ['template' => 'two_exams_minimums_improvement'])->assertSessionHasNoErrors();
        foreach ([1, 2] as $index) {
            $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/estudantes", ['name' => "Estudante Institucional {$index}", 'number' => "I0{$index}"])->assertSessionHasNoErrors();
        }

        $this->heComponents = $this->inTenant($organization, fn () => HigherEducationRegime::query()->where('class_id', $this->heClass->id)->sole()->components()->get()->all());
        $this->heEnrollments = $this->inTenant($organization, fn () => $this->heClass->enrollments()->orderBy('id')->get()->all());
    }

    /**
     * Every Higher Education row of the organization, without the two free-text columns of the
     * history and the justification of the improvements — what the closure must not change.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function skeleton(Organization $organization): array
    {
        $skeleton = [];

        foreach (self::TABLES as $table) {
            $skeleton[$table] = DB::table($table)->where('organization_id', $organization->id)->orderBy('id')->get()
                ->map(function (object $row) use ($table): array {
                    $columns = (array) $row;
                    if ($table === 'higher_education_score_events') {
                        unset($columns['justification'], $columns['reason']);
                    }
                    if ($table === 'higher_education_improvements') {
                        unset($columns['justification']);
                    }

                    return $columns;
                })->all();
        }

        $skeleton['enrollments'] = DB::table('enrollments')->where('organization_id', $organization->id)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();

        return $skeleton;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function rawRows(Organization $organization): array
    {
        $rows = [];

        foreach (self::TABLES as $table) {
            $rows[$table] = DB::table($table)->where('organization_id', $organization->id)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        }

        return $rows;
    }

    /**
     * Every free-text column of the organization's Higher Education tables, decrypted where it
     * can be: what is left must not hold a marker.
     */
    private function everythingLeft(Organization $organization): string
    {
        $open = function (mixed $value): mixed {
            if (! is_string($value)) {
                return $value;
            }

            try {
                return Crypt::decryptString($value);
            } catch (\Throwable) {
                return $value;
            }
        };

        $texts = [];
        foreach (self::TABLES as $table) {
            foreach (DB::table($table)->where('organization_id', $organization->id)->get() as $row) {
                $texts[] = array_map($open, (array) $row);
            }
        }

        return (string) json_encode($texts, JSON_UNESCAPED_UNICODE);
    }
}
