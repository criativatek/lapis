<?php

namespace Tests\Feature\Learnings;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\AuditEvent;
use App\Models\LibraryEntryAlias;
use App\Models\Organization;
use App\Models\ReportLibraryEntry;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A BIBLIOTECA PESSOAL DE APRENDIZAGENS: só com a flag ligada; criar, alterar (a revisão sobe), arquivar e
 * reativar; só o dono vê e altera; o isolamento entre pessoas e organizações; nada se junta pelo nome;
 * nenhum nome de aluno; os leitores antigos da biblioteca não as veem; nada se escreve numa sessão de
 * suporte. SÓ DADOS FICTÍCIOS.
 */
class LearningLibraryTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $owner;

    private User $colleague;

    private Organization $school;

    protected function setUp(): void
    {
        parent::setUp();

        config(['lapis.learnings.enabled' => true]);

        $head = $this->plainUser('Responsável Fictícia');
        $this->owner = $this->plainUser('Dona das Aprendizagens');
        $this->colleague = $this->plainUser('Colega Fictícia');
        $this->school = $this->institution($head, [$this->owner, $this->colleague]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function create(User $user, string $label, array $extra = [], ?Organization $organization = null): ReportLibraryEntry
    {
        $organization ??= $this->school;

        $this->actAs($user, $organization)
            ->post('/aprendizagens', array_merge(['kind' => 'learning_content', 'label' => $label], $extra))
            ->assertSessionHasNoErrors();

        return $this->inTenant($organization, fn () => ReportLibraryEntry::query()->where('user_id', $user->id)->where('label', $label)->latest('id')->firstOrFail());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function picker(User $user, string $query = ''): array
    {
        return $this->actAs($user, $this->school)
            ->getJson('/aprendizagens/seletor'.($query === '' ? '' : '?q='.urlencode($query)))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->json('learnings');
    }

    #[Test]
    public function with_the_flag_off_every_route_answers_404(): void
    {
        $entry = $this->create($this->owner, 'Frações equivalentes');
        config(['lapis.learnings.enabled' => false]);

        $this->actAs($this->owner, $this->school)->get('/aprendizagens')->assertNotFound();
        $this->actAs($this->owner, $this->school)->getJson('/aprendizagens/seletor')->assertNotFound();
        $this->actAs($this->owner, $this->school)->post('/aprendizagens', ['kind' => 'learning_content', 'label' => 'Outra'])->assertNotFound();
        $this->actAs($this->owner, $this->school)->put("/aprendizagens/{$entry->ulid}", ['kind' => 'learning_content', 'label' => 'Mudada'])->assertNotFound();
        $this->actAs($this->owner, $this->school)->post("/aprendizagens/{$entry->ulid}/arquivar")->assertNotFound();

        $this->assertSame('Frações equivalentes', $entry->fresh()?->label);
    }

    #[Test]
    public function the_owner_creates_a_learning_with_subject_grade_body_and_other_names(): void
    {
        $class = $this->makeClass($this->school, '7.º A', [$this->owner->id => 'owner']);
        $subject = $this->inTenant($this->school, fn () => Subject::query()->findOrFail($class->subject_id));

        $entry = $this->create($this->owner, 'Números racionais', [
            'kind' => 'learning_essential', 'subject' => $subject->ulid, 'grade_level' => '7',
            'body' => "Reconhece números racionais\nem diferentes representações.", 'aliases' => ['frações', 'Frações', 'fracoes', '  decimais '],
        ]);

        $this->assertSame('learning_essential', $entry->kind);
        $this->assertSame($subject->id, $entry->subject_id);
        $this->assertSame('7', $entry->grade_level);
        $this->assertNull($entry->descriptor_key);
        $this->assertNull($entry->curriculum_source_id);
        $this->assertNull($entry->official_reference);
        $this->assertSame(1, $entry->revision);
        $this->assertEqualsCanonicalizing(['frações', 'decimais'], $this->inTenant($this->school, fn () => LibraryEntryAlias::query()->where('entry_id', $entry->id)->pluck('text')->all()));
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'learning.created')->count());

        // A pesquisa encontra-a pelas outras designações.
        $this->assertSame(['Números racionais'], array_column($this->picker($this->owner, 'fraç'), 'label'));

        $this->actAs($this->owner, $this->school)->get('/aprendizagens')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('learnings/Index')
            ->where('learnings.0.label', 'Números racionais')
            ->where('learnings.0.links_count', 0)
            ->where('subjects.0.ulid', $subject->ulid));
    }

    #[Test]
    public function a_colleague_never_sees_nor_changes_someone_elses_learning(): void
    {
        $entry = $this->create($this->owner, 'Texto argumentativo');

        $this->assertSame([], $this->picker($this->colleague));
        $this->actAs($this->colleague, $this->school)->get('/aprendizagens')->assertInertia(fn (AssertableInertia $page) => $page->where('learnings', []));
        $this->actAs($this->colleague, $this->school)->put("/aprendizagens/{$entry->ulid}", ['kind' => 'learning_content', 'label' => 'Intruso'])->assertNotFound();
        $this->actAs($this->colleague, $this->school)->post("/aprendizagens/{$entry->ulid}/arquivar")->assertNotFound();

        $this->assertSame('Texto argumentativo', $entry->fresh()?->label);
        $this->assertNull($entry->fresh()?->archived_at);
    }

    #[Test]
    public function another_organizations_learning_and_subject_are_out_of_reach(): void
    {
        [$stranger, $strangerOrganization] = $this->personalAccount('Outra Professora');
        $foreign = $this->create($stranger, 'Da outra escola', organization: $strangerOrganization);
        $foreignClass = $this->makeClass($strangerOrganization, '9.º Z', [$stranger->id => 'owner']);
        $foreignSubject = $this->inTenant($strangerOrganization, fn () => Subject::query()->findOrFail($foreignClass->subject_id));

        $this->assertSame([], $this->picker($this->owner));
        $this->actAs($this->owner, $this->school)->put("/aprendizagens/{$foreign->ulid}", ['kind' => 'learning_content', 'label' => 'Intruso'])->assertNotFound();
        $this->actAs($this->owner, $this->school)
            ->post('/aprendizagens', ['kind' => 'learning_content', 'label' => 'Com disciplina alheia', 'subject' => $foreignSubject->ulid])
            ->assertSessionHasErrors('subject');

        $this->assertSame('Da outra escola', $foreign->fresh()?->label);
    }

    #[Test]
    public function only_the_exact_same_learning_is_refused_and_nothing_is_joined_by_name(): void
    {
        $classA = $this->makeClass($this->school, '7.º A', [$this->owner->id => 'owner']);
        $classB = $this->makeClass($this->school, '8.º B', [$this->owner->id => 'owner']);
        [$subjectA, $subjectB] = $this->inTenant($this->school, fn () => [Subject::query()->findOrFail($classA->subject_id), Subject::query()->findOrFail($classB->subject_id)]);

        $this->create($this->owner, 'Proporcionalidade', ['subject' => $subjectA->ulid, 'grade_level' => '7']);

        $this->actAs($this->owner, $this->school)
            ->post('/aprendizagens', ['kind' => 'learning_content', 'label' => ' proporcionalidade ', 'subject' => $subjectA->ulid, 'grade_level' => '7'])
            ->assertSessionHasErrors(['label' => 'Esta aprendizagem já está na biblioteca, com a mesma disciplina e o mesmo ano.']);

        // A mesma designação noutra disciplina, noutro ano ou noutro tipo é outra aprendizagem.
        $this->create($this->owner, 'Proporcionalidade', ['subject' => $subjectB->ulid, 'grade_level' => '7']);
        $this->create($this->owner, 'Proporcionalidade', ['subject' => $subjectA->ulid, 'grade_level' => '8']);
        $this->create($this->owner, 'Proporcionalidade', ['kind' => 'learning_competence', 'subject' => $subjectA->ulid, 'grade_level' => '7']);

        $this->assertSame(4, $this->inTenant($this->school, fn () => ReportLibraryEntry::query()->where('user_id', $this->owner->id)->where('label', 'Proporcionalidade')->count()));
        // Os outros professores podem ter a sua, com a mesma designação.
        $this->create($this->colleague, 'Proporcionalidade', ['subject' => $subjectA->ulid, 'grade_level' => '7']);
    }

    #[Test]
    public function changing_what_a_learning_says_raises_its_revision_and_archiving_does_not(): void
    {
        $entry = $this->create($this->owner, 'Inferências');

        $this->actAs($this->owner, $this->school)->put("/aprendizagens/{$entry->ulid}", ['kind' => 'learning_content', 'label' => 'Inferências', 'grade_level' => '9'])->assertSessionHasNoErrors();
        $this->assertSame(1, $entry->fresh()?->revision, 'Mudar só o ano não muda o que a aprendizagem diz.');

        $this->actAs($this->owner, $this->school)->put("/aprendizagens/{$entry->ulid}", ['kind' => 'learning_content', 'label' => 'Inferências no texto'])->assertSessionHasNoErrors();
        $this->assertSame(2, $entry->fresh()?->revision);

        $this->actAs($this->owner, $this->school)->post("/aprendizagens/{$entry->ulid}/arquivar")->assertSessionHasNoErrors();
        $this->assertNotNull($entry->fresh()?->archived_at);
        $this->assertSame(2, $entry->fresh()?->revision);
        $this->assertSame([], $this->picker($this->owner), 'Arquivada, sai do seletor.');

        $this->actAs($this->owner, $this->school)->post("/aprendizagens/{$entry->ulid}/reativar")->assertSessionHasNoErrors();
        $this->assertNull($entry->fresh()?->archived_at);
        $this->assertCount(1, $this->picker($this->owner));
    }

    #[Test]
    public function a_learning_with_a_students_name_is_refused(): void
    {
        $class = $this->makeClass($this->school, '9.º C', [$this->owner->id => 'owner']);
        $this->enrolled($this->school, $class, 'Rui Tavares');

        $this->actAs($this->owner, $this->school)
            ->post('/aprendizagens', ['kind' => 'learning_content', 'label' => 'Ajuda o Tavares nos passos'])
            ->assertSessionHasErrors('label');
        $this->actAs($this->owner, $this->school)
            ->post('/aprendizagens', ['kind' => 'learning_content', 'label' => 'Resolução de problemas', 'aliases' => ['Problemas do Tavares']])
            ->assertSessionHasErrors('aliases.0');

        $this->assertSame(0, $this->inTenant($this->school, fn () => ReportLibraryEntry::query()->where('user_id', $this->owner->id)->count()));
    }

    #[Test]
    public function the_picker_answers_in_json_and_creation_from_the_grid_answers_201(): void
    {
        $response = $this->actAs($this->owner, $this->school)
            ->postJson('/aprendizagens', ['kind' => 'learning_competence', 'label' => 'Trabalho colaborativo'])
            ->assertCreated();

        $this->assertSame('Trabalho colaborativo', $response->json('learning.label'));
        $this->assertTrue($response->json('learning.mine'));
        $this->assertSame(['Trabalho colaborativo'], array_column($this->picker($this->owner), 'label'));
    }

    #[Test]
    public function no_write_during_a_support_session(): void
    {
        $entry = $this->create($this->owner, 'Leitura em voz alta');
        $support = ['organization_id' => $this->school->id, 'impersonator_id' => $this->colleague->id];

        $this->actingAs($this->owner)->withSession($support)->post('/aprendizagens', ['kind' => 'learning_content', 'label' => 'Na sessão'])->assertForbidden();
        $this->actingAs($this->owner)->withSession($support)->put("/aprendizagens/{$entry->ulid}", ['kind' => 'learning_content', 'label' => 'Na sessão'])->assertForbidden();
        $this->actingAs($this->owner)->withSession($support)->post("/aprendizagens/{$entry->ulid}/arquivar")->assertForbidden();

        $this->assertSame('Leitura em voz alta', $entry->fresh()?->label);
    }

    #[Test]
    public function the_old_readers_of_the_library_never_see_learnings(): void
    {
        $this->create($this->owner, 'Só uma aprendizagem');

        $this->actAs($this->owner, $this->school)->getJson('/descritores/seletor')->assertOk()->assertJsonPath('descriptors', []);
        $this->actAs($this->owner, $this->school)->get('/descritores')->assertInertia(fn (AssertableInertia $page) => $page->where('descriptors', []));
    }

    #[Test]
    public function closing_a_personal_account_removes_its_learnings(): void
    {
        [$teacher, $personal] = $this->personalAccount('Professora Que Sai');
        $entry = $this->create($teacher, 'Vai com a conta', ['aliases' => ['outra']], $personal);

        $teacher->forceFill(['closure_requested_at' => now()->subYear()])->save();
        $removed = app(AnonymiseClosedAccount::class)->execute($teacher);

        $this->assertSame(1, $removed['learnings']);

        $this->assertNull(ReportLibraryEntry::query()->withoutGlobalScopes()->find($entry->id));
        $this->assertSame(0, LibraryEntryAlias::query()->withoutGlobalScopes()->where('entry_id', $entry->id)->count());
    }
}
