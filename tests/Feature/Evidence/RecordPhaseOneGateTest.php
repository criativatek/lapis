<?php

namespace Tests\Feature\Evidence;

use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\EvidenceRecordConsequence;
use App\Models\EvidenceRecordMaterial;
use App\Models\HomeworkStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Evidence\Concerns\BuildsFollowupFixtures;
use Tests\TestCase;

/**
 * ESQUEMA 57, PASSO A (plano, correção 2): com a chave `lapis.records_phase_one_enabled`
 * DESLIGADA — o valor por omissão —, a migração e o código que lê os valores novos já estão
 * instalados, mas nenhuma escrita os introduz. Assim nenhum registo fica com um valor que o
 * código anterior à Fase 1 não sabe ler (os enums `kind` e `homework_status` lançariam), e
 * reverter o código continua seguro. O que já está gravado lê-se e corrige-se sem se perder.
 */
class RecordPhaseOneGateTest extends TestCase
{
    use BuildsFollowupFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFollowupFixtures();
        config(['lapis.records_phase_one_enabled' => false]);
    }

    private function recordCount(): int
    {
        return $this->inTenant($this->organization, fn (): int => EvidenceRecord::query()->withTrashed()->count());
    }

    #[Test]
    public function the_key_is_off_by_default(): void
    {
        $config = require base_path('config/lapis.php');

        $this->assertFalse($config['records_phase_one_enabled']);
    }

    #[Test]
    public function no_write_introduces_a_new_kind_not_applicable_phrases_materials_or_a_warning(): void
    {
        $ana = $this->enroll('Ana Costa');

        foreach ([
            'kind' => ['kind' => 'engagement', 'description' => 'Persistiu.', 'enrollment_ids' => [$ana->id]],
            'kind ' => ['kind' => 'behaviour_observation', 'description' => 'Conversou.', 'enrollment_ids' => [$ana->id]],
            'kind  ' => ['kind' => 'equipment_unavailable', 'description' => '', 'enrollment_ids' => [$ana->id], 'materials' => ['digital_kit_laptop'], 'unavailability_reason' => 'broken'],
            'homework_status' => ['kind' => 'homework', 'homework_status' => 'not_applicable', 'description' => '', 'enrollment_ids' => [$ana->id]],
            'quick_phrases' => ['kind' => 'positive_behaviour', 'description' => '', 'enrollment_ids' => [$ana->id], 'quick_phrases' => ['positive.helped_classmate']],
            'materials' => ['kind' => 'missing_material', 'description' => '', 'enrollment_ids' => [$ana->id], 'materials' => ['textbook']],
            'apply_warning' => ['kind' => 'lateness', 'description' => '', 'enrollment_ids' => [$ana->id], 'apply_warning' => true],
        ] as $field => $payload) {
            $this->postRecord($payload)->assertStatus(422)->assertJsonValidationErrors([trim($field)]);
        }

        $this->assertSame(0, $this->recordCount(), 'Nada se grava.');
    }

    #[Test]
    public function a_record_in_the_old_format_saves_as_before_and_an_incident_keeps_the_historical_label(): void
    {
        $ana = $this->enroll('Ana Costa');

        // Exatamente o que o formulário de antes da Fase 1 envia: sem nenhum campo novo.
        $this->postRecord(['kind' => 'missing_material', 'description' => 'Sem manual.', 'enrollment_ids' => [$ana->id]])->assertSessionHasNoErrors();
        $this->postRecord(['kind' => 'incident', 'disciplinary_severity' => 'g2', 'description' => 'Ocorrência.', 'enrollment_ids' => [$ana->id]])->assertSessionHasNoErrors();

        $this->inTenant($this->organization, function (): void {
            $incident = EvidenceRecord::query()->where('kind', 'incident')->sole();
            // Passo A: o rótulo novo «Advertência (G2)» chega com a Fase 1 — até lá, a leitura histórica.
            $this->assertNull($incident->severity_scheme);
            $this->assertSame(0, EvidenceRecordMaterial::query()->count());
            $this->assertSame(0, EvidenceRecordConsequence::query()->count());
        });
    }

    #[Test]
    public function a_record_that_already_has_phase_one_values_is_read_and_corrected_without_losing_them(): void
    {
        $ana = $this->enroll('Ana Costa');
        $record = $this->inTenant($this->organization, function () use ($ana): EvidenceRecord {
            $record = EvidenceRecord::create([
                'class_id' => $this->schoolClass->id, 'enrollment_id' => $ana->id, 'occurred_at' => '2026-10-12',
                'kind' => 'equipment_unavailable', 'unavailability_reason' => 'broken', 'description' => '', 'created_by' => $this->teacher->id,
            ]);
            $record->materials()->create(['material_key' => 'digital_kit_laptop', 'label' => 'Kit digital — computador portátil']);

            return $record;
        });

        $this->asTeacher()->get('/classes/'.$this->schoolClass->ulid.'/records')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('records/Show')
                ->where('phaseOneEnabled', false)
                ->where('kinds', fn ($kinds): bool => collect($kinds)->firstWhere('value', 'engagement')['offered'] === false
                    && collect($kinds)->firstWhere('value', 'lateness')['offered'] === true)
                ->where('records.0.kind', 'equipment_unavailable')
                ->where('records.0.materials.0.label', 'Kit digital — computador portátil'));

        $this->putRecord($record, ['description' => 'Avariado desde ontem.', 'materials' => ['digital_kit_laptop'], 'unavailability_reason' => 'broken'])
            ->assertSessionHasNoErrors();

        $this->inTenant($this->organization, function () use ($record): void {
            $fresh = $record->fresh(['materials']);
            $this->assertSame(EvidenceKind::EquipmentUnavailable, $fresh->kind);
            $this->assertSame('Avariado desde ontem.', $fresh->description);
            $this->assertSame(['digital_kit_laptop'], $fresh->materials->pluck('material_key')->all());
        });

        // Mas não ganha um material novo.
        $this->putRecord($record, ['materials' => ['digital_kit_laptop', 'tablet'], 'unavailability_reason' => 'broken'])
            ->assertStatus(422)->assertJsonValidationErrors(['materials']);
    }

    #[Test]
    public function an_old_record_cannot_be_moved_into_a_new_kind(): void
    {
        $ana = $this->enroll('Ana Costa');
        $record = $this->record($ana, EvidenceKind::Lateness, '2026-10-12');

        $this->putRecord($record, ['kind' => 'engagement', 'description' => 'Empenhado.'])
            ->assertStatus(422)->assertJsonValidationErrors(['kind']);
        $this->assertSame(EvidenceKind::Lateness, $this->inTenant($this->organization, fn () => $record->fresh()->kind));
    }

    #[Test]
    public function the_homework_grid_refuses_not_applicable_except_where_it_already_was(): void
    {
        $ana = $this->enroll('Ana Costa');
        $rui = $this->enroll('Rui Lopes');
        $this->inTenant($this->organization, fn () => EvidenceRecord::create([
            'class_id' => $this->schoolClass->id, 'enrollment_id' => $rui->id, 'occurred_at' => '2026-10-12',
            'kind' => 'homework', 'homework_status' => 'not_applicable', 'description' => '', 'created_by' => $this->teacher->id,
        ]));

        $this->saveHomework('2026-10-12', [$ana->id => 'not_applicable'])->assertStatus(422)->assertJsonValidationErrors(['rows']);
        $this->saveHomework('2026-10-12', [$ana->id => 'done', $rui->id => 'not_applicable'])->assertSessionHasNoErrors();

        $this->inTenant($this->organization, function () use ($ana, $rui): void {
            $this->assertSame(HomeworkStatus::Done, EvidenceRecord::query()->where('enrollment_id', $ana->id)->sole()->homework_status);
            $this->assertSame(HomeworkStatus::NotApplicable, EvidenceRecord::query()->where('enrollment_id', $rui->id)->sole()->homework_status);
        });
    }

    #[Test]
    public function linking_facts_to_a_warning_is_not_offered_but_unlinking_still_works(): void
    {
        $ana = $this->enroll('Ana Costa');
        $fact = $this->record($ana, EvidenceKind::Lateness, '2026-10-12');
        $warning = $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::create([
            'class_id' => $this->schoolClass->id, 'enrollment_id' => $ana->id, 'occurred_at' => '2026-10-12',
            'kind' => 'incident', 'disciplinary_severity' => 'g2', 'severity_scheme' => '2026-12', 'description' => '', 'created_by' => $this->teacher->id,
        ]));
        $this->inTenant($this->organization, fn () => EvidenceRecordConsequence::create(['consequence_record_id' => $warning->id, 'fact_record_id' => $fact->id, 'created_by' => $this->teacher->id]));

        $this->asTeacher()->getJson('/records/'.$warning->ulid.'/advertencia/factos')->assertNotFound();
        $this->asTeacher()->postJson('/records/'.$warning->ulid.'/advertencia/factos', ['facts' => [$fact->ulid]])->assertNotFound();

        $this->asTeacher()->delete('/records/'.$warning->ulid.'/advertencia/factos/'.$fact->ulid)->assertRedirect();
        $this->assertSame(0, $this->inTenant($this->organization, fn (): int => EvidenceRecordConsequence::query()->count()));
    }

    #[Test]
    public function with_the_key_on_the_same_writes_are_accepted(): void
    {
        config(['lapis.records_phase_one_enabled' => true]);
        $ana = $this->enroll('Ana Costa');

        $this->postRecord(['kind' => 'engagement', 'description' => '', 'enrollment_ids' => [$ana->id], 'quick_phrases' => ['engagement.persisted']])->assertSessionHasNoErrors();
        $this->postRecord(['kind' => 'incident', 'disciplinary_severity' => 'g2', 'description' => 'Ocorrência.', 'enrollment_ids' => [$ana->id]])->assertSessionHasNoErrors();

        $this->inTenant($this->organization, function (): void {
            $this->assertSame(1, EvidenceRecord::query()->where('kind', 'engagement')->count());
            $this->assertSame('2026-12', EvidenceRecord::query()->where('kind', 'incident')->sole()->severity_scheme);
        });
    }
}
