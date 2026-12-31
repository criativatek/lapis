<?php

namespace Tests\Feature\Collaboration;

use App\Actions\DataExports\DirectCollaborationBackupRows;
use App\Mail\PersonalCollaborationNoticeMail;
use App\Models\AcademicPeriod;
use App\Models\CollaborationRelationship;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestStatus;
use App\Models\DirectCollaborationRequest;
use App\Models\DirectCollaborationRequestLink;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\Intervention;
use App\Models\Organization;
use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Support\Collaboration\PersonalCollaboration;
use App\Support\Collaboration\PersonalCollaborationNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Collaboration\Concerns\BuildsPersonalCollaborationFixtures;
use Tests\TestCase;

/**
 * A COLABORAÇÃO DIRETA NOS CONTEXTOS DE ORIGEM (0.260.0; docs/colaboracao-entre-contas-pessoais.md,
 * «Integração nos contextos (0.260.0)»).
 *
 * O formulário de pedido a partir de um aluno passa a ter, numa conta pessoal Pro com a chave
 * ligada, o destinatário «Colega no Lapispro» ao lado do externo: o pedido direto compõe-se desse
 * contexto (identificação mínima proposta, finalidade, prazo, momento), a LIGAÇÃO LOCAL ao aluno, à
 * medida e ao elemento fica só na organização de quem pede, os estados aparecem nos contextos de
 * origem, o momento entra no calendário de quem assumiu e o aviso de horário é só do destinatário.
 * Com a chave desligada, tudo fica como era.
 *
 * O relógio fixa-se ANTES de criar dados (2026-10-15, quinta-feira; o momento é 2026-10-20, terça).
 * SÓ DADOS FICTÍCIOS.
 */
class DirectCollaborationContextTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsPersonalCollaborationFixtures;
    use RefreshDatabase;

    private const MOMENT = ['moment_on' => '2026-10-20', 'moment_starts_at' => '10:00', 'moment_ends_at' => '11:00'];

    private User $pro;

    private User $colleague;

    private User $base;

    private CollaborationRelationship $relationship;

    private Organization $mine;

    private SchoolClass $class;

    private Student $student;

    private Enrollment $enrollment;

    private Instrument $instrument;

    private Intervention $adaptation;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio primeiro (enableCollaboration fixa-o), e só depois os dados.
        $this->enableCollaboration();
        $this->withoutVite();
        Mail::fake();

        $this->pro = $this->proAccount('Professora Pro Fictícia', 'pro-ficticia@example.test');
        $this->colleague = $this->proAccount('Colega Pro Fictícia', 'colega-ficticia@example.test');
        $this->base = $this->baseAccount('Professora Base Fictícia', 'base-ficticia@example.test');
        $this->relationship = $this->relate($this->pro, $this->colleague);
        $this->relate($this->pro, $this->base);

        $this->mine = $this->personal($this->pro);
        $this->class = $this->makeClass($this->mine, '7.º B', [$this->pro->id => 'owner']);
        $this->student = $this->enrolled($this->mine, $this->class, 'Ana Beatriz Fictícia', number: 3);
        $this->enrollment = $this->inTenant($this->mine, fn (): Enrollment => $this->student->enrollments()->firstOrFail());
        $this->adaptation = $this->adaptationFor($this->mine, $this->class, $this->student, $this->pro);
        $this->instrument = $this->inTenant($this->mine, fn (): Instrument => Instrument::factory()->recycle($this->mine)->create([
            'class_id' => $this->class->id,
            'academic_period_id' => AcademicPeriod::factory()->recycle($this->mine)->create(['academic_year_id' => $this->class->academic_year_id])->id,
            'title' => 'TESTE-ESCRITO-FICTICIO',
            'applied_on' => '2026-10-20',
        ]));

        Mail::fake();
    }

    /**
     * @return array<string, mixed>
     */
    private function props(User $viewer, string $uri, ?Organization $organization = null): array
    {
        return AssertableInertia::fromTestResponse($this->actAs($viewer, $organization ?? $viewer->personalOrganization())->get($uri)->assertOk())->toArray()['props'];
    }

    private function formUri(string $query = ''): string
    {
        return "/colaboracao/alunos/{$this->student->ulid}/pedidos/novo?turma={$this->class->ulid}".$query;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function colleaguePayload(array $overrides = []): array
    {
        return $overrides + [
            'context' => 'class:'.$this->class->ulid,
            'kind' => 'assessment_adaptations',
            'purpose' => 'FINALIDADE-CONTEXTUAL-FICTICIA',
            'recipient_type' => 'colleague',
            'relationship' => $this->relationship->ulid,
            'student_label' => 'A. B. F. · 7.º B',
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function postRequest(array $overrides = [], ?User $requester = null): TestResponse
    {
        $requester ??= $this->pro;

        return $this->asPersonal($requester)->post("/colaboracao/alunos/{$this->student->ulid}/pedidos", $this->colleaguePayload($overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function send(array $overrides = []): DirectCollaborationRequest
    {
        $this->postRequest($overrides)->assertSessionHasNoErrors()->assertRedirect();

        return DirectCollaborationRequest::query()->where('requester_id', $this->pro->id)->latest('id')->firstOrFail();
    }

    private function lessonSlot(Organization $organization, SchoolClass $class, int $day, string $from, string $to): void
    {
        $this->inTenant($organization, fn () => RecurringLessonSlot::create([
            'class_id' => $class->id, 'day_of_week' => $day, 'starts_at' => $from, 'ends_at' => $to, 'starts_on' => '2026-09-14',
        ]));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function calendarDay(User $viewer, string $date): array
    {
        $days = $this->props($viewer, '/calendar?month='.substr($date, 0, 7))['days'];

        return collect($days)->firstWhere('date', $date)['collaborations'] ?? [];
    }

    private function links(): int
    {
        return DB::table('direct_collaboration_request_links')->count();
    }

    // ------------------------------------------------------------ o formulário

    #[Test]
    public function the_form_offers_the_colleague_and_the_external_recipient_with_a_minimal_identification_proposed(): void
    {
        $props = $this->props($this->pro, $this->formUri("&elemento={$this->instrument->ulid}"));

        $this->assertTrue($props['personal']);
        $this->assertSame(['Colega Pro Fictícia', 'Professora Base Fictícia'], array_column($props['colleague']['relationships'], 'name'));
        $this->assertSame('A. B. F. · 7.º B', $props['colleague']['student_proposal']);
        $this->assertSame('/colaboracao/colegas', parse_url($props['colleague']['colleagues_href'], PHP_URL_PATH));
        $this->assertSame(PersonalCollaboration::DATA_NOTICE, $props['colleague']['data_notice']);
        // O contexto continua pré-preenchido como sempre: o tipo, o prazo e o momento do elemento.
        $this->assertSame('assessment_adaptations', $props['defaults']['kind']);
        $this->assertSame('2026-10-20', $props['defaults']['moment_on']);
        $this->assertStringContainsString('TESTE-ESCRITO-FICTICIO', $props['defaults']['purpose']);
        // As designações das adaptações não se pré-escrevem no texto que o colega lê.
        $this->assertStringNotContainsString('art. 28.º', $props['defaults']['purpose']);
    }

    #[Test]
    public function the_colleague_option_needs_the_key_the_initiate_capability_and_a_personal_account(): void
    {
        // Base: recebe e responde, não inicia — a opção não existe.
        $baseClass = $this->makeClass($this->personal($this->base), '6.º A', [$this->base->id => 'owner']);
        $baseStudent = $this->enrolled($this->personal($this->base), $baseClass, 'Aluno Base Fictício');
        $this->assertArrayNotHasKey('colleague', $this->props($this->base, "/colaboracao/alunos/{$baseStudent->ulid}/pedidos/novo"));
        $this->asPersonal($this->base)->post("/colaboracao/alunos/{$baseStudent->ulid}/pedidos", $this->colleaguePayload(['context' => 'class:'.$baseClass->ulid]))
            ->assertSessionHasErrors('recipient_type');

        // Pro sem nenhuma relação: a opção existe, vazia, para dizer como convidar.
        $lonely = $this->proAccount('Professora Sozinha Fictícia', 'sozinha@example.test');
        $lonelyClass = $this->makeClass($this->personal($lonely), '5.º A', [$lonely->id => 'owner']);
        $lonelyStudent = $this->enrolled($this->personal($lonely), $lonelyClass, 'Aluna Sozinha Fictícia');
        $this->assertSame([], $this->props($lonely, "/colaboracao/alunos/{$lonelyStudent->ulid}/pedidos/novo")['colleague']['relationships']);

        // Numa instituição: os destinatários institucionais, como sempre.
        $head = $this->plainUser('Responsável Fictícia');
        $school = $this->institution($head, [$this->pro]);
        $schoolClass = $this->makeClass($school, '8.º A', [$this->pro->id => 'owner']);
        $schoolStudent = $this->enrolled($school, $schoolClass, 'Aluno Escola Fictício');
        $institutional = $this->props($this->pro, "/colaboracao/alunos/{$schoolStudent->ulid}/pedidos/novo", $school);
        $this->assertFalse($institutional['personal']);
        $this->assertArrayNotHasKey('colleague', $institutional);
        $this->actAs($this->pro, $school)->post("/colaboracao/alunos/{$schoolStudent->ulid}/pedidos", $this->colleaguePayload(['context' => 'class:'.$schoolClass->ulid]))
            ->assertSessionHasErrors('recipient_type');

        // Chave desligada: tudo como era.
        config(['lapis.personal_collaboration_enabled' => false]);
        Inertia::flushShared();
        $this->assertArrayNotHasKey('colleague', $this->props($this->pro, $this->formUri()));
        $this->postRequest()->assertSessionHasErrors('recipient_type');
        $this->assertSame(0, DirectCollaborationRequest::query()->count());
    }

    #[Test]
    public function the_external_recipient_keeps_working_as_a_prepared_request(): void
    {
        $this->postRequest(['recipient_type' => 'external', 'external_recipient' => 'Psicóloga fictícia', 'relationship' => null])
            ->assertSessionHasNoErrors()->assertRedirect();

        $prepared = $this->inTenant($this->mine, fn (): CollaborationRequest => CollaborationRequest::query()->latest('id')->firstOrFail());
        $this->assertSame(CollaborationRequestStatus::Prepared, $prepared->status);
        $this->assertSame(0, DirectCollaborationRequest::query()->count());
        $this->assertSame(0, $this->links());
    }

    // ------------------------------------------------------------ cada ponto de entrada

    #[Test]
    public function every_entry_point_reaches_the_form_with_its_context_and_the_colleague(): void
    {
        $this->grantAccompaniment($this->mine);
        $accompaniment = $this->accompany($this->mine, $this->student, $this->pro, $this->pro);
        $measure = $this->inTenant($this->mine, function () use ($accompaniment): Intervention {
            $intervention = new Intervention;
            $intervention->forceFill([
                'class_id' => null,
                'student_id' => $this->student->id,
                'accompaniment_id' => $accompaniment->id,
                'target_type' => 'student',
                'domain_relation' => 'none',
                'intervention_type' => 'other',
                'title' => 'MEDIDA-ANCORADA-FICTICIA',
                'description_source' => 'manual',
                'status' => 'in_progress',
                'started_on' => '2026-09-20',
                'available_for_reports' => false,
                'include_in_report' => false,
                'created_by' => $this->pro->id,
            ])->save();

            return $intervention;
        });

        $hrefs = [
            // Evolução do aluno (a ficha do aluno da turma).
            'evolução' => $this->props($this->pro, "/classes/{$this->class->ulid}/evolucao/{$this->enrollment->ulid}")['collaborationRequestHref'],
            // Aviso de adaptações do elemento de avaliação.
            'elemento' => $this->props($this->pro, route('instruments.show', $this->instrument->ulid, false))['assessmentAdaptations']['students'][0]['collaboration']['request_href'],
            // Ficha do aluno acompanhado (EE/Inclusão).
            'ficha' => "/colaboracao/alunos/{$this->student->ulid}/pedidos/novo?acompanhamento={$accompaniment->ulid}",
            // Estratégias e Medidas (a medida, no modo acompanhamento).
            'medida' => "/colaboracao/alunos/{$this->student->ulid}/pedidos/novo?medida={$measure->ulid}",
        ];

        // A área «Colaboração»: «Novo pedido» → a lista de alunos → o formulário.
        $groups = $this->props($this->pro, '/colaboracao/pedidos/novo')['groups'];
        $hrefs['colaboração'] = collect($groups)->flatMap(fn (array $group) => $group['students'])->firstWhere('ulid', $this->student->ulid)['href'];

        foreach ($hrefs as $origin => $href) {
            $props = $this->props($this->pro, (string) $href);
            $this->assertSame('Colega Pro Fictícia', $props['colleague']['relationships'][0]['name'], $origin);
            $this->assertNotSame('', $props['colleague']['student_proposal'], $origin);
        }

        $this->assertSame($measure->ulid, $this->props($this->pro, $hrefs['medida'])['defaults']['intervention_ulid']);
        $this->assertSame($this->instrument->ulid, $this->props($this->pro, (string) $hrefs['elemento'])['defaults']['instrument_ulid']);

        // Da medida, para um colega: a ligação local guarda a medida.
        $this->postRequest(['context' => 'accompaniment:'.$accompaniment->ulid, 'intervention_ulid' => $measure->ulid])->assertSessionHasNoErrors()->assertRedirect();
        $link = $this->inTenant($this->mine, fn () => DirectCollaborationRequestLink::query()->firstOrFail());
        $this->assertSame((int) $measure->id, (int) $link->intervention_id);
        $this->assertSame((int) $this->student->id, (int) $link->student_id);

        // E o estado aparece na medida e na ficha do aluno acompanhado.
        $measures = $this->props($this->pro, "/acompanhamento/alunos/{$this->student->ulid}/medidas");
        $this->assertSame('Colega Pro Fictícia', $measures['measureCollaboration'][$measure->ulid]['requests'][0]['counterpart']);
        $sheet = $this->props($this->pro, "/acompanhamento/alunos/{$this->student->ulid}");
        $this->assertSame(CollaborationRequestStatus::Sent->label(), $sheet['directCollaborationRequests'][0]['status_label']);
    }

    // ------------------------------------------------------------ enviar e a ligação local

    #[Test]
    public function sending_to_a_colleague_composes_the_direct_request_from_the_context_and_links_it_only_locally(): void
    {
        $response = $this->postRequest(self::MOMENT + ['instrument_ulid' => $this->instrument->ulid, 'due_on' => '2026-10-19']);
        $request = DirectCollaborationRequest::query()->latest('id')->firstOrFail();
        $response->assertRedirect(route('personal-collaboration.requests.show', $request->ulid));

        $this->assertSame((int) $this->colleague->id, (int) $request->recipient_id);
        $this->assertSame('A. B. F. · 7.º B', $request->student_label);
        $this->assertSame('FINALIDADE-CONTEXTUAL-FICTICIA', $request->purpose);
        $this->assertSame(['on' => '2026-10-20', 'starts_at' => '10:00', 'ends_at' => '11:00'], $request->moment());
        $this->assertSame('2026-10-19', $request->due_on?->toDateString());
        // Nenhum pedido interno: não há um circuito paralelo, nem uma cópia.
        $this->assertSame(0, $this->inTenant($this->mine, fn (): int => CollaborationRequest::query()->count()));

        // A ligação: na organização de quem pede, com o aluno e o elemento.
        $row = DB::table('direct_collaboration_request_links')->first();
        $this->assertSame((int) $this->mine->id, (int) $row->organization_id);
        $this->assertSame((int) $this->student->id, (int) $row->student_id);
        $this->assertSame((int) $this->instrument->id, (int) $row->instrument_id);
        $this->assertNull($row->intervention_id);
        // O envelope continua sem nenhuma chave para a organização.
        $this->assertFalse(Schema::hasColumn('direct_collaboration_requests', 'organization_id'));
        $this->assertFalse(Schema::hasColumn('direct_collaboration_requests', 'student_id'));

        // Quem pede lê de onde partiu; quem recebe não.
        $mine = $this->props($this->pro, "/colaboracao/diretos/{$request->ulid}")['request'];
        $this->assertSame('Ana Beatriz Fictícia', $mine['origin']['student']);
        $this->assertStringContainsString('TESTE-ESCRITO-FICTICIO', $mine['origin']['instrument']['label']);

        $theirs = $this->asPersonal($this->colleague)->get("/colaboracao/diretos/{$request->ulid}")->assertOk();
        $this->assertNull(AssertableInertia::fromTestResponse($theirs)->toArray()['props']['request']['origin']);
        $json = $this->propsJson($theirs);
        foreach (['Ana Beatriz', 'TESTE-ESCRITO-FICTICIO', $this->student->ulid, $this->instrument->ulid, $this->class->ulid] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $json, $forbidden);
        }
        $this->assertStringContainsString('A. B. F. · 7.º B', $json, 'O colega lê a identificação mínima que quem pede reviu.');

        // A terceiros, 404; quem pede, noutra organização, não lê a ligação.
        $stranger = $this->proAccount('Terceira Fictícia', 'terceira@example.test');
        $this->asPersonal($stranger)->get("/colaboracao/diretos/{$request->ulid}")->assertNotFound();
        $head = $this->plainUser('Responsável Fictícia');
        $school = $this->institution($head, [$this->pro]);
        $this->assertNull($this->props($this->pro, "/colaboracao/diretos/{$request->ulid}", $school)['request']['origin']);
        $this->assertSame(0, $this->inTenant($school, fn (): int => DirectCollaborationRequestLink::query()->count()));
    }

    #[Test]
    public function the_minimal_identification_can_be_removed_and_impossible_choices_are_refused(): void
    {
        $request = $this->send(['student_label' => null]);
        $this->assertNull($request->student_label);
        $this->assertSame(1, $this->links(), 'A ligação local existe mesmo sem identificação no envelope.');

        // Uma relação alheia, ou terminada: como inexistente.
        $other = $this->relate($this->colleague, $this->base);
        $this->postRequest(['relationship' => $other->ulid])->assertSessionHasErrors('relationship');
        $this->postRequest(['relationship' => null])->assertSessionHasErrors('relationship');

        // Momento passado, horas sem dia.
        $this->postRequest(['moment_on' => '2026-10-14'])->assertSessionHasErrors('moment_on');
        $this->postRequest(['moment_starts_at' => '10:00', 'moment_ends_at' => '11:00'])->assertSessionHasErrors('moment_on');
        // Um elemento de outra turma: como inexistente.
        $this->postRequest(['instrument_ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'])->assertSessionHasErrors('instrument_ulid');

        $this->assertSame(1, DirectCollaborationRequest::query()->count());
    }

    #[Test]
    public function the_emails_carry_no_student_data_and_no_content(): void
    {
        $request = $this->send(self::MOMENT + ['instrument_ulid' => $this->instrument->ulid, 'observations' => 'OBSERVACOES-FICTICIAS']);
        $this->gesture($this->colleague, $request, 'accept')->assertRedirect();

        Mail::assertSent(PersonalCollaborationNoticeMail::class, 2);
        Mail::assertSent(PersonalCollaborationNoticeMail::class, function (PersonalCollaborationNoticeMail $mail): bool {
            $body = $mail->render();

            foreach (['Ana', 'A. B. F.', '7.º B', 'FINALIDADE', 'OBSERVACOES', 'TESTE-ESCRITO', '20/10/2026', 'Adaptações', 'Professora Pro', 'Colega Pro'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $body, $forbidden);
            }

            return in_array($mail->notice, [PersonalCollaborationNotice::Request, PersonalCollaborationNotice::Response], true);
        });
    }

    // ------------------------------------------------------------ momento e aviso de horário

    #[Test]
    public function only_the_recipient_sees_their_own_schedule_at_the_moment(): void
    {
        $theirs = $this->personal($this->colleague);
        $theirClass = $this->makeClass($theirs, '9.º C-COLEGA', [$this->colleague->id => 'owner']);
        $this->lessonSlot($theirs, $theirClass, 2, '10:00', '10:50');
        // Quem pede também tem aula a essa hora: nunca chega à outra conta.
        $this->lessonSlot($this->mine, $this->class, 2, '10:15', '11:05');

        $request = $this->send(self::MOMENT);

        $notice = $this->props($this->colleague, "/colaboracao/diretos/{$request->ulid}")['request']['schedule_notice'];
        $this->assertTrue($notice['hours']);
        $this->assertSame([['kind' => 'lesson', 'label' => 'Aula 9.º C-COLEGA', 'starts_at' => '10:00', 'ends_at' => '10:50']], $notice['items']);

        $requesterPage = $this->asPersonal($this->pro)->get("/colaboracao/diretos/{$request->ulid}")->assertOk();
        $this->assertNull(AssertableInertia::fromTestResponse($requesterPage)->toArray()['props']['request']['schedule_notice']);
        $this->assertStringNotContainsString('9.º C-COLEGA', $this->propsJson($requesterPage));
        $this->assertSame('20/10/2026, 10:00–11:00', AssertableInertia::fromTestResponse($requesterPage)->toArray()['props']['request']['moment']['label']);

        // É um aviso, nunca uma recusa.
        $this->gesture($this->colleague, $request, 'accept')->assertSessionHasNoErrors()->assertRedirect();
    }

    #[Test]
    public function the_commitment_enters_the_calendar_of_who_took_it_on_and_leaves_when_it_closes(): void
    {
        // O calendário do colega precisa de um ano letivo na sua conta (uma turma cria-o).
        $this->makeClass($this->personal($this->colleague), '9.º C-COLEGA', [$this->colleague->id => 'owner']);
        $request = $this->send(self::MOMENT);

        $this->assertSame([], $this->calendarDay($this->colleague, '2026-10-20'), 'Por assumir, não é compromisso de ninguém.');
        $this->assertSame(['Momento de pedido'], array_column($this->calendarDay($this->pro, '2026-10-20'), 'label'));

        $this->gesture($this->colleague, $request, 'accept')->assertRedirect();

        $items = $this->calendarDay($this->colleague, '2026-10-20');
        $this->assertCount(1, $items);
        $this->assertSame('Colaboração: compromisso', $items[0]['label']);
        $this->assertSame('10:00', $items[0]['starts_at']);
        $this->assertSame("/colaboracao/diretos/{$request->ulid}", $items[0]['href']);
        $calendar = $this->propsJson($this->asPersonal($this->colleague)->get('/calendar?month=2026-10'));
        foreach (['A. B. F.', 'FINALIDADE', 'Professora Pro'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $calendar, $forbidden);
        }

        $this->gesture($this->colleague, $request, 'answer', ['note' => 'Combinado.'])->assertRedirect();
        $this->assertCount(1, $this->calendarDay($this->colleague, '2026-10-20'), 'Respondido, continua a ser um compromisso.');
        $this->gesture($this->colleague, $request, 'complete', ['completed_on' => '2026-10-15'])->assertRedirect();
        $this->assertSame([], $this->calendarDay($this->colleague, '2026-10-20'));
        $this->assertSame([], $this->calendarDay($this->pro, '2026-10-20'));
        $this->assertSame(0, DB::table('calendar_events')->count());

        // Chave desligada: nada no calendário.
        $open = $this->send(self::MOMENT);
        config(['lapis.personal_collaboration_enabled' => false]);
        $this->assertSame([], $this->calendarDay($this->pro, '2026-10-20'));
        $this->assertNotNull($open);
    }

    // ------------------------------------------------------------ estados nos contextos de origem

    #[Test]
    public function the_requester_sees_the_state_in_the_element_and_in_the_students_evolution(): void
    {
        $request = $this->send(['instrument_ulid' => $this->instrument->ulid]);

        $student = $this->props($this->pro, route('instruments.show', $this->instrument->ulid, false))['assessmentAdaptations']['students'][0];
        $this->assertNull($student['collaboration']['request_href'], 'Com um pedido aberto, «Pedir colaboração» dá lugar a «Ver pedido».');
        $this->assertSame([[
            'href' => route('personal-collaboration.requests.show', $request->ulid),
            'status_label' => CollaborationRequestStatus::Sent->label(),
            'phase' => 'request',
            'counterpart' => 'Colega Pro Fictícia',
        ]], $student['collaboration']['requests']);

        $evolution = "/classes/{$this->class->ulid}/evolucao/{$this->enrollment->ulid}";
        $this->assertSame(CollaborationRequestStatus::Sent->label(), $this->props($this->pro, $evolution)['directCollaborationRequests'][0]['status_label']);

        $this->gesture($this->colleague, $request, 'accept')->assertRedirect();
        $this->gesture($this->colleague, $request, 'answer', ['note' => 'Combinado.'])->assertRedirect();
        $this->gesture($this->colleague, $request, 'complete')->assertRedirect();

        $this->assertSame(CollaborationRequestStatus::Completed->label(), $this->props($this->pro, $evolution)['directCollaborationRequests'][0]['status_label']);
        $student = $this->props($this->pro, route('instruments.show', $this->instrument->ulid, false))['assessmentAdaptations']['students'][0];
        $this->assertSame('completed', $student['collaboration']['requests'][0]['phase']);
        $this->assertNotNull($student['collaboration']['request_href'], 'Fechado o pedido, volta a poder pedir.');

        // Chave desligada: os contextos ficam como eram.
        config(['lapis.personal_collaboration_enabled' => false]);
        $this->assertArrayNotHasKey('directCollaborationRequests', $this->props($this->pro, $evolution));
        $this->assertSame([], $this->props($this->pro, route('instruments.show', $this->instrument->ulid, false))['assessmentAdaptations']['students'][0]['collaboration']['requests']);
    }

    #[Test]
    public function a_support_session_reads_nothing_of_the_direct_requests_in_any_context(): void
    {
        $this->send(self::MOMENT + ['instrument_ulid' => $this->instrument->ulid]);

        $uris = [
            $this->formUri(),
            "/classes/{$this->class->ulid}/evolucao/{$this->enrollment->ulid}",
            route('instruments.show', $this->instrument->ulid, false),
            '/calendar?month=2026-10',
            '/colaboracao/pedidos?separador=enviados',
        ];

        foreach ($uris as $uri) {
            Inertia::flushShared();
            $this->assertStringContainsString('Colega Pro Fictícia', $this->propsJson($this->asPersonal($this->pro)->get($uri)->assertOk()).(str_starts_with($uri, '/calendar') ? 'Colega Pro Fictícia' : ''), $uri);

            // Os pedidos de colaboração são reservados em acesso técnico
            // (ReservedAreas): a lista nem abre.
            if (str_starts_with($uri, '/colaboracao/')) {
                $this->asPersonal($this->pro)->withSession(['impersonator_id' => $this->base->id])->get($uri)->assertForbidden();
                $this->flushSession();

                continue;
            }

            $response = $this->asPersonal($this->pro)->withSession(['impersonator_id' => $this->base->id])->get($uri)->assertOk();
            $json = $this->propsJson($response);
            $this->assertStringNotContainsString('Colega Pro Fictícia', $json, $uri);
            $this->assertStringNotContainsString('/colaboracao/diretos/', $json, $uri);
            $this->flushSession();
        }
    }

    // ------------------------------------------------------------ o momento depois de enviado (0.262.0)

    #[Test]
    public function the_requester_changes_and_removes_the_moment_of_an_open_direct_request(): void
    {
        $theirs = $this->personal($this->colleague);
        $theirClass = $this->makeClass($theirs, '9.º C-COLEGA', [$this->colleague->id => 'owner']);
        $this->lessonSlot($theirs, $theirClass, 4, '09:00', '09:50');

        $request = $this->send(self::MOMENT);
        $this->gesture($this->colleague, $request, 'accept')->assertRedirect();
        $uri = "/colaboracao/diretos/{$request->ulid}";

        $this->assertContains('change_moment', $this->props($this->pro, $uri)['request']['actions']);
        $this->assertNotContains('change_moment', $this->props($this->colleague, $uri)['request']['actions']);
        $this->gesture($this->colleague, $request, 'change_moment', ['moment_on' => '2026-10-23'])->assertForbidden();

        $this->gesture($this->pro, $request, 'change_moment', self::MOMENT)->assertSessionHasErrors('moment_on');
        $this->gesture($this->pro, $request, 'change_moment', ['moment_on' => '2026-10-14'])->assertSessionHasErrors('moment_on');
        $this->gesture($this->pro, $request, 'change_moment', ['moment_on' => '2026-10-22', 'moment_starts_at' => '09:30'])->assertSessionHasErrors('moment_ends_at');

        $this->gesture($this->pro, $request, 'change_moment', ['moment_on' => '2026-10-22', 'moment_starts_at' => '09:30', 'moment_ends_at' => '10:00', 'note' => 'TEXTO-IGNORADO'])
            ->assertSessionHasNoErrors()->assertRedirect();

        // O calendário e o aviso do destinatário acompanham: são derivados.
        $this->assertSame([], $this->calendarDay($this->colleague, '2026-10-20'));
        $this->assertCount(1, $this->calendarDay($this->colleague, '2026-10-22'));
        $this->assertSame(['Aula 9.º C-COLEGA'], array_column($this->props($this->colleague, $uri)['request']['schedule_notice']['items'], 'label'));

        $this->gesture($this->pro, $request, 'change_moment')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull($request->refresh()->moment());
        $this->assertSame(CollaborationRequestStatus::Accepted, $request->status, 'O estado não muda.');
        $this->assertSame([], $this->calendarDay($this->colleague, '2026-10-22'));

        $this->assertSame(
            ['Momento alterado de 20/10/2026, 10:00–11:00 para 22/10/2026, 09:30–10:00.', 'Momento retirado (era 22/10/2026, 09:30–10:00).'],
            $request->events()->where('type', 'moment_changed')->orderBy('id')->get()->pluck('note')->all(),
        );

        $this->gesture($this->pro, $request, 'withdraw')->assertRedirect();
        $this->gesture($this->pro, $request, 'change_moment', ['moment_on' => '2026-10-23'])->assertForbidden();
    }

    #[Test]
    public function the_request_to_a_colleague_without_a_student_takes_a_moment_too(): void
    {
        $this->asPersonal($this->pro)->post('/colaboracao/diretos', ['relationship' => $this->relationship->ulid, 'kind' => 'reflection_advice', 'purpose' => 'x', 'moment_starts_at' => '10:00', 'moment_ends_at' => '11:00'])
            ->assertSessionHasErrors('moment_on');

        $request = $this->directRequest($this->pro, $this->relationship, self::MOMENT);

        $this->assertSame(['on' => '2026-10-20', 'starts_at' => '10:00', 'ends_at' => '11:00'], $request->moment());
        $this->assertNull($request->student_label);
        $this->assertSame(0, $this->links(), 'Sem aluno, não há ligação local.');
    }

    // ------------------------------------------------------------ migração e exportação

    #[Test]
    public function the_migration_is_idempotent_writes_nothing_and_refuses_to_reverse_with_data(): void
    {
        $migration = require base_path('database/migrations/2027_01_30_000100_link_direct_collaboration_requests_to_contexts.php');

        $before = DB::table('direct_collaboration_requests')->count();
        $migration->up();
        $migration->down();
        $this->assertFalse(Schema::hasTable('direct_collaboration_request_links'));
        $this->assertFalse(Schema::hasColumn('direct_collaboration_requests', 'moment_on'));
        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasTable('direct_collaboration_request_links'));
        $this->assertSame($before, DB::table('direct_collaboration_requests')->count());
        $this->assertSame(0, DB::table('direct_collaboration_requests')->whereNotNull('moment_on')->count());
        $this->assertSame(0, $this->links());

        $this->send();

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    #[Test]
    public function the_moment_travels_in_the_export_and_the_local_link_does_not(): void
    {
        $this->send(self::MOMENT + ['instrument_ulid' => $this->instrument->ulid]);

        $rows = app(DirectCollaborationBackupRows::class)->for($this->pro);
        $this->assertSame('2026-10-20', $rows[0]['moment_on']);
        $this->assertSame('10:00', $rows[0]['moment_starts_at']);
        $this->assertSame('11:00', $rows[0]['moment_ends_at']);
        $json = (string) json_encode($rows);
        foreach ([$this->student->ulid, $this->instrument->ulid, 'instrument', 'intervention'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $json, $forbidden);
        }
    }
}
