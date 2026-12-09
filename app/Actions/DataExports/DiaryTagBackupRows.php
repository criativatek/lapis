<?php

namespace App\Actions\DataExports;

use App\Models\DiaryTag;
use App\Models\DiaryTagPreference;
use App\Models\User;

/**
 * Schema v37 (E13, contributo 1, decisão 4) — as etiquetas do diário QUE SÃO DO EXPORTADOR
 * (as pessoais, também as arquivadas, com a marca de favorita/escondida) e as marcas que ele
 * pôs nas etiquetas do sistema (pelo `system_code` estável — as do sistema não viajam: já
 * existem em qualquer destino).
 *
 * Nunca leva `id`, `organization_id` nem `user_id`: o dono é o exportador (`author_email`).
 */
class DiaryTagBackupRows
{
    /**
     * @return array{diary_tags: list<array<string, mixed>>, diary_tag_preferences: list<array<string, mixed>>}
     */
    public function for(User $user): array
    {
        $preferences = DiaryTagPreference::query()
            ->where('user_id', $user->getKey())
            ->with('tag:id,ulid,code,user_id')
            ->get();

        $byTag = $preferences->keyBy('diary_tag_id');

        $personal = DiaryTag::query()
            ->where('user_id', $user->getKey())
            ->whereNotNull('label')
            ->orderBy('id')
            ->get();

        return [
            'diary_tags' => array_values($personal->map(fn (DiaryTag $tag): array => [
                'ulid' => $tag->ulid,
                'author_email' => $user->email,
                'label' => $tag->label,
                'area' => $tag->area?->value,
                'default_sentence' => $tag->default_sentence,
                'archived' => $tag->archived_at !== null,
                'favourite' => (bool) $byTag->get($tag->getKey())?->favourite,
                'hidden' => (bool) $byTag->get($tag->getKey())?->hidden,
            ])->all()),
            'diary_tag_preferences' => array_values($preferences
                ->filter(fn (DiaryTagPreference $preference): bool => $preference->tag?->code !== null && ($preference->favourite || $preference->hidden))
                ->sortBy(fn (DiaryTagPreference $preference): string => (string) $preference->tag?->code)
                ->map(fn (DiaryTagPreference $preference): array => [
                    'system_code' => (string) $preference->tag?->code,
                    'favourite' => $preference->favourite,
                    'hidden' => $preference->hidden,
                ])
                ->all()),
        ];
    }
}
