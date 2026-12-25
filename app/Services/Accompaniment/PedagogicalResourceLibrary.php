<?php

namespace App\Services\Accompaniment;

use App\Models\GoalArea;
use App\Models\PedagogicalResource;
use App\Models\PedagogicalResourceFacet;
use App\Models\PedagogicalResourceFavourite;
use App\Models\PedagogicalResourceTag;
use App\Models\ReportLibraryEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * O BANCO DE RECURSOS E ESTRATÉGIAS como UMA pessoa o lê (E13, EE17; docs/domain-model.md §10.24).
 *
 *  - `mine()`: a página «Biblioteca → Recursos e estratégias» — os recursos do próprio (também os
 *    arquivados, à parte), com pesquisa e filtros.
 *  - `sharedByColleagues()`: «Partilhados na escola» — os recursos que OUTROS membros partilharam
 *    com a organização, só leitura, com o nome do autor. Nunca um privado.
 *  - `forPicker()`: o que o diário e os objetivos oferecem para referir — os seus e os partilhados,
 *    sem os arquivados, favoritos primeiro.
 *
 * A PESQUISA corre só dentro do que a pessoa pode ler (o âmbito global limita à organização e
 * `visibleTo()` ao próprio e ao partilhado): título, descrição e etiquetas. Os filtros são o tipo,
 * a área, uma etiqueta e os favoritos. Nunca por diagnóstico.
 *
 * Um número constante de consultas: os recursos, as suas etiquetas, os favoritos e — na lista dos
 * partilhados — os autores, seja qual for o número de recursos.
 */
final class PedagogicalResourceLibrary
{
    /** Quantos recursos uma página lista, no máximo (a pesquisa encontra os outros). */
    public const PAGE_MAX = 200;

    /** Quantos o seletor do diário e dos objetivos devolve de cada vez. */
    public const PICKER_MAX = 40;

    /**
     * @param  array{q?: string|null, kind?: string|null, area?: string|null, tag?: string|null, favourites?: bool}  $filters
     * @return array{rows: list<array<string, mixed>>, archived: list<array<string, mixed>>, truncated: bool, tag_options: list<array{value: string, label: string}>, total: int}
     */
    public function mine(User $user, array $filters): array
    {
        $favourites = $this->favouriteIds($user);

        $own = PedagogicalResource::query()->where('user_id', $user->getKey())->whereNotNull('title');

        $active = $this->filtered((clone $own)->notArchived(), $filters, $favourites);
        $rows = $active->with('tags')->limit(self::PAGE_MAX + 1)->get();

        $archived = (clone $own)->whereNotNull('archived_at')->with('tags')->orderBy('title')->limit(self::PAGE_MAX)->get();

        return [
            'rows' => $this->present($this->sortByFavourite($rows->take(self::PAGE_MAX), $favourites), $user, $favourites),
            'archived' => $this->present($archived, $user, $favourites),
            'truncated' => $rows->count() > self::PAGE_MAX,
            'tag_options' => $this->tagOptions((clone $own)->notArchived()),
            'total' => (clone $own)->notArchived()->count(),
        ];
    }

    /**
     * @param  array{q?: string|null, kind?: string|null, area?: string|null, tag?: string|null, favourites?: bool}  $filters
     * @return array{rows: list<array<string, mixed>>, truncated: bool, tag_options: list<array{value: string, label: string}>, total: int}
     */
    public function sharedByColleagues(User $user, array $filters): array
    {
        $favourites = $this->favouriteIds($user);

        $shared = PedagogicalResource::query()
            ->whereNotNull('shared_at')
            ->where('user_id', '!=', $user->getKey())
            ->whereNotNull('title')
            ->notArchived();

        $rows = $this->filtered(clone $shared, $filters, $favourites)
            ->with(['tags', 'owner:id,name'])
            ->limit(self::PAGE_MAX + 1)
            ->get();

        return [
            'rows' => $this->present($this->sortByFavourite($rows->take(self::PAGE_MAX), $favourites), $user, $favourites),
            'truncated' => $rows->count() > self::PAGE_MAX,
            'tag_options' => $this->tagOptions(clone $shared),
            'total' => (clone $shared)->count(),
        ];
    }

    /**
     * O que se pode REFERIR num objetivo ou numa sessão: os seus e os partilhados com a escola,
     * ativos. Leve (sem descrição): título, tipo, ligação, favorito e se é privado.
     *
     * @return list<array<string, mixed>>
     */
    public function forPicker(User $user, string $query = ''): array
    {
        $favourites = $this->favouriteIds($user);

        $rows = $this->filtered(
            PedagogicalResource::query()->visibleTo($user)->notArchived()->whereNotNull('title'),
            ['q' => $query],
            $favourites,
        )->with('owner:id,name')->limit(self::PICKER_MAX)->get();

        return array_values($this->sortByFavourite($rows, $favourites)
            ->map(fn (PedagogicalResource $resource): array => $this->reference($resource, $user) + [
                'favourite' => isset($favourites[(int) $resource->getKey()]),
                'author' => $resource->isOwnedBy($user) ? (string) $user->name : (string) ($resource->owner->name ?? ''),
            ])
            ->all());
    }

    /**
     * Uma referência — o que quem lê um objetivo ou uma sessão vê de um recurso: o título, o tipo
     * e a ligação. Mais nada (nem a descrição, nem a fonte, nem as etiquetas).
     *
     * @return array{ulid: string, title: string, kind: string, kind_label: string, url: string|null, archived: bool, private: bool, own: bool}
     */
    public function reference(PedagogicalResource $resource, User $viewer): array
    {
        return [
            'ulid' => $resource->ulid,
            'title' => (string) $resource->title,
            'kind' => $resource->kind->value,
            'kind_label' => $resource->kind->label(),
            'url' => $resource->url,
            'archived' => $resource->isArchived(),
            'private' => ! $resource->isShared(),
            'own' => $resource->isOwnedBy($viewer),
        ];
    }

    /**
     * Sugestões para a faceta «necessidade pedagógica»: as dificuldades da biblioteca pedagógica
     * que já existe (comuns e da organização). Só sugestões: o valor é texto do próprio.
     *
     * @return list<string>
     */
    public function needSuggestions(): array
    {
        return array_values(ReportLibraryEntry::query()
            ->where('kind', ReportLibraryEntry::KIND_DIFFICULTY)
            ->where('active', true)
            ->orderBy('sort_order')
            ->pluck('label')
            ->map(fn ($label): string => mb_substr(trim((string) $label), 0, PedagogicalResourceFacet::VALUE_MAX))
            ->filter(fn (string $label): bool => $label !== '')
            ->unique()
            ->values()
            ->all());
    }

    /**
     * @param  Builder<PedagogicalResource>  $query
     * @param  array{q?: string|null, kind?: string|null, area?: string|null, tag?: string|null, favourites?: bool}  $filters
     * @param  array<int, true>  $favourites
     * @return Builder<PedagogicalResource>
     */
    private function filtered(Builder $query, array $filters, array $favourites): Builder
    {
        $needle = trim((string) ($filters['q'] ?? ''));

        if ($needle !== '') {
            $like = '%'.addcslashes(mb_substr($needle, 0, 100), '\\%_').'%';

            $query->where(fn (Builder $inner) => $inner
                ->where('title', 'like', $like)
                ->orWhere('description', 'like', $like)
                ->orWhereHas('tags', fn (Builder $tags) => $tags->where('value', 'like', $like)));
        }

        if (is_string($filters['kind'] ?? null) && $filters['kind'] !== '') {
            $query->where('kind', $filters['kind']);
        }

        if (is_string($filters['area'] ?? null) && $filters['area'] !== '') {
            $area = (string) $filters['area'];
            $query->whereHas('tags', fn (Builder $tags) => $tags->where('facet', PedagogicalResourceFacet::Area->value)->where('value', $area));
        }

        $tag = $this->parseTag($filters['tag'] ?? null);

        if ($tag !== null) {
            $query->whereHas('tags', fn (Builder $tags) => $tags->where('facet', $tag[0]->value)->where('value', $tag[1]));
        }

        if (($filters['favourites'] ?? false) === true) {
            $query->whereKey(array_keys($favourites));
        }

        return $query->orderBy('title')->orderBy('id');
    }

    /**
     * «need:Interpretação de enunciados» → [faceta, valor]. Uma faceta desconhecida é ignorada.
     *
     * @return array{0: PedagogicalResourceFacet, 1: string}|null
     */
    public function parseTag(mixed $raw): ?array
    {
        if (! is_string($raw) || ! str_contains($raw, ':')) {
            return null;
        }

        [$facet, $value] = explode(':', $raw, 2);
        $case = PedagogicalResourceFacet::tryFrom($facet);
        $value = trim($value);

        return $case === null || $case === PedagogicalResourceFacet::Area || $value === '' ? null : [$case, mb_substr($value, 0, PedagogicalResourceFacet::VALUE_MAX)];
    }

    /**
     * As etiquetas (sem as áreas, que têm o seu filtro) dos recursos desta consulta: uma
     * consulta, por faceta e valor.
     *
     * @param  Builder<PedagogicalResource>  $resources
     * @return list<array{value: string, label: string}>
     */
    private function tagOptions(Builder $resources): array
    {
        return array_values(PedagogicalResourceTag::query()
            ->whereIn('pedagogical_resource_id', $resources->select('id'))
            ->where('facet', '!=', PedagogicalResourceFacet::Area->value)
            ->select(['facet', 'value'])
            ->distinct()
            ->orderBy('facet')
            ->orderBy('value')
            ->limit(300)
            ->get()
            ->map(fn (PedagogicalResourceTag $tag): array => [
                'value' => $tag->facet->value.':'.$tag->value,
                'label' => $tag->facet->label().': '.$tag->value,
            ])
            ->values()
            ->all());
    }

    /**
     * @return array<int, true>
     */
    private function favouriteIds(User $user): array
    {
        $ids = [];

        foreach (PedagogicalResourceFavourite::query()->where('user_id', $user->getKey())->pluck('pedagogical_resource_id') as $id) {
            $ids[(int) $id] = true;
        }

        return $ids;
    }

    /**
     * Favoritos primeiro; dentro de cada grupo, a ordem da consulta (título).
     *
     * @param  Collection<int, PedagogicalResource>  $resources
     * @param  array<int, true>  $favourites
     * @return Collection<int, PedagogicalResource>
     */
    private function sortByFavourite(Collection $resources, array $favourites): Collection
    {
        return $resources->values()
            ->sortBy(fn (PedagogicalResource $resource, int $index): string => (isset($favourites[(int) $resource->getKey()]) ? '0' : '1').str_pad((string) $index, 5, '0', STR_PAD_LEFT))
            ->values();
    }

    /**
     * @param  Collection<int, PedagogicalResource>  $resources
     * @param  array<int, true>  $favourites
     * @return list<array<string, mixed>>
     */
    private function present(Collection $resources, User $viewer, array $favourites): array
    {
        return array_values($resources->map(function (PedagogicalResource $resource) use ($viewer, $favourites): array {
            $areas = [];
            $tags = [];

            foreach ($resource->tags as $tag) {
                if ($tag->facet === PedagogicalResourceFacet::Area) {
                    $area = GoalArea::tryFrom($tag->value);

                    if ($area !== null) {
                        $areas[] = ['value' => $area->value, 'label' => $area->label()];
                    }

                    continue;
                }

                $tags[] = ['facet' => $tag->facet->value, 'facet_label' => $tag->facet->label(), 'value' => $tag->value];
            }

            $own = $resource->isOwnedBy($viewer);

            return [
                'ulid' => $resource->ulid,
                'kind' => $resource->kind->value,
                'kind_label' => $resource->kind->label(),
                'title' => (string) $resource->title,
                'description' => $resource->description,
                'url' => $resource->url,
                'source' => $resource->source,
                'licence_note' => $resource->licence_note,
                'areas' => $areas,
                'tags' => $tags,
                'favourite' => isset($favourites[(int) $resource->getKey()]),
                'shared' => $resource->isShared(),
                'archived' => $resource->isArchived(),
                'own' => $own,
                'author' => $own ? (string) $viewer->name : (string) ($resource->owner->name ?? ''),
            ];
        })->all());
    }
}
