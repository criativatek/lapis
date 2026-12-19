<?php

namespace Tests\Feature\Dashboard;

use App\Models\CollaborationRequest;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\Dashboard\DashboardComposer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsCollaborationRequestFixtures;
use Tests\TestCase;

/**
 * «Atenção pedagógica» (E20): só três linhas, só contagens e ligações, só com o acompanhamento ou a
 * colaboração, e nunca a repetir a fila «Por fazer». SÓ DADOS FICTÍCIOS. O relógio fixa-se ANTES de criar
 * dados; quando um teste precisa de um prazo ultrapassado, avança o relógio DEPOIS.
 */
class PedagogicalAttentionTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsCollaborationRequestFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $specialist;

    private User $support;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Diretora de Turma Fictícia');
        $this->specialist = $this->plainUser('Professora de Educação Especial Fictícia');
        $this->support = $this->plainUser('Profissional de Apoio Fictício');

        $this->school = $this->institution($this->head, [$this->teacher, $this->specialist, $this->support]);
        $this->class = $this->makeClass($this->school, '8.º B', [$this->teacher->id => 'owner']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluna Fictícia Atenção', number: 7);
    }

    /** @return array<string, mixed> */
    private function compose(User $viewer): array
    {
        return $this->inTenant($this->school, fn (): array => app(DashboardComposer::class)->compose($viewer));
    }

    /** @return array<string, int> chave => contagem */
    private function counts(User $viewer): array
    {
        $attention = $this->compose($viewer)['attention'] ?? null;
        $this->assertNotNull($attention);

        return array_column($attention['items'], 'count', 'key');
    }

    private function toSpecialist(array $overrides = []): CollaborationRequest
    {
        return $this->sendRequest($this->teacher, $this->school, $this->student, $this->requestPayload($this->class, $overrides + ['recipient_id' => $this->specialist->id]));
    }

    #[Test]
    public function awaiting_requests_and_commitments_are_counted_by_status_and_never_say_what_the_request_is_about(): void
    {
        $soon = $this->toSpecialist(['due_on' => '2026-10-20']);
        $far = $this->toSpecialist(['due_on' => '2026-11-30']);
        $this->toSpecialist(['due_on' => '2026-10-16']);
        $this->act($this->specialist, $this->school, $soon, 'accept')->assertRedirect();
        $this->act($this->specialist, $this->school, $far, 'accept')->assertRedirect();

        $attention = $this->compose($this->specialist)['attention'];

        // Um por assumir; só um compromisso com o prazo a chegar (o outro é distante).
        $this->assertSame(['requests_awaiting' => 1, 'commitments' => 1], array_column($attention['items'], 'count', 'key'));

        foreach ($attention['items'] as $item) {
            $this->assertSame(['key', 'count', 'href'], array_keys($item), 'só chave, contagem e ligação');
        }

        $this->assertSame(route('collaboration.requests.index'), $attention['items'][0]['href']);

        $json = json_encode($attention, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString('FINALIDADE', (string) $json);
        $this->assertStringNotContainsString('observation_monitoring', (string) $json);
        $this->assertStringNotContainsString('Aluna Fictícia', (string) $json);
    }

    #[Test]
    public function a_requester_with_nothing_to_answer_has_an_empty_list_and_an_overdue_request_has_its_own_line(): void
    {
        $this->toSpecialist(['due_on' => '2026-10-20']);

        $this->assertSame([], $this->compose($this->teacher)['attention']['items']);

        // O prazo passa DEPOIS de os dados existirem.
        $this->travelTo(now()->addDays(20));

        $attention = $this->compose($this->teacher)['attention'];
        $this->assertSame(['overdue_sent' => 1], array_column($attention['items'], 'count', 'key'));
        $this->assertSame(route('collaboration.requests.index', ['separador' => 'enviados']), $attention['items'][0]['href']);
    }

    #[Test]
    public function a_measure_already_in_the_queue_is_not_repeated_but_one_the_queue_does_not_hold_is_counted(): void
    {
        $measure = $this->measureFor($this->school, $this->class, $this->student, $this->teacher, ['review_on' => '2026-10-01']);

        // O titular da turma, que também acompanha o aluno: a medida já está em «Por fazer».
        $this->accompany($this->school, $this->student, $this->teacher, $this->head);
        $owner = $this->compose($this->teacher);
        $this->assertSame([$measure->ulid], array_column($owner['pending']['reviews'], 'ulid'));
        $this->assertArrayNotHasKey('measures_to_review', array_column($owner['attention']['items'], 'count', 'key'));

        // Quem acompanha o aluno sem lecionar a turma não a tem na fila: conta-a uma vez.
        $this->accompany($this->school, $this->student, $this->support, $this->head);
        $support = $this->compose($this->support);
        $this->assertSame([], $support['pending']['reviews']);
        $this->assertSame(['measures_to_review' => 1], array_column($support['attention']['items'], 'count', 'key'));
        $this->assertSame(route('accompaniment.index'), $support['attention']['items'][0]['href']);

        // Um observador da turma, que acompanha o aluno, também a vê só aqui (não escreve na turma).
        $observer = $this->plainUser('Observadora Fictícia');
        $this->school->members()->attach($observer->id, ['joined_at' => now()]);
        $this->inTenant($this->school, fn () => $this->class->teachers()->attach($observer->id, ['role' => 'observer']));
        $this->accompany($this->school, $this->student, $observer, $this->head);
        $viewed = $this->compose($observer);
        $this->assertSame([], $viewed['pending']['reviews']);
        $this->assertSame(['measures_to_review' => 1], array_column($viewed['attention']['items'], 'count', 'key'));
    }

    #[Test]
    public function an_account_with_neither_accompaniment_nor_collaboration_has_no_attention_key_at_all(): void
    {
        $user = User::factory()->create();
        $organization = $user->personalOrganization();
        $this->subscribeOrganizationTo($organization, 'base');
        $this->overrideModule($organization, 'collaboration', false);
        $this->overrideModule($organization, 'accompaniment', false);

        $dashboard = $this->inTenant($organization, fn (): array => app(DashboardComposer::class)->compose($user));

        $this->assertArrayNotHasKey('attention', $dashboard);
        $this->assertArrayNotHasKey('accompaniment', $dashboard);
    }
}
