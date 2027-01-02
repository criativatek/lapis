<?php

namespace Tests\Feature\Sharing;

use App\Actions\Organizations\LeaveOrganization;
use App\Actions\Organizations\RemoveOrganizationMember;
use App\Models\AcademicPeriod;
use App\Models\AuditEvent;
use App\Models\ClassSubstitution;
use App\Models\ClassSubstitutionKind;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentOrigin;
use App\Models\InstrumentStudentComment;
use App\Models\InstrumentType;
use App\Models\MaterialShare;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Assessment\InstrumentBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * «Partilhar um elemento de avaliação com um colega da escola» (MaterialShare): só a estrutura,
 * com membros nomeados da mesma organização; revogável; auditado só com ids. O colega copia a
 * estrutura pela importação de elementos que já existe. SÓ DADOS FICTÍCIOS.
 *
 * Atores numa escola: o responsável, a autora (titular da turma do elemento), uma colega, um
 * observador da turma; e alguém de outra organização.
 */
class InstrumentShareTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private const STUDENT_NAME = 'Aluna Fictícia Marcador';

    private const COMMENT = 'Comentário privado marcador';

    private const NOTE = 'Critério: introdução 2 + desenvolvimento 6';

    private User $head;

    private User $author;

    private User $colleague;

    private User $observer;

    private User $outsider;

    private Organization $school;

    private Organization $otherSchool;

    private SchoolClass $authorClass;

    private SchoolClass $colleagueClass;

    private Instrument $instrument;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictício');
        $this->author = $this->plainUser('Autora Fictícia');
        $this->colleague = $this->plainUser('Colega Fictícia');
        $this->observer = $this->plainUser('Observador Fictício');
        $this->outsider = $this->plainUser('Pessoa de Fora');
        $this->school = $this->institution($this->head, [$this->author, $this->colleague, $this->observer]);
        $this->otherSchool = $this->institution($this->plainUser('Outro Responsável'), [$this->outsider]);

        $this->authorClass = $this->makeClass($this->school, '8.º B', [$this->author->id => 'owner', $this->observer->id => 'observer']);
        $this->colleagueClass = $this->makeClass($this->school, '8.º C', [$this->colleague->id => 'owner']);
        $this->instrument = $this->instrumentWithResults($this->authorClass);
    }

    private function instrumentWithResults(SchoolClass $class): Instrument
    {
        return $this->inTenant($this->school, function () use ($class): Instrument {
            $period = $this->periodFor($class);

            $instrument = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $period->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Teste de compreensão',
                'applied_on' => '2026-10-15',
                'status' => 'prepared',
                'counts_toward_classification' => true,
                'purpose' => 'summative',
                'total_points' => 100,
            ], [
                ['code' => 'Q1', 'label' => 'Interpretação', 'points_possible' => 60, 'criterion_note' => self::NOTE],
                ['code' => 'Q2', 'label' => 'Vocabulário', 'points_possible' => 40],
            ]);

            $student = $this->enrolled($this->school, $class, self::STUDENT_NAME);
            $enrollment = Enrollment::query()->where('student_id', $student->id)->firstOrFail();
            $item = $instrument->items()->firstOrFail();
            StudentItemScore::query()->create([
                'instrument_id' => $instrument->id,
                'instrument_item_id' => $item->id,
                'enrollment_id' => $enrollment->id,
                'result_state' => 'assessed',
                'points_earned' => 47,
            ]);
            InstrumentStudentComment::query()->create([
                'instrument_id' => $instrument->id,
                'enrollment_id' => $enrollment->id,
                'body' => self::COMMENT,
            ]);

            return $instrument;
        });
    }

    private function periodFor(SchoolClass $class): AcademicPeriod
    {
        $organization = Organization::query()->findOrFail($class->organization_id);

        return $this->inTenant($organization, fn (): AcademicPeriod => AcademicPeriod::query()->where('academic_year_id', $class->academic_year_id)->first()
            ?? AcademicPeriod::factory()->recycle($organization)->for($class->academicYear)->create());
    }

    /**
     * @param  list<int>  $recipients
     * @return TestResponse<Response>
     */
    private function share(User $as, Instrument $instrument, array $recipients): TestResponse
    {
        return $this->actAs($as, $this->school)
            ->from("/instruments/{$instrument->ulid}")
            ->post("/instruments/{$instrument->ulid}/partilhas", ['recipients' => $recipients]);
    }

    /**
     * @return array<string, mixed>
     */
    private function createPageProps(User $viewer, SchoolClass $class, ?Organization $organization = null): array
    {
        return AssertableInertia::fromTestResponse(
            $this->actAs($viewer, $organization ?? $this->school)->get("/classes/{$class->ulid}/instruments/create")->assertOk(),
        )->toArray()['props'];
    }

    /**
     * @return Collection<int, MaterialShare>
     */
    private function shares(): Collection
    {
        return $this->inTenant($this->school, fn () => MaterialShare::query()->get());
    }

    // ------------------------------------------------------------------ partilhar e copiar

    #[Test]
    public function the_author_shares_and_the_colleague_copies_the_structure_without_any_student_data(): void
    {
        $this->share($this->author, $this->instrument, [$this->colleague->id])
            ->assertRedirect("/instruments/{$this->instrument->ulid}")
            ->assertSessionHasNoErrors();

        $share = $this->shares()->sole();
        $this->assertSame((int) $this->author->id, $share->shared_by);
        $this->assertSame((int) $this->colleague->id, $share->shared_with);
        $this->assertSame((int) $this->school->id, $share->organization_id);
        $this->assertNull($share->revoked_at);

        // O colega vê-o em «Partilhados comigo», só com a estrutura.
        $response = $this->actAs($this->colleague, $this->school)->get("/classes/{$this->colleagueClass->ulid}/instruments/create")->assertOk();
        $props = AssertableInertia::fromTestResponse($response)->toArray()['props'];
        $this->assertCount(1, $props['sharedInstruments'] ?? []);
        $shared = $props['sharedInstruments'][0];
        $this->assertSame($share->ulid, $shared['share_ulid']);
        $this->assertSame('Autora Fictícia', $shared['shared_by_name']);
        $this->assertSame('Teste de compreensão', $shared['title']);
        $this->assertSame(['Q1', 'Q2'], array_column($shared['items'], 'code'));
        $this->assertSame([true, false], array_column($shared['items'], 'has_criterion_note'));
        $this->assertArrayNotHasKey('class_label', $shared, 'A turma do colega não viaja.');
        $this->assertSame(
            ['ulid', 'title', 'applied_on', 'total_points', 'allow_bonus', 'items', 'share_ulid', 'shared_by_name', 'subject_label'],
            array_keys($shared),
            'Lista branca do que viaja: uma chave nova tem de ser decidida aqui.',
        );
        $this->assertSame(
            ['ulid', 'code', 'label', 'has_criterion_note', 'points_possible', 'is_bonus', 'domains'],
            array_keys($shared['items'][0]),
        );
        $page = (string) $response->getContent();
        foreach ([self::STUDENT_NAME, self::COMMENT, '8.º B', 'Critério: introdução'] as $text) {
            $this->assertStringNotContainsString($text, $page);
        }

        // As notas lêem-se pela partilha.
        $this->actAs($this->colleague, $this->school)
            ->getJson("/classes/{$this->colleagueClass->ulid}/instruments/create/shared/{$share->ulid}/notes")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(1, 'notes')
            ->assertJsonPath('notes.'.$shared['items'][0]['ulid'], self::NOTE);

        // A cópia: um elemento novo, na turma do colega, sem nenhum aluno, pontuação nem comentário.
        $period = $this->periodFor($this->colleagueClass);
        $this->actAs($this->colleague, $this->school)->post("/classes/{$this->colleagueClass->ulid}/instruments", [
            'title' => $shared['title'],
            'academic_period_id' => $period->id,
            'instrument_type_id' => $this->inTenant($this->school, fn () => InstrumentType::where('code', 'TEST')->firstOrFail()->id),
            'applied_on' => '2026-11-03',
            'submission_intent' => 'save',
            'purpose' => 'summative',
            'counts_toward_classification' => true,
            'total_points' => $shared['total_points'],
            'allow_bonus' => false,
            'shared_source' => $share->ulid,
            'items' => array_map(fn (array $item): array => [
                'code' => $item['code'],
                'label' => $item['label'],
                'points_possible' => $item['points_possible'],
                'criterion_note' => $item['ulid'] === $shared['items'][0]['ulid'] ? self::NOTE : '',
            ], $shared['items']),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $copy = $this->inTenant($this->school, fn () => Instrument::query()->where('class_id', $this->colleagueClass->id)->with('items')->sole());
        $this->assertNotSame($this->instrument->id, $copy->id);
        $this->assertSame(['Q1', 'Q2'], $copy->items->pluck('code')->all());
        $this->assertSame(self::NOTE, $copy->items->first()->criterion_note);
        $this->inTenant($this->school, function () use ($copy): void {
            $this->assertSame(0, StudentItemScore::query()->where('instrument_id', $copy->id)->count());
            $this->assertSame(0, InstrumentStudentComment::query()->where('instrument_id', $copy->id)->count());
            $this->assertSame(0, Enrollment::query()->where('class_id', $this->colleagueClass->id)->count());
            // O original continua com os seus resultados, intocado.
            $this->assertSame(1, StudentItemScore::query()->where('instrument_id', $this->instrument->id)->count());
        });

        $copied = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'material_share.copied')->sole());
        $this->assertSame($share->ulid, $copied->subject_ulid);
        $this->assertSame((int) $this->colleague->id, (int) $copied->causer_id);
        $this->assertSame($copy->id, $copied->properties['instrument_id']);
        $this->assertSame($this->instrument->id, $copied->properties['source_instrument_id']);
        $this->assertTrue($copied->properties['share_active']);
    }

    #[Test]
    public function a_shared_element_of_the_same_subject_brings_its_groups(): void
    {
        // A mesma disciplina nas duas turmas (o teste anterior fixa a outra: sem grupos).
        $this->inTenant($this->school, fn () => $this->colleagueClass->update(['subject_id' => $this->authorClass->subject_id]));

        $grouped = $this->inTenant($this->school, fn (): Instrument => app(InstrumentBuilder::class)->create($this->authorClass, [
            'academic_period_id' => $this->periodFor($this->authorClass)->id,
            'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
            'title' => 'Teste com grupos',
            'applied_on' => '2026-10-20',
            'status' => 'prepared',
            'counts_toward_classification' => true,
            'purpose' => 'summative',
            'total_points' => 100,
        ], [
            ['code' => 'Q1', 'points_possible' => 80, 'group_index' => 0],
            ['code' => 'P1', 'points_possible' => 12, 'group_index' => 1],
            ['code' => 'P2', 'points_possible' => 8, 'group_index' => 1],
        ], [['label' => 'Leitura'], ['label' => 'Escrita']]));

        $this->share($this->author, $grouped, [$this->colleague->id])->assertSessionHasNoErrors();

        $shared = collect($this->createPageProps($this->colleague, $this->colleagueClass)['sharedInstruments'] ?? [])
            ->firstWhere('title', 'Teste com grupos');

        $this->assertNotNull($shared);
        $this->assertSame([['label' => 'Leitura'], ['label' => 'Escrita']], $shared['groups']);
        $this->assertSame([0, 1, 1], array_column($shared['items'], 'group_index'));
    }

    #[Test]
    public function the_audit_carries_only_ids_and_codes(): void
    {
        $this->share($this->author, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();
        $share = $this->shares()->sole();
        $this->actAs($this->author, $this->school)->delete("/instruments/{$this->instrument->ulid}/partilhas/{$share->ulid}")->assertRedirect();

        $events = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'like', 'material_share.%')->orderBy('id')->get());
        $this->assertSame(['material_share.created', 'material_share.revoked'], $events->pluck('event')->all());
        $this->assertSame([$share->ulid, $share->ulid], $events->pluck('subject_ulid')->all());
        // A coluna JSON do MySQL reordena as chaves: o que conta é o conjunto.
        $this->assertEqualsCanonicalizing(['material_type', 'instrument_id', 'instrument_ulid', 'class_id', 'shared_with'], array_keys($events[0]->properties));
        $this->assertEqualsCanonicalizing(['material_type', 'instrument_id', 'shared_with'], array_keys($events[1]->properties));

        $json = (string) json_encode($events->map(fn (AuditEvent $event) => [$event->summary, $event->properties])->all(), JSON_UNESCAPED_UNICODE);
        foreach (['Teste de compreensão', 'Colega Fictícia', 'Autora Fictícia', self::STUDENT_NAME, '8.º B', 'Interpretação'] as $text) {
            $this->assertStringNotContainsString($text, $json);
        }
    }

    #[Test]
    public function sharing_twice_keeps_one_share_and_sharing_again_after_revoking_reactivates_it(): void
    {
        $this->share($this->author, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();
        $this->share($this->author, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->shares());

        $share = $this->shares()->sole();
        $this->actAs($this->author, $this->school)->delete("/instruments/{$this->instrument->ulid}/partilhas/{$share->ulid}")->assertRedirect();
        $this->assertNotNull($this->shares()->sole()->revoked_at);

        $this->share($this->author, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();
        $again = $this->shares()->sole();
        $this->assertSame($share->id, $again->id);
        $this->assertNull($again->revoked_at);
    }

    // ------------------------------------------------------------------ revogar

    #[Test]
    public function revoking_hides_the_element_and_its_notes_but_keeps_copies(): void
    {
        $this->share($this->author, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();
        $share = $this->shares()->sole();
        $this->assertCount(1, $this->createPageProps($this->colleague, $this->colleagueClass)['sharedInstruments'] ?? []);

        $this->actAs($this->author, $this->school)
            ->from("/instruments/{$this->instrument->ulid}")
            ->delete("/instruments/{$this->instrument->ulid}/partilhas/{$share->ulid}")
            ->assertRedirect("/instruments/{$this->instrument->ulid}");

        $this->assertSame([], $this->createPageProps($this->colleague, $this->colleagueClass)['sharedInstruments'] ?? []);
        $this->actAs($this->colleague, $this->school)
            ->getJson("/classes/{$this->colleagueClass->ulid}/instruments/create/shared/{$share->ulid}/notes")
            ->assertNotFound();
        // Retirar outra vez a mesma partilha já não encontra nada.
        $this->actAs($this->author, $this->school)
            ->delete("/instruments/{$this->instrument->ulid}/partilhas/{$share->ulid}")
            ->assertNotFound();
    }

    #[Test]
    public function a_copy_started_before_the_share_was_revoked_is_saved_and_recorded_as_such(): void
    {
        $this->share($this->author, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();
        $share = $this->shares()->sole();
        $this->inTenant($this->school, fn () => $share->forceFill(['revoked_at' => now()])->save());

        $period = $this->periodFor($this->colleagueClass);
        $this->actAs($this->colleague, $this->school)->post("/classes/{$this->colleagueClass->ulid}/instruments", [
            'title' => 'Cópia',
            'academic_period_id' => $period->id,
            'instrument_type_id' => $this->inTenant($this->school, fn () => InstrumentType::where('code', 'TEST')->firstOrFail()->id),
            'applied_on' => '2026-11-03',
            'submission_intent' => 'save',
            'purpose' => 'summative',
            'counts_toward_classification' => true,
            'total_points' => 100,
            'allow_bonus' => false,
            'shared_source' => $share->ulid,
            'items' => [['code' => 'Q1', 'points_possible' => 100]],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $copied = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'material_share.copied')->sole());
        $this->assertFalse($copied->properties['share_active']);
    }

    /**
     * O elemento e a origem da cópia gravam-se na mesma transação: se a origem falhar, não fica
     * nenhum elemento (repetir o envio não deixa um duplicado) nem o registo de que foi criado.
     */
    #[Test]
    public function when_the_copy_origin_fails_no_instrument_is_left_behind(): void
    {
        $this->share($this->author, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();
        $share = $this->shares()->sole();
        InstrumentOrigin::creating(fn (): never => throw new RuntimeException('Falha simulada da origem.'));

        $period = $this->periodFor($this->colleagueClass);
        $this->actAs($this->colleague, $this->school)->post("/classes/{$this->colleagueClass->ulid}/instruments", [
            'title' => 'Cópia sem origem',
            'academic_period_id' => $period->id,
            'instrument_type_id' => $this->inTenant($this->school, fn () => InstrumentType::where('code', 'TEST')->firstOrFail()->id),
            'applied_on' => '2026-11-03',
            'submission_intent' => 'save',
            'purpose' => 'summative',
            'counts_toward_classification' => true,
            'total_points' => 100,
            'allow_bonus' => false,
            'shared_source' => $share->ulid,
            'items' => [['code' => 'Q1', 'points_possible' => 100]],
        ])->assertServerError();

        $this->inTenant($this->school, function (): void {
            $this->assertSame(0, Instrument::query()->where('class_id', $this->colleagueClass->id)->count());
            $this->assertSame(0, InstrumentOrigin::query()->count());
            $this->assertSame(0, AuditEvent::query()->whereIn('event', ['instrument.created', 'material_share.copied'])->count());
        });
    }

    // ------------------------------------------------------------------ quem partilha e com quem

    #[Test]
    public function a_recipient_from_another_organization_is_refused(): void
    {
        $this->share($this->author, $this->instrument, [$this->outsider->id])
            ->assertSessionHasErrors('recipients');
        $this->assertCount(0, $this->shares());
    }

    #[Test]
    public function a_user_who_is_not_a_member_and_oneself_are_refused(): void
    {
        $stranger = $this->plainUser('Sem Escola');
        $this->share($this->author, $this->instrument, [$stranger->id])->assertSessionHasErrors('recipients');
        $this->share($this->author, $this->instrument, [$this->author->id])->assertSessionHasErrors('recipients');
        $this->share($this->author, $this->instrument, [$this->colleague->id, $stranger->id])->assertSessionHasErrors('recipients');
        $this->share($this->author, $this->instrument, [])->assertSessionHasErrors('recipients');
        $this->assertCount(0, $this->shares());
    }

    #[Test]
    public function someone_who_cannot_manage_the_element_does_not_share(): void
    {
        // O observador da turma lê a grelha, mas não partilha; uma colega sem a turma, também não.
        $this->share($this->observer, $this->instrument, [$this->colleague->id])->assertForbidden();
        $this->share($this->colleague, $this->instrument, [$this->head->id])->assertForbidden();
        $this->assertCount(0, $this->shares());

        // Nem retira a partilha de outra pessoa.
        $this->share($this->author, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();
        $share = $this->shares()->sole();
        $this->actAs($this->observer, $this->school)->delete("/instruments/{$this->instrument->ulid}/partilhas/{$share->ulid}")->assertForbidden();
        $this->assertNull($this->shares()->sole()->revoked_at);

        // Na página do elemento, a ação não se oferece a quem não pode.
        $props = AssertableInertia::fromTestResponse($this->actAs($this->observer, $this->school)->get("/instruments/{$this->instrument->ulid}")->assertOk())->toArray()['props'];
        $this->assertArrayNotHasKey('sharing', $props);
        $this->assertArrayNotHasKey('sharingSummary', $props);
    }

    #[Test]
    public function someone_from_another_organization_does_not_reach_the_element(): void
    {
        $this->actAs($this->outsider, $this->otherSchool)
            ->post("/instruments/{$this->instrument->ulid}/partilhas", ['recipients' => [$this->colleague->id]])
            ->assertNotFound();
        $this->assertCount(0, $this->shares());
    }

    #[Test]
    public function the_page_carries_only_the_count_and_the_dialog_reads_the_active_colleagues_and_the_shares(): void
    {
        $this->share($this->author, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();
        // Uma conta desativada, uma anonimizada e uma com encerramento pedido não se oferecem.
        $gone = [$this->plainUser('Desativada Fictícia'), $this->plainUser('Anonimizada Fictícia'), $this->plainUser('Encerramento Fictício')];
        $this->school->members()->attach(collect($gone)->mapWithKeys(fn (User $user): array => [$user->id => ['joined_at' => now()]])->all());
        $gone[0]->forceFill(['deactivated_at' => now()])->save();
        $gone[1]->forceFill(['anonymized_at' => now()])->save();
        $gone[2]->forceFill(['closure_requested_at' => now()])->save();

        $panel = $this->sharingPanel($this->author, $this->instrument);
        $this->assertSame(
            ['Colega Fictícia', 'Observador Fictício', 'Responsável Fictício'],
            array_column($panel['colleagues'], 'name'),
        );
        $this->assertSame(['Colega Fictícia'], array_column($panel['shares'], 'recipient_name'));

        $this->share($this->author, $this->instrument, [$gone[0]->id])->assertSessionHasErrors('recipients');
        $this->share($this->author, $this->instrument, [$gone[2]->id])->assertSessionHasErrors('recipients');
    }

    /**
     * A página leva só `sharingSummary` (a contagem); a lista lê-se por um pedido parcial, como o
     * diálogo faz (`only: ['sharing']`). Null quando a ação não se oferece.
     *
     * @return array{colleagues: list<array{id: int, name: string}>, shares: list<array<string, mixed>>}|null
     */
    private function sharingPanel(User $viewer, Instrument $instrument): ?array
    {
        $url = "/instruments/{$instrument->ulid}";
        $page = AssertableInertia::fromTestResponse($this->actAs($viewer, $this->school)->get($url)->assertOk())->toArray();
        $this->assertArrayNotHasKey('sharing', $page['props'], 'A lista de colegas só vem a pedido do diálogo.');

        if (! array_key_exists('sharingSummary', $page['props'])) {
            return null;
        }

        $panel = $this->actAs($viewer, $this->school)->get($url, [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) $page['version'],
            'X-Inertia-Partial-Component' => 'instruments/Grid',
            'X-Inertia-Partial-Data' => 'sharing',
        ])->assertOk()->json('props.sharing');
        $this->assertSame(count($panel['shares']), $page['props']['sharingSummary']['count'], 'A contagem é a das partilhas que valem.');

        return $panel;
    }

    // ------------------------------------------------------------------ autoridade de quem partilha

    private function teacherRole(SchoolClass $class, User $user, ?string $role): void
    {
        $this->inTenant($this->school, function () use ($class, $user, $role): void {
            $class->teachers()->detach($user);

            if ($role !== null) {
                $class->teachers()->attach($user, ['role' => $role]);
            }
        });
    }

    #[Test]
    public function a_co_teacher_shares_but_a_substitute_does_not(): void
    {
        $this->teacherRole($this->authorClass, $this->head, 'co_teacher');
        $this->share($this->head, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->shares());

        // Com uma substituição temporária em vigor, a mesma ligação deixa de poder partilhar — e
        // a partilha que fez deixa de valer.
        $this->inTenant($this->school, fn () => ClassSubstitution::query()->create([
            'class_id' => $this->authorClass->id,
            'user_id' => $this->head->id,
            'kind' => ClassSubstitutionKind::Temporary,
            'starts_on' => '2026-10-01',
            'created_by' => $this->head->id,
        ]));
        $this->share($this->head, $this->instrument, [$this->observer->id])->assertForbidden();
        $this->assertSame([], $this->createPageProps($this->colleague, $this->colleagueClass)['sharedInstruments'] ?? []);
        $this->assertNotNull($this->shares()->sole()->revoked_at, 'Passar a substituto retira a partilha de vez.');
    }

    #[Test]
    public function a_share_stops_counting_when_its_author_no_longer_teaches_the_class(): void
    {
        $this->share($this->author, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();
        $share = $this->shares()->sole();
        $this->assertCount(1, $this->createPageProps($this->colleague, $this->colleagueClass)['sharedInstruments'] ?? []);

        // A turma passa para outra pessoa; a autora fica só a observar.
        $this->teacherRole($this->authorClass, $this->author, 'observer');
        $this->teacherRole($this->authorClass, $this->head, 'owner');

        $this->assertSame([], $this->createPageProps($this->colleague, $this->colleagueClass)['sharedInstruments'] ?? []);
        $this->actAs($this->colleague, $this->school)
            ->getJson("/classes/{$this->colleagueClass->ulid}/instruments/create/shared/{$share->ulid}/notes")
            ->assertNotFound();
        $this->assertNotNull($this->shares()->sole()->revoked_at, 'Retirada no momento em que perdeu a turma, sem gesto de ninguém.');
        $event = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'material_share.revoked_on_class_change')->sole());
        $this->assertSame([$share->id], $event->properties['share_ids']);
        $this->assertSame($this->authorClass->id, $event->properties['class_id']);

        // Recuperar a turma não faz reaparecer a partilha antiga.
        $this->teacherRole($this->authorClass, $this->head, null);
        $this->teacherRole($this->authorClass, $this->author, 'owner');
        $this->assertSame([], $this->createPageProps($this->colleague, $this->colleagueClass)['sharedInstruments'] ?? []);

        // Quem tem a turma pode partilhar de novo, em seu nome.
        $this->share($this->author, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();
        $this->assertNull($this->shares()->sole()->revoked_at);
        $this->assertCount(1, $this->createPageProps($this->colleague, $this->colleagueClass)['sharedInstruments'] ?? []);
    }

    #[Test]
    public function losing_the_class_and_getting_it_back_does_not_revive_the_old_share(): void
    {
        $this->share($this->author, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();

        $this->teacherRole($this->authorClass, $this->author, null);
        $this->teacherRole($this->authorClass, $this->author, 'owner');

        $this->assertSame([], $this->createPageProps($this->colleague, $this->colleagueClass)['sharedInstruments'] ?? []);
        $this->assertNotNull($this->shares()->sole()->revoked_at);
    }

    #[Test]
    public function a_share_stops_counting_when_the_author_account_is_no_longer_active(): void
    {
        $this->share($this->author, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();

        foreach (['deactivated_at', 'anonymized_at', 'closure_requested_at'] as $column) {
            $this->author->forceFill([$column => now()])->save();
            $this->assertSame([], $this->createPageProps($this->colleague, $this->colleagueClass)['sharedInstruments'] ?? [], $column);
            $this->author->forceFill([$column => null])->save();
        }

        $this->assertCount(1, $this->createPageProps($this->colleague, $this->colleagueClass)['sharedInstruments'] ?? []);
    }

    #[Test]
    public function removing_a_member_revokes_the_shares_they_made_and_received_and_coming_back_does_not_restore_them(): void
    {
        $headClass = $this->makeClass($this->school, '8.º D', [$this->head->id => 'owner']);
        $headInstrument = $this->instrumentWithResults($headClass);
        $this->share($this->author, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();
        $this->share($this->head, $headInstrument, [$this->author->id])->assertSessionHasNoErrors();
        $this->assertCount(2, $this->shares()->whereNull('revoked_at'));

        app(RemoveOrganizationMember::class)->remove($this->school, $this->head, $this->author);

        $this->assertCount(0, $this->shares()->whereNull('revoked_at'));
        $event = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'material_share.revoked_on_departure')->sole());
        $this->assertSame((int) $this->author->id, $event->properties['member_id']);

        // Readmitida e de novo titular da turma: as partilhas antigas continuam retiradas.
        $this->school->members()->attach($this->author->id, ['joined_at' => now()]);
        $this->teacherRole($this->authorClass, $this->author, 'owner');
        $this->assertSame([], $this->createPageProps($this->colleague, $this->colleagueClass)['sharedInstruments'] ?? []);
        $this->assertCount(0, $this->shares()->whereNull('revoked_at'));
    }

    #[Test]
    public function leaving_the_school_revokes_the_shares_received(): void
    {
        $this->share($this->author, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();

        app(LeaveOrganization::class)->leave($this->school, $this->colleague);

        $this->assertNotNull($this->shares()->sole()->revoked_at);
    }

    #[Test]
    public function in_a_personal_account_the_action_does_not_exist(): void
    {
        $teacher = User::factory()->create(['name' => 'Professora Sozinha']);
        $personal = $teacher->personalOrganization();
        $class = $this->makeClass($personal, '7.º A', [$teacher->id => 'owner']);
        $instrument = $this->inTenant($personal, function () use ($class): Instrument {
            $period = $this->periodFor($class);

            return app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $period->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Ficha pessoal',
                'applied_on' => '2026-10-15',
                'status' => 'prepared',
                'counts_toward_classification' => true,
                'purpose' => 'summative',
                'total_points' => 100,
            ], [['code' => 'Q1', 'points_possible' => 100]]);
        });

        $props = AssertableInertia::fromTestResponse($this->actAs($teacher, $personal)->get("/instruments/{$instrument->ulid}")->assertOk())->toArray()['props'];
        $this->assertArrayNotHasKey('sharing', $props);
        $this->assertArrayNotHasKey('sharingSummary', $props);
        $this->actAs($teacher, $personal)
            ->post("/instruments/{$instrument->ulid}/partilhas", ['recipients' => [$this->colleague->id]])
            ->assertNotFound();
        $this->assertSame([], $this->createPageProps($teacher, $class, $personal)['sharedInstruments'] ?? []);
    }

    #[Test]
    public function a_school_without_other_members_does_not_offer_the_action(): void
    {
        $lonely = $this->plainUser('Única Docente');
        $school = $this->institution($lonely);
        $class = $this->makeClass($school, '9.º A', [$lonely->id => 'owner']);
        $instrument = $this->inTenant($school, function () use ($class): Instrument {
            $period = $this->periodFor($class);

            return app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $period->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Ficha',
                'applied_on' => '2026-10-15',
                'status' => 'prepared',
                'counts_toward_classification' => true,
                'purpose' => 'summative',
                'total_points' => 100,
            ], [['code' => 'Q1', 'points_possible' => 100]]);
        });

        $props = AssertableInertia::fromTestResponse($this->actAs($lonely, $school)->get("/instruments/{$instrument->ulid}")->assertOk())->toArray()['props'];
        $this->assertArrayNotHasKey('sharing', $props);
        $this->assertArrayNotHasKey('sharingSummary', $props);
    }

    #[Test]
    public function an_archived_class_still_shares_its_structure(): void
    {
        $this->inTenant($this->school, fn () => $this->authorClass->forceFill(['archived_at' => now()])->save());

        $this->share($this->author, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->shares());
    }

    // ------------------------------------------------------------------ sessão de suporte

    #[Test]
    public function a_support_session_neither_shares_nor_copies(): void
    {
        // A partilha existe antes da sessão de suporte (a sessão de teste guarda o impersonator_id).
        $this->share($this->author, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();
        $share = $this->shares()->sole();

        $this->actAs($this->author, $this->school)->withSession(['impersonator_id' => 999])
            ->post("/instruments/{$this->instrument->ulid}/partilhas", ['recipients' => [$this->head->id]])
            ->assertForbidden();
        $this->assertCount(1, $this->shares());

        $this->actAs($this->author, $this->school)->withSession(['impersonator_id' => 999])
            ->delete("/instruments/{$this->instrument->ulid}/partilhas/{$share->ulid}")
            ->assertForbidden();
        $this->assertNull($this->shares()->sole()->revoked_at);

        $page = AssertableInertia::fromTestResponse(
            $this->actAs($this->colleague, $this->school)->withSession(['impersonator_id' => 999])->get("/classes/{$this->colleagueClass->ulid}/instruments/create")->assertOk(),
        )->toArray()['props'];
        $this->assertArrayNotHasKey('sharedInstruments', $page);

        $this->actAs($this->colleague, $this->school)->withSession(['impersonator_id' => 999])
            ->getJson("/classes/{$this->colleagueClass->ulid}/instruments/create/shared/{$share->ulid}/notes")
            ->assertForbidden();

        $period = $this->periodFor($this->colleagueClass);
        $this->actAs($this->colleague, $this->school)->withSession(['impersonator_id' => 999])
            ->post("/classes/{$this->colleagueClass->ulid}/instruments", [
                'title' => 'Cópia em suporte',
                'academic_period_id' => $period->id,
                'instrument_type_id' => $this->inTenant($this->school, fn () => InstrumentType::where('code', 'TEST')->firstOrFail()->id),
                'applied_on' => '2026-11-03',
                'submission_intent' => 'save',
                'purpose' => 'summative',
                'counts_toward_classification' => true,
                'total_points' => 100,
                'allow_bonus' => false,
                'shared_source' => $share->ulid,
                'items' => [['code' => 'Q1', 'points_possible' => 100]],
            ])->assertForbidden();
        $this->assertSame(0, $this->inTenant($this->school, fn () => Instrument::query()->where('class_id', $this->colleagueClass->id)->count()));

        $props = AssertableInertia::fromTestResponse(
            $this->actAs($this->author, $this->school)->withSession(['impersonator_id' => 999])->get("/instruments/{$this->instrument->ulid}")->assertOk(),
        )->toArray()['props'];
        $this->assertArrayNotHasKey('sharing', $props);
        $this->assertArrayNotHasKey('sharingSummary', $props);
    }

    // ------------------------------------------------------------------ isolamento

    #[Test]
    public function the_lists_are_isolated_between_organizations_and_people(): void
    {
        $this->share($this->author, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();
        $share = $this->shares()->sole();

        // Outra organização: a partilha não existe lá (âmbito), nem a leitura das notas.
        $outsiderClass = $this->makeClass($this->otherSchool, '8.º Z', [$this->outsider->id => 'owner']);
        $this->assertSame([], $this->createPageProps($this->outsider, $outsiderClass, $this->otherSchool)['sharedInstruments'] ?? []);
        $this->actAs($this->outsider, $this->otherSchool)
            ->getJson("/classes/{$outsiderClass->ulid}/instruments/create/shared/{$share->ulid}/notes")
            ->assertNotFound();
        $this->assertSame(0, $this->inTenant($this->otherSchool, fn () => MaterialShare::query()->count()));

        // Na mesma escola, quem não a recebeu não a vê nem lê as notas.
        $headClass = $this->makeClass($this->school, '8.º D', [$this->head->id => 'owner']);
        $this->assertSame([], $this->createPageProps($this->head, $headClass)['sharedInstruments'] ?? []);
        $this->actAs($this->head, $this->school)
            ->getJson("/classes/{$headClass->ulid}/instruments/create/shared/{$share->ulid}/notes")
            ->assertNotFound();

        // E a partilha não abre o original ao colega.
        $this->actAs($this->colleague, $this->school)->get("/instruments/{$this->instrument->ulid}")->assertForbidden();
    }

    #[Test]
    public function a_shared_element_that_was_deleted_disappears_from_the_list(): void
    {
        $this->share($this->author, $this->instrument, [$this->colleague->id])->assertSessionHasNoErrors();
        $this->inTenant($this->school, fn () => $this->instrument->delete());

        $this->assertSame([], $this->createPageProps($this->colleague, $this->colleagueClass)['sharedInstruments'] ?? []);
    }
}
