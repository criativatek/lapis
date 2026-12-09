<?php

namespace Tests\Feature\Accompaniment;

use App\Models\AuditEvent;
use App\Models\DiaryTag;
use App\Models\Organization;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\StudentGoalObservation;
use App\Models\TimetableActivity;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsDiaryTagFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsGoalFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * O DIÁRIO COM ETIQUETAS no registo de uma sessão (E13, contributo 1, decisão 4): etiquetas,
 * apreciação por aluno, objetivos trabalhados e o registo da apreciação num objetivo — tudo no
 * MESMO pedido do Diário, nada obrigatório, nada automático. O caminho de um toque não muda.
 *
 * Conta pessoal com um apoio de dois alunos (A e B), ambos acompanhados pela autora, cada um
 * com um objetivo ativo. Terça 13/10 é passada (hoje é quinta 15/10).
 */
class DiarySessionTagsTest extends TestCase
{
    use BuildsDiaryTagFixtures;
    use BuildsGoalFixtures;
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private User $author;

    private Organization $personal;

    private Student $one;

    private Student $two;

    private TimetableActivity $support;

    private StudentGoal $goalOne;

    private StudentGoal $goalTwo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        [$this->author, $this->personal] = $this->personalAccount('Professora do Diário');
        $this->one = $this->unenrolled($this->personal, 'Aluno Um Fictício');
        $this->two = $this->unenrolled($this->personal, 'Aluna Dois Fictícia');
        $anchorOne = $this->accompany($this->personal, $this->one, $this->author, $this->author);
        $anchorTwo = $this->accompany($this->personal, $this->two, $this->author, $this->author);

        $this->support = $this->support($this->author, $this->personal);
        $this->join($this->personal, $this->support, $this->one);
        $this->join($this->personal, $this->support, $this->two);

        $this->goalOne = $this->goalOn($this->personal, $anchorOne, attributes: ['description' => 'Ler instruções curtas', 'area' => 'reading']);
        $this->goalTwo = $this->goalOn($this->personal, $anchorTwo, attributes: ['description' => 'Contar dinheiro', 'area' => 'mathematics']);
    }

    private function theSession(string $date = '2026-10-13'): TimetableActivitySession
    {
        $session = $this->sessionOf($this->personal, $this->support, $date);
        $this->assertNotNull($session);

        return $session;
    }

    /**
     * @return list<string>
     */
    private function tagUlidsOf(TimetableActivitySession $session): array
    {
        return $this->inTenant($this->personal, fn (): array => $session->tags()->pluck('diary_tags.ulid')->all());
    }

    private function participant(TimetableActivitySession $session, Student $student): TimetableActivitySessionParticipant
    {
        return $this->inTenant($this->personal, fn (): TimetableActivitySessionParticipant => TimetableActivitySessionParticipant::query()
            ->where('timetable_activity_session_id', $session->id)->where('student_id', $student->id)->firstOrFail());
    }

    // ----------------------------------------------------------- o caminho de um toque

    #[Test]
    public function the_one_tap_path_is_unchanged_one_request_and_zero_fields(): void
    {
        $this->saveSession($this->author, $this->personal, $this->support, '2026-10-13')->assertSessionHasNoErrors();

        $session = $this->theSession();
        $this->assertSame([], $this->tagUlidsOf($session));
        $this->assertNull($this->participant($session, $this->one)->appraisal);
        $this->assertSame(0, DB::table('timetable_activity_session_goals')->count());
        $this->assertSame(0, DB::table('student_goal_observations')->count());
        $this->assertNull($session->summary);
    }

    // ---------------------------------------------------------------- etiquetas

    #[Test]
    public function tags_appraisal_and_worked_goals_travel_in_the_same_request_and_nothing_is_recorded_on_its_own(): void
    {
        $mine = $this->personalTag($this->personal, $this->author, 'Leitura a pares');
        $reading = $this->systemTag('reading_reeducation');

        $this->saveSession($this->author, $this->personal, $this->support, '2026-10-13', 'done', [
            'tags' => [$mine->ulid, $reading->ulid],
            'participants' => [
                ['student' => $this->one->ulid, 'appraisal' => 'with_difficulty', 'goals' => [$this->goalOne->ulid]],
            ],
        ])->assertSessionHasNoErrors();

        $session = $this->theSession();
        $this->assertSame([$mine->ulid, $reading->ulid], $this->tagUlidsOf($session), 'Pela ordem da escolha.');
        $this->assertSame('with_difficulty', $this->participant($session, $this->one)->appraisal?->value);
        $this->assertNull($this->participant($session, $this->two)->appraisal);
        $this->assertSame([(int) $this->goalOne->id], DB::table('timetable_activity_session_goals')->where('timetable_activity_session_id', $session->id)->pluck('student_goal_id')->map(fn ($id): int => (int) $id)->all());

        // Nunca automático: sem o toque explícito, nenhuma observação nasce no objetivo.
        $this->assertSame(0, DB::table('student_goal_observations')->count());
        // E o sumário não é tocado: o texto gerado é composto no navegador.
        $this->assertNull($session->summary);

        // A auditoria leva contagens, nunca o texto das etiquetas.
        $event = $this->inTenant($this->personal, fn () => AuditEvent::query()->where('event', 'support_session.registered')->latest('id')->firstOrFail());
        $this->assertSame(2, $event->properties['tags']);
        $this->assertSame(1, $event->properties['appraisals']);
        $this->assertSame(1, $event->properties['worked_goals']);
        $this->assertStringNotContainsString('Leitura a pares', (string) json_encode($event->properties, JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function tags_never_touch_a_summary_the_teacher_wrote(): void
    {
        $this->saveSession($this->author, $this->personal, $this->support, '2026-10-13', 'done', ['summary' => 'TEXTO-ESCRITO-PELA-PROFESSORA'])->assertSessionHasNoErrors();
        $session = $this->theSession();

        $this->actAs($this->author, $this->personal)->put("/acompanhamento/diario/sessoes/{$session->ulid}", [
            'action' => 'save',
            'tags' => [$this->systemTag('money_exercises')->ulid],
        ])->assertSessionHasNoErrors();

        $this->assertSame('TEXTO-ESCRITO-PELA-PROFESSORA', $this->theSession()->summary);
        $this->assertCount(1, $this->tagUlidsOf($this->theSession()));
    }

    #[Test]
    public function another_persons_tag_an_unknown_tag_and_a_new_link_to_an_archived_tag_answer_as_a_tag_that_does_not_exist(): void
    {
        [$colleague, $theirOrganization] = $this->personalAccount('Outra Professora');
        $theirs = $this->personalTag($theirOrganization, $colleague, 'ETIQUETA-DE-OUTRA');
        $archived = $this->personalTag($this->personal, $this->author, 'Arquivada', ['archived_at' => now()]);

        foreach ([$theirs->ulid, (string) Str::ulid(), $archived->ulid] as $forged) {
            $this->saveSession($this->author, $this->personal, $this->support, '2026-10-13', 'done', ['tags' => [$forged]])
                ->assertSessionHasErrors(['tags' => 'A etiqueta indicada não existe.']);
        }

        $this->assertSame(0, DB::table('timetable_activity_session_tags')->count());
    }

    #[Test]
    public function an_archived_tag_the_session_already_had_stays_when_the_session_is_saved_again(): void
    {
        $tag = $this->personalTag($this->personal, $this->author, 'Vai ser arquivada');
        $this->saveSession($this->author, $this->personal, $this->support, '2026-10-13', 'done', ['tags' => [$tag->ulid]])->assertSessionHasNoErrors();
        $this->inTenant($this->personal, fn () => $tag->forceFill(['archived_at' => now()])->save());

        $this->actAs($this->author, $this->personal)->put("/acompanhamento/diario/sessoes/{$this->theSession()->ulid}", [
            'action' => 'save',
            'tags' => [$tag->ulid, $this->systemTag('reading_practice')->ulid],
        ])->assertSessionHasNoErrors();

        $this->assertCount(2, $this->tagUlidsOf($this->theSession()));
    }

    #[Test]
    public function the_lessons_route_of_the_other_activities_never_takes_the_diary_fields(): void
    {
        $this->actAs($this->author, $this->personal)->post('/activity-sessions', [
            'activity_ulid' => $this->support->ulid,
            'occurs_on' => '2026-10-13',
            'action' => 'done',
            'tags' => [$this->systemTag('reading_practice')->ulid],
        ]);

        $this->assertSame(0, DB::table('timetable_activity_session_tags')->count());
    }

    // ------------------------------------------------------ objetivos e apreciação

    #[Test]
    public function recording_the_appraisal_in_a_goal_is_one_explicit_tap_that_links_the_session_and_never_duplicates(): void
    {
        $payload = [
            'participants' => [[
                'student' => $this->one->ulid,
                'appraisal' => 'with_difficulty',
                'goals' => [$this->goalOne->ulid],
                'record_goals' => [$this->goalOne->ulid],
            ]],
        ];

        $this->saveSession($this->author, $this->personal, $this->support, '2026-10-13', 'done', $payload)->assertSessionHasNoErrors();
        // O mesmo pedido outra vez (duplo toque, recarregar): nada se duplica.
        $this->actAs($this->author, $this->personal)->put("/acompanhamento/diario/sessoes/{$this->theSession()->ulid}", ['action' => 'save'] + $payload)->assertSessionHasNoErrors();

        $observation = $this->inTenant($this->personal, fn () => StudentGoalObservation::query()->sole());
        $this->assertSame((int) $this->goalOne->id, (int) $observation->student_goal_id);
        $this->assertSame((int) $this->theSession()->id, (int) $observation->timetable_activity_session_id);
        $this->assertSame('2026-10-13', $observation->observed_on->toDateString(), 'A data da sessão, não a de hoje.');
        // Uma só leitura: o desempenho. A autonomia fica por apreciar, e nenhuma nota é inventada.
        $this->assertSame('below_expected', $observation->performance?->value);
        $this->assertNull($observation->autonomy_level);
        $this->assertNull($observation->note);
        $this->assertSame((int) $this->author->id, (int) $observation->created_by);
        // Nunca um por objetivo automaticamente: o objetivo do aluno 2 não foi tocado.
        $this->assertSame(0, $this->inTenant($this->personal, fn (): int => StudentGoalObservation::query()->where('student_goal_id', $this->goalTwo->id)->count()));
    }

    #[Test]
    public function with_some_support_is_recorded_as_autonomy_never_as_performance(): void
    {
        $this->saveSession($this->author, $this->personal, $this->support, '2026-10-13', 'done', [
            'participants' => [['student' => $this->one->ulid, 'appraisal' => 'with_some_support', 'goals' => [$this->goalOne->ulid], 'record_goals' => [$this->goalOne->ulid]]],
        ])->assertSessionHasNoErrors();

        $observation = $this->inTenant($this->personal, fn () => StudentGoalObservation::query()->sole());
        $this->assertSame('occasional_support', $observation->autonomy_level?->value);
        $this->assertNull($observation->performance);
    }

    #[Test]
    public function a_goal_is_recorded_only_when_it_was_worked_the_appraisal_exists_and_the_student_was_there(): void
    {
        $base = ['student' => $this->one->ulid, 'record_goals' => [$this->goalOne->ulid]];

        // Não trabalhado nesta sessão.
        $this->saveSession($this->author, $this->personal, $this->support, '2026-10-13', 'done', ['participants' => [$base + ['appraisal' => 'as_expected']]])
            ->assertSessionHasErrors('participants');
        // Sem apreciação.
        $this->saveSession($this->author, $this->personal, $this->support, '2026-10-13', 'done', ['participants' => [$base + ['goals' => [$this->goalOne->ulid]]]])
            ->assertSessionHasErrors('participants');
        // Ausente: nem apreciação.
        $this->saveSession($this->author, $this->personal, $this->support, '2026-10-13', 'done', ['participants' => [['student' => $this->one->ulid, 'presence' => 'absent', 'appraisal' => 'as_expected']]])
            ->assertSessionHasErrors(['participants' => 'Um aluno ausente não tem apreciação desta sessão.']);

        $this->assertSame(0, DB::table('student_goal_observations')->count());
    }

    #[Test]
    public function a_future_session_is_never_recorded_in_a_goal(): void
    {
        $this->saveSession($this->author, $this->personal, $this->support, '2026-10-20', 'done', [
            'participants' => [['student' => $this->one->ulid, 'appraisal' => 'as_expected', 'goals' => [$this->goalOne->ulid], 'record_goals' => [$this->goalOne->ulid]]],
        ])->assertSessionHasErrors(['participants' => 'Uma sessão futura ainda não se regista num objetivo.']);

        $this->assertSame(0, DB::table('student_goal_observations')->count());
    }

    #[Test]
    public function a_goal_of_another_student_or_organization_answers_as_one_that_does_not_exist(): void
    {
        [$colleague, $theirOrganization] = $this->personalAccount('Outra Professora');
        $theirStudent = $this->unenrolled($theirOrganization, 'Aluno de Outra Conta');
        $theirGoal = $this->goalOn($theirOrganization, $this->accompany($theirOrganization, $theirStudent, $colleague, $colleague));

        foreach ([$this->goalTwo->ulid, $theirGoal->ulid, (string) Str::ulid()] as $forged) {
            $this->saveSession($this->author, $this->personal, $this->support, '2026-10-13', 'done', [
                'participants' => [['student' => $this->one->ulid, 'goals' => [$forged]]],
            ])->assertSessionHasErrors(['participants' => 'O objetivo indicado não existe para este aluno.']);
        }

        $this->assertSame(0, DB::table('timetable_activity_session_goals')->count());
    }

    #[Test]
    public function a_goal_that_became_history_keeps_its_link_when_the_session_is_saved_again(): void
    {
        $this->saveSession($this->author, $this->personal, $this->support, '2026-10-13', 'done', [
            'participants' => [['student' => $this->one->ulid, 'goals' => [$this->goalOne->ulid]]],
        ])->assertSessionHasNoErrors();

        // A âncora do objetivo termina: o objetivo é história e deixa de se poder escolher.
        $this->inTenant($this->personal, fn () => $this->goalOne->accompaniment->forceFill(['ends_on' => '2026-10-14', 'ended_at' => now()])->save());

        $this->actAs($this->author, $this->personal)->put("/acompanhamento/diario/sessoes/{$this->theSession()->ulid}", [
            'action' => 'save',
            'participants' => [['student' => $this->one->ulid, 'goals' => []]],
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, DB::table('timetable_activity_session_goals')->count(), 'Uma ligação que já não se lê nunca se apaga por omissão.');
    }

    // ------------------------------------------------------------------ a leitura do autor

    #[Test]
    public function the_diary_page_brings_the_library_the_tags_the_appraisal_and_the_goal_options(): void
    {
        [$colleague, $theirOrganization] = $this->personalAccount('Outra Professora');
        $this->personalTag($theirOrganization, $colleague, 'ETIQUETA-DE-OUTRA');
        $mine = $this->personalTag($this->personal, $this->author, 'Leitura a pares', ['area' => 'reading']);

        $this->saveSession($this->author, $this->personal, $this->support, '2026-10-13', 'done', [
            'tags' => [$mine->ulid],
            'participants' => [['student' => $this->one->ulid, 'appraisal' => 'as_expected', 'goals' => [$this->goalOne->ulid], 'record_goals' => [$this->goalOne->ulid]]],
        ])->assertSessionHasNoErrors();

        $response = $this->actAs($this->author, $this->personal)->get('/acompanhamento/diario')->assertOk();
        $this->assertStringNotContainsString('ETIQUETA-DE-OUTRA', $this->propsJson($response));

        $response->assertInertia(fn ($page) => $page
            ->component('accompaniment/Diary')
            ->has('diaryTags.tags', 16)
            ->has('diaryTags.appraisals', 4)
            ->where('diaryTags.tags.0.ulid', $mine->ulid) // usada recentemente primeiro
            ->where('weekItems.0.tags.0.label', 'Leitura a pares')
            ->where('weekItems.0.participants.1.identification', 'Aluno Um Fictício')
            ->where('weekItems.0.participants.1.appraisal', 'as_expected')
            ->where('weekItems.0.participants.1.goal_ulids', [$this->goalOne->ulid])
            ->where('weekItems.0.participants.1.goal_options.0.ulid', $this->goalOne->ulid)
            ->where('weekItems.0.participants.1.goal_options.0.observed', true)
            ->where('weekItems.0.participants.0.goal_options.0.ulid', $this->goalTwo->ulid)
            ->where('weekItems.0.participants.0.goal_options.0.observed', false));
    }

    #[Test]
    public function the_diary_list_costs_the_same_number_of_queries_with_more_tags_goals_and_appraisals(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actAs($this->author, $this->personal)->get('/acompanhamento/diario?from=2026-09-01&to=2027-06-30')->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        // As mesmas datas, já registadas: o que muda entre as duas medições são as LIGAÇÕES.
        $this->saveSession($this->author, $this->personal, $this->support, '2026-10-06', 'done', [
            'tags' => [$this->systemTag('reading_practice')->ulid],
            'participants' => [['student' => $this->one->ulid, 'appraisal' => 'as_expected', 'goals' => [$this->goalOne->ulid]]],
        ])->assertSessionHasNoErrors();
        $this->saveSession($this->author, $this->personal, $this->support, '2026-10-13')->assertSessionHasNoErrors();
        $count();
        $before = $count();

        // Mais etiquetas, mais objetivos, mais apreciações: o custo não cresce.
        $this->actAs($this->author, $this->personal)->put('/acompanhamento/diario/sessoes/'.$this->theSession()->ulid, [
            'action' => 'save',
            'tags' => [$this->systemTag('reading_practice')->ulid, $this->systemTag('money_exercises')->ulid, $this->personalTag($this->personal, $this->author, 'Mais uma')->ulid],
            'participants' => [
                ['student' => $this->one->ulid, 'appraisal' => 'above_expected', 'goals' => [$this->goalOne->ulid], 'record_goals' => [$this->goalOne->ulid]],
                ['student' => $this->two->ulid, 'appraisal' => 'with_difficulty', 'goals' => [$this->goalTwo->ulid]],
            ],
        ])->assertSessionHasNoErrors();
        $this->personalTag($this->personal, $this->author, 'Ainda outra');

        $this->assertSame($before, $count());
    }

    // ------------------------------------------------- objetivos de um aluno que não acompanho

    #[Test]
    public function in_an_institution_the_goals_of_a_student_the_author_does_not_accompany_are_never_offered_nor_accepted(): void
    {
        $head = $this->plainUser('Responsável Fictícia');
        $author = $this->plainUser('Autora da Escola');
        $colleague = $this->plainUser('Colega Que Acompanha');
        $school = $this->institution($head, [$author, $colleague]);
        $class = $this->makeClass($school, '6.º B', [$author->id => 'owner']);
        $accompanied = $this->enrolled($school, $class, 'Aluno Acompanhado', number: 1);
        $notMine = $this->enrolled($school, $class, 'Aluna Só da Turma', number: 2);

        $this->accompany($school, $accompanied, $author, $head);
        $colleagueAnchor = $this->accompany($school, $notMine, $colleague, $head);
        $theirGoal = $this->goalOn($school, $colleagueAnchor, attributes: ['description' => 'OBJETIVO-DA-COLEGA']);

        $support = $this->support($author, $school);
        $this->join($school, $support, $accompanied);
        $this->join($school, $support, $notMine);

        $response = $this->actAs($author, $school)->get('/acompanhamento/diario')->assertOk();
        $this->assertStringNotContainsString('OBJETIVO-DA-COLEGA', $this->propsJson($response));

        $this->saveSession($author, $school, $support, '2026-10-13', 'done', [
            'participants' => [['student' => $notMine->ulid, 'goals' => [$theirGoal->ulid]]],
        ])->assertSessionHasErrors(['participants' => 'O objetivo indicado não existe para este aluno.']);
    }

    #[Test]
    public function a_session_with_tags_only_counts_as_a_record_and_is_never_reconciled_away(): void
    {
        $session = $this->inTenant($this->personal, function (): TimetableActivitySession {
            $session = new TimetableActivitySession;
            $session->forceFill([
                'user_id' => $this->author->id, 'timetable_activity_id' => $this->support->id, 'activity_kind' => 'student_support',
                'activity_title' => 'Apoio Tutorial', 'occurs_on' => '2026-10-20', 'starts_at' => '10:00', 'ends_at' => '10:45', 'status' => 'planned',
            ])->save();
            $session->tags()->attach($this->systemTag('goal_setting')->id);

            return $session;
        });

        $this->assertTrue($this->inTenant($this->personal, fn (): bool => $session->fresh()->hasRecords()));
        $this->assertSame(1, $this->inTenant($this->personal, fn (): int => TimetableActivitySession::query()->withRecords()->count()));
        $this->assertSame(0, $this->inTenant($this->personal, fn (): int => TimetableActivitySession::query()->withoutRecords()->count()));
        $this->assertInstanceOf(DiaryTag::class, $this->inTenant($this->personal, fn () => $session->tags()->first()));
    }
}
