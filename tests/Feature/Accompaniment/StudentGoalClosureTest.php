<?php

namespace Tests\Feature\Accompaniment;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\AuditEvent;
use App\Models\StudentGoal;
use App\Models\StudentGoalObservation;
use App\Models\TimetableActivitySession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsGoalFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * O encerramento de conta e os objetivos individuais (E13, EE10; D8): numa conta pessoal
 * os textos — descrição, situação inicial, resultado, estratégias, critérios, notas das
 * observações e fundamentos das revisões — eliminam-se e fica o esqueleto; numa
 * instituição ficam como estão, com a autoria. Nunca se apagam linhas, e nenhuma chave
 * RESTRICT faz falhar o encerramento.
 */
class StudentGoalClosureTest extends TestCase
{
    use BuildsGoalFixtures;
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private const MARKERS = ['DESCRICAO-DO-OBJETIVO', 'SITUACAO-INICIAL', 'RESULTADO-PRETENDIDO', 'ESTRATEGIAS-DO-OBJETIVO', 'CRITERIOS-DO-OBJETIVO', 'NOTA-DA-OBSERVACAO', 'FUNDAMENTO-DA-REVISAO'];

    /**
     * Every goal table, decrypted where it can be — what is left must not hold a marker.
     */
    private function everythingLeft(): string
    {
        $goals = StudentGoal::withoutGlobalScope('organization')->get()->map(fn (StudentGoal $goal): array => $goal->only([
            'description', 'initial_situation', 'expected_outcome', 'strategies', 'monitoring_criteria',
        ]));
        $observations = StudentGoalObservation::withoutGlobalScope('organization')->get()->map(fn (StudentGoalObservation $row): ?string => $row->note);

        return (string) json_encode([$goals, $observations, DB::table('student_goal_reviews')->get()]);
    }

    #[Test]
    public function a_personal_account_loses_the_goal_texts_and_keeps_the_skeleton(): void
    {
        $this->freezeToday();
        [$owner, $organization] = $this->personalAccount();
        $student = $this->unenrolled($organization, 'M. N.');
        $accompaniment = $this->accompany($organization, $student, $owner, $owner);
        $goal = $this->goalOn($organization, $accompaniment, attributes: ['share_with_class_teachers' => true, 'indicator_type' => 'frequency', 'indicator_unit' => 'vezes']);
        $this->observationOn($organization, $goal, $owner, ['value' => 3]);
        $this->reviewOn($organization, $goal, $owner);

        // An observation pointing at a session with no participants, which the closure deletes:
        // the reference goes, the observation stays (the key is RESTRICT).
        $meeting = $this->support($owner, $organization, ['kind' => 'meeting', 'modality' => null, 'title' => 'Reunião']);
        $session = $this->inTenant($organization, function () use ($owner, $meeting): TimetableActivitySession {
            $session = new TimetableActivitySession;
            $session->forceFill([
                'user_id' => $owner->id, 'timetable_activity_id' => $meeting->id, 'activity_kind' => 'meeting',
                'activity_title' => 'Reunião', 'occurs_on' => '2026-10-13', 'starts_at' => '10:00', 'ends_at' => '10:45',
                'status' => 'done', 'has_participants' => false,
            ])->save();

            return $session;
        });
        $linked = $this->observationOn($organization, $goal, $owner, ['timetable_activity_session_id' => $session->id]);

        $removed = app(AnonymiseClosedAccount::class)->execute($owner);

        $this->assertSame(1, $removed['goal_texts']);

        $left = $this->everythingLeft();
        foreach (self::MARKERS as $marker) {
            $this->assertStringNotContainsString($marker, $left, $marker);
        }

        $fresh = StudentGoal::withoutGlobalScope('organization')->findOrFail($goal->id);
        $this->assertNull($fresh->description);
        $this->assertFalse($fresh->share_with_class_teachers);
        $this->assertNull($fresh->indicator_unit);
        $this->assertSame('reading', $fresh->area?->value);
        $this->assertSame((int) $owner->id, (int) $fresh->created_by);
        $this->assertSame(2, StudentGoalObservation::withoutGlobalScope('organization')->where('student_goal_id', $goal->id)->count());
        $this->assertSame('3.00', StudentGoalObservation::withoutGlobalScope('organization')->whereKeyNot($linked->id)->where('student_goal_id', $goal->id)->value('value'));
        $this->assertNull(StudentGoalObservation::withoutGlobalScope('organization')->findOrFail($linked->id)->timetable_activity_session_id);
        $this->assertSame(1, DB::table('student_goal_reviews')->count());
    }

    #[Test]
    public function in_an_institution_the_goals_stay_as_they_are_with_their_author(): void
    {
        $this->freezeToday();
        $head = $this->plainUser('Responsável Fictícia');
        $leaving = User::factory()->create(['name' => 'Profissional Que Sai']);
        $school = $this->institution($head, [$leaving]);
        $student = $this->unenrolled($school, 'O. P.');
        $accompaniment = $this->accompany($school, $student, $leaving, $head);
        $goal = $this->goalOn($school, $accompaniment);
        $this->observationOn($school, $goal, $leaving);

        $removed = app(AnonymiseClosedAccount::class)->execute($leaving);

        $this->assertSame(0, $removed['goal_texts'] ?? 0, 'A school keeps its history.');
        $fresh = StudentGoal::withoutGlobalScope('organization')->findOrFail($goal->id);
        $this->assertSame('DESCRICAO-DO-OBJETIVO', $fresh->description);
        $this->assertSame((int) $leaving->id, (int) $fresh->created_by);
        $this->assertSame('NOTA-DA-OBSERVACAO', StudentGoalObservation::withoutGlobalScope('organization')->sole()->note);
    }

    #[Test]
    public function the_closure_audit_carries_counts_and_no_text(): void
    {
        $this->freezeToday();
        [$owner, $organization] = $this->personalAccount();
        $student = $this->unenrolled($organization, 'Q. R.');
        $this->goalOn($organization, $this->accompany($organization, $student, $owner, $owner));

        app(AnonymiseClosedAccount::class)->execute($owner);

        $all = (string) json_encode(AuditEvent::withoutGlobalScopes()->get()->toArray(), JSON_UNESCAPED_UNICODE);
        foreach (self::MARKERS as $marker) {
            $this->assertStringNotContainsString($marker, $all, $marker);
        }
    }
}
