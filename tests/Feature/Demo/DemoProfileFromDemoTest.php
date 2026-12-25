<?php

namespace Tests\Feature\Demo;

use App\Actions\Demo\CreateProfileFromDemo;
use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\AuditEvent;
use App\Models\Domain;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\ProfileVersionStatus;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Audit\AuditLog;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Demo\Concerns\EnablesDemoClass;
use Tests\TestCase;

/**
 * «Usar este perfil como ponto de partida» (D13): a única escrita da
 * demonstração. Cria UM perfil real em rascunho, com a estrutura do exemplo, e
 * nada mais; só com confirmação; com a mesma Policy e o mesmo módulo da criação
 * de perfis; sem nunca substituir um perfil existente.
 */
class DemoProfileFromDemoTest extends TestCase
{
    use EnablesDemoClass, RefreshDatabase;

    /** Tabelas que a ação NUNCA pode tocar: tudo o que é da turma, e não do perfil. */
    private const UNTOUCHED_TABLES = [
        'students', 'student_identities', 'enrollments', 'classes', 'instruments', 'instrument_items',
        'student_item_scores', 'classifications', 'evidence_records', 'reports', 'usage_events',
    ];

    private User $teacher;

    /** @var array{year: int, subject: int} */
    private array $destination;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacher = User::factory()->create();
        $this->destination = $this->destinationFor($this->teacher);
    }

    /**
     * Um ano letivo e uma disciplina REAIS da organização pessoal de quem se dá.
     *
     * @return array{year: int, subject: int}
     */
    private function destinationFor(User $user): array
    {
        $organization = $this->organizationOf($user);

        return app(CurrentOrganization::class)->runFor($organization, fn (): array => [
            'year' => AcademicYear::factory()->recycle($organization)->create(['label' => '2026/2027'])->id,
            'subject' => Subject::factory()->recycle($organization)->create(['name' => 'Português'])->id,
        ]);
    }

    private function organizationOf(User $user): Organization
    {
        $organization = $user->personalOrganization();
        $this->assertNotNull($organization);

        return $organization;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Português – 7.º ano (ponto de partida)',
            'academic_year_id' => $this->destination['year'],
            'subject_id' => $this->destination['subject'],
            'grade_level' => '7.º',
            'confirmed' => true,
        ], $overrides);
    }

    /** @return array<string, int> */
    private function untouchedCounts(): array
    {
        return array_map(fn (string $table): int => DB::table($table)->count(), array_combine(self::UNTOUCHED_TABLES, self::UNTOUCHED_TABLES));
    }

    private function profilesCount(): int
    {
        return AssessmentProfile::withoutGlobalScope('organization')->withTrashed()->count();
    }

    /** O diálogo pede a prop opcional por recarga parcial, como o `router.reload({ only })`. */
    private function offerAs(User $user): AssertableInertia
    {
        $offer = null;

        $this->actingAs($user)->get('/demonstracao/pauta')->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$offer): void {
                // Abrir a pauta não calcula a oferta: só a recarga parcial do diálogo a pede.
                $page->missing('profileStarter')
                    ->reloadOnly('profileStarter', function (AssertableInertia $reload) use (&$offer): void {
                        $offer = $reload;
                    });
            });

        $this->assertInstanceOf(AssertableInertia::class, $offer);

        return $offer;
    }

    /** @return array<string, mixed> */
    private function offerDataAs(User $user): array
    {
        $data = [];
        $this->offerAs($user)->where('profileStarter', function (Collection $starter) use (&$data): bool {
            $data = $starter->toArray();

            return true;
        });

        return $data;
    }

    // ------------------------------------------------------------------ criação

    #[Test]
    public function it_creates_exactly_one_draft_profile_and_nothing_else(): void
    {
        $profilesBefore = $this->profilesCount();
        $untouchedBefore = $this->untouchedCounts();

        $response = $this->actingAs($this->teacher)->post('/demonstracao/perfil', $this->payload());

        $this->assertSame($profilesBefore + 1, $this->profilesCount());
        $this->assertSame($untouchedBefore, $this->untouchedCounts(), 'Nada da turma fictícia pode ser criado: nem alunos, nem inscrições, nem elementos, nem classificações.');

        $profile = AssessmentProfile::withoutGlobalScope('organization')->latest('id')->firstOrFail();
        $response->assertRedirect('/assessment-profiles/'.$profile->ulid.'/edit');

        $this->assertSame($this->organizationOf($this->teacher)->id, $profile->organization_id);
        $this->assertSame('Português – 7.º ano (ponto de partida)', $profile->name);
        $this->assertSame($this->destination['year'], $profile->academic_year_id);
        $this->assertSame($this->destination['subject'], $profile->subject_id);
        $this->assertSame(CreateProfileFromDemo::DESCRIPTION_NOTE, $profile->description);
        $this->assertSame(['7.º'], $profile->gradeLevels()->pluck('grade_level')->all());

        $toast = session('inertia.flash_data')['toast'];
        $this->assertSame(['type' => 'success', 'message' => 'Perfil criado em rascunho. Nada da turma fictícia foi copiado.'], $toast);
    }

    #[Test]
    public function the_profile_is_a_draft_not_active_and_not_attached_to_any_class(): void
    {
        $this->actingAs($this->teacher)->post('/demonstracao/perfil', $this->payload())->assertRedirect();

        $profile = AssessmentProfile::withoutGlobalScope('organization')->firstOrFail();
        $this->assertNull($profile->current_version_id, 'O perfil não pode ficar ativo.');
        $this->assertNull($profile->archived_at);

        $versions = $profile->versions()->get();
        $this->assertCount(1, $versions);
        $this->assertSame(ProfileVersionStatus::Draft, $versions->first()?->status);
        $this->assertSame(0, DB::table('classes')->whereIn('assessment_profile_version_id', $versions->pluck('id'))->count());
    }

    #[Test]
    public function it_copies_the_example_structure_with_the_system_scale(): void
    {
        $this->actingAs($this->teacher)->post('/demonstracao/perfil', $this->payload())->assertRedirect();

        $profile = AssessmentProfile::withoutGlobalScope('organization')->firstOrFail();
        $version = $profile->versions()->with(['domains.domain', 'scale'])->firstOrFail();

        $this->assertNotNull($version->scale);
        $this->assertSame('Escala 1 a 5', $version->scale->name);
        $this->assertNull($version->scale->organization_id, 'A escala é a de sistema, não uma cópia.');

        $domains = $version->domains->sortBy('sequence')->map(fn ($row): array => [$row->domain->name, (float) $row->weight_percent])->values()->all();
        $this->assertSame([
            ['Oralidade', 20.0], ['Leitura', 25.0], ['Educação Literária', 20.0], ['Escrita', 20.0], ['Gramática', 15.0],
        ], $domains);

        // Os domínios ficam na disciplina REAL escolhida, nunca na fictícia do cenário.
        foreach ($version->domains as $row) {
            $this->assertSame($this->destination['subject'], $row->domain->subject_id);
        }
        $this->assertSame(0, Subject::withoutGlobalScope('organization')->where('code', 'PT7DEMO')->count());
    }

    #[Test]
    public function decimal_weights_reach_the_decimal_column_as_strings_never_as_float(): void
    {
        // O cenário só tem inteiros: a mesma Action, com uma estrutura de ponderações
        // decimais. O ProfileBuilder real escreve; o espião só regista o que recebeu.
        $spy = new class extends ProfileBuilder
        {
            /** @var list<list<array{name: string, weight: float|string}>> */
            public array $received = [];

            public function create(array $attributes, int $scaleId, array $domains, array $gradeLevels = []): AssessmentProfile
            {
                $this->received[] = $domains;

                return parent::create($attributes, $scaleId, $domains, $gradeLevels);
            }
        };
        $this->app->instance(ProfileBuilder::class, $spy);
        $this->app->bind(CreateProfileFromDemo::class, fn ($app) => new class($app->make(ProfileBuilder::class), $app->make(AuditLog::class), $app->make(Entitlements::class)) extends CreateProfileFromDemo
        {
            public function structure(): array
            {
                return [
                    'domains' => [
                        ['name' => 'Oralidade', 'weight' => '12.5'],
                        ['name' => 'Leitura', 'weight' => '37.5'],
                        ['name' => 'Escrita', 'weight' => '33.3333'],
                        ['name' => 'Gramática', 'weight' => '16.6667'],
                    ],
                    'scale' => 'Escala 1 a 5',
                    'subject' => 'Português',
                    'grade_level' => '7.º',
                ];
            }
        });

        $this->actingAs($this->teacher)->post('/demonstracao/perfil', $this->payload())->assertRedirect();

        // Chegam ao construtor como as strings do cenário, sem passar por float.
        $this->assertCount(1, $spy->received);
        $this->assertSame(['12.5', '37.5', '33.3333', '16.6667'], array_column($spy->received[0], 'weight'));

        // E ficam na coluna DECIMAL exatamente assim.
        $profile = AssessmentProfile::withoutGlobalScope('organization')->firstOrFail();
        $weights = $profile->versions()->firstOrFail()->domains()->orderBy('sequence')->pluck('weight_percent')->all();
        $this->assertSame(['12.5000', '37.5000', '33.3333', '16.6667'], $weights);
    }

    #[Test]
    public function it_records_the_normal_profile_creation_audit_event_and_nothing_new(): void
    {
        $this->actingAs($this->teacher)->post('/demonstracao/perfil', $this->payload())->assertRedirect();

        $profile = AssessmentProfile::withoutGlobalScope('organization')->firstOrFail();
        $events = AuditEvent::withoutGlobalScope('organization')->get();

        $this->assertSame(['assessment_profile.created'], $events->pluck('event')->unique()->values()->all());
        $this->assertCount(1, $events);
        $this->assertSame($profile->id, (int) $events->first()?->subject_id);
        $this->assertSame(0, DB::table('usage_events')->count());
    }

    // ------------------------------------------------------------- confirmação

    #[Test]
    public function without_explicit_confirmation_nothing_is_created(): void
    {
        foreach ([['confirmed' => false], ['confirmed' => '0'], ['confirmed' => null]] as $override) {
            $this->actingAs($this->teacher)->from('/demonstracao/pauta')
                ->post('/demonstracao/perfil', $this->payload($override))
                ->assertRedirect('/demonstracao/pauta')
                ->assertSessionHasErrors('confirmed');
        }

        $payload = $this->payload();
        unset($payload['confirmed']);
        $this->actingAs($this->teacher)->post('/demonstracao/perfil', $payload)->assertSessionHasErrors('confirmed');

        $this->assertSame(0, $this->profilesCount());
        $this->assertSame(0, AuditEvent::withoutGlobalScope('organization')->count());
    }

    #[Test]
    public function the_destination_is_required(): void
    {
        $this->actingAs($this->teacher)
            ->post('/demonstracao/perfil', $this->payload(['name' => '  ', 'academic_year_id' => null, 'subject_id' => null]))
            ->assertSessionHasErrors(['name', 'academic_year_id', 'subject_id']);

        $this->assertSame(0, $this->profilesCount());
    }

    // ----------------------------------------------------- autorização e limites

    #[Test]
    public function a_member_who_cannot_create_profiles_is_refused_and_told_why(): void
    {
        $colleague = User::factory()->create();
        $organization = $this->organizationOf($this->teacher);
        $organization->members()->attach($colleague, ['joined_at' => now()]);

        $this->actingAs($colleague)->withSession(['organization_id' => $organization->id])
            ->post('/demonstracao/perfil', $this->payload())
            ->assertForbidden();
        $this->assertSame(0, $this->profilesCount());

        $this->withSession(['organization_id' => $organization->id]);
        $offer = $this->offerDataAs($colleague);
        $this->assertSame('permission', $offer['reason']);
        $this->assertStringContainsString('Só quem gere a organização', (string) $offer['message']);
        $this->assertSame([], $offer['academicYears']);
        $this->assertSame([], $offer['existingProfiles']);
    }

    #[Test]
    public function without_the_assessment_profiles_module_it_is_refused_and_told_why(): void
    {
        OrganizationModuleOverride::withoutGlobalScope('organization')->create([
            'organization_id' => $this->organizationOf($this->teacher)->id,
            'module_id' => Module::query()->where('key', 'assessment_profiles')->firstOrFail()->getKey(),
            'enabled' => false,
        ]);
        app(Entitlements::class)->flush();

        $this->actingAs($this->teacher)->post('/demonstracao/perfil', $this->payload())->assertForbidden();
        $this->assertSame(0, $this->profilesCount());

        $this->assertSame('module', $this->offerDataAs($this->teacher)['reason']);
    }

    #[Test]
    public function a_suspended_subscription_keeps_profiles_read_only_here_too(): void
    {
        $organization = $this->organizationOf($this->teacher);
        OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $organization->id)->delete();
        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->id,
            'plan_id' => Plan::where('key', 'pro')->firstOrFail()->getKey(),
            'status' => SubscriptionStatus::Suspended,
            'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
        ]);
        app(Entitlements::class)->flush();

        $this->actingAs($this->teacher)->post('/demonstracao/perfil', $this->payload())->assertForbidden();
        $this->assertSame(0, $this->profilesCount());
    }

    #[Test]
    public function the_offer_for_an_owner_shows_the_structure_and_the_real_destinations(): void
    {
        $offer = $this->offerDataAs($this->teacher);

        $this->assertNull($offer['reason']);
        $this->assertSame('Escala 1 a 5', $offer['structure']['scale']);
        $this->assertSame(['Oralidade', 'Leitura', 'Educação Literária', 'Escrita', 'Gramática'], array_column($offer['structure']['domains'], 'name'));
        $this->assertSame([['id' => $this->destination['year'], 'label' => '2026/2027']], $offer['academicYears']);
        $this->assertSame([['id' => $this->destination['subject'], 'label' => 'Português']], $offer['subjects']);
        $this->assertSame('Português – 7.º ano (ponto de partida)', $offer['defaultName']);
    }

    #[Test]
    public function without_a_school_year_or_a_subject_the_offer_says_what_is_missing(): void
    {
        $teacher = User::factory()->create();
        $this->assertSame('no_year', $this->offerDataAs($teacher)['reason']);

        $organization = $this->organizationOf($teacher);
        app(CurrentOrganization::class)->runFor($organization, fn () => AcademicYear::factory()->recycle($organization)->create());
        $this->assertSame('no_subject', $this->offerDataAs($teacher)['reason']);
    }

    // ------------------------------------------------------------------ tenancy

    #[Test]
    public function another_organizations_year_or_subject_is_refused(): void
    {
        $stranger = User::factory()->create();
        $foreign = $this->destinationFor($stranger);

        $this->actingAs($this->teacher)
            ->post('/demonstracao/perfil', $this->payload(['academic_year_id' => $foreign['year'], 'subject_id' => $foreign['subject']]))
            ->assertSessionHasErrors(['academic_year_id', 'subject_id']);

        $this->assertSame(0, $this->profilesCount());
    }

    #[Test]
    public function the_created_profile_does_not_appear_in_another_organization(): void
    {
        $this->actingAs($this->teacher)->post('/demonstracao/perfil', $this->payload())->assertRedirect();
        $profile = AssessmentProfile::withoutGlobalScope('organization')->firstOrFail();

        $stranger = User::factory()->create();
        $this->destinationFor($stranger);

        $offer = $this->offerDataAs($stranger);
        $this->assertSame([], $offer['existingProfiles']);
        $this->actingAs($stranger)->get('/assessment-profiles')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('profiles', 0));
        $this->actingAs($stranger)->get('/assessment-profiles/'.$profile->ulid.'/edit')->assertNotFound();

        // E o mesmo nome noutra organização não é um duplicado: cria o seu próprio rascunho.
        $strangerDestination = app(CurrentOrganization::class)->runFor($this->organizationOf($stranger), fn (): array => [
            'year' => AcademicYear::query()->value('id'),
            'subject' => Subject::query()->value('id'),
        ]);
        $this->actingAs($stranger)->post('/demonstracao/perfil', $this->payload([
            'academic_year_id' => $strangerDestination['year'],
            'subject_id' => $strangerDestination['subject'],
        ]))->assertRedirect();

        $this->assertSame(1, AssessmentProfile::withoutGlobalScope('organization')->where('organization_id', $this->organizationOf($stranger)->id)->count());
        $this->assertSame(1, AssessmentProfile::withoutGlobalScope('organization')->where('organization_id', $this->organizationOf($this->teacher)->id)->count());
    }

    // -------------------------------------------------------------- duplicação

    #[Test]
    public function a_profile_with_the_same_name_is_reported_and_never_replaced(): void
    {
        $this->actingAs($this->teacher)->post('/demonstracao/perfil', $this->payload())->assertRedirect();
        $existing = AssessmentProfile::withoutGlobalScope('organization')->firstOrFail();
        $existing->forceFill(['description' => 'Ajustado pelo professor.'])->save();
        $snapshot = $existing->fresh()?->toArray();
        $versionIds = $existing->versions()->pluck('id')->all();
        $auditBefore = AuditEvent::withoutGlobalScope('organization')->count();

        // O mesmo nome com outras maiúsculas e espaços, e noutro ano letivo: continua a ser o mesmo nome.
        $otherYear = app(CurrentOrganization::class)->runFor(
            $this->organizationOf($this->teacher),
            fn (): int => AcademicYear::factory()->recycle($this->organizationOf($this->teacher))->create(['label' => '2027/2028'])->id,
        );

        $this->actingAs($this->teacher)->from('/demonstracao/pauta')
            ->post('/demonstracao/perfil', $this->payload(['name' => '  PORTUGUÊS – 7.º ANO   (ponto de partida) ', 'academic_year_id' => $otherYear]))
            ->assertRedirect('/demonstracao/pauta')
            ->assertSessionHasErrors(['name' => 'Já existe um perfil com este nome. Pode abrir o perfil existente ou escolher outro nome: o existente não é alterado.']);

        $this->assertSame(1, $this->profilesCount());
        $this->assertSame($snapshot, $existing->fresh()?->toArray(), 'O perfil existente não pode ser alterado.');
        $this->assertSame($versionIds, $existing->versions()->pluck('id')->all());
        $this->assertSame($auditBefore, AuditEvent::withoutGlobalScope('organization')->count());

        // A oferta lista o existente, para o diálogo oferecer abri-lo.
        $this->assertSame([['ulid' => $existing->ulid, 'name' => $existing->name]], $this->offerDataAs($this->teacher)['existingProfiles']);

        // Com outro nome, cria outro rascunho ao lado, sem tocar no primeiro.
        $this->actingAs($this->teacher)->post('/demonstracao/perfil', $this->payload(['name' => 'Português – 7.º ano (versão 2)']))->assertRedirect();
        $this->assertSame(2, $this->profilesCount());
        $this->assertSame($snapshot, $existing->fresh()?->toArray());
    }

    // ------------------------------------------------- ids e campos fictícios

    #[Test]
    public function the_request_refuses_any_field_beyond_the_destination(): void
    {
        $attempts = [
            'domains' => ['domains' => [['name' => 'Oralidade', 'weight' => 100]]],
            'scale_id' => ['scale_id' => 1],
            'students' => ['students' => ['s01', 's18']],
            'instruments' => ['instruments' => ['teste-1']],
            'scores' => ['cells' => ['teste-1' => ['s01' => ['1' => 5]]]],
            'decisions' => ['teacher_decision_example' => ['student' => 's18', 'decided_level_code' => '4']],
            'scenario_key' => ['scenario' => 'portugues-7'],
            'profile_ulid' => ['assessment_profile' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'],
        ];

        foreach ($attempts as $label => $extra) {
            $this->actingAs($this->teacher)
                ->post('/demonstracao/perfil', $this->payload($extra))
                ->assertSessionHasErrors('request', "O campo «{$label}» tinha de ser recusado.");
        }

        $this->assertSame(0, $this->profilesCount());
    }

    #[Test]
    public function scenario_identifiers_are_not_accepted_as_the_destination(): void
    {
        // As chaves do cenário (disciplina, ano, aluno) não são ids reais.
        $this->actingAs($this->teacher)
            ->post('/demonstracao/perfil', $this->payload(['subject_id' => 'PT7DEMO', 'academic_year_id' => '2026/2027']))
            ->assertSessionHasErrors(['subject_id', 'academic_year_id']);

        $this->actingAs($this->teacher)
            ->post('/demonstracao/perfil', $this->payload(['subject_id' => ['s18']]))
            ->assertSessionHasErrors('subject_id');

        $this->assertSame(0, $this->profilesCount());
    }

    #[Test]
    public function a_guest_is_sent_to_the_login(): void
    {
        $this->post('/demonstracao/perfil', $this->payload())->assertRedirect('/login');
        $this->assertSame(0, $this->profilesCount());
    }

    #[Test]
    public function the_dialog_shows_the_name_an_existing_domain_has_in_the_subject_which_is_the_name_the_profile_gets(): void
    {
        // A disciplina já tem o domínio ORALIDADE, renomeado pelo professor.
        $organization = $this->organizationOf($this->teacher);
        app(CurrentOrganization::class)->runFor($organization, fn (): Domain => Domain::query()->create([
            'subject_id' => $this->destination['subject'],
            'code' => ProfileBuilder::domainCode('Oralidade', 0),
            'name' => 'Expressão oral',
            'sequence' => 1,
        ]));

        $offer = $this->offerDataAs($this->teacher);
        $this->assertSame('Expressão oral', $offer['subjectDomains'][$this->destination['subject']][0]);
        $this->assertCount(1, $offer['subjectDomains'][$this->destination['subject']], 'Só a Oralidade existe; os outros são novos.');

        $this->actingAs($this->teacher)->post('/demonstracao/perfil', $this->payload())->assertRedirect();

        $names = app(CurrentOrganization::class)->runFor($organization, function (): array {
            $profile = AssessmentProfile::query()->firstOrFail();

            return $profile->versions()->firstOrFail()->domains()->with('domain')->orderBy('sequence')->get()
                ->map(fn ($profileDomain): string => (string) $profileDomain->domain->name)->all();
        });
        $this->assertSame(['Expressão oral', 'Leitura', 'Educação Literária', 'Escrita', 'Gramática'], $names, 'O perfil tem o nome que o diálogo mostrou.');
    }

    #[Test]
    public function a_name_that_differs_only_in_accents_is_the_same_name(): void
    {
        $this->actingAs($this->teacher)->post('/demonstracao/perfil', $this->payload(['name' => 'Portugues – 7.º ano (ponto de partida)']))->assertRedirect();

        $this->actingAs($this->teacher)->from('/demonstracao/pauta')
            ->post('/demonstracao/perfil', $this->payload(['name' => 'Português – 7.º ano (ponto de partida)']))
            ->assertRedirect('/demonstracao/pauta')
            ->assertSessionHasErrors('name');

        $this->assertSame(1, $this->profilesCount());
    }

    #[Test]
    public function the_unique_index_refusal_is_a_422_with_a_clear_message_and_nothing_is_created(): void
    {
        // Um perfil ELIMINADO com o mesmo nome, ano e disciplina: a validação não o vê
        // (não se pode abrir), mas o índice único continua a recusar o nome.
        $this->actingAs($this->teacher)->post('/demonstracao/perfil', $this->payload())->assertRedirect();
        AssessmentProfile::withoutGlobalScope('organization')->firstOrFail()->delete();
        $profiles = $this->profilesCount();
        $domains = DB::table('domains')->count();
        $audit = AuditEvent::withoutGlobalScope('organization')->count();

        $this->actingAs($this->teacher)->from('/demonstracao/pauta')
            ->post('/demonstracao/perfil', $this->payload())
            ->assertRedirect('/demonstracao/pauta')
            ->assertSessionHasErrors(['name' => 'Já existe um perfil com um nome equivalente neste ano letivo e nesta disciplina (sem contar maiúsculas nem acentos), mesmo que já tenha sido eliminado. Escolha outro nome: nada foi criado.']);

        $this->assertSame($profiles, $this->profilesCount());
        $this->assertSame($domains, DB::table('domains')->count());
        $this->assertSame($audit, AuditEvent::withoutGlobalScope('organization')->count());
    }
}
