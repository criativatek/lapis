<?php

namespace App\Http\Controllers;

use App\Support\ExperimentalAreas\PublicExperimentalAreas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * O destino do botão «Pedir acesso experimental» da Educação Especial e Inclusão no site público.
 *
 * COM A ÁREA FECHADA NÃO EXISTE (404): o site não mostra o botão, e um endereço guardado não abre
 * uma porta que o site já não oferece.
 *
 * SEM SESSÃO, LEVA À CRIAÇÃO DE CONTA e lembra-se de onde vinha (`redirect()->guest`): quem já tem
 * conta entra a partir do mesmo ecrã, e no fim volta aqui. COM SESSÃO, leva ao ecrã do pedido de
 * acesso — sem esse ecrã registado, a área conta como fechada e o botão nem existe. Nada se concede
 * aqui: um GET não muda nada.
 */
class ExperimentalAreaStartController extends Controller
{
    /** O parâmetro `area` do ecrã do pedido de acesso. */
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
     * O ecrã do pedido de acesso. Existe sempre que se chega aqui: sem ele a área conta como fechada
     * (`PublicExperimentalAreas::accompanimentIsOpen`) e este controlador já respondeu 404.
     */
    private static function destination(): string
    {
        return route(PublicExperimentalAreas::REQUEST_SCREEN_ROUTE, ['area' => self::REQUEST_SLUG], false);
    }
}
