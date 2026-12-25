<?php

namespace Tests\Feature\Privacy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * On a shared school computer, «Atrás» after «Terminar sessão» must not redraw the teacher's
 * pages: they stay out of the browser's caches, Inertia keeps them encrypted in the history,
 * and the key is thrown away when the session ends.
 */
class SignedInPagesArePrivateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['web', 'auth'])->group(function (): void {
            Route::get('/_test/download', fn () => response()->streamDownload(
                fn () => print ('a;b'),
                'pauta.csv',
                ['Cache-Control' => 'private, max-age=0, must-revalidate'],
            ));
            Route::get('/_test/photo', fn () => Storage::disk('local')->response('photo.jpg'));
            Route::get('/_test/attachment', fn () => response('%PDF', 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="ficha.pdf"',
            ]));
        });
    }

    #[Test]
    public function a_signed_in_page_is_kept_out_of_the_browser_caches(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    #[Test]
    public function an_inertia_visit_of_a_signed_in_page_is_kept_out_of_the_caches_too(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'), ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    #[Test]
    public function a_signed_in_page_is_kept_encrypted_in_the_browser_history(): void
    {
        $page = $this->actingAs(User::factory()->create())
            ->get('http://localhost/dashboard')
            ->viewData('page');

        // Loopback over plain HTTP: the browser treats the machine itself as a secure context.
        $this->assertTrue($page['encryptHistory'] ?? false);
    }

    #[Test]
    public function over_https_the_history_is_encrypted_on_any_host(): void
    {
        $page = $this->actingAs(User::factory()->create())
            ->get('https://escola.example/dashboard')
            ->viewData('page');

        $this->assertTrue($page['encryptHistory'] ?? false);
    }

    #[Test]
    public function over_plain_http_on_another_host_the_history_is_not_encrypted_but_the_page_is_still_not_cached(): void
    {
        // The browser refuses to encrypt outside a secure context, and Inertia would then
        // stop writing the history at all: the app would stall on every visit.
        config(['app.url' => 'http://lapis.test']);
        $response = $this->actingAs(User::factory()->create())->get('http://lapis.test/dashboard');

        $this->assertArrayNotHasKey('encryptHistory', $response->viewData('page'));
        $response->assertHeader('Cache-Control', 'no-store, private');
    }

    #[Test]
    public function behind_a_proxy_that_hides_https_the_applications_own_https_address_counts(): void
    {
        config(['app.url' => 'https://lapispro.example']);

        // The proxy did not say HTTPS, but the browser is on the application's https address.
        $page = $this->actingAs(User::factory()->create())
            ->get('http://lapispro.example/dashboard')
            ->viewData('page');

        $this->assertTrue($page['encryptHistory'] ?? false);
    }

    #[Test]
    public function the_applications_https_address_does_not_count_for_another_host(): void
    {
        config(['app.url' => 'https://lapispro.example']);

        // Another host over plain HTTP is not that address: no encryption.
        $page = $this->actingAs(User::factory()->create())
            ->get('http://outra-escola.example/dashboard')
            ->viewData('page');

        $this->assertArrayNotHasKey('encryptHistory', $page);
    }

    #[Test]
    public function an_image_shown_inline_such_as_a_students_photo_is_kept_out_of_the_caches(): void
    {
        Storage::fake('local')->put('photo.jpg', 'fake-bytes');

        $this->actingAs(User::factory()->create())
            ->get('/_test/photo')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    #[Test]
    public function the_public_pages_keep_their_ordinary_caching(): void
    {
        foreach (['/', route('login')] as $url) {
            $response = $this->get($url)->assertOk();

            $this->assertStringNotContainsString('no-store', (string) $response->headers->get('Cache-Control'), $url);
            $this->assertArrayNotHasKey('encryptHistory', $response->viewData('page'), $url);
        }
    }

    #[Test]
    public function files_the_teacher_downloads_keep_their_own_headers(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/_test/download')->assertOk()
            ->assertHeader('Cache-Control', 'max-age=0, must-revalidate, private');
        $this->get('/_test/attachment')->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="ficha.pdf"')
            ->assertHeader('Cache-Control', 'no-cache, private');
    }

    #[Test]
    public function signing_out_and_reaching_the_login_page_both_throw_the_history_key_away(): void
    {
        $this->actingAs(User::factory()->create())->post(route('logout'))->assertRedirect(route('home'));
        $this->assertTrue($this->get(route('home'))->viewData('page')['clearHistory'] ?? false);

        // A session that simply ran out ends on the login page, without «Terminar sessão».
        $this->assertTrue($this->get(route('login'))->viewData('page')['clearHistory'] ?? false);
    }
}
