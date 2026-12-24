<?php

namespace App\Http\Controllers\Demo;

use App\Http\Controllers\Controller;
use App\Http\Requests\Demo\RecalculateDemoRequest;
use App\Http\Requests\Demo\ShowDemoClassRequest;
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
        return Inertia::render('demo/EvaluationSheet', $this->props($request->variationKey()));
    }

    public function domains(ShowDemoClassRequest $request, DemoCalculator $calculator): Response
    {
        $props = $this->props($request->variationKey());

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
     * @return array<string, mixed>
     */
    private function props(?string $variationKey): array
    {
        $snapshot = DemoSnapshot::load();
        $variations = (array) ($snapshot['variations'] ?? []);
        $selected = null;

        foreach ($variations as $variation) {
            if ($variation['key'] === $variationKey) {
                $selected = $variation;
            }
        }

        return [
            'notice' => $snapshot['notice'],
            'demoClass' => $snapshot['class'],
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
