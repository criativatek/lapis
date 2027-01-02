<?php

namespace Tests\Unit\Ai;

use App\Services\Progress\Ai\Results\IndividualResultsPrompt;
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
        $fact = fn (string $kind, string $subject, ?string $side = null, ?string $direction = null, ?int $moment = null, string $points = '0', ?string $value = null): array => [
            'kind' => $kind, 'subject' => $subject, 'side' => $side, 'direction' => $direction, 'moment' => $moment,
            ...($value === null ? [] : ['value' => $value]),
            ...($kind === 'movement' ? ['moment' => 2, 'from' => 1, 'points' => $points] : []),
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
            // An earlier moment: two steps in the same sense are what makes a direction.
            'F9' => 'Resultado global no Momento 0: 30,0 %, abaixo do nível positivo.',
            'F10' => 'Álgebra no Momento 0: 80,0 %, no nível positivo.',
        ];

        return new ResultsEvidence('Matemática', '8.º ano', $facts, [], [], [], 2, 2, meta: [
            'F1' => $fact('value', 'Resultado global', 'negative', moment: 1, value: '43.0'),
            'F2' => $fact('value', 'Resultado global', 'positive', moment: 2, value: '60.6'),
            'F3' => $fact('movement', 'Resultado global', direction: 'up', points: '17.6'),
            'F4' => $fact('value', 'Álgebra', 'positive', moment: 1, value: '60.0'),
            'F5' => $fact('value', 'Álgebra', 'negative', moment: 2, value: '40.0'),
            'F6' => $fact('movement', 'Álgebra', direction: 'down', points: '20'),
            'F7' => $fact('value', 'Geometria', 'positive', moment: 2, value: '91.0'),
            'F8' => $fact('value', 'Números', 'negative', moment: 2, value: '42.0'),
            'F9' => $fact('value', 'Resultado global', 'negative', moment: 0, value: '30.0'),
            'F10' => $fact('value', 'Álgebra', 'positive', moment: 0, value: '80.0'),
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
            'subida mostrada' => ['progressos', 'progresso_consistente', 'Resultado global', ['F3'], true],
            'subida inventada' => ['progressos', 'progresso_consistente', 'Álgebra', ['F6'], false],
            'subida citando outro assunto' => ['progressos', 'progresso_consistente', 'Álgebra', ['F3'], false],
            'facto que não existe' => ['progressos', 'progresso_consistente', 'Resultado global', ['F3', 'F99'], false],
            'sem factos' => ['progressos', 'progresso_consistente', 'Resultado global', [], false],
            '91 % não é dificuldade' => ['consolidar', 'convem_consolidar', 'Geometria', ['F7'], false],
            '42 % não é domínio' => ['sabe_fazer', 'ponto_forte', 'Números', ['F8'], false],
            'ponto forte pelo mais recente' => ['sabe_fazer', 'ponto_forte', 'Álgebra', ['F4'], false],
            'consolidar o que está abaixo' => ['consolidar', 'convem_consolidar', 'Álgebra', ['F5'], true],
            'aprofundar o que está alto' => ['potencialidades', 'pode_aprofundar', 'Geometria', ['F7'], true],
            'modelo fora da secção' => ['progressos', 'ponto_forte', 'Geometria', ['F7'], false],
            'modelo que não existe' => ['sintese', 'vai_reprovar', 'Álgebra', ['F5'], false],
            'persistência sem facto' => ['mantem', 'dificuldade_mantida', 'Álgebra', ['F5'], false],
            'consolidar sem citar o resultado mais recente' => ['consolidar', 'convem_consolidar', 'Álgebra', ['F4'], false],
            'descida mostrada' => ['consolidar', 'regressao', 'Álgebra', ['F6'], true],
            'descida inventada' => ['consolidar', 'regressao', 'Resultado global', ['F3'], false],
            // Um resultado sem movimento (uma aprendizagem, um elemento) nunca «progrediu».
            'um só resultado não progride' => ['progressos', 'progresso_consistente', 'Geometria', ['F7'], false],
            'o global não é um saber' => ['sabe_fazer', 'ponto_forte', 'Resultado global', ['F2'], false],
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
    public function the_families_the_first_reader_refused_stay_refused_in_a_suggestion(): void
    {
        foreach ([
            'Trabalhar a Álgebra para o aluno deixar de estar abaixo da turma.',
            'Acompanhar a posição na turma em Álgebra.',
            'Comparar o trabalho em comparação com os colegas para o aproximar.',
            'Propor tarefas até ficar ao nível da turma.',
            'Reforçar a autoconfiança do aluno, que revela falta de confiança.',
            'Trabalhar hábitos de estudo e métodos de trabalho, que são fracos.',
            'Referenciar o aluno e pedir consulta de desenvolvimento.',
            'Pedir acompanhamento especializado no SPO.',
            'Pedir que o aluno estude mais e participe mais nas aulas.',
            'O aluno precisa de mais atenção nas aulas.',
            'Treinar a Álgebra, dado que as suas capacidades são limitadas.',
            'Definir objetivos para atribuir nível 3 no final.',
            'Trabalhar para um Suficiente.',
            'Rever o trabalho de organização pessoal do aluno.',
            'Dar apoio ao aluno, que é pouco organizado.',
            'Reforçar a matéria porque o aluno não estuda.',
        ] as $sentence) {
            $this->assertFalse(SuggestionGuard::allows($sentence), $sentence);
        }

        foreach ([
            'Partilhar com o encarregado de educação o objetivo da semana.',
            'Organizar trabalho em pares com colegas.',
            'Propor uma tarefa de autonomia, com escolha do problema.',
            'Rever equações com o aluno.',
        ] as $sentence) {
            $this->assertTrue(SuggestionGuard::allows($sentence), $sentence);
        }
    }

    #[Test]
    public function a_movement_is_said_with_how_far_and_between_which_moments(): void
    {
        $evidence = $this->evidence();
        $parsed = StructuredAnswerParser::parse((string) json_encode([
            'progressos' => [['modelo' => 'progresso_consistente', 'sujeito' => 'Resultado global', 'fact_ids' => ['F3']]],
            'consolidar' => [['modelo' => 'regressao', 'sujeito' => 'Álgebra', 'fact_ids' => ['F6']]],
            'estrategias' => array_fill(0, 3, ['sujeito' => 'Álgebra', 'fact_ids' => ['F5'], 'objetivo' => 'Resolver equações simples.', 'atividade' => 'Propor problemas curtos.', 'verificacao' => 'Pedir um problema novo;', 'nova_observacao' => 'proxima_aula']),
        ]), $evidence);
        $screen = $parsed?->toScreen($evidence);

        $this->assertSame('Resultado global: progresso consistente, com mudança de nível na escala: os resultados subiram em cada um dos 2 passos mais recentes, de 30,0 % no Momento 0 para 60,6 % no Momento 2 (variação de 30,6 pontos percentuais).', $screen['sections'][0]['lines'][0]['text']);
        $this->assertSame('Álgebra: regressão, com mudança de nível na escala: os resultados desceram em cada um dos 2 passos mais recentes, de 80,0 % no Momento 0 para 40,0 % no Momento 2 (variação de 40 pontos percentuais).', $screen['sections'][1]['lines'][0]['text']);
        // The same proposal three times is one, and its check is punctuated once.
        $this->assertCount(1, $screen['strategies']);
        $this->assertSame(['Álgebra: Pedir um problema novo. Na próxima aula.'], $screen['checks']);
    }

    #[Test]
    public function oscillation_is_said_only_of_the_subject_that_oscillates(): void
    {
        $base = $this->evidence();
        $evidence = new ResultsEvidence('Matemática', '8.º ano', $base->facts, [], [], [], 2, 2, oscillates: true, meta: $base->meta, oscillating: ['Álgebra']);
        $screen = StructuredAnswerParser::parse((string) json_encode([
            'progressos' => [['modelo' => 'progresso_consistente', 'sujeito' => 'Resultado global', 'fact_ids' => ['F3']]],
            'consolidar' => [['modelo' => 'regressao', 'sujeito' => 'Álgebra', 'fact_ids' => ['F6']]],
        ]), $evidence)?->toScreen($evidence);

        $this->assertStringNotContainsString('oscilações', $screen['sections'][0]['lines'][0]['text']);
        $this->assertStringEndsWith(', com oscilações entre elementos.', $screen['sections'][1]['lines'][0]['text']);
    }

    #[Test]
    public function the_action_sections_keep_what_the_synthesis_already_says(): void
    {
        $claim = fn (string $template, string $subject, string $fact): array => ['modelo' => $template, 'sujeito' => $subject, 'fact_ids' => [$fact]];
        $evidence = $this->evidence();
        $screen = StructuredAnswerParser::parse((string) json_encode([
            'sintese' => [$claim('convem_consolidar', 'Álgebra', 'F5'), $claim('progresso_consistente', 'Resultado global', 'F3'), $claim('ponto_forte', 'Geometria', 'F7')],
            'sabe_fazer' => [$claim('ponto_forte', 'Geometria', 'F7')],
            'progressos' => [$claim('progresso_consistente', 'Resultado global', 'F3')],
            'consolidar' => [$claim('convem_consolidar', 'Álgebra', 'F5'), $claim('convem_consolidar', 'Números', 'F8')],
        ]), $evidence)?->toScreen($evidence);

        $sections = array_column($screen['sections'], 'lines', 'key');
        $this->assertSame(['sintese', 'progressos', 'consolidar'], array_keys($sections));
        $this->assertCount(2, $sections['consolidar']);
        $this->assertCount(1, $sections['progressos']);
    }

    #[Test]
    public function only_a_stable_result_at_the_positive_level_is_something_the_student_can_do(): void
    {
        $meta = fn (string $side): array => [
            'F1' => ['kind' => 'value', 'subject' => 'Álgebra', 'side' => $side, 'direction' => null, 'moment' => 2],
            'F2' => ['kind' => 'trend', 'subject' => 'Álgebra', 'side' => null, 'direction' => 'stable', 'moment' => null],
        ];
        $answer = (string) json_encode(['sabe_fazer' => [['modelo' => 'estavel', 'sujeito' => 'Álgebra', 'fact_ids' => ['F2']]]]);

        foreach (['negative' => 0, 'positive' => 1] as $side => $kept) {
            $evidence = new ResultsEvidence('Matemática', '8.º ano', ['F1' => 'a', 'F2' => 'b'], [], [], [], 2, 3, meta: $meta($side));
            $this->assertCount($kept, StructuredAnswerParser::parse($answer, $evidence)?->sections['sabe_fazer'] ?? [], $side);
        }
    }

    #[Test]
    public function the_overall_result_left_out_of_what_the_student_can_do_is_counted(): void
    {
        $parsed = StructuredAnswerParser::parse((string) json_encode([
            'sabe_fazer' => [['modelo' => 'ponto_forte', 'sujeito' => 'Resultado global', 'fact_ids' => ['F2']], ['modelo' => 'ponto_forte', 'sujeito' => 'Geometria', 'fact_ids' => ['F7']]],
        ]), $this->evidence());

        $this->assertSame(1, $parsed?->withheld);
    }

    #[Test]
    public function a_rise_followed_by_a_pause_is_neither_an_irregular_line_nor_consistent_progress(): void
    {
        $fact = fn (string $kind, ?string $direction, int $moment = 3, ?string $value = null): array => [
            'kind' => $kind, 'subject' => 'Álgebra', 'side' => null, 'direction' => $direction, 'moment' => $moment, 'from' => 2, 'points' => '0',
            ...($value === null ? [] : ['value' => $value]),
        ];
        $evidence = new ResultsEvidence('Matemática', '8.º ano', ['F1' => 'a', 'F2' => 'b', 'F3' => 'c', 'F4' => 'd', 'F5' => 'e'], [], [], [], 3, 3, meta: [
            'F1' => $fact('movement', 'up', 2), 'F2' => $fact('movement', 'flat'), 'F3' => $fact('trend', 'variable'),
            'F4' => $fact('value', null, 1, '55.0'), 'F5' => $fact('value', null, 2, '60.0'), 'F6' => $fact('value', null, 3, '60.0'),
        ]);
        $parsed = StructuredAnswerParser::parse((string) json_encode([
            'sintese' => [['modelo' => 'variacao', 'sujeito' => 'Álgebra', 'fact_ids' => ['F4']]],
            'progressos' => [['modelo' => 'progresso_consistente', 'sujeito' => 'Álgebra', 'fact_ids' => ['F1']]],
            'consolidar' => [['modelo' => 'percurso_irregular', 'sujeito' => 'Álgebra', 'fact_ids' => ['F3']]],
        ]), $evidence);

        $this->assertSame([], $parsed?->sections['progressos']);
        $this->assertSame([], $parsed?->sections['consolidar']);
        $this->assertCount(1, $parsed?->sections['sintese'] ?? []);
    }

    #[Test]
    public function a_movement_rests_on_every_step_of_the_line(): void
    {
        $step = fn (int $from, string $points): array => ['kind' => 'movement', 'subject' => 'Álgebra', 'side' => null, 'direction' => 'down', 'moment' => $from + 1, 'from' => $from, 'points' => $points];
        $evidence = new ResultsEvidence('Matemática', '8.º ano', ['F1' => 'a', 'F2' => 'b'], [], [], [], 3, 3, meta: [
            'F1' => $step(1, '10'), 'F2' => $step(2, '11.1'),
            ...array_combine(['F3', 'F4', 'F5'], array_map(fn (int $moment, string $value): array => ['kind' => 'value', 'subject' => 'Álgebra', 'side' => null, 'direction' => null, 'moment' => $moment, 'value' => $value, 'level' => $moment === 3 ? 3 : 4], [1, 2, 3], ['80.0', '70.0', '58.9'])),
        ]);
        $screen = StructuredAnswerParser::parse((string) json_encode(['consolidar' => [['modelo' => 'regressao', 'sujeito' => 'Álgebra', 'fact_ids' => ['F1']]]]), $evidence)?->toScreen($evidence);

        $this->assertSame(['F1', 'F3', 'F4', 'F5', 'F2'], $screen['sections'][0]['lines'][0]['facts']);
    }

    #[Test]
    public function a_refused_conclusion_that_is_on_screen_elsewhere_is_not_called_unfounded(): void
    {
        $parsed = StructuredAnswerParser::parse((string) json_encode([
            'sintese' => [['modelo' => 'ponto_forte', 'sujeito' => 'Resultado global', 'fact_ids' => ['F2']]],
            'sabe_fazer' => [['modelo' => 'ponto_forte', 'sujeito' => 'Resultado global', 'fact_ids' => ['F2']]],
        ]), $this->evidence());

        $this->assertSame(0, $parsed?->withheld);
        $this->assertStringContainsString('«sabe_fazer» não aceita o sujeito «Resultado global»', IndividualResultsPrompt::text());
    }

    #[Test]
    public function consolidate_says_movement_and_action_in_one_line_per_subject_and_leaves_none_out(): void
    {
        $claim = fn (string $template, string $subject, string $fact): array => ['modelo' => $template, 'sujeito' => $subject, 'fact_ids' => [$fact]];
        $evidence = $this->evidence();
        $screen = StructuredAnswerParser::parse((string) json_encode(['consolidar' => [
            $claim('convem_consolidar', 'Álgebra', 'F5'), $claim('regressao', 'Álgebra', 'F6'), $claim('convem_consolidar', 'Números', 'F8'),
            $claim('convem_confirmar', 'Geometria', 'F7'), $claim('convem_confirmar', 'Resultado global', 'F2'),
        ]]), $evidence)?->toScreen($evidence);

        $lines = array_column($screen['sections'][0]['lines'], 'text');
        $this->assertCount(4, $lines);
        $this->assertSame('Álgebra: regressão, com mudança de nível na escala: os resultados desceram em cada um dos 2 passos mais recentes, de 80,0 % no Momento 0 para 40,0 % no Momento 2 (variação de 40 pontos percentuais); convém consolidar.', $lines[0]);
        $this->assertSame(0, $screen['withheld']);
        $this->assertSame(0, $screen['over_limit']);
    }

    #[Test]
    public function the_ceiling_of_a_section_is_said_as_a_ceiling(): void
    {
        $claim = fn (string $template, string $subject, string $fact): array => ['modelo' => $template, 'sujeito' => $subject, 'fact_ids' => [$fact]];
        $evidence = $this->evidence();
        $parsed = StructuredAnswerParser::parse((string) json_encode(['sintese' => [
            $claim('convem_confirmar', 'Resultado global', 'F2'), $claim('convem_confirmar', 'Álgebra', 'F5'),
            $claim('convem_confirmar', 'Geometria', 'F7'),
            // Fourth and fifth: the synthesis is full.
            $claim('convem_confirmar', 'Números', 'F8'), $claim('ponto_forte', 'Geometria', 'F7'),
        ]]), $evidence);

        $this->assertCount(3, $parsed?->sections['sintese'] ?? []);
        // The 42 % is below the positive level: it reaches «O que consolidar» though the synthesis cut it.
        $consolidate = array_column($parsed->toScreen($evidence)['sections'], 'lines', 'key')['consolidar'];
        $this->assertContains('Números: convém confirmar com nova evidência.', array_column($consolidate, 'text'));
        $this->assertSame(0, $parsed->withheld);
        // Only what is nowhere on screen counts as left out.
        $this->assertSame(1, $parsed->overLimit);
    }

    #[Test]
    public function only_difficulties_are_free_of_the_ceiling_in_consolidate_and_they_come_first(): void
    {
        $value = fn (string $subject, string $side): array => ['kind' => 'value', 'subject' => $subject, 'side' => $side, 'direction' => null, 'moment' => 2];
        $facts = [];
        $meta = [];

        foreach (['A' => 'positive', 'B' => 'positive', 'C' => 'positive', 'D' => 'positive', 'E' => 'negative', 'F' => 'negative', 'G' => 'negative', 'H' => 'negative'] as $subject => $side) {
            $facts['F'.(count($facts) + 1)] = $subject;
            $meta['F'.count($facts)] = $value($subject, $side);
        }

        // A positive subject that also rose is still not a difficulty.
        $facts['F9'] = 'A';
        $meta['F9'] = ['kind' => 'movement', 'subject' => 'A', 'side' => null, 'direction' => 'up', 'moment' => 2, 'from' => 1, 'points' => '5'];
        $evidence = new ResultsEvidence('Matemática', '8.º ano', $facts, [], [], [], 2, 2, meta: $meta);
        $claims = array_map(fn (string $id): array => ['modelo' => 'convem_confirmar', 'sujeito' => $meta[$id]['subject'], 'fact_ids' => [$id]], ['F1', 'F2', 'F3', 'F4', 'F5', 'F6', 'F7', 'F8']);

        $screen = StructuredAnswerParser::parse((string) json_encode(['consolidar' => $claims]), $evidence)?->toScreen($evidence);
        $subjects = array_map(fn (array $line): string => mb_substr($line['text'], 0, 1), $screen['sections'][0]['lines']);

        $this->assertSame(['E', 'F', 'G', 'H', 'A', 'B', 'C'], $subjects);
        $this->assertSame(1, $screen['over_limit']);
        $this->assertStringContainsString('não contam para esse limite', IndividualResultsPrompt::text());
    }

    #[Test]
    public function the_copy_from_the_synthesis_does_not_push_progress_over_its_ceiling(): void
    {
        $facts = [];
        $meta = [];

        // Four subjects going up in two steps each; the first fact of each is cited.
        foreach (['A', 'B', 'C', 'D'] as $position => $subject) {
            foreach (['62.0', '68.0', '74.0'] as $moment => $value) {
                $id = 'F'.($position * 3 + $moment + 1);
                $facts[$id] = $subject;
                $meta[$id] = ['kind' => 'value', 'subject' => $subject, 'side' => 'positive', 'direction' => null, 'moment' => $moment + 1, 'value' => $value, 'level' => $moment === 2 ? 4 : 3];
            }
        }

        $evidence = new ResultsEvidence('Matemática', '8.º ano', $facts, [], [], [], 3, 3, meta: $meta);
        $claim = fn (string $subject, string $fact): array => ['modelo' => 'progresso_consistente', 'sujeito' => $subject, 'fact_ids' => [$fact]];
        $parsed = StructuredAnswerParser::parse((string) json_encode([
            'sintese' => [$claim('D', 'F10')],
            'progressos' => [$claim('A', 'F1'), $claim('B', 'F4'), $claim('C', 'F7')],
        ]), $evidence);

        $this->assertCount(3, $parsed?->sections['progressos'] ?? []);
        $this->assertSame(0, $parsed->overLimit);
    }

    #[Test]
    public function an_action_said_only_in_the_synthesis_reaches_its_section(): void
    {
        $evidence = $this->evidence();
        $screen = StructuredAnswerParser::parse((string) json_encode(['sintese' => [
            ['modelo' => 'convem_consolidar', 'sujeito' => 'Álgebra', 'fact_ids' => ['F5']],
            ['modelo' => 'progresso_consistente', 'sujeito' => 'Resultado global', 'fact_ids' => ['F3']],
            ['modelo' => 'ponto_forte', 'sujeito' => 'Geometria', 'fact_ids' => ['F7']],
        ]]), $evidence)?->toScreen($evidence);

        $this->assertSame(['sintese', 'progressos', 'consolidar'], array_column($screen['sections'], 'key'));
        $this->assertSame('Álgebra: convém consolidar.', $screen['sections'][2]['lines'][0]['text']);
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
