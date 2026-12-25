<?php

namespace App\Models;

/**
 * Os ambientes visuais da Sala de Aula. A lista é a do ecrã: um valor que não esteja aqui
 * nunca se grava (preferências e itens validam-se contra ela).
 */
enum ClassroomAmbient: string
{
    case Minimal = 'minimal';
    case Biblioteca = 'biblioteca';
    case Natureza = 'natureza';
    case Classico = 'classico';
    case Marcador = 'marcador';
    case Imaginacao = 'imaginacao';
    case Noite = 'noite';
}
