<?php

namespace App\Http\Controllers;

use App\Support\ExperimentalAreas\PublicExperimentalAreas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * O destino do botão «Pedir acesso experimental» da Educação Especial e Inclusão no site público.
 *
 * COM A ÁREA FECHADA NÃO EXISTE (404): o site não mostra o botão, e um endereço guardado não abre
 * uma porta que o site já não oferece.
 *
 * SEM SESSÃO, LEVA À CRIAÇÃO DE CONTA e lembra-se de onde vinha (`redirect()->guest`): quem já tem
 * conta entra a partir do mesmo ecrã, e no fim volta aqui. COM SESSÃO, leva ao ecrã do pedido de
 * acesso — ou, enquanto esse ecrã não estiver integrado, à área, que diz se a conta já tem acesso.
 * Nada se concede aqui: um GET não muda nada.
 */
class ExperimentalAreaStartController extends Controller
{
    /** O endereço da área no ecrã do pedido de acesso (`areas-experimentais/{area}`). */
    private const REQUEST_SLUG = 'educacao-especial';

    public function __invoke(Request $request): RedirectResponse
    {
        abort_unless(PublicExperimentalAreas::accompanimentIsOpen(), 404);

        if ($request->user() === null) {
            return redirect()->guest(route('register'));
        }

        return redirect()->to(self::destination());
    }

    /**
     * O ecrã do pedido de acesso, quando existir; até lá, a área. Lê-se pelo NOME da rota, para que
     * esta ligação funcione no dia em que o ecrã do pedido for integrado, sem tocar aqui:
     * `experimental-areas.request.show` (o nome combinado) ou `experimental-areas.show` com o
     * endereço da área (o nome que o ecrã do pedido usa no seu ramo).
     */
    private static function destination(): string
    {
        if (Route::has('experimental-areas.request.show')) {
            return route('experimental-areas.request.show', ['area' => self::REQUEST_SLUG], false);
        }

        if (Route::has('experimental-areas.show')) {
            return route('experimental-areas.show', ['area' => self::REQUEST_SLUG], false);
        }

        return route('accompaniment.index', [], false);
    }
}
