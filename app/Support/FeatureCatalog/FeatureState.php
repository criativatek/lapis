<?php

namespace App\Support\FeatureCatalog;

/**
 * O estado EFETIVO de uma funcionalidade nesta instalação. Calcula-se a cada pedido; nunca se grava.
 */
enum FeatureState: string
{
    case Available = 'available';
    case Experimental = 'experimental';
    case Pilot = 'pilot';
    case DemoOnly = 'demo_only';
    case PlatformOnly = 'platform_only';
    case Scheduled = 'scheduled';
    case Off = 'off';
    case Blocked = 'blocked';
    case NotPublished = 'not_published';
    case Unknown = 'unknown';

    public function label(): string
    {
        return match ($this) {
            self::Available => 'Disponível',
            self::Experimental => 'Disponível (experimental)',
            self::Pilot => 'Contas piloto',
            self::DemoOnly => 'Só na demonstração',
            self::PlatformOnly => 'Só na plataforma',
            self::Scheduled => 'Agendada',
            self::Off => 'Desligada ou sem acesso',
            self::Blocked => 'Bloqueada no código',
            self::NotPublished => 'Fora da aplicação',
            self::Unknown => 'Por confirmar',
        };
    }

    /** Se um professor elegível a pode usar hoje, sem precisar de ser escolhido. */
    public function isOpenToTeachers(): bool
    {
        return $this === self::Available || $this === self::Experimental;
    }
}
