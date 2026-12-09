<?php

namespace Tests\Feature\Accompaniment;

use App\Actions\Timetable\CloseMemberSupports;
use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\User;
use App\Services\Accompaniment\SupportStudentSlice;
use App\Support\Accompaniment\StartMoveGuard;
use App\Support\Accompaniment\SupportStartGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * O RELÓGIO DA ORGANIZAÇÃO e o guarda do início (E13, incremento D).
 *
 * «Hoje» é o dia LOCAL da organização (`Organization::today()`), nunca o do servidor: aqui
 * uma organização em São Paulo (UTC−3), onde a meia-noite local cai às 03:00 UTC. O relógio
 * fixa-se ANTES de criar dados.
 */
class SupportClockAndGuardTest extends TestCase
{
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private const ZONE = 'America/Sao_Paulo';

    private function at(string $utc): void
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
    }

    /**
     * @return array{User, Organization}
     */
    private function paulista(): array
    {
        $this->at('2026-10-15 02:30:00'); // 23:30 de 14/10 em São Paulo
        [$user, $organization] = $this->personalAccount('Professora de São Paulo');
        $organization->forceFill(['timezone' => self::ZONE])->save();

        return [$user, $organization->fresh()];
    }

    #[Test]
    public function the_slice_of_who_accompanies_ends_exactly_at_the_organizations_midnight(): void
    {
        [$user, $organization] = $this->paulista();
        $student = $this->unenrolled($organization, 'Aluno Fictício');
        $this->accompany($organization, $student, $user, $user, ['starts_on' => '2026-10-01', 'ends_on' => '2026-10-14']);

        // 23:30 locais de 14/10: o último dia — ainda lê.
        $this->actAs($user, $organization)->get("/acompanhamento/alunos/{$student->ulid}")->assertOk();

        // Meia-noite local (03:00 UTC): já é 15/10.
        $this->at('2026-10-15 03:00:00');
        $this->actAs($user, $organization)->get("/acompanhamento/alunos/{$student->ulid}")->assertNotFound();
    }

    #[Test]
    public function an_accompaniment_starting_tomorrow_locally_opens_exactly_at_the_organizations_midnight(): void
    {
        [$user, $organization] = $this->paulista();
        $student = $this->unenrolled($organization, 'Aluno Fictício');
        $this->accompany($organization, $student, $user, $user, ['starts_on' => '2026-10-15']);

        $this->actAs($user, $organization)->get("/acompanhamento/alunos/{$student->ulid}")->assertNotFound();

        $this->at('2026-10-15 03:00:00');
        $this->actAs($user, $organization)->get("/acompanhamento/alunos/{$student->ulid}")->assertOk();
    }

    #[Test]
    public function a_participant_who_leaves_today_is_still_in_todays_session_and_the_support_listing(): void
    {
        [$user, $organization] = $this->paulista();
        $student = $this->unenrolled($organization, 'Aluno Fictício');
        $this->accompany($organization, $student, $user, $user, ['starts_on' => '2026-09-01']);
        // Quarta-feira 14/10 local; o aluno sai nesse dia (inclusivo).
        $support = $this->support($user, $organization, ['day_of_week' => 3]);
        $this->join($organization, $support, $student, '2026-09-14', '2026-10-14');

        $slice = fn (): array => app(SupportStudentSlice::class)->planned($student, $user);
        $this->assertCount(1, $this->inTenant($organization, $slice));

        $this->saveSession($user, $organization, $support, '2026-10-14')->assertSessionHasNoErrors();
        $this->assertSame(1, $this->inTenant($organization, fn () => $this->sessionOf($organization, $support, '2026-10-14')->participants()->count()));

        // Já é 15/10 local: saiu.
        $this->at('2026-10-15 03:00:00');
        $this->assertCount(0, $this->inTenant($organization, $slice));
    }

    #[Test]
    public function the_diary_today_is_the_organizations_day(): void
    {
        [$user, $organization] = $this->paulista();
        $support = $this->support($user, $organization, ['day_of_week' => 3]);

        $this->actAs($user, $organization)->get('/acompanhamento/diario')->assertInertia(fn ($page) => $page
            ->where('todayDate', '2026-10-14')->has('today', 1));

        $this->at('2026-10-15 03:00:00');
        $this->actAs($user, $organization)->get('/acompanhamento/diario')->assertInertia(fn ($page) => $page
            ->where('todayDate', '2026-10-15')->has('today', 0));
        $this->assertNotNull($support);
    }

    #[Test]
    public function closing_a_leavers_supports_ends_them_on_the_local_day(): void
    {
        [$user, $organization] = $this->paulista();
        $student = $this->unenrolled($organization, 'Aluno Fictício');
        $support = $this->support($user, $organization, ['day_of_week' => 3]);
        $this->join($organization, $support, $student);

        app(CloseMemberSupports::class)->forMember($user, $organization->id);

        // 02:30 UTC de 15/10 é ainda 14/10 em São Paulo.
        $this->assertSame('2026-10-14', $this->inTenant($organization, fn () => $support->fresh()->ends_on->toDateString()));
    }

    #[Test]
    public function the_start_cannot_move_after_a_session_where_the_student_was_recorded_under_this_professional(): void
    {
        $this->freezeToday();
        $head = $this->plainUser('Responsável');
        $professional = $this->plainUser('Profissional');
        $school = $this->institution($head, [$professional]);
        $class = $this->makeClass($school, '7.º A', [$professional->id => 'owner']);
        $student = $this->enrolled($school, $class, 'Aluno Fictício', number: 1);
        $accompaniment = $this->accompany($school, $student, $professional, $head, ['starts_on' => '2026-09-14']);
        $support = $this->support($professional, $school);
        $this->join($school, $support, $student);
        $this->saveSession($professional, $school, $support, '2026-10-06')->assertSessionHasNoErrors();

        $terms = fn (string $start) => $this->actAs($head, $school)->put("/acompanhamento/{$accompaniment->ulid}/condicoes", [
            'responsibility' => 'direct_support', 'starts_on' => $start, 'ends_on' => null,
        ]);

        // Depois de 06/10: recusado, com frase fixa e sem nomes.
        $terms('2026-10-10')->assertSessionHasErrors('starts_on');
        $this->assertStringNotContainsString('Aluno Fictício', (string) session('errors')->first('starts_on'));
        $this->assertSame('2026-09-14', $this->inTenant($school, fn () => $accompaniment->fresh()->starts_on->toDateString()));

        // Até à data da sessão (ou antes), passa; outro profissional não conta.
        $terms('2026-10-06')->assertSessionHasNoErrors();
        $this->assertInstanceOf(Accompaniment::class, $accompaniment);
    }

    #[Test]
    public function the_registry_is_idempotent_and_does_not_grow_across_boots(): void
    {
        $count = fn (): int => count((new \ReflectionClass(StartMoveGuard::class))->getStaticPropertyValue('checks'));

        $before = $count();
        SupportStartGuard::register();
        SupportStartGuard::register();

        $this->assertSame($before, $count());
        $this->assertSame(1, $before);
    }
}
