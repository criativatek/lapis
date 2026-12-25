<?php

namespace App\Http\Controllers\Demo;

use App\Http\Controllers\Controller;
use App\Http\Requests\Demo\ShowDemoClassRequest;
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
 * lê um ficheiro e entrega-o à página. «Repor o exemplo» é voltar à página sem
 * variação, porque não há nada guardado para repor.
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

    public function domains(ShowDemoClassRequest $request): Response
    {
        return Inertia::render('demo/DomainResults', $this->props($request->variationKey()));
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
        ];
    }
}
