<?php

namespace App\Models;

/**
 * Como um convite chega a quem é convidado: por um ENDEREÇO de email (aparece-lhe na entrada
 * «Colaboração» se tiver conta com esse endereço verificado) ou por um CÓDIGO que quem convida
 * entrega por outra via e quem é convidado escreve.
 */
enum CollaborationInvitationChannel: string
{
    case Email = 'email';
    case Code = 'code';
}
