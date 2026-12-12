<?php

namespace App\Http\Middleware;

use App\Services\Classes\ClassSubstitutions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A GARANTIA DE QUE O ACESSO DE UM SUBSTITUTO CESSA NO DIA MARCADO, mesmo que o agendador não
 * corra.
 *
 * O acesso a uma turma lê-se em `class_teachers`, em dezenas de sítios. Em vez de ensinar a
 * cada um o que é um fim efetivo, a ligação fora de prazo é apagada AQUI, antes de qualquer
 * deles correr: em cada pedido autenticado, as substituições da própria pessoa cujo último dia
 * de acesso já passou terminam (`ClassSubstitutions::expireDue()`), e o resto do pedido já a
 * encontra sem a ligação. O comando `classes:end-due-substitutions` faz o mesmo para todos, de
 * hora a hora — é ele que mantém as listas dos outros em dia; a cessação não depende dele.
 *
 * Custa uma consulta por pedido, por um índice, quase sempre sem linhas.
 */
class EndDueClassSubstitutions
{
    public function __construct(protected ClassSubstitutions $substitutions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null) {
            $this->substitutions->expireDue($user);
        }

        return $next($request);
    }
}
