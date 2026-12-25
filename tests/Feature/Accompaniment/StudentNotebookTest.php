<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentNotebookContext;
use App\Models\StudentNotebookEntry;
use App\Models\StudentNotebookScope;
use App\Models\Subject;
use App\Models\User;
use App\Services\Accompaniment\StudentNotebookReader;
use App\Support\Accompaniment\StudentReadingTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A CADERNETA PEDAGÓGICA DO ALUNO (docs/domain-model.md §10.22): anotações rápidas ancoradas no
 * aluno, com autor, data, contexto e âmbito de partilha.
 *
 * Escreve quem trabalha hoje com o aluno; cada registo lê-o o autor e, pelo âmbito, quem tem
 * HOJE a relação certa com o aluno. Ninguém muda o registo de outra pessoa; quem deixou de
 * trabalhar com o aluno vê só os seus e só os restringe ou elimina. O texto guarda-se cifrado e
 * não vai para a auditoria.
 *
 * O relógio fixa-se ANTES dos dados (quinta-feira, 2026-10-15). Só dados fictícios.
 */
class StudentNotebookTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $colleague;

    private User $observer;

    private User $professional;

    private User $otherTeacher;

    private Organization $school;

    private SchoolClass $class;

    private SchoolClass $otherSubject;

    private Student $student;

    private Accompaniment $accompaniment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professora Titular Fictícia');
        $this->colleague = $this->plainUser('Professor de Ciências Fictício');
        $this->observer = $this->plainUser('Observadora Fictícia');
        $this->professional = $this->plainUser('Docente de Educação Especial Fictícia');
        $this->otherTeacher = $this->plainUser('Professora de Outra Turma Fictícia');

        $this->school = $this->institution($this->head, [$this->teacher, $this->colleague, $this->observer, $this->professional, $this->otherTeacher]);
        $this->class = $this->makeClass($this->school, '7.º A', [
            $this->teacher->id => 'owner',
            $this->observer->id => 'observer',
        ]);
        $this->inTenant($this->school, fn () => Subject::query()->whereKey($this->class->subject_id)->update(['name' => 'Português']));
        $this->otherSubject = $this->makeClass($this->school, '7.º A CN', [$this->colleague->id => 'owner']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluno Fictício Caderneta', number: 4);
        $this->inTenant($this->school, fn () => Enrollment::factory()->recycle($this->school)->create([
            'class_id' => $this->otherSubject->id, 'student_id' => $this->student->id, 'status' => 'active', 'class_number' => 4,
        ]));
        $another = $this->makeClass($this->school, '8.º B', [$this->otherTeacher->id => 'owner']);
        $this->enrolled($this->school, $another, 'Outra Aluna Fictícia', number: 1);
        $this->accompaniment = $this->accompany($this->school, $this->student, $this->professional, $this->head);
    }

    // ------------------------------------------------------------------ helpers

    private function url(string $suffix = ''): string
    {
        return "/acompanhamento/alunos/{$this->student->ulid}/caderneta{$suffix}";
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function write(User $actor, array $data = []): TestResponse
    {
        return $this->actAs($actor, $this->school)->from($this->url())->post($this->url(), $data + [
            'kind' => 'achievement',
            'body' => 'Leu o texto em voz alta sem ajuda.',
            'occurred_on' => '2026-10-15',
            'context' => 'general',
            'scope' => 'private',
        ]);
    }

    private function entry(string $body): StudentNotebookEntry
    {
        return $this->inTenant($this->school, fn () => StudentNotebookEntry::withTrashed()->get()->firstOrFail(fn (StudentNotebookEntry $entry): bool => $entry->body === $body));
    }

    /** @return array<string, mixed> */
    private function props(TestResponse $response): array
    {
        return AssertableInertia::fromTestResponse($response->assertOk())->toArray()['props'];
    }

    /** @return list<string> */
    private function readBodies(User $viewer): array
    {
        $props = $this->props($this->actAs($viewer, $this->school)->get($this->url()));

        return array_values(array_map(fn (array $entry): string => $entry['body'], $props['entries']['data']));
    }

    /**
     * Um registo de cada âmbito, de quem acompanha e da professora titular.
     */
    private function plantScopes(): void
    {
        $this->write($this->teacher, ['body' => 'PRIVADO-DA-TITULAR', 'scope' => 'private'])->assertSessionHasNoErrors();
        $this->write($this->teacher, ['body' => 'EQUIPA-DA-TITULAR', 'scope' => 'accompaniment'])->assertSessionHasNoErrors();
        $this->write($this->teacher, ['body' => 'PROFESSORES-DA-TITULAR', 'scope' => 'student_teachers', 'context' => "class:{$this->class->ulid}"])->assertSessionHasNoErrors();
        $this->write($this->professional, ['body' => 'PRIVADO-DA-EE', 'scope' => 'private'])->assertSessionHasNoErrors();
        $this->write($this->professional, ['body' => 'EQUIPA-DA-EE', 'scope' => 'accompaniment', 'context' => "accompaniment:{$this->accompaniment->ulid}", 'kind' => 'useful_strategy'])->assertSessionHasNoErrors();
    }

    // ------------------------------------------------------------- reading table

    #[Test]
    public function the_reading_table_declares_who_reads_each_scope(): void
    {
        $this->assertTrue(StudentReadingTable::accompanyingMayRead(StudentReadingTable::STUDENT_NOTEBOOK_OWN));
        $this->assertTrue(StudentReadingTable::classTeacherMayRead(StudentReadingTable::STUDENT_NOTEBOOK_OWN));
        $this->assertTrue(StudentReadingTable::accompanyingMayRead(StudentReadingTable::STUDENT_NOTEBOOK_ACCOMPANIMENT));
        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::STUDENT_NOTEBOOK_ACCOMPANIMENT));
        $this->assertTrue(StudentReadingTable::accompanyingMayRead(StudentReadingTable::STUDENT_NOTEBOOK_STUDENT_TEACHERS));
        $this->assertTrue(StudentReadingTable::classTeacherMayRead(StudentReadingTable::STUDENT_NOTEBOOK_STUDENT_TEACHERS));
        $this->assertFalse(StudentReadingTable::accompanyingMayRead(StudentReadingTable::STUDENT_NOTEBOOK_PRIVATE_OF_OTHERS));
        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::STUDENT_NOTEBOOK_PRIVATE_OF_OTHERS));
    }

    // ----------------------------------------------------------- write and read

    #[Test]
    public function each_scope_is_read_by_the_current_relation_it_names(): void
    {
        $this->plantScopes();

        // A titular (não acompanha): os seus três; os da docente de EE são privados ou da equipa.
        $this->assertEqualsCanonicalizing(['PRIVADO-DA-TITULAR', 'EQUIPA-DA-TITULAR', 'PROFESSORES-DA-TITULAR'], $this->readBodies($this->teacher));
        // Quem acompanha: os seus, os da equipa e os dos professores.
        $this->assertEqualsCanonicalizing(['PRIVADO-DA-EE', 'EQUIPA-DA-EE', 'EQUIPA-DA-TITULAR', 'PROFESSORES-DA-TITULAR'], $this->readBodies($this->professional));
        // Outro professor do aluno (outra disciplina): só os partilhados com os professores.
        $this->assertSame(['PROFESSORES-DA-TITULAR'], $this->readBodies($this->colleague));
    }

    #[Test]
    public function each_entry_shows_author_date_context_and_scope_newest_first(): void
    {
        $this->write($this->professional, ['body' => 'MAIS-ANTIGO', 'occurred_on' => '2026-10-01', 'scope' => 'student_teachers', 'context' => "accompaniment:{$this->accompaniment->ulid}"]);
        $this->write($this->teacher, ['body' => 'MAIS-RECENTE', 'occurred_on' => '2026-10-14', 'scope' => 'student_teachers', 'context' => "class:{$this->class->ulid}", 'kind' => 'difficulty']);

        $rows = $this->props($this->actAs($this->colleague, $this->school)->get($this->url()))['entries']['data'];

        $this->assertSame(['MAIS-RECENTE', 'MAIS-ANTIGO'], array_column($rows, 'body'));
        $this->assertSame('Dificuldade', $rows[0]['kind_label']);
        $this->assertSame('2026-10-14', $rows[0]['occurred_on']);
        $this->assertSame('Professora Titular Fictícia', $rows[0]['author']);
        $this->assertSame('7.º A · Português', $rows[0]['context_label']);
        $this->assertSame('Professores do aluno', $rows[0]['scope_label']);
        $this->assertSame('Acompanhamento · Apoio direto', $rows[1]['context_label']);
        // Ninguém muda o registo de outra pessoa: nem um botão, nem o contexto escolhido.
        $this->assertFalse($rows[0]['can_edit']);
        $this->assertFalse($rows[0]['can_delete']);
        $this->assertArrayNotHasKey('context_token', $rows[0]);
    }

    #[Test]
    public function a_teacher_who_stops_teaching_the_student_stops_reading_what_was_shared_and_keeps_their_own(): void
    {
        $this->plantScopes();
        $this->write($this->colleague, ['body' => 'DO-COLEGA', 'scope' => 'student_teachers', 'context' => "class:{$this->otherSubject->ulid}"]);
        $this->assertContains('PROFESSORES-DA-TITULAR', $this->readBodies($this->colleague));

        $this->inTenant($this->school, fn () => Enrollment::query()->where('class_id', $this->otherSubject->id)->update(['status' => 'left']));

        $this->assertSame(['DO-COLEGA'], $this->readBodies($this->colleague));
        // Sem relação hoje: não escreve um registo novo (404).
        $this->write($this->colleague, ['body' => 'NOVO'])->assertNotFound();
    }

    #[Test]
    public function an_ended_accompanier_reads_only_their_own_and_may_only_narrow_or_delete(): void
    {
        $this->plantScopes();
        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->accompaniment->ulid}/terminar")->assertRedirect();

        $props = $this->props($this->actAs($this->professional, $this->school)->get($this->url()));
        $this->assertEqualsCanonicalizing(['PRIVADO-DA-EE', 'EQUIPA-DA-EE'], array_column($props['entries']['data'], 'body'));
        $this->assertFalse($props['can']['write']);
        $this->assertSame([], $props['form']['contexts']);

        $entry = $this->entry('EQUIPA-DA-EE');
        $base = [
            'kind' => 'useful_strategy', 'body' => 'EQUIPA-DA-EE', 'occurred_on' => '2026-10-15',
            'context' => "accompaniment:{$this->accompaniment->ulid}", 'lock_version' => 0,
        ];

        // Alargar ou mudar o texto: recusado.
        $this->actAs($this->professional, $this->school)->from($this->url())->put($this->url("/{$entry->ulid}"), $base + ['scope' => 'student_teachers'])->assertSessionHasErrors('scope');
        $this->actAs($this->professional, $this->school)->from($this->url())->put($this->url("/{$entry->ulid}"), ['body' => 'MUDADO', 'scope' => 'accompaniment'] + $base)->assertSessionHasErrors('scope');
        $this->assertSame(StudentNotebookScope::Accompaniment, $this->entry('EQUIPA-DA-EE')->scope);

        // Estreitar: aceite, mesmo com o contexto de um acompanhamento terminado.
        $this->actAs($this->professional, $this->school)->from($this->url())->put($this->url("/{$entry->ulid}"), $base + ['scope' => 'private'])->assertSessionHasNoErrors();
        $this->assertSame(StudentNotebookScope::Private, $this->entry('EQUIPA-DA-EE')->scope);
        $this->assertNull($this->entry('EQUIPA-DA-EE')->edited_at);

        // Eliminar: aceite (soft delete).
        $this->actAs($this->professional, $this->school)->from($this->url())->delete($this->url("/{$entry->ulid}"))->assertRedirect();
        $this->assertNotNull($this->entry('EQUIPA-DA-EE')->deleted_at);
    }

    #[Test]
    public function an_unrelated_member_an_observer_and_the_head_do_not_open_it(): void
    {
        $this->plantScopes();

        foreach ([$this->head, $this->observer, $this->otherTeacher] as $actor) {
            $this->actAs($actor, $this->school)->get($this->url())->assertNotFound();
            $this->write($actor)->assertNotFound();
        }
    }

    #[Test]
    public function nobody_edits_or_deletes_someone_elses_entry(): void
    {
        $this->plantScopes();
        $entry = $this->entry('PROFESSORES-DA-TITULAR');

        foreach ([$this->professional, $this->colleague] as $actor) {
            $this->actAs($actor, $this->school)->put($this->url("/{$entry->ulid}"), [
                'kind' => 'difficulty', 'body' => 'ALTERADO', 'occurred_on' => '2026-10-15', 'context' => 'general', 'scope' => 'private', 'lock_version' => 0,
            ])->assertNotFound();
            $this->actAs($actor, $this->school)->delete($this->url("/{$entry->ulid}"))->assertNotFound();
        }

        $this->assertSame(StudentNotebookScope::StudentTeachers, $this->entry('PROFESSORES-DA-TITULAR')->scope);
        $this->assertNull($this->entry('PROFESSORES-DA-TITULAR')->deleted_at);
    }

    #[Test]
    public function an_entry_of_another_student_is_not_reached_through_this_students_url(): void
    {
        $this->write($this->teacher, ['body' => 'DESTE-ALUNO']);
        $other = $this->enrolled($this->school, $this->class, 'Aluna Fictícia Vizinha', number: 5);
        $entry = $this->entry('DESTE-ALUNO');

        $this->actAs($this->teacher, $this->school)->delete("/acompanhamento/alunos/{$other->ulid}/caderneta/{$entry->ulid}")->assertNotFound();
        $this->assertNull($this->entry('DESTE-ALUNO')->deleted_at);
    }

    #[Test]
    public function the_author_edits_their_entry_with_the_lock_version(): void
    {
        $this->write($this->teacher, ['body' => 'ORIGINAL', 'context' => "class:{$this->class->ulid}"]);
        $entry = $this->entry('ORIGINAL');
        $payload = ['kind' => 'participation', 'body' => 'EDITADO', 'occurred_on' => '2026-10-14', 'context' => "class:{$this->class->ulid}", 'scope' => 'student_teachers'];

        $this->actAs($this->teacher, $this->school)->from($this->url())->put($this->url("/{$entry->ulid}"), $payload + ['lock_version' => 0])->assertSessionHasNoErrors();

        $edited = $this->entry('EDITADO');
        $this->assertSame(1, $edited->lock_version);
        $this->assertNotNull($edited->edited_at);
        $this->assertSame('participation', $edited->kind->value);
        $this->assertSame('2026-10-14', $edited->occurred_on->toDateString());

        // Uma versão desatualizada recusa-se com uma mensagem que guarda o texto.
        $this->actAs($this->teacher, $this->school)->from($this->url())->put($this->url("/{$entry->ulid}"), ['body' => 'OUTRA'] + $payload + ['lock_version' => 0])
            ->assertSessionHasErrors('lock_version');
        $this->assertSame('EDITADO', $this->entry('EDITADO')->body);
    }

    #[Test]
    public function the_context_must_be_one_of_the_authors_own_contexts_today(): void
    {
        // A titular não leciona a turma de Ciências nem acompanha o aluno.
        $this->write($this->teacher, ['context' => "class:{$this->otherSubject->ulid}"])->assertSessionHasErrors('context');
        $this->write($this->teacher, ['context' => "accompaniment:{$this->accompaniment->ulid}"])->assertSessionHasErrors('context');
        $this->write($this->teacher, ['context' => 'qualquer'])->assertSessionHasErrors('context');

        $contexts = $this->props($this->actAs($this->professional, $this->school)->get($this->url()))['form']['contexts'];
        $this->assertSame(["accompaniment:{$this->accompaniment->ulid}", 'general'], array_column($contexts, 'value'));

        $contexts = $this->props($this->actAs($this->teacher, $this->school)->get($this->url()))['form']['contexts'];
        $this->assertSame(["class:{$this->class->ulid}", 'general'], array_column($contexts, 'value'));
        $this->assertSame('7.º A · Português', $contexts[0]['label']);

        $this->write($this->teacher, ['body' => 'NA-TURMA', 'context' => "class:{$this->class->ulid}"])->assertSessionHasNoErrors();
        $entry = $this->entry('NA-TURMA');
        $this->assertSame(StudentNotebookContext::SchoolClass, $entry->context);
        $this->assertSame((int) $this->class->id, (int) $entry->class_id);
        $this->assertNull($entry->accompaniment_id);
    }

    #[Test]
    public function the_date_defaults_to_the_organizations_today_and_is_never_in_the_future(): void
    {
        $this->assertSame('2026-10-15', $this->props($this->actAs($this->teacher, $this->school)->get($this->url()))['form']['today']);

        $this->write($this->teacher, ['occurred_on' => '2026-10-16'])->assertSessionHasErrors('occurred_on');
        $this->write($this->teacher, ['body' => '   ', 'kind' => 'outra'])->assertSessionHasErrors(['body', 'kind']);
        $this->write($this->teacher, ['body' => str_repeat('a', 1001)])->assertSessionHasErrors('body');
        $this->write($this->teacher, ['scope' => 'all_teachers'])->assertSessionHasErrors('scope');
        $this->assertSame(0, StudentNotebookEntry::withoutGlobalScope('organization')->count());
    }

    #[Test]
    public function the_last_scope_each_author_chose_is_the_next_default(): void
    {
        $form = fn (User $user): array => $this->props($this->actAs($user, $this->school)->get($this->url()))['form'];

        $this->assertSame('private', $form($this->teacher)['default_scope']);

        $this->write($this->teacher, ['scope' => 'student_teachers'])->assertSessionHasNoErrors();
        $this->assertSame('student_teachers', $form($this->teacher)['default_scope']);
        // Por autor: a escolha de um não muda a de outro.
        $this->assertSame('private', $form($this->professional)['default_scope']);
    }

    #[Test]
    public function the_text_is_encrypted_at_rest_and_no_audit_event_is_written(): void
    {
        $this->write($this->teacher, ['body' => 'TEXTO-SENSIVEL-DA-CADERNETA', 'scope' => 'student_teachers'])->assertSessionHasNoErrors();

        $this->assertStringNotContainsString('TEXTO-SENSIVEL-DA-CADERNETA', (string) json_encode(DB::table('student_notebook_entries')->get()->all()));
        $this->assertSame(0, AuditEvent::withoutGlobalScope('organization')->where('event', 'like', '%notebook%')->count());
        $this->assertStringNotContainsString('TEXTO-SENSIVEL-DA-CADERNETA', (string) json_encode(AuditEvent::withoutGlobalScope('organization')->get()->all()));
    }

    #[Test]
    public function the_filters_narrow_by_kind_author_and_context(): void
    {
        $this->plantScopes();
        $this->write($this->professional, ['body' => 'GERAL-DA-EE', 'scope' => 'private', 'kind' => 'autonomy']);
        $page = fn (array $query): array => $this->props($this->actAs($this->professional, $this->school)->get($this->url('?'.http_build_query($query))));

        $options = $page([])['filterOptions'];
        $this->assertSame(['Conquista', 'Estratégia útil', 'Autonomia'], array_column($options['kinds'], 'label'));
        $this->assertSame([$this->professional->name, 'Professora Titular Fictícia'], array_column($options['authors'], 'label'), 'O próprio vem primeiro, pelo nome (DT-16).');
        $this->assertSame(['Acompanhamento', '7.º A · Português', 'Geral'], array_column($options['contexts'], 'label'));
        // O autor vai num código opaco, nunca no id do utilizador. O código é um HMAC
        // truncado: pode, com algumas chaves, sair só com algarismos, por isso compara-se
        // com os ids que existem em vez de recusar os algarismos.
        $userIds = User::query()->pluck('id')->map(fn ($id): string => (string) $id)->all();

        foreach ($options['authors'] as $author) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $author['value']);
            $this->assertNotContains($author['value'], $userIds);
        }

        $this->assertSame(['EQUIPA-DA-EE'], array_column($page(['tipo' => 'useful_strategy'])['entries']['data'], 'body'));
        $this->assertEqualsCanonicalizing(['EQUIPA-DA-TITULAR', 'PROFESSORES-DA-TITULAR'], array_column($page(['autor' => $options['authors'][1]['value']])['entries']['data'], 'body'));
        $this->assertSame(['PROFESSORES-DA-TITULAR'], array_column($page(['contexto' => $this->class->ulid])['entries']['data'], 'body'));
        $this->assertSame(['EQUIPA-DA-EE'], array_column($page(['contexto' => 'acompanhamento'])['entries']['data'], 'body'));
        // Um autor desconhecido não encontra nada (e não alarga nada).
        $this->assertSame([], $page(['autor' => 'desconhecido'])['entries']['data']);
        $this->assertSame(5, $page(['autor' => 'desconhecido'])['totalEntries']);
    }

    #[Test]
    public function the_student_page_and_the_class_evolution_carry_the_latest_entries_they_may_read(): void
    {
        $this->plantScopes();

        $ficha = $this->props($this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}"));
        $this->assertSame(4, $ficha['studentNotebook']['count']);
        $this->assertCount(StudentNotebookReader::SUMMARY_SIZE, $ficha['studentNotebook']['latest']);
        $this->assertTrue($ficha['studentNotebook']['can_write']);
        $this->assertStringNotContainsString('PRIVADO-DA-TITULAR', (string) json_encode($ficha['studentNotebook'], JSON_UNESCAPED_UNICODE));

        $enrollment = $this->inTenant($this->school, fn () => Enrollment::query()->where('class_id', $this->otherSubject->id)->where('student_id', $this->student->id)->firstOrFail());
        $evolution = $this->props($this->actAs($this->colleague, $this->school)->get("/classes/{$this->otherSubject->ulid}/evolucao/{$enrollment->ulid}"));
        $this->assertSame(1, $evolution['studentNotebook']['count']);
        $this->assertSame('PROFESSORES-DA-TITULAR', $evolution['studentNotebook']['latest'][0]['body']);

        // O observador não abre a caderneta: nem o bloco.
        $classEnrollment = $this->inTenant($this->school, fn () => Enrollment::query()->where('class_id', $this->class->id)->where('student_id', $this->student->id)->firstOrFail());
        $observer = $this->props($this->actAs($this->observer, $this->school)->get("/classes/{$this->class->ulid}/evolucao/{$classEnrollment->ulid}"));
        $this->assertArrayNotHasKey('studentNotebook', $observer);
        $this->assertStringNotContainsString('PROFESSORES-DA-TITULAR', (string) json_encode($observer, JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function writes_are_refused_while_impersonating(): void
    {
        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->school->id, 'impersonator_id' => $this->head->id])
            ->post($this->url(), ['kind' => 'achievement', 'body' => 'X', 'occurred_on' => '2026-10-15', 'context' => 'general', 'scope' => 'private'])
            ->assertForbidden();

        $this->assertSame(0, StudentNotebookEntry::withoutGlobalScope('organization')->count());
    }
}
