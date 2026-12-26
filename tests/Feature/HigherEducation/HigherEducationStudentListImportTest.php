<?php

namespace Tests\Feature\HigherEducation;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Services\Classes\StudentAlreadyEnrolled;
use App\Services\StudentEnrollmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

/**
 * Importar estudantes por colar uma lista, pelo percurso HTTP que o docente usa.
 * Todos os nomes e números são fictícios.
 */
class HigherEducationStudentListImportTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    private function numberedList(int $count, int $from = 1): string
    {
        $lines = ["Número\tNome"];
        for ($index = $from; $index < $from + $count; $index++) {
            $lines[] = sprintf("A%04d\tEstudante Lista %d", $index, $index);
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function preview(string $text, array $extra = [], ?string $classUlid = null): TestResponse
    {
        return $this->heAct()->postJson('/superior/unidades/'.($classUlid ?? $this->heClass->ulid).'/estudantes/lista/pre-visualizar', ['text' => $text] + $extra);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function confirm(string $text, string $fingerprint, ?string $operation = null, array $extra = [], ?string $classUlid = null): TestResponse
    {
        return $this->heAct()->postJson('/superior/unidades/'.($classUlid ?? $this->heClass->ulid).'/estudantes/lista', [
            'text' => $text, 'operation' => $operation ?? (string) Str::ulid(), 'fingerprint' => $fingerprint,
        ] + $extra);
    }

    /** Pré-visualiza e confirma, como faz o ecrã. */
    private function previewAndConfirm(string $text, array $extra = [], ?string $classUlid = null): TestResponse
    {
        $fingerprint = $this->preview($text, $extra, $classUlid)->assertOk()->json('fingerprint');

        return $this->confirm($text, $fingerprint, null, $extra, $classUlid);
    }

    /** @return array{students: int, identities: int, enrollments: int} */
    private function counts(): array
    {
        return $this->inTenant($this->heOrganization, fn () => [
            'students' => Student::query()->count(),
            'identities' => StudentIdentity::query()->count(),
            'enrollments' => Enrollment::query()->count(),
        ]);
    }

    private function secondUnit(string $institution, string $yearLabel = '2027/2028 Fictício'): string
    {
        $this->heAct()->post('/superior/anos', ['label' => $yearLabel, 'starts_on' => '2027-09-01', 'ends_on' => '2028-07-31', 'institution_name' => $institution])->assertSessionHasNoErrors();
        $year = $this->inTenant($this->heOrganization, fn () => AcademicYear::query()->where('label', $yearLabel)->firstOrFail());
        $this->heAct()->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Outra Unidade '.$yearLabel, 'code' => 'UX'.random_int(10, 99), 'label' => 'Turma B'])->assertSessionHasNoErrors();

        return $this->inTenant($this->heOrganization, fn () => $year->classes()->sole()->ulid);
    }

    /** Uma segunda ficha com os mesmos dados, como a que a inscrição à mão criava antes de propor a existente. */
    private function addSeparateRecord(string $classUlid, string $name, string $number): void
    {
        $this->inTenant($this->heOrganization, fn () => app(StudentEnrollmentService::class)->enrollNew(
            SchoolClass::query()->where('ulid', $classUlid)->sole(),
            ['name' => $name, 'school_number' => $number],
        ));
    }

    /** @return array<string, array{int}> */
    public static function listSizes(): array
    {
        return ['10' => [10], '30' => [30], '60' => [60], '100' => [100], '200' => [200]];
    }

    #[Test]
    #[DataProvider('listSizes')]
    public function the_preview_writes_nothing_and_shows_every_row(int $size): void
    {
        $this->higherUnit(0);
        $before = $this->counts();
        $text = $this->numberedList($size);

        $response = $this->preview($text)->assertOk();

        $response->assertJsonPath('to_enroll_count', $size)->assertJsonPath('can_confirm', true)->assertJsonPath('columns.requires_confirmation', false);
        $this->assertCount($size, $response->json('rows'));
        $this->assertSame($before, $this->counts());
        $this->assertStringNotContainsString('Estudante Lista', json_encode(session()->all()));
    }

    #[Test]
    #[DataProvider('listSizes')]
    public function confirming_enrolls_everyone_and_reimporting_gives_zero(int $size): void
    {
        $this->higherUnit(0);
        $text = $this->numberedList($size);

        $this->previewAndConfirm($text)->assertOk()->assertJsonPath('enrolled', $size)->assertJsonPath('created', $size)->assertJsonPath('already_applied', false);
        $this->assertSame($size, $this->counts()['enrollments']);

        $again = $this->preview($text)->assertOk();
        $again->assertJsonPath('to_enroll_count', 0)->assertJsonPath('counts_by_category.already_enrolled', $size);
        $this->confirm($text, $again->json('fingerprint'))->assertOk()->assertJsonPath('enrolled', 0);
        $this->assertSame($size, $this->counts()['enrollments']);
    }

    #[Test]
    public function alphanumeric_numbers_and_leading_zeros_are_kept_and_emails_are_never_used(): void
    {
        $this->higherUnit(0);
        $text = implode("\n", [
            "Número\tNome\tEmail",
            "00456\tIvo Zero Inicial\tivo@exemplo.test",
            "B12-x\tJoana Alfanumérica\tjoana@exemplo.test",
            "A0001\tana.fake@exemplo.test\t",
            "joao@exemplo.test\tJoão Número Errado\t",
        ]);

        $this->previewAndConfirm($text)->assertOk()->assertJsonPath('enrolled', 2);

        // O nome é cifrado: a ordem da base de dados não é a alfabética (no MySQL da CI veio ao contrário).
        $numbers = $this->inTenant($this->heOrganization, fn () => StudentIdentity::query()->get()->pluck('school_number', 'display_name')->all());
        ksort($numbers);
        $this->assertSame(['Ivo Zero Inicial' => '00456', 'Joana Alfanumérica' => 'B12-x'], $numbers);
    }

    #[Test]
    public function a_conflict_never_creates_a_record(): void
    {
        $this->higherUnit(0);
        $text = "Número\tNome\nC001\tEstudante Um\nC001\tEstudante Dois\nC002\tEstudante Três";

        $preview = $this->preview($text)->assertOk();
        $preview->assertJsonPath('counts_by_category.conflict', 2)->assertJsonPath('to_enroll_count', 1);
        $this->confirm($text, $preview->json('fingerprint'))->assertOk()->assertJsonPath('enrolled', 1);

        $names = $this->inTenant($this->heOrganization, fn () => StudentIdentity::query()->get()->pluck('display_name')->all());
        $this->assertSame(['Estudante Três'], $names);
    }

    #[Test]
    public function an_existing_record_is_associated_only_within_the_same_institution_and_only_with_confirmation(): void
    {
        $this->higherUnit(0);
        $this->previewAndConfirm("Número\tNome\nM001\tMaria Associada")->assertOk();
        $original = $this->inTenant($this->heOrganization, fn () => Student::query()->sole()->id);

        $otherUnit = $this->secondUnit('INSTITUICAO ficticia ');
        $text = "Número\tNome\nM001\tMaria Associada";
        $preview = $this->preview($text, [], $otherUnit)->assertOk();
        $preview->assertJsonPath('rows.0.category', 'association_pending')->assertJsonPath('rows.0.action', 'pending_decision')->assertJsonPath('to_enroll_count', 0);

        $decisions = ['decisions' => [2 => ['confirm_association' => true]]];
        $decided = $this->preview($text, $decisions, $otherUnit)->assertOk();
        $decided->assertJsonPath('rows.0.action', 'associate_existing')->assertJsonPath('to_enroll_count', 1);
        $this->confirm($text, $decided->json('fingerprint'), null, $decisions, $otherUnit)->assertOk()->assertJsonPath('associated', 1)->assertJsonPath('created', 0);

        $this->assertSame(1, $this->inTenant($this->heOrganization, fn () => Student::query()->count()));
        $this->assertSame(2, $this->counts()['enrollments']);
        $this->assertSame($original, $this->inTenant($this->heOrganization, fn () => Enrollment::query()->latest('id')->firstOrFail()->student_id));
    }

    /** Confirmação coletiva: na 2.ª UC da mesma instituição, todas as fichas iguais são inequívocas. */
    #[Test]
    public function a_second_unit_with_the_same_list_marks_every_row_as_an_unambiguous_association(): void
    {
        $size = 12;
        $this->higherUnit(0);
        $text = $this->numberedList($size);
        $this->previewAndConfirm($text)->assertOk()->assertJsonPath('created', $size);
        $otherUnit = $this->secondUnit('Instituição Fictícia');

        $preview = $this->preview($text, [], $otherUnit)->assertOk();
        $preview->assertJsonPath('counts_by_category.association_pending', $size)->assertJsonPath('to_enroll_count', 0);
        foreach ($preview->json('rows') as $row) {
            $this->assertSame('association_pending', $row['category']);
            $this->assertTrue($row['unambiguous_association'], "Linha {$row['line_number']}");
        }

        $decisions = ['decisions' => array_fill_keys(range(2, $size + 1), ['confirm_association' => true])];
        $decided = $this->preview($text, $decisions, $otherUnit)->assertOk();
        $decided->assertJsonPath('can_confirm', true)->assertJsonPath('to_enroll_count', $size)->assertJsonPath('pending_decision_count', 0);

        $before = $this->counts();
        $this->confirm($text, $decided->json('fingerprint'), null, $decisions, $otherUnit)->assertOk()
            ->assertJsonPath('enrolled', $size)->assertJsonPath('associated', $size)->assertJsonPath('created', 0);
        $after = $this->counts();
        $this->assertSame($before['students'], $after['students']);
        $this->assertSame($before['identities'], $after['identities']);
        $this->assertSame($before['enrollments'] + $size, $after['enrollments']);
    }

    /** Duas fichas com o mesmo número e nome: continua pendente, mas só linha a linha. */
    #[Test]
    public function two_records_with_the_same_number_and_name_are_never_an_unambiguous_association(): void
    {
        $this->higherUnit(0);
        $this->previewAndConfirm("Número\tNome\nM001\tMaria Repetida\nM002\tMaria Única")->assertOk()->assertJsonPath('created', 2);
        // Na 2.ª UC da mesma instituição, outra ficha com os mesmos dados (inscrição individual).
        $secondUnit = $this->secondUnit('Instituição Fictícia');
        $this->addSeparateRecord($secondUnit, 'Maria Repetida', 'M001');
        $this->assertSame(3, $this->counts()['students']);

        $thirdUnit = $this->secondUnit('Instituição Fictícia', '2028/2029 Fictício');
        $preview = $this->preview("Número\tNome\nM001\tMaria Repetida\nM002\tMaria Única", [], $thirdUnit)->assertOk();

        $preview->assertJsonPath('rows.0.category', 'association_pending')->assertJsonPath('rows.0.unambiguous_association', false)
            ->assertJsonPath('rows.1.category', 'association_pending')->assertJsonPath('rows.1.unambiguous_association', true);

        // A decisão individual continua possível.
        $decided = $this->preview("Número\tNome\nM001\tMaria Repetida\nM002\tMaria Única", ['decisions' => [2 => ['confirm_association' => true]]], $thirdUnit)->assertOk();
        $decided->assertJsonPath('rows.0.action', 'associate_existing');
    }

    /** O número partilhado por duas pessoas é ambíguo, mesmo que só uma tenha o nome da linha. */
    #[Test]
    public function a_number_shared_by_two_records_with_different_names_is_never_an_unambiguous_association(): void
    {
        $this->higherUnit(0);
        $this->previewAndConfirm("Número\tNome\nM001\tMaria Sonda")->assertOk()->assertJsonPath('created', 1);
        $secondUnit = $this->secondUnit('Instituição Fictícia');
        $this->addSeparateRecord($secondUnit, 'Joana Outra', 'M001');
        $this->assertSame(2, $this->counts()['students']);

        $thirdUnit = $this->secondUnit('Instituição Fictícia', '2028/2029 Fictício');
        $preview = $this->preview("Número\tNome\nM001\tMaria Sonda", [], $thirdUnit)->assertOk();

        $preview->assertJsonPath('rows.0.category', 'association_pending')->assertJsonPath('rows.0.unambiguous_association', false);
    }

    /** Se a inequivocidade mudar depois da pré-visualização, a confirmação é recusada como qualquer outra mudança. */
    #[Test]
    public function the_server_refuses_when_the_unambiguity_changed_since_the_preview(): void
    {
        $this->higherUnit(0);
        $text = "Número\tNome\nM001\tMaria Sonda";
        $this->previewAndConfirm($text)->assertOk()->assertJsonPath('created', 1);
        $secondUnit = $this->secondUnit('Instituição Fictícia');
        $thirdUnit = $this->secondUnit('Instituição Fictícia', '2028/2029 Fictício');

        $decisions = ['decisions' => [2 => ['confirm_association' => true]]];
        $preview = $this->preview($text, $decisions, $thirdUnit)->assertOk()->assertJsonPath('rows.0.unambiguous_association', true);

        // Outra janela cria uma segunda ficha com o mesmo número e nome.
        $this->addSeparateRecord($secondUnit, 'Maria Sonda', 'M001');
        $before = $this->counts();

        $this->confirm($text, $preview->json('fingerprint'), null, $decisions, $thirdUnit)->assertStatus(409)
            ->assertJsonPath('preview.rows.0.unambiguous_association', false);
        $this->assertSame($before, $this->counts());
    }

    #[Test]
    public function records_are_never_offered_across_institutions_or_from_a_school(): void
    {
        $this->higherUnit(0);
        $this->previewAndConfirm("Número\tNome\nM001\tMaria Noutra Instituição")->assertOk();
        $otherInstitution = $this->secondUnit('Outra Instituição Fictícia');

        $preview = $this->preview("Número\tNome\nM001\tMaria Noutra Instituição", [], $otherInstitution)->assertOk();
        $preview->assertJsonPath('rows.0.category', 'new')->assertJsonPath('rows.0.action', 'create_student');

        // Ficha da escola com os mesmos dados, num ano com o MESMO nome de instituição: também nunca aparece.
        $school = $this->makeClass($this->heOrganization, 'Turma Escolar Fictícia', [$this->heTeacher->id => 'owner']);
        $student = $this->enrolled($this->heOrganization, $school, 'Silvia Escolar');
        $this->inTenant($this->heOrganization, function () use ($school, $student): void {
            $school->academicYear->update(['institution_name' => 'Instituição Fictícia']);
            $student->identity->update(['school_number' => 'S001']);
        });
        $this->preview("Número\tNome\nS001\tSilvia Escolar")->assertOk()->assertJsonPath('rows.0.category', 'new')
            ->assertJsonPath('rows.0.action', 'create_student')->assertJsonPath('rows.0.warnings', []);
    }

    #[Test]
    public function the_same_operation_never_duplicates(): void
    {
        $this->higherUnit(0);
        $text = $this->numberedList(12);
        $fingerprint = $this->preview($text)->assertOk()->json('fingerprint');
        $operation = (string) Str::ulid();

        $this->confirm($text, $fingerprint, $operation)->assertOk()->assertJsonPath('enrolled', 12)->assertJsonPath('already_applied', false);
        $this->confirm($text, $fingerprint, $operation)->assertOk()->assertJsonPath('enrolled', 12)->assertJsonPath('already_applied', true);

        $this->assertSame(12, $this->counts()['enrollments']);
        $this->assertSame(12, $this->counts()['students']);
    }

    #[Test]
    public function the_server_reclassifies_and_refuses_when_the_state_changed_since_the_preview(): void
    {
        $this->higherUnit(0);
        $text = $this->numberedList(5);
        $fingerprint = $this->preview($text)->assertOk()->json('fingerprint');

        // Outra janela inscreve um dos estudantes da lista.
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/estudantes", ['name' => 'Estudante Lista 3', 'number' => 'A0003'])->assertSessionHasNoErrors();
        $before = $this->counts();

        $response = $this->confirm($text, $fingerprint)->assertStatus(409);

        $response->assertJsonPath('preview.to_enroll_count', 4)->assertJsonPath('preview.counts_by_category.already_enrolled', 1);
        $this->assertSame('A informação de alguns estudantes foi alterada desde a pré-visualização. Reveja a lista atualizada antes de confirmar a importação.', $response->json('message'));
        $this->assertSame($before, $this->counts());

        // Com a pré-visualização atualizada, confirma.
        $this->confirm($text, $response->json('preview.fingerprint'))->assertOk()->assertJsonPath('enrolled', 4);
    }

    /** A pré-verificação não é a única defesa: se a gravação falhar a meio, a transação desfaz o que já gravou. */
    #[Test]
    public function a_failure_halfway_through_the_writes_leaves_nothing_behind(): void
    {
        $this->higherUnit(0);
        $text = $this->numberedList(5);
        $fingerprint = $this->preview($text)->assertOk()->json('fingerprint');
        $before = $this->counts();

        $attempts = 0;
        Enrollment::creating(function () use (&$attempts): void {
            if (++$attempts === 3) {
                throw StudentAlreadyEnrolled::inThisClass();
            }
        });

        $this->confirm($text, $fingerprint)->assertStatus(409);

        $this->assertSame(3, $attempts);
        $this->assertSame($before, $this->counts());
    }

    /** O mesmo no ramo que associa fichas existentes: à 3.ª associação falha e nada fica gravado. */
    #[Test]
    public function a_failure_halfway_through_the_associations_leaves_nothing_behind(): void
    {
        $this->higherUnit(0);
        $text = $this->numberedList(5);
        $this->previewAndConfirm($text)->assertOk()->assertJsonPath('created', 5);
        $otherUnit = $this->secondUnit('Instituição Fictícia');
        $decisions = ['decisions' => array_fill_keys(range(2, 6), ['confirm_association' => true])];
        $fingerprint = $this->preview($text, $decisions, $otherUnit)->assertOk()->assertJsonPath('to_enroll_count', 5)->json('fingerprint');
        $before = $this->counts();

        $attempts = 0;
        Enrollment::creating(function () use (&$attempts): void {
            if (++$attempts === 3) {
                throw StudentAlreadyEnrolled::inThisClass();
            }
        });

        $this->confirm($text, $fingerprint, null, $decisions, $otherUnit)->assertStatus(409);

        $this->assertSame(3, $attempts);
        $this->assertSame($before, $this->counts());
    }

    /**
     * «F001 Ana» numa linha e só «Ana» noutra, com uma ficha: antes, «é a mesma pessoa» nas duas dava 409
     * a cada confirmação, a dizer que a informação tinha mudado.
     */
    #[Test]
    public function two_lines_pointing_to_the_same_record_never_loop_on_a_conflict(): void
    {
        $this->higherUnit(0);
        $this->previewAndConfirm("Número\tNome\nF001\tAna Fictícia")->assertOk();
        $otherUnit = $this->secondUnit('Instituição Fictícia');
        $text = "Número\tNome\nF001\tAna Fictícia\n\tAna Fictícia";

        $decisions = ['decisions' => [2 => ['confirm_association' => true], 3 => ['confirm_association' => true]]];
        $preview = $this->preview($text, $decisions, $otherUnit)->assertOk();
        $preview->assertJsonPath('rows.0.action', 'associate_existing')->assertJsonPath('rows.0.same_record_as_line', null)
            ->assertJsonPath('rows.1.action', 'pending_decision')->assertJsonPath('rows.1.same_record_as_line', 2)
            ->assertJsonPath('to_enroll_count', 1)->assertJsonPath('pending_decision_count', 1);
        $this->assertStringContainsString('linha 3', implode(' ', $preview->json('rows.0.warnings')));
        $this->assertStringContainsString('linha 2', $preview->json('rows.1.reason'));

        $this->confirm($text, $preview->json('fingerprint'), null, $decisions, $otherUnit)->assertOk()
            ->assertJsonPath('associated', 1)->assertJsonPath('created', 0);
        $this->assertSame(1, $this->counts()['students']);
        $this->assertSame(2, $this->counts()['enrollments']);
    }

    #[Test]
    public function the_second_line_of_the_same_record_can_be_declared_the_same_student(): void
    {
        $this->higherUnit(0);
        $this->previewAndConfirm("Número\tNome\nF001\tAna Fictícia")->assertOk();
        $otherUnit = $this->secondUnit('Instituição Fictícia');
        $text = "Número\tNome\nF001\tAna Fictícia\n\tAna Fictícia";
        $decisions = ['decisions' => [2 => ['confirm_association' => true], 3 => ['is_same_enrolled' => true]]];

        $preview = $this->preview($text, $decisions, $otherUnit)->assertOk()->assertJsonPath('rows.1.action', 'none')->assertJsonPath('pending_decision_count', 0);
        $this->confirm($text, $preview->json('fingerprint'), null, $decisions, $otherUnit)->assertOk()->assertJsonPath('enrolled', 1);
        $this->assertSame(1, $this->counts()['students']);
    }

    /** Sem linha com número, a primeira fica com a ficha; se for «outra pessoa», a ficha passa à seguinte. */
    #[Test]
    public function without_a_numbered_line_the_record_goes_to_one_line_only_and_can_be_passed_on(): void
    {
        $this->higherUnit(0);
        $this->previewAndConfirm("Número\tNome\nF001\tAna Fictícia")->assertOk();
        $otherUnit = $this->secondUnit('Instituição Fictícia');
        // Números novos e diferentes: duas linhas «possível duplicado» da mesma ficha sem ser repetição.
        $text = "Número\tNome\n\tAna Fictícia\n\tAna Fictícia";
        $roles = ['column_roles' => ['number', 'name'], 'first_row_is_header' => true];

        $this->preview($text, $roles, $otherUnit)->assertOk()
            ->assertJsonPath('rows.0.same_record_as_line', null)->assertJsonPath('rows.1.same_record_as_line', 2);

        $passed = $roles + ['decisions' => [2 => ['is_other_person' => true], 3 => ['confirm_association' => true]]];
        $preview = $this->preview($text, $passed, $otherUnit)->assertOk();
        $preview->assertJsonPath('rows.0.same_record_as_line', 3)->assertJsonPath('rows.1.same_record_as_line', null)
            ->assertJsonPath('rows.1.action', 'associate_existing');
        $this->confirm($text, $preview->json('fingerprint'), null, $passed, $otherUnit)->assertOk()
            ->assertJsonPath('associated', 1)->assertJsonPath('created', 1);
    }

    /** «A Ana é nova e as duas linhas são ela»: uma só ficha nova. */
    #[Test]
    public function both_lines_can_be_one_new_student_created_once(): void
    {
        $this->higherUnit(0);
        $this->previewAndConfirm("Número\tNome\nF001\tAna Fictícia")->assertOk();
        $otherUnit = $this->secondUnit('Instituição Fictícia');
        $text = "Número\tNome\n\tAna Fictícia\n\tAna Fictícia";
        $roles = ['column_roles' => ['number', 'name'], 'first_row_is_header' => true];
        $decisions = $roles + ['decisions' => [2 => ['is_other_person' => true], 3 => ['is_same_enrolled' => true]]];

        $preview = $this->preview($text, $decisions, $otherUnit)->assertOk();
        $preview->assertJsonPath('rows.0.action', 'create_student')->assertJsonPath('rows.1.action', 'none')
            ->assertJsonPath('rows.1.same_record_as_line', 2)->assertJsonPath('rows.1.may_use_record', true)
            ->assertJsonPath('to_enroll_count', 1)->assertJsonPath('pending_decision_count', 0);

        $this->confirm($text, $preview->json('fingerprint'), null, $decisions, $otherUnit)->assertOk()
            ->assertJsonPath('enrolled', 1)->assertJsonPath('created', 1)->assertJsonPath('associated', 0);
        $this->assertSame(2, $this->counts()['students']);
        $this->assertSame(2, $this->counts()['enrollments']);
    }

    #[Test]
    public function with_three_lines_the_reference_follows_whoever_takes_the_record(): void
    {
        $this->higherUnit(0);
        $this->previewAndConfirm("Número\tNome\nF001\tAna Fictícia")->assertOk();
        $otherUnit = $this->secondUnit('Instituição Fictícia');
        $text = "Número\tNome\n\tAna Fictícia\n\tAna Fictícia\n\tAna Fictícia";
        $roles = ['column_roles' => ['number', 'name'], 'first_row_is_header' => true];

        $undecided = $this->preview($text, $roles, $otherUnit)->assertOk();
        $undecided->assertJsonPath('rows.1.same_record_as_line', 2)->assertJsonPath('rows.2.same_record_as_line', 2)
            ->assertJsonPath('rows.1.may_use_record', false);
        $this->assertStringContainsString('As linhas 3 e 4 apontam', implode(' ', $undecided->json('rows.0.warnings')));

        $taken = $roles + ['decisions' => [2 => ['is_other_person' => true], 3 => ['is_same_enrolled' => true], 4 => ['confirm_association' => true]]];
        $this->preview($text, $taken, $otherUnit)->assertOk()
            ->assertJsonPath('rows.1.same_record_as_line', 4)->assertJsonPath('rows.2.action', 'associate_existing')
            ->assertJsonPath('rows.1.may_use_record', false);
    }

    #[Test]
    public function homonym_records_are_mentioned_on_a_line_without_number(): void
    {
        $this->higherUnit(0);
        $this->previewAndConfirm("Número\tNome\nF001\tAna Fictícia")->assertOk();
        $otherUnit = $this->secondUnit('Instituição Fictícia');
        $text = "Número\tNome\n\tAna Fictícia";
        $roles = ['column_roles' => ['number', 'name'], 'first_row_is_header' => true];
        $hint = 'Há outra ficha com o mesmo nome: para as distinguir, acrescente os números à lista.';

        $this->assertStringNotContainsString($hint, $this->preview($text, $roles, $otherUnit)->json('rows.0.reason'));

        $this->heAct()->post("/superior/unidades/{$otherUnit}/estudantes", ['name' => 'Ana Fictícia', 'number' => 'F002'])->assertSessionHasNoErrors();
        $thirdUnit = $this->secondUnit('Instituição Fictícia', '2028/2029 Fictício');
        $reason = $this->preview($text, $roles, $thirdUnit)->assertOk()->json('rows.0.reason');
        $this->assertStringContainsString($hint, $reason);
        $this->assertStringNotContainsString('F00', $reason);
    }

    #[Test]
    public function a_line_says_when_its_number_belongs_to_two_records(): void
    {
        $this->higherUnit(0);
        $this->previewAndConfirm("Número\tNome\nM001\tMaria Sonda")->assertOk();
        $secondUnit = $this->secondUnit('Instituição Fictícia');
        $this->addSeparateRecord($secondUnit, 'Joana Outra', 'M001');
        $thirdUnit = $this->secondUnit('Instituição Fictícia', '2028/2029 Fictício');

        $matching = implode(' ', $this->preview("Número\tNome\nM001\tMaria Sonda", [], $thirdUnit)->assertOk()->json('rows.0.warnings'));
        $this->assertStringContainsString('Há 2 fichas com o número M001', $matching);
        $this->assertStringContainsString('«Maria Sonda»', $matching);
        $this->assertStringContainsString('«Joana Outra»', $matching);
        $this->assertStringContainsString('ainda não é possível escolher', $matching);

        $conflicting = implode(' ', $this->preview("Número\tNome\nM001\tOutro Nome", [], $thirdUnit)->assertOk()->assertJsonPath('rows.0.category', 'conflict')->json('rows.0.warnings'));
        $this->assertStringContainsString('Há 2 fichas com o número M001', $conflicting);
    }

    /** Deixa o docente apenas como observador da unidade (decisão do responsável sobre privacidade). */
    private function observeOnly(string $classUlid): void
    {
        $classId = $this->inTenant($this->heOrganization, fn () => SchoolClass::query()->where('ulid', $classUlid)->firstOrFail()->id);
        DB::table('class_teachers')->where('class_id', $classId)->where('user_id', $this->heTeacher->id)->update(['role' => 'observer']);
    }

    #[Test]
    public function a_record_known_only_as_observer_is_neither_offered_nor_associated(): void
    {
        $this->higherUnit(0);
        $observed = $this->secondUnit('Instituição Fictícia');
        $this->heAct()->post("/superior/unidades/{$observed}/estudantes", ['name' => 'Ana Reservada', 'number' => 'F001'])->assertSessionHasNoErrors();
        $this->observeOnly($observed);
        $text = "Número\tNome\nF001\tAna Reservada\n\tAna Reservada";

        $preview = $this->preview($text, ['decisions' => [2 => ['confirm_association' => true]]])->assertOk();
        $preview->assertJsonPath('rows.0.category', 'new')->assertJsonPath('rows.0.action', 'pending_decision')->assertJsonPath('rows.0.match', null)
            ->assertJsonPath('rows.0.warnings.0', 'Existe outra ficha com o número F001.')
            ->assertJsonPath('rows.1.match', null);
        $this->assertStringNotContainsString('Há outra ficha', $preview->json('rows.1.reason'));

        $this->confirm($text, $this->preview($text)->json('fingerprint'))->assertOk()->assertJsonPath('associated', 0);
    }

    #[Test]
    public function a_record_from_a_unit_the_teacher_co_teaches_is_still_associated(): void
    {
        $this->higherUnit(0);
        $other = $this->secondUnit('Instituição Fictícia');
        $this->heAct()->post("/superior/unidades/{$other}/estudantes", ['name' => 'Ana Partilhada', 'number' => 'F001'])->assertSessionHasNoErrors();
        $classId = $this->inTenant($this->heOrganization, fn () => SchoolClass::query()->where('ulid', $other)->firstOrFail()->id);
        DB::table('class_teachers')->where('class_id', $classId)->where('user_id', $this->heTeacher->id)->update(['role' => 'co_teacher']);
        $decisions = ['decisions' => [2 => ['confirm_association' => true]]];
        $text = "Número\tNome\nF001\tAna Partilhada";

        $preview = $this->preview($text, $decisions)->assertOk()->assertJsonPath('rows.0.action', 'associate_existing');
        $this->confirm($text, $preview->json('fingerprint'), null, $decisions)->assertOk()->assertJsonPath('associated', 1);
    }

    /** O nome de uma ficha fora da permissão não aparece na pré-visualização nem no 409. */
    #[Test]
    public function the_name_of_a_record_the_teacher_cannot_use_never_leaves_the_server(): void
    {
        $this->higherUnit(0);
        $owned = $this->secondUnit('Instituição Fictícia');
        $this->heAct()->post("/superior/unidades/{$owned}/estudantes", ['name' => 'Maria Sonda', 'number' => 'M001'])->assertSessionHasNoErrors();
        $observed = $this->secondUnit('Instituição Fictícia', '2028/2029 Fictício');
        $this->addSeparateRecord($observed, 'Joana Reservada', 'M001');
        $this->observeOnly($observed);

        foreach (["Número\tNome\nM001\tMaria Sonda", "Número\tNome\nM001\tOutro Nome", "Número\tNome\nM0001\tOutro Nome"] as $text) {
            $this->assertStringNotContainsString('Reservada', (string) $this->preview($text)->assertOk()->getContent());
        }

        $text = "Número\tNome\nM001\tMaria Sonda";
        $preview = $this->preview($text)->assertOk();
        $preview->assertJsonPath('rows.0.category', 'association_pending')->assertJsonPath('rows.0.unambiguous_association', true)
            ->assertJsonPath('rows.0.warnings', ['Existe outra ficha com o número M001.']);

        $stale = $this->confirm($text, str_repeat('a', 64))->assertStatus(409);
        $this->assertSame(['Existe outra ficha com o número M001.'], $stale->json('preview.rows.0.warnings'));
        $this->assertStringNotContainsString('Reservada', (string) $stale->getContent());
    }

    /** A observada não é utilizável: não tira da confirmação coletiva a ficha própria; sozinha, não entra. */
    #[Test]
    public function observed_records_do_not_take_own_records_out_of_the_collective_confirmation(): void
    {
        $this->higherUnit(0);
        $owned = $this->secondUnit('Instituição Fictícia');
        $this->heAct()->post("/superior/unidades/{$owned}/estudantes", ['name' => 'Ana Própria', 'number' => 'F001'])->assertSessionHasNoErrors();
        $observed = $this->secondUnit('Instituição Fictícia', '2028/2029 Fictício');
        $this->addSeparateRecord($observed, 'Ana Própria', 'F001');
        $this->heAct()->post("/superior/unidades/{$observed}/estudantes", ['name' => 'Rui Observado', 'number' => 'F002'])->assertSessionHasNoErrors();
        $this->observeOnly($observed);

        $this->preview("Número\tNome\nF001\tAna Própria\nF002\tRui Observado")->assertOk()
            ->assertJsonPath('rows.0.unambiguous_association', true)->assertJsonPath('rows.0.warnings', ['Existe outra ficha com o número F001.'])
            ->assertJsonPath('rows.1.unambiguous_association', false)->assertJsonPath('rows.1.action', 'pending_decision');
    }

    /** Uma linha cujo número é de uma ficha só observada não cria ficha sem escolha, com o mesmo nome ou outro. */
    #[Test]
    public function a_new_record_over_an_observed_number_needs_an_explicit_choice(): void
    {
        $this->higherUnit(0);
        $observed = $this->secondUnit('Instituição Fictícia');
        $this->heAct()->post("/superior/unidades/{$observed}/estudantes", ['name' => 'Rui Observado', 'number' => 'F002'])->assertSessionHasNoErrors();
        $this->heAct()->post("/superior/unidades/{$observed}/estudantes", ['name' => 'Eva Observada', 'number' => 'F003'])->assertSessionHasNoErrors();
        $this->observeOnly($observed);
        $text = "Número\tNome\nF002\tRui Observado\nF003\tOutro Nome\nF004\tSem Aviso";

        $preview = $this->preview($text)->assertOk();
        $preview->assertJsonPath('rows.0.action', 'pending_decision')->assertJsonPath('rows.0.requires_new_record_choice', true)
            ->assertJsonPath('rows.1.action', 'pending_decision')->assertJsonPath('rows.1.requires_new_record_choice', true)
            ->assertJsonPath('rows.2.action', 'create_student')->assertJsonPath('rows.2.requires_new_record_choice', false)
            ->assertJsonPath('to_enroll_count', 1)->assertJsonPath('pending_decision_count', 2);

        $decisions = ['decisions' => [3 => ['is_other_person' => true]]];
        $decided = $this->preview($text, $decisions)->assertOk()->assertJsonPath('rows.1.action', 'create_student')->assertJsonPath('rows.0.action', 'pending_decision');
        $this->confirm($text, $decided->json('fingerprint'), null, $decisions)->assertOk()->assertJsonPath('created', 2)->assertJsonPath('associated', 0);
    }

    /** O aviso não entra na impressão, mas a ação sim: a ficha observada criada entretanto recusa a confirmação. */
    #[Test]
    public function an_observed_record_created_after_the_preview_stops_the_silent_creation(): void
    {
        $this->higherUnit(0);
        $observed = $this->secondUnit('Instituição Fictícia');
        $text = "Número\tNome\nF002\tRui Tardio";
        $fingerprint = $this->preview($text)->assertOk()->assertJsonPath('rows.0.action', 'create_student')->json('fingerprint');

        $this->heAct()->post("/superior/unidades/{$observed}/estudantes", ['name' => 'Rui Tardio', 'number' => 'F002'])->assertSessionHasNoErrors();
        $this->observeOnly($observed);
        $before = $this->counts();

        $this->confirm($text, $fingerprint)->assertStatus(409)->assertJsonPath('preview.rows.0.action', 'pending_decision');
        $this->assertSame($before, $this->counts());
    }

    #[Test]
    public function a_forged_fingerprint_enrolls_nothing(): void
    {
        $this->higherUnit(0);
        $before = $this->counts();

        $this->confirm($this->numberedList(3), str_repeat('a', 64))->assertStatus(409);
        $this->assertSame($before, $this->counts());
    }

    #[Test]
    public function a_list_without_a_header_needs_confirmed_columns_before_it_can_be_confirmed(): void
    {
        $this->higherUnit(0);
        $text = "Rui Sem Titulo\tC789\nSofia Sem Titulo\t000321";
        $preview = $this->preview($text)->assertOk();
        $preview->assertJsonPath('columns.requires_confirmation', true)->assertJsonPath('can_confirm', false);

        $this->confirm($text, $preview->json('fingerprint'))->assertUnprocessable()->assertJsonValidationErrors('text');
        $this->assertSame(0, $this->counts()['enrollments']);

        $roles = ['column_roles' => ['name', 'number'], 'first_row_is_header' => false];
        $confirmed = $this->preview($text, $roles)->assertOk()->assertJsonPath('can_confirm', true)->assertJsonPath('rows.1.number', '000321');
        $this->confirm($text, $confirmed->json('fingerprint'), null, $roles)->assertOk()->assertJsonPath('enrolled', 2);

        $this->preview($text, ['column_roles' => ['name', 'name']])->assertUnprocessable()->assertJsonValidationErrors('text');
    }

    #[Test]
    public function a_possible_duplicate_waits_for_the_teachers_decision(): void
    {
        $this->higherUnit(0);
        $this->previewAndConfirm("Número\tNome\nD001\tDuarte Repetido")->assertOk();
        $text = "Número\tNome\n\tDuarte Repetido";

        $preview = $this->preview($text)->assertOk();
        $preview->assertJsonPath('rows.0.action', 'pending_decision')->assertJsonPath('pending_decision_count', 1)->assertJsonPath('to_enroll_count', 0);

        $decisions = ['decisions' => [2 => ['is_other_person' => true]]];
        $decided = $this->preview($text, $decisions)->assertOk();
        $this->confirm($text, $decided->json('fingerprint'), null, $decisions)->assertOk()->assertJsonPath('created', 1);
        $this->assertSame(2, $this->counts()['enrollments']);
    }

    #[Test]
    public function more_than_five_hundred_rows_are_refused_with_a_clear_message(): void
    {
        $this->higherUnit(0);

        $this->preview($this->numberedList(500))->assertOk()->assertJsonPath('to_enroll_count', 500);
        $response = $this->preview($this->numberedList(501))->assertUnprocessable()->assertJsonValidationErrors('text');
        $this->assertStringContainsString('500', $response->json('errors.text.0'));
        $this->confirm($this->numberedList(501), str_repeat('a', 64))->assertUnprocessable();
        $this->assertSame(0, $this->counts()['enrollments']);
    }

    #[Test]
    public function the_request_is_validated_in_portuguese(): void
    {
        $this->higherUnit(0);

        $this->preview('')->assertUnprocessable()->assertJsonValidationErrors('text');
        $this->confirm($this->numberedList(2), 'curto', 'não-é-ulid')->assertUnprocessable()->assertJsonValidationErrors(['operation', 'fingerprint']);
        $this->preview($this->numberedList(2), ['column_roles' => ['name', 'segredo']])->assertUnprocessable()->assertJsonValidationErrors('column_roles.1');
    }

    #[Test]
    public function only_the_teacher_of_a_higher_education_unit_of_the_organization_may_import(): void
    {
        $this->higherUnit(0);
        $text = $this->numberedList(2);
        $fingerprint = $this->preview($text)->assertOk()->json('fingerprint');

        // Membro da mesma organização que não leciona a unidade.
        $outsider = User::factory()->create(['name' => 'Docente Exterior Fictício']);
        $this->heOrganization->members()->attach($outsider, ['joined_at' => now()]);
        $base = "/superior/unidades/{$this->heClass->ulid}/estudantes/lista";
        $this->actAs($outsider, $this->heOrganization)->postJson("{$base}/pre-visualizar", ['text' => $text])->assertForbidden();
        $this->actAs($outsider, $this->heOrganization)->postJson($base, ['text' => $text, 'operation' => (string) Str::ulid(), 'fingerprint' => $fingerprint])->assertForbidden();

        // Docente de outra organização: a unidade nem existe para ele.
        [$stranger, $otherOrganization] = $this->personalAccount('Docente Outra Organização');
        $this->actAs($stranger, $otherOrganization)->postJson("{$base}/pre-visualizar", ['text' => $text])->assertNotFound();
        $this->actAs($stranger, $otherOrganization)->postJson($base, ['text' => $text, 'operation' => (string) Str::ulid(), 'fingerprint' => $fingerprint])->assertNotFound();

        // Turma da escola: 404.
        $school = $this->makeClass($this->heOrganization, 'Turma Escolar Fictícia', [$this->heTeacher->id => 'owner']);
        $this->preview($text, [], $school->ulid)->assertNotFound();
        $this->confirm($text, $fingerprint, null, [], $school->ulid)->assertNotFound();

        $this->assertSame(0, $this->counts()['enrollments']);
    }

    #[Test]
    public function timings_for_two_hundred_rows(): void
    {
        $this->higherUnit(0);
        $text = $this->numberedList(200);

        $start = microtime(true);
        $fingerprint = $this->preview($text)->assertOk()->json('fingerprint');
        $previewMilliseconds = (microtime(true) - $start) * 1000;
        $start = microtime(true);
        $this->confirm($text, $fingerprint)->assertOk()->assertJsonPath('enrolled', 200);
        $confirmMilliseconds = (microtime(true) - $start) * 1000;

        fwrite(STDERR, sprintf("\n[tempos 200 linhas, SQLite] pré-visualização %.0f ms; confirmação %.0f ms\n", $previewMilliseconds, $confirmMilliseconds));
        $this->assertLessThan(30_000, $confirmMilliseconds);
    }

    /**
     * Ensaio do piloto: na 2.ª UC, os mesmos 60 estudantes já têm ficha e cada decisão da docente
     * pede de novo a pré-visualização. Com 30/min a 30.ª decisão dava 429 e a lista não se inscrevia.
     */
    #[Test]
    public function sixty_one_previews_in_a_minute_are_allowed_and_the_confirmation_still_goes_through_on_its_own_limit(): void
    {
        $this->higherUnit(0);
        $text = $this->numberedList(3);

        for ($request = 1; $request <= 61; $request++) {
            $this->preview($text)->assertOk();
        }

        // E a confirmação, a seguir, passa: tem o seu próprio contador (as pré-visualizações não o gastam).
        $this->previewAndConfirm($text)->assertOk()->assertJsonPath('enrolled', 3);

        $middleware = fn (string $name): array => app('router')->getRoutes()->getByName($name)?->gatherMiddleware() ?? [];
        $this->assertContains('throttle:120,1,he-list-preview', $middleware('higher-education.students.import.preview'));
        $this->assertContains('throttle:30,1,he-list-confirm', $middleware('higher-education.students.import.confirm'));
    }
}
