<?php

namespace Tests\Unit\Interventions;

use App\Models\InterventionType;
use App\Models\LegalFrameworkStatus;
use App\Models\LegalMappingMode;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Support\Interventions\LegalFrameworkRegistry;
use App\Support\Interventions\LegalFrameworkResolver;
use App\Support\Interventions\LegalReferenceStatus;
use App\Support\Interventions\NullLegalFramework;
use App\Support\Interventions\PortugalInclusiveEducationFramework;
use App\Support\Interventions\PortugalInclusiveEducationFramework2027;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Interventions\FictitiousLegalFramework;
use Tests\TestCase;

/**
 * The 2027 wording of Decreto-Lei n.º 54/2018, given by Decreto-Lei
 * n.º 208/2026, de 3 de novembro (effects on 2027-01-01).
 *
 * Every list below is asserted ONE ITEM AT A TIME against the official text
 * (https://files.diariodarepublica.pt/1s/2026/11/21300/0000300050.pdf), with
 * the article in the test name: a measure quietly leaving a list makes it
 * unrecordable, and one quietly joining puts a category in front of a teacher
 * that the law does not name.
 */
class PortugalInclusiveEducation2027Test extends TestCase
{
    private function v2018(): PortugalInclusiveEducationFramework
    {
        return new PortugalInclusiveEducationFramework;
    }

    private function v2027(): PortugalInclusiveEducationFramework2027
    {
        return new PortugalInclusiveEducationFramework2027;
    }

    // ------------------------------------------------------------ the boundary

    #[Test]
    public function the_registry_resolves_the_last_day_of_2026_to_the_2018_wording_and_the_first_of_2027_to_the_new_one(): void
    {
        $registry = new LegalFrameworkRegistry;

        $this->assertSame('pt-inclusive-education-2018', $registry->find('PT', Carbon::parse('2026-12-31'))?->code());
        $this->assertSame('pt-inclusive-education-2027', $registry->find('PT', Carbon::parse('2027-01-01'))?->code());
    }

    #[Test]
    public function the_two_wordings_never_share_a_date_and_no_date_falls_between_them(): void
    {
        $this->assertSame('2026-12-31', $this->v2018()->validUntil()?->toDateString());
        $this->assertSame('2027-01-01', $this->v2027()->validFrom()->toDateString());
        $this->assertSame(
            '2027-01-01',
            CarbonImmutable::parse($this->v2018()->validUntil()->toDateString())->addDay()->toDateString(),
        );

        foreach (['2026-12-30', '2026-12-31'] as $date) {
            $this->assertFalse($this->v2027()->coversDate(Carbon::parse($date)), $date);
        }
        foreach (['2027-01-01', '2030-06-01'] as $date) {
            $this->assertFalse($this->v2018()->coversDate(Carbon::parse($date)), $date);
        }
    }

    #[Test]
    public function the_2018_wording_becomes_historical_after_its_last_day_and_is_still_applied_while_the_2027_one_is_active(): void
    {
        $this->travelTo('2026-12-09 10:00:00');
        $this->assertSame(LegalFrameworkStatus::Active, $this->v2018()->status());

        $this->travelTo('2027-02-01 10:00:00');
        $this->assertSame(LegalFrameworkStatus::Historical, $this->v2018()->status());
        $this->assertTrue($this->v2018()->status()->isApplicable());
        $this->assertSame('pt-inclusive-education-2018', (new LegalFrameworkRegistry)->find('PT', Carbon::parse('2026-12-31'))?->code());
        $this->assertSame(LegalFrameworkStatus::Active, $this->v2027()->status());
        $this->assertNotSame($this->v2018()->code(), $this->v2027()->code());
    }

    #[Test]
    public function a_version_that_is_not_yet_applicable_is_never_applied_even_on_its_own_dates(): void
    {
        // A version registered as FUTURE, with 2027 dates: a status that is not
        // applicable beats the date, so it is never handed to a teacher.
        $future = new FictitiousLegalFramework(
            code: 'pt-inclusive-education-next',
            jurisdiction: 'PT',
            status: LegalFrameworkStatus::Future,
            validFrom: Carbon::parse('2027-01-01'),
        );

        $registry = new LegalFrameworkRegistry([$this->v2018(), $future]);

        $this->assertNull($registry->find('PT', Carbon::parse('2027-02-01')));
        $this->assertSame('pt-inclusive-education-2018', $registry->find('PT', Carbon::parse('2026-12-31'))?->code());
    }

    #[Test]
    public function the_resolver_reads_a_measure_by_its_own_date_and_not_by_today(): void
    {
        $this->travelTo('2027-03-15 10:00:00');

        $resolver = new LegalFrameworkResolver(new LegalFrameworkRegistry);

        $this->assertSame('pt-inclusive-education-2018', $resolver->resolve('PT', Carbon::parse('2026-12-10'))->code());
        $this->assertSame('pt-inclusive-education-2027', $resolver->resolve('PT', Carbon::parse('2027-03-15'))->code());
        $this->assertInstanceOf(NullLegalFramework::class, $resolver->resolve('ES', Carbon::parse('2027-03-15')));
    }

    #[Test]
    public function the_versions_a_form_needs_are_listed_oldest_first_and_never_include_a_draft(): void
    {
        $versions = (new LegalFrameworkRegistry)->versionsFor('pt');

        $this->assertSame(['pt-inclusive-education-2018', 'pt-inclusive-education-2027'], array_map(fn ($version) => $version->code(), $versions));
        $this->assertSame([], (new LegalFrameworkRegistry)->versionsFor('ES'));
    }

    // ------------------------------------------------------- the lists, by item

    /** @return array<string, array{0: SupportMeasureCode, 1: SupportMeasureLevel, 2: string, 3: string, 4: string, 5: string}> */
    public static function the_2027_measures(): array
    {
        return [
            // Artigo 8.º, n.º 4 — «Consideram-se medidas universais, entre outras:»
            '8.º n.º 4 a) acomodações curriculares' => [SupportMeasureCode::CurricularAccommodation, SupportMeasureLevel::Universal, '8.º', '4', 'a)', 'As acomodações curriculares'],
            '8.º n.º 4 b) enriquecimento curricular' => [SupportMeasureCode::CurricularEnrichment, SupportMeasureLevel::Universal, '8.º', '4', 'b)', 'O enriquecimento curricular'],
            '8.º n.º 4 c) comportamento pró-social e desenvolvimento pessoal e interpessoal' => [SupportMeasureCode::ProSocialBehaviourPromotion, SupportMeasureLevel::Universal, '8.º', '4', 'c)', 'A promoção do comportamento pró-social e do desenvolvimento pessoal e interpessoal'],
            '8.º n.º 4 d) pequenos grupos' => [SupportMeasureCode::AcademicFocusSmallGroup, SupportMeasureLevel::Universal, '8.º', '4', 'd)', 'A intervenção com foco académico ou comportamental em pequenos grupos'],
            '8.º n.º 4 e) tutorias psicopedagógicas' => [SupportMeasureCode::PsychopedagogicalTutoring, SupportMeasureLevel::Universal, '8.º', '4', 'e)', 'As tutorias psicopedagógicas e outros tipos de apoio tutorial preventivo e temporário'],

            // Artigo 9.º, n.º 2 — medidas seletivas.
            '9.º n.º 2 a) percursos curriculares diferenciados' => [SupportMeasureCode::DifferentiatedCurricularPaths, SupportMeasureLevel::Selective, '9.º', '2', 'a)', 'Os percursos curriculares diferenciados'],
            '9.º n.º 2 b) adaptações curriculares não significativas' => [SupportMeasureCode::NonSignificantCurricularAdaptation, SupportMeasureLevel::Selective, '9.º', '2', 'b)', 'As adaptações curriculares não significativas'],
            '9.º n.º 2 c) apoio psicopedagógico' => [SupportMeasureCode::PsychopedagogicalSupport, SupportMeasureLevel::Selective, '9.º', '2', 'c)', 'O apoio psicopedagógico'],
            '9.º n.º 2 d) antecipação e reforço das aprendizagens' => [SupportMeasureCode::AnticipationLearningReinforcement, SupportMeasureLevel::Selective, '9.º', '2', 'd)', 'A antecipação e o reforço das aprendizagens'],
            '9.º n.º 2 e) apoio tutorial' => [SupportMeasureCode::TutorialSupport, SupportMeasureLevel::Selective, '9.º', '2', 'e)', 'O apoio tutorial'],
            '9.º n.º 2 f) gestão flexível do regime de assiduidade' => [SupportMeasureCode::FlexibleAttendanceRegime, SupportMeasureLevel::Selective, '9.º', '2', 'f)', 'A gestão flexível e temporária do regime de assiduidade aplicável a percursos curriculares diferenciados de carácter temporário, quando adequado à oferta educativa'],

            // Artigo 10.º, n.º 4 — medidas adicionais (alínea c) revogada).
            '10.º n.º 4 a) frequência por disciplinas' => [SupportMeasureCode::SubjectBySubjectYearAttendance, SupportMeasureLevel::Additional, '10.º', '4', 'a)', 'A frequência do ano de escolaridade por disciplinas'],
            '10.º n.º 4 b) adaptações curriculares significativas' => [SupportMeasureCode::SignificantCurricularAdaptation, SupportMeasureLevel::Additional, '10.º', '4', 'b)', 'As adaptações curriculares significativas'],
            '10.º n.º 4 d) implementação de metodologias e estratégias de ensino estruturado' => [SupportMeasureCode::StructuredTeachingMethodologies, SupportMeasureLevel::Additional, '10.º', '4', 'd)', 'A implementação de metodologias e estratégias de ensino estruturado'],
            '10.º n.º 4 e) autonomia pessoal e social' => [SupportMeasureCode::PersonalSocialAutonomySkills, SupportMeasureLevel::Additional, '10.º', '4', 'e)', 'O desenvolvimento de competências de autonomia pessoal e social'],
            '10.º n.º 4 f) desenvolvimento de percursos curriculares diferenciados' => [SupportMeasureCode::AdditionalDifferentiatedCurricularPaths, SupportMeasureLevel::Additional, '10.º', '4', 'f)', 'O desenvolvimento de percursos curriculares diferenciados'],
        ];
    }

    #[Test]
    #[DataProvider('the_2027_measures')]
    public function each_measure_of_the_2027_wording_sits_at_its_level_and_cites_its_article(
        SupportMeasureCode $measure,
        SupportMeasureLevel $level,
        string $article,
        string $number,
        string $subparagraph,
        string $designation,
    ): void {
        $framework = $this->v2027();
        $reference = $framework->legalReferenceFor($measure);

        $this->assertSame($level, $framework->levelFor($measure));
        $this->assertNotNull($reference);
        $this->assertSame([$article, $number, $subparagraph, $designation], [$reference->article, $reference->number, $reference->subparagraph, $reference->designation]);
        $this->assertSame(LegalReferenceStatus::Active, $reference->status);
    }

    #[Test]
    public function the_offered_lists_are_exactly_the_official_ones_and_nothing_else(): void
    {
        $offered = [];
        foreach ($this->v2027()->supportMeasureLevels() as $level) {
            $offered[$level['value']] = array_column($level['measures'], 'value');
        }

        $this->assertSame([
            'curricular_accommodation', 'curricular_enrichment', 'pro_social_behaviour_promotion',
            'academic_focus_small_group', 'psychopedagogical_tutoring',
        ], $offered['universal']);
        $this->assertSame([
            'differentiated_curricular_paths', 'non_significant_curricular_adaptation', 'psychopedagogical_support',
            'anticipation_learning_reinforcement', 'tutorial_support', 'flexible_attendance_regime',
        ], $offered['selective']);
        $this->assertSame([
            'subject_by_subject_year_attendance', 'significant_curricular_adaptation',
            'structured_teaching_methodologies', 'personal_social_autonomy_skills',
            'additional_differentiated_curricular_paths',
        ], $offered['additional']);
    }

    #[Test]
    public function pedagogical_differentiation_is_no_longer_a_listed_measure_but_still_reads_for_history(): void
    {
        // Artigo 8.º, n.º 3 — «assenta na diferenciação pedagógica»: the
        // foundation of the universal measures, not one of them.
        $framework = $this->v2027();
        $reference = $framework->legalReferenceFor(SupportMeasureCode::PedagogicalDifferentiation);

        $this->assertNull($framework->levelFor(SupportMeasureCode::PedagogicalDifferentiation));
        $this->assertSame(LegalReferenceStatus::Reclassified, $reference?->status);
        $this->assertSame(['8.º', '3'], [$reference->article, $reference->number]);
        $this->assertFalse($reference->status->isSelectable());
        // ...and under the 2018 wording it keeps its level.
        $this->assertSame(SupportMeasureLevel::Universal, $this->v2018()->levelFor(SupportMeasureCode::PedagogicalDifferentiation));
        $this->assertSame(LegalMappingMode::None, $framework->mappingFor(InterventionType::PedagogicalDifferentiation)->mode);
        $this->assertSame(LegalMappingMode::Direct, $this->v2018()->mappingFor(InterventionType::PedagogicalDifferentiation)->mode);
    }

    #[Test]
    public function the_individual_transition_plan_is_revoked_as_a_measure_by_article_6_of_the_decree_law(): void
    {
        // DL 208/2026, artigo 6.º: revogada a alínea c) do n.º 4 do artigo 10.º.
        $framework = $this->v2027();
        $reference = $framework->legalReferenceFor(SupportMeasureCode::IndividualTransitionPlan);

        $this->assertNull($framework->levelFor(SupportMeasureCode::IndividualTransitionPlan));
        $this->assertSame(LegalReferenceStatus::Revoked, $reference?->status);
        $this->assertSame(['10.º', '4', 'c)'], [$reference->article, $reference->number, $reference->subparagraph]);
        // A record made in 2026 still reads at its stored level under 2018.
        $this->assertSame(SupportMeasureLevel::Additional, $this->v2018()->levelFor(SupportMeasureCode::IndividualTransitionPlan));
    }

    #[Test]
    public function percursos_curriculares_diferenciados_exist_at_two_levels_under_two_codes(): void
    {
        $framework = $this->v2027();

        $this->assertNotSame(
            SupportMeasureCode::DifferentiatedCurricularPaths->value,
            SupportMeasureCode::AdditionalDifferentiatedCurricularPaths->value,
        );
        $this->assertSame(SupportMeasureLevel::Selective, $framework->levelFor(SupportMeasureCode::DifferentiatedCurricularPaths));
        $this->assertSame(SupportMeasureLevel::Additional, $framework->levelFor(SupportMeasureCode::AdditionalDifferentiatedCurricularPaths));

        // The earlier code keeps meaning what it always meant; the new one is
        // unknown to the 2018 wording.
        $this->assertSame(SupportMeasureLevel::Selective, $this->v2018()->levelFor(SupportMeasureCode::DifferentiatedCurricularPaths));
        $this->assertNull($this->v2018()->levelFor(SupportMeasureCode::AdditionalDifferentiatedCurricularPaths));
        $this->assertNull($this->v2018()->legalReferenceFor(SupportMeasureCode::AdditionalDifferentiatedCurricularPaths));
    }

    #[Test]
    public function the_three_new_measures_are_unknown_to_the_2018_wording(): void
    {
        foreach ([
            SupportMeasureCode::PsychopedagogicalTutoring,
            SupportMeasureCode::FlexibleAttendanceRegime,
            SupportMeasureCode::AdditionalDifferentiatedCurricularPaths,
        ] as $measure) {
            $this->assertNull($this->v2018()->levelFor($measure), $measure->value);

            $offered = collect($this->v2018()->supportMeasureLevels())->flatMap(fn (array $level) => array_column($level['measures'], 'value'));
            $this->assertNotContains($measure->value, $offered->all(), $measure->value);
        }
    }

    #[Test]
    public function each_wording_names_a_renamed_measure_in_its_own_words(): void
    {
        $structured = SupportMeasureCode::StructuredTeachingMethodologies;
        $proSocial = SupportMeasureCode::ProSocialBehaviourPromotion;

        $this->assertSame('Desenvolvimento de metodologias e estratégias de ensino estruturado', $this->v2018()->measureLabel($structured));
        $this->assertSame('Implementação de metodologias e estratégias de ensino estruturado', $this->v2027()->measureLabel($structured));
        $this->assertSame('Promoção do comportamento pró-social', $this->v2018()->measureLabel($proSocial));
        $this->assertSame('Promoção do comportamento pró-social e do desenvolvimento pessoal e interpessoal', $this->v2027()->measureLabel($proSocial));
        // The code is the identity: the same one in both.
        $this->assertSame('structured_teaching_methodologies', $structured->value);
    }

    #[Test]
    public function every_mapping_names_a_level_this_very_version_gives_the_measure(): void
    {
        foreach ([$this->v2018(), $this->v2027()] as $framework) {
            foreach (InterventionType::cases() as $type) {
                $mapping = $framework->mappingFor($type);

                if ($mapping->measure === null) {
                    continue;
                }

                $this->assertSame($framework->levelFor($mapping->measure), $mapping->level(), $framework->code().' '.$type->value);
            }
        }
    }

    #[Test]
    public function both_wordings_cite_the_amending_diplomas_and_give_a_short_form(): void
    {
        $this->assertStringContainsString('62/2023', $this->v2018()->legalReference());
        $this->assertStringContainsString('208/2026', $this->v2027()->legalReference());
        $this->assertStringContainsString('62/2023', $this->v2027()->legalReference());
        $this->assertSame('DL 54/2018, na redação do DL 62/2023', $this->v2018()->wording());
        $this->assertSame('DL 54/2018, na redação do DL 208/2026', $this->v2027()->wording());
    }
}
