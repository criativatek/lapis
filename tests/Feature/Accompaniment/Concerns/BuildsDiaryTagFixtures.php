<?php

namespace Tests\Feature\Accompaniment\Concerns;

use App\Models\DiaryTag;
use App\Models\Organization;
use App\Models\User;

/**
 * Etiquetas do diário fictícias (E13, contributo 1, decisão 4). As do sistema já existem (a
 * migração cria-as); as pessoais levam marcas reconhecíveis para os testes de fuga. SÓ DADOS
 * FICTÍCIOS. Junta-se a BuildsAccompanimentFixtures.
 */
trait BuildsDiaryTagFixtures
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function personalTag(Organization $organization, User $owner, string $label, array $attributes = []): DiaryTag
    {
        return $this->inTenant($organization, function () use ($organization, $owner, $label, $attributes): DiaryTag {
            $tag = new DiaryTag;
            $tag->forceFill($attributes + [
                'organization_id' => $organization->id,
                'user_id' => $owner->id,
                'label' => $label,
                'area' => null,
                'default_sentence' => null,
            ])->save();

            return $tag;
        });
    }

    protected function systemTag(string $code): DiaryTag
    {
        return DiaryTag::query()->withoutGlobalScopes()->whereNull('user_id')->where('code', $code)->firstOrFail();
    }
}
