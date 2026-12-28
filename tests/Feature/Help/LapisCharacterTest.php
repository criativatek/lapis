<?php

namespace Tests\Feature\Help;

use App\Models\User;
use App\Support\Help\LapisCharacterContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A personagem «Lápis»: interruptor desligado por omissão, presença «Discreta» quando o professor
 * nunca escolheu (as escolhas expressas preservam-se), ausente por rota de tudo
 * o que é avaliação, documentos, projeção ou demonstração, e sem figura quando faltam os
 * recursos privados.
 */
class LapisCharacterTest extends TestCase
{
    use RefreshDatabase;

    private const DIRECTORY = 'lapis-testes';

    protected function setUp(): void
    {
        parent::setUp();

        config(['lapis.character.assets' => self::DIRECTORY]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(public_path(self::DIRECTORY));

        parent::tearDown();
    }

    /** Ficheiros vazios com os nomes certos: os verdadeiros são privados. */
    private function publishAssets(): void
    {
        File::ensureDirectoryExists(public_path(self::DIRECTORY));

        foreach (LapisCharacterContext::REQUIRED_ASSETS as $file) {
            File::put(public_path(self::DIRECTORY.'/'.$file), '');
        }
    }

    #[Test]
    public function the_key_is_off_by_default(): void
    {
        $this->assertFalse(config('lapis.character.enabled'));
        $this->assertFalse(LapisCharacterContext::showsOn('dashboard'));
    }

    #[Test]
    public function with_the_key_off_no_page_receives_anything(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->missing('lapisCharacter'));
    }

    #[Test]
    public function with_the_key_on_an_ordinary_page_receives_the_help_without_ai(): void
    {
        config(['lapis.character.enabled' => true]);
        $this->publishAssets();

        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('lapisCharacter.available', true)
                ->where('lapisCharacter.figure', true)
                ->where('lapisCharacter.presence', 'discreto')
                ->where('lapisCharacter.active', true)
                ->where('lapisCharacter.newAccount', false)
                ->has('lapisCharacter.articles')
                ->where('lapisCharacter.base', '/'.self::DIRECTORY));
    }

    #[Test]
    public function without_every_private_file_there_is_help_but_no_figure(): void
    {
        config(['lapis.character.enabled' => true]);
        $this->publishAssets();
        File::delete(public_path(self::DIRECTORY.'/'.LapisCharacterContext::REQUIRED_ASSETS[0]));

        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('lapisCharacter.available', false)
                ->where('lapisCharacter.active', false)
                ->where('lapisCharacter.figure', false));
    }

    #[Test]
    public function the_presence_belongs_to_the_account_and_never_to_the_next_teacher(): void
    {
        config(['lapis.character.enabled' => true]);
        $first = User::factory()->create();
        $second = User::factory()->create();

        $this->actingAs($first)
            ->from(route('appearance.edit'))
            ->put(route('settings.lapis-presence.update'), ['presence' => 'completo'])
            ->assertRedirect(route('appearance.edit'));

        $this->assertSame('completo', $first->refresh()->lapis_presence);
        $this->assertNull($second->refresh()->lapis_presence);

        $this->actingAs($first)->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('lapisCharacter.presence', 'completo'));
        $this->actingAs($second)->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('lapisCharacter.presence', 'discreto'));
    }

    /** @return array<string, array{string|null, bool}> */
    public static function presences(): array
    {
        return ['sem escolha' => [null, true], 'desligada' => ['desligado', false], 'discreta' => ['discreto', true], 'completa' => ['completo', true]];
    }

    /**
     * DEC-RESP-20261228-AH: sem escolha (NULL, ou um valor ilegível) é «Discreta»; as escolhas
     * expressas «Completa» e «Desligada» preservam-se e não são reescritas.
     *
     * @return array<string, array{string|null, string, bool}>
     */
    public static function defaults(): array
    {
        return [
            'sem escolha' => [null, 'discreto', true],
            'valor ilegível' => ['sempre', 'discreto', true],
            'desligada por escolha' => ['desligado', 'desligado', false],
            'completa por escolha' => ['completo', 'completo', true],
        ];
    }

    #[Test]
    #[DataProvider('defaults')]
    public function without_a_choice_the_presence_is_discreet_and_a_choice_is_kept(?string $stored, string $presence, bool $active): void
    {
        config(['lapis.character.enabled' => true]);
        $this->publishAssets();
        $user = User::factory()->create(['lapis_presence' => $stored]);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('lapisCharacter.presence', $presence)
                ->where('lapisCharacter.active', $active)
                ->where('lapisCharacter.figure', true));

        // Ler a página não grava nada: a ausência de escolha continua a ser NULL.
        $this->assertSame($stored, $user->refresh()->lapis_presence);
    }

    #[Test]
    public function without_a_choice_an_excluded_route_still_has_no_figure(): void
    {
        config(['lapis.character.enabled' => true]);
        $this->publishAssets();

        $this->actingAs(User::factory()->create(['lapis_presence' => null]))
            ->get(route('instruments.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('lapisCharacter.presence', 'discreto')
                ->where('lapisCharacter.figure', false));
    }

    #[Test]
    #[DataProvider('presences')]
    public function the_presence_decides_whether_the_character_is_active(?string $presence, bool $active): void
    {
        config(['lapis.character.enabled' => true]);
        $this->publishAssets();

        $this->actingAs(User::factory()->create(['lapis_presence' => $presence]))
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('lapisCharacter.active', $active));
    }

    #[Test]
    public function an_unknown_presence_is_refused_and_a_guest_cannot_write(): void
    {
        config(['lapis.character.enabled' => true]);

        $this->put(route('settings.lapis-presence.update'), ['presence' => 'completo'])->assertRedirect(route('login'));

        $user = User::factory()->create();
        $this->actingAs($user)->put(route('settings.lapis-presence.update'), ['presence' => 'sempre'])->assertSessionHasErrors('presence');
        $this->assertNull($user->refresh()->lapis_presence);
    }

    #[Test]
    public function with_the_key_off_the_presence_cannot_be_written(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->put(route('settings.lapis-presence.update'), ['presence' => 'completo'])->assertNotFound();
        $this->assertNull($user->refresh()->lapis_presence);
    }

    #[Test]
    public function a_guest_receives_nothing_even_with_the_key_on(): void
    {
        config(['lapis.character.enabled' => true]);

        $this->get(route('login'))->assertOk()->assertInertia(fn (Assert $page) => $page->missing('lapisCharacter'));
    }

    /** @return array<string, array{string}> */
    public static function excludedRoutes(): array
    {
        $names = [
            'instruments.index', 'instruments.grid', 'instruments.show', 'instruments.grid-document',
            'assessments.show', 'correction-imports.edit', 'results.index', 'results.summary',
            'results.statistics', 'interim-assessments.show', 'assessment-moments.synthesis',
            'assessment-analysis.show', 'evaluation-sheets.show', 'classifications.show',
            'higher-education.units.show', 'higher-education.grids.show', 'higher-education.grids.structure',
            'higher-education.grids.review', 'student-progress.student', 'self-assessments.show',
            'reports.show', 'reports.export.pdf', 'accompaniment.syntheses.show', 'lessons.service-report',
            'student-progress.print', 'classroom.index', 'demo.index', 'demo.sheet',
        ];

        return array_combine($names, array_map(fn (string $name): array => [$name], $names));
    }

    #[Test]
    #[DataProvider('excludedRoutes')]
    public function the_character_is_absent_from_assessment_documents_and_projection(string $routeName): void
    {
        config(['lapis.character.enabled' => true]);

        // A rota existe mesmo: um nome mudado não pode tirar a ausência sem ninguém ver.
        $this->assertTrue(Route::has($routeName), $routeName);
        $this->assertFalse(LapisCharacterContext::showsOn($routeName), $routeName);
    }

    #[Test]
    public function it_shows_on_welcome_and_setup_pages_and_never_on_an_unnamed_route(): void
    {
        config(['lapis.character.enabled' => true]);

        foreach (['dashboard', 'subjects.index', 'classes.index', 'classes.create', 'classes.show', 'help.index'] as $name) {
            $this->assertTrue(Route::has($name), $name);
            $this->assertTrue(LapisCharacterContext::showsOn($name), $name);
        }

        $this->assertFalse(LapisCharacterContext::showsOn(null));
    }

    #[Test]
    public function an_assessment_page_still_gets_help_but_no_figure(): void
    {
        config(['lapis.character.enabled' => true]);
        $this->publishAssets();

        $this->actingAs(User::factory()->create())
            ->get(route('instruments.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('lapisCharacter.figure', false));
    }

    #[Test]
    public function only_accounts_created_after_the_configured_date_count_as_new(): void
    {
        config(['lapis.character.enabled' => true, 'lapis.character.new_accounts_since' => now()->subDay()->toDateString()]);

        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('lapisCharacter.newAccount', true));

        $this->actingAs(User::factory()->create(['created_at' => now()->subYear()]))
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('lapisCharacter.newAccount', false));
    }

    #[Test]
    public function a_badly_written_new_accounts_date_is_logged_and_nobody_is_new(): void
    {
        config(['lapis.character.enabled' => true, 'lapis.character.new_accounts_since' => '26 de dezembro']);
        Log::spy();

        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('lapisCharacter.newAccount', false));

        Log::shouldHaveReceived('warning')->once();
    }

    #[Test]
    public function every_pattern_still_matches_at_least_one_route(): void
    {
        $names = array_filter(array_map(
            fn (\Illuminate\Routing\Route $route): ?string => $route->getName(),
            Route::getRoutes()->getRoutes(),
        ));

        // `*.print`, `*.exports.*` e afins são redes para rotas futuras: não têm de acertar hoje.
        $safetyNets = ['*.print', '*.exports.*', '*.docx', '*.export', '*.pdf', 'exports.*'];

        foreach (array_diff(LapisCharacterContext::EXCLUDED_ROUTES, $safetyNets) as $pattern) {
            $this->assertNotEmpty(
                array_filter($names, fn (string $name): bool => Str::is($pattern, $name)),
                $pattern,
            );
        }
    }
}
