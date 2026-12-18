<?php

namespace Tests\Feature\Collaboration;

use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestStatus;
use App\Models\DirectCollaborationRequest;
use App\Models\DirectCollaborationRequestLink;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\Intervention;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsCollaborationRequestFixtures;
use Tests\Feature\Collaboration\Concerns\BuildsPersonalCollaborationFixtures;
use Tests\TestCase;

/**
 * «PEDIR COLABORAÇÃO» A PARTIR DE UMA MEDIDA DA TURMA (0.262.0; docs/domain-model.md §10.23): pelas
 * regras de CollaborationRequestAccess, sempre sobre um aluno (E14-8), para as três modalidades de
 * destinatário, com o estado dos pedidos de quem vê — internos e diretos.
 *
 * O relógio fixa-se ANTES de criar dados. SÓ DADOS FICTÍCIOS.
 */
class MeasureCollaborationTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsCollaborationRequestFixtures;
    use BuildsPersonalCollaborationFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $member;

    private User $observer;

    private Organization $school;

    private SchoolClass $class;

    private Student $ana;

    private Student $bruno;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableCollaboration();
        $this->withoutVite();
        Mail::fake();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professora Titular Fictícia');
        $this->member = $this->plainUser('Membro Fictício');
        $this->observer = $this->plainUser('Observador Fictício');
        $this->school = $this->institution($this->head, [$this->teacher, $this->member, $this->observer]);
        [$this->class, $this->ana, $this->bruno] = $this->classOf($this->school, $this->teacher, [$this->observer->id => 'observer']);
    }

    /**
     * @param  array<int, string>  $others
     * @return array{SchoolClass, Student, Student}
     */
    private function classOf(Organization $organization, User $teacher, array $others = []): array
    {
        $class = $this->makeClass($organization, '8.º B', [$teacher->id => 'owner'] + $others);

        return [$class, $this->enrolled($organization, $class, 'Ana Fictícia', number: 1), $this->enrolled($organization, $class, 'Bruno Fictício', number: 2)];
    }

    private function group(Organization $organization, SchoolClass $class, Student $one, Student $two, User $author): Intervention
    {
        $measure = $this->measureFor($organization, $class, $one, $author, ['target_type' => InterventionTargetType::Group, 'enrollment_id' => null]);
        $this->inTenant($organization, fn () => $measure->participants()->attach($two->enrollments()->firstOrFail()->id));

        return $measure;
    }

    /**
     * @return array{students: list<array{name: string, href: string}>, requests: list<array<string, mixed>>}|null
     */
    private function entry(User $viewer, Organization $organization, SchoolClass $class, Intervention $measure): ?array
    {
        $props = AssertableInertia::fromTestResponse($this->actAs($viewer, $organization)->get("/classes/{$class->ulid}/interventions")->assertOk())->toArray()['props'];

        return $props['measureCollaboration'][$measure->ulid] ?? null;
    }

    #[Test]
    public function a_student_measure_offers_the_request_with_the_class_and_the_measure_and_shows_its_state(): void
    {
        $measure = $this->measureFor($this->school, $this->class, $this->ana, $this->teacher);

        $entry = $this->entry($this->teacher, $this->school, $this->class, $measure);
        $this->assertSame(['Ana Fictícia'], array_column($entry['students'], 'name'));
        $this->assertSame([], $entry['requests']);

        $form = AssertableInertia::fromTestResponse($this->actAs($this->teacher, $this->school)->get($entry['students'][0]['href'])->assertOk())->toArray()['props'];
        $this->assertSame('class:'.$this->class->ulid, $form['defaults']['context']);
        // Sem correspondência inventada: o tipo «Colaboração» (histórico) já não se pré-seleciona.
        $this->assertNull($form['defaults']['kind']);
        $this->assertSame($measure->ulid, $form['defaults']['intervention_ulid']);

        $request = $this->sendRequest($this->teacher, $this->school, $this->ana, $this->requestPayload($this->class, ['recipient_id' => $this->member->id, 'intervention_ulid' => $measure->ulid]));
        $this->assertSame((int) $measure->id, (int) $request->intervention_id);

        $entry = $this->entry($this->teacher, $this->school, $this->class, $measure);
        $this->assertSame([], $entry['students'], 'Com um pedido aberto, dá lugar a «Ver pedido».');
        $this->assertSame([[
            'href' => route('collaboration.requests.show', $request->ulid),
            'kind_label' => 'Observação e monitorização',
            'status_label' => CollaborationRequestStatus::Sent->label(),
            'phase' => 'request',
            'counterpart' => 'Membro Fictício',
            'student' => 'Ana Fictícia',
        ]], $entry['requests']);

        // Os pedidos são de quem os fez: nem quem recebe nem o observador os vê aqui.
        $this->assertNull($this->entry($this->observer, $this->school, $this->class, $measure));

        $this->act($this->teacher, $this->school, $request, 'withdraw')->assertRedirect();
        $this->assertCount(1, $this->entry($this->teacher, $this->school, $this->class, $measure)['students'], 'Fechado, volta a poder pedir.');
    }

    #[Test]
    public function a_group_measure_lets_one_choose_among_the_active_participants_and_a_class_measure_offers_none(): void
    {
        $group = $this->group($this->school, $this->class, $this->ana, $this->bruno, $this->teacher);
        $whole = $this->measureFor($this->school, $this->class, $this->ana, $this->teacher, ['target_type' => InterventionTargetType::SchoolClass, 'enrollment_id' => null]);
        $this->inTenant($this->school, fn () => $whole->participants()->detach());

        $this->assertSame(['Ana Fictícia', 'Bruno Fictício'], collect($this->entry($this->teacher, $this->school, $this->class, $group)['students'])->pluck('name')->sort()->values()->all());
        $this->assertNull($this->entry($this->teacher, $this->school, $this->class, $whole));
        $this->actAs($this->teacher, $this->school)
            ->post("/colaboracao/alunos/{$this->ana->ulid}/pedidos", $this->requestPayload($this->class, ['recipient_id' => $this->member->id, 'intervention_ulid' => $whole->ulid]))
            ->assertSessionHasErrors('intervention_ulid');

        // Um pedido sobre a Ana não impede outro sobre o Bruno.
        $this->sendRequest($this->teacher, $this->school, $this->ana, $this->requestPayload($this->class, ['recipient_id' => $this->member->id, 'intervention_ulid' => $group->ulid]));
        $entry = $this->entry($this->teacher, $this->school, $this->class, $group);
        $this->assertSame(['Bruno Fictício'], array_column($entry['students'], 'name'));
        $this->assertSame(['Ana Fictícia'], array_column($entry['requests'], 'student'));

        // Quem saiu da turma já não se escolhe.
        $this->inTenant($this->school, fn () => Enrollment::query()->where('student_id', $this->bruno->id)->update(['status' => EnrollmentStatus::TransferredOut->value]));
        $this->assertSame([], $this->entry($this->teacher, $this->school, $this->class, $group)['students']);
    }

    #[Test]
    public function closed_measures_archived_classes_and_plans_without_initiating_offer_nothing(): void
    {
        $closed = $this->measureFor($this->school, $this->class, $this->ana, $this->teacher, ['status' => InterventionStatus::Concluded]);
        $open = $this->measureFor($this->school, $this->class, $this->bruno, $this->teacher);
        $this->assertNull($this->entry($this->teacher, $this->school, $this->class, $closed));
        $this->assertNotNull($this->entry($this->teacher, $this->school, $this->class, $open));

        $this->overrideModule($this->school, 'collaboration_initiate', false);
        $this->assertNull($this->entry($this->teacher, $this->school, $this->class, $open));
        $this->overrideModule($this->school, 'collaboration_initiate', true);

        $this->inTenant($this->school, fn () => $this->class->update(['archived_at' => now()]));
        $this->assertNull($this->entry($this->teacher, $this->school, $this->class, $open));
    }

    #[Test]
    public function in_a_personal_account_the_measure_reaches_a_colleague_or_an_external_recipient(): void
    {
        $pro = $this->proAccount('Professora Pro Fictícia', 'pro-medida@example.test');
        $colleague = $this->baseAccount('Colega Fictícia', 'colega-medida@example.test');
        $relationship = $this->relate($pro, $colleague);
        $mine = $this->personal($pro);
        [$class, $ana, $bruno] = $this->classOf($mine, $pro);
        $group = $this->group($mine, $class, $ana, $bruno, $pro);

        $this->assertCount(2, $this->entry($pro, $mine, $class, $group)['students']);

        $payload = ['context' => 'class:'.$class->ulid, 'kind' => 'direct_intervention', 'purpose' => 'x', 'intervention_ulid' => $group->ulid];
        $this->asPersonal($pro)->post("/colaboracao/alunos/{$ana->ulid}/pedidos", $payload + ['recipient_type' => 'colleague', 'relationship' => $relationship->ulid, 'student_label' => 'A. F.'])->assertSessionHasNoErrors()->assertRedirect();
        $this->asPersonal($pro)->post("/colaboracao/alunos/{$bruno->ulid}/pedidos", $payload + ['recipient_type' => 'external', 'external_recipient' => 'Psicóloga fictícia'])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame((int) $group->id, (int) $this->inTenant($mine, fn () => DirectCollaborationRequestLink::query()->firstOrFail())->intervention_id);
        $this->assertSame((int) $group->id, (int) $this->inTenant($mine, fn () => CollaborationRequest::query()->firstOrFail())->intervention_id);

        $entry = $this->entry($pro, $mine, $class, $group);
        $this->assertSame([], $entry['students']);
        $this->assertSame([['Psicóloga fictícia', 'Bruno Fictício'], ['Colega Fictícia', 'Ana Fictícia']], array_map(fn (array $row): array => [$row['counterpart'], $row['student']], $entry['requests']));
        $this->assertArrayNotHasKey('student_id', $entry['requests'][0]);

        // Quem recebe não lê a medida nem o nome do aluno.
        $direct = DirectCollaborationRequest::query()->firstOrFail();
        $json = $this->propsJson($this->asPersonal($colleague)->get("/colaboracao/diretos/{$direct->ulid}")->assertOk());
        $this->assertStringNotContainsString('Ana Fictícia', $json);
        $this->assertStringNotContainsString($group->ulid, $json);
    }
}
