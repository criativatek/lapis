<?php

namespace App\Http\Controllers;

use App\Support\ExperimentalAreas\PublicExperimentalAreas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * O destino do botão da Educação Especial e Inclusão no site público («Pedir acesso experimental»
 * ou «Experimentar Educação Especial»).
 *
 * COM A ÁREA FECHADA NÃO EXISTE (404): o site não mostra o botão, e um endereço guardado não abre
 * uma porta que o site já não oferece.
 *
 * SEM SESSÃO, LEVA À CRIAÇÃO DE CONTA e lembra-se de onde vinha (`redirect()->guest`): quem já tem
 * conta entra a partir do mesmo ecrã, e no fim volta aqui. COM SESSÃO, leva à área na aplicação,
 * onde é a própria área que diz se a conta já tem acesso e, se não tem, como o pedir. Nada se
 * concede aqui: um GET não muda nada.
 */
class ExperimentalAreaStartController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        abort_unless(PublicExperimentalAreas::accompanimentIsOpen(), 404);

        if ($request->user() === null) {
            return redirect()->guest(route('register'));
        }

        return redirect()->route('accompaniment.index');
    }
}
