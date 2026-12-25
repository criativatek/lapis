<?php

namespace Tests\Feature\Evidence;

use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\EvidenceRecordConsequence;
use App\Models\HomeworkStatus;
use App\Models\Lesson;
use App\Models\LessonStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Evidence\Concerns\BuildsFollowupFixtures;
use Tests\TestCase;

/**
 * Revisão independente da #494 (esquema 57). Os ensaios do revisor, tornados testes de regressão:
 * com a Fase 1 DESLIGADA (o que vai para produção no passo A), o professor não vê nada de novo; e,
 * já para o passo B, as ligações advertência ↔ facto não se desfazem por caminhos laterais.
 */
class RecordPhaseOneReviewTest extends TestCase
{
    use BuildsFollowupFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->bootFollowupFixtures();
    }

    private function off(): void
    {
        config(['lapis.records_phase_one_enabled' => false]);
    }

    private function on(): void
    {
        config(['lapis.records_phase_one_enabled' => true]);
    }

    private function links(): int
    {
        return $this->inTenant($this->organization, fn (): int => EvidenceRecordConsequence::query()->count());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function incident(int $enrollmentId, array $attributes = []): EvidenceRecord
    {
        return $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::create(array_merge([
            'class_id' => $this->schoolClass->id, 'enrollment_id' => $enrollmentId, 'occurred_at' => '2026-10-12', 'kind' => 'incident',
            'disciplinary_severity' => 'g2', 'description' => 'Ocorrência.', 'created_by' => $this->teacher->id,
        ], $attributes)));
    }

    // ------------------------------------------------------------ A. Fase 1 desligada

    /** A1: o rótulo escolhido no formulário é o que fica gravado. */
    #[Test]
    public function off_the_g2_option_reads_as_the_label_the_record_is_saved_with(): void
    {
        $this->off();
        $ana = $this->enroll('Ana Costa');

        $option = null;
        $this->asTeacher()->get('/classes/'.$this->schoolClass->ulid.'/records')->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$option): void {
                $option = collect($page->toArray()['props']['severities'])->firstWhere('value', 'g2')['label'];
            });

        $this->postRecord(['kind' => 'incident', 'disciplinary_severity' => 'g2', 'description' => 'Ocorrência.', 'enrollment_ids' => [$ana->id]])->assertSessionHasNoErrors();
        $saved = $this->inTenant($this->organization, fn (): ?string => EvidenceRecord::query()->sole()->severityLabel());

        $this->assertSame('Advertência / Falta de material (G2)', $option);
        $this->assertSame($option, $saved);
    }

    /** A2: um G2 histórico não passa a dizer «Advertência sem registos associados». */
    #[Test]
    public function off_an_existing_g2_is_not_presented_as_a_linkable_warning(): void
    {
        $this->off();
        $ana = $this->enroll('Ana Costa');
        $this->incident($ana->id);
        $this->incident($ana->id, ['severity_scheme' => '2026-12', 'occurred_at' => '2026-10-11']);

        $this->asTeacher()->get('/classes/'.$this->schoolClass->ulid.'/records')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('records.0.consequence', null)
                ->where('records.1.consequence', null));
    }

    /** A2, ligada: só o G2 do esquema novo é associável; o histórico continua como era. */
    #[Test]
    public function on_only_a_g2_written_with_the_new_scheme_is_a_linkable_warning(): void
    {
        $this->on();
        $ana = $this->enroll('Ana Costa');
        $this->incident($ana->id);
        $this->incident($ana->id, ['severity_scheme' => '2026-12', 'occurred_at' => '2026-10-11']);

        $this->asTeacher()->get('/classes/'.$this->schoolClass->ulid.'/records')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('records.0.consequence', null)
                ->where('records.1.consequence.role', 'warning'));
    }

    /** A2: uma advertência que já tem factos mostra-os sempre, para se poderem retirar. */
    #[Test]
    public function off_a_warning_that_already_has_facts_still_shows_them(): void
    {
        $this->off();
        $ana = $this->enroll('Ana Costa');
        $fact = $this->record($ana, EvidenceKind::Lateness, '2026-10-10');
        $warning = $this->incident($ana->id, ['severity_scheme' => '2026-12']);
        $this->inTenant($this->organization, fn () => EvidenceRecordConsequence::create(['consequence_record_id' => $warning->id, 'fact_record_id' => $fact->id, 'created_by' => $this->teacher->id]));

        $this->asTeacher()->get('/classes/'.$this->schoolClass->ulid.'/records')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('records.0.consequence.role', 'warning')
                ->where('records.0.consequence.facts.0.ulid', $fact->ulid));
    }

    /** A5: a aula de origem não se grava com a chave desligada (nem prende o down()). */
    #[Test]
    public function off_the_lesson_of_origin_is_ignored_on_create_and_kept_as_it_was_on_edit(): void
    {
        $this->off();
        $ana = $this->enroll('Ana Costa');
        $lesson = $this->inTenant($this->organization, fn (): Lesson => Lesson::create([
            'class_id' => $this->schoolClass->id, 'starts_at' => '2026-10-12 09:00:00', 'ends_at' => '2026-10-12 09:50:00',
            'status' => LessonStatus::cases()[0], 'origin' => 'manual', 'created_by' => $this->teacher->id,
        ]));

        $this->postRecord(['kind' => 'lateness', 'description' => '', 'enrollment_ids' => [$ana->id], 'lesson_id' => $lesson->id])->assertSessionHasNoErrors();
        $record = $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::query()->sole());
        $this->assertNull($record->lesson_id);

        $this->putRecord($record, ['lesson_id' => $lesson->id, 'description' => 'Corrigido.'])->assertSessionHasNoErrors();
        $this->assertNull($this->inTenant($this->organization, fn () => $record->fresh()->lesson_id));
    }

    /** A6: os filtros da consulta e dos relatórios não oferecem os três tipos novos. */
    #[Test]
    public function off_the_consultation_and_report_filters_do_not_offer_the_new_kinds(): void
    {
        $this->off();
        $new = ['behaviour_observation', 'engagement', 'equipment_unavailable'];

        $this->asTeacher()->get('/records?'.http_build_query(['class' => $this->schoolClass->ulid]))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('options.kinds', fn ($kinds): bool => array_intersect($new, collect($kinds)->pluck('value')->all()) === [] && collect($kinds)->pluck('value')->contains('lateness')));

        $this->asTeacher()->get('/reports/novo')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('recordKinds', fn ($kinds): bool => array_intersect($new, collect($kinds)->pluck('value')->all()) === [] && collect($kinds)->pluck('value')->contains('lateness')));

        $this->on();
        $this->asTeacher()->get('/records?'.http_build_query(['class' => $this->schoolClass->ulid]))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('options.kinds', fn ($kinds): bool => collect($kinds)->pluck('value')->contains('engagement')));
    }

    // ------------------------------------------------------------ B. Ligações (passo B)

    /** B1: a grelha de TPC não tira um facto associado de debaixo da sua advertência. */
    #[Test]
    public function the_homework_grid_cannot_move_a_linked_fact_out_of_what_can_motivate_a_warning(): void
    {
        $this->on();
        $ana = $this->enroll('Ana Costa');
        $this->postRecord(['kind' => 'homework', 'homework_status' => 'not_done', 'description' => '', 'enrollment_ids' => [$ana->id], 'apply_warning' => true])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->links());

        $this->saveHomework('2026-10-12', [$ana->id => 'not_applicable'])->assertStatus(422)->assertJsonValidationErrors(['rows']);
        $this->saveHomework('2026-10-12', [$ana->id => 'done'])->assertStatus(422)->assertJsonValidationErrors(['rows']);

        $this->inTenant($this->organization, function (): void {
            $this->assertSame(HomeworkStatus::NotDone, EvidenceRecord::query()->where('kind', 'homework')->sole()->homework_status);
        });
        $this->assertSame(1, $this->links());

        // «Parcialmente realizado» continua a poder motivar: a mudança passa.
        $this->saveHomework('2026-10-12', [$ana->id => 'partially_done'])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->links());
    }

    /** B2: um reenvio corrigido («update») não muda o tipo de um facto associado. */
    #[Test]
    public function a_corrected_resubmission_cannot_change_a_linked_fact(): void
    {
        $this->on();
        $ana = $this->enroll('Ana Costa');
        $key = (string) Str::ulid();
        $this->postRecord(['kind' => 'lateness', 'description' => '', 'submission_key' => $key, 'enrollment_ids' => [$ana->id], 'apply_warning' => true])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->links());

        $second = ['kind' => 'positive_behaviour', 'description' => 'Ajudou.', 'submission_key' => $key, 'enrollment_ids' => [$ana->id]];
        $conflict = $this->postRecord($second)->assertStatus(422);
        $expected = $conflict->json('errors.submission_version.0') ?? $conflict->json('errors.submission_expected.0');
        $this->assertNotNull($expected, 'O reenvio diferente pergunta antes de corrigir: '.json_encode($conflict->json('errors')));

        $this->postRecord($second + ['conflict_resolution' => 'update', 'submission_expected' => $expected])
            ->assertStatus(422)->assertJsonValidationErrors(['kind']);

        $this->inTenant($this->organization, function (): void {
            $this->assertSame(1, EvidenceRecord::query()->where('kind', 'lateness')->count());
            $this->assertSame(0, EvidenceRecord::query()->where('kind', 'positive_behaviour')->count());
        });
        $this->assertSame(1, $this->links());
    }

    /** B3: «Aplicar advertência» não se perde num reenvio do mesmo facto. */
    #[Test]
    public function apply_warning_is_honoured_on_a_resubmission_of_the_same_fact(): void
    {
        $this->on();
        $ana = $this->enroll('Ana Costa');
        $key = (string) Str::ulid();
        $base = ['kind' => 'lateness', 'description' => '', 'submission_key' => $key, 'enrollment_ids' => [$ana->id]];

        $this->postRecord($base)->assertSessionHasNoErrors();
        $this->assertSame(0, $this->links());

        $this->postRecord($base + ['apply_warning' => true])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->links());
        $this->assertStringContainsString('Advertência aplicada.', (string) $this->toast()['message']);

        // E nunca uma segunda.
        $this->postRecord($base + ['apply_warning' => true])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->links());
        $this->inTenant($this->organization, fn () => $this->assertSame(1, EvidenceRecord::query()->where('kind', 'incident')->count()));
    }

    /** B4: corrigir um G3 antigo para G2 grava o rótulo que o formulário mostrou. */
    #[Test]
    public function editing_an_old_incident_into_g2_saves_the_label_the_form_showed(): void
    {
        $this->on();
        $ana = $this->enroll('Ana Costa');
        $old = $this->incident($ana->id, ['disciplinary_severity' => 'g3']);
        $keep = $this->incident($ana->id, ['occurred_at' => '2026-10-11']);

        $this->putRecord($old, ['disciplinary_severity' => 'g2'])->assertSessionHasNoErrors();
        // A mesma gravidade, só o texto: o G2 histórico mantém o seu rótulo.
        $this->putRecord($keep, ['disciplinary_severity' => 'g2', 'description' => 'Texto corrigido.'])->assertSessionHasNoErrors();

        $this->inTenant($this->organization, function () use ($old, $keep): void {
            $this->assertSame('Advertência (G2)', $old->fresh()->severityLabel());
            $this->assertSame('Advertência / Falta de material (G2)', $keep->fresh()->severityLabel());
        });

        $this->off();
        $other = $this->incident($ana->id, ['disciplinary_severity' => 'g3', 'occurred_at' => '2026-10-10']);
        $this->putRecord($other, ['disciplinary_severity' => 'g2'])->assertSessionHasNoErrors();
        $this->assertSame('Advertência / Falta de material (G2)', $this->inTenant($this->organization, fn () => $other->fresh()->severityLabel()));
    }

    // ------------------------------------------------------------ reavaliação da #494

    /** 1: a advertência aplicada num reenvio tem o seu evento de auditoria (só ids). */
    #[Test]
    public function a_warning_applied_on_a_resubmission_is_audited(): void
    {
        $this->on();
        $ana = $this->enroll('Ana Costa');
        $base = ['kind' => 'lateness', 'description' => '', 'submission_key' => (string) Str::ulid(), 'enrollment_ids' => [$ana->id]];
        $this->postRecord($base)->assertSessionHasNoErrors();
        $before = DB::table('audit_events')->count();

        $this->postRecord($base + ['apply_warning' => true])->assertSessionHasNoErrors();

        $events = DB::table('audit_events')->orderBy('id')->skip($before)->take(100)->get();
        $applied = $events->firstWhere('event', 'record.warning_applied');
        $this->assertNotNull($applied, 'Eventos novos: '.$events->pluck('event')->implode(', '));
        [$warning, $fact] = $this->inTenant($this->organization, fn (): array => [
            EvidenceRecord::query()->where('kind', 'incident')->sole(), EvidenceRecord::query()->where('kind', 'lateness')->sole(),
        ]);
        $metadata = json_decode((string) $applied->properties, true);
        $this->assertSame([$warning->id], $metadata['evidence_record_ids'] ?? null);
        $this->assertSame([$fact->id], $metadata['fact_record_ids'] ?? null);
        $this->assertStringNotContainsString('Ana', (string) json_encode($applied));
    }

    /** 3: «Desfazer» depois desse reenvio desfaz a operação inteira — o facto e a advertência. */
    #[Test]
    public function undo_after_a_resubmission_that_applied_the_warning_covers_the_whole_operation(): void
    {
        $this->on();
        $ana = $this->enroll('Ana Costa');
        $other = $this->record($ana, EvidenceKind::Lateness, '2026-10-11');
        $base = ['kind' => 'lateness', 'description' => '', 'submission_key' => (string) Str::ulid(), 'enrollment_ids' => [$ana->id]];
        $this->postRecord($base)->assertSessionHasNoErrors();
        $this->postRecord($base + ['apply_warning' => true])->assertSessionHasNoErrors();

        $undo = $this->toast()['action']['data']['records'] ?? $this->toast()['undo']['data']['records'] ?? null;
        $this->assertIsArray($undo, json_encode($this->toast()));
        [$warning, $fact] = $this->inTenant($this->organization, fn (): array => [
            EvidenceRecord::query()->where('kind', 'incident')->sole(), EvidenceRecord::query()->where('kind', 'lateness')->whereKeyNot($other->id)->sole(),
        ]);
        $this->assertEqualsCanonicalizing([$fact->ulid, $warning->ulid], $undo);
        $this->assertNotContains($other->ulid, $undo, 'Nunca um registo de outra operação.');
    }

    /** 2: corrigir a data de um facto associado para depois da advertência — ou o contrário — é recusado. */
    #[Test]
    public function editing_dates_never_puts_a_linked_fact_after_its_warning(): void
    {
        $this->on();
        $ana = $this->enroll('Ana Costa');
        $this->postRecord(['kind' => 'lateness', 'description' => '', 'occurred_at' => '2026-10-05', 'enrollment_ids' => [$ana->id], 'apply_warning' => true])->assertSessionHasNoErrors();
        [$warning, $fact] = $this->inTenant($this->organization, fn (): array => [
            EvidenceRecord::query()->where('kind', 'incident')->sole(), EvidenceRecord::query()->where('kind', 'lateness')->sole(),
        ]);

        $this->putRecord($fact, ['occurred_at' => '2026-10-12', 'description' => 'x'])->assertStatus(422)->assertJsonValidationErrors(['occurred_at']);
        $this->putRecord($warning, ['disciplinary_severity' => 'g2', 'occurred_at' => '2026-10-01'])->assertStatus(422)->assertJsonValidationErrors(['occurred_at']);

        $this->inTenant($this->organization, function () use ($warning, $fact): void {
            $this->assertSame('2026-10-05', $fact->fresh()->occurred_at->toDateString());
            $this->assertSame('2026-10-05', $warning->fresh()->occurred_at->toDateString());
        });
        // Uma data que mantém a ordem passa.
        $this->putRecord($fact, ['occurred_at' => '2026-10-04', 'description' => 'x'])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->links());
    }

    /** 4: uma ocorrência G2 histórica nunca recebe factos, com a Fase 1 ligada. */
    #[Test]
    public function a_historical_g2_is_never_linkable(): void
    {
        $this->on();
        $ana = $this->enroll('Ana Costa');
        $historical = $this->incident($ana->id);
        $fact = $this->record($ana, EvidenceKind::Lateness, '2026-10-10');

        $this->asTeacher()->getJson('/records/'.$historical->ulid.'/advertencia/factos')->assertStatus(422);
        $this->asTeacher()->postJson('/records/'.$historical->ulid.'/advertencia/factos', ['facts' => [$fact->ulid]])
            ->assertStatus(422)->assertJsonValidationErrors(['facts']);
        $this->assertSame(0, $this->links());
    }

    /** 5: com a chave desligada, uma correção por reenvio mantém a aula que o registo já tinha. */
    #[Test]
    public function off_a_corrected_resubmission_keeps_the_existing_lesson(): void
    {
        $ana = $this->enroll('Ana Costa');
        $lesson = $this->inTenant($this->organization, fn (): Lesson => Lesson::create([
            'class_id' => $this->schoolClass->id, 'starts_at' => '2026-10-12 09:00:00', 'ends_at' => '2026-10-12 09:50:00',
            'status' => LessonStatus::cases()[0], 'origin' => 'manual', 'created_by' => $this->teacher->id,
        ]));
        $key = (string) Str::ulid();
        $this->on();
        $this->postRecord(['kind' => 'lateness', 'description' => '', 'submission_key' => $key, 'enrollment_ids' => [$ana->id], 'lesson_id' => $lesson->id])->assertSessionHasNoErrors();

        $this->off();
        $second = ['kind' => 'lateness', 'description' => 'Corrigido.', 'submission_key' => $key, 'enrollment_ids' => [$ana->id], 'lesson_id' => $lesson->id];
        $expected = $this->postRecord($second)->assertStatus(422)->json('errors.submission_version.0');
        $this->postRecord($second + ['conflict_resolution' => 'update', 'submission_expected' => $expected])->assertSessionHasNoErrors();

        $record = $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::query()->sole());
        $this->assertSame('Corrigido.', $record->description);
        $this->assertSame($lesson->id, $record->lesson_id);
    }

    /** B6: só factos até à data da advertência se lhe associam. */
    #[Test]
    public function a_fact_dated_after_the_warning_is_refused(): void
    {
        $this->on();
        $ana = $this->enroll('Ana Costa');
        $warning = $this->incident($ana->id, ['occurred_at' => '2026-10-05', 'severity_scheme' => '2026-12']);
        $later = $this->record($ana, EvidenceKind::Lateness, '2026-10-12');
        $sameDay = $this->record($ana, EvidenceKind::Lateness, '2026-10-05');

        $this->asTeacher()->postJson('/records/'.$warning->ulid.'/advertencia/factos', ['facts' => [$later->ulid]])
            ->assertStatus(422)->assertJsonValidationErrors(['facts']);
        $this->assertSame(0, $this->links());

        $this->asTeacher()->postJson('/records/'.$warning->ulid.'/advertencia/factos', ['facts' => [$sameDay->ulid]])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->links());
    }
}
