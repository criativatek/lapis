<?php

namespace App\Support\FeatureCatalog;

use RuntimeException;

/**
 * O catálogo das funcionalidades: `resources/feature-catalog/catalog.json`, versionado no
 * repositório. Só entra o que EXISTE no código da aplicação; o que está por fazer ou por integrar
 * carrega-se no acompanhamento (`lapis:feature-catalog:import-followups`). Só DESCREVE (o que é, onde está, que condições o código avalia). Quem trata de uma
 * funcionalidade, o que se decidiu e porquê é informação manual e vive na base de dados
 * (`feature_followups`), nunca aqui: o repositório é público. Ver docs/gestao-de-funcionalidades.md.
 *
 * @phpstan-type Gate array{type: string, config?: string, list?: string, label?: string, use_case?: string, module?: string, area?: string, action?: string}
 * @phpstan-type Feature array{
 *     id: string, name: string, area: string, description: string, purpose: string, development: string,
 *     version: string|null, prs: list<int>, docs: list<string>, depends_on: list<string>, gates: list<Gate>,
 *     route: string|null, teacher: array{path: string|null, help_article: string|null, discovery: string|null},
 *     manage: array{href: string, label: string}|null, experimental: bool, audience: string
 * }
 */
class FeatureCatalog
{
    public const DEVELOPMENT = [
        'integrated' => 'Na aplicação',
        'partial' => 'Incompleta',
        'branch' => 'Em desenvolvimento, ainda não integrada',
        'prototype' => 'Protótipo',
        'study' => 'Em estudo',
        'not_started' => 'Por desenvolver',
    ];

    public const DISCOVERY = ['low' => 'Baixa', 'medium' => 'Média', 'high' => 'Alta'];

    /** @var array<string, Feature>|null */
    private ?array $features = null;

    public function path(): string
    {
        return resource_path('feature-catalog/catalog.json');
    }

    /**
     * @return array<string, Feature> pela ordem do ficheiro, indexadas pelo id
     */
    public function all(): array
    {
        if ($this->features !== null) {
            return $this->features;
        }

        $data = json_decode((string) file_get_contents($this->path()), true);

        if (! is_array($data) || ! is_array($data['features'] ?? null)) {
            throw new RuntimeException('Catálogo de funcionalidades ilegível.');
        }

        $this->features = [];

        foreach ($data['features'] as $feature) {
            $this->features[$feature['id']] = $feature;
        }

        return $this->features;
    }

    /** @return Feature|null */
    public function find(string $id): ?array
    {
        return $this->all()[$id] ?? null;
    }
}
