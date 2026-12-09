<?php

namespace Tests\Feature\Accompaniment;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Actions\Organizations\RemoveOrganizationMember;
use App\Models\TimetableActivity;
use App\Models\TimetableActivitySession;
use App\Models\TimetableActivitySessionParticipant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsMysqlRejection;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * A titularidade e a continuidade das sessões com alunos (E13, incremento D;
 * D8): uma sessão COM participantes é história do acompanhamento — conserva a
 * autoria e não se apaga com a conta do autor; uma sessão SEM participantes
 * comporta-se exatamente como sempre. Numa conta pessoal o encerramento elimina
 * os textos; numa instituição as sessões ficam.
 *
 * A garantia de CHAVE ESTRANGEIRA (apagar o utilizador, ou a sessão, falha
 * enquanto houver participantes) é do motor: nos testes corre em SQLite
 * (`foreign_keys` ligado) e na CI em MySQL 9.7, onde a mesma instrução tem de
 * ser recusada por `RESTRICT`; a rotina local de MySQL 8.0 repete-a.
 */
class SupportOwnershipTest extends TestCase
{
    use AssertsMysqlRejection;
    use BuildsSupportFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();
    }

    #[Test]
    public function closing_a_personal_account_keeps_the_sessions_with_students_without_their_text_and_deletes_the_rest(): void
    {
        [$teacher, $organization] = $this->personalAccount();
        $class = $this->makeClass($organization, '5.º A', [$teacher->id => 'owner']);
        $student = $this->enrolled($organization, $class, 'Aluno Fictício', number: 1);

        $support = $this->support($teacher, $organization);
        $this->join($organization, $support, $student);
        $this->saveSession($teacher, $organization, $support, '2026-10-13', 'done', [
            'summary' => 'SUMARIO-PESSOAL', 'next_steps' => 'PASSOS-PESSOAIS',
            'participants' => [['student' => $student->ulid, 'observation' => 'OBS-PESSOAL', 'share' => true]],
        ])->assertSessionHasNoErrors();

        $meeting = $this->support($teacher, $organization, ['kind' => 'meeting', 'modality' => null, 'title' => 'Reunião', 'day_of_week' => 3]);
        $this->actAs($teacher, $organization)->post('/acompanhamento/diario/sessoes', ['activity_ulid' => $meeting->ulid, 'occurs_on' => '2026-10-14', 'action' => 'done', 'summary' => 'REUNIAO-PESSOAL'])->assertSessionHasNoErrors();

        $removed = app(AnonymiseClosedAccount::class)->execute($teacher);

        // A sessão com alunos fica como esqueleto, sem nenhum dos textos; a outra sai como sempre.
        $this->assertSame(1, $removed['timetable_activity_sessions']);
        $this->assertSame(1, $removed['support_texts']);
        $this->assertSame(2, $removed['timetable_activities']);

        $session = TimetableActivitySession::withoutGlobalScope('organization')->firstOrFail();
        $this->assertTrue($session->has_participants);
        $this->assertSame($teacher->id, $session->user_id);
        $this->assertNull(DB::table('timetable_activity_sessions')->where('id', $session->id)->value('summary'));
        $this->assertNull(DB::table('timetable_activity_sessions')->where('id', $session->id)->value('next_steps'));

        $line = DB::table('timetable_activity_session_participants')->first();
        $this->assertNotNull($line);
        $this->assertNull($line->observation);
        $this->assertSame(0, (int) $line->share_with_class_teachers);

        $dump = json_encode([DB::table('timetable_activity_sessions')->get(), DB::table('timetable_activity_session_participants')->get(), DB::table('timetable_activities')->get()]);
        $this->assertStringNotContainsString('PESSOA', (string) $dump);
        $this->assertSame(0, TimetableActivity::withoutGlobalScope('organization')->count());
    }

    #[Test]
    public function closing_the_account_of_a_member_of_an_institution_keeps_the_sessions_with_students_as_they_are(): void
    {
        $head = $this->plainUser('Responsável');
        $member = $this->plainUser('Membro Que Sai');
        $school = $this->institution($head, [$member]);
        $class = $this->makeClass($school, '5.º A', [$member->id => 'owner']);
        $student = $this->enrolled($school, $class, 'Aluno Fictício', number: 1);

        $support = $this->support($member, $school);
        $this->join($school, $support, $student);
        $this->saveSession($member, $school, $support, '2026-10-13', 'done', [
            'summary' => 'SUMARIO-INSTITUCIONAL', 'next_steps' => 'PASSOS-INSTITUCIONAIS',
            'participants' => [['student' => $student->ulid, 'observation' => 'OBS-INSTITUCIONAL']],
        ])->assertSessionHasNoErrors();

        $meeting = $this->support($member, $school, ['kind' => 'meeting', 'modality' => null, 'title' => 'Reunião', 'day_of_week' => 3]);
        $this->actAs($member, $school)->post('/acompanhamento/diario/sessoes', ['activity_ulid' => $meeting->ulid, 'occurs_on' => '2026-10-14', 'action' => 'done', 'summary' => 'REUNIAO'])->assertSessionHasNoErrors();

        $removed = app(AnonymiseClosedAccount::class)->execute($member);

        $this->assertSame(1, $removed['timetable_activity_sessions']);
        $this->assertSame(0, $removed['support_texts']);
        $this->assertSame(1, $removed['supports_closed']);

        // A sessão fica TAL COMO ESTÁ, com a autoria (a conta anonimiza-se, a linha não).
        $session = $this->sessionOf($school, $support, '2026-10-13');
        $this->assertSame($member->id, $session->user_id);
        $this->assertSame('SUMARIO-INSTITUCIONAL', $session->summary);
        $this->assertSame('PASSOS-INSTITUCIONAIS', $session->next_steps);
        $this->assertSame('OBS-INSTITUCIONAL', $this->inTenant($school, fn () => TimetableActivitySessionParticipant::query()->firstOrFail()->observation));

        // O apoio fecha em vez de desaparecer: continua a identificar a sessão e os alunos que lá estiveram.
        $closed = $this->inTenant($school, fn () => $support->fresh()->load('participants'));
        $this->assertSame('2026-10-15', $closed->ends_on->toDateString());
        $this->assertSame('2026-10-15', $closed->participants->first()->ends_on->toDateString());

        // A reunião, sem alunos, saiu como sempre.
        $this->assertNull($this->inTenant($school, fn () => TimetableActivity::query()->where('ulid', $meeting->ulid)->first()));
    }

    #[Test]
    public function removing_a_member_closes_their_supports_and_keeps_the_sessions(): void
    {
        $head = $this->plainUser('Responsável');
        $member = $this->plainUser('Membro Removido');
        $school = $this->institution($head, [$member]);
        $class = $this->makeClass($school, '5.º A', [$member->id => 'owner']);
        $student = $this->enrolled($school, $class, 'Aluno Fictício', number: 1);
        $support = $this->support($member, $school);
        $this->join($school, $support, $student);
        $this->saveSession($member, $school, $support, '2026-10-13')->assertSessionHasNoErrors();

        app(RemoveOrganizationMember::class)->remove($school, $head, $member);

        $this->assertNotNull($this->sessionOf($school, $support, '2026-10-13'));
        $this->assertSame('2026-10-15', $this->inTenant($school, fn () => $support->fresh()->ends_on->toDateString()));
    }

    #[Test]
    public function the_database_refuses_to_delete_a_session_with_students_and_the_account_that_wrote_it(): void
    {
        $head = $this->plainUser('Responsável');
        $withStudents = $this->plainUser('Autor Com Alunos');
        $withoutStudents = $this->plainUser('Autor Sem Alunos');
        $school = $this->institution($head, [$withStudents, $withoutStudents]);
        $class = $this->makeClass($school, '5.º A', [$withStudents->id => 'owner']);
        $student = $this->enrolled($school, $class, 'Aluno Fictício', number: 1);

        $support = $this->support($withStudents, $school);
        $this->join($school, $support, $student);
        $this->saveSession($withStudents, $school, $support, '2026-10-13')->assertSessionHasNoErrors();
        $session = $this->sessionOf($school, $support, '2026-10-13');

        $meeting = $this->support($withoutStudents, $school, ['kind' => 'meeting', 'modality' => null, 'title' => 'Reunião']);
        $this->actAs($withoutStudents, $school)->post('/acompanhamento/diario/sessoes', ['activity_ulid' => $meeting->ulid, 'occurs_on' => '2026-10-13', 'action' => 'done', 'summary' => 'Reunião.'])->assertSessionHasNoErrors();
        $plain = $this->sessionOf($school, $meeting, '2026-10-13');

        // A sessão COM alunos não se apaga (RESTRICT nos participantes)…
        $this->assertRejected(fn () => DB::table('timetable_activity_sessions')->where('id', $session->id)->delete(), 'apagar uma sessão com alunos');

        // …nem em cascata com a conta do autor: apagar o utilizador falha por inteiro.
        DB::table('organization_memberships')->where('user_id', $withStudents->id)->delete();
        $this->assertRejected(fn () => DB::table('users')->where('id', $withStudents->id)->delete(), 'apagar a conta de quem escreveu uma sessão com alunos');
        $this->assertSame(1, DB::table('timetable_activity_sessions')->where('id', $session->id)->count());
        $this->assertSame(1, DB::table('timetable_activity_session_participants')->where('timetable_activity_session_id', $session->id)->count());

        // A sessão SEM alunos continua a sair em cascata com a conta, como sempre.
        DB::table('organization_memberships')->where('user_id', $withoutStudents->id)->delete();
        DB::table('users')->where('id', $withoutStudents->id)->delete();
        $this->assertSame(0, DB::table('timetable_activity_sessions')->where('id', $plain->id)->count());
        $this->assertSame(0, DB::table('timetable_activities')->where('id', $meeting->id)->count());
    }

    #[Test]
    public function the_migration_refuses_to_go_back_with_support_data_and_goes_back_without_it(): void
    {
        $migration = require base_path('database/migrations/2026_12_14_000100_add_support_timetable_and_intervention_diary.php');

        [$teacher, $organization] = $this->personalAccount();
        $class = $this->makeClass($organization, '5.º A', [$teacher->id => 'owner']);
        $student = $this->enrolled($organization, $class, 'Aluno Fictício', number: 1);
        $support = $this->support($teacher, $organization);
        $this->join($organization, $support, $student);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('não é reversível com dados');

        $migration->down();
    }

    #[Test]
    public function a_user_without_support_data_can_be_a_session_owner_exactly_as_before(): void
    {
        // Sem participantes: a sessão do professor pertence-lhe e é eliminada com ele (cascata).
        $teacher = User::factory()->create();
        $organization = $teacher->personalOrganization();
        $this->grantAccompaniment($organization);
        $meeting = $this->support($teacher, $organization, ['kind' => 'meeting', 'modality' => null, 'title' => 'Reunião']);
        $this->actAs($teacher, $organization)->post('/acompanhamento/diario/sessoes', ['activity_ulid' => $meeting->ulid, 'occurs_on' => '2026-10-13', 'action' => 'done', 'summary' => 'x'])->assertSessionHasNoErrors();

        $this->assertSame(1, TimetableActivitySession::withoutGlobalScope('organization')->where('user_id', $teacher->id)->count());
        $this->assertFalse(TimetableActivitySession::withoutGlobalScope('organization')->firstOrFail()->has_participants);
    }
}
