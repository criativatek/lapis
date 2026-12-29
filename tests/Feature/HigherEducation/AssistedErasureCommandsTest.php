<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\Privacy\EraseStudentIdentification;
use App\Models\AuditEvent;
use App\Models\DataExport;
use App\Models\Enrollment;
use App\Models\HigherEducationGridStudent;
use App\Models\HigherEducationScoreEvent;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\StudentMerge;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationGrids;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

/** Os procedimentos de apagamento por comando: a simulação não escreve; só `--apply` executa. */
class AssistedErasureCommandsTest extends TestCase
{
    use BuildsHigherEducationGrids;
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    private User $operator;

    private string $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->higherUnit(students: 2);
        $this->grade('12', '14')->assertSessionHasNoErrors();
        $this->operator = User::factory()->create();
        $this->operator->forceFill(['is_platform_admin' => true])->save();
        $this->student = app(CurrentOrganization::class)->runFor($this->heOrganization, fn () => Enrollment::query()->orderBy('id')->firstOrFail()->student->ulid);
    }

    /** @return array<string, list<string>> */
    private function snapshot(): array
    {
        $snapshot = [];
        foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false) as $table) {
            $rows = DB::table($table)->get()->map(fn (object $row): string => (string) json_encode($row))->all();
            sort($rows);
            $snapshot[$table] = $rows;
        }

        return $snapshot;
    }

    /** @param  array<string, mixed>  $options */
    private function erase(array $options = []): int
    {
        return Artisan::call('lapis:student-erase', [
            'organization' => $this->heOrganization->getKey(), 'student' => $this->student, ...$options,
        ]);
    }

    /** @return array<string, mixed> */
    private function applying(): array
    {
        return ['--apply' => true, '--operator' => $this->operator->getKey(), '--instructed-by' => $this->heOrganization->owner_id, '--ref' => 'REF-0001'];
    }

    private function identity(): ?StudentIdentity
    {
        return app(CurrentOrganization::class)->runFor($this->heOrganization, fn () => Student::query()->where('ulid', $this->student)->firstOrFail()->identity);
    }

    public function test_the_dry_run_writes_nothing_and_shows_no_names(): void
    {
        $before = $this->snapshot();
        $name = $this->identity()->display_name;

        foreach ([[], ['--dry-run' => true], ['--purge-exports' => true], ['--unit' => $this->heClass->ulid]] as $options) {
            $code = $this->erase($options);
            $output = Artisan::output();
            $this->assertSame(0, $code, $output);
            $this->assertStringContainsString('"status":"dry_run"', $output);
            $this->assertStringNotContainsString($name, $output);
        }

        $this->assertSame($before, $this->snapshot());
    }

    public function test_applying_needs_an_operator_the_owner_and_a_reference(): void
    {
        $before = $this->snapshot();

        $this->assertSame(1, $this->erase(['--apply' => true]));
        $this->assertSame(1, $this->erase(['--operator' => $this->heOrganization->owner_id] + $this->applying()));
        $this->assertSame(1, $this->erase(['--instructed-by' => $this->operator->getKey()] + $this->applying()));
        $this->assertSame(1, $this->erase(['--ref' => 'Ana Silva'] + $this->applying()));
        $this->assertSame(1, $this->erase(['--ref' => 'Ana-Silva'] + $this->applying()));
        $this->assertSame(1, $this->erase($this->applying() + ['--dry-run' => true]));

        $this->assertSame($before, $this->snapshot());
    }

    public function test_removing_the_identification_keeps_the_marks_and_is_idempotent(): void
    {
        $scores = DB::table('higher_education_component_scores')->count();

        $this->assertSame(0, $this->erase($this->applying()));

        $identity = $this->identity();
        $this->assertStringStartsWith('Estudante removido (', $identity->display_name);
        $this->assertNull($identity->school_number);
        $this->assertSame($scores, DB::table('higher_education_component_scores')->count());
        $event = AuditEvent::query()->withoutGlobalScopes()->where('event', 'privacy.student_erased')->sole();
        $this->assertSame($this->operator->getKey(), $event->causer_id);
        $this->assertSame($this->heOrganization->getKey(), $event->organization_id);

        $this->erase($this->applying());
        $this->assertStringContainsString('"status":"nothing"', Artisan::output());
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'privacy.student_erased')->count());
    }

    public function test_another_organization_cannot_be_reached_by_ulid(): void
    {
        $other = User::factory()->create()->personalOrganization();
        $before = $this->snapshot();

        $code = Artisan::call('lapis:student-erase', ['organization' => $other->getKey(), 'student' => $this->student]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('"status":"missing"', Artisan::output());
        $this->assertSame($before, $this->snapshot());
    }

    public function test_deleting_in_a_unit_removes_only_that_student(): void
    {
        $this->assertSame(0, $this->erase(['--unit' => $this->heClass->ulid] + $this->applying()));

        app(CurrentOrganization::class)->runFor($this->heOrganization, function (): void {
            $this->assertSame(1, Enrollment::query()->count());
            $this->assertNull(Student::query()->where('ulid', $this->student)->firstOrFail()->identity);
            $this->assertSame(0, HigherEducationScoreEvent::query()->whereNotIn('enrollment_id', Enrollment::query()->pluck('id'))->count());
        });
    }

    public function test_the_list_and_reapplication_after_a_restore(): void
    {
        // A «cópia»: o estado antes do apagamento.
        $tables = ['student_identities', 'higher_education_score_events', 'higher_education_component_scores'];
        $copy = collect($tables)->mapWithKeys(fn (string $table) => [$table => DB::table($table)->get()->map(fn ($row) => (array) $row)->all()]);
        $this->erase($this->applying());

        Artisan::call('lapis:erasures-list', ['since' => now()->subDay()->toDateString()]);
        $list = json_decode(Artisan::output(), true);
        $this->assertSame([$this->student], array_column($list['operations'], 'student'));
        $file = tempnam(sys_get_temp_dir(), 'ra');
        file_put_contents($file, json_encode($list));

        // O restauro traz o nome de volta.
        foreach ($copy['student_identities'] as $row) {
            DB::table('student_identities')->where('id', $row['id'])->update($row);
        }
        $this->assertStringStartsNotWith('Estudante removido', $this->identity()->display_name);

        $before = $this->snapshot();
        $this->assertSame(0, Artisan::call('lapis:erasures-reapply', ['file' => $file]));
        $this->assertSame($before, $this->snapshot());

        $this->assertSame(1, Artisan::call('lapis:erasures-reapply', ['file' => $file, '--apply' => true]));
        $this->assertSame($before, $this->snapshot());

        $this->assertSame(0, Artisan::call('lapis:erasures-reapply', ['file' => $file, '--apply' => true, '--operator' => $this->operator->getKey()]));
        $this->assertStringStartsWith('Estudante removido (', $this->identity()->display_name);
        unlink($file);
    }

    /** @param  array<string, mixed>  $options
     * @return array<string, mixed> */
    private function report(array $options = []): array
    {
        $this->erase($options);

        return json_decode(explode("\n", Artisan::output())[0], true);
    }

    private function target(): Student
    {
        return $this->inTenant($this->heOrganization, fn () => Student::query()->where('ulid', $this->student)->firstOrFail());
    }

    private function secondUnit(): SchoolClass
    {
        $year = $this->inTenant($this->heOrganization, fn () => $this->heClass->academicYear);
        $this->heAct()->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Segunda Unidade', 'code' => 'UF02', 'label' => 'T'])->assertSessionHasNoErrors();
        $unit = $this->inTenant($this->heOrganization, fn () => SchoolClass::query()->whereKeyNot($this->heClass->id)->sole());
        $this->enrolInto($unit);

        return $unit;
    }

    private function enrolInto(SchoolClass $class): void
    {
        $this->inTenant($this->heOrganization, fn () => Enrollment::factory()->recycle($this->heOrganization)->create([
            'class_id' => $class->id, 'student_id' => $this->target()->id, 'status' => 'active',
        ]));
    }

    public function test_records_outside_the_enrolments_keep_the_identity(): void
    {
        $this->accompany($this->heOrganization, $this->target(), $this->heTeacher, $this->heTeacher);
        $name = $this->identity()->display_name;

        $report = $this->report(['--unit' => $this->heClass->ulid]);
        $this->assertFalse($report['details']['identity_will_be_deleted']);
        $this->assertSame('linked_records', $report['details']['identity_reason']);
        $this->assertSame(['accompaniments' => 1], $report['details']['linked_records']);

        $this->assertSame('applied', $this->report(['--unit' => $this->heClass->ulid] + $this->applying())['status']);
        $this->assertSame($name, $this->identity()->display_name);
        $this->assertSame(0, $this->target()->enrollments()->withoutGlobalScope('organization')->count());
    }

    public function test_the_photo_file_goes_only_with_the_identity(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('student-photos/ficticia.jpg', 'x');
        DB::table('student_identities')->where('student_id', $this->target()->id)->update(['photo_path' => 'student-photos/ficticia.jpg']);

        $this->assertSame('blocked', $this->report($this->applying())['status']);
        Storage::disk('local')->assertExists('student-photos/ficticia.jpg');

        $report = $this->report(['--unit' => $this->heClass->ulid]);
        $this->assertTrue($report['details']['identity_will_be_deleted']);
        $this->assertTrue($report['details']['photo_will_be_deleted']);
        Storage::disk('local')->assertExists('student-photos/ficticia.jpg');

        $this->report(['--unit' => $this->heClass->ulid] + $this->applying());
        Storage::disk('local')->assertMissing('student-photos/ficticia.jpg');
        $this->assertNull($this->identity());
    }

    public function test_a_student_in_two_units_loses_only_the_chosen_one(): void
    {
        $other = $this->secondUnit();

        $report = $this->report(['--unit' => $other->ulid] + $this->applying());

        $this->assertSame('applied', $report['status']);
        $this->assertSame('other_enrollments', $report['details']['identity_reason']);
        $this->assertNotNull($this->identity());
        $this->inTenant($this->heOrganization, function (): void {
            $this->assertSame([$this->heClass->id], $this->target()->enrollments()->pluck('class_id')->all());
        });
        $this->assertGreaterThan(0, DB::table('higher_education_component_scores')->where('enrollment_id', $this->heEnrollments[0]->id)->count());
    }

    public function test_a_dependency_it_does_not_know_blocks_the_unit_deletion(): void
    {
        $grid = $this->grid(0, ['10']);
        $this->cells($grid, [0 => [0 => '5']])->assertSuccessful();
        $before = $this->snapshot();

        $report = $this->report(['--unit' => $this->heClass->ulid] + $this->applying());

        $this->assertSame('blocked', $report['status']);
        $this->assertNotEmpty($report['details']['unknown']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_school_class_needs_explicit_confirmation(): void
    {
        $this->enrolInto($this->makeClass($this->heOrganization, '7.º Fictício'));
        $name = $this->identity()->display_name;

        $this->assertSame('blocked', $this->report($this->applying())['status']);
        $this->assertSame($name, $this->identity()->display_name);

        $this->assertSame('applied', $this->report(['--include-school' => true] + $this->applying())['status']);
        $this->assertStringStartsWith('Estudante removido (', $this->identity()->display_name);
    }

    public function test_a_student_without_higher_education_is_refused(): void
    {
        $pupil = $this->enrolled($this->heOrganization, $this->makeClass($this->heOrganization, '8.º Fictício'), 'Aluno Fictício');
        $before = $this->snapshot();

        $code = Artisan::call('lapis:student-erase', ['organization' => $this->heOrganization->getKey(), 'student' => $pupil->ulid] + $this->applying());

        $this->assertSame(1, $code);
        $this->assertStringContainsString('"status":"blocked"', Artisan::output());
        $this->assertSame($before, $this->snapshot());
    }

    public function test_identity_discarded_by_a_merge_is_reported_and_cleared(): void
    {
        $this->inTenant($this->heOrganization, fn () => StudentMerge::query()->create([
            'organization_id' => $this->heOrganization->id, 'kept_student_id' => $this->target()->id,
            'absorbed_student_ulid' => (string) Str::ulid(), 'absorbed_pseudonym_code' => 'ALU-FICT', 'merged_at' => now(),
            'manifest' => [], 'discarded_identity' => ['display_name' => 'Nome Fictício Antigo'],
        ]));

        $this->assertSame(1, $this->report()['details']['merge_identities']);
        $this->report($this->applying());

        $this->assertSame(0, DB::table('student_merges')->whereNotNull('discarded_identity')->count());
    }

    public function test_the_grid_comment_on_the_student_is_reported_and_cleared(): void
    {
        config(['lapis.higher_education.grid_comments' => true]);
        $grid = $this->grid(0, ['10']);
        $enrollment = $this->inTenant($this->heOrganization, fn () => $this->target()->enrollments()->firstOrFail());
        $other = collect($this->heEnrollments)->first(fn ($candidate) => $candidate->id !== $enrollment->id);
        foreach ([$enrollment, $other] as $commented) {
            $this->heAct()->put("/superior/grelhas/{$grid->ulid}/comentario", [
                'enrollment' => $commented->ulid, 'comment' => 'Texto fictício sobre o estudante', 'version' => 0,
            ])->assertOk();
        }
        $versionBefore = (int) DB::table('higher_education_grid_students')->where('enrollment_id', $enrollment->id)->value('comment_version');

        $this->assertSame(1, $this->report()['details']['grid_comments']);
        $this->assertSame('applied', $this->report($this->applying())['status']);

        // Só o comentário deste estudante sai; o do colega fica.
        $this->assertSame([$other->id], DB::table('higher_education_grid_students')->whereNotNull('comment')->pluck('enrollment_id')->all());
        $this->assertSame($versionBefore + 1, (int) DB::table('higher_education_grid_students')->where('enrollment_id', $enrollment->id)->value('comment_version'));
        $this->assertSame('nothing', $this->report($this->applying())['status']);
        // Um separador aberto com a versão antiga não regrava o texto em silêncio.
        $this->heAct()->put("/superior/grelhas/{$grid->ulid}/comentario", [
            'enrollment' => $enrollment->ulid, 'comment' => 'Texto fictício sobre o estudante', 'version' => $versionBefore,
        ])->assertStatus(409)->assertJson(['result' => 'conflict', 'reason' => 'identification_removed', 'comment' => null]);
        // Nem com a versão atual: depois da retirada, nenhum texto novo sobre o estudante é gravado.
        $this->heAct()->put("/superior/grelhas/{$grid->ulid}/comentario", [
            'enrollment' => $enrollment->ulid, 'comment' => 'Texto anterior', 'version' => $versionBefore + 1,
        ])->assertStatus(409)->assertExactJson(['result' => 'conflict', 'reason' => 'identification_removed', 'comment' => null, 'version' => $versionBefore + 1]);
        $this->assertNull(DB::table('higher_education_grid_students')->where('enrollment_id', $enrollment->id)->value('comment'));
        $this->assertSame($versionBefore + 1, (int) DB::table('higher_education_grid_students')->where('enrollment_id', $enrollment->id)->value('comment_version'));
    }

    public function test_with_the_identification_removed_a_comment_can_still_be_deleted_but_never_written(): void
    {
        config(['lapis.higher_education.grid_comments' => true]);
        $grid = $this->grid(0, ['10']);
        $enrollment = $this->inTenant($this->heOrganization, fn () => $this->target()->enrollments()->firstOrFail());
        $url = "/superior/grelhas/{$grid->ulid}/comentario";
        $this->heAct()->put($url, ['enrollment' => $enrollment->ulid, 'comment' => 'Texto fictício anterior', 'version' => 0])->assertOk();

        // A identificação fica neutra sem o texto ter saído (p. ex. retirada só do nome).
        $this->inTenant($this->heOrganization, fn () => $this->target()->identity->update(['display_name' => EraseStudentIdentification::neutralName($this->target())]));

        $this->heAct()->put($url, ['enrollment' => $enrollment->ulid, 'comment' => 'Texto novo', 'version' => 1])
            ->assertStatus(409)->assertJson(['reason' => 'identification_removed']);
        $this->heAct()->put($url, ['enrollment' => $enrollment->ulid, 'comment' => '', 'version' => 1])
            ->assertOk()->assertExactJson(['result' => 'saved', 'comment' => null, 'version' => 2]);
        $this->assertNull(DB::table('higher_education_grid_students')->where('enrollment_id', $enrollment->id)->value('comment'));
    }

    public function test_a_comment_cleared_in_another_tab_is_an_ordinary_conflict_and_can_be_replaced(): void
    {
        config(['lapis.higher_education.grid_comments' => true]);
        $grid = $this->grid(0, ['10']);
        $enrollment = $this->inTenant($this->heOrganization, fn () => $this->target()->enrollments()->firstOrFail());
        $url = "/superior/grelhas/{$grid->ulid}/comentario";

        $this->heAct()->put($url, ['enrollment' => $enrollment->ulid, 'comment' => 'Texto fictício', 'version' => 0])->assertOk();
        // Outro separador limpa o comentário.
        $this->heAct()->put($url, ['enrollment' => $enrollment->ulid, 'comment' => '', 'version' => 1])
            ->assertOk()->assertJson(['comment' => null, 'version' => 2]);

        // O separador antigo recebe um conflito sem motivo: o ecrã deixa substituir.
        $conflict = $this->heAct()->put($url, ['enrollment' => $enrollment->ulid, 'comment' => 'O meu rascunho', 'version' => 1])
            ->assertStatus(409)->assertExactJson(['result' => 'conflict', 'comment' => null, 'version' => 2]);
        $this->assertArrayNotHasKey('reason', $conflict->json());

        $this->heAct()->put($url, ['enrollment' => $enrollment->ulid, 'comment' => 'O meu rascunho', 'version' => 2])
            ->assertOk()->assertJson(['result' => 'saved', 'comment' => 'O meu rascunho', 'version' => 3]);
        $this->assertSame('O meu rascunho', $this->inTenant($this->heOrganization, fn () => HigherEducationGridStudent::query()->where('enrollment_id', $enrollment->id)->value('comment')));
    }

    public function test_purging_exports_removes_the_files_and_is_audited(): void
    {
        Storage::fake('local');
        $this->heAct()->post('/data-exports')->assertSessionHasNoErrors();
        $path = DataExport::query()->withoutGlobalScope('organization')->sole()->disk_path;
        Storage::disk('local')->assertExists($path);

        $this->erase(['--purge-exports' => true]);
        Storage::disk('local')->assertExists($path);

        $this->assertSame(0, $this->erase(['--purge-exports' => true] + $this->applying()));
        Storage::disk('local')->assertMissing($path);
        $this->assertSame(0, DataExport::query()->withoutGlobalScope('organization')->count());
        $event = AuditEvent::query()->withoutGlobalScopes()->where('event', 'privacy.exports_purged')->sole();
        $this->assertSame(1, $event->properties['exports']);
    }

    public function test_corrections_are_listed_to_be_handled_by_hand(): void
    {
        $this->heAct()->put("/superior/unidades/{$this->heClass->ulid}/estudantes/{$this->heEnrollments[0]->ulid}", [
            'name' => 'Nome Fictício Corrigido', 'number' => 'F01', 'seen_name' => 'Estudante Fictício 1', 'seen_number' => 'F01',
        ])->assertSessionHasNoErrors();

        Artisan::call('lapis:erasures-list', ['since' => now()->subDay()->toDateString()]);
        $list = json_decode(Artisan::output(), true);

        $this->assertSame([], $list['operations']);
        $this->assertSame(['higher_education.student_corrected'], array_column($list['manual'], 'event'));
        $this->assertSame([$this->student], array_column($list['manual'], 'student'));
    }

    public function test_reapplying_a_unit_deletion(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ra');
        file_put_contents($file, json_encode(['operations' => [[
            'type' => 'unit', 'organization' => $this->heOrganization->id, 'student' => $this->student, 'unit' => $this->heClass->ulid, 'ref' => 'REF-0002',
        ]]]));
        $before = $this->snapshot();

        $this->assertSame(0, Artisan::call('lapis:erasures-reapply', ['file' => $file]));
        $this->assertSame($before, $this->snapshot());

        $this->assertSame(0, Artisan::call('lapis:erasures-reapply', ['file' => $file, '--apply' => true, '--operator' => $this->operator->getKey()]));
        $this->inTenant($this->heOrganization, fn () => $this->assertSame(1, Enrollment::query()->count()));
        $this->assertSame(0, Artisan::call('lapis:erasures-reapply', ['file' => $file, '--apply' => true, '--operator' => $this->operator->getKey()]));
        unlink($file);
    }
}
