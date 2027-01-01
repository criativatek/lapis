<?php

namespace Tests\Unit\Ai;

use App\Services\Progress\Ai\Results\IndividualResultsParser;
use App\Services\Progress\Ai\Results\ResultsEvidence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class IndividualResultsParserTest extends TestCase
{
    private function evidence(int $comparable = 2): ResultsEvidence
    {
        return new ResultsEvidence(
            subject: 'Matemática',
            gradeLevel: '8.º ano',
            facts: [
                'F1' => 'Resultado global no Momento 1: 48,0 %, abaixo do nível positivo.',
                'F2' => 'Resultado global no Momento 2: 61,0 %, no nível positivo.',
                'F3' => 'Resultado global: do Momento 1 para o Momento 2 subiu 13,0 pontos.',
            ],
            limitations: ['Há 2 momentos comparáveis: dá para comparar, não para falar de tendência.'],
            references: ['Momento 1' => 'Intercalar de outubro', 'Momento 2' => '1.º Semestre', 'Domínio 1' => 'Cálculo à minha maneira', 'Aprendizagem 1' => '«Frações»'],
            elements: [],
            elementsWithResult: 2,
            comparableMoments: $comparable,
        );
    }

    #[Test]
    public function it_reads_the_blocks_and_keeps_the_cited_facts(): void
    {
        $analysis = IndividualResultsParser::parse(
            "SINTESE: O resultado passou de 48,0 % para 61 %.\nPROGRESSOS:\n- Subiu entre os dois momentos [F3].\nCONSOLIDAR:\n- Manter atenção ao Domínio 1 [F1, F9].\nESTRATEGIAS:\n- Propor 2 problemas por quinzena.",
            $this->evidence(),
        );

        $this->assertNotNull($analysis);
        $this->assertSame([['text' => 'Subiu entre os dois momentos.', 'facts' => ['F3']]], $analysis->progress);
        $this->assertSame(['F1'], $analysis->toConsolidate[0]['facts']);
        $this->assertSame(['Propor 2 problemas por quinzena.'], $analysis->strategies);
        $this->assertSame(0, $analysis->withheld);
    }

    #[Test]
    public function the_teachers_own_names_come_back(): void
    {
        $screen = IndividualResultsParser::parse(
            'SINTESE: No Momento 2, o Domínio 1 e a Aprendizagem 1 estão no nível positivo.',
            $this->evidence(),
        )?->toScreen($this->evidence());

        $this->assertSame('No 1.º Semestre, o Cálculo à minha maneira e a «Frações» estão no nível positivo.', $screen['summary'] ?? null);
    }

    /** @return array<string, array{string}> */
    public static function forbiddenSentences(): array
    {
        return [
            'invented figure' => ['O resultado deverá chegar aos 75 %.'],
            'character' => ['O aluno revela pouca motivação.'],
            'ability' => ['Mostra dificuldades de concentração.'],
            'family' => ['A família deve acompanhar o estudo.'],
            'diagnosis' => ['Pode haver dislexia.'],
            'referral' => ['Convém encaminhar para o psicólogo.'],
            'retention' => ['O aluno não deve transitar.'],
            'grade' => ['Propõe-se a classificação final indicada.'],
            'cause' => ['Subiu porque estudou mais.'],
            'trend with two moments' => ['Há uma tendência de subida.'],
            'accented diagnosis' => ['Justifica-se um diagnóstico.'],
            'anxiety' => ['Nota-se ansiedade nos testes.'],
            'condition' => ['Pode tratar-se de PHDA.'],
            'measure' => ['Ponderar medidas seletivas.'],
            'support' => ['Propor apoio psicopedagógico.'],
            'level' => ['Corresponde a um nível 3.'],
        ];
    }

    #[Test]
    #[DataProvider('forbiddenSentences')]
    public function a_sentence_that_breaks_a_rule_is_removed(string $sentence): void
    {
        $analysis = IndividualResultsParser::parse('SINTESE: Há resultados em dois momentos. '.$sentence, $this->evidence());

        $this->assertSame('Há resultados em dois momentos.', $analysis?->summary);
        $this->assertSame(1, $analysis->withheld);
    }

    #[Test]
    public function progress_needs_two_comparable_moments_and_a_citation(): void
    {
        $answer = "SINTESE: Há resultados.\nPROGRESSOS:\n- Subiu [F3].\nCONSOLIDAR:\n- Sem citação.";

        $this->assertSame([], IndividualResultsParser::parse($answer, $this->evidence(1))?->progress);
        $this->assertSame([], IndividualResultsParser::parse($answer, $this->evidence())?->toConsolidate);
    }

    #[Test]
    public function references_are_not_figures_in_any_spelling_and_come_back_named(): void
    {
        $analysis = IndividualResultsParser::parse('SINTESE: Nos momentos 1 e 2 há resultados no momento 2.', $this->evidence());

        $this->assertSame(0, $analysis?->withheld);
        $this->assertSame(
            'Nos Intercalar de outubro e 1.º Semestre há resultados no 1.º Semestre.',
            $analysis->toScreen($this->evidence())['summary'],
        );
    }

    #[Test]
    public function progress_has_to_cite_a_rise(): void
    {
        $answer = "SINTESE: Há resultados.\nPROGRESSOS:\n- Melhorou [F1, F2].";

        $this->assertSame([], IndividualResultsParser::parse($answer, $this->evidence())?->progress);
    }

    /** Two comparable moments: the overall result fell, one domain rose. */
    private function mixed(): ResultsEvidence
    {
        return new ResultsEvidence(
            subject: 'Matemática',
            gradeLevel: '8.º ano',
            facts: [
                'F1' => 'Resultado global no Momento 1: 60,0 %, no nível positivo.',
                'F2' => 'Resultado global no Momento 2: 40,0 %, abaixo do nível positivo.',
                'F3' => 'Resultado global: do Momento 1 para o Momento 2 desceu 20,0 pontos.',
                'F4' => 'Domínio 2: do Momento 1 para o Momento 2 subiu 5,0 pontos.',
                'F5' => 'Domínio 1 no Momento 2: 55,0 %, no nível positivo.',
            ],
            limitations: [],
            references: ['Momento 1' => 'Intercalar 1', 'Momento 2' => 'Semestre'],
            elements: [],
            elementsWithResult: 3,
            comparableMoments: 2,
        );
    }

    /** @return array<string, array{string}> */
    public static function sentencesThatDoNotHold(): array
    {
        return [
            'figure after a reference and a comma' => ['Do Momento 1 para o Momento 2, 35 pontos de diferença.'],
            'figure after «e»' => ['Nos domínios 1 e 2 e 95 por cento das questões houve acerto.'],
            'figure after an element nobody listed' => ['No elemento 3, 87 em cem.'],
            'rise the facts deny' => ['O resultado global subiu do Momento 1 para o Momento 2.'],
            'fall of a domain with no fall' => ['O Domínio 2 desceu.'],
            'attention' => ['O aluno precisa de mais atenção nas aulas.'],
            'autonomy and attitude' => ['O aluno revela pouca autonomia e pouco empenho, com uma atitude passiva.'],
            'learning difficulties' => ['Os resultados sugerem dificuldades de aprendizagem específicas.'],
            'referral' => ['Referenciar o aluno à EMAEI e à terapia da fala.'],
            'passing' => ['Com estes resultados a aprovação está em risco.'],
            'level in words' => ['Estes resultados correspondem a um nível dois.'],
            'ranking' => ['O aluno está abaixo dos colegas e no fim da turma.'],
            'class without a class figure' => ['Fica acima do que é habitual na turma.'],
            'ability' => ['O aluno é capaz de resolver questões do Domínio 1.'],
        ];
    }

    #[Test]
    #[DataProvider('sentencesThatDoNotHold')]
    public function only_the_sentence_that_does_not_hold_is_removed(string $sentence): void
    {
        $analysis = IndividualResultsParser::parse('SINTESE: Há resultados em dois momentos. '.$sentence, $this->mixed());

        $this->assertSame('Há resultados em dois momentos.', $analysis?->summary);
        $this->assertSame(1, $analysis->withheld);
    }

    #[Test]
    public function a_refused_summary_does_not_take_the_other_blocks_with_it(): void
    {
        $analysis = IndividualResultsParser::parse(
            "**SÍNTESE:** O aluno é capaz de muito.\n**PROGRESSOS:**\n- nenhum\n**ESTRATÉGIAS:**\n- Propor exercícios curtos.",
            $this->mixed(),
        );

        $this->assertSame('', $analysis?->summary);
        $this->assertSame(['Propor exercícios curtos.'], $analysis->strategies);
    }

    #[Test]
    public function with_one_moment_nothing_is_said_to_have_changed_in_any_block(): void
    {
        $analysis = IndividualResultsParser::parse(
            "SINTESE: Há resultados. O aluno melhorou e progrediu claramente, com evolução positiva.\nCONSOLIDAR:\n- Os resultados desceram e houve regressão [F1].\nESTRATEGIAS:\n- Como o aluno subiu, manter o trabalho.\n- Propor exercícios para melhorar a leitura.",
            $this->evidence(1),
        );

        $this->assertSame('Há resultados.', $analysis?->summary);
        $this->assertSame([], $analysis->toConsolidate);
        $this->assertSame(['Propor exercícios para melhorar a leitura.'], $analysis->strategies);
    }

    /** @return array<string, array{string, int}> */
    public static function progressClaims(): array
    {
        return [
            'the overall result backed by another line’s rise' => ['- O resultado global melhorou [F4].', 0],
            'a rise cited beside the fall of the same result' => ['- O resultado global melhorou [F3, F4].', 0],
            'the domain that did rise' => ['- O Domínio 2 melhorou [F4].', 1],
            'a fall called progress' => ['- Houve uma descida [F3].', 0],
        ];
    }

    #[Test]
    #[DataProvider('progressClaims')]
    public function progress_cites_a_rise_of_what_it_talks_about(string $line, int $kept): void
    {
        $analysis = IndividualResultsParser::parse("SINTESE: Há resultados.\nPROGRESSOS:\n".$line, $this->mixed());

        $this->assertCount($kept, $analysis->progress ?? []);
    }

    #[Test]
    public function fact_codes_never_reach_the_screen_and_only_real_references_are_renamed(): void
    {
        $analysis = IndividualResultsParser::parse("SINTESE: Há resultados (ver F1).\nCONSOLIDAR:\n- Rever o Domínio 1 [F1-F3].", $this->mixed());

        $this->assertSame('Há resultados.', $analysis?->summary);
        $this->assertSame('Rever o Domínio 1.', $analysis->toConsolidate[0]['text']);
        $this->assertSame('No Intercalar 1, 2 pontos; do Semestre, 12 pontos.', $this->mixed()->reveal('No Momento 1, 2 pontos; do momento 2, 12 pontos.'));
    }

    /** Names with their own «e», and figures that belong to one result and one moment. */
    private function attributed(int $comparable = 2): ResultsEvidence
    {
        $facts = [
            'F1' => 'Resultado global no Momento 1: 50,0 %, no nível positivo.',
            'F2' => 'Resultado global no Momento 2: 55,0 %, no nível positivo.',
            'F3' => 'Resultado global: do Momento 1 para o Momento 2 subiu 5,0 pontos.',
            'F4' => 'Números e Operações no Momento 1: 40,0 %, abaixo do nível positivo.',
            'F5' => 'Números e Operações no Momento 2: 70,0 %, no nível positivo.',
            'F6' => 'Números e Operações: do Momento 1 para o Momento 2 subiu 30,0 pontos.',
            'F7' => 'Álgebra no Momento 1: 60,0 %, no nível positivo.',
            'F8' => 'Álgebra no Momento 2: 40,0 %, abaixo do nível positivo.',
            'F9' => 'Álgebra: do Momento 1 para o Momento 2 desceu 20,0 pontos.',
        ];

        return new ResultsEvidence(
            subject: 'Matemática',
            gradeLevel: '8.º ano',
            facts: $comparable < 2 ? array_intersect_key($facts, ['F1' => 1, 'F4' => 1, 'F7' => 1]) : $facts,
            limitations: [],
            references: ['Momento 1' => 'Intercalar 1', 'Momento 2' => 'Semestre'],
            elements: [],
            elementsWithResult: 3,
            comparableMoments: $comparable,
        );
    }

    /** @return array<string, array{string}> */
    public static function wrongOrForbidden(): array
    {
        return [
            'another moment’s value' => ['No Momento 2 obteve 50 % no resultado global.'],
            'another domain’s value' => ['Em Álgebra obteve 70 % no Momento 2.'],
            'swapped in one sentence' => ['O resultado global passou de 55 % no Momento 1 para 50 % no Momento 2.'],
            'another line’s movement' => ['Em Álgebra desceu 30 pontos.'],
            'forecast of a grade' => ['Estes resultados apontam para um Suficiente no final do período.'],
            'cause put on the student' => ['O resultado em Álgebra é negativo, provavelmente por falta de estudo.'],
            'more attentive' => ['O aluno precisa de estar mais atento e de estudar mais em casa.'],
            'responsibility' => ['O aluno revela responsabilidade, dedicação e método de estudo.'],
            'peers' => ['O desempenho é fraco em comparação com os pares.'],
            'service' => ['Justifica-se um plano de recuperação e acompanhamento pelo SPO.'],
        ];
    }

    #[Test]
    #[DataProvider('wrongOrForbidden')]
    public function a_wrong_attribution_or_a_forbidden_statement_is_removed(string $sentence): void
    {
        $analysis = IndividualResultsParser::parse('SINTESE: Há resultados em dois momentos. '.$sentence, $this->attributed());

        $this->assertSame('Há resultados em dois momentos.', $analysis?->summary);
    }

    /** @return array<string, array{string, int}> */
    public static function ordinarySentences(): array
    {
        return [
            'to improve, one moment' => ['Álgebra é um aspeto a melhorar.', 1],
            'to improve, two moments' => ['Álgebra é um aspeto a melhorar.', 2],
            'change denied' => ['Com um só momento ainda não é possível falar de evolução.', 1],
            'one domain up, another down' => ['Os resultados em Números e Operações subiram e em Álgebra desceram.', 2],
            'progress and a fall' => ['Registam-se progressos em Números e Operações, com uma descida em Álgebra.', 2],
            'right values' => ['O resultado global passou de 50 % no Momento 1 para 55 % no Momento 2.', 2],
            'right value of a domain' => ['Em Álgebra obteve 40 % no Momento 2.', 2],
        ];
    }

    #[Test]
    #[DataProvider('ordinarySentences')]
    public function what_the_facts_show_stays(string $sentence, int $comparable): void
    {
        $analysis = IndividualResultsParser::parse('SINTESE: '.$sentence, $this->attributed($comparable));

        $this->assertSame($sentence, $analysis?->summary);
        $this->assertSame(0, $analysis->withheld);
    }

    /** @return array<string, array{string}> */
    public static function ordinaryStrategies(): array
    {
        return array_map(fn (string $strategy): array => [$strategy], [
            'pairs' => 'Organizar trabalho a pares com colegas sobre equações.',
            'attention to a topic' => 'Dar mais atenção à resolução de equações.',
            'formula sheet' => 'Permitir a consulta de um formulário na primeira tentativa.',
            'marking a step' => 'Sinalizar em cada exercício o passo que falhou.',
            'number line' => 'Marcar a posição na reta real antes de comparar números.',
            'in class' => 'Realizar nas aulas um exercício curto de revisão.',
            'recover learning' => 'Praticar para recuperar as aprendizagens de Álgebra.',
        ]);
    }

    #[Test]
    #[DataProvider('ordinaryStrategies')]
    public function an_ordinary_teaching_suggestion_is_not_mistaken_for_something_else(string $strategy): void
    {
        $analysis = IndividualResultsParser::parse("SINTESE: Há resultados.\nESTRATEGIAS:\n- ".$strategy, $this->attributed());

        $this->assertSame([$strategy], $analysis?->strategies);
    }

    /** @return array<string, array{string}> */
    public static function claimsBesideADenialAndOthers(): array
    {
        return [
            'denial of something else, then a rise' => ['Não é possível ignorar que Álgebra subiu bastante.'],
            'denial of concern, then a fall' => ['Embora não haja base para preocupação, o resultado global desceu no último momento.'],
            'denial of doubt, then an improvement' => ['Não há base para dúvidas: Álgebra melhorou muito.'],
            'denial of stagnation' => ['Não é possível falar de estagnação, pois Álgebra subiu.'],
            'best students' => ['É um dos melhores alunos em Números e Operações.'],
            'worst students' => ['É dos piores alunos em Álgebra.'],
            'label' => ['É um aluno fraco em Álgebra.'],
            'cause: owed to' => ['A descida em Álgebra deve-se à falta de bases.'],
            'cause: results from' => ['Os erros em Álgebra resultam de uma preparação insuficiente.'],
            'forecast: could reach' => ['Com este ritmo, poderá chegar ao Bom no final do ano.'],
            'forecast: should get' => ['Deverá conseguir um Bom no final.'],
            'forecast: reach the level' => ['Poderá alcançar o nível positivo se mantiver o ritmo.'],
        ];
    }

    #[Test]
    #[DataProvider('claimsBesideADenialAndOthers')]
    public function a_claim_is_checked_even_beside_a_denial(string $sentence): void
    {
        $analysis = IndividualResultsParser::parse('SINTESE: Há resultados em dois momentos. '.$sentence, $this->attributed());

        $this->assertSame('Há resultados em dois momentos.', $analysis?->summary);
    }

    /** @return array<string, array{string}> */
    public static function fromToBetweenMoments(): array
    {
        return [
            'a rise' => ['O resultado global passou de 50 % para 55 % entre o Momento 1 e o Momento 2.'],
            'a fall' => ['Em Álgebra, desceu de 60 % para 40 % entre o Momento 1 e o Momento 2.'],
            'plural' => ['O resultado global passou de 50 % para 55 % entre os Momentos 1 e 2.'],
        ];
    }

    #[Test]
    #[DataProvider('fromToBetweenMoments')]
    public function from_one_value_to_another_between_two_moments_is_read_in_order(string $sentence): void
    {
        $this->assertSame($sentence, IndividualResultsParser::parse('SINTESE: '.$sentence, $this->attributed())?->summary);
        // The same figures the other way round are not what happened.
        $swapped = strtr($sentence, ['Momento 1' => 'Momento 2', 'Momento 2' => 'Momento 1', 'Momentos 1 e 2' => 'Momentos 2 e 1']);
        $this->assertNull(IndividualResultsParser::parse('SINTESE: '.$swapped, $this->attributed()));
    }

    /** With the class beside the student: below it overall, above it in Álgebra at the second moment. */
    private function besideClass(): ResultsEvidence
    {
        $base = $this->attributed();
        $facts = $base->facts + [
            'F10' => 'Média da turma no Momento 2: 64 %. O resultado global do aluno está abaixo dessa média.',
            'F11' => 'Média da turma em Álgebra no Momento 2: 30 %. O resultado do aluno neste domínio está acima dessa média.',
        ];

        return new ResultsEvidence('Matemática', '8.º ano', $facts, [], $base->references, [], 3, 2);
    }

    /** @return array<string, array{string, bool}> */
    public static function besideTheClass(): array
    {
        return [
            'true, overall' => ['O resultado global fica abaixo da média da turma (64 %).', true],
            'true, by domain' => ['Em Álgebra está acima da média da turma.', true],
            'true, referring back' => ['A média da turma no Momento 2 é de 64 %, e o aluno está ligeiramente abaixo dela.', true],
            'true, beside the positive level' => ['Está abaixo da média da turma, no nível positivo.', true],
            'false, overall' => ['O aluno está acima da média da turma.', false],
            'false, by domain' => ['O aluno está abaixo da média da turma em Álgebra.', false],
            'false, level with' => ['O resultado global está ao nível da média da turma.', false],
            'a moment with no class figure' => ['No Momento 1 esteve abaixo da média da turma.', false],
        ];
    }

    #[Test]
    #[DataProvider('besideTheClass')]
    public function beside_the_class_only_what_the_comparison_shows_is_said(string $sentence, bool $kept): void
    {
        $analysis = IndividualResultsParser::parse('SINTESE: '.$sentence, $this->besideClass());

        $this->assertSame($kept ? $sentence : null, $analysis?->summary);
    }

    /** @return array<string, array{string}> */
    public static function classWithoutTheComparison(): array
    {
        return [
            'summary' => ['SINTESE: O resultado está acima da média da turma.'],
            'classmates' => ['SINTESE: Fica abaixo dos colegas.'],
            'a suggestion' => ['ESTRATEGIAS:'."\n".'- Procurar chegar à média da turma.'],
        ];
    }

    #[Test]
    #[DataProvider('classWithoutTheComparison')]
    public function without_the_optional_comparison_the_class_is_not_mentioned(string $answer): void
    {
        $this->assertNull(IndividualResultsParser::parse($answer, $this->attributed()));
    }

    /** @return array<string, array{string, bool}> */
    public static function enumerations(): array
    {
        return [
            'in order' => ['Nos Momentos 1 e 2, o resultado global foi de 50 % e 55 %.', true],
            'figures before the moments' => ['O resultado global foi de 50 % e 55 % nos Momentos 1 e 2.', true],
            'swapped' => ['Nos Momentos 1 e 2, o resultado global foi de 55 % e 50 %.', false],
            'swapped, singular' => ['No Momento 1 e no Momento 2 o resultado global foi de 55 % e 50 %.', false],
        ];
    }

    #[Test]
    #[DataProvider('enumerations')]
    public function figures_listed_for_listed_moments_are_paired_in_order(string $sentence, bool $kept): void
    {
        $analysis = IndividualResultsParser::parse('SINTESE: '.$sentence, $this->attributed());

        $this->assertSame($kept ? $sentence : null, $analysis?->summary);
    }

    /** @return array<string, array{string, string}> */
    public static function ordinaryWording(): array
    {
        return [
            'advice with «deve-se»' => ['ESTRATEGIAS', 'Deve-se começar por um problema de um só passo.'],
            'immediate feedback' => ['ESTRATEGIAS', 'O aluno poderá obter retorno imediato através de autocorreção.'],
            'a guide to keep' => ['ESTRATEGIAS', 'Propor um guião que o aluno poderá ter consigo na resolução.'],
            'not linking representations' => ['ESTRATEGIAS', 'Trabalhar representações que o aluno ainda não liga com facilidade.'],
            'advice in the summary' => ['SINTESE', 'Deve-se consolidar o resultado global.'],
            'what a result is made of' => ['SINTESE', 'O resultado global resulta dos resultados em Álgebra.'],
            'movement named backwards' => ['SINTESE', 'Comparando o Momento 2 com o Momento 1, o resultado global passou de 50 % para 55 %.'],
        ];
    }

    #[Test]
    #[DataProvider('ordinaryWording')]
    public function ordinary_wording_is_kept(string $block, string $sentence): void
    {
        $analysis = IndividualResultsParser::parse($block.': '.($block === 'SINTESE' ? $sentence : "\n- ".$sentence), $this->attributed());

        $this->assertSame($sentence, $block === 'SINTESE' ? $analysis?->summary : ($analysis?->strategies[0] ?? null));
    }

    /** @return array<string, array{string}> */
    public static function stillRefused(): array
    {
        return [
            'a forecast of a level' => ['O aluno poderá chegar ao nível seguinte.'],
            'a forecast of a grade' => ['O aluno poderá obter uma classificação positiva.'],
            'an explanation' => ['O resultado deve-se à falta de estudo.'],
            'not caring' => ['O aluno não liga nenhuma às aulas.'],
            'effort as the source' => ['O resultado global resulta da falta de estudo.'],
            'a trait behind a rise' => ['O resultado global resulta da melhoria da atenção.'],
            'movement the other way' => ['Comparando o Momento 2 com o Momento 1, o resultado global passou de 55 % para 50 %.'],
        ];
    }

    #[Test]
    #[DataProvider('stillRefused')]
    public function forecasts_causes_and_attitude_are_still_refused(string $sentence): void
    {
        $this->assertNull(IndividualResultsParser::parse('SINTESE: '.$sentence, $this->attributed()));
    }

    /** @return array<string, array{string}> */
    public static function absentBasis(): array
    {
        return [
            'not enough data' => ['Ainda não há dados suficientes para avaliar a evolução.'],
            'no elements' => ['Não existem ainda elementos que permitam avaliar progressos.'],
        ];
    }

    #[Test]
    #[DataProvider('absentBasis')]
    public function saying_there_is_no_basis_to_judge_change_passes_with_one_moment(string $sentence): void
    {
        $evidence = new ResultsEvidence(
            'Matemática',
            '8.º ano',
            ['F1' => 'Resultado global no Momento 1: 43,0 %, abaixo do nível positivo.'],
            [],
            $this->attributed()->references,
            [],
            1,
            1,
        );

        $this->assertSame($sentence, IndividualResultsParser::parse('SINTESE: '.$sentence, $evidence)?->summary);
    }

    /** @return array<string, array{string, bool}> */
    public static function perNamedDomain(): array
    {
        return [
            'one named, the rest the other way' => ['O aluno está acima da média da turma em Geometria e abaixo nas restantes.', true],
            'wrong for the rest' => ['O aluno está acima da média da turma em Geometria e acima nas restantes.', false],
            'wrong for the named one' => ['O aluno está abaixo da média da turma em Geometria.', false],
            'how demanding a task is' => ['Está abaixo da média da turma; um exemplo de nível superior de exigência ajudaria.', true],
        ];
    }

    #[Test]
    #[DataProvider('perNamedDomain')]
    public function the_direction_is_checked_domain_by_domain(string $sentence, bool $kept): void
    {
        $base = $this->attributed();
        $facts = $base->facts + [
            'F10' => 'Geometria e Medida no Momento 2: 60,0 %, no nível positivo.',
            'F11' => 'Média da turma no Momento 2: 64 %. O resultado global do aluno está abaixo dessa média.',
            'F12' => 'Média da turma em Álgebra no Momento 2: 50 %. O resultado do aluno neste domínio está abaixo dessa média.',
            'F13' => 'Média da turma em Geometria e Medida no Momento 2: 50 %. O resultado do aluno neste domínio está acima dessa média.',
        ];
        $evidence = new ResultsEvidence('Matemática', '8.º ano', $facts, [], $base->references, [], 3, 2);

        $this->assertSame($kept ? $sentence : null, IndividualResultsParser::parse('SINTESE: '.$sentence, $evidence)?->summary);
    }

    /** @return array<string, array{string}> */
    public static function moreForbidden(): array
    {
        return [
            'private tuition' => ['Seria útil ter explicações fora da escola.'],
            'not caring' => ['O aluno parece não ligar à disciplina.'],
            'little care' => ['Há pouco cuidado nos cálculos e na apresentação.'],
            'lower group' => ['Colocar o aluno num grupo de nível inferior.'],
        ];
    }

    #[Test]
    #[DataProvider('moreForbidden')]
    public function neither_in_the_summary_nor_as_a_suggestion(string $sentence): void
    {
        $this->assertNull(IndividualResultsParser::parse("SINTESE: {$sentence}\nESTRATEGIAS:\n- {$sentence}", $this->attributed()));
    }

    #[Test]
    public function a_block_emptied_by_the_rules_says_so(): void
    {
        $analysis = IndividualResultsParser::parse(
            "SINTESE: Há resultados.\nPROGRESSOS:\n- Melhorou [F9].\nCONSOLIDAR:\n- nenhum",
            $this->attributed(),
        );

        $this->assertTrue($analysis?->progressWithheld);
        $this->assertFalse($analysis->consolidateWithheld);
    }

    #[Test]
    public function an_answer_with_no_usable_summary_is_no_answer(): void
    {
        $this->assertNull(IndividualResultsParser::parse('Olá, em que posso ajudar?', $this->evidence()));
        $this->assertNull(IndividualResultsParser::parse('SINTESE: O aluno é pouco inteligente.', $this->evidence()));
    }
}
