<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\PedagogicalResource;
use App\Models\PedagogicalResourceFavourite;
use App\Models\PedagogicalResourceTag;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Escreve os `pedagogical_resources` que o plano classificou como `new` (schema v43), sempre em
 * nome da conta que confirma (o plano já provou que o ficheiro é dela e que o destino é a sua
 * organização pessoal). Os textos leem-se do instantâneo canónico pelo ulid. Numa conta pessoal
 * não se partilha: um recurso que vinha partilhado volta PRIVADO.
 *
 * Depois dos objetivos e das sessões, `writeLinks()` restaura as referências — só quando o recurso
 * E o alvo (objetivo ou sessão) foram escritos ou encontrados por este restauro; senão a referência
 * cai (nunca uma referência inválida). Repetir o restauro não duplica nada (a ligação é única).
 */
class WritePedagogicalResources
{
    use ResolvesWrittenReferences;

    /**
     * Os recursos que este restauro escreveu ou encontrou, pelo ulid DO FICHEIRO.
     *
     * @var array<string, int>
     */
    public array $idsByUlid = [];

    /**
     * @param  array<int, array<string, mixed>>  $rows  the plan rows
     * @param  array<int, array<string, mixed>>  $canonical  the snapshot's resources
     */
    public function write(array $rows, array $canonical, Organization $organization, User $actor): int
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

            $resource = new PedagogicalResource;
            $resource->forceFill([
                'ulid' => $this->writableUlid($row),
                'organization_id' => $organization->getKey(),
                'user_id' => $actor->getKey(),
                'kind' => $detail['kind'],
                'title' => $detail['title'],
                'description' => $detail['description'],
                'url' => $detail['url'],
                'source' => $detail['source'],
                'licence_note' => $detail['licence_note'],
                'shared_at' => null,
                'archived_at' => $detail['archived'] ? now() : null,
            ])->save();

            foreach ($detail['tags'] as $tag) {
                $line = new PedagogicalResourceTag;
                $line->forceFill([
                    'pedagogical_resource_id' => $resource->getKey(),
                    'facet' => $tag['facet'],
                    'value' => $tag['value'],
                ])->save();
            }

            if ($detail['favourite']) {
                $favourite = new PedagogicalResourceFavourite;
                $favourite->forceFill([
                    'organization_id' => $organization->getKey(),
                    'user_id' => $actor->getKey(),
                    'pedagogical_resource_id' => $resource->getKey(),
                ])->save();
            }

            $this->idsByUlid[(string) $row['ulid']] = (int) $resource->getKey();
            $created++;
        }

        return $created;
    }

    /**
     * As referências a estes recursos nos objetivos e nas sessões que este restauro escreveu ou
     * encontrou. Devolve quantas se criaram.
     *
     * @param  array<int, array{resource_ulid: string, target: string, target_ulid: string}>  $links
     * @param  array<string, int>  $goalsByUlid  os objetivos escritos ou encontrados, pelo ulid do ficheiro
     * @param  array<string, int>  $sessionsByUlid  as sessões escritas ou encontradas, pelo ulid do ficheiro
     */
    public function writeLinks(array $links, array $goalsByUlid, array $sessionsByUlid, User $actor): int
    {
        $created = 0;
        $now = now();

        foreach ($links as $link) {
            $resourceId = $this->idsByUlid[$link['resource_ulid']] ?? null;

            if ($resourceId === null) {
                continue;
            }

            if ($link['target'] === 'student_goal' && isset($goalsByUlid[$link['target_ulid']])) {
                $created += DB::table('student_goal_resources')->insertOrIgnore([
                    'student_goal_id' => $goalsByUlid[$link['target_ulid']],
                    'pedagogical_resource_id' => $resourceId,
                    'added_by' => $actor->getKey(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            if ($link['target'] === 'occurrence' && isset($sessionsByUlid[$link['target_ulid']])) {
                $created += DB::table('timetable_activity_session_resources')->insertOrIgnore([
                    'timetable_activity_session_id' => $sessionsByUlid[$link['target_ulid']],
                    'pedagogical_resource_id' => $resourceId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        return $created;
    }
}
