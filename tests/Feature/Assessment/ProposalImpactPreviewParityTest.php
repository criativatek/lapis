<?php

namespace Tests\Feature\Assessment;

use App\Domain\Assessment\Bc;
use App\Models\AcademicPeriod;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ScaleLevel;
use App\Models\SubjectParticipation;
use App\Services\Assessment\ConfirmClassification;
use App\Services\Assessment\MigrateClassProfile;
use App\Services\Assessment\ProposeClassifications;
use App\Services\Assessment\ReassociateClassDomains;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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
        $columns = [];
        $units = $this->inTenant(fn () => AcademicPeriod::where('academic_year_id', $this->class->academic_year_id)->get());
        foreach ($units as $unit) {
            $columns[$unit->label] = [$unit->id, ClassificationScope::Period];
            $columns[$unit->label.' (acumulado)'] = [$unit->id, ClassificationScope::Accumulated];
        }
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

        $this->assertSame(2, $preview['unit_count']);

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

    #[Test]
    public function the_preview_matches_what_is_stored_with_three_units(): void
    {
        $this->travelTo(Carbon::parse('2027-06-10 10:00:00'));
        $third = $this->inTenant(function () {
            $second = $this->secondUnit->fresh();
            $end = $second->ends_on->copy();
            $second->update(['ends_on' => $second->starts_on->copy()->addDays(40)]);

            return AcademicPeriod::create([
                'academic_year_id' => $second->academic_year_id,
                'label' => 'Terceira unidade',
                'kind' => $second->kind,
                'sequence' => 3,
                'starts_on' => $second->starts_on->copy()->addDays(41),
                'ends_on' => $end,
                'status' => $second->status,
            ]);
        });
        $this->inTenant(fn () => $this->element('P3', $third, [1 => [0.2, 0.9, 0.4], 2 => [0.9, 0.9, 0.9], 3 => [0.5, 0.1, 0.8]]));
        $this->propose();
        $this->inTenant(fn () => app(ProposeClassifications::class)->forPeriod($this->freshClass(), $third, ClassificationScope::Period));

        $version = $this->versionWithoutBeta();
        $preview = $this->inTenant(fn () => app(MigrateClassProfile::class)->preview($this->freshClass(), $version));
        $this->assertContains('Terceira unidade', $preview['periods']);

        $this->migrateTo($version);

        $this->assertStoredAsPreviewed($preview);
        $this->assertSame(12, $preview['recalculated_result_count']);
    }

    #[Test]
    public function a_confirmed_accumulated_classification_is_shown_as_kept_and_not_rewritten(): void
    {
        $this->propose();
        $confirmed = $this->inTenant(function (): Classification {
            $classification = Classification::query()
                ->where('scope', ClassificationScope::Accumulated)
                ->whereHas('enrollment', fn ($query) => $query->where('class_id', $this->class->id)->where('class_number', 2))
                ->firstOrFail();

            return app(ConfirmClassification::class)->confirm($classification, $this->teacher, $classification->proposed_scale_level_id);
        });
        $version = $this->versionWithoutBeta();
        $preview = $this->inTenant(fn () => app(MigrateClassProfile::class)->preview($this->freshClass(), $version));

        $cell = collect($preview['rows'])->firstWhere('class_number', 2)['cells'][2];
        $this->assertSame($this->secondUnit->label.' (acumulado)', $cell['period_label']);
        $this->assertSame('kept', $cell['state']);
        $this->assertSame(1, $preview['kept_result_count']);

        $this->migrateTo($version);

        $stored = $this->inTenant(fn () => $confirmed->fresh());
        $this->assertSame($confirmed->proposed_normalized_value, $stored->proposed_normalized_value);
        $this->assertSame($confirmed->assessment_profile_version_id, $stored->assessment_profile_version_id);
        $this->assertStoredAsPreviewed($preview);
    }
}
