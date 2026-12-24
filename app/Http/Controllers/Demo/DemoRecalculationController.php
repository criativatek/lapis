<?php

namespace App\Http\Controllers\Demo;

use App\Http\Controllers\Controller;
use App\Http\Requests\Demo\RecalculateDemoRequest;
use App\Support\Demo\DemoCalculator;
use Illuminate\Http\JsonResponse;

/**
 * O recálculo livre da turma de demonstração: as alterações do professor sobre
 * o cenário fictício, calculadas em memória pelo `DemoCalculator`.
 *
 * NÃO CONSULTA, NÃO ESCREVE E NÃO GUARDA NADA: nem dados pedagógicos, nem
 * auditoria, nem utilização, nem trabalhos, notificações ou HTTP. A resposta
 * é a pauta recalculada e o resumo por domínio; fechar a página ou «Repor o
 * exemplo» deita-a fora. O cabeçalho `Server-Timing` diz quanto levou o cálculo.
 */
class DemoRecalculationController extends Controller
{
    public function __invoke(RecalculateDemoRequest $request, DemoCalculator $calculator): JsonResponse
    {
        $started = hrtime(true);
        $result = $calculator->calculate($request->variation());
        $milliseconds = (hrtime(true) - $started) / 1_000_000;

        return response()
            ->json([
                ...$result,
                'changes' => $request->changeCount(),
            ])
            ->header('Server-Timing', sprintf('demo-recalculation;dur=%.1f', $milliseconds))
            ->header('Cache-Control', 'no-store');
    }
}
