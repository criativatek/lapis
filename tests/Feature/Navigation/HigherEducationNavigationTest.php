<?php

namespace Tests\Feature\Navigation;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\Organization;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\TestCase;

/**
 * A navegação própria do ensino superior (D1, D2/D3, D10, D12–D15).
 *
 * O contexto é o da página (decisão de 23/12; os dois separadores em HigherEducationContextTabsTest)
 * — não há «regime ativo» guardado — e quem não tem a capacidade `higher_education` não vê nada de novo (o instantâneo da escola está em
 * SchoolNavigationSnapshotTest).
 */
class HigherEducationNavigationTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    // Decisão de 23/12: «Estudantes» saiu do menu (sem entradas de menu sem funcionalidade).
    private const HIGHER_LABELS = ['Painel', 'Unidades curriculares', 'Anos letivos', 'Configurações'];

    #[Test]
    public function without_the_capability_nothing_of_higher_education_appears_even_when_a_higher_year_exists(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Sem Capacidade');
        $higher = $this->higherYear($organization, '2026/2027 Superior', 'Instituição Fictícia A');
        $this->schoolYear($organization);

        $props = $this->props($teacher, $organization, '/dashboard');
        $this->assertArrayNotHasKey('higherEducation', $props);
        $this->assertNotContains('higher-education', array_column($this->items($props), 'key'));
        $this->assertSame(['2026/2027'], array_column($props['selectableAcademicYears'], 'label'));

        // Escolher o ano do superior por um pedido à mão não muda nada: continua a escola.
        $this->actAs($teacher, $organization)->post("/academic-years/{$higher->ulid}/select")->assertRedirect('/dashboard');
        // Nada se grava: nem o ano do superior em `academic_year_id` (o da escola), nem a chave do superior.
        $this->assertNull(session('academic_year_id'));
        $this->assertNull(session('higher_education_academic_year_id'));
        $props = $this->props($teacher, $organization, '/dashboard', ['higher_education_academic_year_id' => $higher->id]);
        $this->assertArrayNotHasKey('higherEducation', $props);
        $this->assertNotContains('he-dashboard', array_column($this->items($props), 'key'));
        $this->actAs($teacher, $organization)->get('/superior')->assertForbidden();
    }

    #[Test]
    public function with_the_capability_the_school_context_stays_the_school_one_until_a_higher_year_is_selected(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Dois Níveis');
        $this->grant($organization, $teacher);
        $this->higherYear($organization, '2026/2027 Superior', 'Instituição Fictícia A');
        $this->schoolYear($organization);

        $props = $this->props($teacher, $organization, '/dashboard');

        $this->assertFalse($props['higherEducation']['active']);
        $this->assertContains('classes', array_column($this->items($props), 'key'));
        $this->assertNotContains('he-dashboard', array_column($this->items($props), 'key'));
        // O seletor da escola continua só com anos da escola.
        $this->assertSame(['2026/2027'], array_column($props['selectableAcademicYears'], 'label'));
        $this->assertArrayNotHasKey('institution', $props['selectableAcademicYears'][0]);
    }

    #[Test]
    public function selecting_a_higher_year_puts_the_interface_in_the_higher_education_context_with_four_entries(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Superior');
        $this->grant($organization, $teacher);
        $higher = $this->higherYear($organization, '2026/2027 Superior', 'Instituição Fictícia A');
        $this->higherYear($organization, '2025/2026 Superior', 'Instituição Fictícia B');
        $this->schoolYear($organization);

        $this->actAs($teacher, $organization)->post("/academic-years/{$higher->ulid}/select")->assertRedirect('/superior');
        $props = $this->props($teacher, $organization, '/settings/profile', ['higher_education_academic_year_id' => $higher->id]);

        $this->assertTrue($props['higherEducation']['active']);
        $this->assertSame(self::HIGHER_LABELS, array_column($this->items($props), 'label'));
        $this->assertSame([], $props['nav']['footer']);
        // O Ensino Superior mostra o seu ano e a instituição, nunca o da escola nem «Sem anos…».
        $this->assertSame('2026/2027 Superior', $props['workContext']['academicYear']);
        $this->assertSame(
            [['2026/2027 Superior', true, 'Instituição Fictícia A'], ['2025/2026 Superior', false, 'Instituição Fictícia B']],
            array_map(fn (array $year): array => [$year['label'], $year['is_current'], $year['institution']], $props['selectableAcademicYears']),
        );
        // Todas as entradas têm destino (decisão de 23/12: «Estudantes», sem destino, saiu).
        $hrefs = array_column($this->items($props), 'href', 'key');
        $this->assertArrayNotHasKey('he-students', $hrefs);
        $this->assertNotContains(null, $hrefs);
        $this->assertSame(url('/superior'), $hrefs['he-dashboard']);
        $this->assertSame(url('/superior?vista=unidades'), $hrefs['he-units']);
        $this->assertSame(url('/superior?vista=anos'), $hrefs['he-years']);
    }

    #[Test]
    public function the_higher_education_menu_has_nothing_school_only_and_no_ai(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Superior Limpo');
        $this->grant($organization, $teacher);
        $higher = $this->higherYear($organization, '2026/2027 Superior', null);

        $props = $this->props($teacher, $organization, '/superior', ['higher_education_academic_year_id' => $higher->id]);
        $text = mb_strtolower((string) json_encode($props['nav'], JSON_UNESCAPED_UNICODE));

        foreach (['turmas', 'grelhas', 'autoavalia', 'medidas', 'pautas', 'inovar', 'perfis de avalia', 'estratégias', 'registos', 'relatórios'] as $schoolOnly) {
            $this->assertStringNotContainsString($schoolOnly, $text);
        }
        // Sem IA na navegação do superior.
        $this->assertDoesNotMatchRegularExpression('/\bia\b|inteligência|assistente|\bai\b|gemini|sugest/u', $text);
        foreach (array_column($this->items($props), 'key') as $key) {
            $this->assertStringStartsWith('he-', $key);
        }
    }

    #[Test]
    public function the_header_year_selector_shows_the_higher_year_inside_superior_even_without_a_school_year(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Só Superior');
        $this->grant($organization, $teacher);
        $this->higherYear($organization, '2026/2027 Superior', 'Instituição Fictícia A');

        // Direto para `/superior`, sem nada na sessão: o ano do superior aparece e fica lembrado.
        $response = $this->actAs($teacher, $organization)->get('/superior')->assertOk();
        $props = $response->viewData('page')['props'];

        $this->assertTrue($props['higherEducation']['active']);
        $this->assertSame('2026/2027 Superior', $props['workContext']['academicYear']);
        $this->assertSame(['2026/2027 Superior'], array_column($props['selectableAcademicYears'], 'label'));
        $this->assertNotEmpty(session('higher_education_academic_year_id'));
        // E o contexto mantém-se na página seguinte (as Configurações).
        $next = $this->get('/settings/profile')->assertOk()->viewData('page')['props'];
        $this->assertTrue($next['higherEducation']['active']);
        $this->assertSame(self::HIGHER_LABELS, array_column($this->items($next), 'label'));
    }

    #[Test]
    public function a_unit_page_opened_directly_is_in_the_context_of_its_own_year(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Atalho');
        $this->grant($organization, $teacher);
        $older = $this->higherYear($organization, '2025/2026 Superior', 'Instituição Fictícia B');
        $this->higherYear($organization, '2026/2027 Superior', 'Instituição Fictícia A');
        $class = $this->makeClass($organization, 'Turma Superior Fictícia', [$teacher->id => 'owner']);
        $this->inTenant($organization, fn () => $class->update(['academic_year_id' => $older->id]));

        $props = $this->actAs($teacher, $organization)->get("/superior/unidades/{$class->ulid}")->assertOk()->viewData('page')['props'];

        $this->assertTrue($props['higherEducation']['active']);
        $this->assertSame('2025/2026 Superior', $props['workContext']['academicYear']);
        // O ano da unidade, e não o mais recente, é o atual.
        $this->assertSame(['2026/2027 Superior' => false, '2025/2026 Superior' => true], array_column($props['selectableAcademicYears'], 'is_current', 'label'));
    }

    #[Test]
    public function a_unit_of_another_year_wins_over_the_remembered_year_and_becomes_the_remembered_one(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Outro Ano');
        $this->grant($organization, $teacher);
        $older = $this->higherYear($organization, '2025/2026 Superior', 'Instituição Fictícia B');
        $newer = $this->higherYear($organization, '2026/2027 Superior', 'Instituição Fictícia A');
        $class = $this->makeClass($organization, 'Turma Superior Fictícia', [$teacher->id => 'owner']);
        $this->inTenant($organization, fn () => $class->update(['academic_year_id' => $older->id]));

        // O ano lembrado é o mais recente; a unidade aberta é do mais antigo.
        $response = $this->actAs($teacher, $organization)->withSession(['higher_education_academic_year_id' => $newer->id])->get("/superior/unidades/{$class->ulid}")->assertOk();
        $props = $response->viewData('page')['props'];

        $this->assertSame('2025/2026 Superior', $props['workContext']['academicYear']);
        $this->assertSame(['2026/2027 Superior' => false, '2025/2026 Superior' => true], array_column($props['selectableAcademicYears'], 'is_current', 'label'));
        $this->assertSame($older->id, session('higher_education_academic_year_id'));
    }

    #[Test]
    public function the_units_view_lists_only_the_units_of_the_selected_year(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Vista Unidades');
        $this->grant($organization, $teacher);
        $older = $this->higherYear($organization, '2025/2026 Superior', null);
        $newer = $this->higherYear($organization, '2026/2027 Superior', null);
        foreach ([[$older, 'Turma Antiga Fictícia'], [$newer, 'Turma Nova Fictícia']] as [$year, $label]) {
            $class = $this->makeClass($organization, $label, [$teacher->id => 'owner']);
            $this->inTenant($organization, fn () => $class->update(['academic_year_id' => $year->id]));
        }
        $session = ['higher_education_academic_year_id' => $older->id];

        $units = fn (string $query): array => array_column(
            $this->actAs($teacher, $organization)->withSession($session)->get("/superior{$query}")->assertOk()->viewData('page')['props']['years'],
            'label',
        );

        $this->assertSame(['2025/2026 Superior'], $units('?vista=unidades'));
        // O painel e os anos continuam a ver todos.
        $this->assertCount(2, $units(''));
        $this->assertCount(2, $units('?vista=anos'));
    }

    #[Test]
    public function an_account_with_both_levels_keeps_the_school_reachable_and_the_context_follows_the_selected_year(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Dois Níveis B');
        $this->grant($organization, $teacher);
        $higher = $this->higherYear($organization, '2026/2027 Superior', 'Instituição Fictícia A');
        $school = $this->schoolYear($organization);

        // Escola selecionada: menu da escola.
        $this->actAs($teacher, $organization)->post("/academic-years/{$school->ulid}/select")->assertRedirect();
        $this->assertFalse($this->props($teacher, $organization, '/dashboard', ['academic_year_id' => $school->id])['higherEducation']['active']);

        // Ano do superior lembrado: uma página da escola (os anos letivos) é SEMPRE da escola.
        // Decisão de 23/12 (o contexto é o da página): antes abria no contexto do superior.
        $session = ['academic_year_id' => $school->id, 'higher_education_academic_year_id' => $higher->id];
        $inSchool = $this->props($teacher, $organization, '/academic-years', $session);
        $this->assertFalse($inSchool['higherEducation']['active']);
        $this->assertTrue($this->props($teacher, $organization, '/superior', $session)['higherEducation']['active']);

        // Selecionar um ano da escola volta à escola e — decisão de 23/12 — já NÃO esquece o do superior.
        $this->actAs($teacher, $organization)->withSession($session)->post("/academic-years/{$school->ulid}/select")->assertRedirect();
        $this->assertSame($higher->id, session('higher_education_academic_year_id'));
        $this->assertSame($school->id, session('academic_year_id'));

        // «Ensino básico e secundário» (menu da conta): sai do superior, mantém os dois anos.
        $this->actAs($teacher, $organization)->withSession($session)->post('/academic-years/contexto/escola')->assertRedirect('/dashboard');
        $this->assertSame($higher->id, session('higher_education_academic_year_id'));
        $this->assertSame($school->id, session('academic_year_id'));
        $back = $this->props($teacher, $organization, '/dashboard', ['academic_year_id' => $school->id]);
        $this->assertFalse($back['higherEducation']['active']);
        $this->assertContains('classes', array_column($this->items($back), 'key'));
    }

    #[Test]
    public function a_remembered_higher_year_that_is_no_longer_accessible_falls_back_to_the_school(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Ano Alheio');
        $this->grant($organization, $teacher);
        $this->schoolYear($organization);
        [$other, $otherOrganization] = $this->personalAccount('Docente Alheio');
        $foreign = $this->higherYear($otherOrganization, '2026/2027 Superior', 'Instituição Alheia');

        $props = $this->props($teacher, $organization, '/dashboard', ['higher_education_academic_year_id' => $foreign->id]);

        $this->assertFalse($props['higherEducation']['active']);
        $this->assertContains('classes', array_column($this->items($props), 'key'));
    }

    // ------------------------------------------------------------------ fixtures

    private function grant(Organization $organization, User $operator): void
    {
        $operator->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($organization, $operator, ['higher_education'], 90, 'Piloto fictício');
        $this->acceptHigherEducationConditions($organization);
        $operator->forceFill(['is_platform_admin' => false])->save();
        app(Entitlements::class)->flush();
    }

    private function higherYear(Organization $organization, string $label, ?string $institution): AcademicYear
    {
        return $this->inTenant($organization, fn () => AcademicYear::factory()->recycle($organization)->create([
            'label' => $label,
            'education_level' => EducationLevel::Higher,
            'institution_name' => $institution,
            'starts_on' => substr($label, 0, 4).'-09-01',
            'ends_on' => ((int) substr($label, 0, 4) + 1).'-07-31',
        ]));
    }

    private function schoolYear(Organization $organization): AcademicYear
    {
        return $this->inTenant($organization, fn () => AcademicYear::query()->forSchool()->where('label', '2026/2027')->first()
            ?? AcademicYear::factory()->recycle($organization)->create(['label' => '2026/2027', 'starts_on' => '2026-09-14', 'ends_on' => '2027-06-30']));
    }

    #[Test]
    public function leaving_the_higher_education_context_needs_a_session_and_keeps_both_years(): void
    {
        // Sem sessão: nunca chega ao controlador.
        $this->post('/academic-years/contexto/escola')->assertRedirect('/login');

        [$teacher, $organization] = $this->personalAccount('Docente Fictícia Saída');
        $school = $this->inTenant($organization, fn () => AcademicYear::factory()->create(['organization_id' => $organization->id, 'label' => '2026/2027']));
        $higher = $this->inTenant($organization, fn () => AcademicYear::factory()->create(['organization_id' => $organization->id, 'label' => '2026/2027 Sup', 'education_level' => EducationLevel::Higher]));

        // A rota não recebe identificadores: não há nada de outra organização que possa aceitar.
        $this->actAs($teacher, $organization)
            ->withSession(['academic_year_id' => $school->id, 'higher_education_academic_year_id' => $higher->id])
            ->post('/academic-years/contexto/escola', ['academic_year' => 'qualquer', 'organization' => 'outra'])
            ->assertRedirect()
            // Decisão de 23/12: sair já não esquece o ano do superior — só regista que o último
            // contexto é o da escola.
            ->assertSessionHas('higher_education_academic_year_id', $higher->id)
            ->assertSessionHas('interface_context', 'school')
            ->assertSessionHas('academic_year_id', $school->id);
    }

    /**
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    private function props(User $user, Organization $organization, string $path, array $session = []): array
    {
        $response = $this->actAs($user, $organization)->withSession($session)->get($path);
        $this->assertSame(200, $response->getStatusCode(), $path);

        return $response->viewData('page')['props'];
    }

    /**
     * @param  array<string, mixed>  $props
     * @return list<array<string, mixed>>
     */
    private function items(array $props): array
    {
        return array_merge(...array_map(fn (array $section): array => $section['items'], $props['nav']['sections']));
    }
}
