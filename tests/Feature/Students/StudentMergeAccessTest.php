<?php

namespace Tests\Feature\Students;

use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentDistinction;
use App\Models\User;
use App\Services\Students\FindPossibleDuplicateStudents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Students\Concerns\BuildsStudentMergeFixtures;
use Tests\TestCase;

/**
 * QUEM PODE UNIR ALUNOS e o que a página mostra (§10.25). Nada se une sozinho: a lista sugere, a
 * revisão mostra o impacto e só o botão explícito une.
 */
class StudentMergeAccessTest extends TestCase
{
    use BuildsStudentMergeFixtures, RefreshDatabase;

    private User $owner;

    private Organization $personal;

    private SchoolClass $class;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeToday();
        [$this->owner, $this->personal] = $this->personalAccount();
        $this->class = $this->makeClass($this->personal, '7.º A', [$this->owner->id => 'owner']);
    }

    /** @return array{User, User, Organization} responsável, professor, instituição */
    private function school(): array
    {
        $head = $this->plainUser('Responsável Fictício');
        $teacher = $this->plainUser('Professor Fictício');

        return [$head, $teacher, $this->institution($head, [$teacher])];
    }

    private function pairs(User $user, Organization $organization): array
    {
        $pairs = [];

        $this->actAs($user, $organization)->get('/alunos-duplicados')
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$pairs): void {
                $page->component('students/Duplicates')->loadDeferredProps(function (Assert $deferred) use (&$pairs): void {
                    $pairs = $deferred->toArray()['props']['duplicates']['pairs'];
                });
            });

        return $pairs;
    }

    // ------------------------------------------------------------ quem pode

    #[Test]
    public function the_owner_of_a_personal_account_opens_the_page_without_any_module(): void
    {
        $this->overrideModule($this->personal, 'accompaniment', false);

        $this->actAs($this->owner, $this->personal)->get('/alunos-duplicados')->assertOk();
    }

    #[Test]
    public function in_an_institution_only_the_head_may_merge_and_a_teacher_gets_a_404(): void
    {
        [$head, $teacher, $school] = $this->school();
        $a = $this->unenrolled($school, 'Maria Silva');
        $b = $this->unenrolled($school, 'Maria Silva');

        $this->actAs($head, $school)->get('/alunos-duplicados')->assertOk();
        $this->actAs($teacher, $school)->get('/alunos-duplicados')->assertNotFound();
        $this->actAs($teacher, $school)->get('/alunos-duplicados/rever?keep='.$a->ulid.'&absorb='.$b->ulid)->assertNotFound();
        $this->actAs($teacher, $school)->post('/alunos-duplicados/unir', ['keep' => $a->ulid, 'absorb' => $b->ulid, 'name_from' => 'kept', 'signature' => str_repeat('a', 64), 'confirmed' => true])->assertNotFound();
        $this->actAs($teacher, $school)->post('/alunos-duplicados/diferentes', ['keep' => $a->ulid, 'absorb' => $b->ulid])->assertNotFound();

        $this->assertTrue($this->studentExists($b));
        $this->assertSame(0, DB::table('student_distinctions')->count());
    }

    #[Test]
    public function a_student_of_another_organization_is_a_404_and_is_never_merged(): void
    {
        [, $other] = $this->personalAccount('Outra Professora');
        $mine = $this->unenrolled($this->personal, 'Maria Silva');
        $stranger = $this->unenrolled($other, 'Maria Silva');

        $this->actAs($this->owner, $this->personal)->get('/alunos-duplicados/rever?keep='.$mine->ulid.'&absorb='.$stranger->ulid)->assertNotFound();
        $this->actAs($this->owner, $this->personal)->post('/alunos-duplicados/unir', ['keep' => $mine->ulid, 'absorb' => $stranger->ulid, 'name_from' => 'kept', 'signature' => str_repeat('a', 64), 'confirmed' => true])->assertNotFound();
        $this->actAs($this->owner, $this->personal)->post('/alunos-duplicados/diferentes', ['keep' => $mine->ulid, 'absorb' => $stranger->ulid])->assertNotFound();

        $this->assertTrue($this->studentExists($stranger));
        $this->assertSame(0, DB::table('student_distinctions')->count());
    }

    #[Test]
    public function comparison_cards_distinguish_active_historical_and_never_enrolled(): void
    {
        $active = $this->enrolled($this->personal, $this->class, 'Estudante Fictício');
        $historical = $this->enrolled($this->personal, $this->class, 'Estudante Fictício', 'concluded');
        $unassigned = $this->unenrolled($this->personal, 'Estudante Fictício');

        $cards = collect($this->pairs($this->owner, $this->personal))
            ->flatMap(fn (array $pair): array => [$pair['a'], $pair['b']])
            ->keyBy('ulid');

        $this->assertSame('active', $cards[$active->ulid]['enrollment_state']);
        $this->assertSame('historical', $cards[$historical->ulid]['enrollment_state']);
        $this->assertNotEmpty($cards[$historical->ulid]['classes']);
        $this->assertSame('none', $cards[$unassigned->ulid]['enrollment_state']);
        $this->assertSame([], $cards[$unassigned->ulid]['classes']);
    }

    #[Test]
    public function merging_is_refused_during_a_support_session(): void
    {
        $a = $this->unenrolled($this->personal, 'Maria Silva');
        $b = $this->unenrolled($this->personal, 'Maria Silva');
        $signature = $this->plan($this->personal, $a, $b)->signature;

        $this->actAs($this->owner, $this->personal)->withSession(['impersonator_id' => 999])
            ->post('/alunos-duplicados/unir', ['keep' => $a->ulid, 'absorb' => $b->ulid, 'name_from' => 'kept', 'signature' => $signature, 'confirmed' => true])
            ->assertForbidden();
        $this->actAs($this->owner, $this->personal)->withSession(['impersonator_id' => 999])
            ->post('/alunos-duplicados/diferentes', ['keep' => $a->ulid, 'absorb' => $b->ulid])
            ->assertForbidden();

        $this->assertTrue($this->studentExists($b));
    }

    // ------------------------------------------------------------ a lista

    #[Test]
    public function pairs_where_both_records_are_enrolled_come_first_and_survive_the_ceiling(): void
    {
        // Primeiro as fichas vazias repetidas (ids mais baixos), depois o par com turma nas duas.
        foreach (['Ana Vaz', 'Bruno Reis'] as $name) {
            $this->unenrolled($this->personal, $name);
            $this->unenrolled($this->personal, $name);
        }

        $other = $this->makeClass($this->personal, '7.º A DT', [$this->owner->id => 'owner']);
        $this->enrolled($this->personal, $this->class, 'Carla Melo');
        $this->unenrolled($this->personal, 'Carla Melo');
        $this->enrolled($this->personal, $other, 'Carla Melo');

        $pairs = $this->pairs($this->owner, $this->personal);
        $states = array_map(fn (array $pair): string => $pair['a']['enrollment_state'].'/'.$pair['b']['enrollment_state'], $pairs);

        $this->assertCount(5, $pairs);
        $this->assertSame('active/active', $states[0], 'O par com turma nas duas fichas vem primeiro.');
        $this->assertSame(['none/none', 'none/none'], array_slice($states, -2), 'Os pares de fichas sem inscrição vêm no fim.');
        $this->assertSame(300, FindPossibleDuplicateStudents::MAX_PAIRS, 'Uma turma importada quatro vezes cabe na lista.');
    }

    #[Test]
    public function homonyms_are_suggested_but_never_merged_and_different_birth_dates_are_not_suggested(): void
    {
        $same = $this->unenrolled($this->personal, 'Maria Silva', ['birth_date' => '2012-05-06']);
        $this->unenrolled($this->personal, 'Maria Silva', ['birth_date' => '2012-05-06']);
        $this->unenrolled($this->personal, 'Rui Costa', ['birth_date' => '2012-01-01']);
        $this->unenrolled($this->personal, 'Rui Costa', ['birth_date' => '2013-02-02']);
        $before = Student::withoutGlobalScopes()->count();

        $pairs = $this->pairs($this->owner, $this->personal);

        $this->assertCount(1, $pairs);
        $this->assertSame('same', $pairs[0]['likeness']);
        $this->assertSame(['ulid', 'pseudonym', 'name', 'enrollment_state', 'classes'], array_keys($pairs[0]['a']), 'Só identificação, pseudónimo, turmas e estado das inscrições.');
        $this->assertSame($before, Student::withoutGlobalScopes()->count(), 'Ver a lista não une nada.');
        $this->assertNotNull($same);
    }

    #[Test]
    public function a_similar_pair_active_in_the_same_class_is_not_suggested_but_a_same_pair_is(): void
    {
        $this->enrolled($this->personal, $this->class, 'Maria Silva');
        $this->enrolled($this->personal, $this->class, 'Maria Santos Silva');
        $this->enrolled($this->personal, $this->class, 'Rui Costa');
        $this->enrolled($this->personal, $this->class, 'Rui Costa');

        $pairs = $this->pairs($this->owner, $this->personal);

        $this->assertCount(1, $pairs);
        $this->assertSame('same', $pairs[0]['likeness']);
        $this->assertSame('Rui Costa', $pairs[0]['a']['name']);
    }

    #[Test]
    public function suggests_the_record_with_more_information_to_keep(): void
    {
        $poor = $this->unenrolled($this->personal, 'Maria Silva');
        $rich = $this->unenrolled($this->personal, 'Maria Silva');
        $this->accompany($this->personal, $rich, $this->owner, $this->owner);

        $pairs = $this->pairs($this->owner, $this->personal);

        $this->assertSame($rich->ulid, $pairs[0]['keep']);
        $this->assertNotNull($poor);
    }

    #[Test]
    public function marking_a_pair_as_different_persists_and_stops_the_suggestion(): void
    {
        $a = $this->unenrolled($this->personal, 'Maria Silva');
        $b = $this->unenrolled($this->personal, 'Maria Silva');
        $this->assertCount(1, $this->pairs($this->owner, $this->personal));

        $this->actAs($this->owner, $this->personal)->post('/alunos-duplicados/diferentes', ['keep' => $b->ulid, 'absorb' => $a->ulid])->assertRedirect('/alunos-duplicados');
        $this->actAs($this->owner, $this->personal)->post('/alunos-duplicados/diferentes', ['keep' => $a->ulid, 'absorb' => $b->ulid])->assertRedirect();

        $this->assertSame(1, StudentDistinction::withoutGlobalScopes()->count(), 'Uma só linha por par, seja qual for a ordem.');
        $this->assertSame([], $this->pairs($this->owner, $this->personal));
        $this->assertTrue($this->studentExists($a) && $this->studentExists($b));
    }

    #[Test]
    public function the_manual_search_shows_only_identification_pseudonym_and_classes(): void
    {
        $this->enrolled($this->personal, $this->class, 'Rita Ferreira', 'active', 3);
        $this->unenrolled($this->personal, 'Ritinha Sem Turma');

        $this->actAs($this->owner, $this->personal)->get('/alunos-duplicados?q=rit')
            ->assertInertia(fn (Assert $page) => $page
                ->component('students/Duplicates')
                ->where('q', 'rit')
                ->has('results', 2)
                ->where('results.0', fn ($card): bool => array_keys($card->toArray()) === ['ulid', 'pseudonym', 'name', 'enrollment_state', 'classes']));
    }

    // ------------------------------------------------------------ revisão e união

    #[Test]
    public function the_review_shows_counts_and_the_server_merges_only_with_the_explicit_action(): void
    {
        $kept = $this->unenrolled($this->personal, 'Maria Silva');
        $absorbed = $this->enrolled($this->personal, $this->class, 'Maria Silva');
        $this->accompany($this->personal, $absorbed, $this->owner, $this->owner);

        $signature = $this->plan($this->personal, $kept, $absorbed)->signature;
        $this->actAs($this->owner, $this->personal)->get('/alunos-duplicados/rever?keep='.$kept->ulid.'&absorb='.$absorbed->ulid)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('students/MergeReview')
                ->where('plan.kept.ulid', $kept->ulid)
                ->where('plan.absorbed.counts.accompaniments', 1)
                ->where('plan.absorbed.counts.classes', 1)
                ->has('plan.blockers', 0)
                ->where('plan.signature', $signature));

        $this->assertTrue($this->studentExists($absorbed), 'Rever não une.');

        $this->actAs($this->owner, $this->personal)
            ->post('/alunos-duplicados/unir', ['keep' => $kept->ulid, 'absorb' => $absorbed->ulid, 'name_from' => 'kept', 'signature' => $signature])
            ->assertSessionHasErrors('confirmed');
        $this->assertTrue($this->studentExists($absorbed));

        $this->actAs($this->owner, $this->personal)
            ->post('/alunos-duplicados/unir', ['keep' => $kept->ulid, 'absorb' => $absorbed->ulid, 'name_from' => 'kept', 'signature' => $signature, 'confirmed' => true])
            ->assertRedirect('/alunos-duplicados');

        $this->assertFalse($this->studentExists($absorbed));
        $this->assertSame(1, DB::table('enrollments')->where('student_id', $kept->id)->count());
    }

    #[Test]
    public function a_state_that_changed_since_the_review_is_refused_with_a_readable_message(): void
    {
        $kept = $this->unenrolled($this->personal, 'Maria Silva');
        $absorbed = $this->unenrolled($this->personal, 'Maria Silva');
        $signature = $this->plan($this->personal, $kept, $absorbed)->signature;
        $this->accompany($this->personal, $absorbed, $this->owner, $this->owner);

        $this->actAs($this->owner, $this->personal)
            ->post('/alunos-duplicados/unir', ['keep' => $kept->ulid, 'absorb' => $absorbed->ulid, 'name_from' => 'kept', 'signature' => $signature, 'confirmed' => true])
            ->assertRedirect('/alunos-duplicados/rever?keep='.$kept->ulid.'&absorb='.$absorbed->ulid)
            ->assertSessionHasErrors(['merge' => 'Os dados destes alunos mudaram desde que reviu a unificação. Reveja o impacto outra vez antes de unir.']);

        $this->assertTrue($this->studentExists($absorbed));
    }

    #[Test]
    public function a_divergent_process_number_needs_a_choice_on_the_server_too(): void
    {
        $kept = $this->unenrolled($this->personal, 'Maria Silva', ['school_number' => '111']);
        $absorbed = $this->unenrolled($this->personal, 'Maria Silva', ['school_number' => '222']);
        $signature = $this->plan($this->personal, $kept, $absorbed)->signature;
        $body = ['keep' => $kept->ulid, 'absorb' => $absorbed->ulid, 'name_from' => 'kept', 'signature' => $signature, 'confirmed' => true];

        $this->actAs($this->owner, $this->personal)->post('/alunos-duplicados/unir', $body)->assertSessionHasErrors('merge');
        $this->assertTrue($this->studentExists($absorbed));

        $this->actAs($this->owner, $this->personal)
            ->post('/alunos-duplicados/unir', $body + ['process_number_from' => 'absorbed'])
            ->assertRedirect('/alunos-duplicados');
        $this->assertFalse($this->studentExists($absorbed));
    }

    #[Test]
    public function two_enrollments_with_history_in_one_class_are_refused_with_the_class_named(): void
    {
        $kept = $this->enrolled($this->personal, $this->class, 'Maria Silva');
        $absorbed = $this->enrolled($this->personal, $this->class, 'Maria Silva');
        $this->scoreOf($this->personal, $this->class, $this->enrollmentOf($kept, $this->class));
        $this->scoreOf($this->personal, $this->class, $this->enrollmentOf($absorbed, $this->class));
        $signature = $this->plan($this->personal, $kept, $absorbed)->signature;

        $this->actAs($this->owner, $this->personal)
            ->post('/alunos-duplicados/unir', ['keep' => $kept->ulid, 'absorb' => $absorbed->ulid, 'name_from' => 'kept', 'signature' => $signature, 'confirmed' => true])
            ->assertRedirect()
            ->assertSessionHasErrors('merge');

        $this->assertStringContainsString('7.º A', (string) session('errors')->first('merge'));
        $this->assertTrue($this->studentExists($absorbed));
    }

    // ------------------------------------------------------------ ligação discreta

    #[Test]
    public function the_link_exists_only_for_who_may_merge_and_the_count_is_deferred(): void
    {
        [$head, $teacher, $school] = $this->school();
        $this->unenrolled($school, 'Maria Silva');
        $this->unenrolled($school, 'Maria Silva');
        $this->makeClass($school, '8.º B', [$teacher->id => 'owner']);

        $this->actAs($teacher, $school)->get('/acompanhamento/alunos')
            ->assertInertia(fn (Assert $page) => $page->where('canMergeStudents', false)->where('duplicateStudents', null));

        $this->actAs($head, $school)->get('/acompanhamento/alunos')
            ->assertInertia(fn (Assert $page) => $page
                ->where('canMergeStudents', true)
                ->loadDeferredProps(fn (Assert $deferred) => $deferred->where('duplicateStudents.count', 1)->where('duplicateStudents.truncated', false)));

        $this->actAs($this->owner, $this->personal)->get('/students')
            ->assertInertia(fn (Assert $page) => $page->where('canMergeStudents', true));
    }
}
