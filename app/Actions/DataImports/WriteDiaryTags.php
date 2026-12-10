<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\DiaryTag;
use App\Models\DiaryTagPreference;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\User;

/**
 * Escreve as `diary_tags` que o plano classificou como `new` (schema v37), ANTES das sessões
 * que as usam, sempre em nome da conta que confirma (o plano já provou que o ficheiro é dela e
 * que o destino é a sua organização pessoal). Os textos leem-se do instantâneo canónico pelo
 * ulid. Depois, as marcas favorita/escondida — das etiquetas restauradas e das do sistema (pelo
 * código; um código que este destino não conhece cai sem ruído).
 *
 * `idsByUlid` — as etiquetas que este restauro escreveu ou encontrou, pelo ulid DO FICHEIRO —
 * é o que as sessões usam para se ligarem às etiquetas pessoais.
 */
class WriteDiaryTags
{
    use ResolvesWrittenReferences;

    /** @var array<string, int> */
    public array $idsByUlid = [];

    /**
     * @param  array<int, array<string, mixed>>  $rows  the plan rows
     * @param  array<int, array<string, mixed>>  $canonical  the snapshot's tags
     * @param  array<int, array<string, mixed>>  $preferences  the snapshot's marks on the system set
     */
    public function write(array $rows, array $canonical, array $preferences, Organization $organization, User $actor): int
    {
        if ($organization->type !== OrganizationType::Personal) {
            return 0;
        }

        $details = collect($canonical)->keyBy('ulid');
        $created = 0;

        foreach ($rows as $row) {
            if ($row['classification'] === 'existing' && isset($row['existing_id'])) {
                $this->idsByUlid[(string) $row['ulid']] = (int) $row['existing_id'];

                continue;
            }

            if ($row['classification'] !== 'new') {
                continue;
            }

            $detail = $details->get($row['ulid']);

            if ($detail === null) {
                continue;
            }

            $tag = new DiaryTag;
            $tag->forceFill([
                'ulid' => $this->writableUlid($row),
                'organization_id' => $organization->getKey(),
                'user_id' => $actor->getKey(),
                'label' => $detail['label'],
                'area' => $detail['area'],
                'default_sentence' => $detail['default_sentence'],
                'archived_at' => $detail['archived'] ? now() : null,
            ])->save();

            $this->idsByUlid[(string) $row['ulid']] = (int) $tag->getKey();
            $created++;

            if ($detail['favourite'] || $detail['hidden']) {
                $this->mark($organization, $actor, (int) $tag->getKey(), $detail['favourite'], $detail['hidden']);
            }
        }

        if ($preferences !== []) {
            $system = DiaryTag::query()
                ->whereNull('user_id')
                ->whereIn('code', array_column($preferences, 'system_code'))
                ->pluck('id', 'code');

            foreach ($preferences as $preference) {
                $id = $system->get($preference['system_code']);

                if ($id !== null) {
                    $this->mark($organization, $actor, (int) $id, $preference['favourite'], $preference['hidden']);
                }
            }
        }

        return $created;
    }

    /**
     * Marca sem desfazer o que a pessoa já escolheu neste destino: só liga, nunca desliga.
     */
    private function mark(Organization $organization, User $actor, int $tagId, bool $favourite, bool $hidden): void
    {
        $preference = DiaryTagPreference::query()
            ->where('user_id', $actor->getKey())
            ->where('diary_tag_id', $tagId)
            ->first() ?? new DiaryTagPreference;

        $preference->forceFill([
            'organization_id' => $organization->getKey(),
            'user_id' => $actor->getKey(),
            'diary_tag_id' => $tagId,
            'favourite' => ((bool) $preference->favourite || $favourite) && ! ((bool) $preference->hidden || $hidden),
            'hidden' => (bool) $preference->hidden || $hidden,
        ])->save();
    }
}
