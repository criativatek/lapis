<?php

namespace Tests\Feature\Students;

use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentMerge;
use App\Models\User;
use App\Services\Students\FindRedundantEmptyStudents;
use App\Support\Students\StudentReferences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Students\Concerns\BuildsStudentMergeFixtures;
use Tests\TestCase;

/**
 * «REGISTOS REPETIDOS SEM TURMA NEM DADOS» (§10.25): regularizar, de uma vez e com confirmação, as
 * fichas que só existem por uma lista de turma ter sido importada outra vez. Nunca automático,
 * nunca entre organizações; o servidor volta a verificar cada ficha ao unir. SÓ DADOS FICTÍCIOS.
 */
class RegularizeRedundantStudentsTest extends TestCase
{
    use BuildsStudentMergeFixtures, RefreshDatabase;

    private User $owner;

    private Organization $personal;

    private SchoolClass $class;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeToday();
        [$this->owner, $this->personal] = $this->personalAccount();
        $this->class = $this->makeClass($this->personal, '7.º A', [$this->owner->id => 'owner']);
    }

    /** @return list<array{absorbed: array<string, mixed>, kept: array<string, mixed>}> */
    private function redundant(?User $user = null, ?Organization $organization = null): array
    {
        $items = [];

        $this->actAs($user ?? $this->owner, $organization ?? $this->personal)->get('/alunos-duplicados')
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$items): void {
                $page->component('students/Duplicates')->loadDeferredProps(function (Assert $deferred) use (&$items): void {
                    $items = $deferred->toArray()['props']['redundant']['items'];
                });
            });

        return $items;
    }

    /** @return list<string> */
    /** @return array<string, int> */
    private function excluded(): array
    {
        $excluded = [];

        $this->actAs($this->owner, $this->personal)->get('/alunos-duplicados')
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$excluded): void {
                $page->loadDeferredProps(function (Assert $deferred) use (&$excluded): void {
                    $excluded = $deferred->toArray()['props']['redundant']['excluded'];
                });
            });

        return $excluded;
    }

    /** @return array<string, mixed> */
    private function redundantProp(?User $user = null, ?Organization $organization = null): array
    {
        $prop = [];

        $this->actAs($user ?? $this->owner, $organization ?? $this->personal)->get('/alunos-duplicados')
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$prop): void {
                $page->loadDeferredProps(function (Assert $deferred) use (&$prop): void {
                    $prop = $deferred->toArray()['props']['redundant'];
                });
            });

        return $prop;
    }

    private function absorbedUlids(): array
    {
        return array_map(fn (array $item): string => $item['absorbed']['ulid'], $this->redundant());
    }

    /**
     * @param  list<string>  $ulids
     */
    private function regularize(array $ulids, bool $confirmed = true, ?User $user = null, ?Organization $organization = null): TestResponse
    {
        return $this->actAs($user ?? $this->owner, $organization ?? $this->personal)
            ->post('/alunos-duplicados/regularizar', ['students' => $ulids] + ($confirmed ? ['confirmed' => true] : []));
    }

    /** Uma ficha com turma e a gémea vazia. @return array{Student, Student} gémea, vazia */
    private function pair(string $name = 'Maria Silva'): array
    {
        return [
            $this->enrolled($this->personal, $this->class, $name),
            $this->unenrolled($this->personal, $name),
        ];
    }

    // ------------------------------------------------------------ as condições

    #[Test]
    public function an_empty_record_with_exactly_one_twin_in_a_class_is_listed_with_the_preview(): void
    {
        [$twin, $empty] = $this->pair();

        $items = $this->redundant();

        $this->assertCount(1, $items);
        $this->assertSame($empty->ulid, $items[0]['absorbed']['ulid']);
        $this->assertSame($twin->ulid, $items[0]['kept']['ulid']);
        $this->assertSame(['7.º A'], $items[0]['kept']['classes']);
        $this->assertSame('Maria Silva', $items[0]['kept']['name']);
    }

    #[Test]
    public function a_record_with_any_enrollment_of_any_state_is_not_listed(): void
    {
        $this->enrolled($this->personal, $this->class, 'Maria Silva');
        $this->enrolled($this->personal, $this->class, 'Maria Silva', 'concluded');

        $this->assertSame([], $this->redundant());
    }

    #[Test]
    public function a_record_with_data_in_any_table_of_the_inventory_is_not_listed(): void
    {
        [, $empty] = $this->pair();
        $other = $this->unenrolled($this->personal, 'Outra Pessoa');
        $accompaniment = $this->accompany($this->personal, $other, $this->owner, $this->owner);
        $this->assertSame([$empty->ulid], $this->absorbedUlids());

        $parents = ['organizations' => $this->personal->id, 'users' => $this->owner->id, 'students' => $empty->id, 'accompaniments' => $accompaniment->id, 'classes' => $this->class->id];
        $colleague = $this->plainUser('Colega Fictícia');
        $relationship = $this->insertRow('collaboration_relationships', ['user_one_id' => min($this->owner->id, $colleague->id), 'user_two_id' => max($this->owner->id, $colleague->id), 'active_key' => 'chave', 'ended_at' => null], $parents);
        $parents['direct_collaboration_requests'] = $this->insertRow('direct_collaboration_requests', ['relationship_id' => $relationship, 'requester_id' => $this->owner->id, 'recipient_id' => $colleague->id, 'kind' => 'consultation', 'status' => 'sent'], $parents);
        $parents['timetable_activities'] = $this->insertRow('timetable_activities', ['kind' => 'student_support', 'day_of_week' => 1, 'ends_at' => '11:00:00'], $parents);
        $parents['timetable_activity_sessions'] = $this->insertRow('timetable_activity_sessions', ['activity_kind' => 'student_support', 'ends_at' => '11:00:00'], $parents);

        $closed = [
            'lesson_attendances' => ['status' => 'present'],
            'interventions' => ['class_id' => null, 'target_type' => 'student', 'domain_relation' => 'none', 'status' => 'in_progress', 'description_source' => 'manual', 'started_on' => '2026-09-20', 'title' => 'x', 'description' => 'x'],
            'reports' => ['type' => 'accompaniment_synthesis', 'status' => 'draft'],
            'student_goals' => ['status' => 'in_progress', 'area' => null, 'indicator_type' => 'narrative'],
            'student_notebook_entries' => ['scope' => 'private', 'kind' => 'achievement', 'context' => 'general'],
            'collaboration_requests' => ['kind' => 'consultation', 'status' => 'sent', 'recipient_type' => 'accompaniers', 'context_class_id' => null],
            'timetable_activity_session_participants' => ['presence' => 'present'],
            'support_handovers' => ['modality' => null],
        ];

        $tables = FindRedundantEmptyStudents::dataTables();
        $this->assertNotEmpty($tables);

        foreach ($tables as $table => $column) {
            [$twin, $victim] = $this->pair('Aluno '.str_replace('_', ' ', $table));
            $anchored = match ($table) {
                'interventions', 'reports' => ['accompaniment_id' => $accompaniment->id],
                'collaboration_requests' => ['context_accompaniment_id' => $accompaniment->id],
                default => [],
            };
            $this->assertContains($victim->ulid, $this->absorbedUlids(), "{$table}: devia estar na lista antes de ter dados.");

            $this->insertRow($table, [$column => $victim->id] + $anchored + ($closed[$table] ?? []), $parents);

            $this->assertNotContains($victim->ulid, $this->absorbedUlids(), "{$table}: uma linha tira a ficha da lista.");
            $this->assertNotNull($twin);
        }
    }

    #[Test]
    public function the_criterion_covers_every_table_of_the_merge_inventory(): void
    {
        $covered = [...array_keys(FindRedundantEmptyStudents::dataTables()), 'enrollments'];

        // Cada tabela que se move com o aluno é «dado», salvo as inscrições (condição a, à parte).
        $this->assertSame([], array_values(array_diff(StudentReferences::MOVED, $covered)));
        // Uma tabela especial nova tem de ser decidida aqui antes de a lista a ignorar.
        $this->assertSame([], array_values(array_diff(StudentReferences::SPECIAL, FindRedundantEmptyStudents::SPECIAL_HANDLED)));
    }

    #[Test]
    public function identity_attributes_the_twin_lacks_take_the_record_out(): void
    {
        $twin = $this->enrolled($this->personal, $this->class, 'Maria Silva');
        $this->identify($this->personal, $twin, 'Maria Silva', ['school_number' => '1234', 'birth_date' => '2012-05-06']);

        $same = $this->unenrolled($this->personal, 'Maria Silva', ['school_number' => '1234', 'birth_date' => '2012-05-06']);
        $this->assertSame([$same->ulid], $this->absorbedUlids(), 'Os mesmos valores que a gémea têm: entra.');

        $other = $this->unenrolled($this->personal, 'Maria Silva', ['school_number' => '9999']);
        $born = $this->unenrolled($this->personal, 'Maria Silva', ['birth_date' => '2013-01-01']);
        $photo = $this->unenrolled($this->personal, 'Maria Silva', ['photo_path' => 'students/foto.jpg']);
        $this->assertSame([$same->ulid], $this->absorbedUlids());
        $this->assertNotNull($other);
        $this->assertNotNull($born);
        $this->assertNotNull($photo);
    }

    #[Test]
    public function a_record_with_a_number_the_twin_does_not_have_is_left_to_the_pair_review(): void
    {
        $this->enrolled($this->personal, $this->class, 'Maria Silva');
        $this->unenrolled($this->personal, 'Maria Silva', ['school_number' => '1234']);

        $this->assertSame([], $this->redundant());
    }

    #[Test]
    public function it_needs_exactly_one_twin_with_an_enrollment_in_the_same_organization(): void
    {
        // Duas gémeas com turma: não entra.
        $this->enrolled($this->personal, $this->class, 'Maria Silva');
        $this->enrolled($this->personal, $this->class, 'maria  silva');
        $this->unenrolled($this->personal, 'Maria Silva');
        // Sem gémea com turma (só outra ficha vazia): não entra.
        $this->unenrolled($this->personal, 'Rui Costa');
        $this->unenrolled($this->personal, 'Rui Costa');
        // Gémea só noutra organização: não entra.
        [, $other] = $this->personalAccount('Outra Professora');
        $this->enrolled($other, $this->makeClass($other, '5.º B'), 'Ana Lopes');
        $this->unenrolled($this->personal, 'Ana Lopes');

        $this->assertSame([], $this->redundant());
    }

    #[Test]
    public function the_same_name_is_compared_without_accents_case_or_particles(): void
    {
        $twin = $this->enrolled($this->personal, $this->class, 'João da Silva');
        $empty = $this->unenrolled($this->personal, 'JOAO SILVA');
        $this->unenrolled($this->personal, 'João Silva Santos');

        $items = $this->redundant();

        $this->assertCount(1, $items);
        $this->assertSame($empty->ulid, $items[0]['absorbed']['ulid']);
        $this->assertSame($twin->ulid, $items[0]['kept']['ulid']);
    }

    #[Test]
    public function a_pair_marked_as_different_students_is_not_listed(): void
    {
        [$twin, $empty] = $this->pair();
        $this->actAs($this->owner, $this->personal)->post('/alunos-duplicados/diferentes', ['keep' => $twin->ulid, 'absorb' => $empty->ulid])->assertRedirect();

        $this->assertSame([], $this->redundant());
    }

    // ------------------------------------------------------------ a união

    #[Test]
    public function merging_needs_the_explicit_confirmation_and_changes_nothing_without_it(): void
    {
        [, $empty] = $this->pair();

        $this->regularize([$empty->ulid], confirmed: false)->assertSessionHasErrors('confirmed');

        $this->assertTrue($this->studentExists($empty));
    }

    #[Test]
    public function merging_absorbs_each_record_in_its_twin_with_one_merge_record_and_one_audit_each_and_loses_nothing(): void
    {
        [$twinA, $emptyA] = $this->pair('Maria Silva');
        [$twinB, $emptyB] = $this->pair('Rui Costa');
        $accompaniment = $this->accompany($this->personal, $twinA, $this->owner, $this->owner);
        $enrollments = DB::table('enrollments')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        $before = Student::withoutGlobalScopes()->count();

        $this->regularize([$emptyA->ulid, $emptyB->ulid])->assertRedirect('/alunos-duplicados');

        $this->assertFalse($this->studentExists($emptyA));
        $this->assertFalse($this->studentExists($emptyB));
        $this->assertTrue($this->studentExists($twinA) && $this->studentExists($twinB));
        $this->assertSame($before - 2, Student::withoutGlobalScopes()->count());
        $this->assertSame($enrollments, DB::table('enrollments')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(), 'A gémea fica com as inscrições como estavam.');
        $this->assertSame($twinA->id, (int) DB::table('accompaniments')->where('id', $accompaniment->id)->value('student_id'));
        $this->assertSame(2, StudentMerge::withoutGlobalScopes()->count());
        $this->assertEqualsCanonicalizing([$twinA->id, $twinB->id], StudentMerge::withoutGlobalScopes()->pluck('kept_student_id')->all());
        $this->assertSame(2, AuditEvent::withoutGlobalScopes()->where('event', 'student.merged')->count());
        $this->assertSame('Maria Silva', DB::table('student_identities')->where('student_id', $twinA->id)->exists() ? $this->inTenant($this->personal, fn () => $twinA->fresh()->identity->display_name) : null);
    }

    #[Test]
    public function the_server_rechecks_every_record_and_skips_the_ones_that_no_longer_qualify(): void
    {
        [, $stillEmpty] = $this->pair('Maria Silva');
        [, $gotData] = $this->pair('Rui Costa');
        [, $gotClass] = $this->pair('Ana Lopes');
        $this->unenrolled($this->personal, 'Pedro Dias'); // sem gémea: nunca esteve na lista
        $notEligible = $this->unenrolled($this->personal, 'Pedro Dias');

        // Depois de a lista ser vista, uma ficha ganha dados e outra ganha uma turma.
        $this->accompany($this->personal, $gotData, $this->owner, $this->owner);
        $this->inTenant($this->personal, fn () => Enrollment::factory()->recycle($this->personal)->create(['class_id' => $this->class->id, 'student_id' => $gotClass->id, 'status' => 'active']));

        $this->regularize([$stillEmpty->ulid, $gotData->ulid, $gotClass->ulid, $notEligible->ulid, '01ARZ3NDEKTSV4RRFFQ69G5FAV'])
            ->assertRedirect('/alunos-duplicados');

        $this->assertFalse($this->studentExists($stillEmpty));
        $this->assertTrue($this->studentExists($gotData));
        $this->assertTrue($this->studentExists($gotClass));
        $this->assertTrue($this->studentExists($notEligible));
        $this->assertSame(1, StudentMerge::withoutGlobalScopes()->count());
        $this->assertSame(1, AuditEvent::withoutGlobalScopes()->where('event', 'student.merged')->count());
    }

    #[Test]
    public function records_that_do_not_qualify_are_counted_by_reason_without_names(): void
    {
        // Duas gémeas com turma (a mesma pessoa numa turma disciplinar e na de Direção de Turma).
        $this->enrolled($this->personal, $this->class, 'Maria Silva');
        $this->enrolled($this->personal, $this->makeClass($this->personal, '7.º DT', [$this->owner->id => 'owner']), 'Maria Silva');
        $this->unenrolled($this->personal, 'Maria Silva');
        // Com fotografia, e com n.º de processo que a gémea não tem.
        $this->enrolled($this->personal, $this->class, 'Rui Costa');
        $this->unenrolled($this->personal, 'Rui Costa', ['photo_path' => 'students/foto.jpg']);
        $this->enrolled($this->personal, $this->class, 'Ana Lopes');
        $this->unenrolled($this->personal, 'Ana Lopes', ['school_number' => '77']);
        // Marcada como diferente.
        [$twin, $marked] = $this->pair('Pedro Dias');
        $this->actAs($this->owner, $this->personal)->post('/alunos-duplicados/diferentes', ['keep' => $twin->ulid, 'absorb' => $marked->ulid]);
        // Sem gémea com turma.
        $this->unenrolled($this->personal, 'Sozinho Fictício');
        // E uma que entra.
        $this->pair('Rita Matos');
        // Uma com dados não é «sem dados»: não conta em nenhum motivo.
        [, $withData] = $this->pair('Hugo Neves');
        $this->accompany($this->personal, $withData, $this->owner, $this->owner);

        $this->assertSame(['waiting_pairs' => 1, 'own_attributes' => 2, 'marked' => 1, 'no_twin' => 1], $this->excluded());
        $this->assertCount(1, $this->redundant());
    }

    #[Test]
    public function a_second_twin_with_a_class_appearing_after_the_preview_makes_the_post_skip_the_record(): void
    {
        [, $empty] = $this->pair('Maria Silva');
        $this->assertSame([$empty->ulid], $this->absorbedUlids());

        // Depois da pré-visualização, a mesma pessoa aparece noutra turma (nova inscrição).
        $this->enrolled($this->personal, $this->makeClass($this->personal, '7.º DT', [$this->owner->id => 'owner']), 'Maria Silva');

        $this->regularize([$empty->ulid])->assertRedirect('/alunos-duplicados');

        $this->assertTrue($this->studentExists($empty));
        $this->assertSame(0, StudentMerge::withoutGlobalScopes()->count());
        $summary = AuditEvent::withoutGlobalScopes()->where('event', 'student.merge_batch')->sole();
        $this->assertEquals(['requested' => 1, 'merged' => 0, 'skipped' => 1], $summary->properties); // MySQL reordena as chaves JSON
    }

    #[Test]
    public function the_batch_summary_event_has_no_subject_and_shows_in_the_activity_page(): void
    {
        [, $empty] = $this->pair('Maria Silva');
        $this->regularize([$empty->ulid])->assertRedirect();

        $event = AuditEvent::withoutGlobalScopes()->where('event', 'student.merge_batch')->sole();
        $this->assertNull($event->subject_type);
        $this->assertNull($event->subject_id);
        $this->assertStringNotContainsString('Maria', json_encode($event->toArray(), JSON_UNESCAPED_UNICODE));

        $this->actAs($this->owner, $this->personal)->get('/activity')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('events', fn ($events): bool => collect($events)->contains(fn ($row): bool => $row['event'] === 'student.merge_batch' && $row['subject_type'] === null)));
    }

    #[Test]
    public function the_batch_leaves_one_summary_event_with_counts_only_besides_one_event_per_merge(): void
    {
        [, $ok] = $this->pair('Maria Silva');
        [, $skipped] = $this->pair('Rui Costa');
        $this->accompany($this->personal, $skipped, $this->owner, $this->owner);

        $this->regularize([$ok->ulid, $skipped->ulid])->assertRedirect();

        $this->assertSame(1, AuditEvent::withoutGlobalScopes()->where('event', 'student.merged')->count());
        $summary = AuditEvent::withoutGlobalScopes()->where('event', 'student.merge_batch')->sole();
        $this->assertEquals(['requested' => 2, 'merged' => 1, 'skipped' => 1], $summary->properties); // MySQL reordena as chaves JSON
        $this->assertStringNotContainsString('Maria', json_encode($summary->toArray(), JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function the_message_says_how_many_were_merged_and_how_many_were_skipped(): void
    {
        [, $ok] = $this->pair('Maria Silva');
        [, $skipped] = $this->pair('Rui Costa');
        $this->accompany($this->personal, $skipped, $this->owner, $this->owner);

        $this->regularize([$ok->ulid, $skipped->ulid])->assertRedirect();

        $toast = session('inertia.flash_data.toast') ?? session('toast') ?? null;
        $this->assertStringContainsString('Foi unido 1 registo', json_encode($toast, JSON_UNESCAPED_UNICODE) ?: '');
        $this->assertStringContainsString('1 foi saltado', json_encode($toast, JSON_UNESCAPED_UNICODE) ?: '');
    }

    #[Test]
    public function a_record_of_another_organization_is_never_merged(): void
    {
        [$stranger, $theirs] = $this->personalAccount('Outra Professora');
        $theirClass = $this->makeClass($theirs, '5.º B', [$stranger->id => 'owner']);
        $this->enrolled($theirs, $theirClass, 'Maria Silva');
        $theirEmpty = $this->unenrolled($theirs, 'Maria Silva');

        $this->regularize([$theirEmpty->ulid])->assertRedirect();

        $this->assertTrue($this->studentExists($theirEmpty));
        $this->assertSame(0, StudentMerge::withoutGlobalScopes()->count());
    }

    #[Test]
    public function the_request_is_limited_to_two_hundred_records(): void
    {
        $ulids = array_map(fn (int $index): string => sprintf('01ARZ3NDEKTSV4RRFFQ69G%04d', $index), range(1, 201));

        $this->regularize($ulids)->assertSessionHasErrors('students');
        $this->regularize([])->assertSessionHasErrors('students');
    }

    // ------------------------------------------------------------ a política

    #[Test]
    public function in_an_institution_only_the_head_may_regularize_and_a_teacher_gets_a_404(): void
    {
        $head = $this->plainUser('Responsável Fictício');
        $teacher = $this->plainUser('Professor Fictício');
        $school = $this->institution($head, [$teacher]);
        $class = $this->makeClass($school, '7.º B', [$teacher->id => 'owner']);
        $this->enrolled($school, $class, 'Maria Silva');
        $empty = $this->unenrolled($school, 'Maria Silva');

        $this->regularize([$empty->ulid], user: $teacher, organization: $school)->assertNotFound();
        $this->assertTrue($this->studentExists($empty));

        $this->assertCount(1, $this->redundant($head, $school));
        $this->regularize([$empty->ulid], user: $head, organization: $school)->assertRedirect('/alunos-duplicados');
        $this->assertFalse($this->studentExists($empty));
    }

    #[Test]
    public function waiting_lists_the_empty_records_that_wait_for_the_pairs_with_a_class_and_never_another_organizations(): void
    {
        // Duas fichas com turma da mesma pessoa e duas vazias: as vazias esperam.
        $this->enrolled($this->personal, $this->class, 'Maria Silva');
        $this->enrolled($this->personal, $this->makeClass($this->personal, '7.º DT', [$this->owner->id => 'owner']), 'Maria Silva');
        $waitingA = $this->unenrolled($this->personal, 'Maria Silva');
        $waitingB = $this->unenrolled($this->personal, 'Maria Silva');
        // Uma que entra no lote e uma sem gémea: não esperam.
        [, $eligible] = $this->pair('Rita Matos');
        $alone = $this->unenrolled($this->personal, 'Sozinho Fictício');
        // Outra conta com a mesma situação: nunca aparece aqui.
        [$other, $otherOrg] = $this->personalAccount('Outra Professora');
        $this->enrolled($otherOrg, $this->makeClass($otherOrg, '5.º B', [$other->id => 'owner']), 'Maria Silva');
        $this->enrolled($otherOrg, $this->makeClass($otherOrg, '5.º DT', [$other->id => 'owner']), 'Maria Silva');
        $foreign = $this->unenrolled($otherOrg, 'Maria Silva');

        $mine = $this->redundantProp();

        $this->assertEqualsCanonicalizing([$waitingA->ulid, $waitingB->ulid], $mine['waiting']);
        $this->assertEquals(2, $mine['excluded']['waiting_pairs']);
        $this->assertNotContains($eligible->ulid, $mine['waiting']);
        $this->assertNotContains($alone->ulid, $mine['waiting']);
        $this->assertNotContains($foreign->ulid, $mine['waiting']);

        $this->assertEquals([$foreign->ulid], $this->redundantProp($other, $otherOrg)['waiting']);
    }

    #[Test]
    public function a_non_owner_gets_a_404_and_no_waiting_ulids(): void
    {
        $head = $this->plainUser('Responsável Fictício');
        $teacher = $this->plainUser('Professor Fictício');
        $school = $this->institution($head, [$teacher]);
        $this->enrolled($school, $this->makeClass($school, '7.º B', [$teacher->id => 'owner']), 'Maria Silva');
        $this->enrolled($school, $this->makeClass($school, '7.º C', [$teacher->id => 'owner']), 'Maria Silva');
        $empty = $this->unenrolled($school, 'Maria Silva');

        $response = $this->actAs($teacher, $school)->get('/alunos-duplicados');
        $response->assertNotFound();
        $this->assertStringNotContainsString($empty->ulid, (string) $response->getContent());

        $this->assertEquals([$empty->ulid], $this->redundantProp($head, $school)['waiting']);
    }

    #[Test]
    public function regularizing_is_refused_during_a_support_session(): void
    {
        [, $empty] = $this->pair();

        $this->actAs($this->owner, $this->personal)->withSession(['impersonator_id' => 999])
            ->post('/alunos-duplicados/regularizar', ['students' => [$empty->ulid], 'confirmed' => true])
            ->assertForbidden();

        $this->assertTrue($this->studentExists($empty));
    }
}
