<?php

namespace Tests\Feature\Assessment;

use App\Domain\Assessment\Bc;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ScaleLevel;
use App\Models\SubjectParticipation;
use App\Services\Assessment\MigrateClassProfile;
use App\Services\Assessment\ProposeClassifications;
use App\Services\Assessment\ReassociateClassDomains;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SetsUpTwoUnitClassWithDomains;
use Tests\TestCase;

/**
 * O que a pré-visualização mostra é o que fica gravado — em todas as unidades,
 * nas propostas do período e nas acumuladas, e para todos os alunos cuja
 * proposta a operação reescreve.
 */
class ProposalImpactPreviewParityTest extends TestCase
{
    use RefreshDatabase, SetsUpTwoUnitClassWithDomains;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTwoUnitClass();
    }

    private function propose(): void
    {
        $this->inTenant(function (): void {
            $proposer = app(ProposeClassifications::class);
            $proposer->forPeriod($this->freshClass(), $this->firstUnit, ClassificationScope::Period);
            $proposer->forPeriod($this->freshClass(), $this->secondUnit, ClassificationScope::Period);
            $proposer->forPeriod($this->freshClass(), $this->secondUnit, ClassificationScope::Accumulated);
        });
    }

    /**
     * Cada célula «depois» contra a linha gravada: número e menção.
     *
     * @param  array<string, mixed>  $preview
     */
    private function assertStoredAsPreviewed(array $preview): void
    {
        $columns = [
            $this->firstUnit->label => [$this->firstUnit->id, ClassificationScope::Period],
            $this->secondUnit->label => [$this->secondUnit->id, ClassificationScope::Period],
            $this->secondUnit->label.' (acumulado)' => [$this->secondUnit->id, ClassificationScope::Accumulated],
        ];
        $checked = 0;

        $this->inTenant(function () use ($preview, $columns, &$checked): void {
            foreach ($preview['rows'] as $row) {
                foreach ($row['cells'] as $cell) {
                    if ($cell['state'] !== 'refreshed') {
                        continue;
                    }

                    [$periodId, $scope] = $columns[$cell['period_label']];
                    $stored = Classification::query()
                        ->whereHas('enrollment', fn ($query) => $query->where('class_id', $this->class->id)->where('class_number', $row['class_number']))
                        ->where('academic_period_id', $periodId)
                        ->where('scope', $scope)
                        ->firstOrFail();
                    $where = "aluno {$row['class_number']}, {$cell['period_label']}";

                    $this->assertSame(0, Bc::compare(Bc::of((string) $cell['after']), Bc::of((string) $stored->proposed_normalized_value)), "{$where}: mostrado {$cell['after']}, gravado {$stored->proposed_normalized_value}");
                    $level = ScaleLevel::query()->findOrFail($stored->proposed_scale_level_id);
                    $this->assertStringContainsString($level->label, (string) $cell['after_text'], $where);
                    $checked++;
                }
            }
        });

        $this->assertGreaterThan(0, $checked);
        $this->assertSame($checked, $preview['recalculated_result_count']);
    }

    #[Test]
    public function the_migration_preview_shows_what_is_stored_in_every_unit_and_scope(): void
    {
        $this->propose();
        $version = $this->versionWithoutBeta();
        $preview = $this->inTenant(fn () => app(MigrateClassProfile::class)->preview($this->freshClass(), $version));

        $this->assertSame(
            [$this->firstUnit->label, $this->secondUnit->label, $this->secondUnit->label.' (acumulado)'],
            $preview['periods'],
        );

        $this->migrateTo($version);

        $this->assertStoredAsPreviewed($preview);
        $this->assertSame(9, $preview['recalculated_result_count']);
    }

    #[Test]
    public function the_reassociation_preview_shows_what_is_stored_in_every_unit_and_scope(): void
    {
        $this->propose();
        $this->migrateTo($this->versionWithoutBeta());
        $domains = $this->domainIds();
        $mapping = [$domains['Beta'] => $domains['Gama']];

        $preview = $this->inTenant(fn () => app(ReassociateClassDomains::class)->preview($this->freshClass(), $mapping));
        $this->inTenant(fn () => app(ReassociateClassDomains::class)->apply($this->freshClass(), $mapping, 'Teste.', $this->teacher));

        $this->assertStoredAsPreviewed($preview);
    }

    #[Test]
    public function a_student_who_does_not_attend_but_has_proposals_is_listed(): void
    {
        $this->propose();
        $this->inTenant(function (): void {
            SubjectParticipation::create([
                'enrollment_id' => $this->freshClass()->enrollments()->where('class_number', 1)->firstOrFail()->id,
                'state' => 'not_attending',
                'reason' => 'other',
                'effective_from' => '2027-03-01',
            ]);
        });
        $version = $this->versionWithoutBeta();
        $preview = $this->inTenant(fn () => app(MigrateClassProfile::class)->preview($this->freshClass(), $version));

        $rows = collect($preview['rows'])->keyBy('class_number');
        $this->assertSame([1, 2, 3], $rows->keys()->sort()->values()->all());
        $this->assertFalse($rows[1]['attending']);
        $this->assertTrue($rows[2]['attending']);

        $this->migrateTo($version);

        $this->assertStoredAsPreviewed($preview);
    }

    #[Test]
    public function a_student_who_does_not_attend_and_has_nothing_to_rewrite_is_not_listed(): void
    {
        $this->inTenant(function (): void {
            SubjectParticipation::create([
                'enrollment_id' => $this->freshClass()->enrollments()->where('class_number', 1)->firstOrFail()->id,
                'state' => 'not_attending',
                'reason' => 'other',
                'effective_from' => '2027-03-01',
            ]);
        });
        $preview = $this->inTenant(fn () => app(MigrateClassProfile::class)->preview($this->freshClass(), $this->versionWithoutBeta()));

        $this->assertSame([2, 3], array_column($preview['rows'], 'class_number'));
        $this->assertSame([$this->firstUnit->label, $this->secondUnit->label], $preview['periods']);
    }
}
