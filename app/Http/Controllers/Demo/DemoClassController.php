<?php

namespace App\Http\Controllers\Demo;

use App\Actions\Demo\CreateProfileFromDemo;
use App\Http\Controllers\Controller;
use App\Http\Requests\Demo\RecalculateDemoRequest;
use App\Http\Requests\Demo\ShowDemoClassRequest;
use App\Models\User;
use App\Support\Demo\DemoCalculator;
use App\Support\Demo\DemoSnapshot;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A turma de demonstração: uma pauta fictícia, só de leitura.
 *
 * TUDO VEM DO SNAPSHOT (`resources/demo/*.snapshot.json`), gerado pelo motor
 * real em `lapis:demo:build`. Este controlador não consulta a base de dados,
 * não escreve, não lança trabalhos nem notificações e não regista utilização:
 * lê os ficheiros do cenário e do snapshot e entrega-os à página. «Repor o
 * exemplo» é voltar à página sem variação, porque não há nada guardado para
 * repor. O recálculo livre é o `DemoRecalculationController`, também em memória.
 */
class DemoClassController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect()->route('demo.sheet');
    }

    public function sheet(ShowDemoClassRequest $request): Response
    {
        return Inertia::render('demo/EvaluationSheet', $this->props($request));
    }

    public function domains(ShowDemoClassRequest $request, DemoCalculator $calculator): Response
    {
        $props = $this->props($request);

        // O resumo da turma por domínio (ResultsAnalyzer) sobre a pauta que se
        // mostra: a do exemplo e, com uma variação, a dela. Só lê valores que o
        // motor já deu; nada é recalculado.
        return Inertia::render('demo/DomainResults', [
            ...$props,
            'analysis' => $calculator->analyse($props['sheet']),
            'variationAnalysis' => $props['variation'] === null ? null : $calculator->analyse($props['variation']['sheet']),
        ]);
    }

    /**
     * Experiência A — corrigir uma avaliação e descobrir dificuldades: a análise
     * global e por domínio que BuildResultsAnalysis deu no gerador. Com a variação
     * «concluir a correção», a análise dos mesmos elementos com o exemplo aplicado.
     */
    public function assessment(ShowDemoClassRequest $request): Response
    {
        $props = $this->props($request);
        $snapshot = DemoSnapshot::load();

        return Inertia::render('demo/Assessment', $props + [
            'analyses' => $snapshot['experiences']['analyses'],
            'variationAnalyses' => $props['variation']['analyses'] ?? null,
            'plans' => $snapshot['experiences']['plans'],
        ]);
    }

    /**
     * Experiência B — a evolução de um aluno, como BuildStudentProgress a deu no
     * gerador, para um dos alunos que o cenário escolhe.
     */
    public function progress(ShowDemoClassRequest $request): Response
    {
        $snapshot = DemoSnapshot::load();
        $students = (array) $snapshot['experiences']['progress'];
        $selectedKey = $request->studentKey() ?? (string) $students[0]['key'];
        $selected = null;

        foreach ($students as $student) {
            if ($student['key'] === $selectedKey) {
                $selected = $student;
            }
        }

        return Inertia::render('demo/StudentProgress', $this->frame() + [
            'progressStudents' => array_map(fn (array $student): array => [
                'key' => $student['key'],
                'name' => $student['student']['name'],
                'class_number' => $student['student']['class_number'],
                'note' => $student['note'],
            ], $students),
            'progress' => $selected,
            'plans' => $snapshot['experiences']['plans'],
        ]);
    }

    /**
     * Experiência C — preparar uma reunião de avaliação: a preparação do fecho, o
     * Quadro Síntese e o relatório de turma, todos do gerador.
     */
    public function meeting(): Response
    {
        $snapshot = DemoSnapshot::load();

        return Inertia::render('demo/Meeting', $this->frame() + [
            'scale' => $snapshot['scale'],
            'meeting' => $snapshot['experiences']['meeting'],
            'plans' => $snapshot['experiences']['plans'],
        ]);
    }

    /**
     * O que todas as páginas da demonstração mostram à volta do conteúdo.
     *
     * @return array<string, mixed>
     */
    private function frame(): array
    {
        $snapshot = DemoSnapshot::load();

        return [
            'notice' => $snapshot['notice'],
            'demoClass' => $snapshot['class'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function props(ShowDemoClassRequest $request): array
    {
        $variationKey = $request->variationKey();
        $snapshot = DemoSnapshot::load();
        $variations = (array) ($snapshot['variations'] ?? []);
        $selected = null;

        foreach ($variations as $variation) {
            if ($variation['key'] === $variationKey) {
                $selected = $variation;
            }
        }

        return $this->frame() + [
            'rules' => $snapshot['rules'],
            'scale' => $snapshot['scale'],
            'domains' => $snapshot['domains'],
            'students' => $snapshot['students'],
            'studentKeys' => $snapshot['student_keys'],
            'instruments' => $snapshot['instruments'],
            'sheet' => $snapshot['sheet'],
            'teacherDecisionExample' => $snapshot['teacher_decision_example'],
            'variations' => array_map(fn (array $variation): array => [
                'key' => $variation['key'],
                'title' => $variation['title'],
                'summary' => $variation['summary'],
            ], $variations),
            'variation' => $selected,
            // «Usar este perfil como ponto de partida» (D13). OPCIONAL: só se lê
            // quando o diálogo abre e o pede (recarga parcial). Abrir a pauta
            // continua sem consultar nenhuma tabela pedagógica.
            'profileStarter' => Inertia::optional(function () use ($request): array {
                /** @var User $teacher */
                $teacher = $request->user();

                return app(CreateProfileFromDemo::class)->offerFor($teacher);
            }),
            'editor' => $this->editor(),
        ];
    }

    /**
     * O que «Experimente alterar» precisa para mostrar os valores de partida:
     * os elementos que contam (os únicos que o recálculo aceita), os itens com
     * a cotação, as células do cenário e as ponderações de exemplo. São os
     * factos do cenário fictício; os resultados continuam a vir só do motor.
     *
     * @return array<string, mixed>
     */
    private function editor(): array
    {
        $scenario = DemoCalculator::scenario();
        $editable = DemoCalculator::editableInstrumentKeys();
        $instruments = [];
        $cells = [];

        foreach ($scenario->data['instruments'] as $instrument) {
            if (! in_array($instrument['key'], $editable, true)) {
                continue;
            }

            $instruments[] = [
                'key' => $instrument['key'],
                'title' => $instrument['title'],
                'applied_on' => $instrument['applied_on'],
                'items' => array_map(fn (array $item): array => [
                    'code' => $item['code'],
                    'label' => $item['label'],
                    'points' => $item['points'],
                    'bonus' => (bool) ($item['bonus'] ?? false),
                ], $instrument['items']),
            ];
            $cells[$instrument['key']] = (object) ($scenario->data['cells'][$instrument['key']] ?? []);
        }

        return [
            'scenario' => $scenario->data['key'],
            'maxChanges' => RecalculateDemoRequest::MAX_CHANGES,
            'instruments' => $instruments,
            'cells' => $cells,
            'weights' => array_combine(
                array_map(fn (array $domain): string => (string) $domain['key'], $scenario->data['domains']),
                array_map(fn (array $domain): string => (string) $domain['weight'], $scenario->data['domains']),
            ),
        ];
    }
}

