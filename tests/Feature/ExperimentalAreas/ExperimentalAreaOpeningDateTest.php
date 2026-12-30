<?php

namespace Tests\Feature\ExperimentalAreas;

use App\Models\Accompaniment;
use App\Models\CapabilityGrant;
use App\Models\ExperimentalAccessRequest;
use App\Models\ExperimentalAccessRequestStatus;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\ExperimentalAreas\ExperimentalAreaConditions;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\PrivacyVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A abertura da experimentação da Educação Especial e Inclusão no dia da data legal, com a
 * configuração de abertura: o modo `request`, o fim a 31/08/2027 e a data legal da área a 04/01/2027,
 * a mesma do Ensino Superior.
 *
 * - Na véspera (03/01, 23:59 em Lisboa) está tudo fechado, mesmo com `request`.
 * - A 04/01 entram em vigor as versões legais de 04/01, o site diz a data em DD/MM/AAAA, as condições
 *   dizem que vigoram desde 04/01/2027 e o percurso pedido → aprovação → concessão (até 31/08/2027
 *   23:59:59) → área → aluno sem turma funciona.
 * - A data legal da área no mesmo dia da do Superior não acrescenta uma versão dos documentos.
 *
 * SÓ DADOS FICTÍCIOS.
 */
class ExperimentalAreaOpeningDateTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private const REQUEST_URL = '/areas-experimentais/educacao-especial';

    private function configure(bool $withHigherEducation = true): void
    {
        config([
            'lapis.experimental_areas.accompaniment' => ['activation' => 'request', 'until' => '2027-08-31', 'conditions_from' => '2027-01-04'],
            'lapis.legal.special_education_effective_from' => '2027-01-04',
            'lapis.legal.higher_education_effective_from' => $withHigherEducation ? '2027-01-04' : null,
            'lapis.legal.higher_education_conditions_published_on' => $withHigherEducation ? '2026-12-28' : null,
            'lapis.higher_education.self_service_enabled' => false,
        ]);
    }

    /** @return array<string, string> */
    private function requestForm(): array
    {
        return [
            'accept' => '1',
            'version' => ExperimentalAreaConditions::version(ExperimentalAreas::for(ExperimentalAreas::ACCOMPANIMENT)),
            'until' => '31/08/2027',
        ];
    }

    #[Test]
    public function on_the_eve_of_the_legal_date_everything_stays_closed_even_with_request(): void
    {
        $this->withoutVite();
        $this->configure();
        $this->travelTo(Carbon::parse('2027-01-03 23:59:00', 'Europe/Lisbon'));
        $teacher = User::factory()->create(['name' => 'Professora Fictícia da Véspera']);
        $organization = $teacher->personalOrganization();

        $this->assertFalse(PrivacyVersion::describesSpecialEducation());
        $this->assertFalse(ExperimentalAreas::for(ExperimentalAreas::ACCOMPANIMENT)->isOpen('Europe/Lisbon'));
        $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page->missing('experimentalAreas'));
        $this->get('/condicoes-educacao-especial')->assertNotFound();
        $this->get('/experimentar/educacao-especial-e-inclusao')->assertNotFound();

        // Com `request` o ecrã do pedido abre, mas fechado.
        $this->actAs($teacher, $organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.requestWindow', 'closed')->where('area.canRequest', false));
        $this->actAs($teacher, $organization)->post(self::REQUEST_URL.'/pedido', $this->requestForm())
            ->assertRedirect(self::REQUEST_URL);
        $this->assertSame(0, ExperimentalAccessRequest::query()->withoutGlobalScope('organization')->count());
    }

    #[Test]
    public function from_the_legal_date_the_whole_request_path_works_without_a_class(): void
    {
        $this->withoutVite();
        $this->configure();
        $this->travelTo(Carbon::parse('2027-01-04 19:00:00', 'Europe/Lisbon'));
        $teacher = User::factory()->create(['name' => 'Professora Fictícia']);
        $organization = $teacher->personalOrganization();
        $admin = User::factory()->create(['name' => 'Operadora Fictícia']);
        $admin->forceFill(['is_platform_admin' => true])->save();

        $this->assertTrue(PrivacyVersion::describesSpecialEducation());
        $versions = LegalDocuments::documentVersions();
        $this->assertSame('2027-01-04', $versions['privacy_version']);
        $this->assertSame('2027-01-04', $versions['processing_version']);

        // O site diz a data em DD/MM/AAAA; o Superior, por concessão só, não se anuncia.
        $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('experimentalAreas.accompaniment.until', '31/08/2027')
            ->where('experimentalAreas.higherEducation', null));
        foreach (['/funcionalidades/educacao-especial-e-inclusao', '/planos'] as $path) {
            $this->get($path)->assertInertia(fn (AssertableInertia $page) => $page->where('experimentalAreas.accompaniment.until', '31/08/2027'));
        }
        $this->get('/condicoes-educacao-especial')->assertOk()
            // A página escreve-a «Em vigor desde 04/01/2027» (`experimental_area`, legal/Document.test.ts).
            ->assertInertia(fn (AssertableInertia $page) => $page->where('document.effective_from', '2027-01-04')
                ->where('document.experimental_area', true)
                ->where('document.sections', fn ($sections): bool => str_contains((string) json_encode($sections, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'gratuita (até 31/08/2027)')));
        // Os textos legais gerais continuam por extenso: só as condições da área mudam de formato.
        $this->get('/privacidade')->assertInertia(fn (AssertableInertia $page) => $page->missing('document.experimental_area'));
        $this->get('/experimentar/educacao-especial-e-inclusao')->assertRedirect(route('register'));
        $this->actAs($teacher, $organization)->get('/experimentar/educacao-especial-e-inclusao')->assertRedirect(self::REQUEST_URL);

        $this->actAs($teacher, $organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.requestWindow', 'open')
                ->where('area.canRequest', true)
                ->where('area.until', '31/08/2027')
                ->where('area.untilLabel', '31/08/2027'));
        $this->actAs($teacher, $organization)->post(self::REQUEST_URL.'/pedido', $this->requestForm())->assertSessionHasNoErrors();
        $pending = ExperimentalAccessRequest::query()->withoutGlobalScope('organization')->sole();
        $this->assertSame(ExperimentalAccessRequestStatus::Pending, $pending->status);
        $this->actAs($teacher, $organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.request.createdAt', '04/01/2027'));

        $this->actingAs($admin)->post("/admin/experimental-access/{$pending->ulid}/approve")->assertSessionHasNoErrors();
        $grant = CapabilityGrant::query()->withoutGlobalScope('organization')->findOrFail($pending->fresh()?->capability_grant_id);
        $this->assertSame('2027-08-31 23:59:59', $grant->expires_at->setTimezone('Europe/Lisbon')->format('Y-m-d H:i:s'));
        $this->actAs($teacher, $organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.accessUntil', '31/08/2027'));

        $this->actAs($teacher, $organization)->get('/acompanhamento')->assertOk();
        $this->actAs($teacher, $organization)->post('/acompanhamento', ['mode' => 'new', 'identification_kind' => 'pseudonym', 'responsibility' => 'direct_support'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->inTenant($organization, function (): void {
            $this->assertSame(0, Accompaniment::query()->sole()->student->enrollments()->count());
            $this->assertSame(0, SchoolClass::count());
        });
    }

    #[Test]
    public function the_special_education_date_on_the_higher_education_date_adds_no_version(): void
    {
        $this->travelTo(Carbon::parse('2027-01-04 19:00:00', 'Europe/Lisbon'));
        $this->configure(true);
        $both = LegalDocuments::documentVersions();
        config(['lapis.legal.special_education_effective_from' => null]);
        $this->assertSame(LegalDocuments::documentVersions(), $both);

        // Com a data da Educação Especial noutro dia (31/12), haveria uma versão a mais.
        config(['lapis.legal.special_education_effective_from' => '2026-12-31']);
        $this->travelTo(Carbon::parse('2027-01-01 12:00:00', 'Europe/Lisbon'));
        $this->assertSame('2026-12-31', LegalDocuments::documentVersions()['privacy_version']);
    }
}
