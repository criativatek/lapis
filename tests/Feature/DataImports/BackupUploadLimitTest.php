<?php

namespace Tests\Feature\DataImports;

use App\Http\Controllers\DataImportController;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Organization;
use App\Models\User;
use App\Support\Backup\EncryptedBackup;
use App\Support\Backup\UploadLimit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * O LIMITE REAL DO CARREGAMENTO DAS CÓPIAS (`UploadLimit`): o menor entre o da aplicação e o que o
 * servidor deixa passar. O carregamento e a exportação usam-no, e um pedido maior do que o servidor
 * aceita chega ao professor como uma explicação, nunca como um 413.
 */
class BackupUploadLimitTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    protected function tearDown(): void
    {
        UploadLimit::fakeIni(null);

        parent::tearDown();
    }

    /** @return array{0: User, 1: Organization} */
    private function teacher(): array
    {
        $user = User::factory()->create();
        $organization = $user->personalOrganization();
        $this->subscribeOrganizationTo($organization, 'pro');

        return [$user, $organization];
    }

    #[Test]
    public function the_limit_is_the_smallest_of_the_application_php_and_the_configured_web_server(): void
    {
        UploadLimit::fakeIni(['upload_max_filesize' => '2G', 'post_max_size' => '0']);
        $this->assertSame(DataImportController::MAX_UPLOAD_KILOBYTES * 1024, UploadLimit::bytes(), 'Sem limite do PHP, vale o da aplicação.');

        UploadLimit::fakeIni(['upload_max_filesize' => '100M', 'post_max_size' => '100M']);
        $this->assertSame(100 * 1024 * 1024 - 64 * 1024, UploadLimit::bytes(), 'O post_max_size deixa espaço para o resto do formulário.');
        $this->assertSame('99 MB', UploadLimit::label(), 'Um limite arredonda-se para baixo: nunca se promete mais do que passa.');
        $this->assertSame('100 MB', UploadLimit::label(100 * 1024 * 1024 - 1, roundUp: true), 'O tamanho de um ficheiro arredonda-se para cima.');

        UploadLimit::fakeIni(['upload_max_filesize' => '40M', 'post_max_size' => '100M']);
        $this->assertSame(40 * 1024 * 1024, UploadLimit::bytes());

        config(['lapis.backup.web_server_max_upload_mb' => 10]);
        $this->assertSame(10 * 1024 * 1024 - 64 * 1024, UploadLimit::bytes(), 'O limite do servidor web, quando configurado, também conta.');

        $this->assertSame(512 * 1024, UploadLimit::iniBytes('512K'));
        $this->assertSame(1024 * 1024 * 1024, UploadLimit::iniBytes('1G'));
        $this->assertNull(UploadLimit::iniBytes('0'));
    }

    #[Test]
    public function the_import_page_says_the_limit_before_sending(): void
    {
        UploadLimit::fakeIni(['upload_max_filesize' => '100M', 'post_max_size' => '100M']);
        [$user, $organization] = $this->teacher();

        $this->actingAs($user)->withSession(['organization_id' => $organization->id])->get('/data-imports/create')
            ->assertInertia(fn ($page) => $page->where('maxUploadBytes', UploadLimit::bytes())->where('maxUploadLabel', '99 MB')->where('tooLarge', null));
    }

    /** At the boundary the two numbers never read the same. */
    #[Test]
    public function a_copy_just_over_the_limit_never_reads_as_the_limit(): void
    {
        UploadLimit::fakeIni(['upload_max_filesize' => '100M', 'post_max_size' => '100M']);
        [$user, $organization] = $this->teacher();

        $file = UploadedFile::fake()->create('copia.zip', 100 * 1024, 'application/zip');

        $this->actingAs($user)->withSession(['organization_id' => $organization->id])
            ->post('/data-imports', ['file' => $file])
            ->assertSessionHasErrors(['file' => 'Esta cópia tem 100 MB e este servidor só aceita cópias até 99 MB no restauro. Se a exportou com fotografias, exporte-a de novo sem fotografias; a cópia continua a abrir fora do Lapispro (veja a ajuda «Exportar os seus dados»).']);
    }

    /** Only a file over `upload_max_filesize` is «too big»: an interrupted send is asked again, as it is. */
    #[Test]
    public function a_send_that_did_not_finish_is_not_called_too_big(): void
    {
        [$user, $organization] = $this->teacher();
        $path = tempnam(sys_get_temp_dir(), 'parcial');
        file_put_contents($path, 'PK');

        foreach ([UPLOAD_ERR_PARTIAL, UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE] as $error) {
            $this->actingAs($user)->withSession(['organization_id' => $organization->id])
                ->post('/data-imports', ['file' => new UploadedFile($path, 'copia.zip', 'application/zip', $error, true)])
                ->assertSessionHasErrors(['file' => 'O carregamento da cópia não terminou. Tente novamente.']);
        }

        $this->actingAs($user)->withSession(['organization_id' => $organization->id])
            ->post('/data-imports', ['file' => new UploadedFile($path, 'copia.zip', 'application/zip', UPLOAD_ERR_INI_SIZE, true)])
            ->assertSessionHasErrors('file');
        $this->assertStringContainsString('exporte-a de novo sem fotografias', (string) session('errors')?->first('file'));
    }

    #[Test]
    public function a_copy_bigger_than_the_limit_is_refused_with_a_clear_message(): void
    {
        UploadLimit::fakeIni(['upload_max_filesize' => '1M', 'post_max_size' => '8M']);
        [$user, $organization] = $this->teacher();

        $file = UploadedFile::fake()->create('copia.zip', 2048, 'application/zip');

        $this->actingAs($user)->withSession(['organization_id' => $organization->id])
            ->post('/data-imports', ['file' => $file])
            ->assertSessionHasErrors(['file' => 'Esta cópia tem 2 MB e este servidor só aceita cópias até 1 MB no restauro. Se a exportou com fotografias, exporte-a de novo sem fotografias; a cópia continua a abrir fora do Lapispro (veja a ajuda «Exportar os seus dados»).']);

        $this->assertSame(0, DataImport::withoutGlobalScope('organization')->count());
    }

    /** A request bigger than the server's `post_max_size` never reaches the controller: no 413, a clear page. */
    #[Test]
    public function a_request_bigger_than_the_server_takes_comes_back_to_the_import_page_with_the_reason(): void
    {
        [$user, $organization] = $this->teacher();
        $tooBig = (UploadLimit::iniBytes(ini_get('post_max_size')) ?? PHP_INT_MAX - 1) + 1;

        $this->actingAs($user)->withSession(['organization_id' => $organization->id])
            ->call('POST', '/data-imports', [], [], [], ['CONTENT_LENGTH' => (string) $tooBig])
            ->assertRedirect(route('data-imports.create', ['erro' => 'tamanho']));

        $this->actingAs($user)->withSession(['organization_id' => $organization->id])->get('/data-imports/create?erro=tamanho')
            ->assertInertia(fn ($page) => $page->where('tooLarge', fn (?string $message): bool => $message !== null && str_contains($message, 'exporte-a de novo sem fotografias')));
    }

    /**
     * As a browser does it: the session travels in the encrypted cookie and nothing carries over
     * in memory between requests. The handler runs before the cookies are decrypted, so the
     * reason must not depend on the session (a flash there would be lost).
     */
    #[Test]
    public function the_reason_reaches_the_teacher_with_the_real_session_cookie(): void
    {
        config(['session.driver' => 'file']);
        [$user] = $this->teacher();
        $name = (string) config('session.cookie');

        $forget = function (): void {
            $this->app['session']->forgetDrivers();
            $this->app->forgetInstance('session.store');
            $this->defaultCookies = [];
            $this->unencryptedCookies = [];
        };

        $forget();
        $first = $this->actingAs($user)->get('/data-imports/create')->assertOk();
        $cookie = (string) $first->getCookie($name, false)?->getValue();

        $forget();
        $post = $this->call('POST', '/data-imports', [], [$name => $cookie], [], ['CONTENT_LENGTH' => (string) (PHP_INT_MAX - 1)]);
        $post->assertRedirect(route('data-imports.create', ['erro' => 'tamanho']));

        $forget();
        $this->call('GET', (string) $post->headers->get('Location'), [], [$name => $cookie])
            ->assertInertia(fn ($page) => $page->where('tooLarge', fn (?string $message): bool => $message !== null && str_contains($message, 'exporte-a de novo sem fotografias')));
    }

    #[Test]
    public function an_export_bigger_than_the_limit_says_so_before_downloading(): void
    {
        Storage::fake('local');
        UploadLimit::fakeIni(['upload_max_filesize' => '1K', 'post_max_size' => '8M']);
        [$user, $organization] = $this->teacher();

        $this->actingAs($user)->withSession(['organization_id' => $organization->id])
            ->post('/data-exports', ['protect' => false])->assertRedirect('/data-exports');
        $this->assertStringContainsString('não poderá ser reposta pelo carregamento do Lapispro', (string) (session('inertia.flash_data')['toast']['message'] ?? ''));

        $this->actingAs($user)->withSession(['organization_id' => $organization->id])->get('/data-exports')
            ->assertInertia(fn ($page) => $page->where('exports.0.too_big_to_restore', true)->where('restoreLimitLabel', '1 KB'));

        UploadLimit::fakeIni(['upload_max_filesize' => '100M', 'post_max_size' => '100M']);
        $this->actingAs($user)->withSession(['organization_id' => $organization->id])->get('/data-exports')
            ->assertInertia(fn ($page) => $page->where('exports.0.too_big_to_restore', false));
    }

    #[Test]
    public function a_protected_export_bigger_than_the_limit_says_so_in_the_key_panel(): void
    {
        if (! EncryptedBackup::supported()) {
            $this->markTestSkipped('Sem AES-256 nesta instalação.');
        }

        Storage::fake('local');
        UploadLimit::fakeIni(['upload_max_filesize' => '1K', 'post_max_size' => '8M']);
        [$user, $organization] = $this->teacher();
        $password = 'frase longa e secreta 2027';

        $this->actingAs($user)->withSession(['organization_id' => $organization->id])
            ->post('/data-exports', ['protect' => true, 'backup_password' => $password, 'backup_password_confirmation' => $password])
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('sealed.too_big_to_restore', true));

        $this->assertTrue(DataExport::withoutGlobalScope('organization')->latest('id')->firstOrFail()->encrypted);
    }
}
