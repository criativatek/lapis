<?php

namespace App\Models;

/**
 * O tipo de um recurso do banco de recursos e estratégias (E13, EE17). Lista FECHADA e curta;
 * o código fica guardado, a designação é texto de apresentação.
 *
 * «Material» e «Modelo» descrevem o que o profissional usa ou adapta — a aplicação nunca guarda
 * o ficheiro: regista o título, a descrição e, se houver, a ligação e a fonte.
 */
enum PedagogicalResourceKind: string
{
    case Strategy = 'strategy';
    case Activity = 'activity';
    case Material = 'material';
    case ExternalLink = 'external_link';
    case Template = 'template';

    public function label(): string
    {
        return match ($this) {
            self::Strategy => __('Estratégia'),
            self::Activity => __('Atividade'),
            self::Material => __('Material'),
            self::ExternalLink => __('Ligação ou referência externa'),
            self::Template => __('Modelo'),
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $case): array => ['value' => $case->value, 'label' => $case->label()], self::cases());
    }
}
