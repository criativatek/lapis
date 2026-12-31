<?php

namespace Tests\Feature\PresentToSchool;

use App\Actions\Organizations\ActivateProTrial;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\Documents\SchoolPresentation\SchoolPresentationPdf;
use App\Services\Organizations\ChangeOrganizationPlan;
use App\Support\Seo\PublicPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * «Apresentar o Lapispro à minha escola»: um recurso
 * facultativo, público e de todos os planos, que só mostra. Aqui fica provado que qualquer pessoa
 * lhe chega — sem conta, no Base, no Pro e no período experimental — e que usá-lo, ou nunca o usar,
 * não escreve nada, não envia nada e não fala com ninguém lá fora.
 */
class PresentToSchoolTest extends TestCase
{
    use RefreshDatabase;

    private const PUBLIC_PATH = '/recursos/apresentar-a-minha-escola';

    private const SETTINGS_PATH = '/settings/apresentar-a-minha-escola';

    protected function setUp(): void
    {
        parent::setUp();

        config(['lapis.public_url' => 'https://lapispro.com']);
        // Nenhum pedido para fora: um pedido HTTP inesperado rebenta o teste.
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
    }

    #[Test]
    public function a_visitor_without_an_account_reads_the_page_and_reaches_the_pdf(): void
    {
        $this->get(self::PUBLIC_PATH)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('marketing/PresentToSchool')
                ->where('seoTitle', 'Apresentar o Lapispro à minha escola | Lapispro')
                ->where('siteUrl', 'https://lapispro.com')
                ->where('pdfUrl', '/'.SchoolPresentationPdf::PUBLIC_PATH.'?v='.SchoolPresentationPdf::UPDATED_ON)
                ->where('pdfSize', fn (?string $size): bool => $size !== null && str_ends_with($size, ' KB'))
                // Na página pública, nada sobre quem a abre.
                ->missing('teacherName'));

        // O PDF é um ficheiro estático, servido pelo servidor web sem passar pela aplicação.
        $file = SchoolPresentationPdf::publicFile();
        $this->assertFileExists($file);
        $this->assertStringStartsWith('%PDF-', (string) file_get_contents($file, length: 5));
    }

    #[Test]
    public function the_fixed_route_is_not_swallowed_by_the_guides_and_unknown_guides_still_404(): void
    {
        $this->get(self::PUBLIC_PATH)->assertOk();
        $this->get('/recursos/apresentar-a-minha-escola-x')->assertNotFound();
        $this->get('/recursos/calcular-classificacao-com-ponderacoes')->assertOk();
    }

    #[Test]
    public function it_is_a_declared_public_page_but_not_an_article(): void
    {
        $html = $this->get(self::PUBLIC_PATH)->assertOk()->getContent();

        $this->assertContains(self::PUBLIC_PATH, array_column(PublicPages::all(), 'path'));
        $this->assertStringContainsString('"@type":"BreadcrumbList"', (string) $html);
        // Um recurso, não um guia: sem Article com datas de publicação que não lhe pertencem.
        $this->assertStringNotContainsString('"@type":"Article"', (string) $html);
    }

    #[Test]
    public function a_teacher_on_the_base_plan_has_full_access_in_the_settings(): void
    {
        $user = User::factory()->create(['name' => 'Ana Exemplo']);

        $this->actingAs($user)
            ->get(self::SETTINGS_PATH)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('settings/PresentToSchool')
                ->where('siteUrl', 'https://lapispro.com')
                ->where('pdfUrl', SchoolPresentationPdf::publicUrl())
                // O nome da assinatura vem da conta já partilhada, não de uma prop nova.
                ->where('auth.user.name', 'Ana Exemplo'));
    }

    #[Test]
    public function a_teacher_on_the_pro_plan_has_full_access(): void
    {
        $user = User::factory()->create();
        app(ChangeOrganizationPlan::class)->to($user->personalOrganization()->fresh(), Plan::where('key', 'pro')->firstOrFail());

        $this->actingAs($user)->get(self::SETTINGS_PATH)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('settings/PresentToSchool'));
        $this->actingAs($user)->get(self::PUBLIC_PATH)->assertOk();
    }

    #[Test]
    public function a_teacher_in_the_trial_period_has_full_access(): void
    {
        $user = User::factory()->create();
        app(ActivateProTrial::class)->activate($user, $user->personalOrganization()->fresh());

        $this->actingAs($user)->get(self::SETTINGS_PATH)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('settings/PresentToSchool'));
    }

    #[Test]
    public function a_teacher_with_an_unverified_email_still_reaches_it(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get(self::SETTINGS_PATH)->assertOk();
    }

    #[Test]
    public function the_settings_page_needs_a_session_but_the_public_one_does_not(): void
    {
        $this->get(self::SETTINGS_PATH)->assertRedirect('/login');
        $this->get(self::PUBLIC_PATH)->assertOk();
    }

    #[Test]
    public function never_using_it_changes_nothing_and_using_it_writes_nothing(): void
    {
        $user = User::factory()->create();
        // A configuração da plataforma nasce na primeira leitura de qualquer página; não é deste recurso.
        PlatformSetting::current();
        $before = $this->tableCounts();

        // Quem nunca o usa: as Configurações abrem como sempre.
        $this->actingAs($user)->get('/settings/profile')->assertOk();

        // Quem o usa: as duas páginas, as vezes que quiser.
        $this->actingAs($user)->get(self::SETTINGS_PATH)->assertOk();
        $this->actingAs($user)->get(self::PUBLIC_PATH)->assertOk();
        $this->actingAs($user)->get(self::SETTINGS_PATH)->assertOk();

        // Nenhuma linha nova: nem auditoria, nem utilização, nem nada sobre a escola ou a Direção.
        $this->assertSame($before, $this->tableCounts());

        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    #[Test]
    public function it_works_with_the_ai_off_and_with_smtp_unreachable(): void
    {
        // A IA desligada é o estado por omissão dos testes; o SMTP aponta para nada.
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => '127.0.0.1',
            'mail.mailers.smtp.port' => 1,
        ]);

        $this->get(self::PUBLIC_PATH)->assertOk();
        $this->actingAs(User::factory()->create())->get(self::SETTINGS_PATH)->assertOk();

        $this->assertFileExists(SchoolPresentationPdf::publicFile());
    }

    #[Test]
    public function the_help_centre_has_the_article_with_the_way_in(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/help/account.present-to-school')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('help/Show')
                ->where('article.title', 'Apresentar o Lapispro à minha escola')
                ->where('article.action.href', self::SETTINGS_PATH));
    }

    /**
     * Quantas linhas tem cada tabela. Uma página que só mostra não muda nenhuma.
     *
     * @return array<string, int>
     */
    private function tableCounts(): array
    {
        $counts = [];

        // Só as tabelas da base de dados desta ligação: num servidor MySQL com outras bases, a listagem
        // sem esquema traz também as delas.
        $schema = DB::getSchemaBuilder();

        foreach ($schema->getTableListing($schema->getCurrentSchemaName(), schemaQualified: false) as $name) {
            if (in_array($name, ['sessions', 'cache', 'cache_locks', 'jobs'], true)) {
                continue;
            }

            $counts[$name] = DB::table($name)->count();
        }

        ksort($counts);

        return $counts;
    }
}
