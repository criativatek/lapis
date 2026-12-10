<?php

namespace Tests\Feature\Accompaniment;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\TimetableActivitySession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsDiaryTagFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsGoalFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * O encerramento de conta e o diário com etiquetas (decisão 4; D8). Numa conta pessoal as
 * etiquetas pessoais perdem o texto (nome e frase) e ficam arquivadas, as apreciações saem com
 * os outros textos das sessões e o esqueleto fica (as ligações às etiquetas e aos objetivos);
 * as favoritas e escondidas saem em todas as organizações. Numa instituição as etiquetas e as
 * apreciações ficam como estão. Nenhuma chave RESTRICT faz falhar o encerramento.
 */
class DiaryTagClosureTest extends TestCase
{
    use BuildsDiaryTagFixtures;
    use BuildsGoalFixtures;
    use BuildsSupportFixtures;
    use RefreshDatabase;

    #[Test]
    public function a_personal_account_loses_the_tag_texts_and_the_appraisals_and_keeps_the_skeleton(): void
    {
        $this->freezeToday();
        [$owner, $organization] = $this->personalAccount();
        $student = $this->unenrolled($organization, 'M. N.');
        $goal = $this->goalOn($organization, $this->accompany($organization, $student, $owner, $owner));
        $tag = $this->personalTag($organization, $owner, 'ETIQUETA-QUE-SAI', ['default_sentence' => 'FRASE-QUE-SAI']);

        $support = $this->support($owner, $organization);
        $this->join($organization, $support, $student);
        $this->saveSession($owner, $organization, $support, '2026-10-13', 'done', [
            'tags' => [$tag->ulid, $this->systemTag('reading_practice')->ulid],
            'participants' => [['student' => $student->ulid, 'appraisal' => 'as_expected', 'goals' => [$goal->ulid]]],
        ])->assertSessionHasNoErrors();
        $this->actAs($owner, $organization)->put("/acompanhamento/etiquetas/{$this->systemTag('money_exercises')->ulid}/preferencia", ['favourite' => true]);

        // Uma sessão SEM alunos, com uma etiqueta: sai com a conta, e a ligação com ela.
        $meeting = $this->support($owner, $organization, ['kind' => 'meeting', 'modality' => null, 'title' => 'Reunião']);
        $this->inTenant($organization, function () use ($owner, $meeting, $tag): void {
            $session = new TimetableActivitySession;
            $session->forceFill([
                'user_id' => $owner->id, 'timetable_activity_id' => $meeting->id, 'activity_kind' => 'meeting',
                'activity_title' => 'Reunião', 'occurs_on' => '2026-10-14', 'starts_at' => '10:00', 'ends_at' => '10:45', 'status' => 'done',
            ])->save();
            $session->tags()->attach($tag->id);
        });

        $removed = app(AnonymiseClosedAccount::class)->execute($owner);

        $this->assertSame(1, $removed['diary_tag_texts']);
        $this->assertSame(1, $removed['diary_tag_preferences']);

        $row = DB::table('diary_tags')->where('id', $tag->id)->first();
        $this->assertNull($row->label);
        $this->assertNull($row->default_sentence);
        $this->assertNotNull($row->archived_at);
        $this->assertNull(DB::table('timetable_activity_session_participants')->value('appraisal'));
        $this->assertSame(0, DB::table('diary_tag_preferences')->where('user_id', $owner->id)->count());

        // O esqueleto: a sessão com alunos fica, com as ligações às etiquetas e ao objetivo.
        $this->assertSame(2, DB::table('timetable_activity_session_tags')->count());
        $this->assertSame(1, DB::table('timetable_activity_session_goals')->count());
        // As do sistema nunca mudam.
        $this->assertSame('Treino de leitura', DB::table('diary_tags')->where('code', 'reading_practice')->value('label'));

        $everything = (string) json_encode([DB::table('diary_tags')->get(), DB::table('audit_events')->get()]);
        foreach (['ETIQUETA-QUE-SAI', 'FRASE-QUE-SAI'] as $marker) {
            $this->assertStringNotContainsString($marker, $everything, $marker);
        }
    }

    #[Test]
    public function an_institution_keeps_the_tags_and_the_appraisals_as_they_are(): void
    {
        $this->freezeToday();
        $head = $this->plainUser('Responsável Fictícia');
        $member = $this->plainUser('Membro Que Sai');
        $school = $this->institution($head, [$member]);
        $student = $this->unenrolled($school, 'Aluno da Escola');
        $this->accompany($school, $student, $member, $head);
        $tag = $this->personalTag($school, $member, 'ETIQUETA-DA-ESCOLA');

        $support = $this->support($member, $school);
        $this->join($school, $support, $student);
        $this->saveSession($member, $school, $support, '2026-10-13', 'done', [
            'tags' => [$tag->ulid],
            'participants' => [['student' => $student->ulid, 'appraisal' => 'above_expected']],
        ])->assertSessionHasNoErrors();

        app(AnonymiseClosedAccount::class)->execute($member);

        $this->assertSame('ETIQUETA-DA-ESCOLA', DB::table('diary_tags')->where('id', $tag->id)->value('label'));
        $this->assertSame('above_expected', DB::table('timetable_activity_session_participants')->value('appraisal'));
        $this->assertSame(1, DB::table('timetable_activity_session_tags')->count());
    }
}
