<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\User;
use App\Support\InternalDemo\InternalDemoSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * «Entrar na conta de demonstração» (`InternalDemoSession`): só administradores da plataforma, só a
 * organização marcada, só com as invariantes cumpridas. Não é um acesso técnico.
 *
 * A saída (`stop`) chega-se como a conta de demonstração: quem a fecha, com rasto, é o
 * `EnforceInternalDemoSession`, que corre antes deste controlador em todos os pedidos.
 */
class AdminDemoSessionController extends Controller
{
    public function __construct(private readonly InternalDemoSession $demoSession) {}

    public function start(Request $request, Organization $organization): RedirectResponse
    {
        /** @var User $admin */
        $admin = $request->user();
        $refusal = $this->demoSession->refusal($admin, $organization, $request->session());

        if ($refusal !== null) {
            return back()->withErrors(['account' => __($refusal)]);
        }

        $this->demoSession->start($admin, $organization, $request->session());

        return redirect('/dashboard');
    }

    public function stop(): RedirectResponse
    {
        // Só se chega aqui fora de uma sessão de demonstração: dentro dela, o middleware já a fechou.
        return redirect('/');
    }
}
