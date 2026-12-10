<?php

namespace Tests\Feature\Accompaniment;

use App\Models\AcademicCalendarException;
use App\Models\AcademicCalendarExceptionType;
use App\Models\AcademicYear;
use App\Models\AccompanimentResponsibility;
use App\Models\CalendarEvent;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * A «Visão geral» da área Acompanhamento (E13, incremento E; EE02, EE18): cada
 * secção, por papel, e o que nunca pode acontecer — um apoio duas vezes, um aluno
 * sem relação, uma ação que acabe numa recusa, o número de consultas a crescer
 * com os alunos. O relógio fixa-se ANTES dos dados: quinta-feira, 15/10/2026,
 * 10:00 em Lisboa. Os apoios deste ficheiro começam em 15/10 salvo indicação
 * em contrário, para as ocorrências passadas não serem inventadas pela vigência.
 */
class AccompanimentOverviewTest extends TestCase
{
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        [$this->teacher, $this->organization] = $this->personalAccount('Professora do Apoio');
    }

    private function overview(User $user, Organization $organization): TestResponse
    {
        return $this->actAs($user, $organization)->get('/acompanhamento');
    }

    /**
     * @return array<string, mixed>
     */
    private function props(TestResponse $response): array
    {
        return AssertableInertia::fromTestResponse($response)->toArray()['props'];
    }

    /**
     * @return array<string, mixed>
     */
    private function mine(): array
    {
        return $this->props($this->overview($this->teacher, $this->organization)->assertOk());
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    private function titles(array $rows): array
    {
        return array_values(array_map(fn (array $row): string => $row['title'].' '.$row['occurs_on'].' '.$row['start_time'], $rows));
    }

    /** Um apoio de quinta-feira (dia 4), a partir de hoje. */
    private function thursdaySupport(string $title, string $from, string $to, array $extra = []): mixed
    {
        return $this->support($this->teacher, $this->organization, $extra + [
            'title' => $title, 'day_of_week' => 4, 'starts_at' => $from, 'ends_at' => $to, 'starts_on' => '2026-10-15',
        ]);
    }

    // --- 1. Alunos acompanhados -------------------------------------------------

    #[Test]
    public function the_accompanied_students_are_listed_by_identification_and_responsibility_with_a_link_and_no_ranking(): void
    {
        $zeca = $this->unenrolled($this->organization, 'Zeca Fictício');
        $ana = $this->unenrolled($this->organization, 'Ana Fictícia');
        $this->accompany($this->organization, $zeca, $this->teacher, $this->teacher, ['responsibility' => AccompanimentResponsibility::Tutoring]);
        $this->accompany($this->organization, $ana, $this->teacher, $this->teacher);

        $response = $this->overview($this->teacher, $this->organization);
        $props = $this->props($response);

        $response->assertInertia(fn ($page) => $page->component('accompaniment/Overview'));
        $this->assertTrue($props['hasWork']);
        // Ordem alfabética da identificação — nunca por volume de registos.
        $this->assertSame(['Ana Fictícia', 'Zeca Fictício'], array_column($props['accompanied'], 'identification'));
        $this->assertSame(['Apoio direto', 'Tutoria'], array_column($props['accompanied'], 'responsibility_label'));
        $this->assertStringContainsString('/acompanhamento/alunos/'.$ana->ulid, $props['accompanied'][0]['href']);

        $json = $this->propsJson($response);
        foreach (['score', 'ranking', 'rank', 'most', 'least', 'total_records'] as $forbidden) {
            $this->assertStringNotContainsString('"'.$forbidden.'"', $json);
        }
    }

    #[Test]
    public function the_identification_is_the_one_each_user_chose(): void
    {
        $student = $this->unenrolled($this->organization);
        $this->accompany($this->organization, $student, $this->teacher, $this->teacher);

        $label = $this->mine()['accompanied'][0]['identification'];

        // Sem identidade, só o pseudónimo: nunca um nome inventado.
        $this->assertSame($student->identificationLabel(), $label);
        $this->assertNotSame('', $label);
    }

    // --- 2 e 3. Apoios de hoje e por registar: cada apoio uma só vez ------------

    #[Test]
    public function a_support_appears_exactly_once_across_today_pending_and_upcoming(): void
    {
        $student = $this->unenrolled($this->organization, 'Aluno Fictício Hoje');
        $this->accompany($this->organization, $student, $this->teacher, $this->teacher);

        $ended = $this->thursdaySupport('Apoio das 8', '08:00', '08:45');
        $running = $this->thursdaySupport('Apoio das 10', '09:30', '10:30');
        $later = $this->thursdaySupport('Apoio das 14', '14:00', '14:45');
        foreach ([$ended, $running, $later] as $activity) {
            $this->join($this->organization, $activity, $student);
        }

        $props = $this->mine();

        // Hoje: o que ainda não pede registo (a decorrer, por começar), com o estado.
        $this->assertSame(['Apoio das 10 2026-10-15 09:30', 'Apoio das 14 2026-10-15 14:00'], $this->titles($props['todaySupports']));
        $this->assertSame(['current', 'upcoming'], array_column($props['todaySupports'], 'state'));
        // Por registar: o de hoje que já terminou, mais cedo.
        $this->assertSame(['Apoio das 8 2026-10-15 08:00'], $this->titles($props['pendingSupports']));
        // Próximas: só a semana seguinte (22/10 está a 7 dias).
        $this->assertSame(
            ['Apoio das 8 2026-10-22 08:00', 'Apoio das 10 2026-10-22 09:30', 'Apoio das 14 2026-10-22 14:00'],
            $this->titles($props['upcomingSupports']),
        );

        $keys = array_merge(
            array_column($props['todaySupports'], 'key'),
            array_column($props['pendingSupports'], 'key'),
            array_column($props['upcomingSupports'], 'key'),
        );
        $this->assertSame($keys, array_values(array_unique($keys)), 'cada apoio aparece uma só vez');
    }

    #[Test]
    public function a_todays_support_carries_time_modality_location_participants_and_state(): void
    {
        $student = $this->unenrolled($this->organization, 'Aluno Fictício Hoje');
        $this->accompany($this->organization, $student, $this->teacher, $this->teacher);
        $activity = $this->thursdaySupport('Apoio Tutorial', '14:00', '14:45', ['location' => 'Sala 12']);
        $this->join($this->organization, $activity, $student);

        $row = $this->mine()['todaySupports'][0];

        $this->assertSame('14:00', $row['start_time']);
        $this->assertSame('Apoio em grupo', $row['modality_label']);
        $this->assertSame('Sala 12', $row['location']);
        $this->assertSame('Aluno Fictício Hoje', $row['participants'][0]['identification']);
        $this->assertSame('upcoming', $row['state']);
        $this->assertSame('Por realizar', $row['presentation_label']);
    }

    #[Test]
    public function confirming_a_support_from_the_overview_is_one_request_and_it_leaves_the_pending_list(): void
    {
        $student = $this->unenrolled($this->organization, 'Aluno Fictício');
        $this->accompany($this->organization, $student, $this->teacher, $this->teacher);
        $activity = $this->thursdaySupport('Apoio das 8', '08:00', '08:45');
        $this->join($this->organization, $activity, $student);

        $this->assertCount(1, $this->mine()['pendingSupports']);

        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-15', 'done')->assertSessionHasNoErrors();

        $props = $this->mine();
        $this->assertSame([], $props['pendingSupports']);
        $this->assertSame(['done'], array_column($props['todaySupports'], 'state'), 'agora registada, é só do dia');
        $this->assertSame('Realizada', $props['todaySupports'][0]['presentation_label']);
    }

    #[Test]
    public function pending_sessions_are_oldest_first_and_bounded_to_fourteen_days(): void
    {
        $this->support($this->teacher, $this->organization, ['title' => 'Apoio Tutorial', 'day_of_week' => 2, 'starts_on' => '2026-09-14']);

        $pending = $this->mine()['pendingSupports'];

        // Terças em 15/10: 13/10 e 06/10 estão na janela (desde 01/10); 29/09 e 22/09 não.
        $this->assertSame(['2026-10-06', '2026-10-13'], array_column($pending, 'occurs_on'));
    }

    #[Test]
    public function the_current_academic_year_also_bounds_the_pending_window(): void
    {
        $this->inTenant($this->organization, fn () => AcademicYear::factory()->recycle($this->organization)->create([
            'label' => '2026/2027', 'starts_on' => '2026-10-08', 'ends_on' => '2027-06-30',
        ]));
        $this->support($this->teacher, $this->organization, ['title' => 'Apoio Tutorial', 'day_of_week' => 2, 'starts_on' => '2026-09-14']);

        $this->assertSame(['2026-10-13'], array_column($this->mine()['pendingSupports'], 'occurs_on'));
    }

    #[Test]
    public function a_non_teaching_day_is_neither_pending_nor_upcoming(): void
    {
        $year = $this->inTenant($this->organization, fn () => AcademicYear::factory()->recycle($this->organization)->create([
            'label' => '2026/2027', 'starts_on' => '2026-09-14', 'ends_on' => '2027-06-30',
        ]));
        foreach (['2026-10-13', '2026-10-20'] as $day) {
            $this->inTenant($this->organization, fn () => AcademicCalendarException::factory()->recycle($this->organization)->create([
                'academic_year_id' => $year->id,
                'type' => AcademicCalendarExceptionType::NonTeachingDay,
                'title' => 'Dia sem aulas',
                'starts_on' => $day,
                'ends_on' => $day,
            ]));
        }
        $this->support($this->teacher, $this->organization, ['title' => 'Apoio Tutorial', 'day_of_week' => 2, 'starts_on' => '2026-10-01']);

        $props = $this->mine();

        $this->assertSame(['2026-10-06'], array_column($props['pendingSupports'], 'occurs_on'));
        $this->assertSame([], $props['upcomingSupports'], '20/10 é não letivo e 27/10 está fora dos 7 dias');
    }

    #[Test]
    public function cancelled_and_rescheduled_sessions_are_not_upcoming_but_the_new_date_is(): void
    {
        $student = $this->unenrolled($this->organization, 'Aluno Fictício');
        $this->accompany($this->organization, $student, $this->teacher, $this->teacher);
        $activity = $this->support($this->teacher, $this->organization, ['title' => 'Apoio Tutorial', 'day_of_week' => 2, 'starts_on' => '2026-10-15']);
        $this->join($this->organization, $activity, $student);

        // 20/10 não se realiza e é reagendada para 21/10, às 14:00.
        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-20', 'not_held', [
            'not_held_reason' => 'teacher_absent',
            'reschedule' => ['date' => '2026-10-21', 'starts_at' => '14:00', 'ends_at' => '14:45'],
        ])->assertSessionHasNoErrors();

        $upcoming = $this->mine()['upcomingSupports'];

        $this->assertSame(['2026-10-21'], array_column($upcoming, 'occurs_on'));
        $this->assertSame('14:00', $upcoming[0]['start_time']);

        // Cancelada sem reagendar: simplesmente já não está nas próximas.
        $this->saveSession($this->teacher, $this->organization, $activity, '2026-10-21', 'not_held', ['not_held_reason' => 'teacher_absent'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->mine()['upcomingSupports']);
    }

    // --- 5. Medidas a rever -----------------------------------------------------

    #[Test]
    public function a_measure_to_review_is_actionable_only_where_the_viewer_teaches_the_class(): void
    {
        $this->subscribeOrganizationTo($this->organization, 'pro');
        $other = $this->plainUser('Colega Titular');
        $this->organization->members()->attach($other->id, ['joined_at' => now()]);

        $mine = $this->makeClass($this->organization, '5.º A', [$this->teacher->id => 'owner']);
        $theirs = $this->makeClass($this->organization, '6.º B', [$other->id => 'owner']);
        $studentOne = $this->enrolled($this->organization, $mine, 'Aluno Fictício Um', number: 1);
        $studentTwo = $this->enrolled($this->organization, $theirs, 'Aluno Fictício Dois', number: 1);
        $this->accompany($this->organization, $studentOne, $this->teacher, $this->teacher);
        $this->accompany($this->organization, $studentTwo, $this->teacher, $this->teacher);
        $this->measureFor($this->organization, $mine, $studentOne, $this->teacher, ['review_on' => '2026-10-10']);
        $this->measureFor($this->organization, $theirs, $studentTwo, $other, ['review_on' => '2026-10-12']);
        // Não vencida: não aparece.
        $this->measureFor($this->organization, $mine, $studentOne, $this->teacher, ['review_on' => '2026-11-30']);

        $rows = collect($this->mine()['measuresToReview'])->keyBy('identification');

        $this->assertCount(2, $rows);
        $this->assertTrue($rows['Aluno Fictício Um']['actionable']);
        $this->assertStringContainsString('needs_review=1', $rows['Aluno Fictício Um']['href']);
        // Da turma de outro: informação, sem ação (nunca um destino que acabe numa recusa).
        $this->assertFalse($rows['Aluno Fictício Dois']['actionable']);
        $this->assertNull($rows['Aluno Fictício Dois']['href']);
        $this->assertSame('review_due', $rows['Aluno Fictício Dois']['reason']);
        // Designação e turma, nunca o texto escrito pelo outro professor.
        $json = json_encode($rows->all(), JSON_UNESCAPED_UNICODE);
        foreach (['TITULO-LIVRE-DA-MEDIDA', 'DESCRICAO-LIVRE-DA-MEDIDA', 'OBJETIVO-LIVRE-DA-MEDIDA', 'MOTIVO-LIVRE-DA-MEDIDA'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $json);
        }
    }

    #[Test]
    public function an_ended_validity_without_a_review_asks_for_one(): void
    {
        $this->subscribeOrganizationTo($this->organization, 'pro');
        $class = $this->makeClass($this->organization, '5.º A', [$this->teacher->id => 'owner']);
        $student = $this->enrolled($this->organization, $class, 'Aluno Fictício Um', number: 1);
        $this->accompany($this->organization, $student, $this->teacher, $this->teacher);
        $this->measureFor($this->organization, $class, $student, $this->teacher, ['expected_end_on' => '2026-10-01']);

        $row = $this->mine()['measuresToReview'][0];

        $this->assertSame('validity_ended', $row['reason']);
        $this->assertSame('2026-10-01', $row['due_on']);
    }

    #[Test]
    public function without_the_measures_module_a_measure_to_review_is_information_only(): void
    {
        $this->subscribeOrganizationTo($this->organization, 'pro');
        $class = $this->makeClass($this->organization, '5.º A', [$this->teacher->id => 'owner']);
        $student = $this->enrolled($this->organization, $class, 'Aluno Fictício Um', number: 1);
        $this->accompany($this->organization, $student, $this->teacher, $this->teacher);
        $this->measureFor($this->organization, $class, $student, $this->teacher, ['review_on' => '2026-10-10']);
        // O módulo das medidas bloqueado à organização: a ligação nunca se oferece.
        OrganizationModuleOverride::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->organization->getKey(), 'module_id' => Module::where('key', 'interventions')->firstOrFail()->getKey()],
            ['enabled' => false, 'reason' => 'Teste de bloqueio.'],
        );
        app(Entitlements::class)->flush();

        $row = $this->mine()['measuresToReview'][0] ?? null;

        $this->assertNotNull($row);
        $this->assertFalse($row['actionable']);
        $this->assertNull($row['href']);
    }

    // --- 6. Prazos e pendências -------------------------------------------------

    #[Test]
    public function accompaniments_ending_within_thirty_days_are_listed_and_the_others_are_not(): void
    {
        $soon = $this->unenrolled($this->organization, 'Aluno Termina Breve');
        $far = $this->unenrolled($this->organization, 'Aluno Termina Longe');
        $open = $this->unenrolled($this->organization, 'Aluno Sem Fim');
        $this->accompany($this->organization, $soon, $this->teacher, $this->teacher, ['ends_on' => '2026-11-10']);
        $this->accompany($this->organization, $far, $this->teacher, $this->teacher, ['ends_on' => '2026-12-31']);
        $this->accompany($this->organization, $open, $this->teacher, $this->teacher);

        $ending = $this->mine()['deadlines']['ending'];

        $this->assertSame(['Aluno Termina Breve'], array_column($ending, 'identification'));
        $this->assertSame('2026-11-10', $ending[0]['ends_on']);
        $this->assertSame(26, $ending[0]['days_left']);
    }

    #[Test]
    public function a_direct_support_accompaniment_without_any_scheduled_support_is_flagged_once_a_support_is_set(): void
    {
        $alone = $this->unenrolled($this->organization, 'Aluno Sem Apoio');
        $served = $this->unenrolled($this->organization, 'Aluno Com Apoio');
        $tutored = $this->unenrolled($this->organization, 'Aluno Em Tutoria');
        $this->accompany($this->organization, $alone, $this->teacher, $this->teacher);
        $this->accompany($this->organization, $served, $this->teacher, $this->teacher);
        $this->accompany($this->organization, $tutored, $this->teacher, $this->teacher, ['responsibility' => AccompanimentResponsibility::Tutoring]);
        $this->join($this->organization, $this->thursdaySupport('Apoio', '14:00', '14:45'), $served);

        $this->assertSame(['Aluno Sem Apoio'], array_column($this->mine()['deadlines']['withoutSupport'], 'identification'));
    }

    #[Test]
    public function only_the_responsibilities_that_imply_support_sessions_are_flagged_without_support(): void
    {
        // Um aluno por responsabilidade, nenhum com apoio marcado: só o apoio direto e a
        // coadjuvação em sala implicam sessões (decisão de 2026-12-09).
        foreach (AccompanimentResponsibility::cases() as $responsibility) {
            $student = $this->unenrolled($this->organization, 'Aluno '.$responsibility->label());
            $this->accompany($this->organization, $student, $this->teacher, $this->teacher, ['responsibility' => $responsibility]);
        }

        $flagged = array_column($this->mine()['deadlines']['withoutSupport'], 'identification');
        sort($flagged);

        $this->assertSame(['Aluno Apoio direto', 'Aluno Coadjuvação em sala'], $flagged);
    }

    #[Test]
    public function the_responsibility_mapping_of_support_sessions_is_explicit(): void
    {
        $this->assertSame(
            [
                'direct_support' => true,
                'co_teaching' => true,
                'tutoring' => false,
                'class_direction' => false,
                'plan_coordination' => false,
                'consultation' => false,
            ],
            collect(AccompanimentResponsibility::cases())
                ->mapWithKeys(fn (AccompanimentResponsibility $case): array => [$case->value => $case->involvesSupportSessions()])
                ->all(),
        );
    }

    #[Test]
    public function only_my_personal_calendar_events_of_the_next_days_appear(): void
    {
        $this->subscribeOrganizationTo($this->organization, 'pro');
        $this->thursdaySupport('Apoio', '14:00', '14:45');
        $stranger = User::factory()->create();

        $this->inTenant($this->organization, function () use ($stranger): void {
            CalendarEvent::create(['user_id' => $this->teacher->id, 'type' => 'other', 'title' => 'Reunião pessoal', 'starts_on' => '2026-10-19', 'ends_on' => '2026-10-19']);
            CalendarEvent::create(['user_id' => $this->teacher->id, 'type' => 'other', 'title' => 'Muito longe', 'starts_on' => '2026-12-19', 'ends_on' => '2026-12-19']);
            CalendarEvent::create(['user_id' => $stranger->id, 'type' => 'other', 'title' => 'Evento de outro', 'starts_on' => '2026-10-19', 'ends_on' => '2026-10-19']);
        });

        $events = $this->mine()['deadlines']['events'];

        $this->assertSame(['Reunião pessoal'], array_column($events, 'title'));
    }

    // --- Quem vê o quê ----------------------------------------------------------

    #[Test]
    public function the_author_of_supports_sees_them_without_any_accompaniment(): void
    {
        $this->thursdaySupport('Apoio das 14', '14:00', '14:45');

        $props = $this->mine();

        $this->assertTrue($props['hasWork']);
        $this->assertSame([], $props['accompanied']);
        $this->assertCount(1, $props['todaySupports']);
    }

    #[Test]
    public function a_class_teacher_without_accompaniments_gets_the_empty_state_and_no_content(): void
    {
        $class = $this->makeClass($this->organization, '5.º A', [$this->teacher->id => 'owner']);
        $this->enrolled($this->organization, $class, 'Aluno Fictício Um', number: 1);

        $response = $this->overview($this->teacher, $this->organization)->assertOk();
        $props = $this->props($response);

        $this->assertFalse($props['hasWork']);
        $this->assertNull($props['management']);
        $this->assertSame([], $props['accompanied']);
        $this->assertSame([], $props['todaySupports']);
        $this->assertSame([], $props['measuresToReview']);
        $this->assertStringNotContainsString('Aluno Fictício Um', $this->propsJson($response));
        $this->assertTrue($props['canCreate'], 'numa conta pessoal pode começar um acompanhamento');
    }

    #[Test]
    public function the_responsible_who_accompanies_nobody_sees_only_what_they_manage(): void
    {
        $head = $this->plainUser('Responsável Fictícia');
        $professional = $this->plainUser('Profissional de Apoio');
        $school = $this->institution($head, [$professional]);
        $student = $this->unenrolled($school, 'Aluno Atribuído');
        $this->accompany($school, $student, $professional, $head, ['purpose' => 'FINALIDADE-DO-PROFISSIONAL', 'ends_on' => '2026-11-01']);
        $this->accompany($school, $this->unenrolled($school, 'Outro Aluno'), $professional, $head);

        $response = $this->overview($head, $school)->assertOk();
        $props = $this->props($response);

        $this->assertFalse($props['hasWork']);
        $this->assertSame(['current' => 2, 'ending_soon' => 1, 'href' => route('accompaniment.organization')], $props['management']);
        $this->assertSame([], $props['accompanied']);
        $this->assertSame([], $props['deadlines']['ending']);
        $json = $this->propsJson($response);
        foreach (['Aluno Atribuído', 'Outro Aluno', 'FINALIDADE-DO-PROFISSIONAL'] as $content) {
            $this->assertStringNotContainsString($content, $json);
        }

        // E o profissional, que acompanha, não vê a gestão.
        $mine = $this->props($this->overview($professional, $school)->assertOk());
        $this->assertNull($mine['management']);
        $this->assertCount(2, $mine['accompanied']);
    }

    #[Test]
    public function an_unrelated_member_sees_nothing_of_another_professionals_students(): void
    {
        $head = $this->plainUser('Responsável Fictícia');
        $professional = $this->plainUser('Profissional de Apoio');
        $unrelated = $this->plainUser('Colega Sem Relação');
        $school = $this->institution($head, [$professional, $unrelated]);
        $student = $this->unenrolled($school, 'Aluno Alheio');
        $this->accompany($school, $student, $professional, $head);
        $activity = $this->support($professional, $school, ['title' => 'Apoio Alheio', 'day_of_week' => 4, 'starts_at' => '14:00', 'ends_at' => '14:45', 'starts_on' => '2026-10-15']);
        $this->join($school, $activity, $student);

        $response = $this->overview($unrelated, $school)->assertOk();

        $this->assertFalse($this->props($response)['hasWork']);
        $json = $this->propsJson($response);
        $this->assertStringNotContainsString('Aluno Alheio', $json);
        $this->assertStringNotContainsString('Apoio Alheio', $json);
    }

    #[Test]
    public function another_organizations_data_never_reaches_the_overview(): void
    {
        [$foreigner, $foreign] = $this->personalAccount('Profissional de Fora');
        $student = $this->unenrolled($foreign, 'Aluno De Fora');
        $this->accompany($foreign, $student, $foreigner, $foreigner);
        $activity = $this->support($foreigner, $foreign, ['title' => 'Apoio De Fora', 'day_of_week' => 4, 'starts_at' => '14:00', 'ends_at' => '14:45', 'starts_on' => '2026-10-15']);
        $this->join($foreign, $activity, $student);

        // A nossa professora, na sua organização: nada de fora.
        $response = $this->overview($this->teacher, $this->organization)->assertOk();
        $this->assertFalse($this->props($response)['hasWork']);
        $this->assertStringNotContainsString('Aluno De Fora', $this->propsJson($response));

        // E a de fora vê o que é seu.
        $theirs = $this->props($this->overview($foreigner, $foreign)->assertOk());
        $this->assertSame(['Aluno De Fora'], array_column($theirs['accompanied'], 'identification'));
    }

    #[Test]
    public function ending_an_accompaniment_removes_the_student_from_every_section_on_the_next_request(): void
    {
        $this->subscribeOrganizationTo($this->organization, 'pro');
        $class = $this->makeClass($this->organization, '5.º A', [$this->teacher->id => 'owner']);
        $student = $this->enrolled($this->organization, $class, 'Aluno Revogado', number: 1);
        $accompaniment = $this->accompany($this->organization, $student, $this->teacher, $this->teacher, ['ends_on' => '2026-11-01']);
        $this->measureFor($this->organization, $class, $student, $this->teacher, ['review_on' => '2026-10-10']);

        $before = $this->props($this->overview($this->teacher, $this->organization));
        $this->assertCount(1, $before['accompanied']);
        $this->assertCount(1, $before['measuresToReview']);
        $this->assertCount(1, $before['deadlines']['ending']);
        $this->assertCount(1, $before['deadlines']['withoutSupport']);

        $this->actAs($this->teacher, $this->organization)->post("/acompanhamento/{$accompaniment->ulid}/terminar")->assertRedirect();

        $response = $this->overview($this->teacher, $this->organization)->assertOk();
        $after = $this->props($response);
        $this->assertSame([], $after['accompanied']);
        $this->assertSame([], $after['measuresToReview']);
        $this->assertSame(['ending' => [], 'withoutSupport' => [], 'toSchedule' => [], 'events' => [], 'goals' => []], $after['deadlines']);
        $this->assertStringNotContainsString('Aluno Revogado', $this->propsJson($response));
    }

    #[Test]
    public function an_accompaniment_whose_end_date_passes_leaves_the_overview_with_no_cache(): void
    {
        $student = $this->unenrolled($this->organization, 'Aluno Que Sai');
        $this->accompany($this->organization, $student, $this->teacher, $this->teacher, ['ends_on' => '2026-10-20']);

        $this->assertCount(1, $this->mine()['accompanied']);

        $this->freezeToday('2026-10-21');

        $this->assertSame([], $this->mine()['accompanied']);
    }

    #[Test]
    public function the_area_stays_behind_the_module_for_the_overview_and_the_students_list(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/acompanhamento')->assertForbidden();
        $this->actingAs($user)->get('/acompanhamento/alunos')->assertForbidden();
    }

    // --- Consultas constantes ---------------------------------------------------

    #[Test]
    public function the_number_of_queries_does_not_grow_with_the_number_of_accompanied_students(): void
    {
        $this->subscribeOrganizationTo($this->organization, 'pro');
        $class = $this->makeClass($this->organization, '5.º A', [$this->teacher->id => 'owner']);
        $activity = $this->thursdaySupport('Apoio das 8', '08:00', '08:45');
        $this->thursdaySupport('Apoio das 14', '14:00', '14:45');

        $populate = function (int $count, int $offset) use ($class, $activity): void {
            for ($index = 1; $index <= $count; $index++) {
                $student = $this->enrolled($this->organization, $class, 'Aluno Fictício '.($offset + $index), number: $offset + $index);
                $this->accompany($this->organization, $student, $this->teacher, $this->teacher, ['ends_on' => '2026-11-05']);
                $this->join($this->organization, $activity, $student);
                $this->measureFor($this->organization, $class, $student, $this->teacher, ['review_on' => '2026-10-10']);
            }
        };

        $populate(2, 0);
        $this->mine(); // o primeiro pedido paga o que se guarda em memória; mede-se o seguinte
        $few = $this->countQueries();

        $populate(12, 2);
        $many = $this->countQueries();

        $this->assertSame($few, $many, "O custo cresceu com os alunos: {$few} → {$many} consultas.");
        fwrite(STDERR, "\n[overview] {$many} consultas para 14 alunos\n");
    }

    private function countQueries(): int
    {
        app(Entitlements::class)->flush();
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        $this->mine();

        return $queries;
    }

    #[Test]
    public function the_clock_is_fixed_before_the_data(): void
    {
        // Guarda do teste-bomba-relógio: a data dos dados nasce depois do `freezeToday` do setUp.
        $this->assertSame('2026-10-15', Carbon::now()->toDateString());
    }
}
