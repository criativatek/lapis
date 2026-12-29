<?php

namespace Tests\Feature\Accompaniment;

use App\Http\Controllers\AccompanimentController;
use App\Models\AcademicYear;
use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\Enrollment;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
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
        $this->assertSame(['universal', 'selective', 'additional'], array_slice(array_column($options['measure_groups'], 'level'), 0, 3));
        $this->assertSame('Qualquer medida seletiva', $options['measure_groups'][1]['any_label']);
        $this->assertContains('tutorial_support', array_column($options['measure_groups'][1]['options'], 'value'));
        $everyCode = array_merge(...array_map(fn (array $group): array => array_column($group['options'], 'value'), $options['measure_groups']));
        $this->assertEqualsCanonicalizing(array_column(SupportMeasureCode::cases(), 'value'), $everyCode);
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

    /**
     * Uma turma noutro ano letivo (o anterior, por omissão).
     */
    private function classInYear(string $label, string $grade, string $yearLabel = '2025/2026', string $startsOn = '2025-09-12', string $endsOn = '2026-06-30'): SchoolClass
    {
        $class = $this->makeClass($this->school, $label, [$this->head->id => 'owner']);

        return $this->inTenant($this->school, function () use ($class, $grade, $yearLabel, $startsOn, $endsOn): SchoolClass {
            $year = AcademicYear::factory()->recycle($this->school)->create(['label' => $yearLabel, 'starts_on' => $startsOn, 'ends_on' => $endsOn]);
            $class->forceFill(['academic_year_id' => $year->id, 'grade_level' => $grade])->save();

            return $class->fresh() ?? $class;
        });
    }

    private function alsoEnrol(Student $student, SchoolClass $class, string $status = 'active'): void
    {
        $this->inTenant($this->school, fn () => Enrollment::factory()->recycle($this->school)->create([
            'class_id' => $class->id, 'student_id' => $student->id, 'status' => $status, 'class_number' => 9,
        ]));
    }

    #[Test]
    public function a_transferred_out_enrolment_no_longer_counts_for_class_or_grade_level(): void
    {
        $gamma = $this->enrolled($this->school, $this->classA, 'Aluno Gama Fictício', 'transferred_out', 2);
        $this->alsoEnrol($gamma, $this->classB);
        $this->accompany($this->school, $gamma, $this->professional, $this->head);

        $this->assertSame(['Aluno Alfa Fictício'], $this->listed(['ano' => '7.º']));
        $this->assertSame(['Aluno Alfa Fictício'], $this->listed(['turma' => $this->classA->ulid]));
        $this->assertEqualsCanonicalizing(['Aluno Beta Fictício', 'Aluno Gama Fictício'], $this->listed(['ano' => '8.º']));
    }

    #[Test]
    public function last_years_class_does_not_count_while_the_student_has_one_this_year(): void
    {
        $lastYear = $this->classInYear('6.º A', '6.º');
        $this->alsoEnrol($this->alpha, $lastYear);

        $props = $this->props(['ano' => '6.º']);

        $this->assertNull($props['filters']['ano']);
        $this->assertNotContains($lastYear->ulid, array_column($props['filterOptions']['classes'], 'value'));
        $this->assertNotContains('6.º', array_column($props['filterOptions']['grade_levels'], 'value'));
    }

    #[Test]
    public function without_a_class_this_year_the_most_recent_year_counts(): void
    {
        $older = $this->classInYear('4.º A', '4.º', '2024/2025', '2024-09-12', '2025-06-30');
        $recent = $this->classInYear('5.º A', '5.º');
        $gamma = $this->enrolled($this->school, $older, 'Aluno Gama Fictício', number: 1);
        $this->alsoEnrol($gamma, $recent);
        $this->accompany($this->school, $gamma, $this->professional, $this->head);

        $this->assertSame(['Aluno Gama Fictício'], $this->listed(['ano' => '5.º']));
        $this->assertSame(['Aluno Gama Fictício'], $this->listed(['turma' => $recent->ulid]));
        $this->assertNull($this->props(['ano' => '4.º'])['filters']['ano']);
    }

    #[Test]
    public function a_class_without_accompanied_students_is_not_an_option_and_is_ignored_if_forced(): void
    {
        $empty = $this->makeClass($this->school, '9.º Z', [$this->head->id => 'owner']);

        $props = $this->props(['turma' => $empty->ulid]);

        $this->assertNotContains($empty->ulid, array_column($props['filterOptions']['classes'], 'value'));
        $this->assertNull($props['filters']['turma']);
        $this->assertCount(2, $props['accompaniments']);
    }

    #[Test]
    public function measures_anchored_on_the_student_count_too(): void
    {
        $accompaniment = $this->inTenant($this->school, fn () => $this->beta->accompaniments()->firstOrFail());
        $this->inTenant($this->school, function () use ($accompaniment): void {
            $intervention = new Intervention;
            $intervention->forceFill([
                'class_id' => null,
                'student_id' => $accompaniment->student_id,
                'accompaniment_id' => $accompaniment->id,
                'target_type' => InterventionTargetType::Student,
                'domain_relation' => InterventionDomainRelation::None,
                'title' => 'Medida',
                'description_source' => InterventionDescriptionSource::Manual,
                'status' => InterventionStatus::InProgress,
                'started_on' => '2026-09-20',
                'review_on' => '2026-10-01',
                'support_measure_level' => SupportMeasureLevel::Universal,
                'support_measure_code' => SupportMeasureCode::PedagogicalDifferentiation,
                'available_for_reports' => false,
                'include_in_report' => false,
                'created_by' => $this->professional->id,
            ])->save();
        });

        $this->assertSame(['Aluno Beta Fictício'], $this->listed(['nivel' => 'universal']));
        $this->assertSame(['Aluno Beta Fictício'], $this->listed(['medida' => 'pedagogical_differentiation']));
        $this->assertSame(['Aluno Beta Fictício'], $this->listed(['revisao' => 'a-rever']));
    }

    #[Test]
    public function every_measure_of_a_multi_measure_record_counts(): void
    {
        $measure = $this->measureFor($this->school, $this->classA, $this->alpha, $this->head);
        $this->inTenant($this->school, fn () => $measure->supportMeasures()->create([
            'support_measure_level' => 'additional',
            'support_measure_code' => SupportMeasureCode::SignificantCurricularAdaptation,
        ]));

        $this->assertSame(['Aluno Alfa Fictício'], $this->listed(['nivel' => 'selective']));
        $this->assertSame(['Aluno Alfa Fictício'], $this->listed(['nivel' => 'additional']));
        $this->assertSame(['Aluno Alfa Fictício'], $this->listed(['medida' => 'significant_curricular_adaptation']));
        // O nível e a medida têm de ser os da MESMA designação.
        $this->assertSame([], $this->listed(['nivel' => 'selective', 'medida' => 'significant_curricular_adaptation']));
    }

    #[Test]
    public function the_total_counts_beyond_the_rows_shown(): void
    {
        $this->inTenant($this->school, function (): void {
            for ($index = 0; $index < AccompanimentController::MAX_ROWS; $index++) {
                $student = Student::factory()->recycle($this->school)->create();
                Accompaniment::factory()->recycle($this->school)->create([
                    'student_id' => $student->id,
                    'user_id' => $this->professional->id,
                    'assigned_by' => $this->head->id,
                    'responsibility' => AccompanimentResponsibility::Tutoring,
                    'starts_on' => '2026-09-14',
                    'ends_on' => null,
                ]);
            }
        });

        $props = $this->props();
        $this->assertCount(AccompanimentController::MAX_ROWS, $props['accompaniments']);
        $this->assertTrue($props['truncated']);
        $this->assertSame(AccompanimentController::MAX_ROWS + 2, $props['total']);

        $filtered = $this->props(['responsabilidade' => 'tutoring']);
        $this->assertSame(AccompanimentController::MAX_ROWS + 1, $filtered['total']);
        $this->assertCount(AccompanimentController::MAX_ROWS, $filtered['accompaniments']);
    }

    #[Test]
    public function in_a_personal_account_the_filters_work_without_any_class(): void
    {
        [$teacher, $personal] = $this->personalAccount('Professora Pessoal Fictícia');
        $student = $this->unenrolled($personal, 'Aluno Sem Turma Fictício');
        $this->accompany($personal, $student, $teacher, $teacher, ['responsibility' => AccompanimentResponsibility::Consultation]);

        $props = $this->props(['responsabilidade' => 'consultation', 'turma' => $this->classA->ulid], $teacher, $personal);

        $this->assertSame([], $props['filterOptions']['classes']);
        $this->assertNull($props['filters']['turma']);
        $this->assertSame(['Aluno Sem Turma Fictício'], array_column($props['accompaniments'], 'identification'));
        $this->assertSame([], $this->props(['responsabilidade' => 'tutoring'], $teacher, $personal)['accompaniments']);
    }
}
