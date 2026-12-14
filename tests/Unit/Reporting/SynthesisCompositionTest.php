<?php

namespace Tests\Unit\Reporting;

use App\Models\Report;
use App\Models\ReportScopeKind;
use App\Models\ReportType;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\ReportCapabilities;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\SectionComposer;
use App\Services\Reporting\Sections\Synthesis\SynthesisActivitiesComposer;
use App\Services\Reporting\Sections\Synthesis\SynthesisGoalsComposer;
use App\Services\Reporting\Sections\Synthesis\SynthesisInterventionsComposer;
use App\Services\Reporting\Sections\Synthesis\SynthesisMeasuresComposer;
use App\Services\Reporting\Sections\Synthesis\SynthesisNextStepsComposer;
use App\Services\Reporting\Sections\Synthesis\SynthesisObservationsComposer;
use App\Services\Reporting\Sections\Synthesis\SynthesisScopeComposer;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A COMPOSIÇÃO DAS SÍNTESES DE AVALIAÇÃO (E13, contributo 1, decisão 1): o texto de cada
 * secção é uma função pura dos factos — o mesmo texto, letra a letra, para os mesmos
 * factos —, diz o que foi registado e mais nada. Sem factos, sem conclusões; sem
 * apreciação registada, «Não avaliada»; e o número de sessões nunca vira eficácia.
 */
class SynthesisCompositionTest extends TestCase
{
    /**
     * Palavras de conclusão que os registos do fixture não contêm: nenhuma pode aparecer
     * num texto composto a partir deles.
     */
    private const CONCLUSIONS = [
        'eficaz', 'eficácia', 'progress', 'progrediu', 'melhor', 'piorou', 'evolução',
        'sucesso', 'positiv', 'negativ', 'excelente', 'favorável', 'regular', 'insuficiente',
        'consolidou', 'adquiriu', 'conseguiu', 'demonstr', 'revela',
    ];

    /**
     * @return array<string, mixed>
     */
    private function facts(): array
    {
        return [
            'available' => true,
            'origin' => 'live',
            'student' => ['identification' => 'Aluno Fictício'],
            'author' => ['name' => 'Professora Fictícia'],
            'accompaniment' => ['responsibility_label' => 'Apoio direto', 'starts_on' => '2026-09-14', 'ends_on' => null],
            'interval' => ['from' => '2026-09-14', 'to' => '2026-10-15', 'label' => '14/09/2026 a 15/10/2026'],
            'sessions' => [
                'foreseen' => 10,
                'recorded' => 6,
                'by_status' => ['done' => 3, 'partial' => 1, 'not_held' => 2, 'planned' => 0],
                'not_held_reasons' => [['label' => 'Docente ausente', 'count' => 1]],
                'not_held_reasons_not_shown' => 1,
                'without_record' => 4,
                'presence' => ['present' => 2, 'partial' => 1, 'absent' => 1],
                'own_sessions' => 4,
                'rows' => [
                    ['date' => '2026-09-22', 'status' => 'done', 'status_label' => 'Realizada', 'presence_label' => 'Presente', 'appraisal_label' => 'Com dificuldade', 'reason_label' => null, 'professional' => 'Professora Fictícia'],
                    ['date' => '2026-10-06', 'status' => 'not_held', 'status_label' => 'Não realizada', 'presence_label' => null, 'appraisal_label' => null, 'reason_label' => 'Docente ausente', 'professional' => 'Professora Fictícia'],
                ],
            ],
            'tags' => [['label' => 'Reeducação da leitura', 'sessions' => 2], ['label' => 'Jogos de memória', 'sessions' => 1]],
            'appraisals' => [
                'counts' => [['label' => 'Com dificuldade', 'count' => 1], ['label' => 'Com algum apoio', 'count' => 1]],
                'sequence' => [['date' => '2026-09-22', 'label' => 'Com dificuldade'], ['date' => '2026-09-29', 'label' => 'Com algum apoio']],
            ],
            'observations' => [
                ['date' => '2026-09-22', 'professional' => 'Professora Fictícia', 'is_own' => true, 'text' => 'Leu o texto com pausas.'],
            ],
            'next_steps' => [
                ['date' => '2026-10-13', 'professional' => 'Professora Fictícia', 'is_own' => true, 'text' => 'Retomar a leitura em voz alta.'],
                ['date' => '2026-09-22', 'professional' => 'Professora Fictícia', 'is_own' => true, 'text' => 'Preparar textos curtos.'],
            ],
            'goals' => [[
                'description' => 'Ler textos curtos',
                'area_label' => 'Leitura',
                'status_label' => 'Em curso',
                'starts_on' => '2026-09-20',
                'due_on' => null,
                'author' => 'Professora Fictícia',
                'is_own' => true,
                'full' => true,
                'indicator_label' => 'Escala qualitativa',
                'sessions_worked' => 2,
                'observations' => [
                    ['date' => '2026-10-01', 'value_label' => null, 'scale_label' => 'Emergente', 'autonomy_label' => 'Apoio frequente', 'performance_label' => null, 'note' => null, 'professional' => 'Professora Fictícia'],
                    ['date' => '2026-10-12', 'value_label' => null, 'scale_label' => 'Em desenvolvimento', 'autonomy_label' => 'Apoio pontual', 'performance_label' => null, 'note' => 'Sem ajuda no início.', 'professional' => 'Colega Fictícia'],
                ],
                'reviews' => [['date' => '2026-10-05', 'decision_label' => 'Manter', 'grounds' => 'Manter o plano.']],
            ]],
            'measures' => [[
                'designation' => 'Apoio tutorial específico (Seletiva)',
                'adaptation' => null,
                'status_label' => 'Em curso',
                'started_on' => '2026-09-20',
                'expected_end_on' => '2027-06-30',
                'concluded_on' => null,
                'detail' => true,
                'strategy' => 'Leitura orientada',
                'reviews' => [[
                    'date' => '2026-10-10',
                    'implementation_label' => 'Como previsto',
                    'effectiveness_label' => null,
                    'adequacy_label' => 'Continua adequada às necessidades',
                    'decision_label' => 'Manter',
                    'notes' => 'Aplicada nas duas sessões semanais.',
                ]],
                'anchor' => 'accompaniment',
                'history' => false,
                'class_label' => null,
            ]],
            'measures_not_for_reports' => 0,
            'strategies' => [['source' => 'measure', 'context' => 'Outra medida', 'text' => 'Leitura orientada']],
        ];
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function body(SectionComposer $composer, array $facts): ?string
    {
        return $this->compose($composer, $facts)->body;
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function compose(SectionComposer $composer, array $facts): ComposedSection
    {
        $report = new Report;
        $report->type = ReportType::AccompanimentSynthesis;
        $report->scope_kind = ReportScopeKind::DateRange;
        $report->scope_label = '14/09/2026 a 15/10/2026';

        return $composer->compose(new ReportContext(
            report: $report,
            facts: $facts,
            identity: [],
            capabilities: $this->createStub(ReportCapabilities::class),
            generatedOn: Carbon::parse('2026-10-15 12:00:00'),
        ));
    }

    /**
     * @return list<SectionComposer>
     */
    private function composers(): array
    {
        return [
            new SynthesisScopeComposer, new SynthesisInterventionsComposer, new SynthesisActivitiesComposer, new SynthesisGoalsComposer,
            new SynthesisMeasuresComposer, new SynthesisObservationsComposer, new SynthesisNextStepsComposer,
        ];
    }

    #[Test]
    public function the_interventions_are_counted_word_for_word(): void
    {
        $this->assertSame(
            "Pelo horário dos apoios de todos os profissionais, e não só dos de quem preparou esta síntese, estavam previstas 10 sessões com o aluno, em dias letivos do intervalo.\n\n"
            .'Foram registadas 6 sessões: 3 realizadas, 1 parcialmente realizada e 2 não realizadas (motivos: Docente ausente — 1). '
            ."O motivo de 1 sessão não realizada registada por outro profissional não se inclui.\n\n"
            ."4 sessões previstas pelo horário não têm registo.\n\n"
            .'Nas 4 sessões realizadas, total ou parcialmente, o aluno esteve presente em 2, com presença parcial em 1 e ausente em 1.',
            $this->body(new SynthesisInterventionsComposer, $this->facts()),
        );
    }

    #[Test]
    public function a_goal_shows_the_first_and_the_last_observation_side_by_side_without_calling_it_progress(): void
    {
        $this->assertSame(
            '«Ler textos curtos» — Leitura; Em curso; desde 20/09/2026; registado por Professora Fictícia. '
            .'Trabalhado em 2 sessões do intervalo. '
            .'2 observações registadas. Primeira, a 01/10/2026: escala «Emergente», autonomia «Apoio frequente». '
            .'Última, a 12/10/2026: escala «Em desenvolvimento», autonomia «Apoio pontual», nota «Sem ajuda no início.» '
            .'Revisões no intervalo: 05/10/2026 — Manter (fundamento: «Manter o plano.»).',
            $this->body(new SynthesisGoalsComposer, $this->facts()),
        );
    }

    #[Test]
    public function a_measure_is_reported_as_recorded_and_an_absent_appraisal_reads_not_assessed(): void
    {
        $this->assertSame(
            "Apoio tutorial específico (Seletiva) (ligada ao aluno no acompanhamento; Em curso)\n"
            ."— Previsto: Desde 20/09/2026, vigência até 30/06/2027. Estratégia registada: «Leitura orientada».\n"
            ."— Registado sobre a aplicação: Revisão de 10/10/2026: implementação — Como previsto.\n"
            .'— Apreciação da eficácia: Revisão de 10/10/2026: apreciação — Não avaliada; adequação — Continua adequada às necessidades; '
            .'decisão — Manter; fundamento: «Aplicada nas duas sessões semanais.»',
            $this->body(new SynthesisMeasuresComposer, $this->facts()),
        );

        $facts = $this->facts();
        $facts['measures'][0]['reviews'] = [];

        $this->assertStringEndsWith(
            "\n— Registado sobre a aplicação: Sem informação registada sobre a aplicação.\n— Apreciação da eficácia: Não avaliada.",
            (string) $this->body(new SynthesisMeasuresComposer, $facts),
        );
    }

    /** EE06: o bloco «Adaptação curricular», como a estratégia — só os elementos escritos, tal como escritos. */
    #[Test]
    public function the_content_of_a_curricular_adaptation_is_quoted_as_written(): void
    {
        $facts = $this->facts();
        $facts['measures'][0]['curricular_adaptation'] = ['changes' => 'Textos mais curtos', 'expectations' => null, 'strategies' => 'Leitura orientada', 'assessment' => 'Resposta curta'];

        $this->assertStringContainsString(
            'O que se adapta: «Textos mais curtos». Como se avalia: «Resposta curta». Estratégia registada: «Leitura orientada».',
            (string) $this->body(new SynthesisMeasuresComposer, $facts),
        );
    }

    #[Test]
    public function observations_and_next_steps_quote_what_was_written(): void
    {
        $this->assertSame(
            "Apreciação qualitativa registada em 2 sessões: Com dificuldade — 1; Com algum apoio — 1.\n\n"
            ."Pela ordem das sessões: 22/09/2026 — Com dificuldade; 29/09/2026 — Com algum apoio.\n\n"
            ."Observações registadas nas sessões:\n— 22/09/2026 (Professora Fictícia): «Leu o texto com pausas.»",
            $this->body(new SynthesisObservationsComposer, $this->facts()),
        );

        // Parte do ÚLTIMO registo.
        $this->assertSame(
            "Últimos próximos passos registados, a 13/10/2026 (Professora Fictícia):\n\nRetomar a leitura em voz alta.",
            $this->body(new SynthesisNextStepsComposer, $this->facts()),
        );
    }

    #[Test]
    public function the_same_facts_always_compose_the_same_text(): void
    {
        foreach ($this->composers() as $composer) {
            $this->assertSame($this->body($composer, $this->facts()), $this->body($composer, $this->facts()), $composer::class);
        }
    }

    #[Test]
    public function no_conclusion_words_reach_a_text_composed_from_records_that_do_not_contain_them(): void
    {
        foreach ($this->composers() as $composer) {
            // O rótulo do bloco (EE21) diz de que se fala; não conclui nada.
            $text = mb_strtolower(str_replace('Apreciação da eficácia: ', '', (string) $this->body($composer, $this->facts())));

            foreach (self::CONCLUSIONS as $word) {
                $this->assertStringNotContainsString($word, $text, $composer::class." escreveu «{$word}».");
            }
        }
    }

    #[Test]
    public function many_sessions_never_become_efficacy(): void
    {
        $facts = $this->facts();
        $facts['sessions']['recorded'] = 40;
        $facts['sessions']['by_status'] = ['done' => 40, 'partial' => 0, 'not_held' => 0, 'planned' => 0];
        $facts['sessions']['presence'] = ['present' => 40, 'partial' => 0, 'absent' => 0];
        $facts['measures'][0]['reviews'] = [];

        $all = mb_strtolower(implode("\n", array_map(fn (SectionComposer $composer): string => (string) $this->body($composer, $facts), $this->composers())));
        $this->assertStringContainsString('apreciação da eficácia: não avaliada', $all);
        $all = str_replace('apreciação da eficácia: ', '', $all);

        $this->assertStringContainsString('40 realizadas', $all);

        foreach (['eficaz', 'eficácia', 'resultou', 'favorável', 'evolução', 'progress', 'melhor', 'sucesso'] as $word) {
            $this->assertStringNotContainsString($word, $all);
        }
    }

    #[Test]
    public function without_facts_nothing_is_concluded(): void
    {
        $empty = [
            'available' => true,
            'student' => ['identification' => 'Aluno Fictício'],
            'author' => ['name' => 'Professora Fictícia'],
            'interval' => ['from' => '2026-09-14', 'to' => '2026-10-15', 'label' => '14/09/2026 a 15/10/2026'],
            'sessions' => ['foreseen' => 0, 'recorded' => 0, 'by_status' => [], 'presence' => [], 'rows' => []],
            'tags' => [], 'appraisals' => ['counts' => [], 'sequence' => []], 'observations' => [], 'next_steps' => [],
            'goals' => [], 'measures' => [], 'measures_not_for_reports' => 0, 'strategies' => [],
        ];

        $this->assertSame('Não há sessões registadas com o aluno no intervalo.', $this->body(new SynthesisInterventionsComposer, $empty));

        foreach ([new SynthesisActivitiesComposer, new SynthesisGoalsComposer, new SynthesisMeasuresComposer, new SynthesisObservationsComposer, new SynthesisNextStepsComposer] as $composer) {
            $this->assertNull($this->body($composer, $empty), $composer::class);
        }

        $this->assertNull($this->body(new SynthesisScopeComposer, ['available' => false]));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function closingPunctuation(): array
    {
        return [
            'ponto' => ['Aplicada nas duas sessões.', '; fundamento: «Aplicada nas duas sessões.»'],
            'exclamação' => ['Resultou bem!', '; fundamento: «Resultou bem!»'],
            'interrogação' => ['Manter até quando?', '; fundamento: «Manter até quando?»'],
            'reticências' => ['A rever em janeiro…', '; fundamento: «A rever em janeiro…»'],
            'sem pontuação' => ['Aplicada nas duas sessões', '; fundamento: «Aplicada nas duas sessões».'],
        ];
    }

    #[Test]
    #[DataProvider('closingPunctuation')]
    public function a_quoted_ground_never_doubles_the_final_punctuation(string $grounds, string $expected): void
    {
        $facts = $this->facts();
        $facts['measures'][0]['reviews'][0]['notes'] = $grounds;
        $facts['measures'][0]['strategy'] = 'Leitura orientada.';

        $body = (string) $this->body(new SynthesisMeasuresComposer, $facts);

        $this->assertStringContainsString($expected, $body);
        $this->assertStringContainsString("Estratégia registada: «Leitura orientada.»\n", $body);
        $this->assertDoesNotMatchRegularExpression('/[.!?…]»\./u', $body);
    }

    #[Test]
    public function personal_tags_are_counted_and_never_named(): void
    {
        $facts = $this->facts();
        $facts['personal_tag_sessions'] = 2;

        $section = $this->compose(new SynthesisActivitiesComposer, $facts);

        $this->assertSame(
            "Atividades e estratégias assinaladas no diário, nas 4 sessões registadas por quem preparou esta síntese:\n"
            ."— Reeducação da leitura (2 sessões).\n— Jogos de memória (1 sessão).\n— 2 registos com etiquetas pessoais.",
            explode("\n\n", (string) $section->body)[0],
        );
        $this->assertSame(['Registos com etiquetas pessoais', '2'], $section->data['tables'][0]['rows'][2]);

        // Só etiquetas pessoais: contam-se, sem lista de nomes.
        $facts['tags'] = [];
        $facts['personal_tag_sessions'] = 1;
        $only = $this->compose(new SynthesisActivitiesComposer, $facts);
        $this->assertStringContainsString('— 1 registo com etiquetas pessoais', (string) $only->body);
        $this->assertSame([['Registos com etiquetas pessoais', '1']], $only->data['tables'][0]['rows']);
    }

    #[Test]
    public function the_recorded_appraisal_is_quoted_as_it_was_recorded(): void
    {
        $facts = $this->facts();
        $facts['measures'][0]['reviews'][0]['effectiveness_label'] = 'Evolução parcial observada';

        $this->assertStringContainsString('apreciação — Evolução parcial observada', (string) $this->body(new SynthesisMeasuresComposer, $facts));
    }
}
