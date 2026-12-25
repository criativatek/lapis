<?php

namespace Tests\Feature;

use App\Http\Controllers\ChangelogController;
use App\Models\User;
use App\Support\Changelog\ChangelogParser;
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
                        $this->assertStringStartsNotWith('Documentação', $section['category'], "v{$entry['version']}");
                        $this->assertNotEmpty($section['items']);

                        foreach ($section['items'] as $item) {
                            $this->assertStringNotContainsString("\n", $item);
                        }
                    }
                }

                // Só as versões mais recentes: o histórico inteiro eram ~1 MB por página.
                $this->assertLessThanOrEqual(ChangelogController::RECENT_RELEASES, count($entries));
                $this->assertSame(
                    array_slice(array_map(
                        fn ($entry) => $entry->version,
                        (new ChangelogParser)->parse(base_path('CHANGELOG.md')),
                    ), 0, ChangelogController::RECENT_RELEASES),
                    array_column($entries, 'version'),
                );
            });
    }

    #[Test]
    public function a_guest_is_redirected_to_login(): void
    {
        $this->get('/novidades')->assertRedirect('/login');
    }
}
