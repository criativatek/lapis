<?php

namespace Tests\Feature\Help;

use App\Models\User;
use App\Support\Help\LapisCharacterContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A personagem «Lápis» é EXPERIMENTAL: desligada por omissão e ausente por rota de tudo o que
 * é avaliação, documentos, projeção ou demonstração.
 */
class LapisCharacterTest extends TestCase
{
    use RefreshDatabase;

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

        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('lapisCharacter.figure', true)
                ->where('lapisCharacter.newAccount', false)
                ->where('lapisCharacter.extended', false)
                ->has('lapisCharacter.articles')
                ->where('lapisCharacter.base', '/lapis-local')
                ->has('lapisCharacter.assets'));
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
            'higher-education.units.show', 'student-progress.student', 'self-assessments.show',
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

        $this->actingAs(User::factory()->create())
            ->get(route('instruments.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('lapisCharacter.figure', false)
                ->where('lapisCharacter.assets', []));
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
