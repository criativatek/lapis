<?php

namespace Tests\Feature\Audit;

use App\Models\AuditEvent;
use App\Models\ClassProfileMigration;
use App\Models\Domain;
use App\Services\Assessment\MigrateClassProfile;
use App\Services\Assessment\ReassociateClassDomains;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Audit\Concerns\CriteriaReformulationFixture;
use Tests\TestCase;

/**
 * AUDITORIA — o caminho do professor que experimentou (testes corrigidos, ainda sem
 * propostas) e o que as pré-visualizações lhe mostram.
 */
class CriteriaReformulationPreviewTest extends TestCase
{
    use CriteriaReformulationFixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFixture();
    }

    private function fusionVersion()
    {
        return $this->newVersion([
            ['name' => 'Oralidade', 'weight' => 20], ['name' => 'Leitura e Educação Literária', 'weight' => 30],
            ['name' => 'Gramática', 'weight' => 20], ['name' => 'Escrita', 'weight' => 30],
        ]);
    }

    #[Test]
    public function s33_a_class_without_proposals_changes_criteria_from_the_class_form_with_no_preview(): void
    {
        $before = $this->periodResults();
        $version = $this->fusionVersion();
        $class = $this->freshClass();

        $this->actingAs($this->teacher)
            ->put("/classes/{$class->ulid}/profile", ['assessment_profile_version_id' => $version->id])
            ->assertRedirect();

        $after = $this->periodResults();
        $this->assertSame($version->id, $this->freshClass()->assessment_profile_version_id);
        $this->assertSame(0, ClassProfileMigration::query()->count()); // sem registo de migração nem motivo
        $this->assertNotSame($before[1]['global'], $after[1]['global']);
        $this->assertNull($after[1]['domains']['Leitura e Educação Literária']); // Leitura e EL ficaram fora
        $this->assertTrue($this->inTenant(fn () => AuditEvent::query()->where('event', 'class.updated')->exists()));

        $this->record('S33-troca-sem-previsao', ['before' => $before, 'after' => $after]);
    }

    #[Test]
    public function s34_the_migration_preview_says_nobody_is_affected_when_there_are_no_proposals_yet(): void
    {
        $before = $this->periodResults();
        $version = $this->fusionVersion();
        $preview = $this->inTenant(fn () => app(MigrateClassProfile::class)->preview($this->freshClass(), $version));

        $this->migrate($version);
        $after = $this->periodResults();

        // OBSERVADO: «0 alunos afetados», e no entanto todos os resultados vivos mudam.
        $this->assertSame(0, $preview['affected_enrollment_count']);
        $this->assertSame(0, $preview['recalculated_result_count']);
        $changed = count(array_filter(array_keys($before), fn ($n) => $before[$n]['global'] !== $after[$n]['global']));
        $this->assertSame(4, $changed);

        // O mesmo na reassociação.
        $d = $this->domainIds();
        $lel = $this->domainIdByName('Leitura e Educação Literária');
        $reassociationPreview = $this->inTenant(fn () => app(ReassociateClassDomains::class)->preview($this->freshClass(), [$d['LE'] => $lel, $d['EL'] => $lel]));
        $this->assertSame(0, $reassociationPreview['affected_enrollment_count']);

        $this->record('S34-previsao-cega', ['preview_affected' => $preview['affected_enrollment_count'], 'live_changed' => $changed, 'reassociation_preview_affected' => $reassociationPreview['affected_enrollment_count'], 'comparison' => $preview['comparison']]);
    }

    #[Test]
    public function s37_a_domain_is_never_deleted_while_anything_points_at_it(): void
    {
        $this->migrate($this->fusionVersion());
        $d = $this->domainIds();

        $this->expectException(QueryException::class);
        $this->inTenant(fn () => Domain::whereKey($d['LE'])->firstOrFail()->delete());
    }

    #[Test]
    public function s39_the_reassociation_record_keeps_the_exact_before_and_after_of_every_question(): void
    {
        ['record' => $record] = $this->fuseExampleA();
        $row = DB::table('class_domain_reassociations')->where('id', $record->id)->first();
        $before = json_decode($row->allocations_before, true);
        $after = json_decode($row->allocations_after, true);

        // T1-Q1, T1-Q2, T2-Q1, T2-Q2 (2 linhas antes, 1 depois), T3-Q1, T5-Q1, T5-Q2.
        $this->assertCount(8, $before);
        $this->assertCount(7, $after);
        $this->assertNotEmpty($row->reason);

        $this->record('S39-registo-imutavel', ['before_rows' => count($before), 'after_rows' => count($after), 'impact_preview_keys' => array_keys(json_decode($row->impact_preview, true))]);
    }
}
