<?php

namespace App\Http\Middleware;

use App\Actions\Sharing\CrossAccountShares;
use App\Support\Sharing\MaterialSharing;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A porta das rotas da partilha de materiais entre contas
 * (docs/partilha-de-materiais-entre-contas.md).
 *
 *  - CHAVE DESLIGADA (`lapis.material_sharing_enabled`, ou a colaboração entre contas pessoais
 *    desligada): 404, como se as rotas não existissem.
 *  - SESSÃO DE SUPORTE (impersonação): 404 — o suporte não envia, não aceita, não copia nem lê.
 *  - Conta anonimizada ou organização sem `collaboration`: 404.
 *
 * EXCEÇÃO — QUEM JÁ TEM PARTILHAS: retirar, recusar e bloquear nunca dependem da funcionalidade
 * estar ligada, do plano ou de a conta estar só para consulta. Quem enviou partilhas que ainda contam,
 * ou tem partilhas à espera da sua resposta, continua a ver a lista, a página de cada uma e a
 * responder-lhes (só recusar: aceitar exige a funcionalidade — MaterialSharingController). Retirar
 * tem uma rota sem esta porta.
 *
 * As capacidades de cada gesto (`module:collaboration_initiate` para enviar) ficam nas rotas.
 */
class RequireMaterialSharing
{
    public function __construct(
        private readonly MaterialSharing $sharing,
        private readonly CrossAccountShares $shares,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $this->sharing->participates($user)) {
            abort_unless($user !== null
                && $request->routeIs('material-sharing.index', 'material-sharing.show', 'material-sharing.respond')
                && $this->shares->hasSharesToAnswerOrRevoke($user), 404);
        }

        return $next($request);
    }
}
