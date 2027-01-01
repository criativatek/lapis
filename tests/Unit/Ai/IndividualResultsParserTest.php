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

    #[Test]
    public function an_answer_with_no_usable_summary_is_no_answer(): void
    {
        $this->assertNull(IndividualResultsParser::parse('Olá, em que posso ajudar?', $this->evidence()));
        $this->assertNull(IndividualResultsParser::parse('SINTESE: O aluno é pouco inteligente.', $this->evidence()));
    }
}
