<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\TimetableActivity;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * O Painel do Professor e a «Visão geral» do Acompanhamento (E13, incremento E):
 * um só ponto de entrada discreto, os apoios UMA vez na agenda do dia, e um
 * Painel útil para quem só acompanha alunos. Cada combinação de módulos —
 * só `accompaniment`, os dois, só `lessons` — é verificada. O relógio fixa-se
 * antes dos dados: quinta-feira, 15/10/2026, 10:00 em Lisboa.
 */
class AccompanimentPanelTest extends TestCase
{
    use BuildsSupportFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();
    }

    /**
     * @return array<string, mixed>
     */
    private function dashboard(User $user, $organization): array
    {
        $response = $this->actAs($user, $organization)->get('/dashboard')->assertOk();

        return AssertableInertia::fromTestResponse($response)->toArray()['props'];
    }

    private function disableModule(string $organizationKey, $organization): void
    {
        OrganizationModuleOverride::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $organization->getKey(), 'module_id' => Module::where('key', $organizationKey)->firstOrFail()->getKey()],
            ['enabled' => false, 'reason' => 'Teste de bloqueio.'],
        );
        app(Entitlements::class)->flush();
    }

    /** @return array{User, Organization} */
    private function accompanist(string $plan, string $name = 'Professora do Apoio'): array
    {
        [$user, $organization] = $this->personalAccount($name);
        $this->subscribeOrganizationTo($organization, $plan);

        return [$user, $organization];
    }

    /**
     * @param  array<string, mixed>  $dashboard
     * @return list<array<string, mixed>>
     */
    private function supportRows(array $dashboard, string $title): array
    {
        return array_values(array_filter($dashboard['dashboard']['day']['items'], fn (array $item): bool => $item['kind'] === 'activity' && $item['title'] === $title));
    }

    /**
     * @param  array<string, mixed>  $dashboard
     */
    private function weekMentions(array $dashboard, string $title): int
    {
        $count = 0;

        foreach ($dashboard['dashboard']['week']['days'] as $day) {
            foreach ($day['events'] as $event) {
                $count += $event['title'] === $title ? 1 : 0;
            }
        }

        return $count;
    }

    #[Test]
    public function with_both_modules_a_support_is_in_the_day_and_the_week_exactly_once_and_the_entry_point_adds_no_list(): void
    {
        [$teacher, $organization] = $this->accompanist('pro');
        $this->makeClass($organization, '5.º A', [$teacher->id => 'owner']);
        $student = $this->unenrolled($organization, 'Aluno Fictício');
        $this->accompany($organization, $student, $teacher, $teacher);
        $activity = $this->support($teacher, $organization, ['title' => 'Apoio das 14', 'day_of_week' => 4, 'starts_at' => '14:00', 'ends_at' => '14:45', 'starts_on' => '2026-10-15']);
        $this->join($organization, $activity, $student);

        $props = $this->dashboard($teacher, $organization);

        $this->assertTrue($props['dashboard']['context']['modules']['lessons']);
        $this->assertTrue($props['dashboard']['context']['modules']['accompaniment']);
        $this->assertCount(1, $this->supportRows($props, 'Apoio das 14'));
        $this->assertSame(1, $this->weekMentions($props, 'Apoio das 14'));
        // O ponto de entrada: números, nunca listas nem nomes de alunos.
        $this->assertSame(['has_work' => true, 'today' => 1, 'pending' => 0, 'href' => route('accompaniment.index')], $props['dashboard']['accompaniment']);
        $this->assertStringNotContainsString('Aluno Fictício', json_encode($props['dashboard']['accompaniment'], JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function with_only_the_accompaniment_module_the_supports_are_the_day_of_a_professional_with_no_classes(): void
    {
        [$teacher, $organization] = $this->accompanist('base');
        $this->disableModule('lessons', $organization);
        $student = $this->unenrolled($organization, 'Aluno Fictício');
        $this->accompany($organization, $student, $teacher, $teacher);
        $activity = $this->support($teacher, $organization, ['title' => 'Apoio das 14', 'day_of_week' => 4, 'starts_at' => '14:00', 'ends_at' => '14:45', 'starts_on' => '2026-10-15']);
        $this->join($organization, $activity, $student);
        // Uma reunião é das aulas: sem esse módulo não entra no dia de quem só acompanha.
        $this->inTenant($organization, fn () => TimetableActivity::create([
            'user_id' => $teacher->id, 'kind' => 'meeting', 'title' => 'Reunião de departamento',
            'day_of_week' => 4, 'starts_at' => '15:00', 'ends_at' => '16:00', 'starts_on' => '2026-10-15',
        ]));

        $props = $this->dashboard($teacher, $organization);

        $this->assertFalse($props['dashboard']['context']['modules']['lessons']);
        $this->assertTrue($props['dashboard']['day']['available']);
        $this->assertCount(1, $this->supportRows($props, 'Apoio das 14'));
        $this->assertSame([], $this->supportRows($props, 'Reunião de departamento'));
        $this->assertSame(1, $this->weekMentions($props, 'Apoio das 14'));
        $this->assertSame(1, $props['dashboard']['accompaniment']['today']);
        // Sem o módulo das aulas o Horário está fechado: a linha leva ao Diário, nunca a uma recusa.
        $this->assertStringStartsWith(route('accompaniment.diary.index'), $this->supportRows($props, 'Apoio das 14')[0]['href']);
        foreach ($props['dashboard']['week']['days'] as $day) {
            foreach ($day['events'] as $event) {
                $this->assertStringNotContainsString('/timetable', $event['href']);
            }
        }
    }

    #[Test]
    public function with_only_the_lessons_module_nothing_of_the_accompaniment_reaches_the_panel_and_a_support_still_shows_once(): void
    {
        $teacher = User::factory()->create();
        $organization = $teacher->personalOrganization();
        $this->subscribeOrganizationTo($organization, 'pro');
        $this->makeClass($organization, '5.º A', [$teacher->id => 'owner']);
        $this->support($teacher, $organization, ['title' => 'Apoio das 14', 'day_of_week' => 4, 'starts_at' => '14:00', 'ends_at' => '14:45', 'starts_on' => '2026-10-15']);

        $props = $this->dashboard($teacher, $organization);

        $this->assertArrayNotHasKey('accompaniment', $props['dashboard']);
        $this->assertArrayNotHasKey('accompaniment', $props['dashboard']['context']['modules']);
        $this->assertSame(['context', 'day', 'week', 'upcoming', 'pending', 'done', 'classes', 'period', 'attention'], array_keys($props['dashboard']));
        // A colaboração é transversal: o bloco «Atenção pedagógica» existe, mas nada do acompanhamento lá chega.
        $this->assertNotContains('measures_to_review', array_column($props['dashboard']['attention']['items'], 'key'));
        $this->assertCount(1, $this->supportRows($props, 'Apoio das 14'));
        $this->assertSame(1, $this->weekMentions($props, 'Apoio das 14'));
    }

    #[Test]
    public function the_entry_point_counts_what_is_for_today_and_what_awaits_registration(): void
    {
        [$teacher, $organization] = $this->accompanist('pro');
        $student = $this->unenrolled($organization, 'Aluno Fictício');
        $this->accompany($organization, $student, $teacher, $teacher);
        foreach ([['Apoio das 8', '08:00', '08:45'], ['Apoio das 14', '14:00', '14:45']] as [$title, $from, $to]) {
            $activity = $this->support($teacher, $organization, ['title' => $title, 'day_of_week' => 4, 'starts_at' => $from, 'ends_at' => $to, 'starts_on' => '2026-10-15']);
            $this->join($organization, $activity, $student);
        }
        $this->support($teacher, $organization, ['title' => 'Apoio de terça', 'day_of_week' => 2, 'starts_on' => '2026-10-06']);

        $glance = $this->dashboard($teacher, $organization)['dashboard']['accompaniment'];

        // Hoje: só o das 14 — o das 8 já terminou sem registo e conta só em «por registar»
        // (a mesma partição da visão geral: um apoio nunca conta duas vezes).
        // Por registar: o das 8, mais as terças de 06/10 e 13/10.
        $this->assertSame(1, $glance['today']);
        $this->assertSame(3, $glance['pending']);
        $this->assertSame(['has_work', 'today', 'pending', 'href'], array_keys($glance));
    }

    #[Test]
    public function without_accompaniments_or_supports_the_entry_point_says_there_is_nothing_to_show(): void
    {
        [$teacher, $organization] = $this->accompanist('pro');
        $this->makeClass($organization, '5.º A', [$teacher->id => 'owner']);

        $glance = $this->dashboard($teacher, $organization)['dashboard']['accompaniment'];

        $this->assertFalse($glance['has_work']);
    }

    #[Test]
    public function with_the_area_on_and_nothing_started_the_first_sentence_also_offers_a_new_accompaniment(): void
    {
        [$teacher, $organization] = $this->accompanist('pro');

        $readiness = $this->dashboard($teacher, $organization)['readiness'];

        $this->assertFalse($readiness['has_class']);
        $this->assertSame(['label' => 'Novo acompanhamento', 'href' => '/acompanhamento/novo'], $readiness['new_accompaniment']);
    }

    #[Test]
    public function the_new_accompaniment_door_closes_with_a_class_and_is_never_offered_without_the_area(): void
    {
        [$teacher, $organization] = $this->accompanist('pro');
        $this->makeClass($organization, '5.º A', [$teacher->id => 'owner']);

        $readiness = $this->dashboard($teacher, $organization)['readiness'];
        $this->assertTrue($readiness['has_class']);
        $this->assertArrayNotHasKey('new_accompaniment', $readiness);

        $plain = User::factory()->create();
        $this->assertArrayNotHasKey('new_accompaniment', $this->dashboard($plain, $plain->personalOrganization())['readiness']);
    }

    #[Test]
    public function an_organization_without_the_module_has_the_panel_it_always_had(): void
    {
        $teacher = User::factory()->create();
        $organization = $teacher->personalOrganization();
        $this->subscribeOrganizationTo($organization, 'pro');

        $props = $this->dashboard($teacher, $organization);

        $this->assertSame(['context', 'day', 'week', 'upcoming', 'pending', 'done', 'classes', 'period', 'attention'], array_keys($props['dashboard']));
        // A colaboração é transversal: o bloco «Atenção pedagógica» existe, mas nada do acompanhamento lá chega.
        $this->assertNotContains('measures_to_review', array_column($props['dashboard']['attention']['items'], 'key'));
        $this->assertSame(
            ['lessons', 'calendar', 'assessments', 'records', 'interventions', 'self_assessments'],
            array_keys($props['dashboard']['context']['modules']),
        );
        $this->assertFalse($props['firstSteps']['dismissed']);
    }

    #[Test]
    public function a_professional_with_accompaniments_and_no_classes_is_not_pushed_to_create_classes_or_profiles(): void
    {
        [$teacher, $organization] = $this->accompanist('pro');
        $this->makeClass($organization, '5.º A', []);   // há ano e disciplinas, mas o professor não leciona nenhuma turma
        $student = $this->unenrolled($organization, 'Aluno Fictício');
        $this->accompany($organization, $student, $teacher, $teacher);

        $props = $this->dashboard($teacher, $organization);

        $this->assertTrue($props['readiness']['can_work'], 'os blocos trabalham: o Painel é o dia dos apoios');
        $this->assertFalse($props['readiness']['is_ready'], 'a lista continua disponível');
        foreach ($props['readiness']['items'] as $item) {
            if (in_array($item['tier'], ['work', 'assess'], true)) {
                $this->assertFalse($item['is_next'], "«{$item['name']}» não é o próximo passo de quem só acompanha");
            }
        }
        $this->assertTrue($props['firstSteps']['dismissed']);
        $this->assertFalse($props['firstSteps']['all_done']);
        $this->assertTrue($props['dashboard']['accompaniment']['has_work']);
        // A lista de preparação nasce recolhida para quem só acompanha.
        $this->assertTrue($props['readiness']['accompaniment_only']);
    }

    #[Test]
    public function with_no_academic_year_at_all_the_professional_still_gets_the_blocks(): void
    {
        [$teacher, $organization] = $this->accompanist('pro');
        $student = $this->unenrolled($organization, 'Aluno Fictício');
        $this->accompany($organization, $student, $teacher, $teacher);
        $activity = $this->support($teacher, $organization, ['title' => 'Apoio das 14', 'day_of_week' => 4, 'starts_at' => '14:00', 'ends_at' => '14:45', 'starts_on' => '2026-10-15']);
        $this->join($organization, $activity, $student);

        $props = $this->dashboard($teacher, $organization);

        $this->assertNull($props['dashboard']['context']['academic_year']);
        $this->assertTrue($props['readiness']['can_work']);
        $this->assertCount(1, $this->supportRows($props, 'Apoio das 14'));
        // O ano letivo (essencial) continua a ser um passo possível; os de turma e perfil não.
        $next = array_values(array_filter($props['readiness']['items'], fn (array $item): bool => $item['is_next']));
        $this->assertSame(['academic_year'], array_column($next, 'id'));
    }

    #[Test]
    public function a_class_teacher_keeps_the_usual_getting_started_card(): void
    {
        [$teacher, $organization] = $this->accompanist('pro');
        $class = $this->makeClass($organization, '5.º A', [$teacher->id => 'owner']);
        $student = $this->enrolled($organization, $class, 'Aluno Fictício', number: 1);
        $this->accompany($organization, $student, $teacher, $teacher);

        $props = $this->dashboard($teacher, $organization);

        $this->assertFalse($props['firstSteps']['dismissed']);
        $this->assertArrayNotHasKey('accompaniment_only', $props['readiness']);
    }

    #[Test]
    public function the_panels_query_count_does_not_grow_with_the_accompanied_students(): void
    {
        [$teacher, $organization] = $this->accompanist('pro');
        $this->makeClass($organization, '5.º A', [$teacher->id => 'owner']);
        $activity = $this->support($teacher, $organization, ['title' => 'Apoio das 14', 'day_of_week' => 4, 'starts_at' => '14:00', 'ends_at' => '14:45', 'starts_on' => '2026-10-15']);

        $populate = function (int $count, int $offset) use ($teacher, $organization, $activity): void {
            for ($index = 1; $index <= $count; $index++) {
                $student = $this->unenrolled($organization, 'Aluno Fictício '.($offset + $index));
                $this->accompany($organization, $student, $teacher, $teacher);
                $this->join($organization, $activity, $student);
            }
        };

        $measure = function () use ($teacher, $organization): int {
            $this->dashboard($teacher, $organization); // aquecimento
            app(Entitlements::class)->flush();
            $queries = 0;
            DB::listen(function () use (&$queries): void {
                $queries++;
            });
            $this->dashboard($teacher, $organization);

            return $queries;
        };

        $populate(2, 0);
        $few = $measure();
        $populate(12, 2);
        $many = $measure();

        $this->assertSame($few, $many, "O Painel ficou mais caro com os alunos: {$few} → {$many}.");
    }
}
