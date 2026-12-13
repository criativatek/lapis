<?php

namespace Tests\Unit\Interventions;

use App\Models\EvaluationAdaptationCode;
use App\Models\InterventionType;
use App\Models\MeasureGroup;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Support\Interventions\CataloguePick;
use App\Support\Interventions\InterventionLegalFramework;
use App\Support\Interventions\LegalReference;
use App\Support\Interventions\MeasureCatalogue;
use App\Support\Interventions\MeasureReferences;
use App\Support\Interventions\NullLegalFramework;
use App\Support\Interventions\PortugalInclusiveEducationFramework;
use App\Support\Interventions\PortugalInclusiveEducationFramework2027;
use App\Support\Interventions\PortugueseInclusiveEducationRegime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Os catálogos das duas redações do Decreto-Lei n.º 54/2018, medida a medida e
 * alínea a alínea, tal como foram conferidos nas fontes oficiais a 2026-12-13
 * (docs/legal-frameworks.md, «Verificação dos catálogos»), e a organização em
 * cinco grupos que todas as áreas mostram (contributo 3).
 *
 * As tabelas são escritas à mão de propósito: derivá-las do código testaria o
 * código contra si próprio. Uma alínea que mude passa a ser uma falha aqui.
 */
class MeasureCatalogueLegalReferencesTest extends TestCase
{
    private static function framework(string $version): InterventionLegalFramework
    {
        return $version === '2018' ? new PortugalInclusiveEducationFramework : new PortugalInclusiveEducationFramework2027;
    }

    /**
     * @return array<string, array{string, SupportMeasureCode, ?SupportMeasureLevel, string, string, ?string, string}>
     */
    public static function measures(): array
    {
        $u = SupportMeasureLevel::Universal;
        $s = SupportMeasureLevel::Selective;
        $a = SupportMeasureLevel::Additional;

        $rows = [
            // Redação anterior a 2027 (texto consolidado com a Lei n.º 116/2019 e o DL n.º 62/2023).
            ['2018', SupportMeasureCode::PedagogicalDifferentiation, $u, '8.º', '2', 'a)', 'art. 8.º, n.º 2, al. a)'],
            ['2018', SupportMeasureCode::CurricularAccommodation, $u, '8.º', '2', 'b)', 'art. 8.º, n.º 2, al. b)'],
            ['2018', SupportMeasureCode::CurricularEnrichment, $u, '8.º', '2', 'c)', 'art. 8.º, n.º 2, al. c)'],
            ['2018', SupportMeasureCode::ProSocialBehaviourPromotion, $u, '8.º', '2', 'd)', 'art. 8.º, n.º 2, al. d)'],
            ['2018', SupportMeasureCode::AcademicFocusSmallGroup, $u, '8.º', '2', 'e)', 'art. 8.º, n.º 2, al. e)'],
            ['2018', SupportMeasureCode::DifferentiatedCurricularPaths, $s, '9.º', '2', 'a)', 'art. 9.º, n.º 2, al. a)'],
            ['2018', SupportMeasureCode::NonSignificantCurricularAdaptation, $s, '9.º', '2', 'b)', 'art. 9.º, n.º 2, al. b)'],
            ['2018', SupportMeasureCode::PsychopedagogicalSupport, $s, '9.º', '2', 'c)', 'art. 9.º, n.º 2, al. c)'],
            ['2018', SupportMeasureCode::AnticipationLearningReinforcement, $s, '9.º', '2', 'd)', 'art. 9.º, n.º 2, al. d)'],
            ['2018', SupportMeasureCode::TutorialSupport, $s, '9.º', '2', 'e)', 'art. 9.º, n.º 2, al. e)'],
            ['2018', SupportMeasureCode::SubjectBySubjectYearAttendance, $a, '10.º', '4', 'a)', 'art. 10.º, n.º 4, al. a)'],
            ['2018', SupportMeasureCode::SignificantCurricularAdaptation, $a, '10.º', '4', 'b)', 'art. 10.º, n.º 4, al. b)'],
            ['2018', SupportMeasureCode::IndividualTransitionPlan, $a, '10.º', '4', 'c)', 'art. 10.º, n.º 4, al. c)'],
            ['2018', SupportMeasureCode::StructuredTeachingMethodologies, $a, '10.º', '4', 'd)', 'art. 10.º, n.º 4, al. d)'],
            ['2018', SupportMeasureCode::PersonalSocialAutonomySkills, $a, '10.º', '4', 'e)', 'art. 10.º, n.º 4, al. e)'],
            // Redação do Decreto-Lei n.º 208/2026 (republicação).
            ['2027', SupportMeasureCode::PedagogicalDifferentiation, null, '8.º', '3', null, 'art. 8.º, n.º 3'],
            ['2027', SupportMeasureCode::CurricularAccommodation, $u, '8.º', '4', 'a)', 'art. 8.º, n.º 4, al. a)'],
            ['2027', SupportMeasureCode::CurricularEnrichment, $u, '8.º', '4', 'b)', 'art. 8.º, n.º 4, al. b)'],
            ['2027', SupportMeasureCode::ProSocialBehaviourPromotion, $u, '8.º', '4', 'c)', 'art. 8.º, n.º 4, al. c)'],
            ['2027', SupportMeasureCode::AcademicFocusSmallGroup, $u, '8.º', '4', 'd)', 'art. 8.º, n.º 4, al. d)'],
            ['2027', SupportMeasureCode::PsychopedagogicalTutoring, $u, '8.º', '4', 'e)', 'art. 8.º, n.º 4, al. e)'],
            ['2027', SupportMeasureCode::DifferentiatedCurricularPaths, $s, '9.º', '2', 'a)', 'art. 9.º, n.º 2, al. a)'],
            ['2027', SupportMeasureCode::NonSignificantCurricularAdaptation, $s, '9.º', '2', 'b)', 'art. 9.º, n.º 2, al. b)'],
            ['2027', SupportMeasureCode::PsychopedagogicalSupport, $s, '9.º', '2', 'c)', 'art. 9.º, n.º 2, al. c)'],
            ['2027', SupportMeasureCode::AnticipationLearningReinforcement, $s, '9.º', '2', 'd)', 'art. 9.º, n.º 2, al. d)'],
            ['2027', SupportMeasureCode::TutorialSupport, $s, '9.º', '2', 'e)', 'art. 9.º, n.º 2, al. e)'],
            ['2027', SupportMeasureCode::FlexibleAttendanceRegime, $s, '9.º', '2', 'f)', 'art. 9.º, n.º 2, al. f)'],
            ['2027', SupportMeasureCode::SubjectBySubjectYearAttendance, $a, '10.º', '4', 'a)', 'art. 10.º, n.º 4, al. a)'],
            ['2027', SupportMeasureCode::SignificantCurricularAdaptation, $a, '10.º', '4', 'b)', 'art. 10.º, n.º 4, al. b)'],
            ['2027', SupportMeasureCode::IndividualTransitionPlan, null, '10.º', '4', 'c)', 'art. 10.º, n.º 4, al. c)'],
            ['2027', SupportMeasureCode::StructuredTeachingMethodologies, $a, '10.º', '4', 'd)', 'art. 10.º, n.º 4, al. d)'],
            ['2027', SupportMeasureCode::PersonalSocialAutonomySkills, $a, '10.º', '4', 'e)', 'art. 10.º, n.º 4, al. e)'],
            ['2027', SupportMeasureCode::AdditionalDifferentiatedCurricularPaths, $a, '10.º', '4', 'f)', 'art. 10.º, n.º 4, al. f)'],
        ];

        $keyed = [];

        foreach ($rows as $row) {
            $keyed[$row[0].' '.$row[1]->value] = $row;
        }

        return $keyed;
    }

    #[Test]
    #[DataProvider('measures')]
    public function every_measure_has_the_article_number_and_alinea_of_its_wording(string $version, SupportMeasureCode $code, ?SupportMeasureLevel $level, string $article, string $number, ?string $subparagraph, string $short): void
    {
        $framework = self::framework($version);
        $reference = $framework->legalReferenceFor($code);

        $this->assertInstanceOf(LegalReference::class, $reference);
        $this->assertSame($level, $framework->levelFor($code));
        $this->assertSame($article, $reference->article);
        $this->assertSame($number, $reference->number);
        $this->assertSame($subparagraph, $reference->subparagraph);
        $this->assertSame($short, $reference->shortCitation());
    }

    #[Test]
    public function the_tables_name_every_measure_of_each_wording_and_no_other(): void
    {
        foreach (['2018', '2027'] as $version) {
            $expected = array_values(array_map(fn (array $row): string => $row[1]->value, array_filter(self::measures(), fn (array $row): bool => $row[0] === $version)));
            $named = array_values(array_map(fn (SupportMeasureCode $code): string => $code->value, array_filter(
                SupportMeasureCode::cases(),
                fn (SupportMeasureCode $code): bool => self::framework($version)->legalReferenceFor($code) !== null,
            )));

            $this->assertEqualsCanonicalizing($expected, $named, "Redação {$version}");
        }
    }

    /**
     * Artigo 28.º: o código, a alínea que o nomeia primeiro e as restantes.
     *
     * @return array<string, array{string, EvaluationAdaptationCode, list<string>}>
     */
    public static function adaptations(): array
    {
        $common = [
            [EvaluationAdaptationCode::DiversifiedCollectionInstruments, ['art. 28.º, n.º 2, al. a)']],
            [EvaluationAdaptationCode::AccessibleFormats, ['art. 28.º, n.º 2, al. b)']],
            [EvaluationAdaptationCode::SignLanguageInterpretation, ['art. 28.º, n.º 2, al. c)', 'art. 28.º, n.º 5, al. f)']],
            [EvaluationAdaptationCode::SupportProducts, ['art. 28.º, n.º 2, al. d)', 'art. 28.º, n.º 5, al. a)']],
            [EvaluationAdaptationCode::ExtraTime, ['art. 28.º, n.º 2, al. e)', 'art. 28.º, n.º 6, al. d)']],
            [EvaluationAdaptationCode::AnswerTranscription, ['art. 28.º, n.º 2, al. f)', 'art. 28.º, n.º 5, al. d)']],
            [EvaluationAdaptationCode::StatementReading, ['art. 28.º, n.º 2, al. g)', 'art. 28.º, n.º 5, al. e)']],
            [EvaluationAdaptationCode::SeparateRoom, ['art. 28.º, n.º 2, al. h)']],
            [EvaluationAdaptationCode::SupervisedBreaks, ['art. 28.º, n.º 2, al. i)']],
            [EvaluationAdaptationCode::ColourCoding, ['art. 28.º, n.º 2, al. j)']],
            [EvaluationAdaptationCode::LeavingTheRoom, ['art. 28.º, n.º 5, al. b)']],
            [EvaluationAdaptationCode::SpaceOrMaterialAdaptation, ['art. 28.º, n.º 5, al. c)']],
            [EvaluationAdaptationCode::DictionaryConsultation, ['art. 28.º, n.º 5, al. g)']],
            [EvaluationAdaptationCode::AdaptedTests, ['art. 28.º, n.º 5, al. h)']],
            [EvaluationAdaptationCode::SecondLanguageExam, ['art. 28.º, n.º 6, al. a)']],
            [EvaluationAdaptationCode::TeacherAccompaniment, ['art. 28.º, n.º 6, al. b)']],
        ];

        $rows = [];

        foreach ($common as [$code, $references]) {
            $rows['2018 '.$code->value] = ['2018', $code, $references];
            $rows['2027 '.$code->value] = ['2027', $code, $references];
        }

        // Só na lista do secundário em 2018; também na lista geral em 2027 (nova k)).
        $rows['2018 classification_support_instruments'] = ['2018', EvaluationAdaptationCode::ClassificationSupportInstruments, ['art. 28.º, n.º 6, al. c)']];
        $rows['2027 classification_support_instruments'] = ['2027', EvaluationAdaptationCode::ClassificationSupportInstruments, ['art. 28.º, n.º 2, al. k)', 'art. 28.º, n.º 6, al. c)']];
        // Alíneas introduzidas pelo DL n.º 208/2026: nenhuma referência em 2018.
        foreach ([
            [EvaluationAdaptationCode::RemoteProfessionalAptitudeExam, 'art. 28.º, n.º 2, al. l)'],
            [EvaluationAdaptationCode::DigitalTests, 'art. 28.º, n.º 6, al. e)'],
            [EvaluationAdaptationCode::EnlargedTests, 'art. 28.º, n.º 6, al. f)'],
        ] as [$code, $reference]) {
            $rows['2018 '.$code->value] = ['2018', $code, []];
            $rows['2027 '.$code->value] = ['2027', $code, [$reference]];
        }

        // As opções práticas do catálogo: nunca uma referência inventada.
        foreach (PortugueseInclusiveEducationRegime::PRACTICAL_ADAPTATIONS as $code) {
            $rows['2018 '.$code->value] = ['2018', $code, []];
            $rows['2027 '.$code->value] = ['2027', $code, []];
        }

        return $rows;
    }

    /**
     * @param  list<string>  $expected
     */
    #[Test]
    #[DataProvider('adaptations')]
    public function every_assessment_adaptation_has_the_alineas_of_article_28_of_its_wording(string $version, EvaluationAdaptationCode $code, array $expected): void
    {
        $references = self::framework($version)->adaptationReferencesFor($code);

        $this->assertSame($expected, array_map(fn (LegalReference $reference): string => $reference->shortCitation(), $references));
    }

    #[Test]
    public function every_adaptation_code_is_covered_by_the_table_above(): void
    {
        $covered = array_values(array_unique(array_map(fn (array $row): string => $row[1]->value, array_values(self::adaptations()))));

        $this->assertEqualsCanonicalizing(array_map(fn (EvaluationAdaptationCode $code): string => $code->value, EvaluationAdaptationCode::cases()), $covered);
    }

    #[Test]
    public function the_adaptations_are_offered_in_the_order_of_the_article_then_the_practical_options(): void
    {
        $offered = array_column((new PortugalInclusiveEducationFramework2027)->evaluationAdaptations(), 'short_citation');
        $legal = array_values(array_filter($offered));

        $this->assertSame('art. 28.º, n.º 2, al. a)', $legal[0]);
        $this->assertSame('art. 28.º, n.º 6, al. f)', end($legal));
        // Depois das legais, só as práticas — sem referência.
        $this->assertSame(array_fill(0, count(PortugueseInclusiveEducationRegime::PRACTICAL_ADAPTATIONS), null), array_slice($offered, count($legal)));
        // A de 2027 não é oferecida pela redação anterior.
        $this->assertNotContains(EvaluationAdaptationCode::RemoteProfessionalAptitudeExam->value, array_column((new PortugalInclusiveEducationFramework)->evaluationAdaptations(), 'value'));
    }

    #[Test]
    public function the_five_groups_carry_their_article(): void
    {
        $framework = new PortugalInclusiveEducationFramework2027;

        $this->assertSame([
            'Medidas universais — artigo 8.º',
            'Medidas seletivas — artigo 9.º',
            'Medidas adicionais — artigo 10.º',
            'Adaptações ao processo de avaliação — artigo 28.º',
            'Outras acomodações e estratégias pedagógicas',
        ], array_map(fn (MeasureGroup $group): string => $framework->groupLabel($group), MeasureGroup::cases()));

        // Sem enquadramento legal, nenhum artigo — nunca a citação de outro país.
        $this->assertSame('Medidas seletivas', (new NullLegalFramework)->groupLabel(MeasureGroup::Selective));
    }

    #[Test]
    public function each_pedagogical_type_sits_in_the_group_its_framing_gives_it(): void
    {
        $rows = collect(InterventionType::catalogue(new PortugalInclusiveEducationFramework))->keyBy('value');

        $this->assertSame('universal', $rows['pedagogical_differentiation']['group']);
        $this->assertSame('selective', $rows['tutorial_support']['group']);
        $this->assertSame('additional', $rows['significant_curricular_adaptation']['group']);
        $this->assertSame('assessment', $rows['extra_time']['group']);
        $this->assertSame('art. 28.º, n.º 2, al. e)', $rows['extra_time']['short_citation']);
        // Uma adaptação prática fica no quinto grupo, sem referência.
        $this->assertSame('other', $rows['direct_answer_questions']['group']);
        $this->assertNull($rows['direct_answer_questions']['short_citation']);
        // Uma sugestão contextual continua estratégia até o professor confirmar.
        $this->assertSame('other', $rows['learning_reinforcement']['group']);
        $this->assertSame('other', $rows['writing_organization_support']['group']);

        // Em 2027 a diferenciação pedagógica deixou de ser uma medida.
        $rows2027 = collect(InterventionType::catalogue(new PortugalInclusiveEducationFramework2027))->keyBy('value');
        $this->assertSame('other', $rows2027['pedagogical_differentiation']['group']);
        $this->assertSame('art. 28.º, n.º 2, al. k)', $rows2027['classification_support_instruments']['short_citation']);
    }

    #[Test]
    public function the_shortcuts_point_at_the_catalogue_rows_and_duplicate_nothing(): void
    {
        foreach ([new PortugalInclusiveEducationFramework, new PortugalInclusiveEducationFramework2027] as $framework) {
            $types = InterventionType::catalogue($framework);
            $entries = MeasureCatalogue::entries($framework);
            $shortcuts = collect([...$types, ...$entries])->filter(fn (array $row): bool => $row['shortcut'] !== null)->sortBy('shortcut');

            $this->assertSame(['extra_time', 'statement_reading', 'separate_room_assessment'], $shortcuts->pluck('value')->values()->all());
            $this->assertSame([1, 2, 3], $shortcuts->pluck('shortcut')->values()->all());

            // Nenhuma entrada repete uma adaptação que um tipo já representa.
            $entryValues = array_column($entries, 'value');
            $this->assertNotContains('adaptation:extra_time', $entryValues);
            $this->assertNotContains('adaptation:statement_reading', $entryValues);
            $this->assertNotContains('adaptation:separate_room', $entryValues);
            // E todas as entradas são escolhas que o servidor aceita.
            foreach ($entryValues as $value) {
                $this->assertTrue(CataloguePick::from($value)->isOfferedBy($framework), $value);
            }
        }

        $this->assertSame([], MeasureCatalogue::entries(new NullLegalFramework));
    }

    #[Test]
    public function the_entries_name_what_no_type_stands_for_in_each_wording(): void
    {
        $entries2018 = array_column(MeasureCatalogue::entries(new PortugalInclusiveEducationFramework), 'short_citation', 'value');
        $entries2027 = array_column(MeasureCatalogue::entries(new PortugalInclusiveEducationFramework2027), 'short_citation', 'value');

        $this->assertSame('art. 10.º, n.º 4, al. a)', $entries2018['measure:subject_by_subject_year_attendance']);
        $this->assertSame('art. 10.º, n.º 4, al. c)', $entries2018['measure:individual_transition_plan']);
        $this->assertArrayNotHasKey('measure:psychopedagogical_tutoring', $entries2018);

        $this->assertSame('art. 8.º, n.º 4, al. e)', $entries2027['measure:psychopedagogical_tutoring']);
        // Revogada em 2027: não se oferece.
        $this->assertArrayNotHasKey('measure:individual_transition_plan', $entries2027);
        $this->assertSame('art. 28.º, n.º 2, al. i)', $entries2027['adaptation:supervised_breaks']);
        $this->assertNull($entries2027['adaptation:simplified_wording']);
    }

    #[Test]
    public function a_registered_measure_reads_group_designation_and_reference_in_its_own_wording(): void
    {
        $row2018 = MeasureReferences::forMeasure(new PortugalInclusiveEducationFramework, SupportMeasureCode::StructuredTeachingMethodologies, SupportMeasureLevel::Additional);
        $row2027 = MeasureReferences::forMeasure(new PortugalInclusiveEducationFramework2027, SupportMeasureCode::StructuredTeachingMethodologies, SupportMeasureLevel::Additional);

        $this->assertSame('Medidas adicionais — artigo 10.º', $row2018['group_label']);
        $this->assertSame('Desenvolvimento de metodologias e estratégias de ensino estruturado', $row2018['label']);
        $this->assertSame('Implementação de metodologias e estratégias de ensino estruturado', $row2027['label']);
        $this->assertSame('art. 10.º, n.º 4, al. d)', $row2027['reference']);
        $this->assertSame('DL 54/2018, na redação do DL 62/2023', $row2018['wording']);

        $adaptation = MeasureReferences::forAdaptation(new PortugalInclusiveEducationFramework, EvaluationAdaptationCode::SeparateRoom);
        $this->assertSame('Utilização de sala separada · art. 28.º, n.º 2, al. h)', MeasureReferences::text($adaptation));
        $this->assertSame('Adaptações ao processo de avaliação — artigo 28.º', $adaptation['group_label']);

        $practical = MeasureReferences::forAdaptation(new PortugalInclusiveEducationFramework, EvaluationAdaptationCode::DirectAnswerQuestions);
        $this->assertSame('Questões de resposta direta', MeasureReferences::text($practical));
        $this->assertSame('other', $practical['group']);
    }

    /**
     * Dentro do artigo 28.º, cada opção leva o sub-rótulo da lista da sua primeira referência — n.º 2, ou as
     * listas do ensino secundário (n.os 5 e 6) —, nas duas redações. Os instrumentos de apoio à classificação
     * só estão no secundário até 2026 e passam à lista geral (n.º 2, k)) em 2027.
     */
    #[Test]
    public function the_assessment_adaptations_carry_the_sub_label_of_their_list_in_each_wording(): void
    {
        $n2 = 'Avaliação interna e externa (n.º 2)';
        $secondary = 'Ensino secundário — avaliação externa (n.os 5 e 6)';

        foreach (['2018', '2027'] as $version) {
            $framework = self::framework($version);
            $rows = collect(InterventionType::catalogue($framework))->merge(MeasureCatalogue::entries($framework));
            $labels = $rows->pluck('subgroup_label', 'value');

            $this->assertSame($n2, $labels[InterventionType::ExtraTime->value], $version);
            $this->assertSame($n2, $labels['adaptation:supervised_breaks'], $version);
            $this->assertSame($secondary, $labels['adaptation:dictionary_consultation'], $version);
            $this->assertSame($secondary, $labels['adaptation:teacher_accompaniment'], $version);

            // Fora do artigo 28.º, e nas opções práticas sem referência, não há sub-rótulo.
            $this->assertNull($labels[InterventionType::TutorialSupport->value], $version);
            $this->assertNull($labels['adaptation:simplified_wording'] ?? null, $version);
            $this->assertSame(
                [null],
                $rows->where('group', '!=', MeasureGroup::Assessment->value)->pluck('subgroup_label')->unique()->values()->all(),
                $version,
            );
            $this->assertSame(
                [$n2, $secondary],
                $rows->where('group', MeasureGroup::Assessment->value)->pluck('subgroup_label')->unique()->sort()->values()->all(),
                $version,
            );
        }

        $classification2018 = collect(InterventionType::catalogue(new PortugalInclusiveEducationFramework))->merge(MeasureCatalogue::entries(new PortugalInclusiveEducationFramework));
        $classification2027 = collect(InterventionType::catalogue(new PortugalInclusiveEducationFramework2027))->merge(MeasureCatalogue::entries(new PortugalInclusiveEducationFramework2027));
        $find = fn ($rows) => $rows->first(fn (array $row): bool => ($row['legal_mapping']['evaluation_adaptation'] ?? null) === EvaluationAdaptationCode::ClassificationSupportInstruments->value && $row['group'] === MeasureGroup::Assessment->value);
        $this->assertSame($secondary, $find($classification2018)['subgroup_label']);
        $this->assertSame($n2, $find($classification2027)['subgroup_label']);
        $this->assertSame($n2, collect(MeasureCatalogue::entries(new PortugalInclusiveEducationFramework2027))->firstWhere('value', 'adaptation:remote_professional_aptitude_exam')['subgroup_label']);
        $this->assertSame($secondary, collect(MeasureCatalogue::entries(new PortugalInclusiveEducationFramework2027))->firstWhere('value', 'adaptation:enlarged_tests')['subgroup_label']);

        // Sem lei, nada se divide.
        $this->assertSame([null], collect(InterventionType::catalogue(new NullLegalFramework))->pluck('subgroup_label')->unique()->values()->all());
    }

    /**
     * «Antecipação e reforço das aprendizagens» é uma estratégia (sugestão contextual) e, com o mesmo nome, a
     * medida seletiva do artigo 9.º, d): o cartão da estratégia diz onde escolher a medida. Só uma nota.
     */
    #[Test]
    public function a_contextual_strategy_points_at_the_legal_measure_it_may_be(): void
    {
        foreach (['2018', '2027'] as $version) {
            $rows = collect(InterventionType::catalogue(self::framework($version)))->keyBy('value');

            $this->assertSame(
                'Se for a medida seletiva, escolha-a em Medidas seletivas — artigo 9.º, alínea d).',
                $rows[InterventionType::LearningReinforcement->value]['note'],
                $version,
            );
            $this->assertSame('other', $rows[InterventionType::LearningReinforcement->value]['group'], $version);
            $this->assertNull($rows[InterventionType::TutorialSupport->value]['note'], $version);
            $this->assertNull($rows[InterventionType::ExtraTime->value]['note'], $version);
        }

        $this->assertSame([null], collect(InterventionType::catalogue(new NullLegalFramework))->pluck('note')->unique()->values()->all());
        $this->assertSame([null], collect(MeasureCatalogue::entries(new PortugalInclusiveEducationFramework2027))->pluck('note')->unique()->values()->all());
    }
}
