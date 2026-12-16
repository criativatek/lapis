<?php

namespace Tests\Feature\Students;

use App\Actions\Students\MergeStudents;
use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentMerge;
use App\Models\User;
use App\Services\Students\StudentMergeRefused;
use App\Support\Limits\LimitKey;
use App\Support\Limits\Limits;
use App\Support\Privacy\BlindIndex;
use App\Support\Students\StudentReferences;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Students\Concerns\BuildsStudentMergeFixtures;
use Tests\TestCase;

/**
 * UNIR DOIS REGISTOS DO MESMO ALUNO (§10.25): nada se perde, nada muda de id, de data ou de autoria,
 * e quando algo impede a união nada é alterado.
 */
class MergeStudentsTest extends TestCase
{
    use BuildsStudentMergeFixtures, RefreshDatabase;

    private const OLD = '2026-03-04 05:06:07';

    /** @return array{User, Organization, SchoolClass} */
    private function world(): array
    {
        $this->freezeToday();
        [$user, $organization] = $this->personalAccount();

        return [$user, $organization, $this->makeClass($organization, '7.º A', [$user->id => 'owner'])];
    }

    /**
     * Os valores das colunas fechadas que o MySQL valida com CHECK. Em SQLite qualquer valor serve.
     *
     * @return array<string, array<string, mixed>>
     */
    private function closedValues(): array
    {
        return [
            'lesson_attendances' => ['status' => 'present'],
            'interventions' => ['class_id' => null, 'target_type' => 'student', 'domain_relation' => 'none', 'status' => 'in_progress', 'description_source' => 'manual', 'started_on' => '2026-09-20', 'title' => 'x', 'description' => 'x'],
            'reports' => ['type' => 'accompaniment_synthesis', 'status' => 'draft'],
            'student_goals' => ['status' => 'in_progress', 'area' => null, 'indicator_type' => 'narrative'],
            'student_notebook_entries' => ['scope' => 'private', 'kind' => 'achievement', 'context' => 'general'],
            'collaboration_requests' => ['kind' => 'consultation', 'status' => 'sent', 'recipient_type' => 'accompaniers', 'context_class_id' => null],
            'timetable_activity_session_participants' => ['presence' => 'present'],
            'support_handovers' => ['modality' => null],
        ];
    }

    #[Test]
    public function every_table_with_a_student_key_moves_with_the_same_id_ulid_dates_and_authorship(): void
    {
        [$user, $organization, $class] = $this->world();
        $kept = $this->unenrolled($organization, 'Maria Silva');
        $absorbed = $this->enrolled($organization, $class, 'Maria Silva');
        $enrollment = $this->enrollmentOf($absorbed, $class);
        $accompaniment = $this->accompany($organization, $absorbed, $user, $user);

        $parents = [
            'organizations' => $organization->id, 'users' => $user->id, 'students' => $absorbed->id,
            'enrollments' => $enrollment->id, 'accompaniments' => $accompaniment->id, 'classes' => $class->id,
        ];
        $colleague = $this->plainUser('Colega Fictícia');
        $relationship = $this->insertRow('collaboration_relationships', ['user_one_id' => min($user->id, $colleague->id), 'user_two_id' => max($user->id, $colleague->id), 'active_key' => 'chave', 'ended_at' => null], $parents);
        $parents['direct_collaboration_requests'] = $this->insertRow('direct_collaboration_requests', ['relationship_id' => $relationship, 'requester_id' => $user->id, 'recipient_id' => $colleague->id, 'kind' => 'consultation', 'status' => 'sent'], $parents);
        $parents['timetable_activities'] = $this->insertRow('timetable_activities', ['kind' => 'student_support', 'day_of_week' => 1, 'ends_at' => '11:00:00'], $parents);
        $parents['timetable_activity_sessions'] = $this->insertRow('timetable_activity_sessions', ['activity_kind' => 'student_support', 'ends_at' => '11:00:00'], $parents);
        $before = [];

        foreach (StudentReferences::MOVED as $table) {
            if (in_array($table, ['enrollments', 'accompaniments'], true)) {
                $id = $table === 'enrollments' ? $enrollment->id : $accompaniment->id;
            } else {
                $anchored = match ($table) {
                    'interventions', 'reports' => ['accompaniment_id' => $accompaniment->id],
                    'collaboration_requests' => ['context_accompaniment_id' => $accompaniment->id],
                    default => [],
                };
                $id = $this->insertRow($table, ['student_id' => $absorbed->id] + $anchored + ($this->closedValues()[$table] ?? []), $parents);
            }

            if (Schema::hasColumn($table, 'updated_at')) {
                DB::table($table)->where('id', $id)->update(['updated_at' => self::OLD]);
            }

            $before[$table] = [$id, $this->rowOf($table, $id)];
        }

        $merge = $this->merge($user, $organization, $kept, $absorbed);

        foreach ($before as $table => [$id, $row]) {
            $after = $this->rowOf($table, $id);

            $this->assertNotNull($after, "{$table}: a linha desapareceu.");
            $this->assertSame($kept->id, (int) $after['student_id'], "{$table}: não passou para o aluno que fica.");
            $this->assertEquals([...$row, 'student_id' => $kept->id], [...$after, 'student_id' => $kept->id], "{$table}: mudou mais do que o aluno.");
            $this->assertContains($id, $merge->manifest['moved'][$table] ?? [], "{$table}: falta no manifesto.");
        }

        $this->assertFalse($this->studentExists($absorbed));
        $this->assertSame(0, DB::table('student_identities')->where('student_id', $absorbed->id)->count());
    }

    #[Test]
    public function grades_and_classifications_are_identical_before_and_after(): void
    {
        [$user, $organization, $class] = $this->world();
        $kept = $this->unenrolled($organization, 'Maria Silva');
        $absorbed = $this->enrolled($organization, $class, 'Maria Silva');
        $enrollment = $this->enrollmentOf($absorbed, $class);
        $this->scoreOf($organization, $class, $enrollment, 17);
        $this->scoreOf($organization, $class, $enrollment, 9);

        $snapshot = fn (): array => DB::table('student_item_scores')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        $before = $snapshot();

        $this->merge($user, $organization, $kept, $absorbed);

        $this->assertCount(2, $before);
        $this->assertSame($before, $snapshot());
        $this->assertSame($kept->id, (int) DB::table('enrollments')->where('id', $enrollment->id)->value('student_id'));
    }

    #[Test]
    public function soft_deleted_rows_move_too(): void
    {
        [$user, $organization] = $this->world();
        $kept = $this->unenrolled($organization, 'Maria Silva');
        $absorbed = $this->unenrolled($organization, 'Maria Silva');
        $entry = $this->insertRow('student_notebook_entries', ['student_id' => $absorbed->id, 'deleted_at' => self::OLD] + $this->closedValues()['student_notebook_entries'], ['organizations' => $organization->id, 'users' => $user->id]);

        $this->merge($user, $organization, $kept, $absorbed);

        $row = $this->rowOf('student_notebook_entries', $entry);
        $this->assertSame($kept->id, (int) $row['student_id']);
        $this->assertNotNull($row['deleted_at']);
    }

    #[Test]
    public function history_and_authorship_are_intact_and_the_audit_trail_has_ids_only(): void
    {
        [$user, $organization] = $this->world();
        $kept = $this->unenrolled($organization, 'Maria Silva');
        $absorbed = $this->unenrolled($organization, 'Maria Silva Costa');
        $accompaniment = $this->accompany($organization, $absorbed, $user, $user, ['created_at' => self::OLD, 'updated_at' => self::OLD]);
        $auditBefore = AuditEvent::withoutGlobalScopes()->count();

        $merge = $this->merge($user, $organization, $kept, $absorbed);

        $row = $this->rowOf('accompaniments', $accompaniment->id);
        $this->assertSame($user->id, (int) $row['user_id']);
        $this->assertSame($user->id, (int) $row['assigned_by']);
        $this->assertSame(self::OLD, substr(str_replace('T', ' ', (string) $row['updated_at']), 0, 19));
        $this->assertSame($accompaniment->ulid, $row['ulid']);

        $events = AuditEvent::withoutGlobalScopes()->orderBy('id')->get();
        $this->assertSame($auditBefore + 1, $events->count());
        $event = $events->last();
        $this->assertSame('student.merged', $event->event);
        $this->assertSame($kept->id, (int) $event->subject_id);
        $this->assertSame($absorbed->id, $event->properties['absorbed_student_id']);
        $this->assertSame($merge->id, $event->properties['merge_id']);
        $json = (string) json_encode($event->properties).$event->summary;
        $this->assertStringNotContainsString('Maria', $json);
        $this->assertStringNotContainsString($absorbed->pseudonym_code, $json);
    }

    #[Test]
    public function the_trace_keeps_the_absorbed_ulid_and_pseudonym_and_a_manifest_without_content(): void
    {
        [$user, $organization] = $this->world();
        $kept = $this->unenrolled($organization, 'Maria Silva');
        $absorbed = $this->unenrolled($organization, 'Maria Silva', ['school_number' => '4444']);
        $accompaniment = $this->accompany($organization, $absorbed, $user, $user);

        $merge = $this->merge($user, $organization, $kept, $absorbed);

        $this->assertSame($absorbed->ulid, $merge->absorbed_student_ulid);
        $this->assertSame($absorbed->pseudonym_code, $merge->absorbed_pseudonym_code);
        $this->assertSame($kept->id, $merge->kept_student_id);
        $this->assertSame($user->id, $merge->merged_by);
        $this->assertSame([$accompaniment->id], $merge->manifest['moved']['accompaniments']);
        $this->assertCount(1, $merge->manifest['removed']['student_identities']);

        $manifest = $merge->manifest;
        array_walk_recursive($manifest, fn ($value) => $this->assertIsInt($value, 'O manifesto só leva tabelas e ids.'));
        $this->assertStringNotContainsString('Maria', (string) json_encode($manifest));

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('student_merges')->insert(['organization_id' => $organization->id, 'kept_student_id' => $kept->id, 'absorbed_student_ulid' => $absorbed->ulid, 'absorbed_pseudonym_code' => 'X', 'merged_at' => now(), 'manifest' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    }

    #[Test]
    public function the_chosen_name_stays_and_the_missing_identity_fields_are_filled(): void
    {
        Storage::fake('local');
        [$user, $organization] = $this->world();
        $kept = $this->unenrolled($organization, 'Maria S.', ['birth_date' => '2012-05-06']);
        $absorbed = $this->unenrolled($organization, 'Maria João Silva', ['school_number' => '1234', 'birth_date' => '2012-05-06']);

        $merge = $this->merge($user, $organization, $kept, $absorbed, 'absorbed');

        $identity = DB::table('student_identities')->where('student_id', $kept->id)->first();
        $this->assertSame('Maria João Silva', Crypt::decryptString($identity->display_name));
        $this->assertSame(BlindIndex::of('Maria João Silva'), $identity->display_name_index, 'O índice cego acompanha o nome.');
        $this->assertSame('1234', Crypt::decryptString($identity->school_number));
        $this->assertSame(1, DB::table('student_identities')->where('organization_id', $organization->id)->count());
        $this->assertSame('Maria S.', $merge->discarded_identity['display_name']);
        $this->assertArrayNotHasKey('school_number', $merge->discarded_identity);
        $this->assertStringNotContainsString('Maria', (string) DB::table('student_merges')->value('discarded_identity'), 'Os valores descartados ficam cifrados.');
    }

    #[Test]
    public function in_a_conflict_the_kept_record_wins_and_the_impact_says_so(): void
    {
        [$user, $organization] = $this->world();
        $kept = $this->unenrolled($organization, 'Maria Silva', ['school_number' => '111', 'birth_date' => '2012-05-06']);
        $absorbed = $this->unenrolled($organization, 'Maria Silva', ['school_number' => '222', 'birth_date' => '2012-07-08']);

        $plan = $this->plan($organization, $kept, $absorbed);
        $this->assertSame('conflict', $plan->identity['process_number']);
        $this->assertSame('conflict', $plan->identity['birth_date']);
        $this->assertNotEmpty($plan->attention);

        $merge = $this->merge($user, $organization, $kept, $absorbed);

        $identity = DB::table('student_identities')->where('student_id', $kept->id)->first();
        $this->assertSame('111', Crypt::decryptString($identity->school_number));
        $this->assertSame('2012-05-06', substr((string) $identity->birth_date, 0, 10));
        $this->assertSame('222', $merge->discarded_identity['school_number']);
        $this->assertSame('2012-07-08', $merge->discarded_identity['birth_date']);
    }

    #[Test]
    public function the_user_can_choose_the_absorbed_value_for_each_divergent_field(): void
    {
        Storage::fake('local');
        [$user, $organization] = $this->world();
        Storage::disk('local')->put('student-photos/a.jpg', 'a');
        Storage::disk('local')->put('student-photos/b.jpg', 'b');
        $kept = $this->unenrolled($organization, 'Maria Silva', ['school_number' => '111', 'birth_date' => '2012-05-06', 'photo_path' => 'student-photos/a.jpg']);
        $absorbed = $this->unenrolled($organization, 'Maria Silva', ['school_number' => '222', 'birth_date' => '2012-07-08', 'photo_path' => 'student-photos/b.jpg']);

        $merge = $this->merge($user, $organization, $kept, $absorbed, 'kept', null, ['process_number' => 'absorbed', 'birth_date' => 'absorbed', 'photo' => 'absorbed']);

        $identity = DB::table('student_identities')->where('student_id', $kept->id)->first();
        $this->assertSame('222', Crypt::decryptString($identity->school_number));
        $this->assertSame('2012-07-08', substr((string) $identity->birth_date, 0, 10));
        $this->assertSame('student-photos/b.jpg', $identity->photo_path);
        $this->assertSame('111', $merge->discarded_identity['school_number']);
        $this->assertSame('2012-05-06', $merge->discarded_identity['birth_date']);
        $this->assertSame('student-photos/a.jpg', $merge->discarded_identity['photo_path']);
        $this->assertFalse(Storage::disk('local')->exists('student-photos/a.jpg'), 'A fotografia não escolhida apaga-se depois do commit.');
        $this->assertTrue(Storage::disk('local')->exists('student-photos/b.jpg'));
    }

    #[Test]
    public function a_divergence_without_a_choice_is_refused_and_nothing_changes(): void
    {
        Storage::fake('local');
        [$user, $organization] = $this->world();
        Storage::disk('local')->put('student-photos/a.jpg', 'a');
        Storage::disk('local')->put('student-photos/b.jpg', 'b');
        $kept = $this->unenrolled($organization, 'Maria Silva', ['school_number' => '111', 'birth_date' => '2012-05-06', 'photo_path' => 'student-photos/a.jpg']);
        $absorbed = $this->unenrolled($organization, 'Maria Silva', ['school_number' => '222', 'birth_date' => '2012-07-08', 'photo_path' => 'student-photos/b.jpg']);
        $signature = $this->plan($organization, $kept, $absorbed)->signature;

        try {
            $this->inTenant($organization, fn () => app(MergeStudents::class)->execute($user, $kept->fresh(), $absorbed->fresh(), 'kept', $signature, ['process_number' => 'kept']));
            $this->fail('Sem escolha para a data de nascimento e a fotografia, a união devia ser recusada.');
        } catch (StudentMergeRefused $refusal) {
            $this->assertStringContainsString('data de nascimento', $refusal->getMessage());
            $this->assertStringContainsString('fotografia', $refusal->getMessage());
        }

        $this->assertSame(2, DB::table('student_identities')->where('organization_id', $organization->id)->count());
        $this->assertSame(0, DB::table('student_merges')->count());
        $this->assertTrue(Storage::disk('local')->exists('student-photos/a.jpg'));
        $this->assertTrue(Storage::disk('local')->exists('student-photos/b.jpg'));
    }

    #[Test]
    public function equal_or_one_sided_values_need_no_choice(): void
    {
        [$user, $organization] = $this->world();
        $kept = $this->unenrolled($organization, 'Maria Silva', ['school_number' => '111']);
        $absorbed = $this->unenrolled($organization, 'Maria Silva', ['school_number' => '111', 'birth_date' => '2012-07-08']);
        $signature = $this->plan($organization, $kept, $absorbed)->signature;

        $this->inTenant($organization, fn () => app(MergeStudents::class)->execute($user, $kept->fresh(), $absorbed->fresh(), 'kept', $signature));

        $identity = DB::table('student_identities')->where('student_id', $kept->id)->first();
        $this->assertSame('2012-07-08', substr((string) $identity->birth_date, 0, 10));
    }

    #[Test]
    public function an_absorbed_identity_moves_whole_when_the_kept_record_has_none(): void
    {
        [$user, $organization] = $this->world();
        $kept = $this->unenrolled($organization);
        $absorbed = $this->unenrolled($organization, 'Maria Silva', ['school_number' => '77']);

        $merge = $this->merge($user, $organization, $kept, $absorbed);

        $identity = DB::table('student_identities')->where('student_id', $kept->id)->first();
        $this->assertSame('Maria Silva', Crypt::decryptString($identity->display_name));
        $this->assertNull($merge->discarded_identity);
    }

    #[Test]
    public function the_photo_of_the_absorbed_record_is_deleted_only_after_commit_and_only_if_both_have_one(): void
    {
        Storage::fake('local');
        [$user, $organization] = $this->world();
        Storage::disk('local')->put('student-photos/a.jpg', 'a');
        Storage::disk('local')->put('student-photos/b.jpg', 'b');
        Storage::disk('local')->put('student-photos/c.jpg', 'c');
        $kept = $this->unenrolled($organization, 'Maria Silva', ['photo_path' => 'student-photos/a.jpg']);
        $absorbed = $this->unenrolled($organization, 'Maria Silva', ['photo_path' => 'student-photos/b.jpg']);
        $this->merge($user, $organization, $kept, $absorbed);

        $this->assertTrue(Storage::disk('local')->exists('student-photos/a.jpg'));
        $this->assertFalse(Storage::disk('local')->exists('student-photos/b.jpg'));

        $withoutPhoto = $this->unenrolled($organization, 'Rui Costa');
        $withPhoto = $this->unenrolled($organization, 'Rui Costa', ['photo_path' => 'student-photos/c.jpg']);
        $this->merge($user, $organization, $withoutPhoto, $withPhoto);

        $this->assertTrue(Storage::disk('local')->exists('student-photos/c.jpg'), 'A fotografia que passa para o registo que fica não se apaga.');
        $this->assertSame('student-photos/c.jpg', DB::table('student_identities')->where('student_id', $withoutPhoto->id)->value('photo_path'));
    }

    #[Test]
    public function a_refused_merge_leaves_the_photo_file_alone(): void
    {
        Storage::fake('local');
        [$user, $organization] = $this->world();
        Storage::disk('local')->put('student-photos/b.jpg', 'b');
        $kept = $this->unenrolled($organization, 'Maria Silva', ['photo_path' => 'student-photos/a.jpg']);
        $absorbed = $this->unenrolled($organization, 'Maria Silva', ['photo_path' => 'student-photos/b.jpg']);
        $plan = $this->plan($organization, $kept, $absorbed);
        $this->accompany($organization, $absorbed, $user, $user);

        try {
            $this->merge($user, $organization, $kept, $absorbed, 'kept', $plan->signature);
            $this->fail('A assinatura antiga devia ser recusada.');
        } catch (StudentMergeRefused) {
            // esperado
        }

        $this->assertTrue(Storage::disk('local')->exists('student-photos/b.jpg'));
    }

    // ------------------------------------------------------------ a mesma turma

    #[Test]
    public function two_enrollments_in_the_same_class_on_different_dates_coexist_when_at_most_one_is_active(): void
    {
        [$user, $organization, $class] = $this->world();
        $kept = $this->enrolled($organization, $class, 'Maria Silva', 'left');
        $absorbed = $this->enrolled($organization, $class, 'Maria Silva');
        DB::table('enrollments')->where('student_id', $kept->id)->update(['enrolled_on' => '2026-09-14', 'left_on' => '2026-10-01']);
        DB::table('enrollments')->where('student_id', $absorbed->id)->update(['enrolled_on' => '2026-11-02']);
        $ids = DB::table('enrollments')->whereIn('student_id', [$kept->id, $absorbed->id])->pluck('id')->all();
        $this->scoreOf($organization, $class, $this->enrollmentOf($kept, $class));
        $this->scoreOf($organization, $class, $this->enrollmentOf($absorbed, $class));

        $plan = $this->plan($organization, $kept, $absorbed);
        $this->assertSame([], $plan->blockers);
        $this->assertStringContainsString('ficam as duas', implode(' ', $plan->notes));

        $this->merge($user, $organization, $kept, $absorbed);

        $this->assertEqualsCanonicalizing($ids, DB::table('enrollments')->where('student_id', $kept->id)->pluck('id')->all());
        $this->assertSame(2, DB::table('student_item_scores')->count());
    }

    #[Test]
    public function two_active_enrollments_in_the_same_class_remove_the_empty_one_and_say_so(): void
    {
        [$user, $organization, $class] = $this->world();
        $kept = $this->enrolled($organization, $class, 'Maria Silva');
        $absorbed = $this->enrolled($organization, $class, 'Maria Silva');
        $withHistory = $this->enrollmentOf($absorbed, $class);
        $empty = $this->enrollmentOf($kept, $class);
        $this->scoreOf($organization, $class, $withHistory, 15);

        $plan = $this->plan($organization, $kept, $absorbed);
        $this->assertSame([], $plan->blockers);
        $this->assertSame([$empty->id], $plan->removedEnrollmentIds);
        $this->assertStringContainsString('não tem história nenhuma', implode(' ', $plan->notes));

        $merge = $this->merge($user, $organization, $kept, $absorbed);

        $this->assertNull($this->rowOf('enrollments', $empty->id));
        $this->assertSame($kept->id, (int) $this->rowOf('enrollments', $withHistory->id)['student_id']);
        $this->assertSame([$empty->id], $merge->manifest['removed']['enrollments']);
        $this->assertSame(1, DB::table('student_item_scores')->count());
    }

    #[Test]
    public function two_empty_active_enrollments_in_the_same_class_keep_the_one_of_the_kept_record(): void
    {
        [$user, $organization, $class] = $this->world();
        $kept = $this->enrolled($organization, $class, 'Maria Silva');
        $absorbed = $this->enrolled($organization, $class, 'Maria Silva');
        $keptEnrollment = $this->enrollmentOf($kept, $class);
        $absorbedEnrollment = $this->enrollmentOf($absorbed, $class);
        $parents = ['organizations' => $organization->id, 'classes' => $class->id, 'users' => $user->id];
        $group = $this->insertRow('class_groups', [], $parents);
        $this->insertRow('class_group_memberships', ['enrollment_id' => $absorbedEnrollment->id, 'class_group_id' => $group], $parents);

        $plan = $this->plan($organization, $kept, $absorbed);
        $this->assertStringContainsString('pertenças a grupos da turma', implode(' ', $plan->notes), 'O impacto diz o que sai com a inscrição vazia.');

        $this->merge($user, $organization, $kept, $absorbed);

        $this->assertNotNull($this->rowOf('enrollments', $keptEnrollment->id));
        $this->assertNull($this->rowOf('enrollments', $absorbedEnrollment->id));
        $this->assertSame(0, DB::table('class_group_memberships')->count());
    }

    #[Test]
    public function an_active_enrollment_never_leaves_for_one_that_already_ended(): void
    {
        [, $organization, $class] = $this->world();
        $kept = $this->enrolled($organization, $class, 'Maria Silva', 'left');
        $absorbed = $this->enrolled($organization, $class, 'Maria Silva');
        DB::table('enrollments')->whereIn('student_id', [$kept->id, $absorbed->id])->update(['enrolled_on' => '2026-09-14']);
        $ended = $this->enrollmentOf($kept, $class);

        // A que terminou está vazia: sai ela, e o aluno continua ativo na turma.
        $this->assertSame([$ended->id], $this->plan($organization, $kept, $absorbed)->removedEnrollmentIds);

        // A que terminou tem avaliações: a ativa, mesmo vazia, não sai — recusa-se.
        $this->scoreOf($organization, $class, $ended);
        $plan = $this->plan($organization, $kept, $absorbed);
        $this->assertSame([], $plan->removedEnrollmentIds);
        $this->assertNotSame([], $plan->blockers);
    }

    #[Test]
    public function two_enrollments_with_history_in_the_same_class_are_refused_and_nothing_changes(): void
    {
        [$user, $organization, $class] = $this->world();
        $kept = $this->enrolled($organization, $class, 'Maria Silva');
        $absorbed = $this->enrolled($organization, $class, 'Maria Silva');
        $this->scoreOf($organization, $class, $this->enrollmentOf($kept, $class));
        $this->scoreOf($organization, $class, $this->enrollmentOf($absorbed, $class));
        $accompaniment = $this->accompany($organization, $absorbed, $user, $user);

        $plan = $this->plan($organization, $kept, $absorbed);
        $this->assertCount(1, $plan->blockers);
        $this->assertStringContainsString('7.º A', $plan->blockers[0]);
        $this->assertStringContainsString('avaliações registadas', $plan->blockers[0]);

        try {
            $this->merge($user, $organization, $kept, $absorbed, 'kept', $plan->signature);
            $this->fail('Devia recusar.');
        } catch (StudentMergeRefused $refusal) {
            $this->assertStringContainsString('7.º A', $refusal->getMessage());
        }

        $this->assertTrue($this->studentExists($absorbed));
        $this->assertSame($absorbed->id, (int) $this->rowOf('accompaniments', $accompaniment->id)['student_id']);
        $this->assertSame(2, DB::table('student_item_scores')->count());
        $this->assertSame(0, StudentMerge::withoutGlobalScopes()->count());
    }

    #[Test]
    public function the_same_entry_date_in_the_same_class_is_a_collision_even_when_both_left(): void
    {
        [$user, $organization, $class] = $this->world();
        $kept = $this->enrolled($organization, $class, 'Maria Silva', 'left');
        $absorbed = $this->enrolled($organization, $class, 'Maria Silva', 'left');
        $this->scoreOf($organization, $class, $this->enrollmentOf($absorbed, $class));

        $plan = $this->plan($organization, $kept, $absorbed);
        $this->assertSame([$this->enrollmentOf($kept, $class)->id], $plan->removedEnrollmentIds);

        $this->merge($user, $organization, $kept, $absorbed);
        $this->assertSame(1, DB::table('enrollments')->where('student_id', $kept->id)->count());
    }

    // ------------------------------------------------------------ perfil, participantes, acompanhamentos

    #[Test]
    public function two_pedagogical_profiles_join_without_losing_any_text(): void
    {
        [$user, $organization] = $this->world();
        $kept = $this->unenrolled($organization, 'Maria Silva');
        $absorbed = $this->unenrolled($organization, 'Maria Silva');
        $parents = ['organizations' => $organization->id, 'users' => $user->id];
        $mine = $this->insertRow('student_pedagogical_profiles', ['student_id' => $kept->id, 'interests' => Crypt::encryptString('Música'), 'strengths' => null, 'lock_version' => 3], $parents);
        $theirs = $this->insertRow('student_pedagogical_profiles', ['student_id' => $absorbed->id, 'interests' => Crypt::encryptString('Desenho'), 'strengths' => Crypt::encryptString('Atenção'), 'strengths_updated_by' => $user->id, 'strengths_updated_at' => self::OLD], $parents);
        $activity = $this->insertRow('student_external_activities', ['student_pedagogical_profile_id' => $theirs, 'label' => Crypt::encryptString('Natação'), 'position' => 4], $parents);

        $plan = $this->plan($organization, $kept, $absorbed);
        $this->assertSame('merge', $plan->profile);

        $merge = $this->merge($user, $organization, $kept, $absorbed);

        $this->assertSame(1, DB::table('student_pedagogical_profiles')->count());
        $profile = $this->rowOf('student_pedagogical_profiles', $mine);
        $this->assertSame("Música\n\nDesenho", Crypt::decryptString($profile['interests']));
        $this->assertSame('Atenção', Crypt::decryptString($profile['strengths']));
        $this->assertSame($user->id, (int) $profile['strengths_updated_by']);
        $this->assertSame(4, (int) $profile['lock_version'], 'Quem tinha o formulário aberto vê a gravação recusada.');
        $this->assertSame($mine, (int) $this->rowOf('student_external_activities', $activity)['student_pedagogical_profile_id']);
        $this->assertSame([$theirs], $merge->manifest['removed']['student_pedagogical_profiles']);
        $this->assertSame([$activity], $merge->manifest['moved']['student_external_activities']);
    }

    #[Test]
    public function a_profile_only_the_absorbed_record_has_moves_whole(): void
    {
        [$user, $organization] = $this->world();
        $kept = $this->unenrolled($organization, 'Maria Silva');
        $absorbed = $this->unenrolled($organization, 'Maria Silva');
        $profile = $this->insertRow('student_pedagogical_profiles', ['student_id' => $absorbed->id], ['organizations' => $organization->id, 'users' => $user->id]);

        $this->merge($user, $organization, $kept, $absorbed);

        $this->assertSame($kept->id, (int) $this->rowOf('student_pedagogical_profiles', $profile)['student_id']);
    }

    /** @return array{User, Organization, Student, Student, int} */
    private function sessionWithBoth(string $keptPresence, string $absorbedPresence, ?string $keptText, ?string $absorbedText): array
    {
        [$user, $organization] = $this->world();
        $kept = $this->unenrolled($organization, 'Maria Silva');
        $absorbed = $this->unenrolled($organization, 'Maria Silva');
        $parents = ['organizations' => $organization->id, 'users' => $user->id];
        $session = $this->insertRow('timetable_activity_sessions', ['activity_kind' => 'student_support', 'ends_at' => '11:00:00'], $parents);
        $encrypt = fn (?string $text): ?string => $text === null ? null : Crypt::encryptString($text);

        $this->insertRow('timetable_activity_session_participants', ['timetable_activity_session_id' => $session, 'student_id' => $kept->id, 'presence' => $keptPresence, 'observation' => $encrypt($keptText)], $parents);
        $this->insertRow('timetable_activity_session_participants', ['timetable_activity_session_id' => $session, 'student_id' => $absorbed->id, 'presence' => $absorbedPresence, 'observation' => $encrypt($absorbedText), 'share_with_class_teachers' => 1], $parents);

        return [$user, $organization, $kept, $absorbed, $session];
    }

    #[Test]
    public function duplicate_session_participants_keep_one_row_with_the_most_information(): void
    {
        [$user, $organization, $kept, $absorbed, $session] = $this->sessionWithBoth('present', 'present', null, 'Trabalhou bem.');

        $plan = $this->plan($organization, $kept, $absorbed);
        $this->assertSame([], $plan->blockers);
        $this->assertStringContainsString('fica uma linha por sessão', implode(' ', $plan->notes));

        $merge = $this->merge($user, $organization, $kept, $absorbed);

        $rows = DB::table('timetable_activity_session_participants')->where('timetable_activity_session_id', $session)->get();
        $this->assertCount(1, $rows);
        $this->assertSame($kept->id, (int) $rows[0]->student_id);
        $this->assertSame('Trabalhou bem.', Crypt::decryptString($rows[0]->observation));
        $this->assertSame(1, (int) $rows[0]->share_with_class_teachers);
        $this->assertCount(1, $merge->manifest['removed']['timetable_activity_session_participants']);
    }

    #[Test]
    public function observations_written_on_both_participant_lines_are_joined(): void
    {
        [$user, $organization, $kept, $absorbed, $session] = $this->sessionWithBoth('partial', 'partial', 'Primeira.', 'Segunda.');

        $this->merge($user, $organization, $kept, $absorbed);

        $text = Crypt::decryptString((string) DB::table('timetable_activity_session_participants')->where('timetable_activity_session_id', $session)->value('observation'));
        $this->assertSame("Primeira.\n\nSegunda.", $text);
    }

    #[Test]
    public function different_presences_in_the_same_session_refuse_that_merge(): void
    {
        [$user, $organization, $kept, $absorbed] = $this->sessionWithBoth('present', 'absent', null, null);

        $plan = $this->plan($organization, $kept, $absorbed);
        $this->assertCount(1, $plan->blockers);
        $this->assertStringContainsString('presença diferente', $plan->blockers[0]);

        try {
            $this->merge($user, $organization, $kept, $absorbed, 'kept', $plan->signature);
            $this->fail('Devia recusar.');
        } catch (StudentMergeRefused) {
            $this->assertTrue($this->studentExists($absorbed));
            $this->assertSame(2, DB::table('timetable_activity_session_participants')->count());
        }
    }

    #[Test]
    public function two_accompaniments_of_the_same_professional_at_the_same_time_both_stay(): void
    {
        [$user, $organization] = $this->world();
        $kept = $this->unenrolled($organization, 'Maria Silva');
        $absorbed = $this->unenrolled($organization, 'Maria Silva');
        $first = $this->accompany($organization, $kept, $user, $user);
        $second = $this->accompany($organization, $absorbed, $user, $user);

        $plan = $this->plan($organization, $kept, $absorbed);
        $this->assertStringContainsString('ficam os dois, cada um com a sua história', implode(' ', $plan->notes));

        $this->merge($user, $organization, $kept, $absorbed);

        $this->assertSame($kept->id, (int) $this->rowOf('accompaniments', $first->id)['student_id']);
        $this->assertSame($kept->id, (int) $this->rowOf('accompaniments', $second->id)['student_id']);
    }

    // ------------------------------------------------------------ distinções e encadeamento

    #[Test]
    public function the_pairs_of_the_absorbed_record_pass_to_the_kept_one_and_the_pair_between_them_goes(): void
    {
        [$user, $organization] = $this->world();
        $kept = $this->unenrolled($organization, 'Maria Silva');
        $absorbed = $this->unenrolled($organization, 'Maria Silva');
        $other = $this->unenrolled($organization, 'Rui Costa');
        $third = $this->unenrolled($organization, 'Ana Dias');
        $pair = fn (Student $x, Student $y): int => DB::table('student_distinctions')->insertGetId([
            'organization_id' => $organization->id, 'student_low_id' => min($x->id, $y->id), 'student_high_id' => max($x->id, $y->id), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $between = $pair($kept, $absorbed);
        $withOther = $pair($absorbed, $other);
        $duplicate = $pair($absorbed, $third);
        $pair($kept, $third);

        $merge = $this->merge($user, $organization, $kept, $absorbed);

        $this->assertNull($this->rowOf('student_distinctions', $between));
        $moved = $this->rowOf('student_distinctions', $withOther);
        $this->assertSame([min($kept->id, $other->id), max($kept->id, $other->id)], [(int) $moved['student_low_id'], (int) $moved['student_high_id']]);
        $this->assertNull($this->rowOf('student_distinctions', $duplicate), 'Um par que já existia não se duplica.');
        $this->assertSame([$withOther], $merge->manifest['moved']['student_distinctions']);
        $this->assertEqualsCanonicalizing([$between, $duplicate], $merge->manifest['removed']['student_distinctions']);
    }

    #[Test]
    public function a_chain_of_merges_keeps_every_absorbed_ulid_pointing_at_the_survivor(): void
    {
        [$user, $organization] = $this->world();
        $c = $this->unenrolled($organization, 'Maria Silva');
        $b = $this->unenrolled($organization, 'Maria Silva');
        $a = $this->unenrolled($organization, 'Maria Silva');

        $first = $this->merge($user, $organization, $b, $a);
        $second = $this->merge($user, $organization, $c, $b);

        $this->assertSame($c->id, (int) DB::table('student_merges')->where('id', $first->id)->value('kept_student_id'));
        $this->assertSame($c->id, (int) DB::table('student_merges')->where('id', $second->id)->value('kept_student_id'));
        $this->assertSame([$first->id], $second->manifest['moved']['student_merges']);
    }

    // ------------------------------------------------------------ segurança

    #[Test]
    public function a_stale_signature_is_refused(): void
    {
        [$user, $organization] = $this->world();
        $kept = $this->unenrolled($organization, 'Maria Silva');
        $absorbed = $this->unenrolled($organization, 'Maria Silva');
        $signature = $this->plan($organization, $kept, $absorbed)->signature;
        $this->accompany($organization, $absorbed, $user, $user);

        try {
            $this->merge($user, $organization, $kept, $absorbed, 'kept', $signature);
            $this->fail('Devia recusar.');
        } catch (StudentMergeRefused $refusal) {
            $this->assertTrue($refusal->stale);
        }

        $this->assertTrue($this->studentExists($absorbed));
    }

    #[Test]
    public function the_two_records_must_be_different_and_of_the_same_organization(): void
    {
        [$user, $organization] = $this->world();
        $kept = $this->unenrolled($organization, 'Maria Silva');
        [, $other] = $this->personalAccount('Outra Professora');
        $stranger = $this->unenrolled($other, 'Maria Silva');

        try {
            $this->merge($user, $organization, $kept, $kept, 'kept', str_repeat('a', 64));
            $this->fail('O mesmo registo duas vezes devia ser recusado.');
        } catch (StudentMergeRefused) {
            $this->assertTrue($this->studentExists($kept));
        }

        try {
            $this->merge($user, $organization, $kept, $stranger, 'kept', str_repeat('a', 64));
            $this->fail('Outra organização devia ser recusada.');
        } catch (StudentMergeRefused) {
            $this->assertTrue($this->studentExists($stranger));
        }
    }

    #[Test]
    public function a_key_the_merge_does_not_know_stops_the_delete_and_everything_rolls_back(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('O DDL implícito do MySQL fecha a transação do teste.');
        }

        [$user, $organization, $class] = $this->world();
        $kept = $this->unenrolled($organization, 'Maria Silva');
        $absorbed = $this->enrolled($organization, $class, 'Maria Silva');
        $accompaniment = $this->accompany($organization, $absorbed, $user, $user);
        Schema::create('zz_unknown_reference', function ($table): void {
            $table->id();
            $table->foreignId('student_id')->constrained('students')->restrictOnDelete();
        });
        DB::table('zz_unknown_reference')->insert(['student_id' => $absorbed->id]);

        try {
            $this->merge($user, $organization, $kept, $absorbed);
            $this->fail('Devia recusar.');
        } catch (StudentMergeRefused $refusal) {
            $this->assertStringContainsString('Nada foi alterado', $refusal->getMessage());
        } finally {
            Schema::dropIfExists('zz_unknown_reference');
        }

        $this->assertTrue($this->studentExists($absorbed));
        $this->assertSame($absorbed->id, (int) $this->rowOf('accompaniments', $accompaniment->id)['student_id']);
        $this->assertSame($absorbed->id, (int) DB::table('enrollments')->where('class_id', $class->id)->value('student_id'));
        $this->assertSame(0, StudentMerge::withoutGlobalScopes()->count());
        $this->assertSame(0, AuditEvent::withoutGlobalScopes()->where('event', 'student.merged')->count());
    }

    #[Test]
    public function merging_works_at_the_active_students_limit_and_frees_one_place(): void
    {
        [$user, $organization, $class] = $this->world();
        $secondClass = $this->makeClass($organization, '7.º B', [$user->id => 'owner']);
        $kept = $this->enrolled($organization, $class, 'Maria Silva');
        $absorbed = $this->enrolled($organization, $secondClass, 'Maria Silva');
        $this->inTenant($organization, function () use ($organization, $class): void {
            Enrollment::factory()->recycle($organization)->count(298)->create(['class_id' => $class->id, 'status' => 'active']);
        });
        $limits = app(Limits::class);

        $this->assertSame(300, $limits->usageFor($organization->fresh(), LimitKey::ActiveStudents));

        $this->merge($user, $organization, $kept, $absorbed);

        $this->assertSame(299, $limits->usageFor($organization->fresh(), LimitKey::ActiveStudents));
    }
}
