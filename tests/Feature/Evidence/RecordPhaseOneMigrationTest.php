<?php

namespace Tests\Feature\Evidence;

use App\Models\EvidenceRecord;
use App\Models\EvidenceRecordConsequence;
use App\Models\EvidenceRecordMaterial;
use App\Models\RecordMaterialPreference;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Evidence\Concerns\BuildsFollowupFixtures;
use Tests\TestCase;

/**
 * A MIGRAÇÃO DA FASE 1 É ADITIVA E SÓ SE REVERTE SEM DADOS. No SQLite dos testes provam-se as
 * colunas, as tabelas e a recusa do `down()`; os CHECK só existem em MySQL (a CI).
 */
class RecordPhaseOneMigrationTest extends TestCase
{
    use BuildsFollowupFixtures, RefreshDatabase;

    private const string FILE = '2027_03_12_000200_add_phase_one_fields_to_evidence_records.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFollowupFixtures();
    }

    private function migration(): Migration
    {
        return require database_path('migrations/'.self::FILE);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeRecord(array $attributes = []): EvidenceRecord
    {
        $ana = $this->enroll('Ana Costa');

        return $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::create(array_merge([
            'class_id' => $this->schoolClass->id,
            'enrollment_id' => $ana->id,
            'occurred_at' => '2026-10-12',
            'kind' => 'lateness',
            'description' => '',
            'created_by' => $this->teacher->id,
        ], $attributes)));
    }

    private function assertDownRefuses(): void
    {
        try {
            $this->migration()->down();
            $this->fail('A reversão devia recusar-se com dados que só esta migração guarda.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('não é reversível com dados', $exception->getMessage());
        }

        // Nothing was dropped.
        $this->assertTrue(Schema::hasTable('evidence_record_materials'));
        $this->assertTrue(Schema::hasTable('record_material_preferences'));
        $this->assertTrue(Schema::hasColumns('evidence_records', ['unavailability_reason', 'quick_phrases', 'lesson_id', 'severity_scheme']));
        $this->assertTrue(Schema::hasTable('evidence_record_consequences'));
    }

    #[Test]
    public function up_adds_the_columns_and_the_two_tables(): void
    {
        $this->assertTrue(Schema::hasColumns('evidence_records', ['unavailability_reason', 'quick_phrases', 'lesson_id']));
        $this->assertTrue(Schema::hasColumns('evidence_record_materials', ['organization_id', 'evidence_record_id', 'material_key', 'label']));
        $this->assertTrue(Schema::hasColumns('record_material_preferences', ['organization_id', 'user_id', 'material_key', 'label', 'hidden', 'position']));
        $this->assertTrue(Schema::hasColumn('evidence_records', 'severity_scheme'));
        $this->assertTrue(Schema::hasColumns('evidence_record_consequences', ['organization_id', 'consequence_record_id', 'fact_record_id', 'created_by', 'created_at', 'updated_at']));
    }

    #[Test]
    public function the_old_g2_records_keep_a_null_scheme(): void
    {
        $record = $this->makeRecord(['kind' => 'incident', 'disciplinary_severity' => 'g2', 'description' => 'Antigo.']);

        $this->assertNull($this->inTenant($this->organization, fn () => $record->fresh()->severity_scheme));
    }

    #[Test]
    public function down_refuses_a_record_with_the_new_label_scheme_even_a_deleted_one(): void
    {
        $this->makeRecord(['kind' => 'incident', 'disciplinary_severity' => 'g2', 'severity_scheme' => '2026-12', 'description' => 'Nova.'])->delete();

        $this->assertDownRefuses();
    }

    #[Test]
    public function down_refuses_a_warning_linked_to_a_fact(): void
    {
        $fact = $this->makeRecord(['kind' => 'lateness']);
        $warning = $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::create([
            'class_id' => $this->schoolClass->id, 'enrollment_id' => $fact->enrollment_id, 'occurred_at' => '2026-10-12',
            'kind' => 'incident', 'disciplinary_severity' => 'g2', 'description' => '', 'created_by' => $this->teacher->id,
        ]));
        $this->inTenant($this->organization, fn () => EvidenceRecordConsequence::create(['consequence_record_id' => $warning->id, 'fact_record_id' => $fact->id, 'created_by' => $this->teacher->id]));

        $this->assertDownRefuses();
        $this->assertTrue(Schema::hasTable('evidence_record_consequences'));
        $this->assertTrue(Schema::hasColumn('evidence_records', 'severity_scheme'));
    }

    #[Test]
    public function down_refuses_a_record_of_a_new_kind_even_a_deleted_one(): void
    {
        $this->makeRecord(['kind' => 'engagement'])->delete();

        $this->assertDownRefuses();
    }

    #[Test]
    public function down_refuses_not_applicable_homework(): void
    {
        $this->makeRecord(['kind' => 'homework', 'homework_status' => 'not_applicable']);

        $this->assertDownRefuses();
    }

    #[Test]
    public function down_refuses_phrases_a_reason_or_a_lesson(): void
    {
        $this->makeRecord(['kind' => 'positive_behaviour', 'quick_phrases' => ['positive.helped_classmate']]);

        $this->assertDownRefuses();
    }

    #[Test]
    public function down_refuses_materials(): void
    {
        $record = $this->makeRecord(['kind' => 'missing_material']);
        $this->inTenant($this->organization, fn () => EvidenceRecordMaterial::create(['evidence_record_id' => $record->id, 'material_key' => 'textbook', 'label' => 'Manual escolar']));

        $this->assertDownRefuses();
    }

    #[Test]
    public function down_refuses_a_teachers_preferences(): void
    {
        $this->inTenant($this->organization, fn () => RecordMaterialPreference::create(['user_id' => $this->teacher->id, 'material_key' => 'textbook', 'hidden' => true]));

        $this->assertDownRefuses();
    }

    /**
     * Correção 4: o DDL do MySQL não é transacional. Uma execução interrompida a meio deixa parte
     * feita — aqui, só a primeira coluna e uma tabela nova sem os seus índices. A execução
     * seguinte faz o que falta, sem saltar nada nem falhar no que já existe.
     */
    #[Test]
    public function up_resumes_after_a_run_interrupted_half_way(): void
    {
        $this->migration()->down();

        Schema::table('evidence_records', function (Blueprint $table): void {
            $table->string('unavailability_reason', 30)->nullable();
        });
        Schema::create('evidence_record_materials', function (Blueprint $table): void {
            $table->id();
        });

        $this->migration()->up();

        $this->assertTrue(Schema::hasColumns('evidence_records', ['unavailability_reason', 'quick_phrases', 'lesson_id', 'severity_scheme']));
        $this->assertTrue(Schema::hasIndex('evidence_records', 'evidence_records_lesson_idx'));
        $this->assertContains(['lesson_id'], array_column(Schema::getForeignKeys('evidence_records'), 'columns'));
        $this->assertTrue(Schema::hasColumns('evidence_record_materials', ['organization_id', 'evidence_record_id', 'material_key', 'label']));
        $this->assertTrue(Schema::hasIndex('evidence_record_materials', 'evidence_record_materials_unique'));
        $this->assertTrue(Schema::hasTable('record_material_preferences'));
        $this->assertTrue(Schema::hasTable('evidence_record_consequences'));

        // E uma terceira execução, já completa, não muda nada.
        $this->migration()->up();
        $this->assertTrue(Schema::hasIndex('evidence_record_materials', 'evidence_record_materials_unique'));
    }

    #[Test]
    public function up_never_recreates_a_half_built_table_that_already_has_rows(): void
    {
        $this->migration()->down();
        Schema::create('evidence_record_materials', function (Blueprint $table): void {
            $table->id();
        });
        DB::table('evidence_record_materials')->insert(['id' => 1]);

        try {
            $this->migration()->up();
            $this->fail('Uma tabela incompleta com dados nunca se recria.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('incompleta e já tem dados', $exception->getMessage());
        }

        $this->assertSame(1, DB::table('evidence_record_materials')->count());
    }

    /** Correção 1: uma preferência apaga-se com a organização; nunca a prende. */
    #[Test]
    public function the_preferences_follow_their_organization(): void
    {
        $foreignKeys = collect(Schema::getForeignKeys('record_material_preferences'))->keyBy(fn (array $foreignKey): string => $foreignKey['columns'][0]);

        $this->assertSame('cascade', strtolower((string) $foreignKeys['organization_id']['on_delete']));
        $this->assertSame('cascade', strtolower((string) $foreignKeys['user_id']['on_delete']));
    }

    /** Correção 3: o rótulo de um material de uma situação é texto do professor: cifrado em repouso. */
    #[Test]
    public function the_label_of_a_recorded_material_is_encrypted_at_rest(): void
    {
        $record = $this->makeRecord(['kind' => 'missing_material']);
        $this->inTenant($this->organization, fn () => EvidenceRecordMaterial::create(['evidence_record_id' => $record->id, 'material_key' => 'custom:01JTESTE', 'label' => 'Bata do laboratório']));

        $raw = (string) DB::table('evidence_record_materials')->value('label');
        $this->assertStringNotContainsString('Bata', $raw);
        $this->assertSame('Bata do laboratório', Crypt::decryptString($raw));
        $this->assertSame('Bata do laboratório', $this->inTenant($this->organization, fn () => EvidenceRecordMaterial::query()->sole()->label));
    }

    #[Test]
    public function without_new_data_it_reverts_exactly_and_can_run_again(): void
    {
        $this->makeRecord(['kind' => 'missing_material']);

        $this->migration()->down();

        $this->assertFalse(Schema::hasTable('evidence_record_materials'));
        $this->assertFalse(Schema::hasTable('record_material_preferences'));
        $this->assertFalse(Schema::hasColumn('evidence_records', 'unavailability_reason'));
        $this->assertFalse(Schema::hasColumn('evidence_records', 'quick_phrases'));
        $this->assertFalse(Schema::hasColumn('evidence_records', 'lesson_id'));
        $this->assertFalse(Schema::hasColumn('evidence_records', 'severity_scheme'));
        $this->assertFalse(Schema::hasTable('evidence_record_consequences'));
        $this->assertSame(1, $this->inTenant($this->organization, fn (): int => EvidenceRecord::query()->count()));

        $this->migration()->up();

        $this->assertTrue(Schema::hasColumns('evidence_records', ['unavailability_reason', 'quick_phrases', 'lesson_id', 'severity_scheme']));
        $this->assertTrue(Schema::hasTable('evidence_record_materials'));
        $this->assertTrue(Schema::hasTable('evidence_record_consequences'));
    }
}
