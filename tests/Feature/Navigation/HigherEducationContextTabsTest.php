<?php

namespace Tests\Feature\Navigation;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\EducationLevel;
use App\Models\Organization;
use App\Models\User;
use App\Services\HigherEducation\HigherEducationYearsOverview;
use App\Support\Entitlements\Entitlements;
use App\Support\Navigation\HigherEducationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\TestCase;

/**
 * O contexto é o da página, e o de uma página comum é o do SEPARADOR (decisão de 23/12, M2/M8).
 *
 * Dois separadores partilham UMA sessão: aqui são os mesmos pedidos, na mesma sessão, cada um
 * com o seu cabeçalho `X-Lapis-Context` (o que `resources/js/lib/workContext.ts` envia) — ou
 * sem nenhum, como ao recarregar a página ou abrir um endereço escrito à mão.
 */
class HigherEducationContextTabsTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private const SCHOOL_TAB = ['X-Lapis-Context' => 'school'];

    private const HIGHER_TAB = ['X-Lapis-Context' => 'higher'];

    private const NO_HEADER = [];

    #[Test]
    public function two_tabs_on_the_same_session_keep_their_own_context_and_each_level_keeps_its_year(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Fictícia Dois Separadores');
        $this->grant($organization, $teacher);
        $schoolCurrent = $this->schoolYear($organization, '2026/2027', AcademicYearStatus::Active);
        $schoolPrevious = $this->schoolYear($organization, '2025/2026', AcademicYearStatus::Closed);
        $higherCurrent = $this->higherYear($organization, '2026/2027 Superior', 'Instituição Fictícia A', AcademicYearStatus::Active);
        $higherPrevious = $this->higherYear($organization, '2025/2026 Superior', 'Instituição Fictícia B', AcademicYearStatus::Closed);
        $this->actAs($teacher, $organization);

        // Separador B entra no superior; separador A está na escola.
        $this->post("/academic-years/{$higherCurrent->ulid}/select", [], self::HIGHER_TAB)->assertRedirect('/superior');
        $this->assertHigher($this->page('/superior', self::HIGHER_TAB), '2026/2027 Superior');
        $this->assertSchool($this->page('/dashboard', self::SCHOOL_TAB), '2026/2027');

        // Uma página da ESCOLA é da escola mesmo vinda do separador do superior (o cabeçalho só
        // conta nas comuns), e uma do superior é do superior vinda de qualquer lado.
        $this->assertSchool($this->page('/academic-years', self::HIGHER_TAB), '2026/2027');
        $this->assertHigher($this->page('/superior?vista=anos', self::SCHOOL_TAB), '2026/2027 Superior');

        // Páginas comuns: cada separador vê o seu contexto, na mesma sessão.
        $this->assertHigher($this->page('/settings/profile', self::HIGHER_TAB), '2026/2027 Superior');
        $this->assertSchool($this->page('/settings/profile', self::SCHOOL_TAB), '2026/2027');
        $this->assertHigher($this->page('/help', self::HIGHER_TAB), '2026/2027 Superior');
        $this->assertSchool($this->page('/support', self::SCHOOL_TAB), '2026/2027');

        // Recarregar uma página comum SEM cabeçalho: vale o último contexto não comum desta
        // sessão (o cliente corrige depois com um `router.reload()` que já leva o cabeçalho).
        $this->assertSchool($this->page('/dashboard', self::SCHOOL_TAB), '2026/2027');
        $this->assertSchool($this->page('/settings/profile', self::NO_HEADER), '2026/2027');
        $this->assertHigher($this->page('/superior', self::HIGHER_TAB), '2026/2027 Superior');
        $this->assertHigher($this->page('/help', self::NO_HEADER), '2026/2027 Superior');
        // Uma página comum não muda o último contexto: só o lê.
        $this->page('/settings/profile', self::SCHOOL_TAB);
        $this->assertSame('higher', session(HigherEducationContext::LAST_CONTEXT_SESSION_KEY));
        // Um cabeçalho inválido conta como ausente.
        $this->assertHigher($this->page('/help', ['X-Lapis-Context' => 'outra-coisa']), '2026/2027 Superior');

        // Gravar em cada nível — e numa página comum — e voltar à página seguinte.
        $this->post('/subjects', ['name' => 'Disciplina Fictícia'], self::SCHOOL_TAB)->assertRedirect('/subjects');
        $this->assertSchool($this->page('/subjects', self::SCHOOL_TAB), '2026/2027');
        $this->post('/superior/anos', ['label' => '2027/2028 Superior', 'starts_on' => '2027-09-01', 'ends_on' => '2028-07-31', 'institution_name' => 'Instituição Fictícia A'], self::HIGHER_TAB)
            ->assertSessionHasNoErrors()->assertRedirect('/superior');
        // Criar um ano do superior não muda o ano escolhido (fica o lembrado).
        $this->assertHigher($this->page('/superior', self::HIGHER_TAB), '2026/2027 Superior');
        $this->patch('/settings/profile', ['name' => 'Docente Fictícia Renomeada', 'email' => $teacher->email], self::HIGHER_TAB)
            ->assertSessionHasNoErrors()->assertRedirect('/settings/profile');
        $this->assertHigher($this->page('/settings/profile', self::HIGHER_TAB), '2026/2027 Superior');
        $this->assertSchool($this->page('/settings/profile', self::SCHOOL_TAB), '2026/2027');

        // Mudar o ano em cada nível: o outro nível mantém o seu.
        $this->post("/academic-years/{$schoolPrevious->ulid}/select", [], self::SCHOOL_TAB)->assertRedirect();
        $this->assertSchool($this->page('/dashboard', self::SCHOOL_TAB), '2025/2026');
        $this->assertHigher($this->page('/settings/profile', self::HIGHER_TAB), '2026/2027 Superior');
        $this->assertHigher($this->page('/superior', self::HIGHER_TAB), '2026/2027 Superior');

        $this->post("/academic-years/{$higherPrevious->ulid}/select", [], self::HIGHER_TAB)->assertRedirect('/superior');
        $this->assertHigher($this->page('/superior', self::HIGHER_TAB), '2025/2026 Superior');
        $this->assertSchool($this->page('/dashboard', self::SCHOOL_TAB), '2025/2026');
        $this->assertSchool($this->page('/settings/profile', self::SCHOOL_TAB), '2025/2026');
        $this->assertHigher($this->page('/settings/profile', self::HIGHER_TAB), '2025/2026 Superior');

        $this->assertSame($schoolPrevious->id, session('academic_year_id'));
        $this->assertSame($higherPrevious->id, session(HigherEducationContext::SESSION_KEY));
        $this->assertNotNull($schoolCurrent);
    }

    #[Test]
    public function exporting_my_data_keeps_the_context_it_was_opened_from(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Fictícia Exportação');
        $this->grant($organization, $teacher);
        $this->schoolYear($organization, '2026/2027', AcademicYearStatus::Active);
        $higher = $this->higherYear($organization, '2026/2027 Superior', 'Instituição Fictícia A', AcademicYearStatus::Active);
        $this->actAs($teacher, $organization);
        $this->post("/academic-years/{$higher->ulid}/select", [], self::HIGHER_TAB)->assertRedirect('/superior');

        // Aberta a partir de Configurações › Perfil, é uma página da conta: preserva o nível de origem.
        $this->assertHigher($this->page('/data-exports', self::HIGHER_TAB), '2026/2027 Superior');
        $this->assertSchool($this->page('/data-exports', self::SCHOOL_TAB), '2026/2027');
        // Endereço direto, sem cabeçalho: o último contexto não comum desta sessão (o superior).
        $this->assertHigher($this->page('/superior', self::HIGHER_TAB), '2026/2027 Superior');
        $this->assertHigher($this->page('/data-exports', self::NO_HEADER), '2026/2027 Superior');
    }

    #[Test]
    public function without_the_capability_the_header_changes_nothing(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Fictícia Só Escola');
        $this->schoolYear($organization, '2026/2027', AcademicYearStatus::Active);
        $this->actAs($teacher, $organization);

        $props = $this->page('/settings/profile', self::HIGHER_TAB);

        $this->assertArrayNotHasKey('higherEducation', $props);
        $this->assertSame('2026/2027', $props['workContext']['academicYear']);
        $this->assertNull(session(HigherEducationContext::LAST_CONTEXT_SESSION_KEY));
    }

    #[Test]
    public function every_route_of_the_settings_file_is_a_common_page(): void
    {
        $source = (string) file_get_contents(base_path('routes/settings.php'));
        preg_match_all("/->name\\('([^']+)'\\)/", $source, $matches);
        $this->assertNotEmpty($matches[1]);

        $context = app(HigherEducationContext::class);

        foreach ([...$matches[1], 'help.index', 'help.show', 'help.search', 'help.assistant', 'support.index', 'support.create'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $request = request()->duplicate();
            $request->setRouteResolver(fn () => $route->bind($request));
            $this->assertTrue($context->isCommonPage($request), $name);
        }

        foreach (['dashboard', 'academic-years.index', 'subjects.index', 'higher-education.index'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $request = request()->duplicate();
            $request->setRouteResolver(fn () => $route->bind($request));
            $this->assertFalse($context->isCommonPage($request), $name);
        }
    }

    #[Test]
    public function one_page_request_reads_the_academic_years_once(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Fictícia Consultas');
        $this->grant($organization, $teacher);
        $this->schoolYear($organization, '2026/2027', AcademicYearStatus::Active);
        $higher = $this->higherYear($organization, '2026/2027 Superior', 'Instituição Fictícia A', AcademicYearStatus::Active);
        $this->actAs($teacher, $organization);

        $this->countAcademicYearSelects();
        $count = function (string $path, array $headers): int {
            $this->academicYearSelects = 0;
            $this->get($path, $headers)->assertOk();

            return $this->academicYearSelects;
        };

        // Uma página comum e uma da escola: só a leitura partilhada dos anos (uma).
        $this->assertSame(1, $count('/settings/profile', self::SCHOOL_TAB));
        $this->assertSame(1, $count('/settings/profile', self::HIGHER_TAB));
        // A vista «Unidades curriculares» do superior também pede o ano selecionado: a mesma leitura.
        $unitsView = $count('/superior?vista=unidades', self::HIGHER_TAB);
        $this->assertLessThanOrEqual($this->superiorBaseline($teacher, $organization) + 1, $unitsView);
        $this->assertNotNull($higher);
    }

    // ------------------------------------------------------------------ apoio

    private int $academicYearSelects = 0;

    private function countAcademicYearSelects(): void
    {
        DB::listen(function ($query): void {
            if (preg_match('/^\s*select\b.*\bfrom\s+["`]?academic_years["`]?/is', $query->sql) === 1) {
                $this->academicYearSelects++;
            }
        });
    }

    /**
     * As leituras próprias do painel do superior (o resumo dos anos), sem as partilhadas.
     */
    private function superiorBaseline(User $teacher, Organization $organization): int
    {
        $this->academicYearSelects = 0;
        $this->inTenant($organization, fn () => app(HigherEducationYearsOverview::class)->for($teacher));

        return $this->academicYearSelects;
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, mixed>
     */
    private function page(string $path, array $headers): array
    {
        $response = $this->get($path, $headers);
        $this->assertSame(200, $response->getStatusCode(), $path);

        return $this->propsOf($response);
    }

    /**
     * @return array<string, mixed>
     */
    private function propsOf(TestResponse $response): array
    {
        return $response->viewData('page')['props'];
    }

    /**
     * @param  array<string, mixed>  $props
     */
    private function assertHigher(array $props, string $yearLabel): void
    {
        $this->assertTrue($props['higherEducation']['active']);
        $this->assertSame($yearLabel, $props['workContext']['academicYear']);
        $this->assertContains($yearLabel, array_column(array_filter($props['selectableAcademicYears'], fn (array $year): bool => $year['is_current']), 'label'));
        foreach ($props['selectableAcademicYears'] as $option) {
            $this->assertArrayHasKey('institution', $option);
            $this->assertStringContainsString('Superior', $option['label']);
        }
    }

    /**
     * @param  array<string, mixed>  $props
     */
    private function assertSchool(array $props, string $yearLabel): void
    {
        $this->assertFalse($props['higherEducation']['active']);
        $this->assertSame($yearLabel, $props['workContext']['academicYear']);
        $this->assertContains($yearLabel, array_column(array_filter($props['selectableAcademicYears'], fn (array $year): bool => $year['is_current']), 'label'));
        foreach ($props['selectableAcademicYears'] as $option) {
            $this->assertArrayNotHasKey('institution', $option);
            $this->assertStringNotContainsString('Superior', $option['label']);
        }
    }

    private function grant(Organization $organization, User $operator): void
    {
        $operator->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($organization, $operator, ['higher_education'], 90, 'Piloto fictício');
        $this->acceptHigherEducationConditions($organization);
        $operator->forceFill(['is_platform_admin' => false])->save();
        app(Entitlements::class)->flush();
    }

    private function higherYear(Organization $organization, string $label, ?string $institution, AcademicYearStatus $status): AcademicYear
    {
        return $this->inTenant($organization, fn () => AcademicYear::factory()->recycle($organization)->create([
            'label' => $label,
            'education_level' => EducationLevel::Higher,
            'institution_name' => $institution,
            'status' => $status,
            'starts_on' => substr($label, 0, 4).'-09-01',
            'ends_on' => ((int) substr($label, 0, 4) + 1).'-07-31',
        ]));
    }

    private function schoolYear(Organization $organization, string $label, AcademicYearStatus $status): AcademicYear
    {
        return $this->inTenant($organization, fn () => AcademicYear::factory()->recycle($organization)->create([
            'label' => $label,
            'status' => $status,
            'starts_on' => substr($label, 0, 4).'-09-14',
            'ends_on' => ((int) substr($label, 0, 4) + 1).'-06-30',
        ]));
    }
}
