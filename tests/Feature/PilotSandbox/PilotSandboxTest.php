<?php

namespace Tests\Feature\PilotSandbox;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Actions\Accounts\RequestPersonalAccountClosure;
use App\Actions\Admin\SetTestAccount;
use App\Actions\Collaboration\CollaborationInvitations;
use App\Actions\ExperimentalAreas\RequestExperimentalAreaAccess;
use App\Actions\InternalDemo\InternalDemoScenario;
use App\Actions\Organizations\AddOrganizationMember;
use App\Actions\Organizations\CreateOrRenewOrganizationInvitation;
use App\Actions\Usage\SetUsageClassification;
use App\Models\AuditEvent;
use App\Models\ExperimentalAccessRequest;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Services\Ai\Providers\FakeAiTextProvider;
use App\Services\Usage\AggregateUsage;
use App\Services\Usage\Insights\InsightsScope;
use App\Services\Usage\Insights\PersonProfiles;
use App\Services\Usage\Insights\UsageFilters;
use App\Support\Collaboration\PersonalCollaboration;
use App\Support\Commercial\CommercialFilters;
use App\Support\Commercial\CommercialListing;
use App\Support\Commercial\CommercialMetrics;
use App\Support\Commercial\CurrentSubscriptions;
use App\Support\Commercial\EffectiveSubscriptions;
use App\Support\Commercial\FounderSeats;
use App\Support\ExperimentalAreas\ExperimentalAreaActivation;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use App\Support\HigherEducation\Activation;
use App\Support\InternalDemo\InternalDemo;
use App\Support\Sharing\MaterialSharing;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Trial\TrialNotices;
use App\Support\Usage\UsageClassification;
use App\Support\Usage\UsageFeature;
use App\Support\Usage\UsageRecorder;
use App\Support\Usage\UsageSegment;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Usage\Concerns\SetsUsageCoverage;
use Tests\TestCase;

/**
 * A organização de ensaio (`lapis:pilot-sandbox:*`): o que fica de fora é a ORGANIZAÇÃO, e a
 * pessoa e a sua organização real ficam como estavam. SÓ DADOS FICTÍCIOS.
 */
class PilotSandboxTest extends TestCase
{
    use RefreshDatabase, SetsUsageCoverage;

    private User $operator;

    private User $person;

    private Organization $real;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-31 10:00:00', 'Europe/Lisbon'));
        $this->operator = User::factory()->create(['email' => 'operadora-ficticia@example.test']);
        $this->operator->forceFill(['is_platform_admin' => true])->save();
        $this->person = User::factory()->create(['name' => 'Docente Fictícia de Piloto', 'email' => 'piloto-ficticia@example.test']);
        $this->real = $this->person->personalOrganization() ?? $this->fail('Sem organização.');
        config(['lapis.ai.pilot.user_ids' => (string) $this->person->getKey()]);
    }

    private function command(string $name, array $arguments = []): array
    {
        $code = Artisan::call($name, $arguments);

        return [$code, Artisan::output()];
    }

    private function create(): array
    {
        return $this->command('lapis:pilot-sandbox:create', ['--apply' => true, '--operator' => $this->operator->id]);
    }

    private function sandbox(): Organization
    {
        return Organization::query()->where('sandbox_of_user_id', $this->person->id)->sole();
    }

    private function inSandbox(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->sandbox(), $callback);
    }

    /** @return array<string, mixed> */
    private function realState(): array
    {
        return [
            'organization' => (array) DB::table('organizations')->where('id', $this->real->id)->first(),
            'user' => (array) DB::table('users')->where('id', $this->person->id)->first(),
            'classes' => DB::table('classes')->where('organization_id', $this->real->id)->count(),
            'students' => DB::table('student_identities')->where('organization_id', $this->real->id)->count(),
        ];
    }

    private function assertRefused(callable $operation): void
    {
        try {
            $operation();
        } catch (ValidationException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('A operação devia ter sido recusada.');
    }

    // ------------------------------------------------------------ o comando

    #[Test]
    public function without_apply_it_writes_nothing(): void
    {
        $organizations = Organization::query()->count();

        [$code, $output] = $this->command('lapis:pilot-sandbox:create');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('passo_organizacao=criar', $output);
        $this->assertStringContainsString('RESULTADO=DESCRITO (nada alterado)', $output);
        $this->assertSame($organizations, Organization::query()->count());
    }

    #[Test]
    public function it_refuses_who_is_not_listed_and_who_is_not_an_operator(): void
    {
        [$code] = $this->command('lapis:pilot-sandbox:create', ['--apply' => true, '--operator' => $this->person->id]);
        $this->assertNotSame(0, $code);

        [$code, $output] = $this->command('lapis:pilot-sandbox:create', ['--apply' => true, '--operator' => $this->operator->id, '--user' => $this->operator->id]);
        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('LAPIS_AI_PILOT_USER_IDS', $output);

        config(['lapis.ai.pilot.user_ids' => '']);
        [$code] = $this->create();
        $this->assertNotSame(0, $code);
        $this->assertSame(0, Organization::query()->whereNotNull('sandbox_of_user_id')->count());
    }

    #[Test]
    public function it_creates_once_and_leaves_the_real_organization_alone(): void
    {
        $before = $this->realState();

        [$code, $output] = $this->create();
        $this->assertSame(0, $code, $output);
        $this->assertStringNotContainsString('example.test', $output);
        $this->assertStringNotContainsString('Piloto', $output);
        [$code, $again] = $this->create();
        $this->assertSame(0, $code, $again);
        $this->assertStringNotContainsString('=criado', $again);

        $sandbox = $this->sandbox();
        $this->assertFalse($sandbox->isInternalDemo());
        $this->assertTrue($sandbox->is_test_account);
        $this->assertSame(UsageClassification::Test->value, $sandbox->usage_classification);
        $this->assertSame([$this->person->id], $sandbox->members()->pluck('users.id')->all());
        $this->assertSame('pro', app(EffectiveSubscriptions::class)->inForce([$sandbox->id])->get($sandbox->id)?->plan?->key);
        $this->inSandbox(function (): void {
            $this->assertGreaterThan(6, SchoolClass::query()->count() + StudentIdentity::query()->count());
            $this->assertTrue(StudentIdentity::query()->pluck('display_name')->every(fn (string $name): bool => preg_match(InternalDemo::FICTITIOUS_STUDENT, $name) === 1));
        });

        $this->assertSame($before, $this->realState());
        $this->assertSame($this->real->id, $this->person->fresh()->personalOrganization()?->id);
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'admin.pilot_sandbox_provisioned')->count());

        [$code, $verify] = $this->command('lapis:pilot-sandbox:verify');
        $this->assertSame(0, $code, $verify);
        $this->assertStringContainsString('RESULTADO=OK', $verify);
    }

    #[Test]
    public function the_real_organization_opens_by_default_and_the_switch_reaches_the_sandbox(): void
    {
        $this->create();

        // Mesmo que a pertença do ensaio fosse a mais antiga.
        DB::table('organization_memberships')->where('organization_id', $this->sandbox()->id)->update(['joined_at' => '2000-01-01 00:00:00']);

        $this->actingAs($this->person)->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page->missing('pilotSandbox'));
        $this->assertSame($this->real->id, session('organization_id'));
        $this->assertSame($this->real->id, $this->person->fresh()->personalOrganization()?->id);

        $this->post('/organizations/switch', ['organization' => $this->sandbox()->ulid])->assertRedirect();
        $this->assertSame($this->sandbox()->id, session('organization_id'));
        $this->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page->where('pilotSandbox', true));
    }

    /**
     * A Sala de Aula abre no ensaio a quem também está no piloto da Sala. É intencional: não tem dados de
     * alunos e grava na conta da pessoa (`classroom_settings`), nunca numa organização.
     */
    #[Test]
    public function the_classroom_pilot_opens_there_and_saves_only_to_the_persons_account(): void
    {
        config(['lapis.classroom.enabled' => false, 'lapis.classroom.pilot_user_ids' => [$this->person->getKey()]]);
        $this->create();
        $this->actingAs($this->person)->withSession(['organization_id' => $this->sandbox()->id]);
        $real = $this->realState();
        $students = DB::table('student_identities')->where('organization_id', $this->sandbox()->id)->count();

        $this->get('/sala-de-aula')->assertOk();
        $this->putJson('/sala-de-aula/preferencias', ['revision' => 0, 'preferences' => [
            'ambiente' => 'biblioteca', 'som' => 'cristal', 'inicial' => 'nenhuma', 'marcadorFecho' => 'atual',
            'mostrarHora' => true, 'aviso30' => false, 'inicialDestaque' => false, 'fraseModo' => 'sessao',
            'fraseFixa' => null, 'fraseFimFixa' => null, 'rotacao' => 5, 'depoisDoFim' => 'manter',
            'genero' => 'neutro', 'fav' => [], 'ocultas' => [],
        ]])->assertOk();

        $this->assertSame($this->sandbox()->id, session('organization_id'));
        $this->assertSame([$this->person->getKey()], DB::table('classroom_settings')->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->all());
        $this->assertSame($real, $this->realState());
        $this->assertSame($students, DB::table('student_identities')->where('organization_id', $this->sandbox()->id)->count());
    }

    #[Test]
    public function retiring_takes_it_out_of_the_selector_and_keeps_the_data(): void
    {
        $this->create();
        $students = DB::table('student_identities')->where('organization_id', $this->sandbox()->id)->count();

        [$code, $output] = $this->command('lapis:pilot-sandbox:retire', ['--apply' => true, '--operator' => $this->operator->id]);

        $this->assertSame(0, $code, $output);
        $this->assertSame([$this->real->id], $this->person->organizations()->pluck('organizations.id')->all());
        $this->assertSame($students, DB::table('student_identities')->where('organization_id', $this->sandbox()->id)->count());
        $this->actingAs($this->person)->withSession(['organization_id' => $this->sandbox()->id])->get('/dashboard')->assertOk();
        $this->assertSame($this->real->id, session('organization_id'));

        $this->create();
        $this->assertSame(2, $this->person->organizations()->count());
    }

    #[Test]
    public function the_listed_person_gets_a_reading_there_with_the_fake_engine(): void
    {
        config(['lapis.ai.driver' => 'fake', 'lapis.ai.model' => 'fake-model', 'lapis.ai.pilot.enabled' => true]);
        app(FakeAiTextProvider::class)->willReturn((string) json_encode([
            'sintese' => [['modelo' => 'convem_confirmar', 'sujeito' => 'Resultado global', 'fact_ids' => ['F1']]],
        ]));
        $this->create();
        [$class, $enrollment] = $this->inSandbox(function (): array {
            $class = SchoolClass::query()->where('label', InternalDemoScenario::EVOLUTION_CLASS)->sole();

            return [$class, $class->enrollments()->where('class_number', 1)->sole()];
        });
        $parameters = ['class' => $class->ulid, 'enrollment' => $enrollment->ulid];

        $this->actingAs($this->person)->withSession(['organization_id' => $this->sandbox()->id])
            ->get(route('student-progress.student', $parameters))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('individualAnalysis.available', true)->etc());
        $this->post(route('student-progress.analyse-results', $parameters))->assertSessionHas('aiResults');
        $this->assertSame(['sintese', 'consolidar'], array_column(session('aiResults')['analysis']['sections'], 'key'));
    }

    // ------------------------------------------------------------ só alunos fictícios, um só membro

    #[Test]
    public function only_fictitious_students_can_be_written_there(): void
    {
        $this->create();

        $this->inSandbox(function (): void {
            $identity = StudentIdentity::query()->firstOrFail();

            $this->assertRefused(fn () => $identity->fresh()->update(['display_name' => 'Maria Inventada']));
            $this->assertRefused(fn () => $identity->fresh()->update(['birth_date' => '2015-01-01']));
            $this->assertRefused(fn () => $identity->fresh()->update(['photo_path' => 'photos/x.jpg']));
            $this->assertRefused(fn () => $identity->fresh()->update(['school_number' => '12']));
        });
    }

    #[Test]
    public function nobody_else_gets_in(): void
    {
        $this->create();
        $other = User::factory()->create();
        $sandbox = $this->sandbox();

        $this->assertRefused(fn () => app(AddOrganizationMember::class)->add($sandbox, $other));
        $this->assertRefused(fn () => app(CreateOrRenewOrganizationInvitation::class)->invite($sandbox, $this->person, 'colega-ficticia@example.test'));
        $this->assertSame(1, $sandbox->members()->count());
    }

    #[Test]
    public function collaboration_and_sharing_are_closed_from_the_sandbox_only(): void
    {
        config(['lapis.personal_collaboration_enabled' => true, 'lapis.material_sharing_enabled' => true]);
        $this->create();
        $person = $this->person;
        $tenancy = app(CurrentOrganization::class);

        $this->inSandbox(function () use ($person): void {
            $this->assertFalse(app(PersonalCollaboration::class)->participates($person));
            $this->assertFalse(app(MaterialSharing::class)->participates($person));
            $this->assertRefused(fn () => app(CollaborationInvitations::class)->inviteByEmail($person, 'colega-ficticia@example.test', null));
            $this->assertRefused(fn () => app(CollaborationInvitations::class)->createCode($person, null));
            $this->assertSame($this->real->id, app(PersonalCollaboration::class)->personalOrganization($person)?->id);
        });

        $tenancy->runFor($this->real, function () use ($person): void {
            $this->assertTrue(app(PersonalCollaboration::class)->participates($person));
            app(CollaborationInvitations::class)->createCode($person, null);
        });
    }

    #[Test]
    public function the_marks_that_follow_from_it_cannot_be_dropped(): void
    {
        $this->create();

        $this->assertRefused(fn () => app(SetTestAccount::class)->set($this->sandbox(), $this->operator, false));
        $this->assertRefused(fn () => app(SetUsageClassification::class)->set($this->sandbox(), $this->operator, UsageClassification::Real));
    }

    // ------------------------------------------------------------ indicadores, métricas e avisos

    #[Test]
    public function commercial_figures_and_the_backoffice_do_not_change(): void
    {
        $metrics = fn (): array => app(CommercialMetrics::class)->snapshot()['accounts'];
        $before = $metrics();

        $this->create();
        $sandbox = $this->sandbox();

        $this->assertSame($before, $metrics());
        $this->assertSame(0, app(CommercialListing::class)->query(new CommercialFilters)->where('organization_id', $sandbox->id)->count());
        $this->assertNull(app(FounderSeats::class)->claim($sandbox));
        $this->assertTrue(TrialNotices::isTestOrInternal($sandbox));
        $this->assertFalse($this->person->can('subscribe', $sandbox));
        $this->assertTrue($this->person->can('subscribe', $this->real));

        $this->actingAs($this->operator)->get('/admin')->assertOk()
            ->assertInertia(fn ($page) => $page->where('organizations.data', fn ($rows) => collect($rows)->pluck('ulid')->doesntContain($sandbox->ulid)));
        $this->get('/admin/accounts/'.$sandbox->ulid)->assertNotFound();
        $this->post('/admin/accounts/'.$sandbox->ulid.'/deactivate')->assertNotFound();
        $this->get('/admin/commercial/'.$sandbox->ulid)->assertNotFound();
        $this->get('/admin/accounts/'.$this->real->ulid)->assertOk();
        $this->assertNull($this->person->fresh()->deactivated_at);
    }

    #[Test]
    public function usage_is_recorded_for_the_person_in_the_real_organization_and_never_in_the_sandbox(): void
    {
        $this->create();
        $this->startUsageCollectionAt('2026-12-01 00:00:00');
        Route::middleware(['web', 'auth', 'organization'])->post('/_usage/sandbox-view', function (UsageRecorder $recorder) {
            $recorder->view(UsageFeature::Lessons);

            return response('ok');
        });

        foreach ([$this->real, $this->sandbox()] as $organization) {
            $this->actingAs($this->person)->withSession(['organization_id' => $organization->id])->post('/_usage/sandbox-view')->assertOk();
        }

        $this->assertSame([$this->real->id], DB::table('usage_events')->pluck('organization_id')->map(fn ($id): int => (int) $id)->all());

        app(AggregateUsage::class)->run(CarbonImmutable::now());

        $this->assertSame([$this->real->id], DB::table('usage_daily_rollups')->distinct()->pluck('organization_id')->map(fn ($id): int => (int) $id)->all());
        // As turmas do ensaio não são «ter turma».
        $this->assertNull(DB::table('usage_user_states')->where('user_id', $this->person->id)->value('class_available_since'));

        $this->real->forceFill(['usage_classification' => 'real'])->save();
        $scope = new InsightsScope(UsageFilters::preset(30, CarbonImmutable::parse('2026-12-31'), UsageSegment::Real), app(CurrentSubscriptions::class));
        $this->assertContains($this->person->id, $scope->userIds());
        $test = new InsightsScope(UsageFilters::preset(30, CarbonImmutable::parse('2026-12-31'), UsageSegment::Test), app(CurrentSubscriptions::class));
        $this->assertNotContains($this->person->id, $test->userIds());

        $profile = app(PersonProfiles::class)->for([$this->person])[$this->person->id];
        $this->assertFalse($profile['flags']['test']);
        $this->assertCount(1, $profile['organizations']);
    }

    // ------------------------------------------------------------ encerramento

    #[Test]
    public function closing_the_account_anonymises_the_real_organization_and_cleans_the_sandbox(): void
    {
        $this->create();
        app(RequestPersonalAccountClosure::class)->request($this->person);
        $this->travel(400)->days();

        app(AnonymiseClosedAccount::class)->execute($this->person->fresh());

        $this->assertNotNull($this->person->fresh()->anonymized_at);
        $this->assertSame('Organização encerrada', $this->real->fresh()->name);
        $this->assertSame('Organização encerrada', $this->sandbox()->name);
        $this->assertSame(0, DB::table('student_identities')->where('organization_id', $this->sandbox()->id)->count());
    }

    // ------------------------------------------------------------ retirar depois de desligar

    #[Test]
    public function it_can_still_be_checked_and_retired_after_the_id_leaves_the_list(): void
    {
        $this->create();
        config(['lapis.ai.pilot.user_ids' => '']);

        [$code] = $this->command('lapis:pilot-sandbox:retire', ['--apply' => true, '--operator' => $this->operator->id, '--user' => $this->person->id]);
        $this->assertSame(0, $code);
        $this->assertSame(0, $this->sandbox()->members()->count());

        [$code, $output] = $this->command('lapis:pilot-sandbox:verify', ['--user' => $this->person->id]);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('retirada=1', $output);

        // Sem --user e com um só ensaio, não é preciso dizer de quem.
        [$code] = $this->command('lapis:pilot-sandbox:verify');
        $this->assertSame(0, $code);

        // Quem não tem ensaio nem está na lista continua recusado, e nada se cria.
        [$code] = $this->command('lapis:pilot-sandbox:retire', ['--user' => $this->operator->id]);
        $this->assertNotSame(0, $code);
        [$code] = $this->command('lapis:pilot-sandbox:create', ['--apply' => true, '--operator' => $this->operator->id, '--user' => $this->person->id]);
        $this->assertNotSame(0, $code);
    }

    #[Test]
    public function retiring_ends_the_unsold_plan_and_creating_again_restores_it(): void
    {
        $this->create();
        $inForce = fn () => app(EffectiveSubscriptions::class)->inForce([$this->sandbox()->id])->get($this->sandbox()->id)?->plan?->key;
        $this->assertSame('pro', $inForce());

        $this->command('lapis:pilot-sandbox:retire', ['--apply' => true, '--operator' => $this->operator->id]);
        $this->assertNull($inForce());

        $this->travel(1)->minutes();
        $this->create();
        $this->assertSame('pro', $inForce());
    }

    // ------------------------------------------------------------ áreas experimentais

    #[Test]
    public function nothing_experimental_is_asked_for_or_activated_from_the_sandbox(): void
    {
        $this->create();
        $this->travelTo(Carbon::parse('2027-01-04 10:00:00', 'Europe/Lisbon'));
        config([
            'lapis.experimental_areas.accompaniment' => ['activation' => 'request', 'until' => '2027-06-30', 'conditions_from' => null],
            'lapis.legal.special_education_effective_from' => '2027-01-01',
        ]);
        $area = ExperimentalAreas::for(ExperimentalAreas::ACCOMPANIMENT);
        $activation = app(ExperimentalAreaActivation::class);
        $sandbox = $this->sandbox();

        $this->assertSame(ExperimentalAreaActivation::AVAILABLE, $activation->status($this->real, $this->person, $area));
        $this->assertSame(ExperimentalAreaActivation::UNAVAILABLE, $activation->status($sandbox, $this->person, $area));
        $this->assertSame(Activation::UNAVAILABLE, app(Activation::class)->status($sandbox, $this->person));
        $this->assertRefused(fn () => app(RequestExperimentalAreaAccess::class)->handle($sandbox, $this->person, $area));

        // Um pedido que lá estivesse (posto à mão) não chega à fila nem se decide.
        app(RequestExperimentalAreaAccess::class)->handle($this->real, $this->person, $area);
        $request = ExperimentalAccessRequest::query()->withoutGlobalScope('organization')->sole();
        DB::table('experimental_access_requests')->where('id', $request->id)->update(['organization_id' => $sandbox->id]);

        $this->actingAs($this->operator)->get('/admin/experimental-access')->assertOk()
            ->assertInertia(fn ($page) => $page->where('requests.data', []));

        foreach (['approve', 'decline'] as $decision) {
            $this->post("/admin/experimental-access/{$request->ulid}/{$decision}")->assertNotFound();
        }
    }

    // ------------------------------------------------------------ encerramento

    #[Test]
    public function closing_the_account_erases_what_the_person_wrote_in_the_sandbox(): void
    {
        $this->create();
        $this->actingAs($this->person)->withSession(['organization_id' => $this->sandbox()->id])
            ->post('/descritores', ['dimension' => 'descriptor_difficulty', 'text' => 'Interpreta enunciados com várias etapas'])
            ->assertSessionHasNoErrors();
        $written = fn (): int => DB::table('report_library_entries')->where('organization_id', $this->sandbox()->id)->where('user_id', $this->person->id)->where('label', 'Interpreta enunciados com várias etapas')->count();
        $this->assertSame(1, $written());

        app(RequestPersonalAccountClosure::class)->request($this->person);
        $this->travel(400)->days();
        app(AnonymiseClosedAccount::class)->execute($this->person->fresh());

        $this->assertSame(0, $written());
    }
}
