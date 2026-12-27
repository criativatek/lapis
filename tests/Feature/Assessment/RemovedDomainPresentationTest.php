<?php

namespace Tests\Feature\Assessment;

use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\AssessmentProfileVersion;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\Domain;
use App\Models\Instrument;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\BuildClassElements;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\ConfirmClassification;
use App\Services\Assessment\MigrateClassProfile;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Assessment\ProposeClassifications;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Domínios removidos (9.6): as pontuações dadas a um domínio que uma versão
 * posterior do perfil deixou de ter ficam guardadas e apresentam-se no contexto
 * da versão em que foram registadas. Não regressam ao cálculo atual, e o que já
 * está consolidado nunca se recalcula.
 */
class RemovedDomainPresentationTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        // O relógio ANTES de qualquer dado.
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    private function demoClass(): SchoolClass
    {
        return $this->inTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    private function period(): AcademicPeriod
    {
        return $this->inTenant(fn (): AcademicPeriod => $this->demoClass()->academicYear->periods()->where('sequence', 1)->firstOrFail());
    }

    /** A versão 2 do perfil, SEM o domínio «Gramática» (que as pontuações da demonstração usam). */
    private function versionWithoutGrammar(): AssessmentProfileVersion
    {
        return $this->inTenant(function (): AssessmentProfileVersion {
            $class = $this->demoClass();
            $profile = $class->profileVersion->profile;

            app(ProfileBuilder::class)->update(
                $profile,
                ['subject_id' => $profile->subject_id, 'name' => $profile->name, 'description' => $profile->description],
                $profile->currentVersion->scale_id,
                [
                    ['name' => 'Oralidade', 'weight' => 20],
                    ['name' => 'Leitura', 'weight' => 30],
                    ['name' => 'Escrita', 'weight' => 30],
                    ['name' => 'Educação Literária', 'weight' => 20],
                ],
                $profile->gradeLevels->pluck('grade_level')->all(),
            );

            return app(ActivateProfileVersion::class)->activate($profile->refresh()->draftVersion(), $this->teacher);
        });
    }

    private function migrateTo(AssessmentProfileVersion $version): void
    {
        $this->inTenant(fn () => app(MigrateClassProfile::class)->migrate(
            SchoolClass::whereKey($this->demoClass()->id)->firstOrFail(),
            $version,
            'A turma passa a usar a versão sem o domínio Gramática.',
            $this->teacher,
        ));
    }

    private function grammarId(): int
    {
        return $this->inTenant(fn (): int => Domain::where('code', 'GRAMATICA')->firstOrFail()->id);
    }

    /** @return array<int, array<string, mixed>> */
    private function momentRows(): array
    {
        return DB::table('assessment_moments')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
    }

    private function saveMoment(): void
    {
        $class = $this->demoClass();
        $period = $this->period();

        $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}/guardar", [
            'moment_label' => $this->inTenant(fn (): string => app(CaptureEvaluationSheet::class)->suggestedLabel($period)),
            'effective_at' => $period->starts_on->copy()->addDays(30)->toDateString(),
            'scope' => 'period',
        ])->assertSessionHasNoErrors();
    }

    #[Test]
    public function the_scores_of_a_removed_domain_stay_stored_and_are_shown_with_the_version_context(): void
    {
        $scoresBefore = $this->inTenant(fn (): array => StudentItemScore::query()->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertNotEmpty($scoresBefore);

        $this->migrateTo($this->versionWithoutGrammar());

        // (a) As pontuações continuam na base de dados, exatamente como estavam.
        $this->assertSame(
            $scoresBefore,
            $this->inTenant(fn (): array => StudentItemScore::query()->orderBy('id')->get()->map->getAttributes()->all()),
        );

        // ... e vêem-se, ditas no contexto da versão em que foram registadas.
        $elements = $this->inTenant(function (): array {
            $class = $this->demoClass();

            return app(BuildClassElements::class)->for($class, $class->academicYear->periods()->get())['elements'];
        });

        $domains = collect($elements)->firstWhere('title', 'Teste de Compreensão Leitora')['domains'];
        $names = collect($domains)->pluck('name')->all();

        $this->assertContains('Gramática — versão 1 do perfil; fora do cálculo do período', $names);
        $this->assertNotContains('(domínio removido)', $names);
        $this->assertTrue(collect($domains)->firstWhere('domain_id', $this->grammarId())['outside_calculation']);
        $this->assertArrayNotHasKey('outside_calculation', collect($domains)->firstWhere('name', 'Leitura'));
    }

    #[Test]
    public function the_student_element_row_presents_what_was_recorded_under_the_removed_domain_without_touching_the_current_result(): void
    {
        $build = fn (): array => $this->inTenant(function (): array {
            $class = $this->demoClass()->refresh();

            return app(BuildClassElements::class)->for($class, $class->academicYear->periods()->get());
        });
        $instrumentId = $this->inTenant(fn (): int => Instrument::where('title', 'Teste de Compreensão Leitora')->firstOrFail()->id);

        $before = $build();
        $this->migrateTo($this->versionWithoutGrammar());
        $after = $build();
        $grammarId = $this->grammarId();

        $presented = 0;

        foreach ($after['by_student'] as $enrollmentId => $rows) {
            $row = collect($rows)->firstWhere('instrument_id', $instrumentId);
            $rowBefore = collect($before['by_student'][$enrollmentId])->firstWhere('instrument_id', $instrumentId);

            // Só os domínios retirados trazem a marca; um elemento sem eles fica como era.
            foreach ($rows as $other) {
                if ($other['instrument_id'] !== $instrumentId) {
                    $this->assertArrayNotHasKey('removed_domains', $other);
                }
            }

            $this->assertArrayHasKey('removed_domains', $row);
            $reading = collect($row['removed_domains'])->firstWhere('domain_id', $grammarId);
            $this->assertNotNull($reading);
            $this->assertSame('Gramática — versão 1 do perfil; fora do cálculo do período', $reading['name']);

            $this->assertSame($rowBefore['applicable'], $row['applicable']);

            if ($reading['points_possible'] !== '0.0000') {
                $presented++;
                $this->assertNotNull($reading['normalized_value']);
                // Percentagem = pontos obtidos / possíveis, exata.
                $this->assertEqualsWithDelta(
                    (float) $reading['points_earned'] / (float) $reading['points_possible'] * 100,
                    (float) $reading['normalized_value'],
                    0.001,
                );
            }

            // O resultado atual NÃO inclui o domínio retirado: o nível é o da versão em vigor.
            $this->assertArrayNotHasKey('removed_domains', $rowBefore);
        }

        $this->assertGreaterThan(0, $presented, 'pelo menos um aluno tem pontos registados no domínio retirado');
    }

    #[Test]
    public function the_instrument_page_says_the_domain_is_outside_the_current_calculation(): void
    {
        $this->migrateTo($this->versionWithoutGrammar());
        $instrument = $this->inTenant(fn (): Instrument => Instrument::where('title', 'Teste de Compreensão Leitora')->firstOrFail());

        $this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}")
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $notes = collect($page->toArray()['props']['items'])
                    ->flatMap(fn (array $item): array => $item['domains'])
                    ->pluck('context_note', 'name');

                $this->assertSame('versão 1 do perfil; fora do cálculo do período', $notes['Gramática']);
                $this->assertNull($notes['Leitura']);
            });
    }

    #[Test]
    public function the_instrument_edit_form_keeps_the_removed_domain_choosable_with_its_context(): void
    {
        $instrument = $this->inTenant(fn (): Instrument => Instrument::where('title', 'Teste de Compreensão Leitora')->firstOrFail());

        // Antes de a turma mudar de versão, nenhum domínio é «fora do cálculo».
        $this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}/edit")->assertOk()->assertInertia(
            fn (Assert $page) => $page->where('domains', fn ($domains) => ! collect($domains)->pluck('label')->contains(fn (string $label): bool => str_contains($label, 'fora do cálculo do período'))),
        );

        $this->migrateTo($this->versionWithoutGrammar());

        $this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}/edit")->assertOk()->assertInertia(
            fn (Assert $page) => $page->where('domains', fn ($domains) => collect($domains)->pluck('label')->contains('Gramática — versão 1 do perfil; fora do cálculo do período')),
        );
    }

    #[Test]
    public function the_current_results_exclude_the_removed_domain(): void
    {
        $period = $this->period();
        $grammarId = $this->grammarId();

        $before = $this->inTenant(fn (): array => collect(app(ClassResultsCalculator::class)->forPeriod($this->demoClass(), $period))
            ->flatMap(fn (array $row) => collect($row['outcome']->domains)->pluck('domainId'))->unique()->values()->all());
        $this->assertContains($grammarId, $before);

        $this->migrateTo($this->versionWithoutGrammar());

        $after = $this->inTenant(fn (): array => collect(app(ClassResultsCalculator::class)->forPeriod($this->demoClass()->refresh(), $period))
            ->flatMap(fn (array $row) => collect($row['outcome']->domains)->pluck('domainId'))->unique()->values()->all());

        $this->assertNotContains($grammarId, $after);
    }

    #[Test]
    public function a_consolidated_moment_and_a_confirmed_classification_are_byte_identical_after_the_move(): void
    {
        $period = $this->period();

        // Uma classificação confirmada ANTES de a turma mudar de versão.
        $this->inTenant(function () use ($period): void {
            $class = $this->demoClass();
            app(ProposeClassifications::class)->forPeriod($class, $period);
            $classification = Classification::query()
                ->where('academic_period_id', $period->id)
                ->where('scope', ClassificationScope::Period)
                ->firstOrFail();
            app(ConfirmClassification::class)->confirm($classification, $this->teacher, $classification->proposed_scale_level_id);
        });

        $this->saveMoment();

        $momentsBefore = $this->momentRows();
        $classificationsBefore = $this->inTenant(fn (): array => Classification::query()->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertNotEmpty($momentsBefore);
        $this->assertNotNull($momentsBefore[0]['basis_hash']);

        $this->migrateTo($this->versionWithoutGrammar());

        // (c) O momento consolidado — a fundamentação e o hash incluídos — não mudou um byte.
        $momentsAfter = $this->momentRows();
        $this->assertSame(json_encode($momentsBefore), json_encode($momentsAfter));
        $this->assertSame($momentsBefore[0]['basis_hash'], $momentsAfter[0]['basis_hash']);
        $this->assertSame(1, AssessmentMoment::withoutGlobalScopes()->count());

        // (d) Nada recalcula o que já estava decidido: a classificação confirmada é a mesma.
        $classificationsAfter = $this->inTenant(fn (): array => Classification::query()->orderBy('id')->get()->map->getAttributes()->all());
        $confirmedBefore = collect($classificationsBefore)->firstWhere('status', 'confirmed');
        $confirmedAfter = collect($classificationsAfter)->firstWhere('id', $confirmedBefore['id']);

        $this->assertSame(json_encode($confirmedBefore), json_encode($confirmedAfter));
    }
}
