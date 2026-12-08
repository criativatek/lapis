<?php

namespace App\Models;

enum ProfileVersionStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Superseded = 'superseded';
    case Retired = 'retired';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Rascunho'),
            self::Active => __('Ativo'),
            self::Superseded => __('Substituído'),
            self::Retired => __('Retirado'),
        };
    }

    /**
     * The word the teacher reads. The stored states are not renamed: a version
     * being prepared is a draft, an available one is active, and one that was
     * replaced (or retired) is simply archived.
     */
    public function userLabel(): string
    {
        return match ($this) {
            self::Draft => __('Em preparação'),
            self::Active => __('Disponível'),
            self::Superseded, self::Retired => __('Arquivada'),
        };
    }

    /**
     * A frozen version is immutable. Only drafts can be edited; activation freezes.
     */
    public function isEditable(): bool
    {
        return $this === self::Draft;
    }
}
