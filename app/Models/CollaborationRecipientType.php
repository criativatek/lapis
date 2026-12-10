<?php

namespace App\Models;

/**
 * A quem se dirige um pedido de colaboração (E14):
 *
 *  - `member`: um membro da organização, nomeado;
 *  - `accompaniers`: a RESPONSABILIDADE COMPETENTE — quem acompanha HOJE o aluno (com a
 *    responsabilidade indicada, ou qualquer uma). Resolve-se no pedido, a cada leitura:
 *    quem começa a acompanhar o aluno passa a vê-lo; quem deixa de o acompanhar deixa de o
 *    ver. O primeiro a responder assume-o (`assignee_id`);
 *  - `external`: uma pessoa de fora (só numa conta pessoal), em texto livre cifrado. A
 *    aplicação não envia nada: prepara o texto e regista o seguimento.
 */
enum CollaborationRecipientType: string
{
    case Member = 'member';
    case Accompaniers = 'accompaniers';
    case External = 'external';
}
