<?php

namespace App\Support\Collaboration;

/**
 * Os três avisos por email da colaboração direta entre contas pessoais, com o texto FIXO de
 * cada um. Nada variável: nem nomes, nem tipos, nem datas, nem alunos.
 */
enum PersonalCollaborationNotice: string
{
    case Invitation = 'invitation';
    case Request = 'request';
    case Response = 'response';

    public function subject(): string
    {
        return (string) match ($this) {
            self::Invitation => __('Tem um convite de colaboração no Lapispro'),
            self::Request => __('Tem um pedido de colaboração no Lapispro'),
            self::Response => __('Tem uma resposta a um pedido de colaboração no Lapispro'),
        };
    }

    public function line(): string
    {
        return (string) match ($this) {
            self::Invitation => __('Tem um convite de colaboração à espera na sua conta Lapispro.'),
            self::Request => __('Tem um pedido de colaboração à espera na sua conta Lapispro.'),
            self::Response => __('Tem uma resposta a um pedido de colaboração na sua conta Lapispro.'),
        };
    }

    public function actionLabel(): string
    {
        return (string) match ($this) {
            self::Invitation => __('Ver o convite'),
            self::Request => __('Ver o pedido'),
            self::Response => __('Ver a resposta'),
        };
    }

    public function path(): string
    {
        return match ($this) {
            self::Invitation => '/colaboracao/colegas',
            self::Request => '/colaboracao/pedidos',
            self::Response => '/colaboracao/pedidos?separador=enviados',
        };
    }
}
