<?php

namespace Tests\Feature\Assessment;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\Domain;
use App\Models\ProfileVersionPeriod;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Assessment\ContinuousAssessment;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * D-3 na média da avaliação contínua: a média é um valor canónico e arredonda a seis casas.
 *
 * O DEFEITO. A média ponderada dos resultados formais (já canónicos, seis casas) dava sete ou
 * mais casas: 40 × 67,5 + 60 × 70,833333 = 69,4999998. Truncada a dez casas pela divisão,
 * caía no intervalo entre as bandas 69,499999 e 69,500000 da «Escala 1 a 5» — sem nível, e a
 * proposta «unconfigured» — e a coluna DECIMAL(9,6) arredondava-a para 69,500000 ao guardar.
 * O exato, a partir dos resultados exatos (67,5 e 70,8333…), é 69,5: nível 4 (Bom).
 *
 * Os resultados formais entram fabricados, como em ContinuousAssessmentByDomainTest: o que
 * estes casos exercitam é a média, não o motor.
 */
class ContinuousAverageCanonicalRoundingTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: list<string|null>}>
     */
    public static function boundaryCases(): iterable
    {
        // 0,4 × 67,5 + 0,6 × 70,8333… = 69,5; com 70,833333: 69,4999998.
        yield '2 semestres, 40/60' => [['67.500000', '70.833333'], ['40', '60']];
        // 0,25 × 66,666… + 0,35 × 70 + 0,40 × 70,8333… = 69,5; com os canónicos: 69,49999995.
        yield '3 unidades, 25/35/40' => [['66.666667', '70.000000', '70.833333'], ['25', '35', '40']];
        // (70,8333… + 70,8333… + 66,8333…) / 3 = 69,5; com os canónicos: 69,4999996666…
        yield '3 unidades, sem pesos' => [['70.833333', '70.833333', '66.833333'], []];
    }

    /**
     * @param  list<string>  $values
     * @param  list<string|null>  $weights
     */
    #[Test]
    #[DataProvider('boundaryCases')]
    public function uma_media_exata_num_limite_tem_nivel_e_e_o_valor_canonico(array $values, array $weights): void
    {
        [$global, $byDomain] = $this->continuous($values, $weights);

        foreach (['global' => $global, 'por domínio' => $byDomain] as $reading => $student) {
            $this->assertSame('69.500000', $student['normalized_value'], $reading);
            $this->assertNotNull($student['level'], "{$reading}: a média num limite tem nível");
            $this->assertSame('4', $student['level']['code'], $reading);
            $this->assertSame(['value' => '4', 'state' => 'resolved', 'is_percentage' => false], $student['proposal'], $reading);
        }
    }

    #[Test]
    public function fora_de_um_limite_so_a_sexta_casa_muda(): void
    {
        // (77,346938 + 47,5) / 2 = 62,423469 exatos: sem casas a mais, o valor é o mesmo, a seis casas.
        [$global] = $this->continuous(['77.346938', '47.500000'], []);
        $this->assertSame('62.423469', $global['normalized_value']);
        $this->assertSame('3', $global['level']['code']);

        // (91,302083 + 87,5) / 2 = 89,4010415 → 89,401042 (antes 89,4010415000); nível 4 nos dois.
        [$global] = $this->continuous(['91.302083', '87.500000'], []);
        $this->assertSame('89.401042', $global['normalized_value']);
        $this->assertSame('4', $global['level']['code']);
    }

    /**
     * @param  list<string>  $values
     * @param  list<string|null>  $weights
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function continuous(array $values, array $weights): array
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), function () use ($values, $weights): array {
            $organization = $this->teacher->personalOrganization();
            $year = AcademicYear::factory()->recycle($organization)->create();
            $class = SchoolClass::where('label', '7.º A')->firstOrFail();
            $domainId = (int) Domain::where('name', 'Oralidade')->firstOrFail()->id;

            $flat = [];
            $nested = [];

            foreach ($values as $index => $value) {
                $period = AcademicPeriod::factory()->recycle($organization)->for($year)
                    ->create(['label' => ($index + 1).'.ª Unidade', 'sequence' => $index + 1]);

                if (($weights[$index] ?? null) !== null) {
                    ProfileVersionPeriod::create([
                        'assessment_profile_version_id' => $class->assessment_profile_version_id,
                        'academic_period_id' => $period->getKey(),
                        'period_weight_percent' => $weights[$index],
                        'contributes_to_accumulated' => true,
                    ]);
                }

                $flat[(int) $period->getKey()] = [1 => $value];
                $nested[(int) $period->getKey()] = [$domainId => [1 => $value]];
            }

            $periods = $year->periods()->orderBy('sequence')->get();
            $service = app(ContinuousAssessment::class);

            return [
                $service->for($class->fresh(), $periods, $flat)['students'][1],
                $service->forDomains($class->fresh(), $periods, $nested)['students'][1][$domainId],
            ];
        });
    }
}
