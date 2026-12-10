<?php

namespace Tests\Feature\Accompaniment\Concerns;

use App\Models\Organization;
use App\Models\PedagogicalResource;
use App\Models\PedagogicalResourceTag;
use App\Models\User;

/**
 * Recursos fictícios do banco de recursos e estratégias (E13, EE17). Os textos levam marcas
 * reconhecíveis para os testes de fuga. SÓ DADOS FICTÍCIOS. Junta-se a BuildsAccompanimentFixtures.
 */
trait BuildsResourceFixtures
{
    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array{0: string, 1: string}>  $tags  [faceta, valor]
     */
    protected function resourceOf(Organization $organization, User $owner, string $title, array $attributes = [], array $tags = []): PedagogicalResource
    {
        return $this->inTenant($organization, function () use ($organization, $owner, $title, $attributes, $tags): PedagogicalResource {
            $resource = new PedagogicalResource;
            $resource->forceFill($attributes + [
                'organization_id' => $organization->id,
                'user_id' => $owner->id,
                'kind' => 'strategy',
                'title' => $title,
                'description' => null,
                'url' => null,
                'source' => null,
                'licence_note' => null,
            ])->save();

            foreach ($tags as [$facet, $value]) {
                $tag = new PedagogicalResourceTag;
                $tag->forceFill(['pedagogical_resource_id' => $resource->id, 'facet' => $facet, 'value' => $value])->save();
            }

            return $resource;
        });
    }
}
