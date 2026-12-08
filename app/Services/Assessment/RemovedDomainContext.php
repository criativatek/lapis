<?php

namespace App\Services\Assessment;

use App\Models\Domain;
use App\Models\ProfileVersionDomain;
use App\Models\SchoolClass;
use Illuminate\Support\Facades\DB;

/**
 * Os domínios que já não fazem parte da versão do perfil em vigor na turma, ditos
 * no contexto em que foram usados (decisão 9.6).
 *
 * As pontuações lançadas sob um domínio que uma versão posterior retirou
 * CONTINUAM GUARDADAS e continuam a ver-se, mas fora do cálculo atual: nunca
 * regressam sozinhas ao resultado, e os momentos consolidados nunca se
 * recalculam. Esta classe só TRADUZ — não calcula nada nem escreve nada: diz que
 * o domínio saiu e em que última versão do perfil da turma ainda esteve.
 */
class RemovedDomainContext
{
    /**
     * @param  iterable<int>  $domainIds
     * @return array<int, array{name: string, outside_calculation: bool, last_version_number: int|null, label: string, note: string|null}>
     */
    public function for(SchoolClass $class, iterable $domainIds): array
    {
        $ids = [];
        foreach ($domainIds as $domainId) {
            $ids[(int) $domainId] = true;
        }
        $ids = array_keys($ids);

        if ($ids === []) {
            return [];
        }

        /** @var array<int, string> $names */
        $names = Domain::query()->whereIn('id', $ids)->pluck('name', 'id')->all();

        $version = $class->profileVersion;
        $currentIds = $version === null
            ? []
            : $version->domains()->pluck('domain_id')->map(fn ($id): int => (int) $id)->all();

        $removed = array_values(array_diff($ids, $currentIds));
        $lastVersion = $version === null || $removed === [] ? [] : $this->lastVersionContaining($version->assessment_profile_id, $removed);

        $context = [];

        foreach ($ids as $domainId) {
            $name = $names[$domainId] ?? __('Domínio removido');
            $isRemoved = in_array($domainId, $removed, true);
            $lastNumber = $lastVersion[$domainId] ?? null;

            $context[$domainId] = [
                'name' => $name,
                'outside_calculation' => $isRemoved,
                'last_version_number' => $lastNumber,
                'label' => $isRemoved ? $this->label($name, $lastNumber) : $name,
                'note' => $isRemoved ? $this->note($lastNumber) : null,
            ];
        }

        return $context;
    }

    public function label(string $name, ?int $lastVersionNumber): string
    {
        return "{$name} — {$this->note($lastVersionNumber)}";
    }

    /** O contexto sem o nome: «versão 2 do perfil; fora do cálculo atual». */
    public function note(?int $lastVersionNumber): string
    {
        return $lastVersionNumber === null
            ? __('fora do cálculo atual')
            : __('versão :number do perfil; fora do cálculo atual', ['number' => $lastVersionNumber]);
    }

    /**
     * A última versão (a de número mais alto) do perfil que continha cada domínio.
     *
     * @param  list<int>  $domainIds
     * @return array<int, int>
     */
    protected function lastVersionContaining(int $profileId, array $domainIds): array
    {
        return ProfileVersionDomain::query()
            ->join('assessment_profile_versions', 'assessment_profile_versions.id', '=', 'profile_version_domains.assessment_profile_version_id')
            ->where('assessment_profile_versions.assessment_profile_id', $profileId)
            // Uma versão em preparação nunca esteve em vigor: não conta como «última versão».
            ->where('assessment_profile_versions.status', '!=', 'draft')
            ->whereIn('profile_version_domains.domain_id', $domainIds)
            ->groupBy('profile_version_domains.domain_id')
            ->select('profile_version_domains.domain_id', DB::raw('MAX(assessment_profile_versions.version_number) as last_number'))
            ->pluck('last_number', 'domain_id')
            ->map(fn ($number): int => (int) $number)
            ->all();
    }
}
