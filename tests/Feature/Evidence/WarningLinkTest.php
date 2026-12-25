<?php

namespace Tests\Feature\Evidence;

use App\Models\DisciplinarySeverity;
use App\Models\Enrollment;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\EvidenceRecordConsequence;
use App\Models\HomeworkStatus;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Evidence\Concerns\BuildsFollowupFixtures;
use Tests\TestCase;

/**
 * A ADVERTÊNCIA (G2) ASSOCIADA AOS FACTOS (desenho técnico da advertência, §7, e as seis
 * condições da coordenação). Um facto é um atraso, uma falta de material, um TPC não ou
 * parcialmente realizado ou uma observação comportamental; a advertência é uma consequência que o
 * professor DECIDE aplicar — nunca automática, nunca por um alerta. O relógio da fixture está em
 * 12/10/2026 (Lisboa).
 */
class WarningLinkTest extends TestCase
{
    use BuildsFollowupFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Passo B (a Fase 1 ligada): o que estes testes provam é o comportamento com a chave ligada;
        // RecordPhaseOneGateTest prova o passo A.
        config(['lapis.records_phase_one_enabled' => true]);
        $this->bootFollowupFixtures();
    }

    // ----------------------------------------------------------------- fixtures

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function warning(Enrollment $enrollment, array $attributes = [], ?SchoolClass $class = null): EvidenceRecord
    {
        return $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::create(array_merge([
            'class_id' => ($class ?? $this->schoolClass)->id,
            'enrollment_id' => $enrollment->id,
            'occurred_at' => '2026-10-12',
            'kind' => EvidenceKind::Incident->value,
            'disciplinary_severity' => DisciplinarySeverity::Grade2->value,
            'severity_scheme' => DisciplinarySeverity::CURRENT_SCHEME,
            'description' => 'Advertência oral.',
            'created_by' => $this->teacher->id,
        ], $attributes)));
    }

    /**
     * @param  list<EvidenceRecord>  $facts
     */
    private function linkFacts(EvidenceRecord $warning, array $facts, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->teacher)
            ->withSession(['organization_id' => $this->organization->id])
            ->postJson('/records/'.$warning->ulid.'/advertencia/factos', ['facts' => array_map(fn (EvidenceRecord $fact): string => $fact->ulid, $facts)]);
    }

    private function links(): int
    {
        return $this->inTenant($this->organization, fn (): int => EvidenceRecordConsequence::query()->count());
    }

    private function incidents(): int
    {
        return $this->inTenant($this->organization, fn (): int => EvidenceRecord::query()->where('kind', EvidenceKind::Incident->value)->count());
    }

    private function assertLinked(EvidenceRecord $warning, EvidenceRecord $fact): void
    {
        $this->assertTrue($this->inTenant($this->organization, fn (): bool => EvidenceRecordConsequence::query()
            ->where('consequence_record_id', $warning->id)->where('fact_record_id', $fact->id)->exists()));
    }

    // ------------------------------------------------ aplicar ao registar (§2)

    #[Test]
    public function applying_the_warning_writes_the_fact_the_warning_and_the_link_together(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->postRecord(['kind' => 'missing_material', 'description' => '', 'enrollment_ids' => [$ana->id], 'apply_warning' => true])
            ->assertSessionHasNoErrors()->assertRedirect();

        $toast = $this->toast();
        $this->assertSame('Registo guardado. Advertência aplicada.', $toast['message']);
        $this->assertStringNotContainsString('Ana', $toast['message']);

        $this->inTenant($this->organization, function () use ($ana, $toast): void {
            $fact = EvidenceRecord::query()->where('kind', 'missing_material')->sole();
            $warning = EvidenceRecord::query()->where('kind', 'incident')->sole();

            $this->assertSame(DisciplinarySeverity::Grade2, $warning->disciplinary_severity);
            $this->assertSame('2026-12', $warning->severity_scheme);
            $this->assertSame('Advertência (G2)', $warning->severityLabel());
            $this->assertSame($ana->id, $warning->enrollment_id);
            $this->assertSame($fact->occurred_at->toDateString(), $warning->occurred_at->toDateString());
            $this->assertSame('', $warning->description);
            $this->assertNull($fact->severity_scheme);

            $this->assertSame([$fact->ulid], $warning->motivatingFacts->pluck('ulid')->all());
            $this->assertSame([$warning->ulid], $fact->consequences->pluck('ulid')->all());

            // «Desfazer» carries both.
            $this->assertEqualsCanonicalizing([$fact->ulid, $warning->ulid], $toast['action']['data']['records']);
        });
    }

    #[Test]
    public function several_students_get_one_warning_and_one_link_each(): void
    {
        $ana = $this->enroll('Ana Costa');
        $bruno = $this->enroll('Bruno Dias');
        $carla = $this->enroll('Carla Reis');

        $this->postRecord(['kind' => 'lateness', 'description' => '', 'enrollment_ids' => [$ana->id, $bruno->id, $carla->id], 'apply_warning' => true])
            ->assertSessionHasNoErrors();

        $this->assertSame('3 registos guardados. Advertência aplicada a cada aluno.', $this->toast()['message']);
        $this->assertSame(3, $this->incidents());
        $this->assertSame(3, $this->links());

        $this->inTenant($this->organization, function (): void {
            foreach (EvidenceRecordConsequence::query()->with(['consequence', 'fact'])->get() as $link) {
                $this->assertSame($link->fact->enrollment_id, $link->consequence->enrollment_id);
            }

            $this->assertSame(3, EvidenceRecord::query()->where('kind', 'incident')->distinct()->count('enrollment_id'));
        });
    }

    #[Test]
    public function undo_removes_the_fact_the_warning_and_the_link(): void
    {
        $ana = $this->enroll('Ana Costa');
        $this->postRecord(['kind' => 'lateness', 'description' => '', 'enrollment_ids' => [$ana->id], 'apply_warning' => true]);
        $undo = $this->toast()['action'];

        $this->asTeacher()->post($undo['href'], $undo['data'])->assertRedirect();

        $this->assertSame('2 registos desfeitos.', $this->toast()['message']);
        $this->assertSame(0, $this->inTenant($this->organization, fn (): int => EvidenceRecord::query()->count()));
        $this->assertSame(0, $this->links());
    }

    #[Test]
    public function the_warning_is_off_by_default(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->postRecord(['kind' => 'lateness', 'description' => '', 'enrollment_ids' => [$ana->id]])->assertSessionHasNoErrors();

        $this->assertSame('Registo guardado.', $this->toast()['message']);
        $this->assertSame(0, $this->incidents());
        $this->assertSame(0, $this->links());
    }

    #[Test]
    public function the_warning_is_refused_for_the_unavailable_equipment_before_anything_is_written(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->postRecord([
            'kind' => 'equipment_unavailable', 'description' => '', 'enrollment_ids' => [$ana->id],
            'materials' => ['digital_kit_laptop'], 'unavailability_reason' => 'not_assigned', 'apply_warning' => true,
        ])->assertStatus(422)->assertJsonValidationErrors(['apply_warning']);

        $this->assertSame(0, $this->inTenant($this->organization, fn (): int => EvidenceRecord::query()->count()));
    }

    #[Test]
    public function the_warning_is_refused_for_a_kind_that_cannot_motivate_it_or_without_a_student(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->postRecord(['kind' => 'positive_behaviour', 'description' => 'Ajudou um colega.', 'enrollment_ids' => [$ana->id], 'apply_warning' => true])
            ->assertStatus(422)->assertJsonValidationErrors(['apply_warning']);
        $this->postRecord(['kind' => 'homework', 'homework_status' => 'done', 'description' => '', 'enrollment_ids' => [$ana->id], 'apply_warning' => true])
            ->assertStatus(422)->assertJsonValidationErrors(['apply_warning']);
        $this->postRecord(['kind' => 'lateness', 'description' => '', 'enrollment_ids' => [], 'apply_warning' => true])
            ->assertStatus(422)->assertJsonValidationErrors(['apply_warning']);

        $this->assertSame(0, $this->inTenant($this->organization, fn (): int => EvidenceRecord::query()->count()));

        // Partially done and not done can.
        $this->postRecord(['kind' => 'homework', 'homework_status' => 'partially_done', 'description' => '', 'enrollment_ids' => [$ana->id], 'apply_warning' => true])
            ->assertSessionHasNoErrors();
        $this->postRecord(['kind' => 'behaviour_observation', 'description' => 'Conversou.', 'enrollment_ids' => [$ana->id], 'apply_warning' => true])
            ->assertSessionHasNoErrors();
        $this->assertSame(2, $this->links());
    }

    #[Test]
    public function the_formal_incident_of_the_form_still_requires_a_description(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->postRecord(['kind' => 'incident', 'disciplinary_severity' => 'g2', 'description' => '', 'enrollment_ids' => [$ana->id]])
            ->assertStatus(422)->assertJsonValidationErrors(['description']);
    }

    #[Test]
    public function a_failure_after_the_fact_leaves_nothing_behind(): void
    {
        $ana = $this->enroll('Ana Costa');
        EvidenceRecordConsequence::creating(fn () => throw new RuntimeException('simulada'));

        $this->postRecord(['kind' => 'lateness', 'description' => '', 'enrollment_ids' => [$ana->id], 'apply_warning' => true])
            ->assertStatus(500);

        $this->assertSame(0, $this->inTenant($this->organization, fn (): int => EvidenceRecord::withTrashed()->count()));
        $this->assertSame(0, $this->links());
    }

    // ----------------------------------------------------- nenhum alerta (§2)

    #[Test]
    public function no_alert_ever_creates_a_warning_at_the_third_sixth_or_ninth_occurrence(): void
    {
        $ana = $this->enroll('Ana Costa');

        foreach (range(1, 9) as $day) {
            $this->postRecord(['kind' => 'lateness', 'description' => '', 'enrollment_ids' => [$ana->id], 'occurred_at' => sprintf('2026-10-%02d', $day)])
                ->assertSessionHasNoErrors();
        }

        foreach (range(1, 9) as $day) {
            $this->postRecord(['kind' => 'missing_material', 'description' => '', 'enrollment_ids' => [$ana->id], 'occurred_at' => sprintf('2026-10-%02d', $day)])
                ->assertSessionHasNoErrors();
        }

        $this->assertGreaterThan(0, $this->alertCount());
        $this->assertSame(0, $this->incidents());
        $this->assertSame(0, $this->links());
    }

    #[Test]
    public function the_followup_code_never_touches_the_link_table(): void
    {
        foreach (glob(app_path('Services/Evidence/Followup/*.php')) ?: [] as $file) {
            $source = (string) file_get_contents($file);
            $this->assertStringNotContainsString('EvidenceRecordConsequence', $source, basename($file));
            $this->assertStringNotContainsString('evidence_record_consequences', $source, basename($file));
            $this->assertStringNotContainsString('LinkWarningToFacts', $source, basename($file));
        }
    }

    // -------------------------------------------- rótulos e esquema (§1.2)

    #[Test]
    public function the_form_offers_the_new_labels_and_each_row_reads_with_its_own_scheme(): void
    {
        $ana = $this->enroll('Ana Costa');
        $old = $this->warning($ana, ['severity_scheme' => null, 'occurred_at' => '2026-10-01']);
        $new = $this->warning($ana, ['occurred_at' => '2026-10-02']);

        $this->asTeacher()->get('/classes/'.$this->schoolClass->ulid.'/records')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('records/Show')
                ->where('severities.0', ['value' => 'g2', 'label' => 'Advertência (G2)'])
                ->where('severities.1.label', 'Perturbação ligeira da aula (G3)')
                ->where('records', fn ($records): bool => collect($records)->firstWhere('ulid', $old->ulid)['disciplinary_severity_label'] === 'Advertência / Falta de material (G2)'
                    && collect($records)->firstWhere('ulid', $new->ulid)['disciplinary_severity_label'] === 'Advertência (G2)'));
    }

    #[Test]
    public function a_new_incident_gets_the_current_scheme_and_an_edit_keeps_the_stored_one(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->postRecord(['kind' => 'incident', 'disciplinary_severity' => 'g3', 'description' => 'Perturbou.', 'enrollment_ids' => [$ana->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame('2026-12', $this->inTenant($this->organization, fn () => EvidenceRecord::query()->sole()->severity_scheme));

        $historical = $this->warning($ana, ['severity_scheme' => null, 'occurred_at' => '2026-10-01']);
        $this->putRecord($historical, ['disciplinary_severity' => 'g2', 'description' => 'Advertência corrigida.'])->assertSessionHasNoErrors();

        $historical = $this->inTenant($this->organization, fn (): EvidenceRecord => $historical->fresh());
        $this->assertNull($historical->severity_scheme);
        $this->assertSame('Advertência / Falta de material (G2)', $historical->severityLabel());
    }

    // -------------------------------------------- associar depois (§1.3, §2)

    #[Test]
    public function a_warning_links_to_earlier_facts_of_the_same_student_and_class(): void
    {
        $ana = $this->enroll('Ana Costa');
        $first = $this->record($ana, EvidenceKind::MissingMaterial, '2026-10-01');
        $second = $this->record($ana, EvidenceKind::MissingMaterial, '2026-10-05');
        $homework = $this->record($ana, EvidenceKind::Homework, '2026-10-06', HomeworkStatus::NotDone);
        $warning = $this->warning($ana);

        $this->linkFacts($warning, [$first, $second, $homework])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(3, $this->links());
        $this->assertSame('Advertência associada.', $this->toast()['message']);
        $this->assertSame(
            [$first->ulid, $second->ulid, $homework->ulid],
            $this->inTenant($this->organization, fn (): array => $warning->fresh()->motivatingFacts->pluck('ulid')->all()),
        );

        // Again: nothing doubles.
        $this->linkFacts($warning, [$first])->assertSessionHasNoErrors();
        $this->assertSame(3, $this->links());
    }

    #[Test]
    public function another_students_fact_is_refused(): void
    {
        $ana = $this->enroll('Ana Costa');
        $bruno = $this->enroll('Bruno Dias');
        $warning = $this->warning($ana);

        $this->linkFacts($warning, [$this->record($bruno, EvidenceKind::Lateness, '2026-10-05')])
            ->assertStatus(422)->assertJsonValidationErrors(['facts']);

        $this->assertSame(0, $this->links());
    }

    #[Test]
    public function a_fact_of_another_class_is_refused(): void
    {
        $ana = $this->enroll('Ana Costa');
        $otherClass = $this->secondClass();
        $anaThere = $this->enroll('Ana Costa', [], $otherClass);
        $warning = $this->warning($ana);

        $this->linkFacts($warning, [$this->record($anaThere, EvidenceKind::Lateness, '2026-10-05', class: $otherClass)])
            ->assertStatus(422)->assertJsonValidationErrors(['facts']);

        $this->assertSame(0, $this->links());
    }

    #[Test]
    public function a_fact_of_another_organization_is_not_found(): void
    {
        $ana = $this->enroll('Ana Costa');
        $warning = $this->warning($ana);

        $stranger = User::factory()->create();
        $elsewhere = $stranger->personalOrganization();
        $foreign = $this->inTenant($elsewhere, function () use ($elsewhere, $stranger): EvidenceRecord {
            $class = SchoolClass::factory()->recycle($elsewhere)->create();
            $student = Student::factory()->recycle($elsewhere)->create();
            $enrollment = Enrollment::create(['class_id' => $class->id, 'student_id' => $student->id, 'enrolled_on' => '2026-09-01', 'status' => 'active', 'is_late_entry' => false]);

            return EvidenceRecord::create(['class_id' => $class->id, 'enrollment_id' => $enrollment->id, 'occurred_at' => '2026-10-05', 'kind' => 'lateness', 'description' => '', 'created_by' => $stranger->id]);
        });

        $this->linkFacts($warning, [$foreign])->assertNotFound();
        $this->assertSame(0, $this->inTenant($elsewhere, fn (): int => EvidenceRecordConsequence::query()->count()));

        // And a warning of another organization is not found either.
        $this->actingAs($stranger)->withSession(['organization_id' => $elsewhere->id])
            ->postJson('/records/'.$warning->ulid.'/advertencia/factos', ['facts' => [$foreign->ulid]])->assertNotFound();
    }

    #[Test]
    public function the_unavailable_equipment_is_refused(): void
    {
        $ana = $this->enroll('Ana Costa');
        $warning = $this->warning($ana);

        $this->linkFacts($warning, [$this->record($ana, EvidenceKind::EquipmentUnavailable, '2026-10-05')])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['facts' => 'O equipamento indisponível não é imputável ao aluno e não pode motivar uma advertência.']);

        $this->assertSame(0, $this->links());
    }

    #[Test]
    public function a_deleted_fact_or_a_deleted_warning_is_refused(): void
    {
        $ana = $this->enroll('Ana Costa');
        $warning = $this->warning($ana);
        $fact = $this->record($ana, EvidenceKind::Lateness, '2026-10-05');
        $this->inTenant($this->organization, fn () => $fact->delete());

        $this->linkFacts($warning, [$fact])->assertStatus(422)->assertJsonValidationErrors(['facts']);

        $other = $this->record($ana, EvidenceKind::Lateness, '2026-10-06');
        $this->inTenant($this->organization, fn () => $warning->delete());
        $this->linkFacts($warning, [$other])->assertNotFound();

        $this->assertSame(0, $this->links());
    }

    #[Test]
    public function a_fact_that_already_has_a_warning_is_refused_and_nothing_is_written(): void
    {
        $ana = $this->enroll('Ana Costa');
        $fact = $this->record($ana, EvidenceKind::Lateness, '2026-10-05');
        $free = $this->record($ana, EvidenceKind::Lateness, '2026-10-06');
        $first = $this->warning($ana, ['occurred_at' => '2026-10-07']);
        $second = $this->warning($ana, ['occurred_at' => '2026-10-08']);

        $this->linkFacts($first, [$fact])->assertSessionHasNoErrors();
        $this->linkFacts($second, [$free, $fact])->assertStatus(422)->assertJsonValidationErrors(['facts' => 'Um destes registos já está associado a outra advertência.']);

        // All or nothing: the free one was not linked either.
        $this->assertSame(1, $this->links());
        $this->assertLinked($first, $fact);
    }

    #[Test]
    public function the_table_itself_refuses_a_second_warning_for_one_fact(): void
    {
        $ana = $this->enroll('Ana Costa');
        $fact = $this->record($ana, EvidenceKind::Lateness, '2026-10-05');
        $first = $this->warning($ana);
        $second = $this->warning($ana);

        $this->inTenant($this->organization, fn () => EvidenceRecordConsequence::create(['consequence_record_id' => $first->id, 'fact_record_id' => $fact->id, 'created_by' => $this->teacher->id]));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->inTenant($this->organization, fn () => EvidenceRecordConsequence::create(['consequence_record_id' => $second->id, 'fact_record_id' => $fact->id, 'created_by' => $this->teacher->id]));
    }

    #[Test]
    public function only_a_g2_warning_of_a_student_can_be_linked(): void
    {
        $ana = $this->enroll('Ana Costa');
        $fact = $this->record($ana, EvidenceKind::Lateness, '2026-10-05');

        $this->linkFacts($this->warning($ana, ['disciplinary_severity' => 'g3']), [$fact])->assertStatus(422)->assertJsonValidationErrors(['facts']);
        $this->linkFacts($this->record($ana, EvidenceKind::Lateness, '2026-10-06'), [$fact])->assertStatus(422)->assertJsonValidationErrors(['facts']);
        $this->linkFacts($this->warning($ana, ['enrollment_id' => null]), [$fact])->assertStatus(422)->assertJsonValidationErrors(['facts']);

        $this->assertSame(0, $this->links());
    }

    #[Test]
    public function who_cannot_write_in_the_class_cannot_link(): void
    {
        $ana = $this->enroll('Ana Costa');
        $warning = $this->warning($ana);
        $fact = $this->record($ana, EvidenceKind::Lateness, '2026-10-05');
        $colleague = $this->colleagueTeaching();

        $this->linkFacts($warning, [$fact], $colleague)->assertForbidden();
        $this->actingAs($colleague)->withSession(['organization_id' => $this->organization->id])
            ->getJson('/records/'.$warning->ulid.'/advertencia/factos')->assertForbidden();

        $this->assertSame(0, $this->links());
    }

    #[Test]
    public function a_higher_education_unit_never_reaches_the_warning_link(): void
    {
        $ana = $this->enroll('Ana Costa');
        $fact = $this->record($ana, EvidenceKind::Lateness, '2026-10-12');
        $warning = $this->warning($ana);
        // A mesma turma passa a ser uma unidade curricular do Ensino Superior (só dados fictícios).
        DB::table('academic_years')->where('id', $this->schoolClass->academic_year_id)->update(['education_level' => 'higher', 'institution_name' => 'Instituição Fictícia']);

        $this->asTeacher()->getJson('/records/'.$warning->ulid.'/advertencia/factos')->assertNotFound();
        $this->linkFacts($warning, [$fact])->assertNotFound();
        $this->postRecord(['kind' => 'lateness', 'description' => '', 'enrollment_ids' => [$ana->id], 'apply_warning' => true])->assertNotFound();

        $this->assertSame(0, $this->links());
    }

    // ---------------------------------------------- ciclo de vida (condição 1)

    #[Test]
    public function annulling_the_warning_keeps_the_facts_and_deletes_the_links(): void
    {
        $ana = $this->enroll('Ana Costa');
        $fact = $this->record($ana, EvidenceKind::Lateness, '2026-10-05');
        $warning = $this->warning($ana);
        $this->linkFacts($warning, [$fact]);

        $this->asTeacher()->delete('/records/'.$warning->ulid)->assertRedirect();

        $this->assertSame(0, $this->links());
        $this->assertTrue($this->inTenant($this->organization, fn (): bool => EvidenceRecord::query()->whereKey($fact->id)->exists()));
    }

    #[Test]
    public function deleting_a_fact_keeps_the_warning_which_becomes_standalone(): void
    {
        $ana = $this->enroll('Ana Costa');
        $fact = $this->record($ana, EvidenceKind::Lateness, '2026-10-05');
        $warning = $this->warning($ana);
        $this->linkFacts($warning, [$fact]);

        $this->asTeacher()->delete('/records/'.$fact->ulid)->assertRedirect();

        $this->assertSame(0, $this->links());
        $this->asTeacher()->get('/classes/'.$this->schoolClass->ulid.'/records')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('records', fn ($records): bool => collect($records)->firstWhere('ulid', $warning->ulid)['consequence'] === ['role' => 'warning', 'facts' => []]));
    }

    #[Test]
    public function any_soft_delete_of_the_model_deletes_the_links_physically_even_outside_the_screens(): void
    {
        $ana = $this->enroll('Ana Costa');
        $fact = $this->record($ana, EvidenceKind::Lateness, '2026-10-05');
        $other = $this->record($ana, EvidenceKind::Lateness, '2026-10-06');
        $warning = $this->warning($ana);
        $this->linkFacts($warning, [$fact, $other]);

        // An import cleanup, a back-office tool, a command: the model event does it.
        $this->inTenant($this->organization, fn () => $fact->delete());
        $this->assertSame(1, DB::table('evidence_record_consequences')->count());

        $this->inTenant($this->organization, fn () => $warning->delete());
        $this->assertSame(0, DB::table('evidence_record_consequences')->count());
    }

    #[Test]
    public function restoring_a_record_never_resurrects_its_links(): void
    {
        $ana = $this->enroll('Ana Costa');
        $fact = $this->record($ana, EvidenceKind::Lateness, '2026-10-05');
        $warning = $this->warning($ana);
        $this->linkFacts($warning, [$fact]);

        $this->inTenant($this->organization, function () use ($fact, $warning): void {
            $fact->delete();
            $warning->delete();
            EvidenceRecord::withTrashed()->whereKey([$fact->id, $warning->id])->get()->each->restore();
        });

        $this->assertSame(0, $this->links());
    }

    #[Test]
    public function reads_join_only_links_whose_two_records_are_alive(): void
    {
        $ana = $this->enroll('Ana Costa');
        $fact = $this->record($ana, EvidenceKind::Lateness, '2026-10-05');
        $kept = $this->record($ana, EvidenceKind::Lateness, '2026-10-06');
        $warning = $this->warning($ana);
        $this->linkFacts($warning, [$fact, $kept]);

        // A mass soft delete fires no model event: the link stays in the table, and no read sees it.
        $this->inTenant($this->organization, fn () => EvidenceRecord::query()->whereKey($fact->id)->delete());
        $this->assertSame(2, DB::table('evidence_record_consequences')->count());

        $this->inTenant($this->organization, function () use ($warning, $kept): void {
            $this->assertSame(1, EvidenceRecordConsequence::query()->live()->count());
            $this->assertSame([$kept->ulid], $warning->fresh()->motivatingFacts->pluck('ulid')->all());
        });

        // And that stale link never blocks the restored fact from a new warning.
        $this->inTenant($this->organization, fn () => EvidenceRecord::withTrashed()->whereKey($fact->id)->first()?->restore());
        $this->inTenant($this->organization, fn () => EvidenceRecord::query()->whereKey($warning->id)->delete());
        $fresh = $this->warning($ana, ['occurred_at' => '2026-10-12']);
        $this->linkFacts($fresh, [$fact])->assertSessionHasNoErrors();
        $this->assertLinked($fresh, $fact);
    }

    #[Test]
    public function unlinking_a_fact_deletes_only_that_link(): void
    {
        $ana = $this->enroll('Ana Costa');
        $fact = $this->record($ana, EvidenceKind::Lateness, '2026-10-05');
        $other = $this->record($ana, EvidenceKind::Lateness, '2026-10-06');
        $warning = $this->warning($ana);
        $this->linkFacts($warning, [$fact, $other]);

        $this->asTeacher()->delete('/records/'.$warning->ulid.'/advertencia/factos/'.$fact->ulid)->assertRedirect();

        $this->assertSame(1, $this->links());
        $this->assertLinked($warning, $other);
        $this->assertSame(3, $this->inTenant($this->organization, fn (): int => EvidenceRecord::query()->count()));

        // Unlinking what is not linked is not found.
        $this->asTeacher()->deleteJson('/records/'.$warning->ulid.'/advertencia/factos/'.$fact->ulid)->assertNotFound();
    }

    // ---------------------------------------------------- editar (condição 5)

    #[Test]
    public function a_linked_fact_cannot_become_unavailable_equipment_or_another_student(): void
    {
        $ana = $this->enroll('Ana Costa');
        $bruno = $this->enroll('Bruno Dias');
        $fact = $this->record($ana, EvidenceKind::MissingMaterial, '2026-10-05');
        $warning = $this->warning($ana);
        $this->linkFacts($warning, [$fact]);

        $this->putRecord($fact, ['kind' => 'equipment_unavailable', 'materials' => ['digital_kit_laptop'], 'unavailability_reason' => 'broken'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['kind' => 'Este registo está associado a uma advertência. Retire a associação antes de mudar o tipo.']);
        $this->putRecord($fact, ['kind' => 'positive_behaviour', 'description' => 'Ajudou.'])->assertStatus(422)->assertJsonValidationErrors(['kind']);
        $this->putRecord($fact, ['enrollment_id' => $bruno->id])->assertStatus(422)->assertJsonValidationErrors(['enrollment_id']);

        $this->assertSame(EvidenceKind::MissingMaterial, $this->inTenant($this->organization, fn () => $fact->fresh()->kind));

        // Into another eligible kind, it may.
        $this->putRecord($fact, ['kind' => 'lateness'])->assertSessionHasNoErrors();
        $this->assertLinked($warning, $fact);
    }

    #[Test]
    public function a_linked_warning_stays_a_g2_warning_of_the_same_student(): void
    {
        $ana = $this->enroll('Ana Costa');
        $fact = $this->record($ana, EvidenceKind::Lateness, '2026-10-05');
        $warning = $this->warning($ana);
        $this->linkFacts($warning, [$fact]);

        $this->putRecord($warning, ['kind' => 'incident', 'disciplinary_severity' => 'g3'])->assertStatus(422)->assertJsonValidationErrors(['kind']);
        $this->putRecord($warning, ['kind' => 'incident', 'disciplinary_severity' => 'g2', 'description' => 'Advertência registada.'])->assertSessionHasNoErrors();

        $this->assertSame('2026-12', $this->inTenant($this->organization, fn () => $warning->fresh()->severity_scheme));
    }

    // ------------------------------------------------------- linhas e lista

    #[Test]
    public function the_class_rows_carry_the_link_both_ways_without_names(): void
    {
        $ana = $this->enroll('Ana Costa');
        $fact = $this->record($ana, EvidenceKind::MissingMaterial, '2026-10-05');
        $warning = $this->warning($ana);
        $this->linkFacts($warning, [$fact]);

        $this->asTeacher()->get('/classes/'.$this->schoolClass->ulid.'/records')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('records', function ($records) use ($fact, $warning): bool {
                    $records = collect($records);
                    $factRow = $records->firstWhere('ulid', $fact->ulid);
                    $warningRow = $records->firstWhere('ulid', $warning->ulid);

                    return $factRow['consequence'] === ['role' => 'fact', 'warning_ulid' => $warning->ulid]
                        && $factRow['warning_eligible'] === true
                        && $warningRow['consequence']['role'] === 'warning'
                        && count($warningRow['consequence']['facts']) === 1
                        && $warningRow['consequence']['facts'][0]['ulid'] === $fact->ulid
                        && $warningRow['consequence']['facts'][0]['kind_label'] === 'Falta de material'
                        && ! str_contains((string) json_encode($warningRow['consequence']), 'Ana');
                }));
    }

    #[Test]
    public function the_eligible_list_has_only_earlier_facts_of_the_same_student_and_class(): void
    {
        $ana = $this->enroll('Ana Costa');
        $bruno = $this->enroll('Bruno Dias');
        $lateness = $this->record($ana, EvidenceKind::Lateness, '2026-10-01');
        $homeworkDone = $this->record($ana, EvidenceKind::Homework, '2026-10-02', HomeworkStatus::Done);
        $equipment = $this->record($ana, EvidenceKind::EquipmentUnavailable, '2026-10-03');
        $this->record($bruno, EvidenceKind::Lateness, '2026-10-04');
        $taken = $this->record($ana, EvidenceKind::MissingMaterial, '2026-10-05');
        $later = $this->record($ana, EvidenceKind::Lateness, '2026-10-12');
        $warning = $this->warning($ana, ['occurred_at' => '2026-10-10']);
        $earlierWarning = $this->warning($ana, ['occurred_at' => '2026-10-06']);
        $this->linkFacts($earlierWarning, [$taken]);

        $facts = collect($this->asTeacher()->getJson('/records/'.$warning->ulid.'/advertencia/factos')->assertOk()->json('facts'))->keyBy('ulid');

        $this->assertSame([$lateness->ulid, $taken->ulid], $facts->keys()->all());
        // Nunca presumir: nenhum facto vem marcado, mesmo os que ainda não têm advertência.
        $this->assertFalse($facts[$lateness->ulid]['preselected']);
        $this->assertFalse($facts[$taken->ulid]['preselected']);
        $this->assertTrue($facts[$taken->ulid]['linked_elsewhere']);
        $this->assertFalse($facts->has($homeworkDone->ulid));
        $this->assertFalse($facts->has($equipment->ulid));
        $this->assertFalse($facts->has($later->ulid));
    }
}
