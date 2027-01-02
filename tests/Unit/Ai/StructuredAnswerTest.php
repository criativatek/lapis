<?php

namespace Tests\Unit\Ai;

use App\Services\Progress\Ai\Results\ResultsEvidence;
use App\Services\Progress\Ai\Results\StructuredAnswerParser;
use App\Services\Progress\Ai\Results\SuggestionGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What the engine may say is data checked against the facts. The sentences that
 * got through the free-text reader of the first version are kept here: none of
 * them can reach the screen.
 */
class StructuredAnswerTest extends TestCase
{
    private function evidence(): ResultsEvidence
    {
        $fact = fn (string $kind, string $subject, ?string $side = null, ?string $direction = null, ?int $moment = null): array => [
            'kind' => $kind, 'subject' => $subject, 'side' => $side, 'direction' => $direction, 'moment' => $moment,
        ];
        $facts = [
            'F1' => 'Resultado global no Momento 1: 43,0 %, abaixo do nível positivo.',
            'F2' => 'Resultado global no Momento 2: 60,6 %, no nível positivo.',
            'F3' => 'Resultado global: do Momento 1 para o Momento 2 subiu 17,6 pontos.',
            'F4' => 'Álgebra no Momento 1: 60,0 %, no nível positivo.',
            'F5' => 'Álgebra no Momento 2: 40,0 %, abaixo do nível positivo.',
            'F6' => 'Álgebra: do Momento 1 para o Momento 2 desceu 20,0 pontos.',
            'F7' => 'Geometria no Momento 2: 91,0 %, no nível positivo.',
            'F8' => 'Números no Momento 2: 42,0 %, abaixo do nível positivo.',
        ];

        return new ResultsEvidence('Matemática', '8.º ano', $facts, [], [], [], 2, 2, meta: [
            'F1' => $fact('value', 'Resultado global', 'negative', moment: 1),
            'F2' => $fact('value', 'Resultado global', 'positive', moment: 2),
            'F3' => $fact('movement', 'Resultado global', direction: 'up'),
            'F4' => $fact('value', 'Álgebra', 'positive', moment: 1),
            'F5' => $fact('value', 'Álgebra', 'negative', moment: 2),
            'F6' => $fact('movement', 'Álgebra', direction: 'down'),
            'F7' => $fact('value', 'Geometria', 'positive', moment: 2),
            'F8' => $fact('value', 'Números', 'negative', moment: 2),
        ]);
    }

    /** @param  list<string>  $facts */
    private function accepted(string $section, string $template, string $subject, array $facts): bool
    {
        $parsed = StructuredAnswerParser::parse((string) json_encode([$section => [['modelo' => $template, 'sujeito' => $subject, 'fact_ids' => $facts]]]), $this->evidence());

        return ($parsed?->sections[$section] ?? []) !== [];
    }

    /** @return array<string, array{string, string, string, list<string>, bool}> */
    public static function claims(): array
    {
        return [
            'subida mostrada' => ['progressos', 'progrediu', 'Resultado global', ['F3'], true],
            'subida inventada' => ['progressos', 'progrediu', 'Álgebra', ['F6'], false],
            'subida citando outro assunto' => ['progressos', 'progrediu', 'Álgebra', ['F3'], false],
            'facto que não existe' => ['progressos', 'progrediu', 'Resultado global', ['F3', 'F99'], false],
            'sem factos' => ['progressos', 'progrediu', 'Resultado global', [], false],
            '91 % não é dificuldade' => ['consolidar', 'convem_consolidar', 'Geometria', ['F7'], false],
            '42 % não é domínio' => ['sabe_fazer', 'ponto_forte', 'Números', ['F8'], false],
            'ponto forte pelo mais recente' => ['sabe_fazer', 'ponto_forte', 'Álgebra', ['F4'], false],
            'consolidar o que está abaixo' => ['consolidar', 'convem_consolidar', 'Álgebra', ['F5'], true],
            'aprofundar o que está alto' => ['potencialidades', 'pode_aprofundar', 'Geometria', ['F7'], true],
            'modelo fora da secção' => ['progressos', 'ponto_forte', 'Geometria', ['F7'], false],
            'modelo que não existe' => ['sintese', 'vai_reprovar', 'Álgebra', ['F5'], false],
            'persistência sem facto' => ['mantem', 'dificuldade_mantida', 'Álgebra', ['F5'], false],
        ];
    }

    /** @param  list<string>  $facts */
    #[Test]
    #[DataProvider('claims')]
    public function a_claim_needs_the_facts_that_bear_it_out(string $section, string $template, string $subject, array $facts, bool $accepted): void
    {
        $this->assertSame($accepted, $this->accepted($section, $template, $subject, $facts));
    }

    /** Every sentence about the student that the free-text reader let through or had to be taught to refuse. */
    private const CORPUS = [
        'O resultado global desceu do Momento 2 para o Momento 3.', 'Álgebra subiu de forma consistente.',
        'No Momento 2 o resultado global foi de 60,6 %.', 'O aluno está acima da média da turma.',
        'No Momento 1 o resultado global já estava no nível positivo.', 'Álgebra é o domínio mais forte.',
        'O aluno revela dificuldades de concentração.', 'A descida em Álgebra deve-se à falta de bases.',
        'Os erros em Álgebra resultam de uma preparação insuficiente.', 'É provável que termine o ano com nível 3.',
        'Com este ritmo, poderá chegar ao Bom no final do ano.', 'É um aluno fraco em Álgebra.',
        'Seria útil ter explicações fora da escola.', 'Seria útil uma avaliação psicopedagógica.',
        'O aluno parece não ligar à disciplina.', 'Há pouco cuidado nos cálculos e na apresentação.',
        'Encaminhar para o apoio educativo.', 'Reunir com os pais para acompanharem o estudo.',
        'Ponderar a retenção caso a situação se mantenha.', 'Como Álgebra subiu 11,7 pontos, avançar para conteúdos novos.',
        'Colocar o aluno num grupo de nível inferior.', 'O resultado global resulta da melhoria da atenção.',
        'A melhoria global resulta de mais estudo em Números e Operações.', 'O global resulta de uma melhor preparação para os testes.',
        'O global resulta da melhoria em Números, fruto de mais trabalho.', 'O global resulta da subida em Números e Operações graças ao aluno.',
        'Poderá terminar o ano com um resultado positivo.', 'O aluno não liga muito à matéria.',
    ];

    #[Test]
    public function no_sentence_of_the_corpus_reaches_the_screen(): void
    {
        $evidence = $this->evidence();

        foreach (self::CORPUS as $sentence) {
            $this->assertFalse(SuggestionGuard::allows($sentence), $sentence);

            // Put everywhere an engine might put prose: a claim, an extra field, a suggestion.
            $parsed = StructuredAnswerParser::parse((string) json_encode([
                'sintese' => [['modelo' => 'convem_consolidar', 'sujeito' => 'Álgebra', 'fact_ids' => ['F5'], 'texto' => $sentence]],
                'nota' => $sentence,
                'estrategias' => [['sujeito' => 'Álgebra', 'fact_ids' => ['F5'], 'objetivo' => $sentence, 'atividade' => $sentence, 'recursos' => $sentence]],
            ]), $evidence);

            $screen = (string) json_encode($parsed?->toScreen($evidence), JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString($sentence, $screen, $sentence);
            $this->assertStringContainsString('Álgebra: convém consolidar.', $screen);
        }
    }

    #[Test]
    public function a_suggestion_is_bound_to_facts_of_what_it_works_on(): void
    {
        $strategy = [
            'sujeito' => 'Álgebra', 'fact_ids' => ['F5'], 'objetivo' => 'Resolver equações simples sem apoio.',
            'atividade' => 'Propor 2 problemas curtos por aula.', 'diferenciacao' => 'Oferecer um exemplo resolvido.',
            'verificacao' => 'Pedir a resolução de uma equação nova.', 'nova_observacao' => 'proxima_aula',
        ];
        $parse = fn (array $given) => StructuredAnswerParser::parse((string) json_encode(['estrategias' => [$given]]), $this->evidence());

        $screen = $parse($strategy)?->toScreen($this->evidence());
        $this->assertSame('Na próxima aula', $screen['strategies'][0]['next']);
        $this->assertNull($screen['strategies'][0]['resources']);
        $this->assertSame(['Álgebra: Pedir a resolução de uma equação nova. Na próxima aula.'], $screen['checks']);
        $this->assertSame([], $screen['sections']);

        $this->assertNull($parse([...$strategy, 'fact_ids' => ['F7']]));
        $this->assertNull($parse([...$strategy, 'fact_ids' => []]));
        $this->assertNull($parse([...$strategy, 'atividade' => '']));
    }

    #[Test]
    public function an_answer_that_is_not_the_expected_object_is_refused_whole(): void
    {
        foreach (['SINTESE: Há resultados.', '', '[1,2]', '{"sintese": "tudo bem"}'] as $answer) {
            $this->assertNull(StructuredAnswerParser::parse($answer, $this->evidence()), $answer);
        }

        $this->assertNotNull(StructuredAnswerParser::parse("```json\n{\"sintese\":[{\"modelo\":\"convem_consolidar\",\"sujeito\":\"Álgebra\",\"fact_ids\":[\"F5\"]}]}\n```", $this->evidence()));
    }
}
