<?php

namespace Tests\Feature\Classes;

use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Services\Students\PossibleStudents;
use App\Support\Limits\LimitKey;
use App\Support\Limits\Limits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\PublishesPlanVersions;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * UM ALUNO TEM UMA IDENTIDADE ÚNICA NA ORGANIZAÇÃO.
 *
 * Quem cria um aluno (numa turma, em «EE/Inclusão» ou pela lista de turma) é avisado de que já
 * existe um parecido e escolhe: usar o que existe ou criar outro. O sistema sugere, nunca decide;
 * homónimos são pessoas diferentes; nunca cruza organizações e nunca revela a um professor alunos
 * a que ele não chega hoje. SÓ DADOS FICTÍCIOS.
 */
class StudentIdentityUniquenessTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use PublishesPlanVersions;
    use RefreshDatabase;

    private User $teacher;

    private Organization $personal;

    private SchoolClass $class;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();
        Storage::fake('local');

        [$this->teacher, $this->personal] = $this->personalAccount();
        $this->class = $this->makeClass($this->personal, '7.º A', [$this->teacher->id => 'owner']);
    }

    private function students(): int
    {
        return DB::table('students')->count();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function candidates(SchoolClass $class, string $name, ?string $number = null, ?User $as = null, ?Organization $in = null): array
    {
        return $this->actAs($as ?? $this->teacher, $in ?? $this->personal)
            ->postJson("/classes/{$class->ulid}/possible-students", ['name' => $name, 'school_number' => $number])
            ->assertOk()
            ->json('data');
    }

    private function accompaniedWithoutClass(string $name): Student
    {
        $this->actAs($this->teacher, $this->personal)->post('/acompanhamento', [
            'mode' => 'new', 'identification_kind' => 'name', 'identification_text' => $name, 'responsibility' => 'direct_support',
        ])->assertSessionHasNoErrors();

        return $this->inTenant($this->personal, fn (): Student => Student::query()->latest('id')->firstOrFail());
    }

    // ---------------------------------------------- a professora de EE: EE/Inclusão → turma

    #[Test]
    public function a_student_created_in_ee_can_be_put_in_a_class_without_a_second_student(): void
    {
        $student = $this->accompaniedWithoutClass('Maria João Silva');
        $accompaniment = $this->inTenant($this->personal, fn () => Accompaniment::query()->sole());
        $before = $this->students();

        $found = $this->candidates($this->class, 'Maria Silva');

        $this->assertCount(1, $found);
        $this->assertSame($student->ulid, $found[0]['ulid']);
        $this->assertSame('similar', $found[0]['likeness']);
        $this->assertTrue($found[0]['accompanied']);
        $this->assertFalse($found[0]['already_in_class']);

        // O servidor protege: sem confirmar, não cria — e o erro não leva nomes.
        $response = $this->actAs($this->teacher, $this->personal)->from("/classes/{$this->class->ulid}")
            ->post("/classes/{$this->class->ulid}/students", ['name' => 'Maria Silva', 'class_number' => 4]);
        $response->assertSessionHasErrors('possible_duplicates');
        $this->assertStringNotContainsString('Maria', json_encode(session('errors')->getBag('default')->toArray(), JSON_UNESCAPED_UNICODE));
        $this->assertSame($before, $this->students());

        // «Usar este aluno»: o número e a data escritos ficam na inscrição.
        $this->actAs($this->teacher, $this->personal)->post("/classes/{$this->class->ulid}/existing-students", [
            'student_ulid' => $student->ulid, 'class_number' => 4, 'enrolled_on' => '2026-10-01',
        ])->assertSessionHasNoErrors();

        $this->assertSame($before, $this->students());
        $enrollment = $this->inTenant($this->personal, fn () => Enrollment::query()->where('student_id', $student->id)->sole());
        $this->assertSame($this->class->id, $enrollment->class_id);
        $this->assertSame(4, $enrollment->class_number);
        $this->assertSame('2026-10-01', $enrollment->enrolled_on->toDateString());

        // A identidade e o acompanhamento ficam como estavam.
        $this->assertSame('Maria João Silva', $this->inTenant($this->personal, fn () => StudentIdentity::query()->where('student_id', $student->id)->value('display_name')));
        $this->assertSame($student->pseudonym_code, $student->fresh()->pseudonym_code);
        $this->assertSame($accompaniment->id, $this->inTenant($this->personal, fn () => Accompaniment::query()->sole())->id);

        $event = AuditEvent::query()->where('event', 'enrollment.created')->latest('id')->firstOrFail();
        $this->assertFalse($event->properties['student_created']);
        $this->assertStringNotContainsString('Maria', json_encode($event->properties));
    }

    #[Test]
    public function the_existing_student_search_finds_an_accompanied_student_and_one_without_a_class_in_any_class(): void
    {
        $accompanied = $this->accompaniedWithoutClass('Rita Lopes');
        $loose = $this->unenrolled($this->personal, 'Rui Lopes');

        $rows = $this->actAs($this->teacher, $this->personal)
            ->getJson("/classes/{$this->class->ulid}/existing-students?q=lopes")
            ->assertOk()->json('data');

        $this->assertEqualsCanonicalizing([$accompanied->ulid, $loose->ulid], array_column($rows, 'ulid'));
        $this->assertTrue(collect($rows)->firstWhere('ulid', $accompanied->ulid)['accompanied']);

        $this->actAs($this->teacher, $this->personal)->post("/classes/{$this->class->ulid}/existing-students", ['student_ulid' => $loose->ulid])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $this->inTenant($this->personal, fn () => Enrollment::query()->where('student_id', $loose->id)->count()));
    }

    #[Test]
    public function an_institution_teacher_finds_only_students_she_accompanies_besides_her_classes(): void
    {
        $head = $this->plainUser('Diretora Fictícia');
        $mine = $this->plainUser('Professora Minha');
        $colleague = $this->plainUser('Professor Colega');
        $institution = $this->institution($head, [$mine, $colleague]);
        $myClass = $this->makeClass($institution, '7.º B', [$mine->id => 'owner']);
        $theirClass = $this->makeClass($institution, '8.º C', [$colleague->id => 'owner']);
        $this->enrolled($institution, $theirClass, 'Beatriz Costa');
        $accompanied = $this->enrolled($institution, $theirClass, 'Bruno Costa');
        $this->accompany($institution, $accompanied, $mine, $head);

        // Um aluno de um colega nunca é candidato nem aparece na pesquisa.
        $this->assertSame([], $this->candidates($myClass, 'Beatriz Costa', null, $mine, $institution));
        $rows = $this->actAs($mine, $institution)->getJson("/classes/{$myClass->ulid}/existing-students?q=costa")->assertOk()->json('data');
        $this->assertSame([$accompanied->ulid], array_column($rows, 'ulid'));
        // ... e não revela as turmas do colega.
        $this->assertSame([], $rows[0]['origins']);

        $this->actAs($mine, $institution)->post("/classes/{$myClass->ulid}/students", ['name' => 'Beatriz Costa'])->assertSessionHasNoErrors();
    }

    // ---------------------------------------------- o inverso: turma → EE/Inclusão

    #[Test]
    public function a_student_of_a_class_is_found_and_accompanied_without_a_duplicate_in_ee(): void
    {
        $student = $this->enrolled($this->personal, $this->class, 'Pedro Costa Fictício', number: 3);
        $this->unenrolled($this->personal, 'Zélia Sem Turma');

        $rows = $this->actAs($this->teacher, $this->personal)->postJson('/acompanhamento/pesquisa-alunos', ['q' => 'costa'])
            ->assertOk()->json('data');
        $this->assertSame([$student->ulid], array_column($rows, 'ulid'));

        $sem = $this->actAs($this->teacher, $this->personal)->postJson('/acompanhamento/pesquisa-alunos', ['q' => 'zélia'])->assertOk()->json('data');
        $this->assertSame([], $sem[0]['origins']);

        // Um aluno novo com o mesmo nome pede confirmação.
        $post = fn (array $extra = []) => $this->actAs($this->teacher, $this->personal)->post('/acompanhamento', $extra + [
            'mode' => 'new', 'identification_kind' => 'name', 'identification_text' => 'Pedro Costa', 'responsibility' => 'tutoring',
        ]);
        $before = $this->students();
        $post()->assertSessionHasErrors('possible_duplicates');
        $this->assertSame($before, $this->students());

        $candidates = $this->actAs($this->teacher, $this->personal)->postJson('/acompanhamento/alunos-parecidos', ['name' => 'Pedro Costa'])->assertOk()->json('data');
        $this->assertSame([$student->ulid], array_column($candidates, 'ulid'));

        // «Usar este aluno» é o fluxo de sempre com o aluno existente.
        $this->actAs($this->teacher, $this->personal)->post('/acompanhamento', [
            'mode' => 'existing', 'student' => $student->ulid, 'responsibility' => 'tutoring',
        ])->assertSessionHasNoErrors();
        $this->assertSame($before, $this->students());
    }

    #[Test]
    public function the_owner_accompanies_a_student_without_a_class_but_a_pure_pseudonym_never_warns(): void
    {
        $this->unenrolled($this->personal, 'Ana Sem Turma');

        // Pseudónimo puro: nada a comparar.
        $this->actAs($this->teacher, $this->personal)->post('/acompanhamento', [
            'mode' => 'new', 'identification_kind' => 'pseudonym', 'responsibility' => 'tutoring',
        ])->assertSessionHasNoErrors();
        $this->assertSame([], $this->actAs($this->teacher, $this->personal)->postJson('/acompanhamento/alunos-parecidos', ['name' => ''])->json('data'));
    }

    #[Test]
    public function an_institution_has_no_search_of_the_organization_in_accompaniment(): void
    {
        $head = $this->plainUser('Diretora Fictícia');
        $institution = $this->institution($head);

        $this->actAs($head, $institution)->postJson('/acompanhamento/pesquisa-alunos', ['q' => 'ana'])->assertNotFound();
        $this->actAs($head, $institution)->postJson('/acompanhamento/alunos-parecidos', ['name' => 'Ana Silva'])->assertNotFound();
    }

    // ---------------------------------------------- semelhança e homónimos

    #[Test]
    public function an_abbreviated_name_or_initials_are_suggested_and_a_different_number_is_not(): void
    {
        // O mesmo aluno a entrar noutra turma do professor.
        $other = $this->makeClass($this->personal, '8.º B', [$this->teacher->id => 'owner']);
        $this->enrolled($this->personal, $this->class, 'Maria João Santos Silva');
        $this->inTenant($this->personal, fn () => StudentIdentity::query()->get()->each->update(['school_number' => '4512']));

        $this->assertCount(1, $this->candidates($other, 'Maria Silva'));
        $this->assertCount(1, $this->candidates($other, 'M. J. S.'));
        $this->assertCount(1, $this->candidates($other, 'maria joao santos silva'));
        // O mesmo nome, mas outro n.º de processo: é outra pessoa.
        $this->assertSame([], $this->candidates($other, 'Maria João Santos Silva', '9999'));
        $this->assertCount(1, $this->candidates($other, 'Maria João Santos Silva', '4512'));
        $this->assertSame([], $this->candidates($other, 'Carla Pereira'));
    }

    #[Test]
    public function manual_creation_rechecks_a_previously_loaded_candidate_pool_before_writing(): void
    {
        $possible = app(PossibleStudents::class);
        $this->app->instance(PossibleStudents::class, $possible);
        $name = 'Pessoa Fictícia Costa';

        $this->assertSame([], $this->candidates($this->class, $name));
        $before = $this->students();

        $otherClass = $this->makeClass($this->personal, '8.º Fictício', [$this->teacher->id => 'owner']);
        $this->enrolled($this->personal, $otherClass, $name);

        $this->actAs($this->teacher, $this->personal)->post("/classes/{$this->class->ulid}/students", ['name' => $name])
            ->assertSessionHasErrors('possible_duplicates');
        $this->assertSame($before + 1, $this->students());

        $this->actAs($this->teacher, $this->personal)->post("/classes/{$this->class->ulid}/students", [
            'name' => $name,
            'confirm_new' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame($before + 2, $this->students());
    }

    #[Test]
    public function homonyms_are_created_when_the_teacher_confirms_they_are_another_person(): void
    {
        $this->enrolled($this->personal, $this->class, 'João Silva');
        $before = $this->students();

        $this->actAs($this->teacher, $this->personal)->post("/classes/{$this->class->ulid}/students", ['name' => 'João Silva'])
            ->assertSessionHasErrors('possible_duplicates');
        $this->assertSame($before, $this->students());

        $this->actAs($this->teacher, $this->personal)->post("/classes/{$this->class->ulid}/students", ['name' => 'João Silva', 'confirm_new' => true])
            ->assertSessionHasNoErrors();
        $this->assertSame($before + 1, $this->students());
    }

    #[Test]
    public function a_candidate_already_active_in_the_same_class_is_flagged_and_cannot_be_used(): void
    {
        $student = $this->enrolled($this->personal, $this->class, 'Inês Matos');

        $found = $this->candidates($this->class, 'Inês Matos');
        $this->assertTrue($found[0]['already_in_class']);

        $this->actAs($this->teacher, $this->personal)->post("/classes/{$this->class->ulid}/existing-students", ['student_ulid' => $student->ulid])
            ->assertSessionHasErrors('student_ulid');
        $this->assertSame(1, $this->inTenant($this->personal, fn () => Enrollment::query()->where('student_id', $student->id)->count()));
    }

    // ---------------------------------------------- âmbito e autorização

    #[Test]
    public function a_classmate_with_a_merely_similar_name_raises_no_warning(): void
    {
        $this->actAs($this->teacher, $this->personal)
            ->post("/classes/{$this->class->ulid}/students", ['name' => 'Ana Rita Costa'])
            ->assertSessionHasNoErrors();

        $this->assertSame([], $this->candidates($this->class, 'Ana Costa'));
        $this->assertCount(1, $this->candidates($this->class, 'Ana Rita Costa'));
    }

    #[Test]
    public function a_ulid_of_another_organization_or_a_colleagues_student_answers_as_if_it_did_not_exist(): void
    {
        $head = $this->plainUser('Diretora Fictícia');
        $mine = $this->plainUser('Professora Minha');
        $colleague = $this->plainUser('Professor Colega');
        $institution = $this->institution($head, [$mine, $colleague]);
        $myClass = $this->makeClass($institution, '7.º B', [$mine->id => 'owner']);
        $theirClass = $this->makeClass($institution, '8.º C', [$colleague->id => 'owner']);
        $colleaguesStudent = $this->enrolled($institution, $theirClass, 'Aluno do Colega');

        [, $theirOrg] = $this->personalAccount('Estranha');
        $foreign = $this->unenrolled($theirOrg, 'Aluno Estrangeiro');

        foreach ([$colleaguesStudent, $foreign, null] as $student) {
            $ulid = $student?->ulid ?? '01ARZ3NDEKTSV4RRFFQ69G5FAV';

            $this->actAs($mine, $institution)->post("/classes/{$myClass->ulid}/existing-students", ['student_ulid' => $ulid])
                ->assertSessionHasErrors('student_ulid');
            $this->inTenant($institution, function () use ($mine, $ulid): void {
                $this->assertNull(app(PossibleStudents::class)->find($mine, $ulid));
            });
        }

        $this->assertSame(0, $this->inTenant($institution, fn () => Enrollment::query()->where('class_id', $myClass->id)->count()));
    }

    #[Test]
    public function enrolling_an_accompanied_student_does_not_count_twice_against_the_limit_and_keeps_everything(): void
    {
        $this->contractNewLimitsFor($this->personal, 'base', ['active_students' => 1]);
        $student = $this->accompaniedWithoutClass('Sofia Rocha');
        $accompaniment = $this->inTenant($this->personal, fn () => Accompaniment::query()->sole());
        $usage = fn (): int => app(Limits::class)->usageFor($this->personal->fresh(), LimitKey::ActiveStudents);
        $this->assertSame(1, $usage());

        $this->actAs($this->teacher, $this->personal)->post("/classes/{$this->class->ulid}/existing-students", ['student_ulid' => $student->ulid])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $usage());
        $kept = $this->inTenant($this->personal, fn () => Accompaniment::query()->sole());
        $this->assertSame($accompaniment->id, $kept->id);
        $this->assertTrue($kept->isCurrent());
        $this->assertSame($student->id, $kept->student_id);
    }

    // ---------------------------------------------- importação da lista de turma

    /**
     * @param  list<array{0: string, 1?: string, 2?: string}>  $rows  nome, SIT, n.º de processo
     */
    private function roll(array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('A9', '3º CICLO');
        $sheet->setCellValue('H9', 'RELAÇÃO DE TURMA');

        foreach (['A14' => 'N.º MATR.', 'C14' => 'NOME', 'K14' => 'DATA NASC.', 'M14' => 'SIT.', 'U14' => 'N.º PROC.'] as $cell => $header) {
            $sheet->setCellValue($cell, $header);
        }

        foreach ($rows as $i => $row) {
            $line = 15 + $i;
            $sheet->setCellValue("A{$line}", $i + 1);
            $sheet->setCellValue("C{$line}", $row[0]);
            $sheet->setCellValue("M{$line}", $row[1] ?? 'M');
            $sheet->setCellValue("U{$line}", $row[2] ?? '');
        }

        $path = tempnam(sys_get_temp_dir(), 'roll').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return (string) file_get_contents($path);
    }

    /**
     * @param  list<array{0: string, 1?: string, 2?: string}>  $rows
     * @return array{token: string, rows: list<array<string, mixed>>}
     */
    private function preview(array $rows, ?SchoolClass $class = null): array
    {
        $class ??= $this->class;
        $file = UploadedFile::fake()->createWithContent('relacao.xlsx', $this->roll($rows));
        $response = $this->actAs($this->teacher, $this->personal)->followingRedirects()->post("/classes/{$class->ulid}/roster-imports", ['roster' => $file]);
        $response->assertOk();

        /** @var array<string, mixed> $page */
        $page = $response->viewData('page');

        return ['token' => $page['props']['token'], 'rows' => $page['props']['rows']];
    }

    #[Test]
    public function the_roster_preview_offers_the_existing_student_and_preselects_it_only_when_certain(): void
    {
        $same = $this->accompaniedWithoutClass('Tiago Neves');
        $this->unenrolled($this->personal, 'Vera Dias Antunes');
        $this->unenrolled($this->personal, 'Vera Antunes Dias Lopes');

        $preview = $this->preview([['Tiago Neves'], ['Vera Dias'], ['Hugo Totalmente Novo']]);
        [$tiago, $vera, $hugo] = $preview['rows'];

        // Mesmo nome completo e único candidato: vem escolhido.
        $this->assertSame($same->ulid, $tiago['student_ulid']);
        $this->assertCount(1, $tiago['possible_students']);
        // Semelhante e ambíguo: «criar novo», com os candidatos à vista.
        $this->assertNull($vera['student_ulid']);
        $this->assertNotEmpty($vera['possible_students']);
        $this->assertSame([], $hugo['possible_students']);
        $this->assertNull($hugo['student_ulid']);
    }

    #[Test]
    public function confirming_a_row_that_uses_an_existing_student_enrols_it_and_completes_without_erasing(): void
    {
        $student = $this->accompaniedWithoutClass('Tiago Neves');
        $this->inTenant($this->personal, fn () => StudentIdentity::query()->where('student_id', $student->id)->firstOrFail()->update(['school_number' => null]));
        $before = $this->students();
        $accompaniment = $this->inTenant($this->personal, fn () => Accompaniment::query()->sole());

        $preview = $this->preview([['Tiago Neves', 'M', '7788']]);
        $this->actAs($this->teacher, $this->personal)
            ->post("/classes/{$this->class->ulid}/roster-imports/{$preview['token']}/confirm", ['rows' => $preview['rows']])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($before, $this->students());
        $enrollment = $this->inTenant($this->personal, fn () => Enrollment::query()->where('student_id', $student->id)->sole());
        $this->assertSame($this->class->id, $enrollment->class_id);
        $this->assertSame(1, $enrollment->class_number);
        $identity = $this->inTenant($this->personal, fn () => StudentIdentity::query()->where('student_id', $student->id)->sole());
        $this->assertSame('Tiago Neves', $identity->display_name);
        $this->assertSame('7788', $identity->school_number);
        $this->assertSame($accompaniment->id, $this->inTenant($this->personal, fn () => Accompaniment::query()->sole())->id);

        $event = AuditEvent::query()->where('event', 'roster_import.confirmed')->firstOrFail();
        $this->assertSame(1, $event->properties['reused']);
        $this->assertSame(0, $event->properties['created']);
    }

    #[Test]
    public function choosing_to_create_new_in_the_roster_creates_a_second_student(): void
    {
        $this->accompaniedWithoutClass('Tiago Neves');
        $before = $this->students();

        $preview = $this->preview([['Tiago Neves']]);
        $preview['rows'][0]['student_ulid'] = null;
        $this->actAs($this->teacher, $this->personal)
            ->post("/classes/{$this->class->ulid}/roster-imports/{$preview['token']}/confirm", ['rows' => $preview['rows']])
            ->assertRedirect();

        $this->assertSame($before + 1, $this->students());
    }

    #[Test]
    public function a_roster_row_whose_situation_is_not_active_enrols_the_existing_student_without_taking_a_place(): void
    {
        $this->contractNewLimitsFor($this->personal, 'base', ['active_students' => 1]);
        $this->enrolled($this->personal, $this->class, 'Aluno Que Enche');
        $student = $this->unenrolled($this->personal, 'Lia Moura');
        $usage = fn (): int => app(Limits::class)->usageFor($this->personal->fresh(), LimitKey::ActiveStudents);
        $this->assertSame(1, $usage());

        $second = $this->makeClass($this->personal, '8.º A', [$this->teacher->id => 'owner']);
        $preview = $this->preview([['Lia Moura', 'TR']], $second);
        $this->assertSame($student->ulid, $preview['rows'][0]['student_ulid']);

        $this->actAs($this->teacher, $this->personal)
            ->post("/classes/{$second->ulid}/roster-imports/{$preview['token']}/confirm", ['rows' => $preview['rows']])
            ->assertRedirect()->assertSessionHasNoErrors();

        $enrollment = $this->inTenant($this->personal, fn () => Enrollment::query()->where('student_id', $student->id)->sole());
        $this->assertNotSame(EnrollmentStatus::Active, $enrollment->status);
        $this->assertSame(1, $usage());
    }

    #[Test]
    public function the_server_revalidates_the_chosen_student_and_refuses_two_rows_for_the_same_one(): void
    {
        $student = $this->unenrolled($this->personal, 'Tiago Neves');
        $preview = $this->preview([['Tiago Neves'], ['Outro Nome Qualquer']]);

        $twice = $preview['rows'];
        $twice[0]['student_ulid'] = $student->ulid;
        $twice[1]['student_ulid'] = $student->ulid;
        $this->actAs($this->teacher, $this->personal)
            ->post("/classes/{$this->class->ulid}/roster-imports/{$preview['token']}/confirm", ['rows' => $twice])
            ->assertSessionHasErrors('rows.1.student_ulid');

        [, $theirOrg] = $this->personalAccount('Estranha');
        $foreign = $this->unenrolled($theirOrg, 'Aluno Estrangeiro');
        $forged = $preview['rows'];
        $forged[0]['student_ulid'] = $foreign->ulid;
        $this->actAs($this->teacher, $this->personal)
            ->post("/classes/{$this->class->ulid}/roster-imports/{$preview['token']}/confirm", ['rows' => $forged])
            ->assertSessionHasErrors('rows.0.student_ulid');

        $this->assertSame(0, $this->inTenant($this->personal, fn () => Enrollment::query()->where('class_id', $this->class->id)->count()));
    }

    // ---------------------------------------- várias correspondências: escolher é obrigatório

    #[Test]
    public function a_row_with_two_matching_students_creates_none_until_the_teacher_chooses(): void
    {
        $first = $this->unenrolled($this->personal, 'Rita Matos');
        $this->unenrolled($this->personal, 'Rita Matos');
        $before = $this->students();

        $preview = $this->preview([['Rita Matos']]);
        $row = $preview['rows'][0];
        $this->assertCount(2, $row['possible_students']);
        $this->assertNull($row['student_ulid']);
        $this->assertFalse($row['new_student']);

        $url = "/classes/{$this->class->ulid}/roster-imports/{$preview['token']}/confirm";
        $response = $this->actAs($this->teacher, $this->personal)->from('/back')->post($url, ['rows' => $preview['rows']]);
        $response->assertSessionHasErrors('rows.0.student_ulid');
        $this->assertStringNotContainsString('Rita', json_encode(session('errors')->getBag('default')->toArray(), JSON_UNESCAPED_UNICODE));
        $this->assertSame($before, $this->students());
        $this->assertSame(0, $this->inTenant($this->personal, fn () => Enrollment::query()->where('class_id', $this->class->id)->count()));

        // Escolher uma das fichas existentes: usa-a, não cria nenhuma.
        $rows = $preview['rows'];
        $rows[0]['student_ulid'] = $first->ulid;
        $this->actAs($this->teacher, $this->personal)->post($url, ['rows' => $rows])->assertSessionHasNoErrors();
        $this->assertSame($before, $this->students());
        $this->assertSame(1, $this->inTenant($this->personal, fn () => Enrollment::query()->where('student_id', $first->id)->count()));
    }

    #[Test]
    public function saying_it_is_a_different_student_creates_a_new_one_explicitly(): void
    {
        $this->unenrolled($this->personal, 'Rita Matos');
        $this->unenrolled($this->personal, 'Rita Matos');
        $before = $this->students();

        $preview = $this->preview([['Rita Matos']]);
        $preview['rows'][0]['new_student'] = true;
        $this->actAs($this->teacher, $this->personal)
            ->post("/classes/{$this->class->ulid}/roster-imports/{$preview['token']}/confirm", ['rows' => $preview['rows']])
            ->assertSessionHasNoErrors();

        $this->assertSame($before + 1, $this->students());
    }

    #[Test]
    public function an_excluded_row_with_two_matches_does_not_block_the_import(): void
    {
        $this->unenrolled($this->personal, 'Rita Matos');
        $this->unenrolled($this->personal, 'Rita Matos');

        $preview = $this->preview([['Rita Matos'], ['Hugo Totalmente Novo']]);
        $preview['rows'][0]['include'] = false;
        $this->actAs($this->teacher, $this->personal)
            ->post("/classes/{$this->class->ulid}/roster-imports/{$preview['token']}/confirm", ['rows' => $preview['rows']])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $this->inTenant($this->personal, fn () => Enrollment::query()->where('class_id', $this->class->id)->count()));
    }

    #[Test]
    public function the_server_recounts_the_matches_so_a_forged_row_cannot_skip_the_choice(): void
    {
        $this->unenrolled($this->personal, 'Rita Matos');
        $this->unenrolled($this->personal, 'Rita Matos');
        $preview = $this->preview([['Rita Matos']]);

        // Um cliente que diga «não há candidatos» não muda o que o servidor encontra.
        $forged = $preview['rows'];
        $forged[0]['possible_students'] = [];
        $this->actAs($this->teacher, $this->personal)
            ->post("/classes/{$this->class->ulid}/roster-imports/{$preview['token']}/confirm", ['rows' => $forged])
            ->assertSessionHasErrors('rows.0.student_ulid');
    }

    #[Test]
    public function one_matching_student_keeps_the_current_behaviour(): void
    {
        $this->unenrolled($this->personal, 'Rita Matos');
        $before = $this->students();

        $preview = $this->preview([['Rita Matos']]);
        $this->assertNotNull($preview['rows'][0]['student_ulid']);
        $this->actAs($this->teacher, $this->personal)
            ->post("/classes/{$this->class->ulid}/roster-imports/{$preview['token']}/confirm", ['rows' => $preview['rows']])
            ->assertSessionHasNoErrors();

        $this->assertSame($before, $this->students());
    }
}
