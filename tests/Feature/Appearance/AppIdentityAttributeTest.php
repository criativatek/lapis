<?php

namespace Tests\Feature\Appearance;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A identidade visual da aplicação (`<html data-app>`) veste só a área autenticada: as
 * páginas públicas e as de entrada ficam como estavam (ver resources/js/lib/appShell.ts).
 */
class AppIdentityAttributeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_signed_in_application_carries_the_identity(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee(' data-app', false);
    }

    public function test_public_and_sign_in_pages_do_not(): void
    {
        foreach (['/', '/planos', '/privacidade', '/login'] as $path) {
            $this->assertStringNotContainsString(' data-app>', (string) $this->get($path)->assertOk()->getContent(), $path);
        }
    }

    public function test_the_landing_page_keeps_its_own_look_when_signed_in(): void
    {
        $response = $this->actingAs(User::factory()->create())->get('/planos')->assertOk();

        $this->assertStringNotContainsString(' data-app>', (string) $response->getContent());
    }
}
