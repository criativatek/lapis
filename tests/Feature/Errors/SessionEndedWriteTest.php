<?php

namespace Tests\Feature\Errors;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Gravar com a sessão terminada não pode trocar a página pela entrada: o texto escrito
 * perdia-se. Uma escrita do Inertia recebe 401 e o resto continua como estava.
 */
class SessionEndedWriteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['web', 'auth'])->group(function (): void {
            Route::match(['get', 'post', 'put', 'patch', 'delete'], '/_gravar', fn () => 'ok');
        });
    }

    #[Test]
    public function an_inertia_write_without_a_session_is_refused_in_place(): void
    {
        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            $this->withHeader('X-Inertia', 'true')
                ->{$method}('/_gravar')
                ->assertStatus(401)
                ->assertSee('data-lapispro-error="401"', false);
        }
    }

    #[Test]
    public function navigating_and_plain_requests_still_go_to_the_login(): void
    {
        $this->withHeader('X-Inertia', 'true')->get('/_gravar')->assertRedirect(route('login'));
        $this->flushHeaders()->post('/_gravar')->assertRedirect(route('login'));
        $this->withHeader('X-Inertia', 'true')->post(route('logout'))->assertRedirect(route('login'));
    }
}
