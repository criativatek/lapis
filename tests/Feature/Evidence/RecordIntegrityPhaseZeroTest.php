<?php

namespace Tests\Feature\Evidence;

use App\Models\EvidenceRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Evidence\Concerns\BuildsFollowupFixtures;
use Tests\TestCase;

/**
 * FASE 0 DOS REGISTOS — INTEGRIDADE.
 *
 * - Q11: o aviso temporário não identifica o aluno (nome, número, categoria ou contagem).
 * - Submissões repetidas: o duplo toque e o reenvio depois de uma falha de ligação não criam um
 *   segundo registo.
 * - Q13: um acontecimento registado não pode ter data futura; o retroativo continua livre.
 * - Desfazer: o professor desfaz logo a seguir o que acabou de criar, e só isso.
 *
 * O relógio da fixture está em 12/10/2026, 10:00 (Lisboa).
 */
class RecordIntegrityPhaseZeroTest extends TestCase
{
    use BuildsFollowupFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFollowupFixtures();
    }

    private function recordCount(): int
    {
        return $this->inTenant($this->organization, fn (): int => EvidenceRecord::query()->count());
    }

    // ---------------------------------------------------------------- Q11

    #[Test]
    public function the_save_toast_names_nobody_and_offers_undo(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->postRecord(['enrollment_ids' => [$ana->id]])->assertRedirect();

        $toast = $this->toast();
        $this->assertSame('Registo guardado.', $toast['message']);
        $this->assertStringNotContainsString('Ana', $toast['message']);
        $this->assertSame('Desfazer', $toast['action']['label']);
        $this->assertSame('post', $toast['action']['method']);
        $this->assertSame('/classes/'.$this->schoolClass->ulid.'/records/desfazer', $toast['action']['href']);
        $this->assertCount(1, $toast['action']['data']['records']);
        $this->assertArrayNotHasKey('secondaryAction', $toast, 'Sem alerta, não há nada para consultar.');
    }

    #[Test]
    public function a_save_for_several_students_says_how_many_records_never_who(): void
    {
        $ana = $this->enroll('Ana Costa');
        $rui = $this->enroll('Rui Sousa');
        $eva = $this->enroll('Eva Lopes');

        $this->postRecord(['enrollment_ids' => [$ana->id, $rui->id, $eva->id]])->assertRedirect();

        $toast = $this->toast();
        $this->assertSame('3 registos guardados.', $toast['message']);
        $this->assertCount(3, $toast['action']['data']['records']);
    }

    // ------------------------------------------------------- repeated submissions

    #[Test]
    public function the_same_submission_twice_writes_once(): void
    {
        $ana = $this->enroll('Ana Costa');
        $payload = ['enrollment_ids' => [$ana->id], 'submission_key' => 'chave-de-teste-1'];

        $this->postRecord($payload)->assertRedirect();
        // Duplo toque, ou o browser a reenviar depois de perder a resposta.
        $this->postRecord($payload)->assertRedirect();

        $this->assertSame(1, $this->recordCount());
        $this->assertSame('Este registo já tinha sido guardado.', $this->toast()['message']);

        // Uma composição nova (outra chave) grava normalmente.
        $this->postRecord(['enrollment_ids' => [$ana->id], 'submission_key' => 'chave-de-teste-2'])->assertRedirect();
        $this->assertSame(2, $this->recordCount());
    }

    #[Test]
    public function a_submission_refused_by_validation_does_not_spend_its_key(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->postRecord(['enrollment_ids' => [$ana->id], 'submission_key' => 'chave-x', 'occurred_at' => '2026-10-13'])
            ->assertStatus(422);

        $this->postRecord(['enrollment_ids' => [$ana->id], 'submission_key' => 'chave-x'])->assertRedirect();

        $this->assertSame(1, $this->recordCount());
    }

    #[Test]
    public function a_failed_write_releases_the_key_so_the_retry_saves(): void
    {
        $ana = $this->enroll('Ana Costa');

        // A escrita rebenta a meio (a ligação à base de dados cai, por exemplo).
        $failing = true;
        EvidenceRecord::creating(function () use (&$failing): void {
            if ($failing) {
                throw new \RuntimeException('Falha simulada.');
            }
        });

        try {
            $this->withoutExceptionHandling()->postRecord(['enrollment_ids' => [$ana->id], 'submission_key' => 'chave-y']);
            $this->fail('A escrita devia ter falhado.');
        } catch (\RuntimeException) {
            // esperado
        }

        $failing = false;
        $this->withExceptionHandling();

        $this->assertNull(Cache::get('records.submission.'.$this->teacher->id.'.chave-y'));
        $this->postRecord(['enrollment_ids' => [$ana->id], 'submission_key' => 'chave-y'])->assertRedirect();
        $this->assertSame(1, $this->recordCount());
    }

    #[Test]
    public function a_request_without_a_key_saves_as_before(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->postRecord(['enrollment_ids' => [$ana->id]])->assertRedirect();
        $this->postRecord(['enrollment_ids' => [$ana->id]])->assertRedirect();

        $this->assertSame(2, $this->recordCount());
    }

    // ---------------------------------------------------------------- Q13

    #[Test]
    public function a_future_date_is_refused_and_today_and_the_past_are_not(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->postRecord(['enrollment_ids' => [$ana->id], 'occurred_at' => '2026-10-13'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['occurred_at' => 'A data não pode ser posterior a hoje.']);

        $this->postRecord(['enrollment_ids' => [$ana->id], 'occurred_at' => '2026-10-12'])->assertRedirect();
        // Retroativo: um acontecimento de há três semanas.
        $this->postRecord(['enrollment_ids' => [$ana->id], 'occurred_at' => '2026-09-21'])->assertRedirect();

        $this->assertSame(2, $this->recordCount());
    }

    #[Test]
    public function an_edit_cannot_move_a_record_into_the_future(): void
    {
        $ana = $this->enroll('Ana Costa');
        $this->postRecord(['enrollment_ids' => [$ana->id]])->assertRedirect();
        $record = $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::query()->sole());

        $this->putRecord($record, ['enrollment_id' => $ana->id, 'occurred_at' => '2026-11-01'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['occurred_at']);
    }

    #[Test]
    public function the_homework_grid_refuses_a_future_day(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->saveHomework('2026-10-13', [$ana->id => 'done'])->assertStatus(422)->assertJsonValidationErrors(['occurred_at']);
        $this->saveHomework('2026-10-12', [$ana->id => 'done'])->assertRedirect();
    }

    // ---------------------------------------------------------------- undo

    #[Test]
    public function undo_removes_exactly_what_was_just_created(): void
    {
        $ana = $this->enroll('Ana Costa');
        $rui = $this->enroll('Rui Sousa');

        $this->postRecord(['enrollment_ids' => [$rui->id], 'occurred_at' => '2026-10-05'])->assertRedirect();
        $this->postRecord(['enrollment_ids' => [$ana->id, $rui->id]])->assertRedirect();
        $ulids = $this->toast()['action']['data']['records'];

        $this->asTeacher()->post('/classes/'.$this->schoolClass->ulid.'/records/desfazer', ['records' => $ulids])
            ->assertRedirect();

        $this->assertSame('2 registos desfeitos.', $this->toast()['message']);
        $this->assertSame(1, $this->recordCount(), 'O registo anterior fica.');
        // Eliminação reversível, como na lista: nada desaparece da base de dados.
        $this->assertSame(2, $this->inTenant($this->organization, fn (): int => EvidenceRecord::onlyTrashed()->count()));
    }

    #[Test]
    public function undo_is_refused_after_the_window_and_for_a_colleagues_record(): void
    {
        $ana = $this->enroll('Ana Costa');

        $this->postRecord(['enrollment_ids' => [$ana->id]])->assertRedirect();
        $mine = $this->toast()['action']['data']['records'];

        // Um colega da mesma turma não desfaz o registo de outro.
        $colleague = $this->colleagueTeaching($this->schoolClass);
        $this->actingAs($colleague)->withSession(['organization_id' => $this->organization->id])
            ->post('/classes/'.$this->schoolClass->ulid.'/records/desfazer', ['records' => $mine])
            ->assertRedirect();
        $this->assertSame(1, $this->recordCount());

        // Passado o prazo, também não: elimina-se pela linha, com confirmação.
        $this->travel(16)->minutes();
        $this->asTeacher()->post('/classes/'.$this->schoolClass->ulid.'/records/desfazer', ['records' => $mine])->assertRedirect();

        $this->assertSame(1, $this->recordCount());
        $this->assertSame('Já não é possível desfazer. Pode eliminar o registo na lista.', $this->toast()['message']);
    }

    #[Test]
    public function undo_of_another_class_records_touches_nothing(): void
    {
        $ana = $this->enroll('Ana Costa');
        $this->postRecord(['enrollment_ids' => [$ana->id]])->assertRedirect();
        $ulids = $this->toast()['action']['data']['records'];

        $other = $this->secondClass();

        $this->asTeacher()->post('/classes/'.$other->ulid.'/records/desfazer', ['records' => $ulids]);

        $this->assertSame(1, $this->recordCount());
    }
}
