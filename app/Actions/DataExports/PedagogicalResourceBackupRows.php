<?php

namespace App\Actions\DataExports;

use App\Models\PedagogicalResource;
use App\Models\PedagogicalResourceFavourite;
use App\Models\PedagogicalResourceTag;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Schema v43 (E13, EE17; docs/domain-model.md §10.24) — o banco de recursos e estratégias DO
 * EXPORTADOR, nesta organização:
 *
 *  - `pedagogical_resources`: os seus recursos (também os arquivados), com as etiquetas
 *    (`tags[]`: faceta e valor), se estavam partilhados e se eram favoritos dele;
 *  - `pedagogical_resource_links`: as referências a ESSES recursos nos objetivos que ele criou e
 *    nas sessões do diário que ele registou — o objetivo e a sessão viajam no mesmo ficheiro
 *    (`student_goals`, `timetable_activity_occurrences`). Os recursos de colegas (partilhados) e os
 *    favoritos nesses recursos nunca viajam: não são dele, e o destino pode não os ter.
 *
 * Nunca leva `id`, `organization_id` nem `user_id`: o dono é o exportador (`author_email`). Um
 * recurso cujo texto saiu com o encerramento de uma conta (título nulo) não viaja.
 */
class PedagogicalResourceBackupRows
{
    /**
     * @return array{pedagogical_resources: list<array<string, mixed>>, pedagogical_resource_links: list<array{resource_ulid: string, target: string, target_ulid: string}>}
     */
    public function for(User $user): array
    {
        $resources = PedagogicalResource::query()
            ->where('user_id', $user->getKey())
            ->whereNotNull('title')
            ->with('tags')
            ->orderBy('id')
            ->get();

        if ($resources->isEmpty()) {
            return ['pedagogical_resources' => [], 'pedagogical_resource_links' => []];
        }

        $favourites = PedagogicalResourceFavourite::query()
            ->where('user_id', $user->getKey())
            ->whereIn('pedagogical_resource_id', $resources->modelKeys())
            ->pluck('pedagogical_resource_id')
            ->flip();

        $ids = $resources->modelKeys();
        $organizationId = (int) $resources->first()->organization_id;

        $goalLinks = DB::table('student_goal_resources')
            ->join('student_goals', 'student_goals.id', '=', 'student_goal_resources.student_goal_id')
            ->join('pedagogical_resources', 'pedagogical_resources.id', '=', 'student_goal_resources.pedagogical_resource_id')
            ->whereIn('student_goal_resources.pedagogical_resource_id', $ids)
            ->where('student_goals.created_by', $user->getKey())
            ->where('student_goals.organization_id', $organizationId)
            ->orderBy('student_goal_resources.id')
            ->get(['pedagogical_resources.ulid as resource_ulid', 'student_goals.ulid as target_ulid']);

        $sessionLinks = DB::table('timetable_activity_session_resources')
            ->join('timetable_activity_sessions', 'timetable_activity_sessions.id', '=', 'timetable_activity_session_resources.timetable_activity_session_id')
            ->join('pedagogical_resources', 'pedagogical_resources.id', '=', 'timetable_activity_session_resources.pedagogical_resource_id')
            ->whereIn('timetable_activity_session_resources.pedagogical_resource_id', $ids)
            ->where('timetable_activity_sessions.user_id', $user->getKey())
            ->where('timetable_activity_sessions.organization_id', $organizationId)
            ->orderBy('timetable_activity_session_resources.id')
            ->get(['pedagogical_resources.ulid as resource_ulid', 'timetable_activity_sessions.ulid as target_ulid']);

        return [
            'pedagogical_resources' => array_values($resources->map(fn (PedagogicalResource $resource): array => [
                'ulid' => $resource->ulid,
                'author_email' => $user->email,
                'kind' => $resource->kind->value,
                'title' => $resource->title,
                'description' => $resource->description,
                'url' => $resource->url,
                'source' => $resource->source,
                'licence_note' => $resource->licence_note,
                'tags' => array_values($resource->tags
                    ->map(fn (PedagogicalResourceTag $tag): array => ['facet' => $tag->facet->value, 'value' => $tag->value])
                    ->all()),
                'shared' => $resource->isShared(),
                'archived' => $resource->isArchived(),
                'favourite' => $favourites->has($resource->getKey()),
            ])->all()),
            'pedagogical_resource_links' => [
                ...$goalLinks->map(fn (object $link): array => ['resource_ulid' => (string) $link->resource_ulid, 'target' => 'student_goal', 'target_ulid' => (string) $link->target_ulid])->all(),
                ...$sessionLinks->map(fn (object $link): array => ['resource_ulid' => (string) $link->resource_ulid, 'target' => 'occurrence', 'target_ulid' => (string) $link->target_ulid])->all(),
            ],
        ];
    }
}
