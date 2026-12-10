<?php

namespace App\Services\Import\Backup;

use App\Models\GoalArea;
use App\Models\PedagogicalResource;
use App\Models\PedagogicalResourceFacet;
use App\Models\PedagogicalResourceKind;
use Illuminate\Support\Str;

/**
 * Schema v43 (E13, EE17) — valida as coleções `pedagogical_resources` (os recursos e estratégias do
 * exportador) e `pedagogical_resource_links` (as referências a eles nos objetivos e nas sessões do
 * exportador). A lista branca é exatamente o que PedagogicalResourceBackupRows escreve; `id`,
 * `organization_id` e `user_id` caem mesmo que um ficheiro editado à mão os traga. Ausentes num
 * backup ≤42 ⇒ nenhuma linha, nunca um erro. Os motivos são frases fixas — nunca o texto.
 *
 * Uma ligação que não seja http/https (`javascript:`, `data:`, `file:`) recusa o recurso inteiro.
 * Uma referência inválida, ou a um recurso que o ficheiro não traz, cai em silêncio: nunca se
 * restaura uma referência sem o seu alvo.
 */
final class ValidatePedagogicalResourceRows
{
    /**
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array{pedagogical_resources: list<array<string, mixed>>, pedagogical_resource_links: list<array{resource_ulid: string, target: string, target_ulid: string}>}
     */
    public function validate(array $decoded, array &$rowIssues): array
    {
        $resources = $this->resources($decoded['pedagogical_resources'] ?? [], $rowIssues);

        return [
            'pedagogical_resources' => $resources,
            'pedagogical_resource_links' => $this->links($decoded['pedagogical_resource_links'] ?? [], array_column($resources, 'ulid')),
        ];
    }

    /**
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function resources(mixed $rowsIn, array &$rowIssues): array
    {
        if (! is_array($rowsIn)) {
            return [];
        }

        $valid = [];
        $seen = [];

        foreach ($rowsIn as $row) {
            if (! is_array($row)) {
                continue;
            }

            $ulid = $row['ulid'] ?? null;
            $title = $this->line($row['title'] ?? null);
            $url = $this->line($row['url'] ?? null);
            $tags = $this->tags($row['tags'] ?? []);

            $ok = is_string($ulid) && Str::isUlid($ulid)
                && is_string($row['kind'] ?? null) && PedagogicalResourceKind::tryFrom($row['kind']) !== null
                && $title !== null && mb_strlen($title) <= PedagogicalResource::TITLE_MAX
                && $this->optionalText($row['description'] ?? null, PedagogicalResource::DESCRIPTION_MAX)
                && ($url === null || (mb_strlen($url) <= PedagogicalResource::URL_MAX && $this->isWebUrl($url)))
                && $this->optionalText($row['source'] ?? null, PedagogicalResource::SOURCE_MAX)
                && $this->optionalText($row['licence_note'] ?? null, PedagogicalResource::LICENCE_MAX)
                && $tags !== null
                && is_bool($row['shared'] ?? false)
                && is_bool($row['archived'] ?? false)
                && is_bool($row['favourite'] ?? false);

            if (! $ok) {
                $rowIssues[] = ['domain' => 'pedagogical_resources', 'ulid' => is_string($ulid) && Str::isUlid($ulid) ? $ulid : null, 'reason' => (string) __('Recurso da biblioteca com campos em falta ou inválidos.')];

                continue;
            }

            if (isset($seen[$ulid])) {
                $rowIssues[] = ['domain' => 'pedagogical_resources', 'ulid' => $ulid, 'reason' => (string) __('Recurso duplicado neste ficheiro.')];

                continue;
            }

            $seen[$ulid] = true;
            $valid[] = [
                'ulid' => $ulid,
                'author_email' => is_string($row['author_email'] ?? null) ? $row['author_email'] : null,
                'kind' => (string) $row['kind'],
                'title' => $title,
                'description' => $this->multiline($row['description'] ?? null),
                'url' => $url,
                'source' => $this->line($row['source'] ?? null),
                'licence_note' => $this->line($row['licence_note'] ?? null),
                'tags' => $tags,
                'shared' => ($row['shared'] ?? false) === true,
                'archived' => ($row['archived'] ?? false) === true,
                'favourite' => ($row['favourite'] ?? false) === true,
            ];
        }

        return $valid;
    }

    /**
     * As etiquetas de um recurso: faceta conhecida, valor de texto curto (uma área tem de ser da
     * lista). Sem repetições. `null` quando a coleção não é uma lista válida.
     *
     * @return list<array{facet: string, value: string}>|null
     */
    private function tags(mixed $rowsIn): ?array
    {
        if (! is_array($rowsIn)) {
            return null;
        }

        $tags = [];

        foreach ($rowsIn as $tag) {
            $facet = is_array($tag) && is_string($tag['facet'] ?? null) ? PedagogicalResourceFacet::tryFrom($tag['facet']) : null;
            $value = is_array($tag) ? $this->line($tag['value'] ?? null) : null;

            if ($facet === null || $value === null || mb_strlen($value) > PedagogicalResourceFacet::VALUE_MAX) {
                return null;
            }

            if ($facet === PedagogicalResourceFacet::Area && GoalArea::tryFrom($value) === null) {
                return null;
            }

            $tags[$facet->value.':'.mb_strtolower($value)] ??= ['facet' => $facet->value, 'value' => $value];
        }

        return array_values($tags);
    }

    /**
     * @param  list<string>  $resourceUlids
     * @return list<array{resource_ulid: string, target: string, target_ulid: string}>
     */
    private function links(mixed $rowsIn, array $resourceUlids): array
    {
        if (! is_array($rowsIn)) {
            return [];
        }

        $known = array_flip($resourceUlids);
        $valid = [];

        foreach ($rowsIn as $row) {
            $resource = is_array($row) ? ($row['resource_ulid'] ?? null) : null;
            $target = is_array($row) ? ($row['target'] ?? null) : null;
            $targetUlid = is_array($row) ? ($row['target_ulid'] ?? null) : null;

            if (! is_string($resource) || ! isset($known[$resource])
                || ! in_array($target, ['student_goal', 'occurrence'], true)
                || ! is_string($targetUlid) || ! Str::isUlid($targetUlid)) {
                continue;
            }

            $valid[$resource.'|'.$target.'|'.$targetUlid] = ['resource_ulid' => $resource, 'target' => $target, 'target_ulid' => $targetUlid];
        }

        return array_values($valid);
    }

    private function isWebUrl(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true)
            && (string) parse_url($url, PHP_URL_HOST) !== '';
    }

    private function optionalText(mixed $value, int $max): bool
    {
        return $value === null || (is_string($value) && mb_strlen($value) <= $max);
    }

    private function line(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $clean = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return $clean === '' ? null : $clean;
    }

    private function multiline(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $clean = trim(str_replace("\r\n", "\n", $value));

        return $clean === '' ? null : $clean;
    }
}
