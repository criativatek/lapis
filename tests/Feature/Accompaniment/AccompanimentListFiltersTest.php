<?php

namespace Tests\Feature\Accompaniment;

use App\Models\AccompanimentResponsibility;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * Os filtros da lista «Alunos acompanhados» (EE03): cada filtro só ESTREITA a lista própria
 * de quem lê; nenhum parâmetro, forçado ou de outra organização, faz aparecer um aluno que a
 * lista sem filtros não mostraria. SÓ DADOS FICTÍCIOS.
 */
class AccompanimentListFiltersTest extends TestCase
{
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private User $head;

    private User $professional;

    private User $colleague;

    private Organization $school;

    private SchoolClass $classA;

    private SchoolClass $classB;

    private Student $alpha;

    private Student $beta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->professional = $this->plainUser('Profissional Fictícia');
        $this->colleague = $this->plainUser('Colega Fictícia');
        $this->school = $this->institution($this->head, [$this->professional, $this->colleague]);
        $this->classA = $this->makeClass($this->school, '7.º A', [$this->head->id => 'owner']);
        $this->classB = $this->makeClass($this->school, '8.º B', [$this->head->id => 'owner']);
        $this->inTenant($this->school, function (): void {
            $this->classA->forceFill(['grade_level' => '7.º'])->save();
            $this->classB->forceFill(['grade_level' => '8.º'])->save();
        });

        $this->alpha = $this->enrolled($this->school, $this->classA, 'Aluno Alfa Fictício', number: 1);
        $this->beta = $this->enrolled($this->school, $this->classB, 'Aluno Beta Fictício', number: 1);
        $this->accompany($this->school, $this->alpha, $this->professional, $this->head, ['responsibility' => AccompanimentResponsibility::DirectSupport]);
        $this->accompany($this->school, $this->beta, $this->professional, $this->head, ['responsibility' => AccompanimentResponsibility::Tutoring]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function props(array $query = [], ?User $user = null, ?Organization $organization = null): array
    {
        $props = [];

        $this->actAs($user ?? $this->professional, $organization ?? $this->school)
            ->get('/acompanhamento/alunos'.($query === [] ? '' : '?'.http_build_query($query)))
            ->assertOk()
            ->assertInertia(function ($page) use (&$props): void {
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return list<string>
     */
    private function listed(array $query = []): array
    {
        return array_map(fn (array $row): string => $row['identification'], $this->props($query)['accompaniments']);
    }

    #[Test]
    public function without_filters_the_list_is_as_before_and_says_how_many(): void
    {
        $props = $this->props();

        $this->assertEqualsCanonicalizing(['Aluno Alfa Fictício', 'Aluno Beta Fictício'], array_column($props['accompaniments'], 'identification'));
        $this->assertSame(2, $props['total']);
        $this->assertSame(['turma' => null, 'ano' => null, 'responsabilidade' => null, 'nivel' => null, 'medida' => null, 'modalidade' => null, 'revisao' => null], $props['filters']);
    }

    #[Test]
    public function the_options_are_the_classes_the_list_already_shows_and_the_existing_vocabularies(): void
    {
        $options = $this->props()['filterOptions'];

        $this->assertSame([$this->classA->ulid, $this->classB->ulid], array_column($options['classes'], 'value'));
        $this->assertSame('7.º A · 2026/2027', $options['classes'][0]['label']);
        $this->assertSame(['7.º', '8.º'], array_column($options['grade_levels'], 'value'));
        $this->assertSame(array_column(AccompanimentResponsibility::cases(), 'value'), array_column($options['responsibilities'], 'value'));
        $this->assertSame(array_column(SupportMeasureLevel::cases(), 'value'), array_column($options['levels'], 'value'));
        $this->assertSame(array_column(SupportMeasureCode::cases(), 'value'), array_column($options['measures'], 'value'));
        $this->assertSame(['individual_support', 'group_support', 'in_class_intervention', 'professional_collaboration', 'other'], array_column($options['modalities'], 'value'));
    }

    #[Test]
    public function an_ended_accompaniment_does_not_lend_its_class_to_the_options(): void
    {
        $classC = $this->makeClass($this->school, '9.º C', [$this->head->id => 'owner']);
        $gamma = $this->enrolled($this->school, $classC, 'Aluno Gama Fictício', number: 1);
        $this->accompany($this->school, $gamma, $this->professional, $this->head, ['ended_at' => now(), 'ends_on' => '2026-10-01']);

        $this->assertNotContains($classC->ulid, array_column($this->props()['filterOptions']['classes'], 'value'));
    }

    #[Test]
    public function the_class_filter_keeps_only_the_students_of_that_class(): void
    {
        $this->assertSame(['Aluno Alfa Fictício'], $this->listed(['turma' => $this->classA->ulid]));
        $this->assertSame(['Aluno Beta Fictício'], $this->listed(['turma' => $this->classB->ulid]));
    }

    #[Test]
    public function the_grade_level_filter_reads_the_class_grade_level(): void
    {
        $this->assertSame(['Aluno Beta Fictício'], $this->listed(['ano' => '8.º']));
    }

    #[Test]
    public function the_responsibility_filter_reads_every_responsibility_of_the_accompaniment(): void
    {
        $this->inTenant($this->school, function (): void {
            $accompaniment = $this->alpha->accompaniments()->firstOrFail();
            $accompaniment->syncResponsibilities([AccompanimentResponsibility::DirectSupport, AccompanimentResponsibility::Tutoring]);
        });

        $this->assertEqualsCanonicalizing(['Aluno Alfa Fictício', 'Aluno Beta Fictício'], $this->listed(['responsabilidade' => 'tutoring']));
        $this->assertSame(['Aluno Alfa Fictício'], $this->listed(['responsabilidade' => 'direct_support']));
        $this->assertSame([], $this->listed(['responsabilidade' => 'consultation']));
    }

    #[Test]
    public function the_responsibility_filter_also_serves_the_finished_ones(): void
    {
        $gamma = $this->enrolled($this->school, $this->classA, 'Aluno Gama Fictício', number: 2);
        $this->accompany($this->school, $gamma, $this->professional, $this->head, ['responsibility' => AccompanimentResponsibility::Consultation, 'ended_at' => now(), 'ends_on' => '2026-10-01']);
        $delta = $this->enrolled($this->school, $this->classA, 'Aluno Delta Fictício', number: 3);
        $this->accompany($this->school, $delta, $this->professional, $this->head, ['responsibility' => AccompanimentResponsibility::Tutoring, 'ended_at' => now(), 'ends_on' => '2026-10-01']);

        $props = $this->props(['estado' => 'terminados', 'responsabilidade' => 'consultation']);

        $this->assertCount(1, $props['accompaniments']);
        $this->assertSame('consultation', $props['filters']['responsabilidade']);
        $this->assertSame(1, $props['total']);
    }

    #[Test]
    public function the_measure_level_and_measure_filters_read_the_measures_the_student_sheet_shows(): void
    {
        $this->measureFor($this->school, $this->classA, $this->alpha, $this->head, [
            'support_measure_level' => SupportMeasureLevel::Selective,
            'support_measure_code' => SupportMeasureCode::TutorialSupport,
        ]);
        $this->measureFor($this->school, $this->classB, $this->beta, $this->head, [
            'support_measure_level' => SupportMeasureLevel::Additional,
            'support_measure_code' => SupportMeasureCode::SignificantCurricularAdaptation,
        ]);

        $this->assertSame(['Aluno Alfa Fictício'], $this->listed(['nivel' => 'selective']));
        $this->assertSame(['Aluno Beta Fictício'], $this->listed(['nivel' => 'additional']));
        $this->assertSame([], $this->listed(['nivel' => 'universal']));
        $this->assertSame(['Aluno Beta Fictício'], $this->listed(['medida' => 'significant_curricular_adaptation']));
        $this->assertSame([], $this->listed(['nivel' => 'selective', 'medida' => 'significant_curricular_adaptation']));
    }

    #[Test]
    public function a_concluded_or_expired_measure_does_not_count(): void
    {
        $this->measureFor($this->school, $this->classA, $this->alpha, $this->head, ['status' => 'concluded', 'concluded_on' => '2026-10-01']);
        $this->measureFor($this->school, $this->classB, $this->beta, $this->head, ['expected_end_on' => '2026-10-01']);

        $this->assertSame([], $this->listed(['nivel' => 'selective']));
    }

    #[Test]
    public function an_individual_measure_of_a_classmate_does_not_reach_the_student(): void
    {
        $classmate = $this->enrolled($this->school, $this->classA, 'Colega de Turma Fictício', number: 2);
        $this->measureFor($this->school, $this->classA, $classmate, $this->head);

        $this->assertSame([], $this->listed(['nivel' => 'selective']));
    }

    #[Test]
    public function the_support_modality_filter_reads_the_supports_in_force_today(): void
    {
        $group = $this->support($this->colleague, $this->school, ['modality' => 'group_support']);
        $this->join($this->school, $group, $this->alpha);
        $individual = $this->support($this->professional, $this->school, ['modality' => 'individual_support']);
        $this->join($this->school, $individual, $this->beta);
        $past = $this->support($this->professional, $this->school, ['modality' => 'in_class_intervention']);
        $this->join($this->school, $past, $this->beta, '2026-09-14', '2026-10-01');

        $this->assertSame(['Aluno Alfa Fictício'], $this->listed(['modalidade' => 'group_support']));
        $this->assertSame(['Aluno Beta Fictício'], $this->listed(['modalidade' => 'individual_support']));
        $this->assertSame([], $this->listed(['modalidade' => 'in_class_intervention']));
    }

    #[Test]
    public function the_review_filter_keeps_the_students_with_measures_due_for_review(): void
    {
        $this->measureFor($this->school, $this->classA, $this->alpha, $this->head, ['review_on' => '2026-10-10']);
        $this->measureFor($this->school, $this->classB, $this->beta, $this->head, ['review_on' => '2026-11-30']);

        $this->assertSame(['Aluno Alfa Fictício'], $this->listed(['revisao' => 'a-rever']));
    }

    #[Test]
    public function filters_combine_and_all_must_hold(): void
    {
        $this->measureFor($this->school, $this->classA, $this->alpha, $this->head);
        $this->measureFor($this->school, $this->classB, $this->beta, $this->head);

        $this->assertEqualsCanonicalizing(['Aluno Alfa Fictício', 'Aluno Beta Fictício'], $this->listed(['nivel' => 'selective']));
        $this->assertSame(['Aluno Beta Fictício'], $this->listed(['nivel' => 'selective', 'turma' => $this->classB->ulid]));
        $this->assertSame([], $this->listed(['nivel' => 'selective', 'turma' => $this->classB->ulid, 'responsabilidade' => 'direct_support']));
        $props = $this->props(['nivel' => 'selective', 'ano' => '7.º']);
        $this->assertSame(1, $props['total']);
    }

    #[Test]
    public function a_scheduled_accompaniment_is_never_found_by_class_or_measure(): void
    {
        $gamma = $this->enrolled($this->school, $this->classA, 'Aluno Gama Fictício', number: 2);
        $this->accompany($this->school, $gamma, $this->professional, $this->head, ['starts_on' => '2026-11-02']);
        $this->measureFor($this->school, $this->classA, $gamma, $this->head);

        // Por começar: está na vista «Em curso», só com o pseudónimo (minimização).
        $this->assertCount(3, $this->listed());
        $this->assertSame(['Aluno Alfa Fictício'], $this->listed(['turma' => $this->classA->ulid]));
        $this->assertSame([], $this->listed(['nivel' => 'selective']));
    }

    #[Test]
    public function on_the_finished_ones_the_in_force_filters_are_ignored(): void
    {
        $gamma = $this->enrolled($this->school, $this->classA, 'Aluno Gama Fictício', number: 2);
        $this->accompany($this->school, $gamma, $this->professional, $this->head, ['ended_at' => now(), 'ends_on' => '2026-10-01']);

        $props = $this->props(['estado' => 'terminados', 'turma' => $this->classB->ulid, 'nivel' => 'selective', 'revisao' => 'a-rever']);

        $this->assertCount(1, $props['accompaniments']);
        $this->assertNull($props['filters']['turma']);
        $this->assertNull($props['filters']['nivel']);
        $this->assertNull($props['filters']['revisao']);
    }

    #[Test]
    public function a_student_the_professional_does_not_accompany_never_appears_whatever_the_filters(): void
    {
        $outsider = $this->enrolled($this->school, $this->classA, 'Aluno Alheio Fictício', number: 3);
        $this->accompany($this->school, $outsider, $this->colleague, $this->head);
        $this->measureFor($this->school, $this->classA, $outsider, $this->head, ['review_on' => '2026-10-01']);
        $support = $this->support($this->colleague, $this->school, ['modality' => 'other']);
        $this->join($this->school, $support, $outsider);

        foreach ([
            [],
            ['turma' => $this->classA->ulid],
            ['nivel' => 'selective'],
            ['medida' => 'tutorial_support'],
            ['revisao' => 'a-rever'],
            ['modalidade' => 'other'],
            ['responsabilidade' => 'direct_support'],
            ['estado' => 'terminados'],
        ] as $query) {
            $this->assertNotContains('Aluno Alheio Fictício', $this->listed($query), json_encode($query) ?: '');
        }

        $this->assertSame([], $this->listed(['modalidade' => 'other']));
    }

    #[Test]
    public function a_class_of_another_organization_is_ignored_and_reveals_nothing(): void
    {
        $otherHead = $this->plainUser('Outra Responsável Fictícia');
        $other = $this->institution($otherHead, [$this->professional]);
        $foreignClass = $this->makeClass($other, '7.º Z', [$otherHead->id => 'owner']);
        $foreigner = $this->enrolled($other, $foreignClass, 'Aluno de Outra Escola Fictício', number: 1);
        $this->accompany($other, $foreigner, $this->professional, $otherHead);
        $this->measureFor($other, $foreignClass, $foreigner, $otherHead);

        $props = $this->props(['turma' => $foreignClass->ulid, 'nivel' => 'selective']);

        $this->assertNull($props['filters']['turma']);
        $this->assertSame([], $props['accompaniments']);
        $this->assertStringNotContainsString('Aluno de Outra Escola Fictício', (string) json_encode($props, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString($foreignClass->ulid, (string) json_encode($props['filterOptions']));

        $unfiltered = $this->props(['turma' => $foreignClass->ulid]);
        $this->assertEqualsCanonicalizing(['Aluno Alfa Fictício', 'Aluno Beta Fictício'], array_column($unfiltered['accompaniments'], 'identification'));
    }

    #[Test]
    public function invalid_values_are_ignored_without_an_error(): void
    {
        $props = $this->props([
            'turma' => ['x'],
            'ano' => '12.º',
            'responsabilidade' => 'boss',
            'nivel' => 'maximal',
            'medida' => 'invented_measure',
            'modalidade' => 'teleport',
            'revisao' => 'sempre',
        ]);

        $this->assertSame(['turma' => null, 'ano' => null, 'responsabilidade' => null, 'nivel' => null, 'medida' => null, 'modalidade' => null, 'revisao' => null], $props['filters']);
        $this->assertCount(2, $props['accompaniments']);
    }
}
