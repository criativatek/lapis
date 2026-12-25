<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ChangelogTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_logged_in_user_can_view_the_changelog_without_a_resolved_organization(): void
    {
        $user = User::factory()->create();

        // Deliberately no organization/tenant set up for this user — the
        // changelog is not tenant data, so this must not throw
        // TenantNotResolvedException.
        $this->actingAs($user)
            ->get('/novidades')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('changelog/Index')->has('entries'));
    }

    #[Test]
    public function the_page_shows_teacher_facing_sections_only_and_whole_bullets(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/novidades')
            ->assertOk()
            ->assertInertia(function ($page): void {
                $entries = $page->toArray()['props']['entries'];
                $this->assertNotEmpty($entries);

                foreach ($entries as $entry) {
                    $this->assertNotEmpty($entry['sections'], "v{$entry['version']} sem secções visíveis");

                    foreach ($entry['sections'] as $section) {
                        // `### Interno` é para a equipa, não para o professor.
                        $this->assertNotSame('Interno', $section['category'], "v{$entry['version']}");
                        $this->assertNotEmpty($section['items']);

                        foreach ($section['items'] as $item) {
                            $this->assertStringNotContainsString("\n", $item);
                        }
                    }
                }

                $latest = array_values(array_filter($entries, fn (array $entry): bool => $entry['version'] === '0.334.8'))[0] ?? null;
                $this->assertIsArray($latest);
                $this->assertContains(
                    '**Critérios de correção na «Análise do instrumento»** (DR-5): a questão com critérios mostra o '
                        .'mesmo indicador da grelha; o texto lê-se a pedido e não viaja com a página; o observador só lê (#477).',
                    $latest['sections'][0]['items'],
                );
            });
    }

    #[Test]
    public function a_guest_is_redirected_to_login(): void
    {
        $this->get('/novidades')->assertRedirect('/login');
    }
}
