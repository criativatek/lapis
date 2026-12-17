<?php

namespace Tests\Feature\Assessment\Advanced;

use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Assessment\Advanced\AdvancedAnalyticsUnavailable;
use App\Services\Assessment\Advanced\BuildAssessmentTimeline;
use App\Services\Assessment\Advanced\BuildClassStrengths;
use App\Services\Assessment\Advanced\BuildClassTrends;
use App\Services\Assessment\Advanced\ClassDomainStudentReading;
use App\Services\Assessment\Advanced\TimelineCriteria;
use App\Services\Assessment\ProposeClassifications;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * E17, P1 — os alunos de um domínio num momento, um a um, e os critérios com que se podem selecionar.
 *
 * Duas famílias. A turma REAL da demo defende que o serviço diz o mesmo que `BuildClassStrengths` e
 * `BuildClassTrends` (paridade) e que custa zero consultas. A linha temporal SINTÉTICA, escrita à
 * mão, defende a regra de cada critério: sem linha negativa só a escolha livre se aplica, quem não
 * tem dados nunca é zero, e a persistência é a de duas leituras seguidas.
 */
class ClassDomainStudentReadingTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio acerta-se ANTES de criar os dados (senão ficam no futuro do relógio do teste).
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->subscribe('pro');

        $this->asTenant(function (): void {
            $class = $this->class();
            foreach ($class->academicYear->periods()->orderBy('sequence')->get() as $period) {
                app(ProposeClassifications::class)->forPeriod($class, $period);
            }
        });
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

    private function subscribe(string $plan, SubscriptionStatus $status = SubscriptionStatus::Active): void
    {
        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->teacher->personalOrganization()->id],
            ['plan_id' => Plan::where('key', $plan)->firstOrFail()->id, 'status' => $status, 'starts_at' => Carbon::parse('2026-01-01 00:00:00'), 'ends_at' => null],
        );
        app(Entitlements::class)->flush();
    }

    private function class(): SchoolClass
    {
        return SchoolClass::where('label', '7.º A')->with('profileVersion')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function timeline(): array
    {
        return $this->asTenant(fn (): array => app(BuildAssessmentTimeline::class)->for($this->class()));
    }

    /**
     * @param  array<string, mixed>  $timeline
     * @return array<string, mixed>
     */
    private function reading(array $timeline, string $point, ?string $domain = null): array
    {
        return $this->asTenant(fn (): array => app(ClassDomainStudentReading::class)->for($timeline, $point, $domain));
    }

    // ================================================================= paridade com a Análise

    #[Test]
    public function the_counts_per_domain_are_the_same_the_strengths_and_the_trends_give(): void
    {
        $timeline = $this->timeline();
        $latest = collect($timeline['points'])->filter(fn (array $point): bool => $point['has_results'])->last();
        $this->assertNotNull($latest, 'a turma da demo tem resultados');

        $strengths = $this->asTenant(fn (): array => app(BuildClassStrengths::class)->for($timeline, $latest['key']));
        $trends = $this->asTenant(fn (): array => app(BuildClassTrends::class)->for($timeline));
        $this->assertSame('ready', $strengths['state']);

        foreach ($strengths['domains'] as $index => $row) {
            $reading = $this->reading($timeline, $latest['key'], $row['ulid']);

            $this->assertSame('ready', $reading['state']);
            $this->assertSame($strengths['negative_line']['known'], $reading['negative_line']['known']);
            $this->assertSame($row['students']['of'], $reading['denominator']);
            $this->assertSame($row['students']['with_value'], $reading['with_value']);

            if ($row['below_positive'] !== null) {
                $this->assertTrue($reading['criteria']['below_positive']['eligible']);
                $this->assertSame($row['below_positive']['count'], $reading['criteria']['below_positive']['count'], "«{$row['name']}»: abaixo do nível positivo");
                $this->assertSame($row['below_positive']['of'], $reading['criteria']['below_positive']['of']);
                $this->assertSame(
                    $row['below_positive']['of'] - $row['below_positive']['count'],
                    $reading['criteria']['at_or_above_positive']['count'],
                );
            }

            if ($trends['state'] === 'ready' && $trends['availability']['persistence'] && $trends['reference']['key'] === $latest['key']) {
                $this->assertSame(
                    $trends['counts']['domains'][$index]['persistent']['yes'],
                    $reading['criteria']['persistent_below_positive']['count'],
                    "«{$row['name']}»: abaixo do nível positivo em momentos seguidos",
                );
            }
        }

        // O resultado global, também.
        $overall = $this->reading($timeline, $latest['key']);
        $this->assertNull($overall['domain']);
        $this->assertSame($strengths['result']['below_positive']['count'], $overall['criteria']['below_positive']['count']);
    }

    #[Test]
    public function the_reading_costs_no_queries_and_names_students_only_by_enrollment_ulid(): void
    {
        $timeline = $this->timeline();
        $point = collect($timeline['points'])->filter(fn (array $candidate): bool => $candidate['has_results'])->last()['key'];
        $this->reading($timeline, $point);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $reading = $this->reading($timeline, $point, $timeline['domains'][0]['ulid']);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // A única pergunta é a do plano (o direito `advanced_analytics`).
        $this->assertLessThanOrEqual(1, $queries);

        $json = (string) json_encode($reading, JSON_UNESCAPED_UNICODE);
        foreach (['enrollment_id', 'student_id', 'domain_id', 'scale_id', 'override_reason'] as $forbidden) {
            $this->assertStringNotContainsString("\"{$forbidden}\"", $json);
        }
        $this->assertCount(count($timeline['students']), $reading['students']);
    }

    #[Test]
    public function the_service_is_pro_only(): void
    {
        $timeline = $this->timeline();
        $point = collect($timeline['points'])->filter(fn (array $candidate): bool => $candidate['has_results'])->last()['key'];
        $this->subscribe('base');

        $this->expectException(AdvancedAnalyticsUnavailable::class);
        $this->reading($timeline, $point);
    }

    // ================================================================= os critérios (linha temporal sintética)

    /** @return array<string, mixed> */
    private function scale(): array
    {
        return ['name' => 'Escala de teste', 'kind' => 'levels', 'levels' => [
            ['code' => '1', 'label' => 'Insuficiente', 'sequence' => 1, 'is_negative' => true],
            ['code' => '2', 'label' => 'Suficiente', 'sequence' => 2, 'is_negative' => false],
        ]];
    }

    /**
     * Uma linha temporal à mão: cada aluno é uma lista de valores do domínio `dom` por momento (null = sem
     * valor). Abaixo de 50 é o nível negativo.
     *
     * @param  list<list<string|null>>  $students  um por aluno, uma coluna por momento
     * @return array<string, mixed>
     */
    private function synthetic(array $students, bool $withScale = true, string $percentages = 'p'): array
    {
        $scale = $this->scale();
        $moments = count($students[0]);
        $band = fn (?string $value): ?array => $value === null || ! $withScale ? null : ((float) $value < 50
            ? ['code' => '1', 'label' => 'Insuficiente', 'sequence' => 1, 'is_negative' => true]
            : ['code' => '2', 'label' => 'Suficiente', 'sequence' => 2, 'is_negative' => false]);
        $figure = fn (?string $value): array => ['value' => $value, 'band' => $band($value), 'coverage_warning' => false];

        $points = [];
        for ($index = 0; $index < $moments; $index++) {
            $points[] = [
                'key' => 'period:p'.$index, 'kind' => 'period', 'label' => 'Período '.($index + 1), 'period_ulid' => 'p'.$index, 'closes_the_year' => false,
                'basis' => ['kind' => 'live', 'label' => 'Calculado com os dados de hoje', 'as_of' => null],
                'level_signature' => $withScale ? TimelineCriteria::levels($scale) : null, 'percentage_signature' => $percentages, 'notices' => [], 'ordinal' => $index + 1,
                'students_total' => count($students), 'students_with_result' => count($students), 'partial_coverage' => 0, 'has_results' => true, 'few_students' => false,
            ];
        }

        $rows = [];
        foreach ($students as $number => $values) {
            $cells = [];
            foreach ($values as $index => $value) {
                $cells['period:p'.$index] = ['result' => $figure($value), 'domains' => ['dom' => $figure($value)], 'classification' => null, 'participation' => null];
            }
            $rows[] = ['enrollment_ulid' => 'enr-'.$number, 'name' => 'Aluno '.($number + 1), 'class_number' => $number + 1, 'cells' => $cells];
        }

        return [
            'class_ulid' => 'cls',
            'scale' => $scale,
            'domains' => [['ulid' => 'dom', 'name' => 'Escrita', 'weight_percent' => '100']],
            'points' => $points,
            'students' => $rows,
            'availability' => ['points_with_results' => $moments, 'comparable_points' => $moments, 'comparison' => true, 'trends' => true, 'reason' => null],
            'notices' => [],
            'context' => [],
        ];
    }

    #[Test]
    public function every_criterion_respects_the_scale_and_students_without_data_are_listed_not_counted_as_zero(): void
    {
        $timeline = $this->synthetic([['80'], ['30'], [null], ['49.9'], ['50']]);
        $reading = $this->reading($timeline, 'period:p0', 'dom');

        $this->assertSame(5, $reading['denominator']);
        $this->assertSame(4, $reading['with_value']);
        $this->assertSame(['enr-0', 'enr-1', 'enr-2', 'enr-3', 'enr-4'], array_column($reading['students'], 'enrollment_ulid'));

        $noData = $reading['students'][2];
        $this->assertFalse($noData['has_value']);
        $this->assertNull($noData['value']);
        $this->assertNull($noData['is_negative'], 'sem dados não é «abaixo» nem «acima»');

        $this->assertSame(2, $reading['criteria']['below_positive']['count']);
        $this->assertSame(2, $reading['criteria']['at_or_above_positive']['count']);
        $this->assertSame(4, $reading['criteria']['below_positive']['of'], 'o denominador são os que têm valor: quem não tem não entra');
        $this->assertTrue($reading['criteria']['free_selection']['eligible']);
        $this->assertNull($reading['criteria']['free_selection']['count']);
    }

    #[Test]
    public function without_a_known_negative_line_only_the_free_selection_applies_and_it_says_why(): void
    {
        $reading = $this->reading($this->synthetic([['80'], ['30'], ['60']], withScale: false), 'period:p0', 'dom');

        $this->assertFalse($reading['negative_line']['known']);
        foreach (['below_positive', 'persistent_below_positive', 'at_or_above_positive'] as $code) {
            $this->assertFalse($reading['criteria'][$code]['eligible'], $code);
            $this->assertNotEmpty($reading['criteria'][$code]['reason'], $code);
            $this->assertNull($reading['criteria'][$code]['count']);
        }
        $this->assertTrue($reading['criteria']['free_selection']['eligible']);
        // A lista dos alunos continua a ler-se, só sem dizer onde passa a linha.
        $this->assertCount(3, $reading['students']);
        $this->assertSame([null, null, null], array_column($reading['students'], 'is_negative'));
    }

    #[Test]
    public function persistent_means_below_the_positive_level_in_the_point_and_the_one_before(): void
    {
        // Três momentos; o aluno 0 abaixo nos dois últimos, o 1 abaixo só no último, o 2 abaixo antes e acima agora,
        // o 3 abaixo nos dois últimos mas sem valor no primeiro, o 4 tem uma lacuna no momento do meio.
        $timeline = $this->synthetic([
            ['80', '30', '30'],
            ['80', '80', '30'],
            ['30', '30', '80'],
            [null, '30', '30'],
            ['30', null, '30'],
        ]);

        $latest = $this->reading($timeline, 'period:p2', 'dom');
        $persistent = array_column($latest['students'], 'persistent_below_positive', 'enrollment_ulid');

        $this->assertTrue($latest['criteria']['persistent_below_positive']['eligible']);
        $this->assertSame(['enr-0' => true, 'enr-1' => false, 'enr-2' => false, 'enr-3' => true, 'enr-4' => false], $persistent);
        $this->assertSame(2, $latest['criteria']['persistent_below_positive']['count']);

        // Lido no momento do meio, só existe um momento antes: o ponto lido é a referência.
        $middle = $this->reading($timeline, 'period:p1', 'dom');
        $this->assertSame(['enr-0' => false, 'enr-1' => false, 'enr-2' => true, 'enr-3' => false, 'enr-4' => false], array_column($middle['students'], 'persistent_below_positive', 'enrollment_ulid'));

        // Num único momento comparável não há «momentos seguidos»: o critério não se aplica e diz porquê.
        $first = $this->reading($timeline, 'period:p0', 'dom');
        $this->assertFalse($first['criteria']['persistent_below_positive']['eligible']);
        $this->assertNotEmpty($first['criteria']['persistent_below_positive']['reason']);
        $this->assertTrue($first['criteria']['below_positive']['eligible']);
    }

    #[Test]
    public function a_moment_under_other_criteria_breaks_the_run(): void
    {
        $timeline = $this->synthetic([['30', '30', '30']]);
        // O momento do meio foi lido com outros pesos de domínio: não se lê através de uma mudança de regra.
        $timeline['points'][1]['percentage_signature'] = 'outros-pesos';

        $latest = $this->reading($timeline, 'period:p2', 'dom');

        $this->assertTrue($latest['criteria']['persistent_below_positive']['eligible'], 'há dois momentos comparáveis (o primeiro e o último)');
        $this->assertSame(0, $latest['criteria']['persistent_below_positive']['count'], 'mas não são seguidos: o do meio interrompe a sequência');
    }

    #[Test]
    public function an_unknown_point_or_domain_is_unavailable_and_only_the_free_selection_remains(): void
    {
        $timeline = $this->synthetic([['30', '30']]);

        foreach ([$this->reading($timeline, 'period:desconhecido'), $this->reading($timeline, 'period:p1', 'nao-existe')] as $reading) {
            $this->assertSame('unavailable', $reading['state']);
            $this->assertNotEmpty($reading['reason']);
            $this->assertSame([], $reading['students']);
            $this->assertTrue($reading['criteria']['free_selection']['eligible']);
            $this->assertFalse($reading['criteria']['below_positive']['eligible']);
        }
    }
}
