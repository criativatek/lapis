<?php

namespace Tests\Feature\Sharing;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Actions\DataExports\GenerateDataExport;
use App\Actions\Organizations\LeaveOrganization;
use App\Actions\Sharing\CrossAccountShares;
use App\Http\Controllers\InstrumentAccountShareController;
use App\Http\Middleware\RequireMaterialSharing;
use App\Mail\PersonalCollaborationNoticeMail;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AuditEvent;
use App\Models\CollaborationBlock;
use App\Models\CollaborationInvitationStatus;
use App\Models\CrossAccountShare;
use App\Models\DataExport;
use App\Models\Domain;
use App\Models\Instrument;
use App\Models\InstrumentOrigin;
use App\Models\InstrumentOriginType;
use App\Models\InstrumentStudentComment;
use App\Models\InstrumentType;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\PersonalCollaborationSetting;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\SupportRequest;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\ProfileBuilder;
use App\Services\StudentEnrollmentService;
use App\Support\Collaboration\PersonalCollaborationNotice;
use App\Support\Entitlements\Entitlements;
use App\Support\Sharing\InstrumentShareSnapshot;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use Illuminate\Testing\TestResponse;
use Inertia\Support\SessionKey;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * «Partilhar um elemento de avaliação com outro utilizador do Lapispro» (CrossAccountShare): por
 * email, a contas de QUALQUER escola, com uma FOTOGRAFIA cifrada da estrutura tirada no envio.
 * Aceitar, recusar, retirar, copiar com correspondência de domínios, sem enumeração, sem leituras
 * entre organizações. SÓ DADOS FICTÍCIOS; nenhum email real sai (Mail::fake).
 */
class CrossAccountShareTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private const STUDENT_NAME = 'Aluna Fictícia Marcadora';

    private const COMMENT = 'Comentário privado marcador';

    private const INTERNAL_NOTE = 'Nota interna marcadora';

    private const NOTE = 'Critério: dicção 10 + fluência 30';

    private const AUTHOR_SCHOOL = 'Escola Fictícia do Alto Marcador';

    private const RECIPIENT_SCHOOL = 'Escola Fictícia do Vale Marcador';

    private User $author;

    private Organization $authorOrg;

    private User $recipient;

    private Organization $recipientOrg;

    private SchoolClass $authorClass;

    private SchoolClass $recipientClass;

    private Instrument $instrument;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();
        config([
            'lapis.personal_collaboration_enabled' => true,
            'lapis.material_sharing_enabled' => true,
            // Os textos legais que descrevem a partilha estão em vigor (sem eles não se envia).
            'lapis.legal.material_sharing_effective_from' => '2026-10-01',
        ]);
        Mail::fake();

        [$this->author, $this->authorOrg] = $this->account('Autora Fictícia', 'autora@example.test', 'pro', self::AUTHOR_SCHOOL);
        [$this->recipient, $this->recipientOrg] = $this->account('Destinatária Fictícia', 'destinataria@example.test', 'pro', self::RECIPIENT_SCHOOL);

        // A autora tem Oralidade (OR), Leitura (LEI) e Escrita (ESC). A destinatária tem «Comunicação
        // oral» com o código OR (corresponde pelo código) e «leitura» com outro código (corresponde
        // pelo nome); não tem Escrita.
        $this->authorClass = $this->classWithDomains($this->authorOrg, $this->author, '7.º A', [['Oralidade', 'OR', 40], ['Leitura', 'LEI', 40], ['Escrita', 'ESC', 20]]);
        $this->recipientClass = $this->classWithDomains($this->recipientOrg, $this->recipient, '7.º B', [['Comunicação oral', 'OR', 50], ['leitura', 'LT', 50]]);
        $this->instrument = $this->authorInstrument();
    }

    // ------------------------------------------------------------------ fixtures

    /**
     * @return array{User, Organization}
     */
    private function account(string $name, string $email, string $plan, string $orgName): array
    {
        $user = User::factory()->create(['name' => $name, 'email' => $email]);
        $organization = $user->personalOrganization();
        $organization->forceFill(['name' => $orgName])->save();
        $this->subscribeOrganizationTo($organization, $plan);

        return [$user, $organization];
    }

    /**
     * @param  list<array{string, string, int}>  $domains  nome, código, peso
     */
    private function classWithDomains(Organization $organization, User $owner, string $label, array $domains): SchoolClass
    {
        return $this->inTenant($organization, function () use ($organization, $owner, $label, $domains): SchoolClass {
            $year = AcademicYear::create(['label' => '2026/2027', 'starts_on' => '2026-09-14', 'ends_on' => '2027-06-30', 'status' => 'active', 'country_code' => 'PT']);
            $year->periods()->create(['label' => '1.º Semestre', 'kind' => 'term', 'sequence' => 1, 'starts_on' => '2026-09-14', 'ends_on' => '2027-01-29', 'status' => 'open']);
            $subject = Subject::factory()->recycle($organization)->create(['name' => 'Português']);
            $profile = app(ProfileBuilder::class)->create(
                ['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => 'Perfil fictício', 'description' => 'Teste'],
                Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id,
                array_map(fn (array $domain): array => ['name' => $domain[0], 'weight' => $domain[2]], $domains),
                ['7.º'],
            );
            $version = app(ActivateProfileVersion::class)->activate($profile->draftVersion(), $owner);

            foreach ($domains as [$name, $code]) {
                Domain::query()->where('name', $name)->update(['code' => $code]);
            }

            $class = SchoolClass::create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => $label,
                'grade_level' => '7.º', 'status' => 'active', 'assessment_profile_version_id' => $version->id,
            ]);
            $class->teachers()->attach($owner, ['role' => 'owner']);

            return $class;
        });
    }

    private function authorInstrument(): Instrument
    {
        return $this->inTenant($this->authorOrg, function (): Instrument {
            $domain = fn (string $code): int => (int) Domain::query()->where('code', $code)->value('id');

            $instrument = app(InstrumentBuilder::class)->create($this->authorClass, [
                'academic_period_id' => $this->periodOf($this->authorOrg)->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Ficha de leitura fictícia',
                'applied_on' => '2026-10-15',
                'status' => 'prepared',
                'counts_toward_classification' => true,
                'purpose' => 'summative',
                'total_points' => 100,
                'internal_notes' => self::INTERNAL_NOTE,
            ], [
                ['code' => 'Q1', 'label' => 'Leitura em voz alta', 'points_possible' => 40, 'criterion_note' => self::NOTE, 'domains' => [['domain_id' => $domain('OR'), 'allocation_percent' => 100]]],
                ['code' => 'Q2', 'label' => 'Compreensão do texto', 'points_possible' => 40, 'domains' => [['domain_id' => $domain('LEI'), 'allocation_percent' => 100]]],
                ['code' => 'Q3', 'label' => 'Pequeno texto', 'points_possible' => 20, 'domains' => [['domain_id' => $domain('ESC'), 'allocation_percent' => 100]]],
            ]);

            $enrollment = app(StudentEnrollmentService::class)->enrollNew($this->authorClass, ['name' => self::STUDENT_NAME, 'class_number' => 1, 'enrolled_on' => '2026-09-14']);
            StudentItemScore::query()->create([
                'instrument_id' => $instrument->id,
                'instrument_item_id' => $instrument->items()->firstOrFail()->id,
                'enrollment_id' => $enrollment->id,
                'result_state' => 'assessed',
                'points_earned' => 31,
            ]);
            InstrumentStudentComment::query()->create(['instrument_id' => $instrument->id, 'enrollment_id' => $enrollment->id, 'body' => self::COMMENT]);

            return $instrument;
        });
    }

    private function periodOf(Organization $organization): AcademicPeriod
    {
        return $this->inTenant($organization, fn (): AcademicPeriod => AcademicPeriod::query()->orderBy('id')->firstOrFail());
    }

    /**
     * @return TestResponse<Response>
     */
    /**
     * Como a interface: pré-visualiza (POST, com a mensagem) e envia com o hash da fotografia vista.
     * Quando a pré-visualização é recusada, envia sem hash válido — a recusa vem antes.
     *
     * @return TestResponse<Response>
     */
    private function send(User $as, Organization $organization, Instrument $instrument, string $email, ?string $message = null): TestResponse
    {
        $hash = $this->preview($as, $organization, $instrument, $message)->json('snapshot_hash');

        return $this->actAs($as, $organization)
            ->from("/instruments/{$instrument->ulid}")
            ->post("/instruments/{$instrument->ulid}/partilhas-externas", ['email' => $email, 'message' => $message, 'snapshot_hash' => is_string($hash) ? $hash : str_repeat('0', 64)]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function preview(User $as, Organization $organization, Instrument $instrument, ?string $message = null, ?string $email = null): TestResponse
    {
        return $this->actAs($as, $organization)->postJson("/instruments/{$instrument->ulid}/partilhas-externas/pre-visualizacao", ['message' => $message, 'email' => $email]);
    }

    /** A rotina diária das partilhas (e dos convites), como corre em produção. */
    private function sweep(): void
    {
        $command = $this->artisan('collaboration:sweep-invitations');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->assertSuccessful();
    }

    private function lastShare(): CrossAccountShare
    {
        return CrossAccountShare::query()->orderByDesc('id')->firstOrFail();
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    private function props(TestResponse $response): array
    {
        return AssertableInertia::fromTestResponse($response->assertOk())->toArray()['props'];
    }

    private function accept(User $as, Organization $organization, CrossAccountShare $share): void
    {
        $this->actAs($as, $organization)->post("/colaboracao/materiais/{$share->ulid}/resposta", ['decision' => 'accept'])
            ->assertRedirect("/colaboracao/materiais/{$share->ulid}");
    }

    /**
     * O que a destinatária recebe na página de criar da sua turma, para a partilha indicada.
     *
     * @return array<string, mixed>|null
     */
    private function sharedOnCreatePage(CrossAccountShare $share, ?User $as = null, ?Organization $organization = null, ?SchoolClass $class = null): ?array
    {
        $class ??= $this->recipientClass;
        $props = $this->props($this->actAs($as ?? $this->recipient, $organization ?? $this->recipientOrg)->get("/classes/{$class->ulid}/instruments/create"));

        return collect($props['sharedInstruments'] ?? [])->firstWhere('share_ulid', $share->ulid);
    }

    /**
     * @param  array<string, mixed>  $shared
     * @param  array<string, string>  $notes
     * @return TestResponse<Response>
     */
    private function copy(array $shared, array $notes, ?User $as = null, ?Organization $organization = null, ?SchoolClass $class = null): TestResponse
    {
        $organization ??= $this->recipientOrg;
        $class ??= $this->recipientClass;

        return $this->actAs($as ?? $this->recipient, $organization)->post("/classes/{$class->ulid}/instruments", [
            'title' => $shared['title'],
            'academic_period_id' => $this->periodOf($organization)->id,
            'instrument_type_id' => $this->inTenant($organization, fn () => InstrumentType::where('code', 'TEST')->firstOrFail()->id),
            'applied_on' => '2026-11-03',
            'submission_intent' => 'save',
            'purpose' => 'summative',
            'counts_toward_classification' => true,
            'total_points' => $shared['total_points'],
            'allow_bonus' => false,
            'shared_source' => $shared['share_ulid'],
            'items' => array_map(fn (array $item): array => [
                'code' => $item['code'],
                'label' => $item['label'],
                'points_possible' => $item['points_possible'],
                'criterion_note' => $notes[$item['ulid']] ?? '',
                'domains' => $item['domains'],
            ], $shared['items']),
        ]);
    }

    private function recipientCopy(): Instrument
    {
        return $this->inTenant($this->recipientOrg, fn () => Instrument::query()->where('class_id', $this->recipientClass->id)->with('items.domainAllocations')->sole());
    }

    // ------------------------------------------------------------------ o percurso completo

    /**
     * Uma mensagem com um disfarce seguido de milhares de pontos não rebenta a pré-visualização (o aviso
     * não calcula o trecho) nem o envio (a recusa cita no máximo 60 carateres).
     */
    #[Test]
    public function a_long_disguised_link_in_the_message_never_breaks_the_preview_nor_the_send(): void
    {
        $message = 'premio[.]xyz/'.str_repeat('.', 1900);

        $preview = $this->preview($this->author, $this->authorOrg, $this->instrument, $message)->assertOk()->json();
        $this->assertContains('Possível contacto (e-mail, telefone ou ligação) na mensagem.', $preview['warnings']);

        $short = 'Veja premio[.]xyz/'.str_repeat('.', 400);
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test', $short)
            ->assertSessionHasErrors('message');
        $error = (string) session('errors')->first('message');
        $this->assertStringContainsString('premio[.]xyz/', $error);
        $this->assertLessThan(300, mb_strlen($error));
    }

    #[Test]
    public function a_pro_account_shares_with_a_pro_account_of_another_school_who_accepts_and_copies(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'Destinataria@Example.test', 'Para a turma do 7.º ano.')
            ->assertRedirect("/instruments/{$this->instrument->ulid}")
            ->assertSessionHasNoErrors();

        $share = $this->lastShare();
        $this->assertSame(CollaborationInvitationStatus::Pending, $share->status);
        $this->assertNull($share->recipient_id);
        $this->assertSame('destinataria@example.test', $share->email);
        // O aviso por email saiu depois da resposta, sem conteúdo.
        Mail::assertSent(PersonalCollaborationNoticeMail::class, fn (PersonalCollaborationNoticeMail $mail): bool => $mail->hasTo('destinataria@example.test') && $mail->notice === PersonalCollaborationNotice::MaterialShared);

        // A notificação na aplicação é uma contagem.
        $listing = $this->actAs($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais');
        $props = $this->props($listing);
        $this->assertSame(1, $props['materialSharesAwaiting']);
        $this->assertSame('convites', $props['tab']);
        $this->assertCount(1, $props['invitations']);
        $this->assertSame('Autora Fictícia', $props['invitations'][0]['shared_by_name']);
        $this->assertSame('Ficha de leitura fictícia', $props['invitations'][0]['title']);

        // A pré-visualização antes de aceitar: a fotografia, o nome e a mensagem; nunca a escola.
        $show = $this->actAs($this->recipient, $this->recipientOrg)->get("/colaboracao/materiais/{$share->ulid}");
        $shown = $this->props($show)['share'];
        $this->assertSame('pending', $shown['state']);
        $this->assertSame('Para a turma do 7.º ano.', $shown['message']);
        $this->assertSame(['Q1', 'Q2', 'Q3'], array_column($shown['content']['items'], 'code'));
        $this->assertSame(self::NOTE, $shown['content']['items'][0]['criterion_note']);
        $this->assertStringNotContainsString(self::AUTHOR_SCHOOL, (string) $show->getContent());

        $this->accept($this->recipient, $this->recipientOrg, $share);
        $share->refresh();
        $this->assertSame(CollaborationInvitationStatus::Accepted, $share->status);
        $this->assertSame((int) $this->recipient->id, $share->recipient_id);
        $this->assertNull($share->email, 'O endereço apaga-se ao aceitar.');

        // «Partilhados comigo» na página de criar, na mesma forma das outras fontes.
        $shared = $this->sharedOnCreatePage($share);
        $this->assertNotNull($shared);
        $this->assertSame('account', $shared['share_kind']);
        $this->assertSame('Autora Fictícia', $shared['shared_by_name']);
        $this->assertSame(['Q1', 'Q2', 'Q3'], array_column($shared['items'], 'code'));

        $notes = $this->actAs($this->recipient, $this->recipientOrg)
            ->getJson("/classes/{$this->recipientClass->ulid}/instruments/create/partilhas-externas/{$share->ulid}/notes")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->json('notes');
        $this->assertSame([$shared['items'][0]['ulid'] => self::NOTE], $notes);

        $this->copy($shared, $notes)->assertRedirect()->assertSessionHasNoErrors();

        $copy = $this->recipientCopy();
        $this->assertSame(['Q1', 'Q2', 'Q3'], $copy->items->pluck('code')->all());
        $this->assertSame(['40.00', '40.00', '20.00'], $copy->items->pluck('points_possible')->map(fn ($value): string => number_format((float) $value, 2, '.', ''))->all());
        $this->assertSame(self::NOTE, $copy->items->first()->criterion_note);

        $origin = $this->inTenant($this->recipientOrg, fn () => InstrumentOrigin::query()->sole());
        $this->assertSame((int) $copy->id, $origin->instrument_id);
        $this->assertSame(InstrumentOriginType::CrossAccountShare, $origin->origin_type);
        $this->assertSame((int) $share->id, $origin->origin_id);
        $this->assertSame($share->snapshot_hash, $origin->snapshot_hash);

        // Nada dos alunos da autora chegou à cópia.
        $this->inTenant($this->recipientOrg, function () use ($copy): void {
            $this->assertSame(0, StudentItemScore::query()->where('instrument_id', $copy->id)->count());
            $this->assertSame(0, InstrumentStudentComment::query()->where('instrument_id', $copy->id)->count());
        });
    }

    #[Test]
    public function a_base_account_receives_previews_accepts_and_copies(): void
    {
        $this->subscribeOrganizationTo($this->recipientOrg, 'base');

        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();

        $this->actAs($this->recipient, $this->recipientOrg)->get("/colaboracao/materiais/{$share->ulid}")->assertOk();
        $this->accept($this->recipient, $this->recipientOrg, $share);

        $shared = $this->sharedOnCreatePage($share);
        $this->assertNotNull($shared);
        $this->copy($shared, [])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, $this->inTenant($this->recipientOrg, fn () => Instrument::query()->where('class_id', $this->recipientClass->id)->count()));
    }

    #[Test]
    public function a_base_account_cannot_start_a_share_and_is_not_offered_the_mode(): void
    {
        $this->subscribeOrganizationTo($this->authorOrg, 'base');

        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertForbidden();
        $this->preview($this->author, $this->authorOrg, $this->instrument)->assertForbidden();
        $this->assertSame(0, CrossAccountShare::query()->count());

        $props = $this->props($this->actAs($this->author, $this->authorOrg)->get("/instruments/{$this->instrument->ulid}"));
        $this->assertArrayNotHasKey('accountSharingSummary', $props);
        $this->assertArrayNotHasKey('accountSharing', $props);
    }

    #[Test]
    public function a_member_of_an_institution_shares_an_element_of_the_institution_with_an_outside_account(): void
    {
        $member = $this->plainUser('Membro Fictício');
        $school = $this->institution($this->plainUser('Responsável Fictício'), [$member]);
        $class = $this->makeClass($school, '9.º C', [$member->id => 'owner']);
        $instrument = $this->inTenant($school, fn (): Instrument => app(InstrumentBuilder::class)->create($class, [
            'academic_period_id' => (AcademicPeriod::query()->first() ?? AcademicPeriod::factory()->recycle($school)->for($class->academicYear)->create())->id,
            'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
            'title' => 'Teste institucional fictício',
            'applied_on' => '2026-10-15',
            'status' => 'prepared',
            'counts_toward_classification' => true,
            'purpose' => 'summative',
            'total_points' => 10,
        ], [['code' => 'Q1', 'label' => 'Única', 'points_possible' => 10]]));

        $this->send($member, $school, $instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->assertSame((int) $school->id, $share->source_organization_id);

        // A instituição vê, na sua auditoria, que um elemento seu saiu — só com ids.
        $created = $this->inTenant($school, fn () => AuditEvent::query()->where('event', 'cross_account_share.created')->sole());
        $this->assertEqualsCanonicalizing(['share_id', 'instrument_id', 'has_message'], array_keys($created->properties));

        $this->accept($this->recipient, $this->recipientOrg, $share);
        $this->assertNotNull($this->sharedOnCreatePage($share));
    }

    #[Test]
    public function the_recipient_payload_never_names_a_school_or_organization_and_works_without_one(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();

        $pages = [
            $this->actAs($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais'),
            $this->actAs($this->recipient, $this->recipientOrg)->get("/colaboracao/materiais/{$share->ulid}"),
        ];
        $this->accept($this->recipient, $this->recipientOrg, $share);
        $pages[] = $this->actAs($this->recipient, $this->recipientOrg)->get("/colaboracao/materiais/{$share->ulid}");
        $pages[] = $this->actAs($this->recipient, $this->recipientOrg)->get("/classes/{$this->recipientClass->ulid}/instruments/create");

        foreach ($pages as $page) {
            $page->assertOk();
            $html = (string) $page->getContent();
            foreach ([self::AUTHOR_SCHOOL, '7.º A', self::STUDENT_NAME, self::COMMENT, self::INTERNAL_NOTE, (string) $this->authorOrg->ulid, '"source_organization_id"', '"source_material_id"', 'autora@example.test'] as $text) {
                $this->assertStringNotContainsString($text, $html);
            }
        }

        $shown = $this->props($this->actAs($this->recipient, $this->recipientOrg)->get("/colaboracao/materiais/{$share->ulid}"))['share'];
        $this->assertSame(['ulid', 'role', 'state', 'status_label', 'shared_by_name', 'recipient', 'sent_on', 'expires_on', 'waiting_until', 'revoke_repeat_from', 'decline_repeat_from', 'message', 'content', 'can_accept'], array_keys($shown));
        $this->assertSame(['title', 'subject_label', 'total_points', 'allow_bonus', 'items'], array_keys($shown['content']));

        $shared = $this->sharedOnCreatePage($share);
        $this->assertNotNull($shared);
        $this->assertSame(
            ['ulid', 'title', 'applied_on', 'total_points', 'allow_bonus', 'items', 'share_ulid', 'share_kind', 'shared_by_name', 'subject_label', 'unmatched_domains', 'renamed_domains'],
            array_keys($shared),
            'Lista branca do que viaja para a página de criar.',
        );
    }

    // ------------------------------------------------------------------ a fotografia

    #[Test]
    public function the_snapshot_carries_exactly_the_authorised_fields_and_nothing_about_students_or_the_school(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $snapshot = $this->lastShare()->snapshot;
        $this->assertIsArray($snapshot);

        $this->assertSame(InstrumentShareSnapshot::KEYS, array_keys($snapshot));
        foreach ($snapshot['items'] as $item) {
            $this->assertSame(InstrumentShareSnapshot::ITEM_KEYS, array_keys($item));
            $this->assertSame(16, strlen($item['key']));
            foreach ($item['domains'] as $domain) {
                $this->assertSame(InstrumentShareSnapshot::DOMAIN_KEYS, array_keys($domain));
            }
        }

        $json = (string) json_encode($snapshot, JSON_UNESCAPED_UNICODE);
        foreach ([self::STUDENT_NAME, self::COMMENT, self::INTERNAL_NOTE, self::AUTHOR_SCHOOL, '7.º A', '2026-10-15', (string) $this->instrument->ulid, '"weight"', '"class_id"', '"academic_period_id"', '"organization_id"', '"status"'] as $text) {
            $this->assertStringNotContainsString($text, $json);
        }
        foreach ($this->instrument->items as $item) {
            $this->assertStringNotContainsString((string) $item->ulid, $json, 'Nenhum identificador interno viaja.');
        }

        // Cifrada em repouso.
        $raw = (string) DB::table('cross_account_shares')->value('snapshot');
        $this->assertStringNotContainsString('Ficha de leitura', $raw);
    }

    /**
     * O elemento e a origem da cópia (com a versão da fotografia) gravam-se na mesma transação: se a
     * origem falhar, não fica nenhum elemento na turma da destinatária nem o registo da cópia.
     */
    #[Test]
    public function when_the_copy_origin_fails_no_instrument_is_left_behind(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->accept($this->recipient, $this->recipientOrg, $share);
        $shared = $this->sharedOnCreatePage($share);
        $this->assertNotNull($shared);
        InstrumentOrigin::creating(fn (): never => throw new \RuntimeException('Falha simulada da origem.'));

        $this->copy($shared, [])->assertServerError();

        $this->inTenant($this->recipientOrg, function (): void {
            $this->assertSame(0, Instrument::query()->where('class_id', $this->recipientClass->id)->count());
            $this->assertSame(0, AuditEvent::query()->where('event', 'instrument.created')->count());
        });
        $this->assertSame(0, InstrumentOrigin::query()->withoutGlobalScope('organization')->count());
        $this->assertSame(0, AuditEvent::query()->withoutGlobalScope('organization')->where('event', 'cross_account_share.copied')->count());
    }

    #[Test]
    public function editing_the_original_changes_neither_the_snapshot_nor_the_copy(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->accept($this->recipient, $this->recipientOrg, $share);
        $shared = $this->sharedOnCreatePage($share);
        $this->assertNotNull($shared);
        $this->copy($shared, [$shared['items'][0]['ulid'] => self::NOTE])->assertSessionHasNoErrors();
        $hash = $share->refresh()->snapshot_hash;

        $this->inTenant($this->authorOrg, function (): void {
            $this->instrument->forceFill(['title' => 'Título mudado pela autora'])->save();
            $this->instrument->items()->where('code', 'Q1')->update(['label' => 'Enunciado mudado', 'criterion_note' => 'Critério mudado']);
        });

        $share->refresh();
        $this->assertSame($hash, $share->snapshot_hash);
        $this->assertSame('Ficha de leitura fictícia', $share->snapshot['title']);
        $this->assertSame('Leitura em voz alta', $share->snapshot['items'][0]['label']);
        $this->assertSame('Ficha de leitura fictícia', $this->sharedOnCreatePage($share)['title'] ?? null);

        $copy = $this->recipientCopy();
        $this->assertSame('Ficha de leitura fictícia', $copy->title);
        $this->assertSame('Leitura em voz alta', $copy->items->first()->label);
        $this->assertSame(self::NOTE, $copy->items->first()->criterion_note);
    }

    #[Test]
    public function domains_match_by_code_then_by_normalised_name_and_the_rest_stay_without_a_domain(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->accept($this->recipient, $this->recipientOrg, $share);

        $shared = $this->sharedOnCreatePage($share);
        $this->assertNotNull($shared);

        $recipientDomain = fn (string $code): int => (int) $this->inTenant($this->recipientOrg, fn () => Domain::query()->where('code', $code)->value('id'));

        // Q1: Oralidade (OR) → «Comunicação oral» (OR), pelo código.
        $this->assertEquals([['domain_id' => $recipientDomain('OR'), 'allocation_percent' => 100]], $shared['items'][0]['domains']);
        // Q2: Leitura (LEI) → «leitura» (LT), pelo nome normalizado.
        $this->assertEquals([['domain_id' => $recipientDomain('LT'), 'allocation_percent' => 100]], $shared['items'][1]['domains']);
        // Q3: Escrita não existe na turma: fica sem domínio, sem correspondência inventada, e com aviso.
        $this->assertSame([], $shared['items'][2]['domains']);
        $this->assertSame(['Escrita'], $shared['unmatched_domains']);
        // O código OR coincide, o nome é outro: diz-se.
        $this->assertSame(['Oralidade passou a Comunicação oral'], $shared['renamed_domains']);

        // Nenhum id de domínio da autora chegou à página.
        $authorIds = $this->inTenant($this->authorOrg, fn () => Domain::query()->pluck('id')->all());
        $recipientIds = $this->inTenant($this->recipientOrg, fn () => Domain::query()->pluck('id')->all());
        foreach (array_merge(...array_column($shared['items'], 'domains')) as $allocation) {
            $this->assertContains($allocation['domain_id'], $recipientIds);
            $this->assertNotContains($allocation['domain_id'], array_diff($authorIds, $recipientIds));
        }
    }

    // ------------------------------------------------------------------ recusar, retirar, expirar

    #[Test]
    public function declining_hides_the_share_from_the_recipient_but_not_from_the_sender_and_blocking_silences_new_ones(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();

        $this->actAs($this->recipient, $this->recipientOrg)
            ->post("/colaboracao/materiais/{$share->ulid}/resposta", ['decision' => 'decline', 'block' => true])
            ->assertRedirect('/colaboracao/materiais?separador=convites');

        $this->actAs($this->recipient, $this->recipientOrg)->get("/colaboracao/materiais/{$share->ulid}")->assertNotFound();
        $this->actAs($this->recipient, $this->recipientOrg)->post("/colaboracao/materiais/{$share->ulid}/resposta", ['decision' => 'accept'])->assertNotFound();
        $this->assertSame([], $this->props($this->actAs($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais'))['invitations']);

        // Para a autora continua «à espera de resposta»: a recusa não se revela.
        $sent = $this->props($this->actAs($this->author, $this->authorOrg)->get('/colaboracao/materiais?separador=por-mim'))['sent'];
        $this->assertSame('À espera de resposta', $sent[0]['status_label']);
        $this->assertSame('destinataria@example.test', $sent[0]['recipient']);

        $this->assertTrue(CollaborationBlock::query()->where('blocker_id', $this->recipient->id)->where('blocked_id', $this->author->id)->exists());

        // Uma partilha nova de outro elemento: a resposta é a mesma, e a destinatária não a vê nem recebe aviso.
        Mail::fake();
        $other = $this->inTenant($this->authorOrg, fn (): Instrument => app(InstrumentBuilder::class)->create($this->authorClass, [
            'academic_period_id' => $this->periodOf($this->authorOrg)->id,
            'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
            'title' => 'Outro elemento fictício', 'applied_on' => '2026-10-20', 'status' => 'prepared',
            'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 10,
        ], [['code' => 'Q1', 'label' => 'Única', 'points_possible' => 10]]));
        $this->send($this->author, $this->authorOrg, $other, 'destinataria@example.test')
            ->assertRedirect("/instruments/{$other->ulid}")
            ->assertSessionHasNoErrors();
        Mail::assertNothingSent();
        $this->assertSame([], $this->props($this->actAs($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais'))['invitations']);
    }

    #[Test]
    public function revoking_before_acceptance_makes_the_share_unavailable(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();

        $this->actAs($this->author, $this->authorOrg)->from('/colaboracao/materiais?separador=por-mim')
            ->post("/colaboracao/materiais/{$share->ulid}/retirar")
            ->assertRedirect('/colaboracao/materiais?separador=por-mim');

        $share->refresh();
        $this->assertSame(CollaborationInvitationStatus::Revoked, $share->status);
        $this->assertNull($share->snapshot);
        $this->assertNull($share->email);

        $this->actAs($this->recipient, $this->recipientOrg)->get("/colaboracao/materiais/{$share->ulid}")->assertNotFound();
        $this->actAs($this->recipient, $this->recipientOrg)->post("/colaboracao/materiais/{$share->ulid}/resposta", ['decision' => 'accept'])->assertNotFound();
        $this->assertSame(0, $this->props($this->actAs($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais'))['materialSharesAwaiting']);
    }

    #[Test]
    public function revoking_after_acceptance_removes_it_from_the_list_and_the_notes_but_keeps_the_copy(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->accept($this->recipient, $this->recipientOrg, $share);
        $shared = $this->sharedOnCreatePage($share);
        $this->assertNotNull($shared);
        $this->copy($shared, [$shared['items'][0]['ulid'] => self::NOTE])->assertSessionHasNoErrors();

        $this->actAs($this->author, $this->authorOrg)->post("/colaboracao/materiais/{$share->ulid}/retirar", ['to_list' => true])
            ->assertRedirect('/colaboracao/materiais?separador=por-mim');

        $this->assertNull($share->refresh()->snapshot);
        $this->assertSame([], $this->props($this->actAs($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais?separador=comigo'))['received']);
        $this->assertNull($this->sharedOnCreatePage($share));
        $this->actAs($this->recipient, $this->recipientOrg)
            ->getJson("/classes/{$this->recipientClass->ulid}/instruments/create/partilhas-externas/{$share->ulid}/notes")
            ->assertNotFound();

        // A cópia é da destinatária e fica intacta.
        $copy = $this->recipientCopy();
        $this->assertSame(['Q1', 'Q2', 'Q3'], $copy->items->pluck('code')->all());
        $this->assertSame(self::NOTE, $copy->items->first()->criterion_note);
    }

    #[Test]
    public function a_copy_started_before_the_share_was_revoked_is_saved(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->accept($this->recipient, $this->recipientOrg, $share);
        $shared = $this->sharedOnCreatePage($share);
        $this->assertNotNull($shared);

        app(CrossAccountShares::class)->revoke($share, $this->author);

        $this->copy($shared, [])->assertRedirect()->assertSessionHasNoErrors();
        $copied = AuditEvent::withoutGlobalScope('organization')->where('event', 'cross_account_share.copied')->sole();
        $this->assertFalse($copied->properties['share_active']);
    }

    #[Test]
    public function an_unanswered_share_expires_after_fourteen_days_and_is_purged_thirty_days_later(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test', 'Mensagem fictícia')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->assertSame('Mensagem fictícia', $share->message);
        $this->assertSame('2026-10-29', $share->expires_at->toDateString());

        $this->travel(15)->days();
        $this->sweep();

        $share->refresh();
        $this->assertSame(CollaborationInvitationStatus::Expired, $share->status);
        $this->assertNull($share->email);
        $this->assertNull($share->snapshot);
        $this->assertNull($share->message);
        $this->actAs($this->recipient, $this->recipientOrg)->post("/colaboracao/materiais/{$share->ulid}/resposta", ['decision' => 'accept'])->assertNotFound();

        $this->travel(31)->days();
        $this->sweep();
        $this->assertNull(CrossAccountShare::query()->find($share->id));
    }

    // ------------------------------------------------------------------ sem enumeração, email confirmado

    #[Test]
    public function the_response_is_the_same_with_or_without_an_account_and_only_a_verified_account_is_told(): void
    {
        User::factory()->unverified()->create(['email' => 'por-confirmar@example.test']);
        $blocker = User::factory()->create(['email' => 'bloqueou@example.test']);
        CollaborationBlock::query()->create(['blocker_id' => $blocker->id, 'blocked_id' => $this->author->id]);

        $responses = [];
        foreach (['destinataria@example.test', 'ninguem@example.test', 'por-confirmar@example.test', 'bloqueou@example.test'] as $email) {
            $response = $this->send($this->author, $this->authorOrg, $this->instrument, $email);
            $responses[$email] = [$response->getStatusCode(), $response->headers->get('Location'), session(SessionKey::FLASH_DATA), session('errors')];
        }

        $first = reset($responses);
        foreach ($responses as $email => $response) {
            $this->assertSame($first, $response, "A resposta para {$email} distingue-se das outras.");
        }
        $this->assertSame(302, $first[0]);
        $this->assertNull($first[3]);

        Mail::assertSent(PersonalCollaborationNoticeMail::class, 1);
        Mail::assertSent(PersonalCollaborationNoticeMail::class, fn (PersonalCollaborationNoticeMail $mail): bool => $mail->hasTo('destinataria@example.test'));
    }

    #[Test]
    public function an_unverified_account_does_not_see_or_accept_shares(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->recipient->forceFill(['email_verified_at' => null])->save();

        $this->actAs($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais')->assertRedirect();
        $this->actAs($this->recipient, $this->recipientOrg)->post("/colaboracao/materiais/{$share->ulid}/resposta", ['decision' => 'accept'])->assertRedirect();
        $this->assertSame(0, app(CrossAccountShares::class)->pendingFor($this->recipient->refresh())->count());
        $this->assertSame(CollaborationInvitationStatus::Pending, $share->refresh()->status);
    }

    #[Test]
    public function the_sender_limits_refuse_with_a_wait_message_that_says_nothing_about_the_recipient(): void
    {
        foreach (range(1, 30) as $index) {
            $this->fakeShare(['email_hash' => hash('sha256', 'outro-'.$index)]);
        }

        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')
            ->assertSessionHasErrors(['email' => 'Atingiu o limite de 30 partilhas por dia. Tem de esperar até amanhã para partilhar de novo.']);

        CrossAccountShare::query()->update(['created_at' => now()->subDays(2)]);
        foreach (range(31, 50) as $index) {
            $this->fakeShare(['email_hash' => hash('sha256', 'outro-'.$index), 'created_at' => now()->subDays(2)]);
        }

        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')
            ->assertSessionHasErrors(['email' => 'Tem 50 partilhas à espera de resposta, o máximo. Tem de esperar que terminem, ou retire alguma.']);
    }

    #[Test]
    public function the_same_element_to_the_same_address_waits_for_the_previous_share(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')
            ->assertSessionHasErrors(['email' => 'Já partilhou este elemento com este endereço; a partilha ainda está à espera de resposta.']);
        $this->send($this->author, $this->authorOrg, $this->instrument, 'autora@example.test')
            ->assertSessionHasErrors(['email' => 'Esse é o seu próprio endereço.']);
        $this->send($this->author, $this->authorOrg, $this->instrument, 'outra@example.test', 'Veja em https://exemplo.test')
            ->assertSessionHasErrors(['message']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function fakeShare(array $attributes = []): CrossAccountShare
    {
        $share = new CrossAccountShare;
        $share->forceFill($attributes + [
            'material_type' => 'instrument',
            'channel' => 'email',
            'sender_id' => $this->author->id,
            'source_organization_id' => $this->authorOrg->id,
            'source_material_id' => 999999,
            'snapshot_hash' => str_repeat('0', 64),
            'status' => 'pending',
            'expires_at' => now()->addDays(14),
        ])->save();

        return $share;
    }

    // ------------------------------------------------------------------ isolamento e suporte

    #[Test]
    public function the_recipient_never_reaches_the_authors_organization(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->accept($this->recipient, $this->recipientOrg, $share);

        // Nenhuma rota da autora serve a destinatária, e vice-versa.
        foreach (["/instruments/{$this->instrument->ulid}", "/classes/{$this->authorClass->ulid}", "/classes/{$this->authorClass->ulid}/instruments/create"] as $url) {
            $this->assertContains($this->actAs($this->recipient, $this->recipientOrg)->get($url)->getStatusCode(), [403, 404], $url);
        }
        $this->assertContains($this->preview($this->recipient, $this->recipientOrg, $this->instrument)->getStatusCode(), [403, 404]);
        $this->assertContains($this->actAs($this->author, $this->authorOrg)->get("/classes/{$this->recipientClass->ulid}")->getStatusCode(), [403, 404]);

        // Nem pela organização da autora na sessão: não é membro dela.
        $this->assertContains($this->actAs($this->recipient, $this->authorOrg)->get("/instruments/{$this->instrument->ulid}")->getStatusCode(), [302, 403, 404]);

        // Os ponteiros do lado de quem envia não resolvem nada no tenant da destinatária.
        $this->inTenant($this->recipientOrg, function () use ($share): void {
            $this->assertNull(Instrument::query()->find($share->source_material_id));
        });

        // Notas de uma partilha de outra pessoa, ou na turma de outra pessoa: 404.
        $stranger = User::factory()->create(['email' => 'estranha@example.test']);
        $this->subscribeOrganizationTo($stranger->personalOrganization(), 'pro');
        $this->actAs($stranger, $stranger->personalOrganization())->get("/colaboracao/materiais/{$share->ulid}")->assertNotFound();
        $this->actAs($this->author, $this->authorOrg)
            ->getJson("/classes/{$this->authorClass->ulid}/instruments/create/partilhas-externas/{$share->ulid}/notes")
            ->assertNotFound();
    }

    #[Test]
    public function no_new_cross_organization_read_is_introduced(): void
    {
        $files = [
            'app/Actions/Sharing/CrossAccountShares.php',
            'app/Support/Sharing/CrossAccountSharePresenter.php',
            'app/Support/Sharing/InstrumentShareSnapshot.php',
            'app/Support/Sharing/MaterialSharing.php',
            'app/Http/Controllers/InstrumentAccountShareController.php',
            'app/Http/Controllers/MaterialSharingController.php',
            'app/Http/Middleware/RequireMaterialSharing.php',
            'app/Models/CrossAccountShare.php',
            'app/Models/InstrumentOrigin.php',
        ];

        foreach ($files as $file) {
            $source = (string) file_get_contents(base_path($file));
            $this->assertDoesNotMatchRegularExpression('/withoutGlobalScopes?\s*\(/', $source, "{$file} lê fora do isolamento.");
            $this->assertStringNotContainsString('runFor(', $source, "{$file} entra noutro tenant.");
        }

        // No InstrumentController, as leituras entre organizações continuam a ser só as que já havia.
        $controller = (string) file_get_contents(base_path('app/Http/Controllers/InstrumentController.php'));
        $this->assertSame(0, preg_match_all('/withoutGlobalScopes?\s*\(/', $controller));
    }

    #[Test]
    public function a_support_session_neither_shares_nor_accepts_nor_reads(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();

        $asSupport = fn (User $user, Organization $organization) => $this->actAs($user, $organization)->withSession(['impersonator_id' => 999]);

        $this->assertContains($asSupport($this->author, $this->authorOrg)->post("/instruments/{$this->instrument->ulid}/partilhas-externas", ['email' => 'outra@example.test'])->getStatusCode(), [403, 404]);
        $asSupport($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais')->assertNotFound();
        $asSupport($this->recipient, $this->recipientOrg)->get("/colaboracao/materiais/{$share->ulid}")->assertNotFound();
        $asSupport($this->recipient, $this->recipientOrg)->post("/colaboracao/materiais/{$share->ulid}/resposta", ['decision' => 'accept'])->assertNotFound();
        $this->assertSame(CollaborationInvitationStatus::Pending, $share->refresh()->status);
        $this->assertSame(1, CrossAccountShare::query()->count());

        $this->flushSession();
        $this->accept($this->recipient, $this->recipientOrg, $share);
        $asSupport($this->recipient, $this->recipientOrg)
            ->getJson("/classes/{$this->recipientClass->ulid}/instruments/create/partilhas-externas/{$share->ulid}/notes")
            ->assertNotFound();
        $props = $this->props($asSupport($this->recipient, $this->recipientOrg)->get("/classes/{$this->recipientClass->ulid}/instruments/create"));
        $this->assertArrayNotHasKey('sharedInstruments', $props);
    }

    /**
     * Numa sessão de suporte, nem a porta (`material-sharing`, 404) nem o controlador (403, a recusa
     * da sessão de suporte) deixam remover da lista, denunciar, retirar ou pré-visualizar. A porta e
     * a guarda verificam-se em separado: sem a porta, cada ação recusa com a mensagem da sessão de
     * suporte, e nada muda.
     */
    #[Test]
    public function a_support_session_neither_dismisses_nor_reports_nor_revokes(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->accept($this->recipient, $this->recipientOrg, $share);
        $this->flushSession();

        $refusal = __('Não é possível realizar esta ação durante uma sessão de suporte.');
        $asSupport = fn (User $user, Organization $organization) => $this->actAs($user, $organization)->withSession(['impersonator_id' => 999]);
        $writes = [
            'material-sharing.dismiss' => [$this->recipient, $this->recipientOrg, "/colaboracao/materiais/{$share->ulid}/remover", []],
            'material-sharing.report' => [$this->recipient, $this->recipientOrg, "/colaboracao/materiais/{$share->ulid}/denunciar", ['note' => '']],
            'instruments.account-shares.preview' => [$this->author, $this->authorOrg, "/instruments/{$this->instrument->ulid}/partilhas-externas/pre-visualizacao", ['email' => 'outra@example.test']],
        ];

        // Pela porta: 404, como se as rotas não existissem.
        foreach ($writes as $name => [$user, $organization, $url, $payload]) {
            $asSupport($user, $organization)->post($url, $payload)->assertNotFound();
        }

        // Pelo controlador, sem a porta: a recusa da sessão de suporte, sempre.
        $this->withoutMiddleware(RequireMaterialSharing::class);
        foreach ($writes as $name => [$user, $organization, $url, $payload]) {
            $response = $asSupport($user, $organization)->post($url, $payload);
            $this->assertSame(403, $response->getStatusCode(), "{$name} não recusou na sessão de suporte.");
            $this->assertSame($refusal, $response->exception?->getMessage(), "{$name} recusou por outro motivo.");
        }

        // Retirar não tem porta: o controlador recusa (403), pelas duas rotas.
        foreach ([
            "/colaboracao/materiais/{$share->ulid}/retirar",
            "/instruments/{$this->instrument->ulid}/partilhas-externas/{$share->ulid}/retirar",
        ] as $url) {
            $response = $asSupport($this->author, $this->authorOrg)->post($url);
            $this->assertSame(403, $response->getStatusCode(), "{$url} não recusou na sessão de suporte.");
            $this->assertSame($refusal, $response->exception?->getMessage());
        }

        $share->refresh();
        $this->assertSame(CollaborationInvitationStatus::Accepted, $share->status);
        $this->assertNull($share->dismissed_at);
        $this->assertNotNull($share->snapshot);
        $this->assertSame(0, SupportRequest::query()->withoutGlobalScope('organization')->count());
        $this->assertSame(1, CrossAccountShare::query()->count());
    }

    // ------------------------------------------------------------------ planos, fim de vida

    #[Test]
    public function an_account_that_lost_pro_still_sees_and_revokes_what_it_shared_but_sends_nothing_new(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->subscribeOrganizationTo($this->authorOrg, 'base');

        $sent = $this->props($this->actAs($this->author, $this->authorOrg)->get('/colaboracao/materiais?separador=por-mim'));
        $this->assertCount(1, $sent['sent']);
        $this->assertFalse($sent['canInitiate']);

        $this->send($this->author, $this->authorOrg, $this->instrument, 'outra@example.test')->assertForbidden();
        $this->actAs($this->author, $this->authorOrg)->post("/colaboracao/materiais/{$share->ulid}/retirar")->assertRedirect();
        $this->assertSame(CollaborationInvitationStatus::Revoked, $share->refresh()->status);
    }

    #[Test]
    public function closing_the_senders_account_ends_the_shares_and_erases_the_snapshots_but_keeps_copies(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test', 'Mensagem fictícia')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->accept($this->recipient, $this->recipientOrg, $share);
        $shared = $this->sharedOnCreatePage($share);
        $this->assertNotNull($shared);
        $this->copy($shared, [])->assertSessionHasNoErrors();

        $this->assertSame(['sent' => 1, 'received' => 0], app(CrossAccountShares::class)->eraseFor($this->author));

        $share->refresh();
        $this->assertSame(CollaborationInvitationStatus::Revoked, $share->status);
        $this->assertNull($share->snapshot);
        $this->assertNull($share->message);
        $this->assertSame(1, $this->inTenant($this->recipientOrg, fn () => Instrument::query()->where('class_id', $this->recipientClass->id)->count()));
    }

    #[Test]
    public function leaving_an_institution_ends_only_the_pending_shares_of_its_elements(): void
    {
        $member = $this->plainUser('Membro Fictício');
        $member->forceFill(['email' => 'membro@example.test'])->save();
        $school = $this->institution($this->plainUser('Responsável Fictício'), [$member]);
        $class = $this->makeClass($school, '9.º C', [$member->id => 'owner']);
        $make = fn (string $title): Instrument => $this->inTenant($school, fn (): Instrument => app(InstrumentBuilder::class)->create($class, [
            'academic_period_id' => (AcademicPeriod::query()->first() ?? AcademicPeriod::factory()->recycle($school)->for($class->academicYear)->create())->id,
            'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
            'title' => $title, 'applied_on' => '2026-10-15', 'status' => 'prepared',
            'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 10,
        ], [['code' => 'Q1', 'label' => 'Única', 'points_possible' => 10]]));

        $this->send($member, $school, $make('Elemento aceite'), 'destinataria@example.test')->assertSessionHasNoErrors();
        $accepted = $this->lastShare();
        $this->accept($this->recipient, $this->recipientOrg, $accepted);
        $this->send($member, $school, $make('Elemento pendente'), 'destinataria@example.test')->assertSessionHasNoErrors();
        $pending = $this->lastShare();

        $this->inTenant($school, fn () => app(LeaveOrganization::class)->leave($school, $member));

        $this->assertSame(CollaborationInvitationStatus::Accepted, $accepted->refresh()->status);
        $this->assertSame(CollaborationInvitationStatus::Revoked, $pending->refresh()->status);
        $this->assertNull($pending->snapshot);
    }

    // ------------------------------------------------------------------ avisos, auditoria, chave

    #[Test]
    public function the_preview_warns_about_identifying_text_without_blocking_and_the_audit_keeps_only_ids(): void
    {
        $this->inTenant($this->authorOrg, function (): void {
            $this->instrument->items()->where('code', 'Q2')->update(['criterion_note' => 'Como a '.self::STUDENT_NAME.' respondeu; ligar 912345678']);
        });

        $preview = $this->preview($this->author, $this->authorOrg, $this->instrument)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->json();

        $this->assertSame('Ficha de leitura fictícia', $preview['content']['title']);
        $warnings = implode(' | ', $preview['warnings']);
        // O aviso diz onde olhar e a palavra que o disparou, tal como está no texto de quem envia.
        // O nome completo diz-se «o nome»; o «Reveja…» aparece uma só vez, na caixa, não em cada aviso.
        $this->assertContains('Possível referência a um aluno: o nome «'.self::STUDENT_NAME.'», no critério de correção da questão Q2, pode identificar um aluno da sua turma.', $preview['warnings']);
        $this->assertContains('Possível contacto (e-mail, telefone ou ligação) no critério de correção da questão Q2.', $preview['warnings']);
        $this->assertStringNotContainsString('Reveja', $warnings);

        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->accept($this->recipient, $this->recipientOrg, $share);
        app(CrossAccountShares::class)->revoke($share, $this->author);

        $events = AuditEvent::withoutGlobalScope('organization')->where('event', 'like', 'cross_account_share.%')->orderBy('id')->get();
        $this->assertSame(['cross_account_share.created', 'cross_account_share.created', 'cross_account_share.accepted', 'cross_account_share.revoked'], $events->pluck('event')->all());
        $json = (string) json_encode($events->map(fn (AuditEvent $event) => [$event->summary, $event->properties])->all(), JSON_UNESCAPED_UNICODE);
        foreach (['destinataria@example.test', 'Ficha de leitura', self::STUDENT_NAME, '912345678', self::AUTHOR_SCHOOL, 'Destinatária Fictícia', 'Possível', 'Reveja o conteúdo'] as $text) {
            $this->assertStringNotContainsString($text, $json);
        }

        // Nada da deteção viaja: nem a fotografia guardada nem nenhuma linha da partilha trazem um aviso.
        $stored = (string) json_encode(CrossAccountShare::query()->get()->map(fn (CrossAccountShare $row) => $row->getAttributes())->all(), JSON_UNESCAPED_UNICODE);
        foreach (['Possível', 'Reveja o conteúdo', 'pode identificar um aluno'] as $text) {
            $this->assertStringNotContainsString($text, $stored);
        }
    }

    #[Test]
    public function with_the_key_off_nothing_changes(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->accept($this->recipient, $this->recipientOrg, $share);

        config(['lapis.material_sharing_enabled' => false]);

        $this->send($this->author, $this->authorOrg, $this->instrument, 'outra@example.test')->assertNotFound();
        $this->preview($this->author, $this->authorOrg, $this->instrument)->assertNotFound();
        $this->actAs($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais')->assertNotFound();
        $this->actAs($this->recipient, $this->recipientOrg)->get("/colaboracao/materiais/{$share->ulid}")->assertNotFound();
        $this->actAs($this->recipient, $this->recipientOrg)
            ->getJson("/classes/{$this->recipientClass->ulid}/instruments/create/partilhas-externas/{$share->ulid}/notes")
            ->assertNotFound();

        $instrumentProps = $this->props($this->actAs($this->author, $this->authorOrg)->get("/instruments/{$this->instrument->ulid}"));
        $this->assertArrayNotHasKey('accountSharingSummary', $instrumentProps);
        $this->assertArrayNotHasKey('accountSharing', $instrumentProps);
        $this->assertArrayNotHasKey('sharingSummary', $instrumentProps, 'Numa conta pessoal o diálogo não aparece.');
        $this->assertArrayNotHasKey('materialSharesAwaiting', $instrumentProps);

        $createProps = $this->props($this->actAs($this->recipient, $this->recipientOrg)->get("/classes/{$this->recipientClass->ulid}/instruments/create"));
        $this->assertArrayNotHasKey('sharedInstruments', $createProps);
        $this->assertArrayNotHasKey('preselectedShare', $createProps);

        // A colaboração entre contas pessoais desligada também desliga a partilha.
        config(['lapis.material_sharing_enabled' => true, 'lapis.personal_collaboration_enabled' => false]);
        $this->actAs($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais')->assertNotFound();
    }

    #[Test]
    public function copy_to_a_class_preselects_the_share_on_the_create_page(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->accept($this->recipient, $this->recipientOrg, $share);

        $show = $this->props($this->actAs($this->recipient, $this->recipientOrg)->get("/colaboracao/materiais/{$share->ulid}"));
        $this->assertSame([['ulid' => $this->recipientClass->ulid, 'label' => '7.º B']], $show['classes']);

        $props = $this->props($this->actAs($this->recipient, $this->recipientOrg)->get("/classes/{$this->recipientClass->ulid}/instruments/create?partilha={$share->ulid}"));
        $this->assertSame($share->ulid, $props['preselectedShare']);

        // Uma ulid que não é de uma partilha da própria é ignorada.
        $props = $this->props($this->actAs($this->recipient, $this->recipientOrg)->get("/classes/{$this->recipientClass->ulid}/instruments/create?partilha=01ARZ3NDEKTSV4RRFFQ69G5FAV"));
        $this->assertArrayNotHasKey('preselectedShare', $props);

        // Tirar da lista: sai de «Partilhados comigo»; para quem enviou nada muda.
        $before = $this->props($this->actAs($this->author, $this->authorOrg)->get("/colaboracao/materiais/{$share->ulid}"))['share'];
        $this->actAs($this->recipient, $this->recipientOrg)->post("/colaboracao/materiais/{$share->ulid}/remover")->assertRedirect('/colaboracao/materiais?separador=comigo');
        $this->assertNotNull($share->refresh()->dismissed_at);
        $this->assertNull($this->sharedOnCreatePage($share));
        $this->assertSame([], $this->props($this->actAs($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais?separador=comigo'))['received']);
        $after = $this->props($this->actAs($this->author, $this->authorOrg)->get("/colaboracao/materiais/{$share->ulid}"))['share'];
        $this->assertSame($before, $after, 'Tirar da lista não muda nada do que quem enviou vê.');
    }

    // ------------------------------------------------------------------ requisitos dos textos legais

    #[Test]
    public function without_the_legal_date_in_force_the_server_refuses_to_send(): void
    {
        foreach ([null, '', '2026-13-40', 'amanhã', '2026-10-16'] as $date) {
            config(['lapis.legal.material_sharing_effective_from' => $date]);

            $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertForbidden();
            $this->preview($this->author, $this->authorOrg, $this->instrument)->assertForbidden();
            $props = $this->props($this->actAs($this->author, $this->authorOrg)->get("/instruments/{$this->instrument->ulid}"));
            $this->assertArrayNotHasKey('accountSharingSummary', $props, "Data «{$date}»: o modo não se oferece.");
        }
        $this->assertSame(0, CrossAccountShare::query()->count());

        // No próprio dia, já vale.
        config(['lapis.legal.material_sharing_effective_from' => '2026-10-15']);
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $this->assertSame(1, CrossAccountShare::query()->count());
    }

    #[Test]
    public function validity_repetition_and_purge_follow_the_personal_collaboration_limits(): void
    {
        config(['lapis.personal_collaboration.invitation_days' => 7, 'lapis.personal_collaboration.purge_after_days' => 10, 'lapis.personal_collaboration.repeat_after_days' => 3]);

        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->assertSame('2026-10-22', $share->expires_at->toDateString());

        $this->travel(8)->days();
        $this->sweep();
        $this->assertSame(CollaborationInvitationStatus::Expired, $share->refresh()->status);

        // Repetir: só 3 dias depois do fim da validade.
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')
            ->assertSessionHasErrors(['email' => 'Só pode voltar a partilhar este elemento com este endereço a partir de 25/10/2026.']);

        $this->travel(10)->days();
        $this->sweep();
        $this->assertNull(CrossAccountShare::query()->find($share->id));
    }

    #[Test]
    public function the_notice_email_carries_no_content_no_message_and_no_name(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test', 'Mensagem fictícia marcadora')->assertSessionHasNoErrors();

        $sent = null;
        Mail::assertSent(PersonalCollaborationNoticeMail::class, function (PersonalCollaborationNoticeMail $mail) use (&$sent): bool {
            $sent = $mail;

            return true;
        });
        $this->assertInstanceOf(PersonalCollaborationNoticeMail::class, $sent);

        $html = $sent->render();
        $this->assertStringContainsString('Tem um material pedagógico partilhado consigo', $html);
        $this->assertStringContainsString('/colaboracao/materiais?separador=convites', $html);
        foreach (['Ficha de leitura', 'Mensagem fictícia marcadora', 'Autora Fictícia', 'autora@example.test', self::AUTHOR_SCHOOL, 'Leitura em voz alta', self::NOTE] as $text) {
            $this->assertStringNotContainsString($text, $html);
        }
        $this->assertSame('Tem um material partilhado consigo no Lapispro', $sent->build()->subject);
    }

    #[Test]
    public function the_recipient_reports_abuse_with_only_the_reference_of_the_share(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test', 'Mensagem fictícia marcadora')->assertSessionHasNoErrors();
        $share = $this->lastShare();

        $this->actAs($this->recipient, $this->recipientOrg)->post("/colaboracao/materiais/{$share->ulid}/denunciar", ['note' => ''])->assertRedirect();

        $support = SupportRequest::query()->withoutGlobalScopes()->sole();
        $this->assertSame('material-partilha:'.$share->ulid, $support->technical_reference);
        $json = (string) json_encode($support->toArray(), JSON_UNESCAPED_UNICODE);
        foreach (['Ficha de leitura', 'Mensagem fictícia marcadora', self::NOTE, 'Leitura em voz alta'] as $text) {
            $this->assertStringNotContainsString($text, $json);
        }

        // Quem não a recebeu não a denuncia.
        $this->actAs($this->author, $this->authorOrg)->post("/colaboracao/materiais/{$share->ulid}/denunciar")->assertNotFound();
    }

    #[Test]
    public function the_sender_revokes_even_with_the_key_off_or_a_read_only_account(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $first = $this->lastShare();
        $this->accept($this->recipient, $this->recipientOrg, $first);
        $shared = $this->sharedOnCreatePage($first);
        $this->assertNotNull($shared);
        $this->copy($shared, [])->assertSessionHasNoErrors();

        // Chave desligada: quem já partilhou vê «Partilhados por mim» e retira; os outros não veem nada.
        config(['lapis.material_sharing_enabled' => false]);
        $props = $this->props($this->actAs($this->author, $this->authorOrg)->get('/colaboracao/materiais'));
        $this->assertTrue($props['limited']);
        $this->assertSame('por-mim', $props['tab']);
        $this->assertSame([], $props['invitations']);
        $this->assertCount(1, $props['sent']);
        $this->actAs($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais')->assertNotFound();

        $this->actAs($this->author, $this->authorOrg)->post("/colaboracao/materiais/{$first->ulid}/retirar")->assertRedirect();
        $first->refresh();
        $this->assertSame(CollaborationInvitationStatus::Revoked, $first->status);
        $this->assertNull($first->snapshot);
        $this->assertSame(1, $this->inTenant($this->recipientOrg, fn () => Instrument::query()->where('class_id', $this->recipientClass->id)->count()), 'A cópia fica.');

        // Sem nada partilhado, a página não existe com a chave desligada.
        $this->actAs($this->author, $this->authorOrg)->get('/colaboracao/materiais')->assertNotFound();

        // Conta só de consulta (assinatura suspensa): também retira.
        config(['lapis.material_sharing_enabled' => true]);
        $this->send($this->author, $this->authorOrg, $this->instrument, 'outra@example.test')->assertSessionHasNoErrors();
        $second = $this->lastShare();
        OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $this->authorOrg->id)->update(['status' => SubscriptionStatus::Suspended]);
        app(Entitlements::class)->flush();

        $this->actAs($this->author, $this->authorOrg)->post("/colaboracao/materiais/{$second->ulid}/retirar")->assertRedirect();
        $this->assertSame(CollaborationInvitationStatus::Revoked, $second->refresh()->status);

        // Ninguém mais retira, nem uma sessão de suporte.
        $this->send($this->author, $this->authorOrg, $this->instrument, 'terceira@example.test');
        $this->actAs($this->recipient, $this->recipientOrg)->post("/colaboracao/materiais/{$second->ulid}/retirar")->assertNotFound();
    }

    #[Test]
    public function closing_an_account_through_the_anonymisation_erases_the_content_of_sent_and_received_shares(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test', 'Mensagem fictícia')->assertSessionHasNoErrors();
        $sent = $this->lastShare();
        $this->accept($this->recipient, $this->recipientOrg, $sent);
        $this->assertTrue($this->props($this->actAs($this->author, $this->authorOrg)->get('/colaboracao/materiais?separador=por-mim'))['sent'][0]['can_open']);

        $removed = app(AnonymiseClosedAccount::class)->execute($this->recipient);
        $this->assertSame(1, $removed['material_shares_received']);
        // Sem conteúdo, quem enviou já não tem página para abrir (a lista não a liga).
        $this->assertFalse($this->props($this->actAs($this->author, $this->authorOrg)->get('/colaboracao/materiais?separador=por-mim'))['sent'][0]['can_open']);
        $this->actAs($this->author, $this->authorOrg)->get("/colaboracao/materiais/{$sent->ulid}")->assertNotFound();
        $sent->refresh();
        $this->assertNull($sent->snapshot);
        $this->assertNull($sent->message);
        $this->assertNull($sent->email_hash, 'O registo da partilha aceite fica anonimizado.');

        // E do lado de quem enviou.
        [$other, $otherOrg] = $this->account('Outra Autora Fictícia', 'outra-autora@example.test', 'pro', 'Escola Fictícia Três');
        $otherClass = $this->makeClass($otherOrg, '5.º A', [$other->id => 'owner']);
        $instrument = $this->inTenant($otherOrg, fn (): Instrument => app(InstrumentBuilder::class)->create($otherClass, [
            'academic_period_id' => (AcademicPeriod::query()->first() ?? AcademicPeriod::factory()->recycle($otherOrg)->for($otherClass->academicYear)->create())->id,
            'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
            'title' => 'Outro fictício', 'applied_on' => '2026-10-15', 'status' => 'prepared',
            'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 10,
        ], [['code' => 'Q1', 'label' => 'Única', 'points_possible' => 10]]));
        $this->send($other, $otherOrg, $instrument, 'alguem@example.test', 'Outra mensagem')->assertSessionHasNoErrors();
        $pending = $this->lastShare();

        $removed = app(AnonymiseClosedAccount::class)->execute($other);
        $this->assertSame(1, $removed['material_shares_sent']);
        $pending->refresh();
        $this->assertSame(CollaborationInvitationStatus::Revoked, $pending->status);
        $this->assertNull($pending->snapshot);
        $this->assertNull($pending->email);
        $this->assertNull($pending->message);
        $this->assertNull($pending->email_hash);
    }

    #[Test]
    public function the_export_leaves_the_shares_out_and_carries_the_copies(): void
    {
        Storage::fake('local');

        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->accept($this->recipient, $this->recipientOrg, $share);
        $shared = $this->sharedOnCreatePage($share);
        $this->assertNotNull($shared);
        $this->copy($shared, [])->assertSessionHasNoErrors();

        foreach ([[$this->recipientOrg, $this->recipient], [$this->authorOrg, $this->author]] as [$organization, $user]) {
            $export = $this->inTenant($organization, fn (): DataExport => app(GenerateDataExport::class)->generate($organization, $user));
            $zip = new ZipArchive;
            $this->assertTrue($zip->open(Storage::disk('local')->path($export->disk_path)) === true);
            $raw = (string) $zip->getFromName('backup-lapis.json');
            $zip->close();
            $json = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);

            $this->assertArrayNotHasKey('cross_account_shares', $json);
            $this->assertArrayNotHasKey('instrument_origins', $json);
            $this->assertStringNotContainsString($share->ulid, $raw);
            $this->assertContains('Ficha de leitura fictícia', collect($json['instruments'])->pluck('title')->all());
        }
    }

    #[Test]
    public function the_routine_keeps_the_record_of_an_accepted_share_and_purges_only_those_never_accepted(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test', 'Mensagem fictícia')->assertSessionHasNoErrors();
        $accepted = $this->lastShare();
        $this->accept($this->recipient, $this->recipientOrg, $accepted);
        app(CrossAccountShares::class)->revoke($accepted, $this->author);

        $this->send($this->author, $this->authorOrg, $this->instrument, 'nunca@example.test')->assertSessionHasNoErrors();
        $neverAccepted = $this->lastShare();
        app(CrossAccountShares::class)->revoke($neverAccepted, $this->author);
        $this->assertNull($neverAccepted->refresh()->snapshot, 'Retirar apaga o conteúdo de imediato.');

        $this->travel(60)->days();
        $this->sweep();

        $kept = CrossAccountShare::query()->find($accepted->id);
        $this->assertNotNull($kept, 'O registo de uma partilha aceite conserva-se.');
        $this->assertSame((int) $this->recipient->id, $kept->recipient_id);
        $this->assertNull($kept->snapshot);
        $this->assertNull($kept->message);
        $this->assertNull(CrossAccountShare::query()->find($neverAccepted->id));
    }

    #[Test]
    public function a_declined_share_loses_its_content_at_the_end_of_the_validity_and_is_purged_later(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test', 'Mensagem fictícia')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->actAs($this->recipient, $this->recipientOrg)->post("/colaboracao/materiais/{$share->ulid}/resposta", ['decision' => 'decline'])->assertRedirect();

        $share->refresh();
        $this->assertSame(CollaborationInvitationStatus::Declined, $share->status);
        $this->assertNull($share->recipient_id, 'Recusar não liga a conta: nunca foi aceite.');
        $this->assertNotNull($share->snapshot, 'Até ao fim da validade, para não revelar a recusa.');

        $this->travel(15)->days();
        $this->sweep();
        $share->refresh();
        $this->assertNull($share->snapshot);
        $this->assertNull($share->message);
        $this->assertNull($share->email);

        $this->travel(31)->days();
        $this->sweep();
        $this->assertNull(CrossAccountShare::query()->find($share->id));
    }

    #[Test]
    public function a_share_to_an_address_without_an_account_appears_to_whoever_creates_and_confirms_that_account_in_time(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'Nova.Conta@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        Mail::assertNothingSent();

        $this->travel(5)->days();
        $newcomer = User::factory()->unverified()->create(['email' => 'nova.conta@example.test']);
        $this->assertSame(0, app(CrossAccountShares::class)->pendingFor($newcomer)->count(), 'Sem o email confirmado, não vê.');

        $newcomer->forceFill(['email_verified_at' => now()])->save();
        $props = $this->props($this->actAs($newcomer, $newcomer->personalOrganization())->get('/colaboracao/materiais'));
        $this->assertSame([$share->ulid], array_column($props['invitations'], 'ulid'));
        $this->accept($newcomer, $newcomer->personalOrganization(), $share);

        // Depois da validade, já não.
        $this->send($this->author, $this->authorOrg, $this->instrument, 'tarde@example.test')->assertSessionHasNoErrors();
        $this->travel(15)->days();
        $late = User::factory()->create(['email' => 'tarde@example.test']);
        $this->assertSame(0, app(CrossAccountShares::class)->pendingFor($late)->count());
    }

    #[Test]
    public function the_recipient_declines_and_blocks_without_the_feature_without_a_plan_or_read_only_but_cannot_accept(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $first = $this->lastShare();
        $other = $this->inTenant($this->authorOrg, fn (): Instrument => app(InstrumentBuilder::class)->create($this->authorClass, [
            'academic_period_id' => $this->periodOf($this->authorOrg)->id,
            'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
            'title' => 'Outro elemento fictício', 'applied_on' => '2026-10-20', 'status' => 'prepared',
            'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 10,
        ], [['code' => 'Q1', 'label' => 'Única', 'points_possible' => 10]]));
        $this->send($this->author, $this->authorOrg, $other, 'destinataria@example.test')->assertSessionHasNoErrors();
        $second = $this->lastShare();

        // Chave desligada: vê a partilha à espera, não a pode aceitar, mas recusa.
        config(['lapis.material_sharing_enabled' => false]);
        $props = $this->props($this->actAs($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais'));
        $this->assertTrue($props['limited']);
        $this->assertSame('convites', $props['tab']);
        $this->assertCount(2, $props['invitations']);
        $shown = $this->props($this->actAs($this->recipient, $this->recipientOrg)->get("/colaboracao/materiais/{$first->ulid}"))['share'];
        $this->assertFalse($shown['can_accept']);
        $this->actAs($this->recipient, $this->recipientOrg)->post("/colaboracao/materiais/{$first->ulid}/resposta", ['decision' => 'accept'])->assertNotFound();
        $this->actAs($this->recipient, $this->recipientOrg)->post("/colaboracao/materiais/{$first->ulid}/resposta", ['decision' => 'decline'])->assertRedirect();
        $this->assertSame(CollaborationInvitationStatus::Declined, $first->refresh()->status);

        // Sem plano (sem subscrição) e com a chave ligada: recusa e bloqueia.
        config(['lapis.material_sharing_enabled' => true]);
        OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $this->recipientOrg->id)->delete();
        app(Entitlements::class)->flush();
        $this->actAs($this->recipient, $this->recipientOrg)->post("/colaboracao/materiais/{$second->ulid}/resposta", ['decision' => 'decline', 'block' => true])->assertRedirect();
        $this->assertSame(CollaborationInvitationStatus::Declined, $second->refresh()->status);
        $this->assertTrue(CollaborationBlock::query()->where('blocker_id', $this->recipient->id)->where('blocked_id', $this->author->id)->exists());

        // Sem partilhas a que responder, a página não existe para quem não participa.
        $this->actAs($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais')->assertNotFound();
    }

    #[Test]
    public function the_recipient_declines_in_a_read_only_account(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $this->recipientOrg->id)->update(['status' => SubscriptionStatus::Suspended]);
        app(Entitlements::class)->flush();

        $this->actAs($this->recipient, $this->recipientOrg)->post("/colaboracao/materiais/{$share->ulid}/resposta", ['decision' => 'decline', 'block' => true])->assertRedirect();
        $this->assertSame(CollaborationInvitationStatus::Declined, $share->refresh()->status);
    }

    // ------------------------------------------------------------------ correções da revisão

    #[Test]
    public function the_send_refuses_when_the_element_changed_after_the_preview(): void
    {
        $hash = $this->preview($this->author, $this->authorOrg, $this->instrument)->assertOk()->json('snapshot_hash');
        $this->assertSame(InstrumentShareSnapshot::hash($this->inTenant($this->authorOrg, fn (): array => app(InstrumentShareSnapshot::class)->take($this->instrument->fresh()))), $hash);

        $this->inTenant($this->authorOrg, fn () => $this->instrument->items()->where('code', 'Q1')->update(['label' => 'Enunciado mudado depois de ver']));

        $this->actAs($this->author, $this->authorOrg)->from("/instruments/{$this->instrument->ulid}")
            ->post("/instruments/{$this->instrument->ulid}/partilhas-externas", ['email' => 'destinataria@example.test', 'snapshot_hash' => $hash])
            ->assertSessionHasErrors(['snapshot_hash' => 'O elemento mudou desde a pré-visualização. Pré-visualize de novo.']);
        $this->assertSame(0, CrossAccountShare::query()->count());
        Mail::assertNothingSent();

        // Sem pré-visualização, também não.
        $this->actAs($this->author, $this->authorOrg)->post("/instruments/{$this->instrument->ulid}/partilhas-externas", ['email' => 'destinataria@example.test'])
            ->assertSessionHasErrors(['snapshot_hash']);
    }

    #[Test]
    public function the_preview_is_a_post_and_warns_about_the_message_too(): void
    {
        $this->actAs($this->author, $this->authorOrg)->getJson("/instruments/{$this->instrument->ulid}/partilhas-externas/pre-visualizacao")->assertStatus(405);

        $warnings = implode(' | ', $this->preview($this->author, $this->authorOrg, $this->instrument, 'Usei-a com a '.self::STUDENT_NAME.' e liguem para 912345678.')->assertOk()->json('warnings'));
        $this->assertStringContainsString('Possível referência a um aluno: o nome «'.self::STUDENT_NAME.'», na mensagem, pode identificar um aluno da sua turma.', $warnings);
        $this->assertStringContainsString('Possível contacto (e-mail, telefone ou ligação) na mensagem.', $warnings);

        // Só uma palavra do nome, escrita à maneira de quem envia: é essa que o aviso repete, não a da turma.
        $warnings = implode(' | ', $this->preview($this->author, $this->authorOrg, $this->instrument, 'Pedido da MARCADORA.')->assertOk()->json('warnings'));
        $this->assertStringContainsString('Possível referência a um aluno: a palavra «MARCADORA», na mensagem, pode identificar um aluno da sua turma.', $warnings);
        $this->assertStringNotContainsString('Aluna', $warnings);

        // Os outros avisos têm o mesmo formato, dizem onde olhar e não repetem o nome nem o termo.
        $warnings = $this->preview($this->author, $this->authorOrg, $this->instrument, 'Fala com a Ana, que tem dislexia.')->assertOk()->json('warnings');
        $this->assertContains('Possível nome de uma pessoa na mensagem.', $warnings);
        $this->assertContains('Possível referência a dados de saúde ou a outra informação sensível na mensagem.', $warnings);
        $this->assertStringNotContainsString('Ana', implode(' | ', $warnings));
        $this->assertStringNotContainsString('dislexia', implode(' | ', $warnings));
    }

    #[Test]
    public function a_short_given_name_of_a_student_shows_the_word_but_a_short_particle_does_not_warn(): void
    {
        $this->inTenant($this->authorOrg, fn () => app(StudentEnrollmentService::class)->enrollNew($this->authorClass, ['name' => 'Rui da Exemplar', 'class_number' => 2, 'enrolled_on' => '2026-09-14']));

        // «Rui» tem três letras, mas é um nome de pessoa e é o de um aluno da turma: diz a palavra.
        $warnings = $this->preview($this->author, $this->authorOrg, $this->instrument, 'Pedido do Rui.')->assertOk()->json('warnings');
        $this->assertContains('Possível referência a um aluno: a palavra «Rui», na mensagem, pode identificar um aluno da sua turma.', $warnings);
        $this->assertNotContains('Possível nome de uma pessoa na mensagem.', $warnings);

        // A partícula «da», também parte do nome, não dispara nada na mensagem.
        $warnings = implode(' | ', $this->preview($this->author, $this->authorOrg, $this->instrument, 'Leitura da tarde.')->assertOk()->json('warnings'));
        $this->assertStringNotContainsString('na mensagem', $warnings);
    }

    #[Test]
    public function the_preview_warns_about_the_class_label_and_the_school_name_in_the_text(): void
    {
        $this->inTenant($this->authorOrg, fn () => $this->instrument->items()->where('code', 'Q2')->update(['criterion_note' => 'Como combinado com a turma 7.º A da '.self::AUTHOR_SCHOOL.'.']));

        $warnings = implode(' | ', $this->preview($this->author, $this->authorOrg, $this->instrument)->assertOk()->json('warnings'));
        $this->assertStringContainsString('Possível referência à turma ou à escola de origem no critério de correção da questão Q2.', $warnings);
    }

    #[Test]
    public function a_question_with_a_domain_without_match_stays_entirely_without_domain(): void
    {
        $mixed = $this->inTenant($this->authorOrg, function (): Instrument {
            $domain = fn (string $code): int => (int) Domain::query()->where('code', $code)->value('id');

            return app(InstrumentBuilder::class)->create($this->authorClass, [
                'academic_period_id' => $this->periodOf($this->authorOrg)->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Mista fictícia', 'applied_on' => '2026-10-20', 'status' => 'prepared',
                'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 10,
            ], [['code' => 'Q1', 'label' => 'Mista', 'points_possible' => 10, 'domains' => [
                ['domain_id' => $domain('LEI'), 'allocation_percent' => 50],
                ['domain_id' => $domain('ESC'), 'allocation_percent' => 50],
            ]]]);
        });

        $this->send($this->author, $this->authorOrg, $mixed, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->accept($this->recipient, $this->recipientOrg, $share);
        $shared = $this->sharedOnCreatePage($share);
        $this->assertNotNull($shared);

        $this->assertSame([], $shared['items'][0]['domains'], 'Nunca uma distribuição parcial que não soma 100 %.');
        $this->assertSame(['Escrita'], $shared['unmatched_domains']);
    }

    #[Test]
    public function closing_the_recipients_account_leaves_the_shares_still_waiting_untouched(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test', 'Mensagem fictícia')->assertSessionHasNoErrors();
        $pending = $this->lastShare();
        $hash = $pending->email_hash;

        app(AnonymiseClosedAccount::class)->execute($this->recipient);

        $pending->refresh();
        $this->assertSame(CollaborationInvitationStatus::Pending, $pending->status);
        $this->assertNotNull($pending->snapshot);
        $this->assertSame($hash, $pending->email_hash);
        $this->assertSame('Mensagem fictícia', $pending->message);

        // Para quem enviou, continua igual; a rotina trata-a no fim da validade.
        $sent = $this->props($this->actAs($this->author, $this->authorOrg)->get('/colaboracao/materiais?separador=por-mim'))['sent'];
        $this->assertSame('À espera de resposta', $sent[0]['status_label']);
    }

    #[Test]
    public function a_share_revoked_before_acceptance_counts_for_repetition_and_the_email_notice_is_not_repeated(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $first = $this->lastShare();
        app(CrossAccountShares::class)->revoke($first, $this->author);

        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')
            ->assertSessionHasErrors(['email' => 'Só pode voltar a partilhar este elemento com este endereço a partir de 28/11/2026.']);

        // Outro elemento ao mesmo endereço, dentro do intervalo: chega à lista, mas sem novo email.
        $other = $this->inTenant($this->authorOrg, fn (): Instrument => app(InstrumentBuilder::class)->create($this->authorClass, [
            'academic_period_id' => $this->periodOf($this->authorOrg)->id,
            'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
            'title' => 'Outro elemento fictício', 'applied_on' => '2026-10-20', 'status' => 'prepared',
            'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 10,
        ], [['code' => 'Q1', 'label' => 'Única', 'points_possible' => 10]]));
        $this->send($this->author, $this->authorOrg, $other, 'destinataria@example.test')->assertSessionHasNoErrors();

        Mail::assertSent(PersonalCollaborationNoticeMail::class, 1);
        $this->assertCount(1, $this->props($this->actAs($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais'))['invitations']);
    }

    #[Test]
    public function a_share_accepted_and_then_revoked_allows_sharing_again_at_once(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $first = $this->lastShare();
        $this->accept($this->recipient, $this->recipientOrg, $first);

        // Aceite: para enviar uma versão nova, retira-se a anterior.
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasErrors(['email']);

        app(CrossAccountShares::class)->revoke($first, $this->author);
        $this->flushSession();

        // Retirada depois de aceite: não conta para a repetição, e a nova partilha segue logo.
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $this->assertSame(2, CrossAccountShare::query()->count());
        $this->assertSame(CollaborationInvitationStatus::Pending, $this->lastShare()->status);
    }

    #[Test]
    public function during_an_account_closure_the_recipient_declines_and_the_sender_revokes_but_nobody_accepts(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->send($this->author, $this->authorOrg, $this->inTenant($this->authorOrg, fn (): Instrument => app(InstrumentBuilder::class)->create($this->authorClass, [
            'academic_period_id' => $this->periodOf($this->authorOrg)->id,
            'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
            'title' => 'Segundo fictício', 'applied_on' => '2026-10-20', 'status' => 'prepared',
            'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 10,
        ], [['code' => 'Q1', 'label' => 'Única', 'points_possible' => 10]])), 'outra@example.test')->assertSessionHasNoErrors();
        $sent = $this->lastShare();

        $this->recipient->forceFill(['closure_requested_at' => now(), 'scheduled_deletion_at' => now()->addDays(30)])->save();
        $this->actAs($this->recipient, $this->recipientOrg)->post("/colaboracao/materiais/{$share->ulid}/resposta", ['decision' => 'accept'])->assertForbidden();
        $this->actAs($this->recipient, $this->recipientOrg)->post("/colaboracao/materiais/{$share->ulid}/resposta", ['decision' => 'decline', 'block' => true])->assertRedirect();
        $this->assertSame(CollaborationInvitationStatus::Declined, $share->refresh()->status);

        // Quem enviou, com a conta em encerramento, retira.
        $this->author->forceFill(['closure_requested_at' => now(), 'scheduled_deletion_at' => now()->addDays(30)])->save();
        $this->actAs($this->author, $this->authorOrg)->post("/colaboracao/materiais/{$sent->ulid}/retirar")->assertRedirect();
        $this->assertSame(CollaborationInvitationStatus::Revoked, $sent->refresh()->status);
    }

    #[Test]
    public function with_the_key_off_a_base_account_gets_404_before_the_plan_check(): void
    {
        $this->subscribeOrganizationTo($this->authorOrg, 'base');
        config(['lapis.material_sharing_enabled' => false]);

        $this->preview($this->author, $this->authorOrg, $this->instrument)->assertNotFound();
        $this->actAs($this->author, $this->authorOrg)->post("/instruments/{$this->instrument->ulid}/partilhas-externas", ['email' => 'x@example.test'])->assertNotFound();
    }

    #[Test]
    public function exhausting_the_previews_does_not_block_the_send(): void
    {
        $hash = $this->preview($this->author, $this->authorOrg, $this->instrument)->assertOk()->json('snapshot_hash');

        // O primeiro pedido já contou: mais 59 esgotam as 60 pré-visualizações por minuto.
        for ($attempt = 2; $attempt <= 60; $attempt++) {
            $this->preview($this->author, $this->authorOrg, $this->instrument)->assertOk();
        }
        $this->preview($this->author, $this->authorOrg, $this->instrument)->assertStatus(429);

        // O envio tem o seu próprio contador.
        $this->actAs($this->author, $this->authorOrg)
            ->from("/instruments/{$this->instrument->ulid}")
            ->post("/instruments/{$this->instrument->ulid}/partilhas-externas", ['email' => 'destinataria@example.test', 'message' => null, 'snapshot_hash' => $hash])
            ->assertRedirect("/instruments/{$this->instrument->ulid}")
            ->assertSessionHasNoErrors();
        $this->assertSame(1, CrossAccountShare::query()->count());
    }

    #[Test]
    public function every_material_sharing_limit_has_its_own_counter(): void
    {
        // Cada rota com o seu prefixo: falha se faltar qualquer um deles.
        foreach ([
            'instruments.account-shares.preview' => 'throttle:60,1,material-share-preview',
            'instruments.account-shares.store' => 'throttle:20,1,material-share-send',
            'material-sharing.report' => 'throttle:6,1,material-share-report',
        ] as $name => $throttle) {
            $this->assertContains($throttle, Route::getRoutes()->getByName($name)?->gatherMiddleware() ?? [], $name);
        }

        // E no comportamento: com o contador SEM prefixo do utilizador esgotado (o que as pesquisas de
        // aulas e de alunos e o suporte partilham), pré-visualizar, enviar e denunciar continuam a passar.
        $exhaust = function (User $user): void {
            for ($hit = 0; $hit < 100; $hit++) {
                RateLimiter::hit(sha1((string) $user->getAuthIdentifier()), 60);
            }
        };

        $exhaust($this->author);
        // A prova de que o contador sem prefixo está mesmo esgotado: uma rota `throttle:6,1` sem prefixo.
        $this->actAs($this->author, $this->authorOrg)->post('/support', [])->assertStatus(429);

        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')
            ->assertRedirect("/instruments/{$this->instrument->ulid}")
            ->assertSessionHasNoErrors();
        $share = $this->lastShare();

        $exhaust($this->recipient);
        $this->actAs($this->recipient, $this->recipientOrg)->post('/support', [])->assertStatus(429);
        $this->actAs($this->recipient, $this->recipientOrg)->post("/colaboracao/materiais/{$share->ulid}/denunciar", ['note' => ''])->assertRedirect();
    }

    #[Test]
    public function the_send_takes_the_account_lock_before_any_plain_read(): void
    {
        $hash = (string) $this->preview($this->author, $this->authorOrg, $this->instrument)->assertOk()->json('snapshot_hash');

        // Em REPEATABLE READ (MySQL), a primeira leitura SEM bloqueio fixa o instantâneo da transação: se
        // viesse antes do bloqueio da conta, dois envios simultâneos contariam os limites e as repetições
        // num instantâneo anterior ao outro e passariam os dois. O SQLite não o mostra; a ordem das
        // consultas sim. Dentro da transação, a primeira leitura simples tem de vir depois do
        // `for update` sobre `users`.
        $statements = [];
        DB::listen(function (QueryExecuted $query) use (&$statements): void {
            if (DB::connection($query->connectionName)->transactionLevel() > 0) {
                $statements[] = strtolower($query->sql);
            }
        });

        $this->inTenant($this->authorOrg, fn () => app(CrossAccountShares::class)->send($this->author, $this->instrument, 'destinataria@example.test', null, $hash));

        $reads = array_values(array_map(
            fn (string $sql): string => str_replace(['`', '"'], '', $sql),
            array_filter($statements, fn (string $sql): bool => str_starts_with(ltrim($sql), 'select')),
        ));
        $mysql = DB::connection()->getDriverName() === 'mysql';

        // O bloqueio da conta: a leitura da linha de quem envia pela chave (o SQLite ignora `for update`).
        $accountLock = null;
        foreach ($reads as $position => $sql) {
            if (str_starts_with($sql, 'select * from users where users.id = ?')) {
                $accountLock = $position;

                break;
            }
        }
        $this->assertNotNull($accountLock, 'O envio bloqueia a conta de quem envia.');
        if ($mysql) {
            $this->assertStringContainsString('for update', $reads[$accountLock]);
        }

        // Antes dele, só o bloqueio partilhado da organização.
        foreach (array_slice($reads, 0, $accountLock) as $sql) {
            $this->assertStringStartsWith('select * from organizations where organizations.id = ?', $sql, 'Uma leitura sem bloqueio antes do bloqueio da conta fixaria o instantâneo: '.$sql);
            if ($mysql) {
                $this->assertTrue(str_contains($sql, 'lock in share mode') || str_contains($sql, 'for share'), $sql);
            }
        }
        $this->assertSame(1, CrossAccountShare::query()->count());
    }

    #[Test]
    public function a_sender_who_no_longer_belongs_to_the_organization_cannot_send(): void
    {
        $hash = (string) $this->preview($this->author, $this->authorOrg, $this->instrument)->assertOk()->json('snapshot_hash');

        // A saída aconteceu entre a pré-visualização e o envio: nada fica à espera.
        $this->authorOrg->members()->detach($this->author->id);

        try {
            $this->inTenant($this->authorOrg, fn () => app(CrossAccountShares::class)->send($this->author, $this->instrument, 'destinataria@example.test', null, $hash));
            $this->fail('O envio devia ser recusado.');
        } catch (HttpException $refused) {
            $this->assertSame(403, $refused->getStatusCode());
        }

        $this->assertSame(0, CrossAccountShare::query()->count());
    }

    #[Test]
    public function the_report_lookup_shows_the_accounts_of_a_material_share_and_none_of_its_content(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test', 'Mensagem fictícia marcadora')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->accept($this->recipient, $this->recipientOrg, $share);

        $this->artisan('collaboration:report-lookup', ['reference' => 'material-partilha:'.strtoupper($share->ulid)])
            ->expectsOutputToContain('Autora Fictícia')
            ->expectsOutputToContain('Destinatária Fictícia')
            ->doesntExpectOutputToContain('Ficha de leitura')
            ->doesntExpectOutputToContain('Mensagem fictícia marcadora')
            ->doesntExpectOutputToContain('destinataria@example.test')
            ->assertSuccessful();
    }

    #[Test]
    public function the_materials_page_says_why_sharing_is_not_available(): void
    {
        config(['lapis.legal.material_sharing_effective_from' => null]);
        $this->assertSame('legal', $this->props($this->actAs($this->author, $this->authorOrg)->get('/colaboracao/materiais'))['initiateBlocked']);

        config(['lapis.legal.material_sharing_effective_from' => '2026-10-01']);
        $this->subscribeOrganizationTo($this->authorOrg, 'base');
        $this->assertSame('plan', $this->props($this->actAs($this->author, $this->authorOrg)->get('/colaboracao/materiais'))['initiateBlocked']);

        $this->subscribeOrganizationTo($this->authorOrg, 'pro');
        $this->assertNull($this->props($this->actAs($this->author, $this->authorOrg)->get('/colaboracao/materiais'))['initiateBlocked']);
    }

    // ------------------------------------------------------------------ parecer de usabilidade

    #[Test]
    public function the_confirmations_get_the_dates_that_retracting_and_declining_cost(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $expires = $share->expires_at->copy()->timezone('Europe/Lisbon')->toDateString();
        $repeatFrom = $share->expires_at->copy()->addDays(30)->timezone('Europe/Lisbon')->toDateString();

        // Quem enviou: até quando espera resposta e, se retirar agora, a partir de quando pode voltar a enviar.
        $row = $this->props($this->actAs($this->author, $this->authorOrg)->get('/colaboracao/materiais?separador=por-mim'))['sent'][0];
        $this->assertSame($expires, $row['waiting_until']);
        $this->assertSame($repeatFrom, $row['revoke_repeat_from']);
        $page = $this->props($this->actAs($this->author, $this->authorOrg)->get("/colaboracao/materiais/{$share->ulid}"))['share'];
        $this->assertSame($repeatFrom, $page['revoke_repeat_from']);
        $this->assertSame($expires, $page['waiting_until']);
        $this->assertNull($page['decline_repeat_from']);

        // Quem recebe: se recusar, até quando quem enviou não lhe pode voltar a enviar este elemento.
        $page = $this->props($this->actAs($this->recipient, $this->recipientOrg)->get("/colaboracao/materiais/{$share->ulid}"))['share'];
        $this->assertSame($repeatFrom, $page['decline_repeat_from']);
        $this->assertNull($page['revoke_repeat_from']);

        // Depois de aceite, retirar não custa nada na repetição: não há data.
        $this->accept($this->recipient, $this->recipientOrg, $share);
        $row = $this->props($this->actAs($this->author, $this->authorOrg)->get('/colaboracao/materiais?separador=por-mim'))['sent'][0];
        $this->assertNull($row['revoke_repeat_from']);
        $this->assertNull($row['waiting_until']);

        // E a data é a que o envio aplica de facto depois de retirar uma que esperava resposta.
        $this->send($this->author, $this->authorOrg, $this->instrument, 'outra@example.test')->assertSessionHasNoErrors();
        $second = $this->lastShare();
        $promised = $this->props($this->actAs($this->author, $this->authorOrg)->get("/colaboracao/materiais/{$second->ulid}"))['share']['revoke_repeat_from'];
        $this->actAs($this->author, $this->authorOrg)->post("/colaboracao/materiais/{$second->ulid}/retirar")->assertRedirect();
        $this->preview($this->author, $this->authorOrg, $this->instrument, null, 'outra@example.test')
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'Só pode voltar a partilhar este elemento com este endereço a partir de '.implode('/', array_reverse(explode('-', (string) $promised))).'.');
    }

    /** As mensagens visíveis dizem «e-mail», como o resto da interface. */
    #[Test]
    public function the_address_messages_say_e_mail(): void
    {
        $this->preview($this->author, $this->authorOrg, $this->instrument, null, 'sem-arroba')->assertStatus(422)
            ->assertJsonValidationErrors(['email' => 'Indique um endereço de e-mail válido.']);

        $this->actAs($this->author, $this->authorOrg)->from("/instruments/{$this->instrument->ulid}")
            ->post("/instruments/{$this->instrument->ulid}/partilhas-externas", ['email' => '', 'snapshot_hash' => str_repeat('0', 64)])
            ->assertSessionHasErrors(['email' => 'Indique o endereço de e-mail da pessoa.']);

        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $this->assertStringContainsString('com o e-mail confirmado', (string) (session('inertia.flash_data')['toast']['message'] ?? ''));
    }

    /** «Enviado…» é igual exista ou não a conta, receba ou não convites: nunca revela nada do endereço. */
    #[Test]
    public function the_sent_message_is_the_same_whatever_the_address(): void
    {
        $expected = 'Enviado. Se o endereço for de uma conta do Lapispro com o e-mail confirmado e a pessoa receber convites, vê a partilha em «Colaboração › Materiais», no separador «Convites».';
        $this->assertSame($expected, InstrumentAccountShareController::sentMessage());

        $refusing = User::factory()->create(['email' => 'nao-recebe@example.test']);
        PersonalCollaborationSetting::query()->create(['user_id' => $refusing->id, 'accepts_invitations' => false]);

        foreach (['destinataria@example.test', 'sem-conta@example.test', 'nao-recebe@example.test'] as $email) {
            $this->flushSession();
            $this->send($this->author, $this->authorOrg, $this->instrument, $email)->assertSessionHasNoErrors();
            $this->assertSame($expected, session('inertia.flash_data')['toast']['message'] ?? null, $email);
        }
    }

    #[Test]
    public function the_preview_already_says_what_the_send_would_refuse(): void
    {
        // O próprio endereço.
        $this->preview($this->author, $this->authorOrg, $this->instrument, null, 'autora@example.test')->assertStatus(422)->assertJsonValidationErrors(['email' => 'Esse é o seu próprio endereço.']);

        // Já aceite: diz como enviar uma versão nova.
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $this->accept($this->recipient, $this->recipientOrg, $this->lastShare());
        $this->preview($this->author, $this->authorOrg, $this->instrument, null, 'destinataria@example.test')
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'Já partilhou este elemento com este endereço e a pessoa aceitou. Para enviar uma versão nova, retire primeiro a anterior em «Partilhados por mim»: deixa de estar na lista da outra pessoa, e as cópias que fez continuam a ser dela.');

        // O limite diário.
        config(['lapis.material_sharing.per_day' => 1]);
        $this->preview($this->author, $this->authorOrg, $this->instrument, null, 'nova@example.test')
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'Atingiu o limite de 1 partilhas por dia. Tem de esperar até amanhã para partilhar de novo.');

        // Um endereço sem nada contra: a pré-visualização sai, e nada se criou.
        config(['lapis.material_sharing.per_day' => 30]);
        $this->preview($this->author, $this->authorOrg, $this->instrument, null, 'nova@example.test')->assertOk()->assertJsonStructure(['content', 'warnings', 'snapshot_hash']);
        $this->assertSame(1, CrossAccountShare::query()->count());
    }

    #[Test]
    public function the_materials_page_opens_where_there_is_something_and_hides_the_sent_tab_from_who_cannot_send(): void
    {
        // Sem nada: «Partilhados comigo».
        $this->assertSame('comigo', $this->props($this->actAs($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais'))['tab']);

        // Só partilhas enviadas: abre em «Partilhados por mim».
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $this->assertSame('por-mim', $this->props($this->actAs($this->author, $this->authorOrg)->get('/colaboracao/materiais'))['tab']);

        // Um convite à espera: abre em «Convites»; depois de aceite, em «Partilhados comigo».
        $this->assertSame('convites', $this->props($this->actAs($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais'))['tab']);
        $this->accept($this->recipient, $this->recipientOrg, $share);
        $this->assertSame('comigo', $this->props($this->actAs($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais'))['tab']);

        // Base sem nada enviado: sem «Partilhados por mim», nem pedido diretamente.
        $this->subscribeOrganizationTo($this->recipientOrg, 'base');
        $props = $this->props($this->actAs($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais?separador=por-mim'));
        $this->assertFalse($props['sentTab']);
        $this->assertSame('comigo', $props['tab']);

        // Quem pode partilhar vê sempre o separador.
        $this->assertTrue($this->props($this->actAs($this->author, $this->authorOrg)->get('/colaboracao/materiais'))['sentTab']);

        // Antes da data legal (não é o plano), o separador fica: é lá que a página diz porquê.
        $this->subscribeOrganizationTo($this->recipientOrg, 'pro');
        config(['lapis.legal.material_sharing_effective_from' => null]);
        $props = $this->props($this->actAs($this->recipient, $this->recipientOrg)->get('/colaboracao/materiais?separador=por-mim'));
        $this->assertSame('legal', $props['initiateBlocked']);
        $this->assertTrue($props['sentTab']);
        $this->assertSame('por-mim', $props['tab']);
    }

    #[Test]
    public function declining_and_blocking_says_where_the_block_is_undone(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();

        $this->actAs($this->recipient, $this->recipientOrg)->post("/colaboracao/materiais/{$share->ulid}/resposta", ['decision' => 'decline', 'block' => true])->assertRedirect();
        $this->assertStringContainsString('Colaboração › Colegas › Pessoas bloqueadas', (string) (session('inertia.flash_data')['toast']['message'] ?? ''));
    }

    #[Test]
    public function the_promised_date_is_true_from_midnight_in_lisbon(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();
        $promised = (string) $this->props($this->actAs($this->author, $this->authorOrg)->get("/colaboracao/materiais/{$share->ulid}"))['share']['revoke_repeat_from'];
        $this->actAs($this->author, $this->authorOrg)->post("/colaboracao/materiais/{$share->ulid}/retirar")->assertRedirect();

        // Na véspera, às 23:59 de Lisboa: ainda não.
        $this->travelTo(Carbon::parse($promised.' 00:00:00', 'Europe/Lisbon')->subMinute());
        $this->preview($this->author, $this->authorOrg, $this->instrument, null, 'destinataria@example.test')->assertStatus(422);

        // No próprio dia, às 00:00: já pode, na pré-visualização e no envio.
        $this->travelTo(Carbon::parse($promised.' 00:00:00', 'Europe/Lisbon'));
        $this->preview($this->author, $this->authorOrg, $this->instrument, null, 'destinataria@example.test')->assertOk();
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
    }

    #[Test]
    public function the_student_warning_fires_on_pasted_text_with_decomposed_accents_or_a_soft_hyphen(): void
    {
        // «Fictícia» com o acento decomposto (NFD, como vem do macOS ou de um PDF) e «Marcadora» com
        // um hífen suave no meio: os dois disparam o aviso, como o texto composto.
        // E um nome colado a outra palavra por um espaço de largura zero (U+200B) também.
        foreach (["Pedido da Ficti\u{0301}cia.", "Pedido da Mar\u{00AD}cadora.", 'Pedido da Fictícia.', "Pedido da Ana\u{200B}Marcadora."] as $message) {
            $warnings = implode(' | ', $this->preview($this->author, $this->authorOrg, $this->instrument, $message)->assertOk()->json('warnings'));
            $this->assertMatchesRegularExpression('/Possível referência a um aluno: a palavra «[^»]+», na mensagem, pode identificar um aluno da sua turma\./u', $warnings, json_encode($message, JSON_UNESCAPED_UNICODE) ?: '');
        }

        // Uma frase sem nomes não avisa.
        $warnings = implode(' | ', $this->preview($this->author, $this->authorOrg, $this->instrument, 'Responde com clareza.')->assertOk()->json('warnings'));
        $this->assertStringNotContainsString('», na mensagem, pode identificar um aluno', $warnings);
    }

    #[Test]
    public function the_element_dialog_revokes_under_the_instrument_with_the_same_rules(): void
    {
        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $share = $this->lastShare();

        // Ninguém mais: nem quem recebeu, nem por outro elemento.
        $this->actAs($this->recipient, $this->recipientOrg)->post("/instruments/{$this->instrument->ulid}/partilhas-externas/{$share->ulid}/retirar")->assertNotFound();
        $other = $this->inTenant($this->authorOrg, fn (): Instrument => app(InstrumentBuilder::class)->create($this->authorClass, [
            'academic_period_id' => $this->periodOf($this->authorOrg)->id,
            'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
            'title' => 'Outro fictício', 'applied_on' => '2026-10-20', 'status' => 'prepared',
            'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 10,
        ], [['code' => 'Q1', 'label' => 'Única', 'points_possible' => 10]]));
        $this->actAs($this->author, $this->authorOrg)->post("/instruments/{$other->ulid}/partilhas-externas/{$share->ulid}/retirar")->assertNotFound();
        $this->assertSame(CollaborationInvitationStatus::Pending, $share->refresh()->status);

        // Quem enviou, também com a chave desligada: retirada e sem conteúdo, como pela rota de Materiais.
        config(['lapis.material_sharing_enabled' => false]);
        $this->actAs($this->author, $this->authorOrg)
            ->from("/instruments/{$this->instrument->ulid}")
            ->post("/instruments/{$this->instrument->ulid}/partilhas-externas/{$share->ulid}/retirar")
            ->assertRedirect("/instruments/{$this->instrument->ulid}");
        $share->refresh();
        $this->assertSame(CollaborationInvitationStatus::Revoked, $share->status);
        $this->assertNull($share->snapshot);
        $this->assertNull($share->email);
    }

    #[Test]
    public function the_element_dialog_revokes_without_depending_on_the_plan_or_the_account_state(): void
    {
        $url = fn (CrossAccountShare $share): string => "/instruments/{$this->instrument->ulid}/partilhas-externas/{$share->ulid}/retirar";
        $back = "/instruments/{$this->instrument->ulid}";

        $this->send($this->author, $this->authorOrg, $this->instrument, 'destinataria@example.test')->assertSessionHasNoErrors();
        $first = $this->lastShare();
        $this->send($this->author, $this->authorOrg, $this->instrument, 'outra@example.test')->assertSessionHasNoErrors();
        $second = $this->lastShare();
        $this->send($this->author, $this->authorOrg, $this->instrument, 'terceira@example.test')->assertSessionHasNoErrors();
        $third = $this->lastShare();

        // Subscrição suspensa (só de consulta): retira, como pela rota de Materiais.
        OrganizationSubscription::withoutGlobalScope('organization')->where('organization_id', $this->authorOrg->id)->update(['status' => SubscriptionStatus::Suspended]);
        app(Entitlements::class)->flush();
        $this->actAs($this->author, $this->authorOrg)->from($back)->post($url($first))->assertRedirect($back);
        $this->assertSame(CollaborationInvitationStatus::Revoked, $first->refresh()->status);
        $this->assertNull($first->snapshot);

        // Com a conta em encerramento: também retira.
        $this->author->forceFill(['closure_requested_at' => now(), 'scheduled_deletion_at' => now()->addDays(30)])->save();
        $this->actAs($this->author, $this->authorOrg)->from($back)->post($url($second))->assertRedirect($back);
        $this->assertSame(CollaborationInvitationStatus::Revoked, $second->refresh()->status);

        // Numa sessão de suporte, não (403), e a partilha fica.
        $this->actAs($this->author, $this->authorOrg)->withSession(['impersonator_id' => 999])->post($url($third))->assertForbidden();
        $this->assertSame(CollaborationInvitationStatus::Pending, $third->refresh()->status);
    }
}
