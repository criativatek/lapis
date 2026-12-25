<?php

namespace Tests\Feature\Evidence;

use App\Models\Enrollment;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\EvidenceRecordMaterial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Evidence\Concerns\BuildsFollowupFixtures;
use Tests\TestCase;

/**
 * «PREPARAR COMUNICAÇÃO» NA FASE 1 — a minuta diz os materiais efetivamente escolhidos (nunca
 * «o livro» por omissão), o equipamento indisponível nunca pede nada à família, e a observação
 * comportamental e o empenho dizem as frases escolhidas, sem as repetir.
 */
class RecordPhaseOneCommunicationTest extends TestCase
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

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array{0: string, 1: string}>  $materials
     */
    private function makeRecord(Enrollment $enrollment, EvidenceKind $kind, array $attributes = [], array $materials = []): EvidenceRecord
    {
        return $this->inTenant($this->organization, function () use ($enrollment, $kind, $attributes, $materials): EvidenceRecord {
            $record = EvidenceRecord::create(array_merge([
                'class_id' => $this->schoolClass->id,
                'enrollment_id' => $enrollment->id,
                'occurred_at' => '2026-10-12',
                'kind' => $kind->value,
                'description' => '',
                'created_by' => $this->teacher->id,
            ], $attributes));

            foreach ($materials as [$key, $label]) {
                EvidenceRecordMaterial::create(['evidence_record_id' => $record->id, 'material_key' => $key, 'label' => $label]);
            }

            return $record;
        });
    }

    /**
     * @return array<string, string>
     */
    private function texts(EvidenceRecord $record, bool $includeDescription = false): array
    {
        $response = $this->asTeacher()->getJson('/records/'.$record->ulid.'/comunicacao'.($includeDescription ? '?include_description=1' : ''));
        $response->assertOk();

        return $this->recipients($response);
    }

    /**
     * @return array<string, string>
     */
    private function recipients(TestResponse $response): array
    {
        $texts = [];

        foreach ($response->json('recipients') as $recipient) {
            $texts[$recipient['key']] = $recipient['text'];
        }

        return $texts;
    }

    #[Test]
    public function a_missing_material_draft_names_the_materials_that_were_selected(): void
    {
        $ana = $this->enroll('Ana Costa');
        $record = $this->makeRecord($ana, EvidenceKind::MissingMaterial, [], [['textbook', 'Manual escolar'], ['daily_notebook', 'Caderno diário']]);

        $texts = $this->texts($record);

        $this->assertStringStartsWith('Caro(a) Encarregado(a) de Educação,', $texts['guardian']);
        $this->assertStringContainsString('o seu educando não trouxe o manual escolar e o caderno diário para a aula de ', $texts['guardian']);
        $this->assertStringStartsWith('Olá!', $texts['class_director']);
        $this->assertStringContainsString('registei que Ana Costa não trouxe o manual escolar e o caderno diário ', $texts['class_director']);
        $this->assertStringNotContainsString('livro', implode(' ', $texts));
    }

    #[Test]
    public function a_missing_material_draft_without_materials_reads_as_before(): void
    {
        $ana = $this->enroll('Ana Costa');
        $record = $this->makeRecord($ana, EvidenceKind::MissingMaterial);

        $this->assertStringContainsString('o seu educando não trouxe o material necessário para a aula de ', $this->texts($record)['guardian']);
    }

    #[Test]
    public function an_unavailable_equipment_never_asks_anything_of_the_family(): void
    {
        $ana = $this->enroll('Ana Costa');
        $record = $this->makeRecord($ana, EvidenceKind::EquipmentUnavailable, ['unavailability_reason' => 'not_assigned'], [['digital_kit_laptop', 'Kit digital — computador portátil']]);

        $guardian = $this->texts($record)['guardian'];

        $this->assertStringContainsString('não estava disponível para o seu educando, ', $guardian);
        $this->assertStringContainsString(', o seguinte equipamento: o kit digital — computador portátil (ainda não atribuído).', $guardian);
        $this->assertStringNotContainsString('Solicito', $guardian);
        $this->assertStringNotContainsString('colaboração', $guardian);
        $this->assertStringNotContainsString('sensibilizar', $guardian);
        $this->assertStringContainsString('Fico ao dispor para qualquer esclarecimento.', $guardian);
    }

    #[Test]
    public function a_behaviour_observation_says_the_chosen_phrases_once_and_is_never_disciplinary(): void
    {
        $ana = $this->enroll('Ana Costa');
        $record = $this->makeRecord($ana, EvidenceKind::BehaviourObservation, [
            'quick_phrases' => ['disruption.talked_during_explanation', 'peers.verbal_conflict'],
            'description' => 'Conversou durante a explicação. Envolveu-se num conflito verbal.',
        ]);

        $guardian = $this->texts($record, includeDescription: true)['guardian'];

        $this->assertStringContainsString('a seguinte observação sobre o comportamento do seu educando: conversou durante a explicação; envolveu-se num conflito verbal.', $guardian);
        $this->assertSame(1, substr_count($guardian, 'onflito verbal'));
        $this->assertStringNotContainsString('disciplinar', $guardian);
    }

    #[Test]
    public function engagement_is_drafted_from_its_phrases(): void
    {
        $ana = $this->enroll('Ana Costa');
        $record = $this->makeRecord($ana, EvidenceKind::Engagement, ['quick_phrases' => ['engagement.persisted']]);

        $director = $this->texts($record)['class_director'];

        $this->assertStringContainsString('registei a seguinte observação sobre o empenho de Ana Costa ', $director);
        $this->assertStringContainsString(': persistiu perante as dificuldades.', $director);
    }
}
