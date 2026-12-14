<?php

namespace Tests\Feature\Errors;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * As páginas de erro falam português, dão um caminho de volta e mostram a razão que a aplicação
 * escreveu — nunca a do framework, nem a de um erro interno.
 */
class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        Route::middleware('web')->group(function (): void {
            Route::get('/_erro/{status}', fn (int $status) => abort($status, (string) request()->query('razao', '')));
            Route::get('/_recusa', fn () => throw new AuthorizationException);
            Route::get('/_falha', fn () => throw new RuntimeException('SQLSTATE: segredo interno'));
            Route::get('/_assinada', fn () => 'ok')->middleware('signed')->name('qa.signed');
            Route::getRoutes()->refreshNameLookups();
        });
    }

    private function assertErrorPage(TestResponse $response, int $status, string $title): void
    {
        $response->assertStatus($status)
            ->assertSee('<html lang="pt-PT"', false)
            ->assertSee("data-lapispro-error=\"{$status}\"", false)
            ->assertSee("<title>{$title} - Lapispro</title>", false)
            ->assertSee("<h1>{$title}</h1>", false);

        foreach (['Forbidden', 'Not Found', 'Page Expired', 'Too Many', 'Server Error', 'Service Unavailable', 'unauthorized', 'Unauthorized', 'Oops'] as $english) {
            $response->assertDontSee($english);
        }
    }

    /** @return array<string, array{int, string}> */
    public static function statuses(): array
    {
        return [
            '400' => [400, 'Não foi possível concluir'],
            '401' => [401, 'Inicie sessão para continuar'],
            '402' => [402, 'Não foi possível concluir'],
            '403' => [403, 'Acesso não permitido'],
            '404' => [404, 'Página não encontrada'],
            '405' => [405, 'Esta ação não está disponível'],
            '409' => [409, 'Não foi possível concluir'],
            '413' => [413, 'O envio é demasiado grande'],
            '419' => [419, 'A página expirou'],
            '422' => [422, 'Não foi possível concluir'],
            '429' => [429, 'Demasiados pedidos seguidos'],
            '500' => [500, 'Ocorreu um erro'],
            '502' => [502, 'Ocorreu um erro'],
            '503' => [503, 'Voltamos já'],
        ];
    }

    #[Test]
    #[DataProvider('statuses')]
    public function every_error_page_is_in_portuguese_with_a_way_out(int $status, string $title): void
    {
        $anonymous = $this->get("/_erro/{$status}");
        $this->assertErrorPage($anonymous, $status, $title);

        // A navegação do Inertia recebe a mesma página, que o cliente mostra num diálogo.
        $this->assertErrorPage($this->get("/_erro/{$status}", ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) Inertia::getVersion(), 'Accept' => 'text/html, application/xhtml+xml', 'X-Requested-With' => 'XMLHttpRequest']), $status, $title);

        $signedIn = $this->actingAs(User::factory()->create())->get("/_erro/{$status}");
        $this->assertErrorPage($signedIn, $status, $title);

        if ($status === 503) {
            $signedIn->assertSee('<a href="">Tentar novamente</a>', false)->assertDontSee('href="/dashboard"', false);

            return;
        }

        $signedIn->assertSee('<a href="/dashboard">Ir para o Painel</a>', false);
        $anonymous->assertSee('<a href="/">Ir para a página inicial</a>', false);
    }

    #[Test]
    public function the_reason_given_by_the_application_is_shown_and_the_framework_one_is_not(): void
    {
        $this->get('/_erro/403?razao='.urlencode('O seu plano não inclui <b>este</b> módulo.'))
            ->assertForbidden()
            ->assertSee('O seu plano não inclui <b>este</b> módulo.')
            ->assertDontSee('<b>este</b>', false);
        $this->get('/_erro/409?razao='.urlencode('A grelha ainda está em preparação.'))->assertSee('A grelha ainda está em preparação.');

        $this->get('/_recusa')->assertForbidden()
            ->assertDontSee('unauthorized')
            ->assertSee('Não tem permissão para abrir esta página ou fazer esta ação.');

        // Uma razão real da aplicação, de ponta a ponta.
        $this->actingAs(User::factory()->create())->get('/admin')
            ->assertForbidden()->assertSee('Acesso reservado a administradores da plataforma.');
    }

    #[Test]
    public function an_internal_failure_never_shows_its_message(): void
    {
        $response = $this->get('/_falha');

        $this->assertErrorPage($response, 500, 'Ocorreu um erro');
        $response->assertDontSee('segredo interno')->assertDontSee('SQLSTATE');

        $this->get('/_erro/500?razao=segredo')->assertDontSee('segredo');
        $this->get('/_erro/404?razao=segredo')->assertDontSee('segredo');
    }

    #[Test]
    public function in_development_the_exception_screen_is_kept(): void
    {
        config(['app.debug' => true]);

        $this->get('/_falha')->assertStatus(500)->assertSee('segredo interno')->assertDontSee('<main data-lapispro-error', false);
    }

    #[Test]
    public function an_unknown_address_offers_both_ways_out(): void
    {
        $response = $this->get('/endereco-que-nao-existe');

        $this->assertErrorPage($response, 404, 'Página não encontrada');
        $response->assertSee('href="/dashboard"', false)->assertSee('href="/"', false);
    }

    #[Test]
    public function an_expired_link_says_so(): void
    {
        $this->get(URL::temporarySignedRoute('qa.signed', now()->subMinute()))
            ->assertForbidden()->assertSee('Esta ligação já não é válida')->assertDontSee('signature.');
    }

    #[Test]
    public function json_answers_keep_the_shape_and_text_the_client_already_reads(): void
    {
        // CalendarRegularizeDialog.vue compara com esta frase exata.
        $this->getJson('/_recusa')->assertForbidden()->assertExactJson(['message' => 'This action is unauthorized.']);
        $this->getJson('/_erro/403?razao=Motivo')->assertForbidden()->assertExactJson(['message' => 'Motivo']);
        $this->getJson('/_falha')->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
    }

    #[Test]
    public function the_maintenance_page_can_be_rendered_without_an_exception_or_assets(): void
    {
        // É o que `artisan down --render="errors::503"` faz: gera o HTML e serve-o sem a aplicação.
        $html = view('errors.503', ['retryAfter' => 60])->render();

        $this->assertStringContainsString('Voltamos já', $html);
        $this->assertStringContainsString('href=""', $html);
        $this->assertDoesNotMatchRegularExpression('/<script|<link|src=|https?:/', $html);
    }
}
