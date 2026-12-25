<?php

namespace Tests\Feature\Assessment;

use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Assessment\ProposeClassifications;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * D-6 nas duas páginas da turma que ainda não o diziam: a Grelha de resultados e as Classificações.
 *
 * No cenário de demonstração, o Diogo faltou ao único elemento do 1.º Semestre. A Pauta e o Quadro
 * Síntese já diziam «Faltou · 0,0%» (ou «Faltou»), mas estas duas mostravam «0,0%» ou um traço mudo.
 * O estado de participação passa a viajar ao lado do número, que não muda.
 */
class FullAbsenceOnResultsAndClassificationsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, string|null}> */
    public static function modes(): array
    {
        return [
            'faltas a zero' => ['zero_all', '0.000000'],
            'faltas excluídas' => ['exclude_all', null],
        ];
    }

    #[Test]
    #[DataProvider('modes')]
    public function quem_faltou_a_tudo_leva_o_estado_e_o_numero_fica_o_mesmo(string $mode, ?string $expected): void
    {
        $teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        DB::table('assessment_profile_versions')->update(['absence_mode' => $mode]);

        [$classUlid, $periodUlid] = app(CurrentOrganization::class)->runFor($teacher->personalOrganization(), function (): array {
            $class = SchoolClass::where('label', '7.º A')->firstOrFail();
            $period = $class->academicYear->periods()->where('sequence', 1)->firstOrFail();
            app(ProposeClassifications::class)->forPeriod($class, $period);

            return [$class->ulid, $period->ulid];
        });

        $results = $this->rows($this->actingAs($teacher)->get("/classes/{$classUlid}/results/{$periodUlid}"));
        $classifications = $this->rows($this->actingAs($teacher)->get("/classes/{$classUlid}/classifications/{$periodUlid}"));

        // Resultados: o estado no global e em cada domínio que o elemento tocava; o número é o do motor.
        $this->assertSame('absent', $results['Diogo Ferreira']['full_absence']);
        $this->assertSame($expected, $results['Diogo Ferreira']['overall']);
        $reached = array_filter($results['Diogo Ferreira']['domains'], fn (array $domain): bool => isset($domain['full_absence']));
        $this->assertNotEmpty($reached);

        foreach ($reached as $domain) {
            $this->assertSame('absent', $domain['full_absence']);
            $this->assertSame($expected, $domain['value']);
        }

        // Classificações: o mesmo estado ao lado da mesma Média Ponderada.
        $this->assertSame('absent', $classifications['Diogo Ferreira']['full_absence']);
        $this->assertSame($expected, $classifications['Diogo Ferreira']['weighted_average']);

        // Quem fez o teste, ou entrou depois dele, não «faltou».
        foreach (['Ana Marques', 'Eva Salgado', 'Filipe Andrade'] as $name) {
            $this->assertArrayNotHasKey('full_absence', $results[$name], $name);
            $this->assertArrayNotHasKey('full_absence', $classifications[$name], $name);

            foreach ($results[$name]['domains'] as $domain) {
                $this->assertArrayNotHasKey('full_absence', $domain, $name);
            }
        }

        $this->assertNotNull($results['Ana Marques']['overall']);
        $this->assertSame($results['Ana Marques']['overall'], $classifications['Ana Marques']['weighted_average']);
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, array<string, mixed>>
     */
    private function rows(TestResponse $response): array
    {
        $response->assertOk();

        /** @var array<string, mixed> $page */
        $page = $response->viewData('page');

        $rows = [];

        foreach ($page['props']['rows'] as $row) {
            $rows[$row['name']] = $row;
        }

        return $rows;
    }
}
