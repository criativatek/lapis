<?php

namespace Tests\Feature\Assessment;

use App\Models\AcademicPeriod;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Assessment\BuildClassSynopsis;
use App\Services\Assessment\ProposeClassifications;
use App\Support\Help\HelpCenter;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A transição entre semestres e a classificação final, lidas pelo professor.
 *
 * Só apresentação: o período que abre por omissão, o que a última unidade diz de
 * si, o aviso de proposta desatualizada e a apreciação do semestre no Quadro
 * Síntese. Nenhum valor calculado é tocado por estes testes.
 */
class TransitionClarityTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));
        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
    }

    // ------------------------------------------------ período aberto por omissão

    #[Test]
    public function the_three_screens_open_on_the_period_that_contains_today(): void
    {
        [$class, $first, $second] = $this->context();

        // Os dados já existem; só depois se fixa o relógio (DEPOIS de criar os dados).
        $this->travelTo(Carbon::parse('2027-03-01 10:00:00'));

        foreach (['results', 'classifications', 'pauta-avaliacao'] as $screen) {
            $this->assertSame($second, $this->selectedPeriod("/classes/{$class}/{$screen}"), $screen);
        }

        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        foreach (['results', 'classifications', 'pauta-avaliacao'] as $screen) {
            $this->assertSame($first, $this->selectedPeriod("/classes/{$class}/{$screen}"), $screen);
        }
    }

    #[Test]
    public function an_explicit_period_always_wins_over_the_current_one(): void
    {
        [$class, $first, $second] = $this->context();

        $this->travelTo(Carbon::parse('2027-03-01 10:00:00'));

        foreach (['results', 'classifications', 'pauta-avaliacao'] as $screen) {
            $this->assertSame($first, $this->selectedPeriod("/classes/{$class}/{$screen}/{$first}"), $screen);
        }

        $this->assertSame($second, $this->selectedPeriod("/classes/{$class}/results/{$second}"));
    }

    // ------------------------------------------------- a última unidade diz-se

    #[Test]
    public function only_the_unit_that_closes_the_year_is_flagged_as_final(): void
    {
        [$class, $first, $second] = $this->context();

        foreach (['results', 'classifications', 'pauta-avaliacao'] as $screen) {
            $this->assertFalse($this->props("/classes/{$class}/{$screen}/{$first}")['isFinalUnit'], "{$screen} 1.º");
            $this->assertTrue($this->props("/classes/{$class}/{$screen}/{$second}")['isFinalUnit'], "{$screen} 2.º");
            // A primeira unidade propõe de si própria; a segunda, da avaliação contínua até ela.
            $this->assertFalse($this->props("/classes/{$class}/{$screen}/{$first}")['proposalFromContinuous'], "{$screen} 1.º");
            $this->assertTrue($this->props("/classes/{$class}/{$screen}/{$second}")['proposalFromContinuous'], "{$screen} 2.º");
        }
    }

    // ----------------------------------------------- proposta desatualizada

    #[Test]
    public function a_stored_proposal_that_no_longer_matches_is_flagged_on_the_grid_and_in_classifications(): void
    {
        [$class, , $second] = $this->context();

        $this->asTenant(function (): void {
            $class = $this->schoolClass();
            app(ProposeClassifications::class)->forPeriod($class, $this->period($class, 2));
        });

        // Frescas: nada a assinalar.
        $this->assertSame([], $this->stale("/classes/{$class}/results/{$second}", false));
        $this->assertSame([], $this->stale("/classes/{$class}/classifications/{$second}", true));

        // Um valor guardado que os dados de hoje já não produzem.
        $this->asTenant(function () use ($second): void {
            Classification::query()
                ->where('academic_period_id', AcademicPeriod::where('ulid', $second)->firstOrFail()->id)
                ->where('status', ClassificationStatus::Proposed)
                ->whereNotNull('proposed_value')
                ->update(['proposed_normalized_value' => '5.000000', 'proposed_value' => '1.000']);
        });

        $grid = $this->stale("/classes/{$class}/results/{$second}", false);
        $classifications = $this->stale("/classes/{$class}/classifications/{$second}", true);

        $this->assertNotEmpty($grid);
        $this->assertSame($grid, $classifications, 'As duas páginas assinalam os mesmos alunos.');
    }

    #[Test]
    public function a_decided_row_is_never_flagged_as_stale(): void
    {
        [$class, , $second] = $this->context();

        $this->asTenant(function (): void {
            $class = $this->schoolClass();
            app(ProposeClassifications::class)->forPeriod($class, $this->period($class, 2));
        });

        $this->asTenant(function () use ($second): void {
            $levelId = $this->schoolClass()->profileVersion->scale->levels->first()->id;

            Classification::query()
                ->where('academic_period_id', AcademicPeriod::where('ulid', $second)->firstOrFail()->id)
                ->update(['final_scale_level_id' => $levelId, 'proposed_normalized_value' => '5.000000', 'proposed_value' => '1.000', 'status' => ClassificationStatus::Confirmed, 'confirmed_by' => $this->teacher->id, 'confirmed_at' => now()]);
        });

        $this->assertSame([], $this->stale("/classes/{$class}/results/{$second}", false));
        $this->assertSame([], $this->stale("/classes/{$class}/classifications/{$second}", true));
    }

    // -------------------------------------------------------- Quadro Síntese

    #[Test]
    public function the_last_unit_column_of_the_synopsis_shows_the_semester_own_appreciation(): void
    {
        [, , $second] = $this->context();

        $this->asTenant(function () use ($second): void {
            $class = $this->schoolClass();
            $last = $this->period($class, 2);
            app(ProposeClassifications::class)->forPeriod($class, $last);

            $classification = Classification::query()
                ->where('academic_period_id', $last->getKey())
                ->where('scope', ClassificationScope::Period)
                ->whereNotNull('proposed_scale_level_id')
                ->firstOrFail();

            // O professor atribui um nível DIFERENTE do que o semestre, por si, daria.
            $other = $class->profileVersion->scale->levels
                ->first(fn ($level): bool => (int) $level->id !== (int) $classification->proposed_scale_level_id);

            $classification->update([
                'status' => ClassificationStatus::Confirmed,
                'final_scale_level_id' => $other->id,
                'confirmed_by' => $this->teacher->id,
                'confirmed_at' => now(),
            ]);

            $synopsis = app(BuildClassSynopsis::class)->for($class);
            $moments = collect($synopsis['moments']);

            $this->assertFalse($moments->firstWhere('period_ulid', $this->period($class, 1)->ulid)['closes_year']);
            $this->assertTrue($moments->where('period_ulid', $second)->every(fn (array $m): bool => $m['closes_year']));

            $name = (string) $classification->enrollment->student->identity->display_name;
            $student = collect($synopsis['students'])->firstWhere('name', $name);
            $finalKey = $moments->where('period_ulid', $second)->firstWhere('kind', 'final')['key'];
            $reading = collect($student['moments'])->firstWhere('moment_key', $finalKey);

            // A coluna do semestre NÃO leva a decisão do ano…
            $this->assertNotSame('decided', $reading['overall']['current']['origin']);
            // …que continua inteira na leitura anual, onde vem identificada.
            $this->assertSame((int) $other->id, (int) $student['continuous']['decision']['final']['scale_level_id']);
        });
    }

    // ------------------------------------------------------------------ ajuda

    #[Test]
    public function the_continuity_article_is_found_by_semester_and_by_final_classification(): void
    {
        $center = app(HelpCenter::class);

        foreach (['semestre', 'classificação final', 'classificacao final', 'desempenho acumulado', 'avaliação contínua'] as $query) {
            $this->assertContains(
                'assessment.continuity',
                $center->search($query)->map(fn ($article) => $article->id)->all(),
                "A pesquisa «{$query}» não encontra o artigo.",
            );
        }

        $this->assertContains('assessment.continuity', $center->forContext('results.show')->map(fn ($a) => $a->id)->all());
    }

    // ------------------------------------------------------------------ apoio

    /**
     * @return array<string, mixed>
     */
    private function props(string $url): array
    {
        $response = $this->actingAs($this->teacher)->get($url);
        $response->assertOk();

        /** @var array{props: array<string, mixed>} $page */
        $page = $response->viewData('page');

        return $page['props'];
    }

    private function selectedPeriod(string $url): ?string
    {
        $props = $this->props($url);

        if (isset($props['periods'])) {
            foreach ($props['periods'] as $period) {
                if ($period['selected'] === true) {
                    return $period['ulid'];
                }
            }

            return null;
        }

        return $props['sheet']['periods'][0]['ulid'] ?? ($props['selectedPeriod']['ulid'] ?? null);
    }

    /**
     * Nomes dos alunos cuja proposta guardada é assinalada como desatualizada.
     *
     * @return list<string>
     */
    private function stale(string $url, bool $insideClassification): array
    {
        $names = [];

        foreach ($this->props($url)['rows'] as $row) {
            $flag = $insideClassification
                ? ($row['classification']['proposal_is_stale'] ?? false)
                : ($row['proposal_is_stale'] ?? false);

            if ($flag === true) {
                $names[] = $row['name'];
            }
        }

        sort($names);

        return $names;
    }

    /**
     * @return array{string, string, string} class ulid, 1.º e 2.º período
     */
    private function context(): array
    {
        return $this->asTenant(function (): array {
            $class = $this->schoolClass();

            return [$class->ulid, $this->period($class, 1)->ulid, $this->period($class, 2)->ulid];
        });
    }

    private function schoolClass(): SchoolClass
    {
        return SchoolClass::where('label', '7.º A')->firstOrFail();
    }

    private function period(SchoolClass $class, int $sequence): AcademicPeriod
    {
        return $class->academicYear->periods()->where('sequence', $sequence)->firstOrFail();
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }
}
