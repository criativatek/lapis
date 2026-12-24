<?php

namespace Tests\Feature\Navigation;

use App\Models\AcademicYear;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * O menu e o contexto da ESCOLA, congelados.
 *
 * O instantâneo `tests/Fixtures/navigation/school-snapshot.json` foi gerado ANTES de existir
 * o contexto do ensino superior (com `UPDATE_NAV_SNAPSHOT=1`). Uma conta só da escola — sem a
 * capacidade `higher_education` — tem de continuar a receber, byte a byte, o mesmo menu, a mesma
 * lista de anos e o mesmo contexto de trabalho. Mudar o instantâneo é uma decisão de produto.
 */
class SchoolNavigationSnapshotTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private const SNAPSHOT = __DIR__.'/../../Fixtures/navigation/school-snapshot.json';

    #[Test]
    public function school_only_accounts_get_exactly_the_menu_and_context_they_always_had(): void
    {
        $actual = $this->capture();

        if (getenv('UPDATE_NAV_SNAPSHOT') === '1') {
            file_put_contents(self::SNAPSHOT, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        }

        $expected = json_decode((string) file_get_contents(self::SNAPSHOT), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame($expected, $actual);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function capture(): array
    {
        $captured = [];

        // Conta pessoal, plano de base, só com a área de acompanhamento concedida.
        [$teacher, $personal] = $this->personalAccount('Docente Escola Fictícia');
        $this->schoolYears($personal);
        $this->makeClass($personal, 'Turma Fictícia 1');
        foreach (['/dashboard', '/academic-years'] as $path) {
            $captured["personal {$path}"] = $this->shared($teacher, $personal, $path);
        }

        // Plano Pro.
        $pro = User::factory()->create(['name' => 'Docente Pro Fictícia']);
        $this->subscribeOrganizationTo($pro->personalOrganization(), 'pro');
        $this->schoolYears($pro->personalOrganization());
        $captured['pro /dashboard'] = $this->shared($pro, $pro->personalOrganization(), '/dashboard');

        // Instituição, com o responsável (itens de «Instituição»).
        $head = User::factory()->create(['name' => 'Responsável Fictício']);
        $institution = $this->institution($head);
        $this->schoolYears($institution);
        $captured['institution /dashboard'] = $this->shared($head, $institution, '/dashboard');

        // Sem anos letivos: o chip diz «Sem anos letivos configurados».
        $empty = User::factory()->create(['name' => 'Docente Sem Anos']);
        $captured['empty /dashboard'] = $this->shared($empty, $empty->personalOrganization(), '/dashboard');

        return $captured;
    }

    private function schoolYears(Organization $organization): void
    {
        $this->inTenant($organization, function () use ($organization): void {
            foreach ([['2025/2026', '2025-09-15', '2026-06-30'], ['2026/2027', '2026-09-14', '2027-06-30']] as [$label, $start, $end]) {
                AcademicYear::query()->where('label', $label)->exists()
                    || AcademicYear::factory()->recycle($organization)->create(['label' => $label, 'starts_on' => $start, 'ends_on' => $end]);
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function shared(User $user, Organization $organization, string $path): array
    {
        $this->freezeToday();
        $response = $this->actAs($user, $organization)->get($path);
        $this->assertSame(200, $response->getStatusCode(), "{$path} {$user->name}");
        $props = $response->viewData('page')['props'];
        // O instantâneo foi gerado com `http://lapis.test`; o APP_URL do ambiente não conta.
        $props['nav'] = json_decode(str_replace(rtrim(url('/'), '/'), 'http://lapis.test', (string) json_encode($props['nav'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), true);

        return [
            'nav' => $props['nav'],
            'selectableAcademicYears' => array_map(fn (array $year): array => ['label' => $year['label'], 'is_current' => $year['is_current']], $props['selectableAcademicYears']),
            'workContextYear' => $props['workContext']['academicYear'],
            'modules' => $props['modules'],
            'readOnlyModules' => $props['readOnlyModules'],
        ];
    }
}
