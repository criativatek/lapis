<?php

namespace App\Console\Commands;

use App\Actions\Collaboration\CollaborationInvitations;
use App\Actions\Sharing\CrossAccountShares;
use Illuminate\Console\Command;

/**
 * Os convites de colaboração entre contas pessoais que passaram da validade (14 dias) ficam
 * expirados, e os que terminaram sem relação eliminam-se 30 dias depois do fim da validade
 * (docs/colaboracao-entre-contas-pessoais.md, secções 7 e 8). Corre com a chave ligada ou
 * desligada: sem convites, não faz nada.
 *
 * As partilhas de materiais entre contas seguem as mesmas regras (CrossAccountShares::sweep): as
 * pendentes expiram ao fim de 14 dias, sem endereço nem fotografia, e as que terminaram sem
 * aceitação eliminam-se 30 dias depois.
 */
class SweepCollaborationInvitations extends Command
{
    protected $signature = 'collaboration:sweep-invitations';

    protected $description = 'Expira e elimina os convites de colaboração entre contas pessoais fora de prazo';

    public function handle(CollaborationInvitations $invitations, CrossAccountShares $shares): int
    {
        $result = $invitations->sweep();

        $this->info("Convites expirados: {$result['expired']}; eliminados: {$result['purged']}.");

        $materials = $shares->sweep();

        $this->info("Partilhas de materiais expiradas: {$materials['expired']}; eliminadas: {$materials['purged']}.");

        return self::SUCCESS;
    }
}
