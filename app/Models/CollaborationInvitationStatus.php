<?php

namespace App\Models;

/**
 * O estado de um convite de colaboração entre contas pessoais
 * (docs/colaboracao-entre-contas-pessoais.md, secção 2).
 *
 * UMA RECUSA NÃO SE COMUNICA COMO TAL: para quem convidou, um convite `declined` lê-se como
 * «sem resposta» até à validade e depois como expirado (`labelForInviter`).
 */
enum CollaborationInvitationStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Revoked = 'revoked';
    case Expired = 'expired';

    /**
     * O que quem convidou lê. A recusa não se distingue de «sem resposta».
     */
    public function labelForInviter(bool $pastValidity): string
    {
        return match ($this) {
            self::Accepted => __('Aceite'),
            self::Revoked => __('Revogado'),
            self::Expired => __('Expirado'),
            self::Pending, self::Declined => $pastValidity ? __('Expirado') : __('Sem resposta'),
        };
    }
}
