<?php

namespace Tests\Feature\Assessment\Moments;

use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\EvaluationSheetExport;
use App\Models\InterimAssessment;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Support\Hashing\CanonicalPayload;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Comparar a evolução entre momentos consolidados (issue #199, pontos 6 e 8) — só
 * leitura do que ficou guardado.
 *
 * Os mundos constroem-se pelos serviços reais (guardar a pauta, guardar uma
 * avaliação intercalar, retificar, anular). Para controlar valores e fatores com
 * exatidão, o conteúdo e a fundamentação reescrevem-se depois por SQL — a única
 * forma de simular momentos restaurados, antigos ou adulterados.
 *
 * O relógio fixa-se ANTES de qualquer dado.
 */
class CompareAssessmentMomentsTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected User $colleague;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio ANTES de qualquer dado: os dados nascem na data do teste,
        // seja qual for o dia em que a suite corre.
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test', 'name' => 'Ana Martins']);
        $this->colleague = User::factory()->create(['email' => 'rui.pinto@lapis.test', 'name' => 'Rui Pinto']);
        $this->seed(DemoDataSeeder::class);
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

    /** @return array{SchoolClass, AcademicPeriod} */
    private function context(): array
    {
        return $this->asTenant(function (): array {
            $schoolClass = SchoolClass::where('label', '7.º A')->firstOrFail();

            return [$schoolClass, $schoolClass->academicYear->periods()->where('sequence', 1)->firstOrFail()];
        });
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession(['organization_id' => $this->teacher->personalOrganization()->id]);
    }

    private function saveSheet(string $title, string $date): AssessmentMoment
    {
        [$class, $period] = $this->context();

        $this->as($this->teacher)->post("/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}/guardar", [
            'moment_label' => $title,
            'effective_at' => $date,
            'scope' => 'accumulated',
        ])->assertSessionHasNoErrors()->assertRedirect();

        return $this->latestMoment();
    }

    private function saveInterim(string $name, string $date): AssessmentMoment
    {
        [$class, $period] = $this->context();

        $this->as($this->teacher)->post("/classes/{$class->ulid}/avaliacoes-intercalares", [
            'academic_period_id' => $period->id,
            'reference_date' => $date,
            'name' => $name,
        ])->assertSessionHasNoErrors()->assertRedirect();

        return $this->latestMoment();
    }

    private function latestMoment(): AssessmentMoment
    {
        return $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->orderByDesc('id')->firstOrFail());
    }

    /** @return array{AssessmentMoment, AssessmentMoment} */
    private function pair(): array
    {
        $first = $this->saveSheet('Momento A', '2026-10-15');
        $second = $this->saveSheet('Momento B', '2026-12-01');

        return [$first, $second];
    }

    /**
     * Reescreve o conteúdo de uma leitura de um momento, por SQL, e (por omissão)
     * volta a selar o hash — o que simula um momento antigo ou restaurado. Sem
     * selar, simula um conteúdo adulterado.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutate
     */
    private function rewrite(AssessmentMoment $moment, callable $mutate, string $reading = 'accumulated', bool $reseal = true): void
    {
        $this->asTenant(function () use ($moment, $mutate, $reading, $reseal): void {
            $moment = AssessmentMoment::query()->findOrFail($moment->id);
            $sheet = EvaluationSheetExport::query()->findOrFail($reading === 'period' ? $moment->period_sheet_id : $moment->accumulated_sheet_id);
            $payload = $mutate($sheet->payload);

            DB::table('evaluation_sheet_exports')->where('id', $sheet->id)->update([
                'payload' => json_encode($payload),
                'payload_hash' => $reseal ? CanonicalPayload::hash($payload) : $sheet->payload_hash,
            ]);
        });
    }

    /** Dá o mesmo resultado global e o mesmo resultado por domínio a todos os alunos de um momento. */
    private function setValues(AssessmentMoment $moment, string $overall, string $domain): void
    {
        $this->rewrite($moment, function (array $payload) use ($overall, $domain): array {
            foreach ($payload['students'] as &$student) {
                $student['overall']['normalized_value'] = $overall;

                foreach ($student['domains'] as &$cell) {
                    $cell['normalized_value'] = $domain;
                }
            }

            return $payload;
        });
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $mutate */
    private function rewriteBasis(AssessmentMoment $moment, callable $mutate): void
    {
        $this->asTenant(function () use ($moment, $mutate): void {
            $basis = $mutate(AssessmentMoment::query()->findOrFail($moment->id)->basis);

            DB::table('assessment_moments')->where('id', $moment->id)->update(['basis' => json_encode($basis)]);
        });
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function compare(array $query = [], ?User $as = null): TestResponse
    {
        [$class] = $this->context();
        $url = "/classes/{$class->ulid}/pauta-avaliacao/historico/comparar".($query === [] ? '' : '?'.http_build_query($query));

        return $this->as($as ?? $this->teacher)->get($url);
    }

    /** @return array<string, mixed> */
    private function comparison(array $query = []): array
    {
        $response = $this->compare($query);
        $response->assertOk();

        return $response->viewData('page')['props']['comparison'];
    }

    // ------------------------------------------------------------ o que se lê

    #[Test]
    public function only_the_moments_in_force_are_compared(): void
    {
        $a = $this->saveSheet('Momento A', '2026-10-15');
        $b = $this->saveSheet('Momento B', '2026-11-10');
        $this->saveSheet('Momento C', '2026-12-01');
        [$class] = $this->context();
        $this->asTenant(fn (): int => StudentItemScore::query()->where('result_state', 'assessed')->orderBy('id')->firstOrFail()->update(['points_earned' => 1]));

        // A é retificado (a v1 fica substituída) e B é anulado.
        $this->as($this->teacher)->post("/classes/{$class->ulid}/momentos/{$a->ulid}/retificar", ['reason' => 'Corrigi um lançamento.'])->assertSessionHasNoErrors();
        $this->as($this->teacher)->post("/classes/{$class->ulid}/momentos/{$b->ulid}/anular", ['reason' => 'Guardado por engano.'])->assertSessionHasNoErrors();

        $comparison = $this->comparison();

        $this->assertEqualsCanonicalizing(['Momento A', 'Momento C'], array_column($comparison['moments'], 'title'));
        $this->assertNotContains($a->ulid, array_column($comparison['moments'], 'ulid'));
        $this->assertNotContains($b->ulid, array_column($comparison['available'], 'ulid'));
        $this->assertCount(2, $comparison['available']);
        // A versão em vigor de A é a 2.
        $this->assertSame([2], array_values(array_unique(array_column(array_filter($comparison['moments'], fn (array $m): bool => $m['title'] === 'Momento A'), 'version'))));
    }

    #[Test]
    public function the_comparison_reads_only_what_was_frozen(): void
    {
        $this->pair();
        $before = $this->comparison();

        // Tudo o que é vivo muda: uma nota, o nome do aluno, o do período, o de um domínio e o de um nível da escala.
        [$class, $period] = $this->context();
        $this->asTenant(function () use ($class, $period): void {
            StudentItemScore::query()->where('result_state', 'assessed')->orderBy('id')->firstOrFail()->update(['points_earned' => 1]);
            $period->update(['label' => 'Período renomeado']);
            $identity = Enrollment::query()->where('class_id', $class->id)->firstOrFail()->student->identity;
            $identity->update(['display_name' => 'Nome Novo']);
            Domain::query()->orderBy('id')->firstOrFail()->update(['name' => 'Domínio renomeado']);
            $class->profileVersion->scale->levels()->orderBy('sequence')->firstOrFail()->update(['label' => 'Nível renomeado']);
        });

        $this->assertEquals($before, $this->comparison());
        $this->assertStringNotContainsString('Nome Novo', json_encode($this->comparison()));
    }

    #[Test]
    public function the_reading_chooses_the_accumulated_or_the_period_sheet(): void
    {
        [$a] = $this->pair();
        // Só a leitura acumulada de A diz 33.
        $this->rewrite($a, function (array $payload): array {
            foreach ($payload['students'] as &$student) {
                $student['overall']['normalized_value'] = '33';
            }

            return $payload;
        });

        $accumulated = $this->comparison();
        $period = $this->comparison(['leitura' => 'period']);

        $this->assertSame('accumulated', $accumulated['reading']);
        $this->assertSame('period', $period['reading']);
        $this->assertSame('33.0', $accumulated['class'][0]['mean']);
        $this->assertNotSame('33.0', $period['class'][0]['mean']);
        $this->assertSame('Leitura acumulada do ano', $accumulated['moments'][0]['reading_label']);
        $this->assertSame('Leitura circunscrita ao período', $period['moments'][0]['reading_label']);
    }

    // ----------------------------------------------------------- comparabilidade

    #[Test]
    public function a_comparable_pair_has_a_variation_for_the_class_the_domains_and_each_student(): void
    {
        [$a, $b] = $this->pair();
        $this->setValues($a, '50', '40');
        $this->setValues($b, '60.4', '70');

        $comparison = $this->comparison();

        $this->assertSame('comparable', $comparison['moments'][1]['comparability']['status']);
        $this->assertSame([], $comparison['moments'][1]['comparability']['factors']);
        $this->assertNull($comparison['moments'][0]['comparability']);
        $this->assertSame('50.0', $comparison['class'][0]['mean']);
        $this->assertSame('60.4', $comparison['class'][1]['mean']);
        $this->assertSame([null, '10.4'], $comparison['class_variations']);

        foreach ($comparison['domains'] as $domain) {
            $this->assertSame([null, '30.0'], $domain['variations']);
        }

        foreach ($comparison['students'] as $student) {
            $this->assertSame([null, '10.4'], $student['variations']);
            $this->assertNotNull($student['enrollment_ulid']);
        }
    }

    #[Test]
    public function different_criteria_mark_the_pair_and_no_variation_is_computed(): void
    {
        [$a, $b] = $this->pair();
        $this->setValues($a, '50', '40');
        $this->setValues($b, '60', '70');

        $this->rewriteBasis($b, function (array $basis): array {
            $basis['profile']['version_number'] = 99;
            $basis['profile']['rounding_scale'] = 3;
            $basis['profile']['period_weights'] = [['academic_period_id' => 1, 'period_label' => 'x', 'is_cumulative' => false, 'period_weight_percent' => '10', 'contributes_to_accumulated' => true]];

            return $basis;
        });
        // A escala e as ponderações dos domínios diferentes no conteúdo congelado.
        $this->rewrite($b, function (array $payload): array {
            $payload['scale']['levels'][0]['label'] = 'Outro nome';
            $payload['domains'][0]['weight_percent'] = '99';

            return $payload;
        });

        $comparison = $this->comparison();
        $pair = $comparison['moments'][1]['comparability'];

        $this->assertSame('not_comparable', $pair['status']);
        $this->assertEqualsCanonicalizing(
            ['profile_version', 'scale', 'rounding', 'period_weights', 'domain_weights'],
            array_column($pair['factors'], 'code'),
        );
        $this->assertContains('versão do perfil de avaliação', array_column($pair['factors'], 'label'));
        // Lado a lado, sem variação nem tendência.
        $this->assertSame('50.0', $comparison['class'][0]['mean']);
        $this->assertSame('60.0', $comparison['class'][1]['mean']);
        $this->assertSame([null, null], $comparison['class_variations']);

        foreach ($comparison['domains'] as $domain) {
            $this->assertSame([null, null], $domain['variations']);
        }

        foreach ($comparison['students'] as $student) {
            $this->assertSame([null, null], $student['variations']);
        }
    }

    #[Test]
    public function a_basis_that_was_not_recorded_makes_comparability_unknown(): void
    {
        [$a, $b] = $this->pair();
        $this->setValues($a, '50', '40');
        $this->setValues($b, '60', '70');
        $this->rewriteBasis($a, function (array $basis): array {
            $basis['profile'] = null;

            return $basis;
        });

        $comparison = $this->comparison();
        $pair = $comparison['moments'][1]['comparability'];

        $this->assertSame('unknown', $pair['status']);
        $this->assertSame(['basis_unrecorded'], array_column($pair['factors'], 'code'));
        $this->assertSame('fundamentação não registada', $pair['factors'][0]['label']);
        $this->assertSame([null, null], $comparison['class_variations']);
    }

    #[Test]
    public function a_domain_that_exists_in_one_moment_only_appears_only_there(): void
    {
        [$a, $b] = $this->pair();
        $removed = null;

        $this->rewrite($a, function (array $payload) use (&$removed): array {
            $removed = (int) array_pop($payload['domains'])['domain_id'];

            foreach ($payload['students'] as &$student) {
                $student['domains'] = array_values(array_filter($student['domains'], fn (array $cell): bool => (int) $cell['domain_id'] !== $removed));
            }

            return $payload;
        });

        $comparison = $this->comparison();
        $row = collect($comparison['domains'])->firstWhere('domain_id', $removed);

        $this->assertNull($row['cells'][0]);
        $this->assertNotNull($row['cells'][1]);
        $this->assertSame([null, null], $row['variations']);
        $this->assertContains('domains', array_column($comparison['moments'][1]['comparability']['factors'], 'code'));
        $this->assertSame('not_comparable', $comparison['moments'][1]['comparability']['status']);
    }

    #[Test]
    public function a_student_who_appears_in_one_moment_only_has_no_variation(): void
    {
        [$a, $b] = $this->pair();
        $this->setValues($a, '50', '40');
        $this->setValues($b, '60', '70');
        $leaver = null;

        $this->rewrite($a, function (array $payload) use (&$leaver): array {
            $leaver = (int) array_pop($payload['students'])['enrollment_id'];

            return $payload;
        });

        $comparison = $this->comparison();
        $ulid = $this->asTenant(fn (): string => Enrollment::query()->findOrFail($leaver)->ulid);
        $row = collect($comparison['students'])->firstWhere('enrollment_ulid', $ulid);

        $this->assertNull($row['cells'][0]);
        $this->assertNotNull($row['cells'][1]);
        $this->assertSame([null, null], $row['variations']);
        $this->assertNotNull(collect($comparison['students'])->first(fn (array $student): bool => $student['variations'][1] === '10.0'));
    }

    // --------------------------------------------------------------- intercalares

    #[Test]
    public function an_interim_snapshot_enters_with_its_per_student_results(): void
    {
        $this->saveSheet('Momento A', '2026-10-15');
        $this->saveInterim('Intercalar de novembro', '2026-11-15');

        $accumulated = $this->comparison();
        $interim = collect($accumulated['moments'])->firstWhere('is_interim', true);

        $this->assertSame('Intercalar', $interim['kind_label']);
        $this->assertTrue($interim['has_individual_data']);
        $this->assertSame('comparable', $interim['comparability']['status']);
        $this->assertNotEmpty($accumulated['students']);
        $this->assertIsArray($accumulated['class'][1]['distribution']);

        // Na leitura circunscrita ao período, o nível da fotografia não vale: sem distribuição.
        $period = $this->comparison(['leitura' => 'period']);
        $this->assertNull($period['class'][1]['distribution']);
        $this->assertTrue(collect($period['students'])->every(fn (array $student): bool => $student['cells'][1]['level'] === null));
        $this->assertNotNull($period['class'][1]['mean']);
    }

    #[Test]
    public function an_interim_snapshot_without_students_is_marked_without_individual_data(): void
    {
        $this->saveSheet('Momento A', '2026-10-15');
        $interim = $this->saveInterim('Intercalar de novembro', '2026-11-15');

        $this->asTenant(function () use ($interim): void {
            $row = InterimAssessment::query()->findOrFail($interim->interim_assessment_id);
            $snapshot = $row->snapshot;
            $snapshot['students'] = [];
            DB::table('interim_assessments')->where('id', $row->id)->update([
                'snapshot' => json_encode($snapshot),
                'snapshot_hash' => CanonicalPayload::hash($snapshot),
            ]);
        });

        $comparison = $this->comparison();
        $header = collect($comparison['moments'])->firstWhere('is_interim', true);

        $this->assertFalse($header['has_individual_data']);
        $this->assertSame(0, $comparison['class'][1]['evaluated']);
        $this->assertNull($comparison['class'][1]['mean']);
    }

    // ------------------------------------------------------------ integridade

    #[Test]
    public function tampered_content_is_left_out_and_flagged_and_never_shown(): void
    {
        [$a, $b] = $this->pair();
        $third = $this->saveSheet('Momento C', '2026-12-10');

        $this->rewrite($b, function (array $payload): array {
            $payload['students'][0]['name'] = 'NOME ADULTERADO';

            return $payload;
        }, reseal: false);

        $response = $this->compare();
        $response->assertOk();
        $comparison = $response->viewData('page')['props']['comparison'];

        $this->assertSame([$a->ulid, $third->ulid], array_column($comparison['moments'], 'ulid'));
        $this->assertSame([$b->ulid], array_column($comparison['excluded'], 'ulid'));
        $this->assertSame('integrity', $comparison['excluded'][0]['reason']);
        $this->assertStringNotContainsString('NOME ADULTERADO', json_encode($comparison));
    }

    // ------------------------------------------------------- seleção e fronteiras

    #[Test]
    public function the_selection_limits_the_moments_and_fewer_than_two_say_so(): void
    {
        [$a, $b] = $this->pair();

        $one = $this->comparison(['momentos' => [$a->ulid]]);
        $this->assertCount(1, $one['moments']);
        $this->assertFalse($one['enough']);
        // O seletor continua a oferecer todos os momentos em vigor.
        $this->assertCount(2, $one['available']);

        $both = $this->comparison(['momentos' => [$b->ulid, $a->ulid]]);
        $this->assertTrue($both['enough']);
        // Sempre por ordem cronológica, e não pela da seleção.
        $this->assertSame(['Momento A', 'Momento B'], array_column($both['moments'], 'title'));
    }

    #[Test]
    public function without_any_moment_the_page_is_empty_but_open(): void
    {
        $comparison = $this->comparison();

        $this->assertSame([], $comparison['moments']);
        $this->assertSame([], $comparison['available']);
        $this->assertFalse($comparison['enough']);
    }

    #[Test]
    public function a_moment_of_another_class_is_ignored_and_a_student_of_another_class_is_a_404(): void
    {
        [$a] = $this->pair();
        [$class] = $this->context();

        [$otherClass, $foreignMoment, $foreignEnrollment] = $this->asTenant(function () use ($class, $a): array {
            $other = SchoolClass::query()->findOrFail($class->id)->replicate();
            $other->label = '7.º B';
            $other->save();

            $moment = AssessmentMoment::query()->findOrFail($a->id)->replicate(['ulid']);
            $moment->class_id = $other->id;
            $moment->label = 'Momento da outra turma';
            $moment->save();

            $enrollment = Enrollment::query()->where('class_id', $class->id)->firstOrFail()->replicate(['ulid']);
            $enrollment->class_id = $other->id;
            $enrollment->save();

            return [$other, $moment, $enrollment];
        });

        $comparison = $this->comparison(['momentos' => [$a->ulid, $foreignMoment->ulid]]);
        $this->assertSame(['Momento A'], array_column($comparison['moments'], 'title'));
        $this->assertNotContains($foreignMoment->ulid, array_column($comparison['available'], 'ulid'));

        $this->compare(['aluno' => $foreignEnrollment->ulid])->assertNotFound();
        $this->assertNotSame($class->id, $otherClass->id);
    }

    #[Test]
    public function the_individual_view_carries_the_student_with_every_domain(): void
    {
        [$a, $b] = $this->pair();
        $this->setValues($a, '50', '40');
        $this->setValues($b, '60', '70');
        [$class] = $this->context();
        $ulid = $this->asTenant(fn (): string => Enrollment::query()->where('class_id', $class->id)->orderBy('id')->firstOrFail()->ulid);

        $comparison = $this->comparison(['aluno' => $ulid]);
        $focus = $comparison['focus'];

        $this->assertSame($ulid, $focus['enrollment_ulid']);
        $this->assertSame([null, '10.0'], $focus['variations']);
        $this->assertCount(count($comparison['domains']), $focus['domain_cells']);
        $this->assertSame('40', $focus['domain_cells'][0][0]['value']);
        $this->assertSame([null, '30.0'], $focus['domain_variations'][0]);
    }

    #[Test]
    public function without_a_student_there_is_no_individual_block(): void
    {
        $this->pair();

        $this->assertNull($this->comparison()['focus']);
    }

    // ------------------------------------------------------------ autorização

    #[Test]
    public function only_who_may_view_the_class_can_open_the_comparison(): void
    {
        $this->pair();
        $this->teacher->personalOrganization()->members()->attach($this->colleague, ['joined_at' => now()]);

        $this->compare(as: $this->colleague)->assertForbidden();

        [$class] = $this->context();
        $this->asTenant(fn () => $class->teachers()->attach($this->colleague, ['role' => 'co_teacher']));
        $this->compare(as: $this->colleague)->assertOk();

        auth()->logout();
        $this->get("/classes/{$class->ulid}/pauta-avaliacao/historico/comparar")->assertRedirect();
    }

    #[Test]
    public function the_parameters_are_validated(): void
    {
        $this->pair();

        $this->compare(['leitura' => 'tudo'])->assertSessionHasErrors('leitura');
        $this->compare(['momentos' => ['curto']])->assertSessionHasErrors('momentos.0');
    }

    #[Test]
    public function the_comparison_writes_nothing(): void
    {
        $this->pair();
        $moments = $this->asTenant(fn (): int => AssessmentMoment::query()->count());
        $sheets = $this->asTenant(fn (): int => EvaluationSheetExport::query()->count());
        $events = DB::table('audit_events')->count();

        $this->comparison();

        $this->assertSame($moments, $this->asTenant(fn (): int => AssessmentMoment::query()->count()));
        $this->assertSame($sheets, $this->asTenant(fn (): int => EvaluationSheetExport::query()->count()));
        $this->assertSame($events, DB::table('audit_events')->count());
    }
}
