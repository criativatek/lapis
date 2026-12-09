<?php

namespace Tests\Feature\Accompaniment;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\StudentIdentity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * O encerramento de conta e os acompanhamentos (E13, D8): numa conta pessoal o
 * texto e a identificação dos alunos sem inscrição eliminam-se com o resto; numa
 * instituição os acompanhamentos de quem sai terminam e ficam como história da
 * instituição, com a autoria. Nunca se apagam linhas.
 */
class AccompanimentClosureTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    #[Test]
    public function a_personal_account_loses_the_text_and_the_identification_of_students_with_no_class(): void
    {
        $this->freezeToday();
        [$owner, $organization] = $this->personalAccount();
        $class = $this->makeClass($organization, '7.º A', [$owner->id => 'owner']);
        $inClass = $this->enrolled($organization, $class, 'Aluno Fictício da Turma');
        $noClass = $this->unenrolled($organization, 'Nome Fictício Sem Turma');

        $one = $this->accompany($organization, $inClass, $owner, $owner, ['purpose' => 'FINALIDADE-1', 'shared_note' => 'NOTA-1']);
        $two = $this->accompany($organization, $noClass, $owner, $owner, ['purpose' => 'FINALIDADE-2', 'shared_note' => 'NOTA-2']);
        // The one already finished loses its text too.
        $three = $this->accompany($organization, $noClass, $owner, $owner, ['purpose' => 'FINALIDADE-3', 'ended_at' => now(), 'ends_on' => '2026-10-01']);

        $removed = app(AnonymiseClosedAccount::class)->execute($owner);

        $this->assertSame(3, $removed['accompaniment_texts']);
        $this->assertSame(2, $removed['accompaniments_ended']);

        $dump = json_encode(DB::table('accompaniments')->get());
        $this->assertStringNotContainsString('FINALIDADE', (string) $dump);

        // The identities of every student of the account are gone, those with no class included…
        $this->assertSame(0, StudentIdentity::withoutGlobalScope('organization')->where('organization_id', $organization->id)->count());

        // …and nothing was deleted: the rows stay, all finished, with their authorship.
        $rows = Accompaniment::withoutGlobalScope('organization')->orderBy('id')->get();
        $this->assertCount(3, $rows);
        $this->assertTrue($rows->every(fn (Accompaniment $row): bool => $row->ended_at !== null && $row->user_id === $owner->id));
        $this->assertNull($rows->firstWhere('id', $one->id)->purpose);
        $this->assertNull($rows->firstWhere('id', $two->id)->shared_note);
        $this->assertNull($rows->firstWhere('id', $three->id)->purpose);
    }

    #[Test]
    public function the_closure_audit_names_nobody_and_carries_no_text(): void
    {
        $this->freezeToday();
        [$owner, $organization] = $this->personalAccount();
        $student = $this->unenrolled($organization, 'Nome Fictício Auditoria');
        $this->accompany($organization, $student, $owner, $owner, ['purpose' => 'FINALIDADE-NA-AUDITORIA']);

        app(AnonymiseClosedAccount::class)->execute($owner);

        $event = AuditEvent::withoutGlobalScopes()->where('event', 'accompaniment.ended')->sole();
        $this->assertNull($event->causer_id);
        $this->assertSame('account_closed', $event->properties['reason']);
        $this->assertStringNotContainsString('FINALIDADE', (string) json_encode($event->properties).$event->summary);
        $this->assertStringNotContainsString('Nome Fictício', (string) json_encode($event->properties).$event->summary);
    }

    #[Test]
    public function a_members_accompaniments_in_an_institution_end_and_stay_as_institutional_history(): void
    {
        $this->freezeToday();
        $head = $this->plainUser('Responsável Fictícia');
        $leaving = User::factory()->create(['name' => 'Profissional Que Sai']);
        $staying = $this->plainUser('Profissional Que Fica');
        $school = $this->institution($head, [$leaving, $staying]);
        $class = $this->makeClass($school, '9.º C', [$head->id => 'owner']);
        $one = $this->enrolled($school, $class, 'Aluno Fictício Um', number: 1);
        $two = $this->enrolled($school, $class, 'Aluno Fictício Dois', number: 2);

        $mine = $this->accompany($school, $one, $leaving, $head, ['purpose' => 'FINALIDADE-INSTITUCIONAL', 'shared_note' => 'NOTA-INSTITUCIONAL']);
        $theirs = $this->accompany($school, $two, $staying, $head, ['purpose' => 'FINALIDADE-DE-OUTRO']);

        $removed = app(AnonymiseClosedAccount::class)->execute($leaving);

        $this->assertSame(1, $removed['accompaniments_ended']);
        $this->assertSame(0, $removed['accompaniment_texts'], 'A school keeps its history.');

        $fresh = Accompaniment::withoutGlobalScope('organization')->findOrFail($mine->id);
        $this->assertNotNull($fresh->ended_at);
        $this->assertSame($leaving->id, $fresh->user_id);
        $this->assertSame('FINALIDADE-INSTITUCIONAL', $fresh->purpose);

        // Nobody else's changed; and the student identities of the school are untouched.
        $other = Accompaniment::withoutGlobalScope('organization')->findOrFail($theirs->id);
        $this->assertNull($other->ended_at);
        $this->assertSame(2, StudentIdentity::withoutGlobalScope('organization')->where('organization_id', $school->id)->count());
    }

    #[Test]
    public function another_accounts_accompaniments_are_untouched(): void
    {
        $this->freezeToday();
        [$gone, $goneOrganization] = $this->personalAccount('Conta Que Fecha');
        [$kept, $keptOrganization] = $this->personalAccount('Conta Que Fica');
        $a = $this->unenrolled($goneOrganization, 'Aluno Fictício A');
        $b = $this->unenrolled($keptOrganization, 'Aluno Fictício B');
        $this->accompany($goneOrganization, $a, $gone, $gone, ['purpose' => 'DA-CONTA-QUE-FECHA']);
        $survivor = $this->accompany($keptOrganization, $b, $kept, $kept, ['purpose' => 'DA-CONTA-QUE-FICA']);

        app(AnonymiseClosedAccount::class)->execute($gone);

        $fresh = Accompaniment::withoutGlobalScope('organization')->findOrFail($survivor->id);
        $this->assertNull($fresh->ended_at);
        $this->assertSame('DA-CONTA-QUE-FICA', $fresh->purpose);
        $this->assertSame(1, StudentIdentity::withoutGlobalScope('organization')->where('organization_id', $keptOrganization->id)->count());
    }
}
