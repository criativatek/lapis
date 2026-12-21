<?php

declare(strict_types=1);

namespace Tests\Feature\ConfigSharing;

use App\Actions\ConfigSharing\WriteConfigurationImport;
use App\Actions\Organizations\CreateInstitutionalOrganization;
use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\Organization;
use App\Models\OrganizationIdentity;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\Scale;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Importar configuração cria anos letivos, disciplinas, escalas e perfis. Quem
 * o pode fazer é quem as políticas desses modelos já dizem que os pode criar.
 */
final class ConfigurationImportAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private const TYPES = ['school_identity', 'academic_year', 'subject', 'scale', 'assessment_profile'];

    #[Test]
    public function a_member_who_is_not_responsible_cannot_open_the_import(): void
    {
        [$institution, , $member] = $this->institution();

        $this->actingAs($member)->withSession(['organization_id' => $institution->id])
            ->get('/configuracao/importar')->assertForbidden();
    }

    #[Test]
    public function a_member_who_is_not_responsible_cannot_preview_an_import(): void
    {
        [$institution, , $member] = $this->institution();

        $this->actingAs($member)->withSession(['organization_id' => $institution->id])
            ->post('/configuracao/importar/preview', ['file' => $this->file()])
            ->assertForbidden()
            ->assertSessionMissing('configuration_sharing.package');
    }

    #[Test]
    public function a_member_who_is_not_responsible_cannot_confirm_even_with_a_package_already_in_session(): void
    {
        [$institution, , $member] = $this->institution();

        // A pré-visualização pode ter sido feita enquanto ainda era responsável:
        // a confirmação volta a perguntar, não confia no que está na sessão.
        $this->actingAs($member)->withSession([
            'organization_id' => $institution->id,
            'configuration_sharing.package' => ['organization_id' => $institution->id, 'package' => $this->package()],
        ])->post('/configuracao/importar/confirmar', ['types' => self::TYPES])->assertForbidden();

        $this->assertNothingImported($institution);
        $this->assertDatabaseMissing('audit_events', ['organization_id' => $institution->id, 'event' => 'configuration_package.imported']);
    }

    #[Test]
    public function the_responsible_person_of_an_institution_still_imports(): void
    {
        [$institution, $owner] = $this->institution();

        $this->importOverHttp($owner, $institution)->assertRedirect(route('configuration-sharing.import'));

        $this->assertEverythingImported($institution);
    }

    #[Test]
    public function a_personal_account_still_imports(): void
    {
        $teacher = User::factory()->create();
        $organization = $teacher->personalOrganization();
        $this->subscribe($organization, 'pro');

        $this->importOverHttp($teacher, $organization)->assertRedirect(route('configuration-sharing.import'));

        $this->assertEverythingImported($organization);
    }

    #[Test]
    public function being_responsible_for_the_personal_account_gives_nothing_in_the_institution(): void
    {
        [$institution, , $member] = $this->institution();
        $personal = $member->personalOrganization();
        $this->subscribe($personal, 'pro');

        $this->importOverHttp($member, $personal)->assertRedirect(route('configuration-sharing.import'));
        $this->actingAs($member)->withSession(['organization_id' => $institution->id])
            ->post('/configuracao/importar/preview', ['file' => $this->file()])->assertForbidden();

        $this->assertEverythingImported($personal);
        $this->assertNothingImported($institution);
    }

    #[Test]
    public function a_member_may_still_share_configuration_and_is_not_offered_the_import(): void
    {
        [$institution, $owner, $member] = $this->institution();

        $this->actingAs($member)->withSession(['organization_id' => $institution->id])
            ->get('/configuracao/partilhar')->assertOk()
            ->assertInertia(fn ($page) => $page->where('canImport', false));

        $this->actingAs($owner)->withSession(['organization_id' => $institution->id])
            ->get('/configuracao/partilhar')->assertOk()
            ->assertInertia(fn ($page) => $page->where('canImport', true));
    }

    #[Test]
    public function the_menu_offers_the_import_only_to_who_can_use_it(): void
    {
        [$institution, $owner, $member] = $this->institution();

        $this->assertContains('configuration-import', $this->menuKeys($owner, $institution));
        $this->assertNotContains('configuration-import', $this->menuKeys($member, $institution));
        $this->assertContains('configuration-sharing', $this->menuKeys($member, $institution));
    }

    #[Test]
    public function a_package_previewed_in_one_organization_cannot_be_confirmed_in_another_of_the_same_owner(): void
    {
        // Responsável pelas duas: aqui só a ligação do pacote à organização protege.
        [$first, $owner] = $this->institution();
        $second = app(CreateInstitutionalOrganization::class)->create('Outra Escola de Teste', $owner);
        app(Entitlements::class)->flush();

        $this->actingAs($owner)->withSession(['organization_id' => $second->id])
            ->get('/configuracao/importar')->assertOk();
        $this->actingAs($owner)->withSession(['organization_id' => $first->id])
            ->post('/configuracao/importar/preview', ['file' => $this->file()])->assertOk();
        $this->actingAs($owner)->withSession(['organization_id' => $second->id])
            ->post('/configuracao/importar/confirmar', ['types' => self::TYPES])->assertForbidden();

        $this->assertNothingImported($first);
        $this->assertNothingImported($second);
    }

    #[Test]
    public function an_import_that_fails_halfway_leaves_nothing_behind(): void
    {
        $organization = User::factory()->create()->personalOrganization();

        // O perfil é o último a ser escrito: o ano, a disciplina e a escala já
        // tinham sido criados quando a falha acontece.
        AssessmentProfile::creating(static function (): never {
            throw new RuntimeException('Falha a meio da importação.');
        });

        try {
            app(CurrentOrganization::class)->runFor(
                $organization,
                fn () => app(WriteConfigurationImport::class)->handle($this->package(), self::TYPES),
            );
            $this->fail('A importação devia ter falhado.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Falha a meio da importação.', $exception->getMessage());
        }

        $this->assertNothingImported($organization);
    }

    /** @return array{0: Organization, 1: User, 2: User} */
    private function institution(): array
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $institution = app(CreateInstitutionalOrganization::class)->create('Escola de Teste', $owner);
        $institution->members()->attach($member, ['joined_at' => now()]);
        app(Entitlements::class)->flush();

        return [$institution, $owner, $member];
    }

    /** @return list<string> */
    private function menuKeys(User $user, Organization $organization): array
    {
        $nav = $this->actingAs($user)->withSession(['organization_id' => $organization->id])
            ->get('/configuracao/partilhar')->assertOk()->viewData('page')['props']['nav'];

        return collect($nav['sections'])->flatMap(fn (array $section): array => $section['items'])
            ->merge($nav['footer'])->pluck('key')->values()->all();
    }

    private function importOverHttp(User $user, Organization $organization): TestResponse
    {
        $this->actingAs($user)->withSession(['organization_id' => $organization->id])
            ->post('/configuracao/importar/preview', ['file' => $this->file()])->assertOk();

        return $this->post('/configuracao/importar/confirmar', ['types' => self::TYPES]);
    }

    private function assertEverythingImported(Organization $organization): void
    {
        $this->assertSame([1, 1, 1, 1, 1], $this->counts($organization));
    }

    private function assertNothingImported(Organization $organization): void
    {
        $this->assertSame([0, 0, 0, 0, 0], $this->counts($organization));
    }

    /** @return list<int> */
    private function counts(Organization $organization): array
    {
        return app(CurrentOrganization::class)->runFor($organization, fn (): array => [
            OrganizationIdentity::query()->count(),
            AcademicYear::query()->count(),
            Subject::query()->count(),
            Scale::query()->whereNotNull('organization_id')->count(),
            AssessmentProfile::query()->count(),
        ]);
    }

    private function file(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('config.json', json_encode($this->package(), JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function package(): array
    {
        return [
            'kind' => 'lapis_configuration_package', 'schema_version' => 2, 'exported_at' => now()->toIso8601String(),
            'product' => ['name' => 'Lapispro', 'version' => 'test'], 'provenance' => ['note' => 'Informativo.', 'organization_name' => 'Origem'],
            'components' => ['school_identity', 'academic_years', 'subjects', 'scales', 'assessment_profiles'],
            'payload' => [
                'school_identity' => ['official_name' => 'Escola Segura'],
                'academic_years' => [['label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-15', 'status' => 'draft', 'country_code' => 'PT', 'region_code' => null, 'periods' => []]],
                'subjects' => [['name' => 'Matemática', 'code' => 'MAT']],
                'scales' => [['name' => 'Escala própria', 'kind' => 'numeric', 'min_value' => '0.000', 'max_value' => '20.000', 'levels' => []]],
                'assessment_profiles' => [[
                    'academic_year_label' => '2026/2027', 'subject_code' => 'MAT', 'grade_levels' => ['7'], 'name' => 'Perfil MAT', 'description' => 'Estrutural', 'is_institutional_template' => false,
                    'scale_reference' => ['name' => 'Escala 1 a 5', 'kind' => 'level', 'system' => true],
                    'version' => ['domain_weight_mode' => 'must_total_100', 'period_result_mode' => 'weighted_domain_average', 'accumulated_mode' => null, 'absence_mode' => null, 'rounding_mode' => null, 'rounding_scale' => 0, 'rounding_stage' => 'final_only', 'minimum_rules' => []],
                    'domains' => [['subject_code' => 'MAT', 'code' => 'NUM', 'name' => 'Números', 'parent_code' => null, 'domain_sequence' => 1, 'is_active' => true, 'weight_percent' => '100.0000', 'sequence' => 1, 'expected_element_count' => null, 'minimum_element_count' => null]],
                ]],
            ],
        ];
    }

    private function subscribe(Organization $organization, string $plan): void
    {
        OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $organization->id)->delete();
        OrganizationSubscription::withoutGlobalScope('organization')->create(['organization_id' => $organization->id, 'plan_id' => Plan::query()->where('key', $plan)->firstOrFail()->id, 'status' => SubscriptionStatus::Active, 'starts_at' => Carbon::now()->subDay()]);
        app(Entitlements::class)->flush();
    }
}
