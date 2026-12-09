<?php

namespace App\Services\Accompaniment;

use App\Models\DiaryTag;
use App\Models\DiaryTagPreference;
use App\Models\GoalArea;
use App\Models\SessionAppraisal;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A biblioteca de etiquetas do diário, como UMA pessoa a lê (E13, contributo 1, decisão 4):
 * as do sistema e as suas — nunca as de outra pessoa —, com as suas favoritas, as que escondeu
 * e quando usou cada uma pela última vez.
 *
 *  - `forPicker()`: o que o formulário da sessão oferece — sem as arquivadas nem as escondidas,
 *    favoritas primeiro, depois as usadas recentemente, depois por área.
 *  - `forManagement()`: a página «Etiquetas» — todas, com o estado de cada uma.
 *
 * Três consultas, seja qual for o número de etiquetas ou de sessões. Nenhuma contagem de uso:
 * só a data do último uso, para ordenar.
 */
final class DiaryTagLibrary
{
    public function __construct(private readonly CurrentOrganization $currentOrganization) {}

    /**
     * @return array{tags: list<array<string, mixed>>, areas: list<array{value: string, label: string}>, appraisals: list<array{value: string, label: string, goal_label: string}>}
     */
    public function forPicker(User $user): array
    {
        $rows = array_values(array_filter(
            $this->rows($user),
            fn (array $row): bool => ! $row['archived'] && ! $row['hidden'],
        ));

        return [
            'tags' => $rows,
            'areas' => GoalArea::options(),
            'appraisals' => SessionAppraisal::options(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forManagement(User $user): array
    {
        return $this->rows($user);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(User $user): array
    {
        /** @var Collection<int, DiaryTag> $tags */
        $tags = DiaryTag::query()->visibleTo($user)->get();

        $preferences = DiaryTagPreference::query()
            ->where('user_id', $user->getKey())
            ->get()
            ->keyBy('diary_tag_id');

        $lastUsed = DB::table('timetable_activity_session_tags')
            ->join('timetable_activity_sessions', 'timetable_activity_sessions.id', '=', 'timetable_activity_session_tags.timetable_activity_session_id')
            ->where('timetable_activity_sessions.organization_id', $this->currentOrganization->id())
            ->where('timetable_activity_sessions.user_id', $user->getKey())
            ->groupBy('timetable_activity_session_tags.diary_tag_id')
            ->selectRaw('timetable_activity_session_tags.diary_tag_id as tag_id, MAX(timetable_activity_sessions.occurs_on) as last_used')
            ->pluck('last_used', 'tag_id');

        $areaOrder = array_flip(array_map(fn (GoalArea $area): string => $area->value, GoalArea::cases()));

        $rows = $tags->map(function (DiaryTag $tag) use ($preferences, $lastUsed): array {
            /** @var DiaryTagPreference|null $preference */
            $preference = $preferences->get($tag->getKey());
            $used = $lastUsed->get($tag->getKey());

            return [
                'ulid' => $tag->ulid,
                'label' => (string) $tag->label,
                'area' => $tag->area?->value,
                'area_label' => $tag->area?->label(),
                'default_sentence' => $tag->default_sentence,
                'system' => $tag->isSystem(),
                'favourite' => (bool) $preference?->favourite,
                'hidden' => (bool) $preference?->hidden,
                'archived' => $tag->archived_at !== null,
                'last_used_on' => $used === null ? null : substr((string) $used, 0, 10),
                'sort_order' => $tag->sort_order,
            ];
        });

        return array_values($rows
            ->sortBy(fn (array $row): string => implode('|', [
                $row['favourite'] ? '0' : '1',
                // As usadas mais recentemente primeiro (datas invertidas para ordenar ascendente).
                $row['last_used_on'] === null ? '1|9999-99-99' : '0|'.strtr($row['last_used_on'], '0123456789', '9876543210'),
                str_pad((string) ($areaOrder[$row['area'] ?? 'other'] ?? 99), 3, '0', STR_PAD_LEFT),
                str_pad((string) $row['sort_order'], 4, '0', STR_PAD_LEFT),
                mb_strtolower($row['label']),
            ]))
            ->map(fn (array $row): array => array_diff_key($row, ['sort_order' => true]))
            ->values()
            ->all());
    }
}
