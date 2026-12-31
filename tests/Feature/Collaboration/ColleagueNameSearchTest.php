<?php

namespace Tests\Feature\Collaboration;

use App\Actions\Collaboration\CollaborationInvitations;
use App\Actions\Collaboration\ErasePersonalCollaboration;
use App\Mail\PersonalCollaborationNoticeMail;
use App\Models\CollaborationBlock;
use App\Models\CollaborationInvitation;
use App\Models\CollaborationRelationship;
use App\Models\PersonalCollaborationSetting;
use App\Models\User;
use App\Support\Collaboration\ColleagueSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\Feature\Collaboration\Concerns\BuildsPersonalCollaborationFixtures;
use Tests\TestCase;

/**
 * PROCURAR COLEGAS PELO NOME (docs/colaboracao-entre-contas-pessoais.md, secção 16): só aparece
 * quem o autorizou; o que se mostra; os limites; a referência opaca; o convite, que passa pelas
 * regras dos convites por endereço e nunca mostra o endereço nem uma recusa.
 *
 * O relógio fixa-se ANTES de criar dados. SÓ DADOS FICTÍCIOS.
 */
class ColleagueNameSearchTest extends TestCase
{
    use BuildsPersonalCollaborationFixtures;
    use RefreshDatabase;
    use SubscribesOrganizations;

    private const EMPTY = ['results' => [], 'more' => false];

    private User $pro;

    private User $maria;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableCollaboration();
        $this->enableSearch();
        $this->withoutVite();
        Mail::fake();

        $this->pro = $this->proAccount('Professora Pro Fictícia', 'pro-ficticia@example.test');
        $this->maria = $this->baseAccount('Maria João Sá-Conceição', 'maria-ficticia@example.test');
    }

    private function enableSearch(): void
    {
        config([
            'lapis.legal.personal_collaboration_effective_from' => '2026-10-01',
            'lapis.legal.colleague_search_effective_from' => '2026-10-01',
        ]);
    }

    private function allow(User $user, ?string $info = null, bool $findable = true): TestResponse
    {
        return $this->asPersonal($user)->post('/colaboracao/colegas/pesquisa/preferencia', ['findable_by_name' => $findable, 'professional_info' => $info]);
    }

    private function search(string $name, ?User $by = null): TestResponse
    {
        return $this->asPersonal($by ?? $this->pro)->postJson('/colaboracao/colegas/pesquisa', ['name' => $name]);
    }

    private function reference(string $name, ?User $by = null): string
    {
        return (string) $this->search($name, $by)->assertOk()->json('results.0.reference');
    }

    private function inviteFound(string $reference, ?User $by = null, ?string $introduction = null): TestResponse
    {
        return $this->asPersonal($by ?? $this->pro)->post('/colaboracao/colegas/convites/pessoa', ['reference' => $reference, 'introduction' => $introduction]);
    }

    /** @return array<string, mixed> */
    private function colleagues(User $user): array
    {
        return AssertableInertia::fromTestResponse($this->asPersonal($user)->get('/colaboracao/colegas')->assertOk())->toArray()['props'];
    }

    // ------------------------------------------------------------ a autorização

    #[Test]
    public function nobody_is_found_until_they_allow_it_and_switching_off_is_immediate(): void
    {
        $this->assertFalse($this->colleagues($this->maria)['nameSearch']['findable']);
        $this->search('Maria')->assertOk()->assertExactJson(self::EMPTY);

        // Ter outras preferências gravadas não é uma autorização.
        $this->asPersonal($this->maria)->post('/colaboracao/colegas/preferencias', ['email_notices' => true, 'accepts_invitations' => true]);
        $this->search('Maria')->assertExactJson(self::EMPTY);

        $this->allow($this->maria, 'Português, 3.º ciclo')->assertSessionHasNoErrors()->assertRedirect('/colaboracao/colegas');
        $found = $this->search('Maria')->assertOk()->assertJsonCount(1, 'results')->json('results.0');
        $this->assertSame(['reference', 'name', 'info', 'status', 'available_from'], array_keys($found));
        $this->assertSame('Maria João Sá-Conceição', $found['name']);
        $this->assertSame('Português, 3.º ciclo', $found['info']);
        $this->assertSame('available', $found['status']);

        $this->allow($this->maria, 'Português, 3.º ciclo', findable: false);
        $this->search('Maria')->assertExactJson(self::EMPTY);
        $this->assertNull(PersonalCollaborationSetting::query()->sole()->search_name);
    }

    #[Test]
    public function the_response_carries_no_identifier_no_address_and_is_never_cached(): void
    {
        $this->allow($this->maria);
        $response = $this->search('Maria')->assertOk();
        $body = (string) $response->getContent();

        $this->assertStringNotContainsString('maria-ficticia', $body);
        $this->assertStringNotContainsString((string) $this->personal($this->maria)->ulid, $body);
        $this->assertStringNotContainsString('"id"', $body);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        // Cifrada com um valor novo de cada vez: duas pesquisas não dão a mesma referência.
        $this->assertNotSame($response->json('results.0.reference'), $this->reference('Maria'));
    }

    /** @return array<string, array{string, bool}> */
    public static function queries(): array
    {
        return [
            'início do nome' => ['mar', true],
            'sem acentos' => ['joao', true],
            'com acentos e maiúsculas' => ['MARÍA JOÃO', true],
            'depois de um hífen' => ['conceicao', true],
            'duas palavras, por qualquer ordem' => ['Sá Maria', true],
            'meio de uma palavra' => ['aria', false],
            'uma das palavras não corresponde' => ['Maria Costa', false],
            'percentagem não é um caráter especial' => ['%ria', false],
            'sublinhado não é um caráter especial' => ['M_ria', false],
        ];
    }

    #[Test]
    #[DataProvider('queries')]
    public function the_match_is_at_the_start_of_the_words_without_accents_or_case(string $query, bool $found): void
    {
        $this->allow($this->maria);

        $this->search($query)->assertOk()->assertJsonCount($found ? 1 : 0, 'results');
    }

    #[Test]
    public function fewer_than_three_letters_are_refused_and_do_not_count_as_a_search(): void
    {
        config(['lapis.personal_collaboration.name_search.per_minute' => 1]);

        foreach (['', 'Ma', '%%%', '   ', 'M J S', '___'] as $short) {
            $this->search($short)->assertUnprocessable()->assertJsonValidationErrors('name');
        }

        $this->search('Maria')->assertOk();
    }

    #[Test]
    public function the_professional_information_is_one_short_line_without_contacts(): void
    {
        foreach (['ana@example.test', 'Veja www.exemplo.pt', 'https://exemplo', 'Matemática 912 345 678', '+351 21 123 45 67', str_repeat('x', 81)] as $refused) {
            $this->allow($this->maria, $refused)->assertSessionHasErrors('professional_info');
        }
        $this->assertSame(0, PersonalCollaborationSetting::query()->count());

        $this->allow($this->maria, "  Matemática,\n 2026-2027,   grupo 500 ")->assertSessionHasNoErrors();
        $this->assertSame('Matemática, 2026-2027, grupo 500', $this->search('Maria')->json('results.0.info'));
    }

    #[Test]
    public function switching_off_never_fails_because_of_an_old_professional_information(): void
    {
        $this->allow($this->maria, 'Matemática, grupo 500')->assertSessionHasNoErrors();
        // Uma informação gravada antes de um filtro mais exigente, que hoje já não passaria.
        PersonalCollaborationSetting::query()->where('user_id', $this->maria->id)->update(['professional_info' => 'Veja premio.xyz']);

        $this->allow($this->maria, 'Veja premio.xyz', false)->assertSessionHasNoErrors();
        $setting = PersonalCollaborationSetting::query()->where('user_id', $this->maria->id)->sole();
        $this->assertFalse((bool) $setting->findable_by_name);
        $this->assertSame('Veja premio.xyz', $setting->professional_info);

        // Mudar o texto, ou voltar a ligar, volta a validar — e a mensagem diz o trecho.
        $this->allow($this->maria, 'Veja premio.xyz e mais', false)->assertSessionHasErrors(['professional_info' => 'A informação profissional não pode ter endereços de email, ligações nem números de telefone (em «premio.xyz»). Se é uma abreviatura ou o fim de uma frase, deixe um espaço depois do ponto.']);
        $this->allow($this->maria, 'Veja premio.xyz', true)->assertSessionHasErrors('professional_info');

        // As abreviaturas coladas de sempre passam.
        $this->allow($this->maria, 'Esc.Sec.de Leiria, Dep.de Matemática', true)->assertSessionHasNoErrors();
    }

    #[Test]
    public function a_name_that_is_an_address_cannot_be_made_searchable(): void
    {
        $odd = $this->baseAccount('rosa.ficticia@example.test', 'rosa@example.test');
        $this->allow($odd)->assertSessionHasErrors('findable_by_name');

        // E quem passa a ter um nome assim deixa de aparecer.
        $this->allow($this->maria);
        $this->maria->update(['name' => 'maria@example.test']);
        $this->search('maria')->assertExactJson(self::EMPTY);
    }

    #[Test]
    public function the_search_follows_a_change_of_name(): void
    {
        $this->allow($this->maria);
        $this->maria->update(['name' => 'Maria Nova Fictícia']);

        $this->search('Nova')->assertJsonPath('results.0.name', 'Maria Nova Fictícia');
        $this->search('Conceição')->assertExactJson(self::EMPTY);
    }

    // ------------------------------------------------------------ quem não aparece

    /** @return array<string, array{string}> */
    public static function reasonsNotToAppear(): array
    {
        return array_combine($reasons = ['unverified', 'deactivated', 'closing', 'anonymised', 'operator', 'technician', 'test account', 'internal demo', 'refuses invitations', 'blocked the searcher', 'blocked by the searcher', 'no personal organization'], array_map(fn (string $reason): array => [$reason], $reasons));
    }

    #[Test]
    #[DataProvider('reasonsNotToAppear')]
    public function whoever_cannot_receive_the_invitation_is_indistinguishable_from_nobody(string $reason): void
    {
        $this->allow($this->maria);
        $reference = $this->reference('Maria');

        match ($reason) {
            'unverified' => $this->maria->forceFill(['email_verified_at' => null])->save(),
            'deactivated' => $this->maria->forceFill(['deactivated_at' => now()])->save(),
            'closing' => $this->maria->forceFill(['closure_requested_at' => now()])->save(),
            'anonymised' => $this->maria->forceFill(['anonymized_at' => now()])->save(),
            'operator' => $this->maria->forceFill(['is_platform_admin' => true])->save(),
            'technician' => $this->maria->forceFill(['is_support_technician' => true])->save(),
            'test account' => $this->personal($this->maria)->forceFill(['is_test_account' => true])->save(),
            // A conta de demonstração interna nunca é encontrada, pela marca e não pelo nome.
            'internal demo' => $this->personal($this->maria)->forceFill(['is_internal_demo' => true])->save(),
            'refuses invitations' => PersonalCollaborationSetting::query()->where('user_id', $this->maria->id)->update(['accepts_invitations' => false]),
            'blocked the searcher' => $this->blockBetween($this->maria, $this->pro),
            'blocked by the searcher' => $this->blockBetween($this->pro, $this->maria),
            default => $this->personal($this->maria)->forceFill(['type' => 'institutional'])->save(),
        };

        $this->search('Maria')->assertOk()->assertExactJson(self::EMPTY);

        // E a referência de há um momento deixa de servir, com a mesma frase em todos os casos.
        $this->inviteFound($reference)->assertSessionHasErrors(['reference' => 'Não foi possível convidar a partir desta pesquisa. Procure de novo pelo nome.']);
        $this->assertSame(0, CollaborationInvitation::query()->count());
    }

    private function blockBetween(User $blocker, User $blocked): void
    {
        (new CollaborationBlock)->forceFill(['blocker_id' => $blocker->id, 'blocked_id' => $blocked->id])->save();
    }

    #[Test]
    public function nobody_finds_themselves(): void
    {
        $this->allow($this->pro);
        $this->search('Professora')->assertExactJson(self::EMPTY);
    }

    // ------------------------------------------------------------ quem pesquisa

    #[Test]
    public function only_who_may_invite_may_search_and_never_in_a_support_session(): void
    {
        $this->allow($this->maria);
        $this->search('Maria', $this->maria)->assertForbidden();
        $this->asPersonal($this->maria)->post('/colaboracao/colegas/convites/pessoa', ['reference' => 'x'])->assertForbidden();

        $operator = User::factory()->create(['is_platform_admin' => true]);
        $support = ['organization_id' => $this->personal($this->pro)->id, 'impersonator_id' => $operator->id];
        foreach (['pesquisa' => ['name' => 'Maria'], 'convites/pessoa' => ['reference' => 'x'], 'pesquisa/preferencia' => ['findable_by_name' => true]] as $path => $data) {
            $this->actingAs($this->pro)->withSession($support)->postJson('/colaboracao/colegas/'.$path, $data)->assertNotFound();
        }
    }

    #[Test]
    public function without_the_key_or_the_date_of_the_legal_texts_nothing_of_this_exists(): void
    {
        $this->allow($this->maria);
        $reference = $this->reference('Maria');

        foreach ([
            ['lapis.personal_collaboration_enabled' => false],
            ['lapis.legal.colleague_search_effective_from' => null],
            ['lapis.legal.colleague_search_effective_from' => '2026-10-16'],
            ['lapis.legal.personal_collaboration_effective_from' => null],
        ] as $off) {
            $this->enableSearch();
            config(['lapis.personal_collaboration_enabled' => true]);
            config($off);

            $this->search('Maria')->assertNotFound();
            $this->inviteFound($reference)->assertNotFound();
            $this->allow($this->maria)->assertNotFound();

            if (config('lapis.personal_collaboration_enabled')) {
                $this->assertArrayNotHasKey('nameSearch', $this->colleagues($this->pro));
            }
        }
    }

    #[Test]
    public function at_most_ten_people_come_back_without_a_total(): void
    {
        foreach (range(1, 12) as $i) {
            $this->allow($this->baseAccount(sprintf('Repetida Fictícia %02d', $i), "repetida{$i}@example.test"));
        }

        $response = $this->search('Repetida')->assertOk()->assertJsonCount(10, 'results')->assertJsonPath('more', true);
        $this->assertSame(['results', 'more'], array_keys($response->json()));
        $this->search('Repetida 12')->assertJsonCount(1, 'results')->assertJsonPath('more', false);
    }

    #[Test]
    public function the_limits_per_minute_and_per_day_hold_per_account(): void
    {
        config(['lapis.personal_collaboration.name_search.per_minute' => 2, 'lapis.personal_collaboration.name_search.per_day' => 3]);
        $other = $this->proAccount('Outra Pro Fictícia', 'outra-pro@example.test');

        $this->search('Maria')->assertOk();
        $this->search('Maria')->assertOk();
        $this->search('Maria')->assertUnprocessable()->assertJsonPath('errors.name.0', 'Fez muitas pesquisas seguidas. Espere um minuto e tente de novo.');
        $this->search('Maria', $other)->assertOk();

        $this->travel(61)->seconds();
        $this->search('Maria')->assertOk();
        $this->search('NOME-PROCURADO')->assertUnprocessable()->assertJsonPath('errors.name.0', 'Atingiu o limite de 3 pesquisas por dia. Pode pesquisar de novo amanhã, ou convidar por email ou com um código.');
        $this->travel(61)->seconds();
        $this->search('Maria')->assertUnprocessable();

        // Um só registo, sem o que se procurou.
        $audit = DB::table('audit_events')->where('event', 'collaboration_search.daily_limit_reached')->sole();
        $this->assertSame(['limit' => 3], json_decode((string) $audit->properties, true));

        $this->travel(1)->days();
        $this->search('Maria')->assertOk();
    }

    #[Test]
    public function neither_the_searched_text_nor_who_was_found_is_recorded_anywhere(): void
    {
        $this->allow($this->maria, 'INFORMACAO-FICTICIA');
        $before = DB::table('audit_events')->count();

        $this->search('Maria')->assertJsonCount(1, 'results');
        $this->assertSame($before, DB::table('audit_events')->count());

        $audit = DB::table('audit_events')->where('event', 'collaboration_search.discovery_changed')->sole();
        $this->assertSame(['findable' => true], json_decode((string) $audit->properties, true));
        $this->assertStringNotContainsString('INFORMACAO', json_encode(DB::table('audit_events')->get(), JSON_THROW_ON_ERROR));
    }

    // ------------------------------------------------------------ o convite

    #[Test]
    public function inviting_from_the_search_follows_the_rules_of_every_invitation_and_never_shows_the_address(): void
    {
        $this->allow($this->maria);
        $this->inviteFound($this->reference('Maria'), introduction: 'Sou a professora do 7.º B.')->assertSessionHasNoErrors()->assertRedirect('/colaboracao/colegas');

        $invitation = CollaborationInvitation::query()->sole();
        $this->assertTrue($invitation->by_name);
        $this->assertNull($invitation->email);
        Mail::assertSent(PersonalCollaborationNoticeMail::class, fn (PersonalCollaborationNoticeMail $mail): bool => $mail->hasTo('maria-ficticia@example.test'));

        $props = $this->colleagues($this->pro);
        $this->assertSame('Maria João Sá-Conceição', $props['sent'][0]['label']);
        $this->assertStringNotContainsString('maria-ficticia', json_encode($props, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('maria-ficticia', json_encode(DB::table('audit_events')->get(), JSON_THROW_ON_ERROR));

        // Quem já tem convite não traz referência.
        $this->search('Maria')->assertJsonPath('results.0.status', 'invited')->assertJsonPath('results.0.reference', null);

        $received = $this->colleagues($this->maria)['received'];
        $this->assertSame('Sou a professora do 7.º B.', $received[0]['introduction']);
        $this->asPersonal($this->maria)->post("/colaboracao/colegas/convites/{$received[0]['ulid']}/resposta", ['response' => 'accept'])->assertRedirect();

        $this->assertNotNull(CollaborationRelationship::activeBetween($this->pro->id, $this->maria->id));
        $this->search('Maria')->assertJsonPath('results.0.status', 'colleague')->assertJsonPath('results.0.reference', null);
        $this->assertStringNotContainsString('maria-ficticia', json_encode($this->colleagues($this->pro), JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function a_reference_serves_only_who_searched_for_a_short_time_and_untouched(): void
    {
        $other = $this->proAccount('Outra Pro Fictícia', 'outra-pro@example.test');
        $this->allow($this->maria);
        $reference = $this->reference('Maria');

        $this->inviteFound($reference, $other)->assertSessionHasErrors('reference');
        $this->inviteFound(strrev($reference))->assertSessionHasErrors('reference');
        $this->inviteFound((string) $this->maria->id)->assertSessionHasErrors('reference');

        $this->travel(16)->minutes();
        $this->inviteFound($reference)->assertSessionHasErrors('reference');
        $this->assertSame(0, CollaborationInvitation::query()->count());
    }

    #[Test]
    public function the_daily_limit_the_pending_and_the_interval_are_those_of_every_invitation(): void
    {
        $this->allow($this->maria);
        $reference = $this->reference('Maria');

        config(['lapis.personal_collaboration.invitations_per_day' => 1]);
        $this->asPersonal($this->pro)->post('/colaboracao/colegas/convites', ['email' => 'ninguem@example.test'])->assertSessionHasNoErrors();
        $this->inviteFound($reference)->assertSessionHasErrors(['reference' => 'Atingiu o limite de 1 convites por dia. Pode convidar de novo amanhã.']);

        config(['lapis.personal_collaboration.invitations_per_day' => 10]);
        $this->inviteFound($reference, introduction: 'Veja www.exemplo.pt')->assertSessionHasErrors('introduction');
        $this->inviteFound($reference)->assertSessionHasNoErrors();
        $this->inviteFound($reference)->assertSessionHasErrors(['reference' => 'Já tem um convite à espera de resposta para esta pessoa.']);

        $this->travel(15)->days();
        $this->search('Maria')->assertJsonPath('results.0.status', 'waiting')->assertJsonPath('results.0.available_from', '2026-11-28')->assertJsonPath('results.0.reference', null);
        $this->travel(30)->days();
        $this->search('Maria')->assertJsonPath('results.0.status', 'available');
    }

    #[Test]
    public function a_refusal_is_never_told_by_the_list_nor_by_the_search(): void
    {
        $this->allow($this->maria);
        $this->inviteFound($this->reference('Maria'));
        $this->asPersonal($this->pro)->post('/colaboracao/colegas/convites', ['email' => 'maria-ficticia@example.test'])->assertSessionHasNoErrors();

        $sentBefore = $this->colleagues($this->pro)['sent'];
        $searchBefore = $this->search('Maria')->assertOk()->assertJsonPath('results.0.status', 'invited')->json();

        // Convidada pelos dois meios, vê um convite só; a resposta vale para os dois.
        $received = $this->colleagues($this->maria)['received'];
        $this->assertCount(1, $received);
        $this->asPersonal($this->maria)->post("/colaboracao/colegas/convites/{$received[0]['ulid']}/resposta", ['response' => 'decline'])->assertRedirect();
        $this->assertSame([], $this->colleagues($this->maria)['received']);

        $this->assertSame($sentBefore, $this->colleagues($this->pro)['sent'], 'A lista de quem convidou não muda com a recusa.');
        $this->assertSame($searchBefore, $this->search('Maria')->json());

        // O endereço de um convite recusado sai no fim da validade, como o dos outros.
        $this->travel(15)->days();
        app(CollaborationInvitations::class)->sweep();
        $this->assertSame(0, CollaborationInvitation::query()->whereNotNull('email')->count());
    }

    #[Test]
    public function an_invitation_by_address_never_tells_that_the_address_belongs_to_the_person_found(): void
    {
        $this->allow($this->maria);
        $this->asPersonal($this->pro)->post('/colaboracao/colegas/convites', ['email' => 'maria-ficticia@example.test'])->assertSessionHasNoErrors();

        // Convidada por endereço: a pesquisa não o revela, e o convite pelo nome não é recusado por isso.
        $reference = $this->reference('Maria');
        $this->assertNotSame('', $reference);
        $this->inviteFound($reference)->assertSessionHasNoErrors();
        $this->assertSame(2, CollaborationInvitation::query()->distinct()->count('email_hash'));

        // Aceite um, o outro fica sem resposta para quem convidou e deixa de aparecer a quem recebeu.
        $ulid = $this->colleagues($this->maria)['received'][0]['ulid'];
        $this->asPersonal($this->maria)->post("/colaboracao/colegas/convites/{$ulid}/resposta", ['response' => 'accept'])->assertRedirect();
        $this->assertSame([], $this->colleagues($this->maria)['received']);
    }

    #[Test]
    public function an_invitation_from_the_search_can_be_reported_and_the_support_sees_who_was_invited(): void
    {
        $this->allow($this->maria);
        $this->inviteFound($this->reference('Maria'));
        $ulid = CollaborationInvitation::query()->sole()->ulid;

        $this->asPersonal($this->maria)->post("/colaboracao/colegas/convites/{$ulid}/denunciar")->assertRedirect();
        $this->artisan('collaboration:report-lookup', ['reference' => 'colaboracao-convite:'.$ulid])
            ->expectsOutputToContain('pesquisa pelo nome')
            ->expectsOutputToContain('Quem foi convidado')
            ->doesntExpectOutputToContain('maria-ficticia@example.test')
            ->assertSuccessful();
    }

    #[Test]
    public function closing_the_account_erases_the_preference_the_information_and_the_invitation(): void
    {
        $this->allow($this->maria, 'Português');
        $this->inviteFound($this->reference('Maria'));

        app(ErasePersonalCollaboration::class)->for($this->maria);

        $this->assertSame(0, PersonalCollaborationSetting::query()->count());
        $this->assertSame(0, CollaborationInvitation::query()->count());
        $this->search('Maria')->assertExactJson(self::EMPTY);
    }

    #[Test]
    public function homonyms_are_told_apart_by_the_information_they_wrote(): void
    {
        $twin = $this->baseAccount('Maria João Sá-Conceição', 'homonima@example.test');
        $this->allow($this->maria, 'Português, 3.º ciclo');
        $this->allow($twin, 'Matemática, secundário');

        $results = $this->search('Maria')->assertJsonCount(2, 'results')->json('results');
        $this->assertEqualsCanonicalizing(['Português, 3.º ciclo', 'Matemática, secundário'], array_column($results, 'info'));

        $maths = collect($results)->firstWhere('info', 'Matemática, secundário');
        $this->inviteFound($maths['reference']);
        $this->assertSame($twin->id, CollaborationInvitation::query()->sole()->invitee_id);
    }

    // ------------------------------------------------------------ a migração

    #[Test]
    public function the_migration_is_additive_idempotent_and_refuses_to_revert_with_data(): void
    {
        $migration = require base_path('database/migrations/2027_02_20_000100_add_name_search_to_personal_collaboration.php');

        $migration->up();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('personal_collaboration_settings', 'search_name'));
        $this->assertFalse(Schema::hasColumn('collaboration_invitations', 'by_name'));

        // Quem já tinha preferências continua sem autorizar nada.
        DB::table('personal_collaboration_settings')->insert(['user_id' => $this->maria->id, 'email_notices' => false, 'accepts_invitations' => true]);
        $migration->up();
        $migration->up();
        $this->assertFalse(PersonalCollaborationSetting::query()->sole()->findable_by_name);
        $this->assertFalse(PersonalCollaborationSetting::emailNoticesFor($this->maria));

        $this->allow($this->maria);
        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    #[Test]
    public function the_limits_come_from_the_configuration(): void
    {
        $this->assertSame(
            ['min_letters' => 3, 'results' => 10, 'per_minute' => 10, 'per_day' => 60, 'reference_minutes' => 15, 'professional_info_max' => 80],
            ColleagueSearch::limits(),
        );
    }
}
