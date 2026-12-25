<?php

namespace Tests\Feature\Evidence;

use App\Http\Controllers\EvidenceController;
use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\EvidenceRecord;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Evidence\Concerns\BuildsFollowupFixtures;
use Tests\TestCase;

/**
 * RECONCILIAÇÃO POR ITEM: o reenvio da mesma composição reconhece o que já gravou, acrescenta só
 * o que falta e nunca duplica nem sobrescreve sem o professor o decidir.
 *
 * «A resposta perdeu-se» é, para o servidor, um primeiro pedido bem sucedido seguido de outro
 * com a mesma chave.
 */
class RecordSubmissionReconciliationTest extends TestCase
{
    use BuildsFollowupFixtures, RefreshDatabase;

    private Enrollment $ana;

    private Enrollment $rui;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFollowupFixtures();
        $this->ana = $this->enroll('Ana Costa');
        $this->rui = $this->enroll('Rui Sousa');
    }

    /**
     * @param  list<Enrollment>  $students
     * @param  array<string, mixed>  $overrides
     */
    private function send(array $students, array $overrides = []): TestResponse
    {
        return $this->postRecord(array_merge([
            'enrollment_ids' => array_map(fn (Enrollment $enrollment): int => $enrollment->id, $students),
            'submission_key' => 'chave-1',
        ], $overrides));
    }

    private function recordCount(): int
    {
        return $this->inTenant($this->organization, fn (): int => EvidenceRecord::query()->count());
    }

    /** @return list<string> */
    private function descriptionsOf(Enrollment $enrollment): array
    {
        return $this->inTenant($this->organization, fn (): array => EvidenceRecord::query()
            ->where('enrollment_id', $enrollment->id)->orderBy('id')->get()->pluck('description')->all());
    }

    private function auditCount(string $event): int
    {
        return $this->inTenant($this->organization, fn (): int => AuditEvent::query()->where('event', $event)->count());
    }

    #[Test]
    public function an_identical_retry_writes_nothing_and_offers_undo_of_what_was_recognised(): void
    {
        $this->send([$this->ana, $this->rui])->assertRedirect();
        $this->send([$this->rui, $this->ana])->assertRedirect();

        $this->assertSame(2, $this->recordCount());
        $this->assertSame('Estes registos já tinham sido guardados.', $this->toast()['message']);
        $this->assertCount(2, $this->toast()['action']['data']['records']);
        $this->assertSame(1, $this->auditCount('record.created'));
    }

    #[Test]
    public function adding_a_student_before_the_retry_writes_only_the_new_one(): void
    {
        $this->send([$this->ana])->assertRedirect();
        $this->send([$this->ana, $this->rui])->assertRedirect();

        $this->assertSame(2, $this->recordCount());
        $this->assertSame('Registo guardado. 1 já estava guardado de uma tentativa anterior.', $this->toast()['message']);
        $this->assertCount(1, $this->toast()['action']['data']['records'], 'Desfazer só o que este pedido criou.');
    }

    #[Test]
    public function twenty_five_saved_plus_one_added_gives_twenty_six_never_fifty_one(): void
    {
        $students = [$this->ana, $this->rui];
        foreach (range(3, 25) as $number) {
            $students[] = $this->enroll('Aluno '.$number);
        }

        $this->send($students)->assertRedirect();
        $this->send([...$students, $this->enroll('Aluno 26')])->assertRedirect();

        $this->assertSame(26, $this->recordCount());
    }

    #[Test]
    public function a_lost_response_never_raises_a_false_alert(): void
    {
        $this->send([$this->ana], ['submission_key' => 'antes', 'occurred_at' => '2026-10-01'])->assertRedirect();
        // A 2.ª ocorrência: grava, a resposta perde-se, junta-se o Rui.
        $this->send([$this->ana])->assertRedirect();
        $this->send([$this->ana, $this->rui])->assertRedirect();

        $this->assertSame(3, $this->recordCount());
        $this->assertSame(0, $this->alertCount());
        $this->assertStringNotContainsString('informação para consultar', $this->toast()['message']);
    }

    #[Test]
    public function removing_a_student_keeps_what_was_saved_and_says_so_without_names(): void
    {
        $this->send([$this->ana, $this->rui])->assertRedirect();
        $this->send([$this->ana])->assertRedirect();

        $this->assertSame(2, $this->recordCount());
        $toast = $this->toast();
        $this->assertSame('warning', $toast['type']);
        $this->assertTrue($toast['persistent']);
        $this->assertStringContainsString('1 registo de uma tentativa anterior não está na seleção atual e foi mantido.', $toast['message']);
        $this->assertStringNotContainsString('Rui', $toast['message']);
        $this->assertArrayNotHasKey('action', $toast, 'Um «Desfazer» aqui apagaria o registo errado.');
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function changedFields(): iterable
    {
        yield 'descrição' => [['description' => 'Chegou dez minutos depois.'], 'descrição'];
        yield 'data' => [['occurred_at' => '2026-10-09'], 'data'];
        yield 'tipo' => [['kind' => 'missing_material'], 'tipo'];
        yield 'várias' => [['kind' => 'missing_material', 'occurred_at' => '2026-10-09'], 'tipo, data'];
    }

    /** @param  array<string, mixed>  $change */
    #[Test]
    #[DataProvider('changedFields')]
    public function a_changed_field_asks_before_writing_anything(array $change, string $fields): void
    {
        $this->send([$this->ana])->assertRedirect();

        $this->send([$this->ana, $this->rui], $change)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['submission_conflict' => "com dados diferentes ({$fields})"]);

        $this->assertSame(1, $this->recordCount(), 'Nem o aluno novo se grava enquanto há uma pergunta por responder.');
        $this->assertSame(['Chegou depois do toque.'], $this->descriptionsOf($this->ana));
    }

    #[Test]
    public function choosing_to_correct_updates_the_saved_one_and_adds_the_missing_one(): void
    {
        $this->send([$this->ana])->assertRedirect();
        $this->answer([$this->ana, $this->rui], ['description' => 'Corrigido.'], 'update')->assertRedirect();

        $this->assertSame(2, $this->recordCount());
        $this->assertSame(['Corrigido.'], $this->descriptionsOf($this->ana));
        $this->assertSame(['Corrigido.'], $this->descriptionsOf($this->rui));
        $this->assertSame('1 registo corrigido. Registo guardado.', $this->toast()['message']);
        $this->assertSame(1, $this->auditCount('record.updated'));

        // E o reenvio dessa correção (resposta outra vez perdida) já não faz nada.
        $this->send([$this->ana, $this->rui], ['description' => 'Corrigido.', 'conflict_resolution' => 'update'])->assertRedirect();
        $this->assertSame(2, $this->recordCount());
        $this->assertSame(1, $this->auditCount('record.updated'));
    }

    #[Test]
    public function choosing_a_new_record_keeps_the_first_and_a_later_intentional_one_is_written(): void
    {
        $this->send([$this->ana])->assertRedirect();
        // «Guardar como novo registo»: a mesma chave, e o anterior fica.
        $this->answer([$this->ana], ['description' => 'Outra vez, à tarde.'], 'new')->assertRedirect();
        // Mais tarde, um registo intencionalmente igual ao primeiro: outra composição, outra chave.
        $this->send([$this->ana], ['submission_key' => 'chave-3'])->assertRedirect();

        $this->assertSame(['Chegou depois do toque.', 'Outra vez, à tarde.', 'Chegou depois do toque.'], $this->descriptionsOf($this->ana));
    }

    #[Test]
    public function a_record_deleted_meanwhile_is_not_silently_recreated_nor_reported_as_saved(): void
    {
        $this->send([$this->ana])->assertRedirect();
        $this->inTenant($this->organization, fn () => EvidenceRecord::query()->sole()->delete());

        $this->send([$this->ana, $this->rui])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['submission_conflict' => 'entretanto foi eliminado', 'submission_conflict_options' => 'missing|recreate']);

        $this->assertSame(0, $this->recordCount());
    }

    #[Test]
    public function the_identity_lives_in_the_database_not_in_the_cache(): void
    {
        $this->send([$this->ana])->assertRedirect();
        Cache::flush();
        $this->travel(2)->hours();
        $this->send([$this->ana])->assertRedirect();

        $this->assertSame(1, $this->recordCount());
    }

    #[Test]
    public function the_same_key_in_another_class_is_another_operation(): void
    {
        $other = $this->secondClass();
        $this->send([])->assertRedirect();
        $this->postRecord(['submission_key' => 'chave-1'], $other)->assertRedirect();

        $this->assertSame(2, $this->recordCount());
    }

    #[Test]
    public function the_same_key_from_a_colleague_never_reaches_my_record(): void
    {
        $this->send([$this->ana])->assertRedirect();
        $colleague = $this->colleagueTeaching($this->schoolClass);

        $this->actingAs($colleague)->withSession(['organization_id' => $this->organization->id])
            ->postJson('/classes/'.$this->schoolClass->ulid.'/records', [
                'kind' => 'lateness', 'description' => 'Do colega.', 'occurred_at' => '2026-10-12',
                'enrollment_ids' => [$this->ana->id], 'submission_key' => 'chave-1',
            ])->assertRedirect();

        $this->assertSame(['Chegou depois do toque.', 'Do colega.'], $this->descriptionsOf($this->ana));
    }

    #[Test]
    public function the_whole_class_has_its_own_item(): void
    {
        $this->send([])->assertRedirect();
        $this->send([])->assertRedirect();

        $this->assertSame(1, $this->recordCount());
    }

    #[Test]
    public function a_forged_repeated_student_is_refused(): void
    {
        $this->send([$this->ana, $this->ana])->assertStatus(422)->assertJsonValidationErrors(['enrollment_ids.0']);

        $this->assertSame(0, $this->recordCount());
    }
    // ---------------------------------------------------------- revisão independente da v1

    /**
     * Pede sem escolha (vem a pergunta) e responde com ela, como o ecrã faz.
     *
     * @param  list<Enrollment>  $students
     * @param  array<string, mixed>  $overrides
     */
    private function answer(array $students, array $overrides, string $choice, bool $recreate = false): TestResponse
    {
        return $this->send($students, [...$overrides, ...$this->choice($this->send($students, $overrides), $choice, $recreate)]);
    }

    /** @return array<string, mixed> */
    private function choice(TestResponse $question, string $choice, bool $recreate = false): array
    {
        $question->assertStatus(422);

        return ['conflict_resolution' => $choice, 'submission_expected' => $question->json('errors.submission_version.0'), 'recreate_removed' => $recreate];
    }

    private function deleteRecordOf(Enrollment $enrollment): void
    {
        $this->inTenant($this->organization, fn () => EvidenceRecord::query()->where('enrollment_id', $enrollment->id)->sole()->delete());
    }

    /** @return array<string, int> registos vivos por aluno */
    private function perStudent(Enrollment ...$students): array
    {
        return array_map(fn (Enrollment $enrollment): int => count($this->descriptionsOf($enrollment)), $students);
    }

    #[Test]
    public function p1_deleting_one_and_resending_never_duplicates_the_others(): void
    {
        $eva = $this->enroll('Eva Lopes');
        $this->send([$this->ana, $this->rui, $eva])->assertRedirect();
        $this->deleteRecordOf($eva);

        $this->answer([$this->ana, $this->rui, $eva], [], 'missing')->assertRedirect();

        $this->assertSame([1, 1, 0], $this->perStudent($this->ana, $this->rui, $eva));
        $this->assertSame('2 já estavam guardados de uma tentativa anterior. 1 registo eliminado não foi recriado.', $this->toast()['message']);
    }

    #[Test]
    public function p1_only_what_is_missing_is_written_when_one_was_deleted_and_one_added(): void
    {
        $eva = $this->enroll('Eva Lopes');
        $this->send([$this->ana, $this->rui])->assertRedirect();
        $this->deleteRecordOf($this->rui);

        $this->answer([$this->ana, $this->rui, $eva], [], 'missing')->assertRedirect();

        $this->assertSame([1, 0, 1], $this->perStudent($this->ana, $this->rui, $eva));
    }

    #[Test]
    public function p1_a_new_record_never_repeats_an_item_that_is_live_and_equal(): void
    {
        $eva = $this->enroll('Eva Lopes');
        $this->send([$this->ana, $this->rui])->assertRedirect();
        // O registo do Rui é corrigido na lista; o formulário antigo continua aberto.
        $this->travel(1)->minutes();
        $record = $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::query()->where('enrollment_id', $this->rui->id)->sole());
        $this->putRecord($record, ['enrollment_id' => $this->rui->id, 'description' => 'Editado na lista.'])->assertRedirect();

        $this->answer([$this->ana, $this->rui, $eva], [], 'new')->assertRedirect();

        $this->assertSame([1, 2, 1], $this->perStudent($this->ana, $this->rui, $eva));
        $this->assertSame(['Editado na lista.', 'Chegou depois do toque.'], $this->descriptionsOf($this->rui));
        // E o reenvio depois disso não escreve nada.
        $this->send([$this->ana, $this->rui, $eva])->assertRedirect();
        $this->assertSame([1, 2, 1], $this->perStudent($this->ana, $this->rui, $eva));
    }

    #[Test]
    public function p1_recreating_a_deleted_record_takes_its_own_explicit_choice(): void
    {
        $this->send([$this->ana])->assertRedirect();
        $this->deleteRecordOf($this->ana);

        $this->answer([$this->ana], [], 'missing', recreate: true)->assertRedirect();
        $this->send([$this->ana])->assertRedirect();

        $this->assertSame([1], $this->perStudent($this->ana));
    }

    #[Test]
    public function p2a_a_form_changed_after_the_question_is_asked_about_again(): void
    {
        $this->send([$this->ana])->assertRedirect();
        $choice = $this->choice($this->send([$this->ana], ['description' => 'Mostrado.']), 'update');

        $this->send([$this->ana], ['description' => 'Nunca mostrado.', ...$choice])
            ->assertStatus(422)->assertJsonValidationErrors(['submission_conflict' => 'Os dados mudaram entretanto']);

        $this->assertSame(['Chegou depois do toque.'], $this->descriptionsOf($this->ana));
    }

    #[Test]
    public function p2a_an_edit_made_meanwhile_is_never_overwritten(): void
    {
        $this->send([$this->ana])->assertRedirect();
        $choice = $this->choice($this->send([$this->ana], ['description' => 'Do formulário.']), 'update');
        $this->travel(1)->minutes();
        $record = $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::query()->sole());
        $this->putRecord($record, ['enrollment_id' => $this->ana->id, 'description' => 'Editado na lista.'])->assertRedirect();

        // Com a versão antiga, e mesmo com a nova, «Corrigir» não substitui a edição.
        $again = $this->send([$this->ana], ['description' => 'Do formulário.', ...$choice]);
        $again->assertStatus(422)->assertJsonValidationErrors(['submission_conflict_options' => 'new|missing']);
        $this->send([$this->ana], ['description' => 'Do formulário.', ...$this->choice($again, 'update')])->assertStatus(422);

        $this->assertSame(['Editado na lista.'], $this->descriptionsOf($this->ana));
    }

    #[Test]
    public function p2a_the_question_says_the_missing_ones_will_be_created(): void
    {
        $this->send([$this->ana])->assertRedirect();

        $this->send([$this->ana, $this->rui], ['description' => 'Outra.'])
            ->assertJsonValidationErrors(['submission_conflict_effects' => 'Guardar como novo registo: cria 2 registos']);
    }

    #[Test]
    public function p2b_nothing_is_committed_without_its_audit_event(): void
    {
        $failing = true;
        AuditEvent::creating(function () use (&$failing): void {
            if ($failing) {
                throw new \RuntimeException('Falha simulada.');
            }
        });

        $this->send([$this->ana]);

        $this->assertSame(0, $this->recordCount());
        $failing = false;
        $this->send([$this->ana])->assertRedirect();
        $this->assertSame(1, $this->recordCount());
        $this->assertSame(1, $this->auditCount('record.created'));
    }

    #[Test]
    public function p2c_a_student_swapped_in_another_tab_does_not_become_a_duplicate(): void
    {
        $this->send([$this->ana])->assertRedirect();
        $this->travel(1)->minutes();
        $record = $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::query()->sole());
        $this->putRecord($record, ['enrollment_id' => $this->rui->id])->assertRedirect();

        $this->send([$this->rui])->assertRedirect();

        $this->assertSame([0, 1], $this->perStudent($this->ana, $this->rui));
    }

    #[Test]
    public function a_saved_student_who_left_the_class_does_not_refuse_the_whole_request(): void
    {
        $this->send([$this->ana])->assertRedirect();
        $this->inTenant($this->organization, fn () => $this->ana->update(['status' => 'left', 'left_on' => '2026-10-12']));

        $this->send([$this->ana, $this->rui])->assertRedirect();

        $this->assertSame([1, 1], $this->perStudent($this->ana, $this->rui));
        $this->assertStringContainsString('1 já estava guardado', $this->toast()['message']);
    }

    #[Test]
    public function undo_is_not_offered_over_recognised_records_older_than_the_window(): void
    {
        $this->send([$this->ana])->assertRedirect();
        $this->travel(16)->minutes();
        $this->send([$this->ana])->assertRedirect();

        $this->assertArrayNotHasKey('action', $this->toast());
    }

    #[Test]
    public function a_zero_is_not_a_false_conflict_and_only_the_day_counts(): void
    {
        $activity = ['kind' => 'activity', 'activity_evaluation' => 'positive', 'activity_include_in_report' => false, 'occurred_at' => '2026-10-12T09:00'];
        $this->send([$this->ana], $activity)->assertRedirect();

        $this->send([$this->ana], [...$activity, 'activity_include_in_report' => '0', 'occurred_at' => '2026-10-12'])->assertRedirect();

        $this->assertSame(1, $this->recordCount());
    }

    #[Test]
    public function the_same_key_in_another_organization_is_independent(): void
    {
        $this->send([$this->ana])->assertRedirect();
        $stranger = User::factory()->create();
        $strangerClass = $this->inTenant($stranger->personalOrganization(), function () use ($stranger): SchoolClass {
            $class = SchoolClass::factory()->recycle($stranger->personalOrganization())->create();
            $class->teachers()->attach($stranger, ['role' => 'owner']);

            return $class;
        });

        $this->actingAs($stranger)->withSession(['organization_id' => $stranger->personalOrganization()->id])
            ->postJson('/classes/'.$strangerClass->ulid.'/records', [
                'kind' => 'lateness', 'description' => 'Outra organização.', 'occurred_at' => '2026-10-12',
                'enrollment_ids' => [], 'submission_key' => 'chave-1',
            ])->assertRedirect();

        $this->assertSame(1, $this->recordCount());
        $this->assertSame(1, $this->inTenant($stranger->personalOrganization(), fn (): int => EvidenceRecord::query()->count()));
    }

    #[Test]
    public function a_failure_in_the_middle_of_a_correction_changes_nothing(): void
    {
        $this->send([$this->ana, $this->rui])->assertRedirect();
        $eva = $this->enroll('Eva Lopes');
        $choice = $this->choice($this->send([$this->ana, $this->rui, $eva], ['description' => 'Corrigido.']), 'update');
        EvidenceRecord::creating(function (): void {
            throw new \RuntimeException('Falha simulada.');
        });

        $this->send([$this->ana, $this->rui, $eva], ['description' => 'Corrigido.', ...$choice])->assertStatus(500);

        $this->assertSame(['Chegou depois do toque.'], $this->descriptionsOf($this->ana));
        $this->assertSame(['Chegou depois do toque.'], $this->descriptionsOf($this->rui));
        $this->assertSame(0, $this->auditCount('record.updated'));
    }

    #[Test]
    public function every_column_the_save_can_write_is_compared_on_a_resend(): void
    {
        // Identidade do item e colunas que o store() não escreve. Uma coluna nova entra aqui
        // ou em submissionAttributes(): se ficar de fora das duas, este teste falha.
        $notCompared = ['class_id', 'enrollment_id', 'created_by', 'submission_key', 'submission_slot', 'academic_period_id', 'quick_rating_scale_level_id'];
        $controller = app(EvidenceController::class);
        $call = fn (string $method, mixed ...$arguments): mixed => (new \ReflectionMethod($controller, $method))->invoke($controller, ...$arguments);

        $compared = array_keys($call('submissionAttributes', ['occurred_at' => '2026-10-12', 'kind' => 'note']));

        $this->assertEqualsCanonicalizing(array_values(array_diff((new EvidenceRecord)->getFillable(), $notCompared)), $compared);
        $this->assertEqualsCanonicalizing($compared, array_keys($call('submissionFieldLabels')));
    }

    // ---------------------------------------------------------- revisão independente da v2

    private function moveRecord(Enrollment $from, Enrollment $to): void
    {
        $this->travel(1)->minutes();
        $record = $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::query()->where('enrollment_id', $from->id)->sole());
        $this->putRecord($record, ['enrollment_id' => $to->id])->assertRedirect();
    }

    private function editRecordOf(Enrollment $enrollment, string $description): void
    {
        $this->travel(1)->minutes();
        $record = $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::query()->where('enrollment_id', $enrollment->id)->sole());
        $this->putRecord($record, ['enrollment_id' => $enrollment->id, 'description' => $description])->assertRedirect();
    }

    #[Test]
    public function p21_a_new_record_never_recreates_a_deleted_one(): void
    {
        $eva = $this->enroll('Eva Lopes');
        $this->send([$this->ana, $this->rui, $eva])->assertRedirect();
        $this->deleteRecordOf($eva);

        $this->answer([$this->ana, $this->rui, $eva], ['description' => 'Outra.'], 'new')->assertRedirect();

        $this->assertSame([2, 2, 0], $this->perStudent($this->ana, $this->rui, $eva));
    }

    #[Test]
    public function p21_deleting_the_new_record_is_respected_even_with_the_older_one_alive(): void
    {
        $this->send([$this->ana])->assertRedirect();
        $this->answer([$this->ana], ['description' => 'Segunda.'], 'new')->assertRedirect();
        $this->inTenant($this->organization, fn () => EvidenceRecord::query()->orderByDesc('id')->firstOrFail()->delete());

        $question = $this->send([$this->ana], ['description' => 'Segunda.']);

        $question->assertStatus(422)->assertJsonValidationErrors(['submission_conflict_options' => 'missing|recreate']);
        $this->assertSame(['Chegou depois do toque.'], $this->descriptionsOf($this->ana));
    }

    #[Test]
    public function p22_the_question_counts_what_each_option_will_really_do(): void
    {
        $students = [$this->ana, $this->rui, $this->enroll('Eva Lopes'), $this->enroll('Ivo Reis'), $this->enroll('Lia Melo')];
        $this->send($students)->assertRedirect();

        $question = $this->send($students, ['description' => 'Outra.']);

        $question->assertStatus(422);
        $this->assertStringNotContainsString('Não há alunos por gravar', (string) $question->json('errors.submission_conflict.0'));
        $this->assertSame(
            "Corrigir o que ficou guardado: altera 5 registos; não cria registos.\nGuardar como novo registo: cria 5 registos; os registos anteriores mantêm-se.",
            $question->json('errors.submission_conflict_effects.0'),
        );

        $this->send($students, ['description' => 'Outra.', ...$this->choice($question, 'new')])->assertRedirect();
        $this->assertSame(10, $this->recordCount());
    }

    #[Test]
    public function p31_a_superseded_record_is_never_turned_into_something_else(): void
    {
        $this->send([$this->ana])->assertRedirect();
        $this->answer([$this->ana], ['description' => 'Segunda.'], 'new')->assertRedirect();
        $this->inTenant($this->organization, fn () => EvidenceRecord::query()->orderByDesc('id')->firstOrFail()->delete());

        $question = $this->send([$this->ana], ['description' => 'Terceira.']);
        $question->assertStatus(422);
        $this->assertStringNotContainsString('update', (string) $question->json('errors.submission_conflict_options.0'));
        $this->send([$this->ana], ['description' => 'Terceira.', ...$this->choice($question, 'update')])->assertStatus(422);

        $this->assertSame(['Chegou depois do toque.'], $this->descriptionsOf($this->ana));
    }

    #[Test]
    public function p32_a_record_moved_to_another_selected_student_is_not_recreated(): void
    {
        $this->send([$this->ana])->assertRedirect();
        $this->moveRecord($this->ana, $this->rui);

        $this->send([$this->ana, $this->rui])->assertRedirect();

        $this->assertSame([0, 1], $this->perStudent($this->ana, $this->rui));
        $toast = $this->toast();
        $this->assertStringContainsString('1 registo passou entretanto para outro aluno e não foi recriado.', $toast['message']);
        $this->assertTrue($toast['persistent']);
        $this->assertArrayNotHasKey('action', $toast);
    }

    #[Test]
    public function one_edited_record_does_not_take_the_correction_away_from_the_others(): void
    {
        $this->send([$this->ana, $this->rui])->assertRedirect();
        $this->editRecordOf($this->rui, 'Editado na lista.');

        $question = $this->send([$this->ana, $this->rui], ['description' => 'Corrigido.']);

        $question->assertStatus(422)->assertJsonValidationErrors([
            'submission_conflict' => 'Depois de responder, corrija-o na lista.',
            'submission_conflict_options' => 'update|new|missing',
            'submission_conflict_effects' => 'Corrigir os restantes: altera 1 registo; não cria registos.',
        ]);
        $this->send([$this->ana, $this->rui], ['description' => 'Corrigido.', ...$this->choice($question, 'update')])->assertRedirect();

        $this->assertSame(['Corrigido.'], $this->descriptionsOf($this->ana));
        $this->assertSame(['Editado na lista.'], $this->descriptionsOf($this->rui));
        $this->assertStringContainsString('1 registo ficou como estava, sem o que está no formulário.', $this->toast()['message']);
    }

    #[Test]
    public function keeping_as_it_is_warns_that_the_new_text_is_not_saved(): void
    {
        $this->send([$this->ana])->assertRedirect();
        $this->editRecordOf($this->ana, 'Editado na lista.');

        $this->send([$this->ana], ['description' => 'Texto novo.'])->assertStatus(422)->assertJsonValidationErrors([
            'submission_conflict_effects' => 'Manter como está: não cria registos; o que está no formulário não substitui o que já está guardado e o formulário é limpo.',
        ]);
    }

    // ---------------------------------------------------------- revisão independente da v3

    #[Test]
    public function p3a_the_instruction_about_deleted_ones_is_for_after_the_answer(): void
    {
        $this->send([$this->ana, $this->rui])->assertRedirect();
        $this->deleteRecordOf($this->rui);

        $message = (string) $this->send([$this->ana, $this->rui])->assertStatus(422)->json('errors.submission_conflict.0');

        $this->assertStringContainsString('Depois de responder, registe de novo apenas o aluno em causa.', $message);
        $this->assertStringNotContainsString('limpe o formulário', $message);
    }

    #[Test]
    public function p3c_a_new_fact_for_the_student_a_record_left_has_a_clear_way_in(): void
    {
        $this->send([$this->ana])->assertRedirect();
        $this->moveRecord($this->ana, $this->rui);

        $question = $this->send([$this->ana, $this->rui], ['description' => 'Outro facto.']);
        $this->assertStringContainsString('depois de responder registe-o de novo, escolhendo apenas esse aluno.', (string) $question->json('errors.submission_conflict.0'));

        $this->send([$this->ana, $this->rui], ['description' => 'Outro facto.', ...$this->choice($question, 'new')])->assertRedirect();
        // Responder não recria o registo que saiu da Ana.
        $this->assertSame([0, 2], $this->perStudent($this->ana, $this->rui));
        $this->assertStringContainsString('registe-o de novo, escolhendo apenas esse aluno.', $this->toast()['message']);

        // O caminho indicado: outra composição, só esse aluno.
        $this->send([$this->ana], ['description' => 'Outro facto.', 'submission_key' => 'chave-2'])->assertRedirect();

        $this->assertSame([1, 2], $this->perStudent($this->ana, $this->rui));
        $this->assertSame(['Outro facto.'], $this->descriptionsOf($this->ana));
    }

    // ------------------------------------------------------------- porte para a #415

    /** @return array<string, mixed> um pedido de atividade SEM o campo «Excluir dos relatórios» */
    private function activityWithoutInclusion(array $overrides = []): array
    {
        return [
            'kind' => 'activity', 'activity_evaluation' => 'positive', 'description' => 'Debate.',
            'occurred_at' => '2026-10-12', 'enrollment_ids' => [$this->ana->id], 'submission_key' => 'chave-1', ...$overrides,
        ];
    }

    private function postRaw(array $payload): TestResponse
    {
        return $this->asTeacher()->postJson('/classes/'.$this->schoolClass->ulid.'/records', $payload);
    }

    #[Test]
    public function resending_an_activity_without_the_inclusion_field_is_not_a_conflict(): void
    {
        $this->postRaw($this->activityWithoutInclusion())->assertRedirect();
        $this->postRaw($this->activityWithoutInclusion())->assertRedirect();

        $this->assertSame(1, $this->recordCount());
        $this->assertSame('Este registo já tinha sido guardado.', $this->toast()['message']);
        $this->assertTrue($this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::query()->sole())->activity_include_in_report, 'Sem o campo, a atividade fica incluída (Q9).');
    }

    #[Test]
    public function correcting_without_the_field_never_includes_again_what_was_excluded(): void
    {
        $this->postRaw($this->activityWithoutInclusion(['activity_include_in_report' => false]))->assertRedirect();
        $changed = $this->activityWithoutInclusion(['description' => 'Debate corrigido.']);

        $this->postRaw([...$changed, ...$this->choice($this->postRaw($changed), 'update')])->assertRedirect();

        $record = $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::query()->sole());
        $this->assertSame('Debate corrigido.', $record->description);
        $this->assertFalse($record->activity_include_in_report);
    }

    // ------------------------------------------------------------- porte para a #416

    /** @return array<string, mixed> */
    private function createdFlash(): array
    {
        return session('inertia.flash_data')['record_created'];
    }

    #[Test]
    public function the_record_created_flash_follows_what_was_really_created(): void
    {
        $this->send([$this->ana])->assertRedirect();
        $this->assertTrue($this->createdFlash()['individual']);

        // Reenvio que não cria nada.
        $this->send([$this->ana])->assertRedirect();
        $this->assertSame(['ulids' => [], 'individual' => false], $this->createdFlash());

        // Cria um só, mas a operação é de dois alunos: não é uma comunicação individual.
        $this->send([$this->ana, $this->rui])->assertRedirect();
        $this->assertFalse($this->createdFlash()['individual']);
        $this->assertCount(1, $this->createdFlash()['ulids']);
    }

    #[Test]
    public function undoing_from_the_list_is_respected_by_a_later_resend(): void
    {
        $this->send([$this->ana, $this->rui])->assertRedirect();
        $ulid = $this->inTenant($this->organization, fn (): string => EvidenceRecord::query()->where('enrollment_id', $this->rui->id)->sole()->ulid);
        // O «Desfazer» da linha usa o mesmo endereço do aviso, com um só registo.
        $this->asTeacher()->post('/classes/'.$this->schoolClass->ulid.'/records/desfazer', ['records' => [$ulid]])->assertRedirect();

        $question = $this->send([$this->ana, $this->rui]);

        $question->assertStatus(422)->assertJsonValidationErrors(['submission_conflict_options' => 'missing|recreate']);
        $this->send([$this->ana, $this->rui], $this->choice($question, 'missing'))->assertRedirect();
        $this->assertSame([1, 0], $this->perStudent($this->ana, $this->rui));
    }
}
