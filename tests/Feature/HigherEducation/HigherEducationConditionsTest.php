<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Models\AcademicYear;
use App\Models\AuditEvent;
use App\Models\CapabilityGrant;
use App\Models\HigherEducationConditionAcceptance;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationType;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\HigherEducation\Activation;
use App\Support\HigherEducation\Conditions;
use App\Support\Legal\HigherEducationLegalTexts;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\TransversalAcceptance;
use Carbon\CarbonImmutable;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use LogicException;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\HigherEducation\Concerns\RestoresHigherEducationBackups;
use Tests\TestCase;

/** As condições versionadas: sem aceitar a versão em vigor, o superior é só de consulta e exportação. */
class HigherEducationConditionsTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;
    use RestoresHigherEducationBackups;

    private User $teacher;

    private Organization $organization;

    private const YEAR = ['label' => '2026/2027 Fictício', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'institution_name' => 'Instituição Fictícia'];

    protected function setUp(): void
    {
        parent::setUp();
        // The capability is granted «from now» for 90 days, and several cases travel to dates of January 2027: the
        // clock starts on a fixed day before them, so a run on 2027-01-01 does not grant it after the moment a case
        // travels to (which is what made the case of 01/01 fail on that day).
        $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00:00', 'Europe/Lisbon'));
        $this->seed(EntitlementsSeeder::class);
        $this->withoutVite();
        [$this->teacher, $this->organization] = $this->personalAccount('Docente Fictícia Condições');
        $this->grant($this->teacher, $this->organization);
        $this->actAs($this->teacher, $this->organization);
    }

    private function grant(User $teacher, Organization $organization): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($organization, $admin, ['higher_education'], 90, 'Piloto fictício');
        app(Entitlements::class)->flush();
    }

    private function accept(array $overrides = [])
    {
        return $this->post('/superior/condicoes', ['version' => config('higher_education_conditions.synthetic.version'), 'accept' => true, ...$overrides]);
    }

    private function years(): int
    {
        return AcademicYear::query()->withoutGlobalScopes()->count();
    }

    private function acceptances(): int
    {
        return HigherEducationConditionAcceptance::query()->withoutGlobalScopes()->count();
    }

    private function enableRealData(): void
    {
        $texts = new class extends HigherEducationLegalTexts
        {
            public function privacySection(): array
            {
                return ['Parágrafo fictício de ensaio.'];
            }
        };
        $this->app->instance(HigherEducationLegalTexts::class, $texts);
        config(['lapis.legal.higher_education_effective_from' => now()->subDay()->toDateString(), 'lapis.higher_education.real_data_enabled' => true]);
    }

    public function test_published_specific_conditions_allow_individual_adherence_to_real_data_without_waiting(): void
    {
        $this->enableTwoFactor($this->teacher);
        config([
            'lapis.higher_education.real_data_organizations' => [$this->organization->id],
            'lapis.legal.higher_education_conditions_published_on' => now()->toDateString(),
        ]);
        $version = config('higher_education_conditions.real_data.version');

        $this->get('/superior/condicoes')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('conditions.mode', 'real_data')
            ->where('specificConditionsPublished', true));
        // Nada é aceite por si: sem a caixa marcada não há adesão.
        $this->accept(['version' => $version, 'accept' => false])->assertSessionHasErrors('accept');
        $this->assertSame(0, $this->acceptances());

        $this->accept(['version' => $version])->assertSessionHasNoErrors();
        $this->post('/superior/anos', self::YEAR)->assertSessionHasNoErrors();
    }

    public function test_the_real_data_conditions_do_not_claim_that_only_the_account_sees_the_data(): void
    {
        $items = (string) json_encode(config('higher_education_conditions.real_data.items'), JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('só a sua conta os vê', $items);
        $this->assertStringContainsString('em acesso técnico, que fica registado', $items);
        $this->assertStringContainsString('aceita também estas Condições', $items);
    }

    private function enableTwoFactor(User $user): void
    {
        $user->forceFill(['two_factor_secret' => encrypt('segredo-ficticio'), 'two_factor_confirmed_at' => now()])->save();
    }

    public function test_an_administrative_grant_reads_but_does_not_write_until_the_conditions_are_accepted(): void
    {
        $this->get('/superior')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('higherExperiment.conditionsPending', true)
            ->where('higherExperiment.syntheticDataOnly', true));

        $this->post('/superior/anos', self::YEAR)->assertRedirect(route('higher-education.conditions'));
        $this->postJson('/superior/anos', self::YEAR)->assertForbidden();
        $this->assertSame(0, $this->years());

        $this->get('/superior/condicoes')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/HigherEducationConditions')
            ->where('conditions.mode', 'synthetic')
            ->where('conditions.acceptance', 'Li e aceito os Termos e Condições e o Acordo de Tratamento de Dados e tomei conhecimento da Política de Privacidade.')
            ->where('twoFactorRequired', false));
        $this->accept(['accept' => false])->assertSessionHasErrors('accept');
        $this->accept(['version' => 'outra'])->assertSessionHasErrors('accept');
        $this->assertSame(0, $this->acceptances());

        $this->accept()->assertRedirect(route('higher-education.index'));

        $row = DB::table('higher_education_condition_acceptances')->sole();
        $this->assertSame([$this->organization->id, $this->teacher->id, 'synthetic', config('higher_education_conditions.synthetic.version')], [(int) $row->organization_id, (int) $row->user_id, $row->mode, $row->version]);
        $this->assertNotNull($row->accepted_at);
        $this->assertSame(array_values(LegalDocuments::documentVersions()), [$row->terms_version, $row->processing_version, $row->privacy_version]);
        $event = AuditEvent::query()->withoutGlobalScopes()->where('event', 'higher_education.conditions_accepted')->sole();
        $this->assertSame($this->teacher->id, $event->causer_id);
        $this->assertSame($row->version, $event->properties['conditions_version']);
        $this->assertSame('synthetic', $event->properties['conditions_mode']);
        $this->assertSame($row->terms_version, $event->properties['terms_version']);

        $this->post('/superior/anos', self::YEAR)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->years());
        $this->get('/superior')->assertInertia(fn (AssertableInertia $page) => $page->where('higherExperiment.conditionsPending', false));
        // Depois de aceitar, o mesmo ecrã serve para reler, sem nada para assinalar.
        $this->get('/superior/condicoes')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('acceptedOn', now()->setTimezone('Europe/Lisbon')->format('d/m/Y')));
        $this->accept()->assertRedirect(route('higher-education.index'));
        $this->assertSame(1, $this->acceptances());
    }

    public function test_an_inertia_write_comes_back_with_an_error_instead_of_looking_saved(): void
    {
        $response = $this->from('/superior')->post('/superior/anos', self::YEAR, ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html, application/xhtml+xml']);

        $response->assertRedirect('/superior')->assertSessionHasErrors('conditions');
        $this->assertSame(0, $this->years());
        // Faltam as condições: o aviso leva às condições.
        $this->assertSame(route('higher-education.conditions'), session('inertia.flash_data.toast.action.href'));
        $this->assertSame('Ver condições', session('inertia.flash_data.toast.action.label'));
    }

    public function test_without_two_factor_the_refusal_leads_to_security_settings_and_not_to_the_conditions(): void
    {
        $inertia = ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html, application/xhtml+xml'];
        $this->accept();
        $this->enableRealData();

        // Sem a autenticação em dois passos: o aviso leva a Configurações › Segurança.
        $this->from('/superior')->post('/superior/anos', self::YEAR, $inertia)
            ->assertRedirect('/superior')->assertSessionHasErrors('conditions');
        $this->assertSame(route('security.edit'), session('inertia.flash_data.toast.action.href'));
        $this->assertSame('Ativar a autenticação de dois fatores', session('inertia.flash_data.toast.action.label'));
        // Numa sessão de suporte técnico a Segurança é recusada: o aviso não aponta para lá.
        $this->assertNull(Conditions::refusalAction($this->organization, $this->teacher, true));
        $this->assertTrue(session('inertia.flash_data.toast.action.newTab'));
        $this->postJson('/superior/anos', self::YEAR)->assertForbidden()
            ->assertJsonPath('reason', 'higher_education_conditions')
            ->assertJsonPath('action.href', route('security.edit'));

        // Com a 2FA ativa, falta aceitar as condições dos dados reais: o aviso volta às condições.
        $this->enableTwoFactor($this->teacher);
        $this->from('/superior')->post('/superior/anos', self::YEAR, $inertia)
            ->assertRedirect('/superior')->assertSessionHasErrors('conditions');
        $this->assertSame(route('higher-education.conditions'), session('inertia.flash_data.toast.action.href'));
        $this->postJson('/superior/anos', self::YEAR)->assertForbidden()
            ->assertJsonPath('action.href', route('higher-education.conditions'));
        $this->assertSame(0, $this->years());
    }

    public function test_a_new_version_asks_again_and_leaves_reading_export_and_data_as_they_were(): void
    {
        $this->accept();
        $this->post('/superior/anos', self::YEAR)->assertSessionHasNoErrors();
        $year = AcademicYear::query()->withoutGlobalScopes()->sole();

        config(['higher_education_conditions.synthetic.version' => 'ficticios-seguinte']);

        $this->put("/superior/anos/{$year->ulid}", [...self::YEAR, 'label' => 'Outro'])->assertRedirect(route('higher-education.conditions'));
        $this->assertSame('2026/2027 Fictício', $year->refresh()->label);
        $this->get('/superior')->assertOk();
        $this->get("/superior/anos/{$year->ulid}/exportar")->assertStatus(200);

        $this->accept()->assertSessionHasNoErrors();
        $this->assertSame(2, $this->acceptances());
        $this->assertSame(1, $this->years());
    }

    public function test_a_change_to_any_of_the_three_documents_asks_again(): void
    {
        // Uma versão é uma data: com a dos Termos dos Fundadores a cair no mesmo dia, a mudança não se veria.
        config(['billing.founder.legacy_until' => null]);

        foreach (['terms', 'processing', 'privacy'] as $index => $document) {
            $this->accept()->assertSessionHasNoErrors();
            $this->post('/superior/anos', [...self::YEAR, 'label' => "Ano {$index}", 'institution_name' => "Instituição {$index}"])->assertSessionHasNoErrors();

            config(["lapis.legal.{$document}_effective_from" => now()->addDays($index)->toDateString()]);
            $this->travel($index)->days();

            $this->post('/superior/anos', [...self::YEAR, 'label' => "Outro {$index}"])->assertRedirect(route('higher-education.conditions'));
        }
    }

    /** Os Termos dos Fundadores são uma versão nova dos Termos: a adesão volta a ser pedida. */
    public function test_the_new_founder_renewal_terms_ask_for_the_acceptance_again(): void
    {
        config(['billing.founder.legacy_until' => now()->addDay()->format('Y-m-d H:i:s')]);
        $this->accept()->assertSessionHasNoErrors();
        $this->assertTrue(Conditions::accepted($this->organization, $this->teacher));
        $before = LegalDocuments::documentVersions()['terms_version'];

        $this->travel(2)->days();

        $this->assertNotSame($before, LegalDocuments::documentVersions()['terms_version']);
        $this->assertFalse(Conditions::accepted($this->organization, $this->teacher));

        $this->accept()->assertSessionHasNoErrors();
        $this->assertTrue(Conditions::accepted($this->organization, $this->teacher));
        $this->assertSame(2, $this->acceptances());
    }

    /**
     * A partilha de materiais muda as versões dos três documentos: quem aderiu às condições do superior volta a ter
     * de aceitar. É por isso que a data deve coincidir, sempre que possível, com outra mudança já anunciada.
     */
    public function test_the_material_sharing_version_asks_for_the_acceptance_again(): void
    {
        config(['lapis.legal.material_sharing_effective_from' => now()->addDay()->toDateString()]);
        $this->accept()->assertSessionHasNoErrors();
        $this->assertTrue(Conditions::accepted($this->organization, $this->teacher));
        $before = LegalDocuments::documentVersions();

        $this->travel(2)->days();

        $this->assertNotSame($before, LegalDocuments::documentVersions());
        $this->assertFalse(Conditions::accepted($this->organization, $this->teacher));

        $this->accept()->assertSessionHasNoErrors();
        $this->assertTrue(Conditions::accepted($this->organization, $this->teacher));
    }

    /**
     * A VERSÃO DOS TERMOS COM A DECLARAÇÃO DE RESPONSABILIDADE DO UTILIZADOR NÃO VOLTA A PEDIR A ADESÃO. Muda as datas
     * dos Termos e da Política, mas a declaração aceita-se uma vez, na caixa única: quem aderiu ao superior continua
     * aderente, e a única coisa que lhe é pedida é essa aceitação transversal, antes da primeira escrita.
     */
    public function test_the_terms_declaration_version_does_not_ask_for_the_acceptance_again(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-07 10:00:00', 'Europe/Lisbon'));
        config(['lapis.legal.terms_responsibility_effective_from' => '2027-01-08']);
        $this->accept()->assertSessionHasNoErrors();
        $base = Conditions::version(Conditions::SYNTHETIC);
        $before = LegalDocuments::documentVersions();

        $this->travelTo(CarbonImmutable::parse('2027-01-09 10:00:00', 'Europe/Lisbon'));

        $after = LegalDocuments::documentVersions();
        $this->assertNotSame($before['terms_version'], $after['terms_version']);
        $this->assertNotSame($before['privacy_version'], $after['privacy_version']);
        $this->assertSame($base.config('legal_acceptance.version_suffix'), Conditions::version(Conditions::SYNTHETIC));
        $this->assertTrue(Conditions::accepted($this->organization, $this->teacher), 'A adesão ao superior continua a valer.');

        // Antes da primeira escrita, só a aceitação transversal (uma vez); a do superior não se repete.
        $this->post('/superior/condicoes', ['version' => Conditions::version(Conditions::SYNTHETIC), 'accept' => true])
            ->assertRedirect(route('legal-acceptance.show'));
        $this->post(route('legal-acceptance.store'), ['accept_conditions' => '1', 'conditions_text_hash' => TransversalAcceptance::hash()])
            ->assertRedirect();
        $this->assertTrue(Conditions::canWrite($this->organization, $this->teacher));
        $this->get('/superior/condicoes')->assertInertia(fn (AssertableInertia $page) => $page->whereNot('acceptedOn', null));
        $this->assertSame(1, $this->acceptances());
    }

    /**
     * NO CALENDÁRIO DE PRODUÇÃO, com a declaração a 01/01: a adesão feita depois da data não volta a ser pedida pela
     * versão geral do superior de 04/01, que muda as datas dos Termos, do Acordo e da Política. As datas do superior
     * não mudam.
     */
    public function test_with_the_declaration_on_the_first_the_general_version_of_the_fourth_does_not_ask_again(): void
    {
        config([
            'lapis.legal.terms_responsibility_effective_from' => '2027-01-01',
            'lapis.legal.material_sharing_effective_from' => '2027-01-01',
            'lapis.legal.special_education_effective_from' => '2027-01-01',
            'lapis.legal.higher_education_effective_from' => '2027-01-04',
            'lapis.legal.higher_education_conditions_published_on' => '2026-12-28',
        ]);
        $this->travelTo(CarbonImmutable::parse('2027-01-01 00:00:01', 'Europe/Lisbon'));
        $this->post(route('legal-acceptance.store'), ['accept_conditions' => '1', 'conditions_text_hash' => TransversalAcceptance::hash()])
            ->assertRedirect();
        $this->accept(['version' => Conditions::version(Conditions::SYNTHETIC)])->assertSessionHasNoErrors();
        $this->assertTrue(Conditions::accepted($this->organization, $this->teacher));
        $before = LegalDocuments::documentVersions();

        $this->travelTo(CarbonImmutable::parse('2027-01-04 12:00:00', 'Europe/Lisbon'));

        $after = LegalDocuments::documentVersions();
        $this->assertSame('2027-01-04', $after['terms_version']);
        $this->assertNotSame($before['terms_version'], $after['terms_version']);
        $this->assertNotSame($before['processing_version'], $after['processing_version']);
        $this->assertTrue(Conditions::accepted($this->organization, $this->teacher), 'A adesão ao superior continua a valer a 04/01.');
        $this->assertTrue(TransversalAcceptance::isCurrent($this->teacher));
        $this->assertTrue(Conditions::canWrite($this->organization, $this->teacher));
        $this->assertSame(1, $this->acceptances());
    }

    /** A versão dos textos da inteligência artificial muda os três documentos gerais e não volta a pedir a adesão. */
    public function test_with_the_declaration_in_force_the_ai_texts_version_does_not_ask_again(): void
    {
        config([
            'lapis.legal.ai_provider_effective_from' => '2026-12-07',
            'lapis.legal.ai_second_provider_effective_from' => '2026-12-24',
            'lapis.legal.terms_responsibility_effective_from' => '2027-01-01',
            'lapis.legal.material_sharing_effective_from' => '2027-01-01',
            'lapis.legal.special_education_effective_from' => '2027-01-01',
            'lapis.legal.higher_education_effective_from' => '2027-01-04',
            'lapis.legal.higher_education_conditions_published_on' => '2026-12-28',
            'lapis.legal.ai_texts_effective_from' => '2027-01-12',
        ]);
        $this->travelTo(CarbonImmutable::parse('2027-01-04 12:00:00', 'Europe/Lisbon'));
        $this->post(route('legal-acceptance.store'), ['accept_conditions' => '1', 'conditions_text_hash' => TransversalAcceptance::hash()])
            ->assertRedirect();
        $this->accept(['version' => Conditions::version(Conditions::SYNTHETIC)])->assertSessionHasNoErrors();
        $this->assertTrue(Conditions::accepted($this->organization, $this->teacher));
        $before = LegalDocuments::documentVersions();

        $this->travelTo(CarbonImmutable::parse('2027-01-12 12:00:00', 'Europe/Lisbon'));

        $after = LegalDocuments::documentVersions();
        $this->assertSame(['terms_version' => '2027-01-12', 'processing_version' => '2027-01-12', 'privacy_version' => '2027-01-12'], $after);
        $this->assertNotSame($before, $after);
        $this->assertTrue(Conditions::accepted($this->organization, $this->teacher), 'A adesão ao superior continua a valer.');
        $this->assertTrue(TransversalAcceptance::isCurrent($this->teacher));
        $this->assertTrue(Conditions::canWrite($this->organization, $this->teacher));
        $this->assertSame(1, $this->acceptances());
    }

    /** Depois da data, a caixa do superior aceita só as suas condições: os Termos, o Acordo e a Política já estão aceites. */
    public function test_after_the_terms_declaration_version_the_box_accepts_only_the_specific_conditions(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-09 10:00:00', 'Europe/Lisbon'));
        config(['lapis.legal.terms_responsibility_effective_from' => '2027-01-08']);
        $this->post(route('legal-acceptance.store'), ['accept_conditions' => '1', 'conditions_text_hash' => TransversalAcceptance::hash()]);

        $text = Conditions::text(Conditions::SYNTHETIC, null);
        $this->assertSame('Li e aceito as condições da fase experimental do Ensino Superior.', $text['acceptance']);
        $this->assertStringNotContainsString('Termos', $text['acceptance']);
        $this->assertSame('Li e aceito as Condições específicas do Ensino Superior.', Conditions::text(Conditions::REAL_DATA, null)['acceptance']);

        $this->accept(['version' => Conditions::version(Conditions::SYNTHETIC)])->assertSessionHasNoErrors();
        $row = HigherEducationConditionAcceptance::query()->withoutGlobalScopes()->sole();
        $this->assertStringEndsWith(config('legal_acceptance.version_suffix'), $row->version);
        $this->assertTrue(Conditions::accepted($this->organization, $this->teacher));

        // A derivada não aceitou os documentos gerais: uma versão nova deles não volta a pedir esta adesão.
        config(['lapis.legal.privacy_effective_from' => '2027-02-01', 'lapis.legal.processing_effective_from' => '2027-02-01']);
        $this->travelTo(CarbonImmutable::parse('2027-02-02 10:00:00', 'Europe/Lisbon'));
        $this->assertTrue(Conditions::accepted($this->organization, $this->teacher));
    }

    /**
     * A versão da Educação Especial e Inclusão muda a Política e o Acordo: quem aderiu às condições do superior volta
     * a ter de aceitar. É por isso que a data deve coincidir, sempre que possível, com outra mudança já anunciada.
     */
    public function test_the_special_education_version_asks_for_the_acceptance_again(): void
    {
        config(['lapis.legal.special_education_effective_from' => now()->addDay()->toDateString()]);
        $this->accept()->assertSessionHasNoErrors();
        $this->assertTrue(Conditions::accepted($this->organization, $this->teacher));
        $before = LegalDocuments::documentVersions();

        $this->travel(2)->days();

        $after = LegalDocuments::documentVersions();
        $this->assertNotSame($before['privacy_version'], $after['privacy_version']);
        $this->assertNotSame($before['processing_version'], $after['processing_version']);
        $this->assertSame($before['terms_version'], $after['terms_version']);
        $this->assertFalse(Conditions::accepted($this->organization, $this->teacher));

        $this->accept()->assertSessionHasNoErrors();
        $this->assertTrue(Conditions::accepted($this->organization, $this->teacher));
        $this->assertSame(2, $this->acceptances());
    }

    public function test_merging_student_records_passes_the_gate_only_when_higher_education_is_involved(): void
    {
        $this->accept();
        $this->post('/superior/anos', self::YEAR)->assertSessionHasNoErrors();
        $year = AcademicYear::query()->withoutGlobalScopes()->sole();
        $this->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Unidade Fictícia', 'code' => 'UF01', 'label' => 'Turma Fictícia'])->assertSessionHasNoErrors();
        $class = SchoolClass::query()->withoutGlobalScopes()->sole();
        $this->post("/superior/unidades/{$class->ulid}/estudantes", ['name' => 'Estudante Fictício', 'number' => 'F01'])->assertSessionHasNoErrors();
        $higher = Student::query()->withoutGlobalScopes()->sole();
        $other = $this->inTenant($this->organization, fn () => Student::factory()->create(['organization_id' => $this->organization->id]));
        $third = $this->inTenant($this->organization, fn () => Student::factory()->create(['organization_id' => $this->organization->id]));
        config(['higher_education_conditions.synthetic.version' => 'ficticios-seguinte']);
        $merge = fn (Student $keep, Student $absorb) => $this->post('/alunos-duplicados/unir', ['keep' => $keep->ulid, 'absorb' => $absorb->ulid, 'name_from' => 'kept', 'signature' => str_repeat('a', 64), 'confirmed' => true]);

        $merge($higher, $other)->assertRedirect(route('higher-education.conditions'));
        $this->post('/alunos-duplicados/regularizar', ['students' => [$higher->ulid], 'confirmed' => true])->assertRedirect(route('higher-education.conditions'));
        // Só alunos da escola: o portão do superior não se mete.
        $this->assertNotSame(route('higher-education.conditions'), $merge($other, $third)->headers->get('Location'));
    }

    public function test_restoring_higher_education_data_needs_two_factor_in_a_real_data_account(): void
    {
        Storage::fake('local');
        $this->accept();
        $this->post('/superior/anos', self::YEAR)->assertSessionHasNoErrors();
        $year = AcademicYear::query()->withoutGlobalScopes()->sole();
        $this->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Unidade Fictícia', 'code' => 'UF01', 'label' => 'Turma Fictícia'])->assertSessionHasNoErrors();
        $file = $this->backupUpload($this->teacher, $this->organization);
        $import = $this->uploadBackup($file, $this->teacher, $this->organization);
        $this->enableRealData();

        $this->actAs($this->teacher, $this->organization)->post("/data-imports/{$import->ulid}/confirm")->assertSessionHasErrors('import');

        $this->enableTwoFactor($this->teacher);
        $this->confirmImport($import, $this->teacher, $this->organization);
    }

    public function test_a_read_only_account_reads_the_conditions_without_a_box(): void
    {
        $this->get('/superior/condicoes')->assertInertia(fn (AssertableInertia $page) => $page->where('readOnly', false));

        // Uma ativação autónoma terminada deixa a área só para consulta.
        CapabilityGrant::query()->withoutGlobalScope('organization')->toBase()->where('organization_id', $this->organization->id)
            ->update(['reason' => Activation::GRANT_REASON, 'starts_at' => now()->subDays(10), 'expires_at' => now()->subDay()]);
        app(Entitlements::class)->flush();

        $this->get('/superior/condicoes')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('readOnly', true));
        $this->accept()->assertForbidden();
        $this->assertSame(0, $this->acceptances());
    }

    public function test_nobody_accepts_under_technical_access(): void
    {
        $this->withSession(['impersonator_id' => User::factory()->create()->id]);

        $this->accept()->assertForbidden();
        $this->assertSame(0, $this->acceptances());
    }

    public function test_an_institution_and_a_module_override_ask_each_person_too(): void
    {
        $this->accept();
        $colleague = User::factory()->create();
        $this->organization->members()->attach($colleague->id, ['joined_at' => now()]);
        $this->organization->forceFill(['type' => OrganizationType::Institutional])->save();

        $this->actAs($colleague, $this->organization)->post('/superior/anos', self::YEAR)->assertRedirect(route('higher-education.conditions'));
        $this->assertSame(0, $this->years());

        [$other, $overridden] = $this->personalAccount('Docente Fictícia Exceção');
        (new OrganizationModuleOverride)->forceFill([
            'organization_id' => $overridden->getKey(),
            'module_id' => Module::query()->where('key', 'higher_education')->firstOrFail()->getKey(),
            'enabled' => true,
        ])->save();
        app(Entitlements::class)->flush();

        $this->actAs($other, $overridden)->post('/superior/anos', self::YEAR)->assertRedirect(route('higher-education.conditions'));
        $this->assertSame(0, $this->years());
    }

    public function test_one_organization_acceptance_never_counts_in_another(): void
    {
        [$other, $otherOrganization] = $this->personalAccount('Outra Docente Fictícia');
        $this->grant($other, $otherOrganization);
        $this->actAs($this->teacher, $this->organization);
        $this->accept();
        // A mesma pessoa, noutra organização.
        $otherOrganization->members()->attach($this->teacher->id, ['joined_at' => now()]);

        foreach ([$other, $this->teacher] as $person) {
            $this->actAs($person, $otherOrganization)->post('/superior/anos', self::YEAR)->assertRedirect(route('higher-education.conditions'));
        }
        $this->assertSame(0, $this->years());
    }

    public function test_real_data_stays_out_of_reach_without_the_key_or_the_texts(): void
    {
        $this->enableTwoFactor($this->teacher);
        $this->enableRealData();
        config(['lapis.higher_education.real_data_enabled' => false]);
        $this->get('/superior/condicoes')->assertInertia(fn (AssertableInertia $page) => $page->where('conditions.mode', 'synthetic'));

        // Chave ligada mas textos ainda não em vigor (data futura, ou data sem textos).
        config(['lapis.higher_education.real_data_enabled' => true, 'lapis.legal.higher_education_effective_from' => now()->addDays(3)->toDateString()]);
        $this->get('/superior/condicoes')->assertInertia(fn (AssertableInertia $page) => $page->where('conditions.mode', 'synthetic'));
        $this->app->instance(HigherEducationLegalTexts::class, new class extends HigherEducationLegalTexts
        {
            public function privacySection(): array
            {
                return [];
            }

            public function privacyRetention(): array
            {
                return [];
            }

            public function processingCategories(): array
            {
                return [];
            }

            public function processingSupport(): array
            {
                return [];
            }

            public function termsSection(): array
            {
                return [];
            }
        });
        config(['lapis.legal.higher_education_effective_from' => now()->subDay()->toDateString()]);
        $this->get('/superior/condicoes')->assertInertia(fn (AssertableInertia $page) => $page->where('conditions.mode', 'synthetic'));

        $this->accept(['version' => config('higher_education_conditions.real_data.version')])->assertSessionHasErrors('accept');
        $this->assertSame(0, $this->acceptances());
    }

    public function test_real_data_needs_two_factor_authentication_and_its_own_acceptance(): void
    {
        $this->accept();
        $this->enableRealData();
        $version = config('higher_education_conditions.real_data.version');

        // Autorizada mas sem 2FA: não se escreve, nem há o que aceitar.
        $this->get('/superior')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('higherExperiment.twoFactorRequired', true)
            ->where('higherExperiment.syntheticDataOnly', true)
            ->where('higherExperiment.conditionsPending', false));
        $this->get('/superior/condicoes')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('twoFactorRequired', true)->where('conditions.mode', 'real_data'));
        $this->accept(['version' => $version])->assertSessionHasErrors('accept');
        $this->postJson('/superior/anos', self::YEAR)->assertForbidden()
            ->assertJsonPath('reason', 'higher_education_conditions')
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'dois passos'));
        $this->assertSame(1, $this->acceptances());

        $this->enableTwoFactor($this->teacher);
        $this->post('/superior/anos', self::YEAR)->assertRedirect(route('higher-education.conditions'));
        // Até aceitar as condições dos dados reais, a faixa continua a limitar aos fictícios.
        $this->get('/superior')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('higherExperiment.syntheticDataOnly', true)
            ->where('higherExperiment.conditionsPending', true)
            ->where('higherExperiment.twoFactorRequired', false));
        $this->accept(['version' => $version])->assertSessionHasNoErrors();

        $this->assertSame(1, DB::table('higher_education_condition_acceptances')->where('mode', 'real_data')->where('version', $version)->count());
        $this->post('/superior/anos', self::YEAR)->assertSessionHasNoErrors();
        $this->get('/superior')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('higherExperiment.syntheticDataOnly', false)
            ->where('higherExperiment.experimentalUntil', now()->addDays(90)->setTimezone('Europe/Lisbon')->format('d/m/Y')));

        // Desativar a 2FA para a escrita, sem ciclo de aceitações.
        $this->teacher->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
        $year = AcademicYear::query()->withoutGlobalScopes()->sole();
        $this->put("/superior/anos/{$year->ulid}", [...self::YEAR, 'label' => 'Outro'])->assertRedirect(route('higher-education.conditions'));
        $this->accept(['version' => $version])->assertSessionHasErrors('accept');
        $this->assertSame('2026/2027 Fictício', $year->refresh()->label);
        $this->assertSame(2, $this->acceptances());
    }

    public function test_real_data_can_be_authorised_for_one_organization_only(): void
    {
        [$other, $otherOrganization] = $this->personalAccount('Outra Docente Fictícia');
        $this->grant($other, $otherOrganization);
        $this->enableTwoFactor($this->teacher);
        $this->enableTwoFactor($other);
        $this->enableRealData();
        config(['lapis.higher_education.real_data_enabled' => false, 'lapis.higher_education.real_data_organizations' => [$this->organization->id]]);

        $this->actAs($this->teacher, $this->organization)->get('/superior/condicoes')->assertInertia(fn (AssertableInertia $page) => $page->where('conditions.mode', 'real_data'));
        $this->actAs($other, $otherOrganization)->get('/superior/condicoes')->assertInertia(fn (AssertableInertia $page) => $page->where('conditions.mode', 'synthetic'));

        // Nem listada a ativação autónoma passa a dados reais.
        CapabilityGrant::query()->withoutGlobalScope('organization')->toBase()->where('organization_id', $this->organization->id)->update(['reason' => Activation::GRANT_REASON]);
        app(Entitlements::class)->flush();
        $this->actAs($this->teacher, $this->organization)->get('/superior/condicoes')->assertInertia(fn (AssertableInertia $page) => $page->where('conditions.mode', 'synthetic'));
    }

    public function test_the_end_of_an_administrative_grant_is_announced_in_its_last_days(): void
    {
        $this->travel(70)->days();
        app(Entitlements::class)->flush();

        $this->get('/superior')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('higherExperiment.endsOn', now()->addDays(20)->setTimezone('Europe/Lisbon')->format('d/m/Y')));
    }

    public function test_the_acceptance_record_only_grows_and_blocks_a_destructive_rollback(): void
    {
        $this->accept();
        $migration = require database_path('migrations/2027_03_18_000100_create_higher_education_condition_acceptances_table.php');

        try {
            $migration->down();
            $this->fail('A reversão apagava registos.');
        } catch (\RuntimeException) {
            $this->assertSame(1, $this->acceptances());
        }

        $this->expectException(LogicException::class);
        HigherEducationConditionAcceptance::query()->withoutGlobalScopes()->sole()->delete();
    }
}
