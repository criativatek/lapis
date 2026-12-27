<?php

namespace App\Services\Assessment;

use App\Models\ClassProfileMigration;
use App\Models\Domain;
use App\Models\ProfileVersionDomain;
use App\Models\SchoolClass;
use Illuminate\Support\Facades\DB;

/**
 * Os domínios que já não fazem parte da versão do perfil em vigor na turma, ditos
 * no contexto em que foram usados (decisão 9.6).
 *
 * As pontuações lançadas sob um domínio que uma versão posterior retirou
 * CONTINUAM GUARDADAS e continuam a ver-se, mas fora do cálculo do período: nunca
 * regressam sozinhas ao desempenho por domínio, à pauta nem ao acumulado, e os
 * momentos consolidados nunca se recalculam. Contam, como todas as questões
 * aplicáveis, para a classificação do elemento (ADR-0022, domain-model §6.0). Esta classe só TRADUZ — não calcula nada nem escreve nada: diz que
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

        // Um domínio que nunca esteve neste perfil veio de OUTRO (mudança de disciplina):
        // o histórico da própria turma diz de que perfil e versão.
        $unplaced = array_values(array_diff($removed, array_keys($lastVersion)));
        $origins = $unplaced === [] ? [] : $this->originFromMigrations($class, $unplaced);

        $context = [];

        foreach ($ids as $domainId) {
            $name = $names[$domainId] ?? __('Domínio removido');
            $isRemoved = in_array($domainId, $removed, true);
            $lastNumber = $lastVersion[$domainId] ?? null;
            $origin = $origins[$domainId] ?? null;

            $context[$domainId] = [
                'name' => $name,
                'outside_calculation' => $isRemoved,
                'last_version_number' => $lastNumber ?? ($origin['version_number'] ?? null),
                'label' => $isRemoved ? $this->label($name, $lastNumber ?? ($origin['version_number'] ?? null), $origin['profile_name'] ?? null) : $name,
                'note' => $isRemoved ? $this->note($lastNumber ?? ($origin['version_number'] ?? null), $origin['profile_name'] ?? null) : null,
            ];
        }

        return $context;
    }

    public function label(string $name, ?int $lastVersionNumber, ?string $profileName = null): string
    {
        return "{$name} — {$this->note($lastVersionNumber, $profileName)}";
    }

    /** O contexto sem o nome: «versão 2 do perfil; fora do cálculo do período». */
    public function note(?int $lastVersionNumber, ?string $profileName = null): string
    {
        if ($profileName !== null && $lastVersionNumber !== null) {
            return __(':profile, versão :number · fora do cálculo do período', ['profile' => $profileName, 'number' => $lastVersionNumber]);
        }

        return $lastVersionNumber === null
            ? __('fora do cálculo do período')
            : __('versão :number do perfil; fora do cálculo do período', ['number' => $lastVersionNumber]);
    }

    /**
     * De que perfil e versão veio cada domínio, segundo a migração de perfil mais
     * recente da turma cuja versão de origem o continha. Uma só consulta.
     * Uma troca direta de perfil (sem classificações) não deixa registo aqui: nesse
     * caso fica a nota genérica.
     *
     * @param  list<int>  $domainIds
     * @return array<int, array{profile_name: string, version_number: int}>
     */
    protected function originFromMigrations(SchoolClass $class, array $domainIds): array
    {
        $rows = ClassProfileMigration::query()
            ->join('profile_version_domains', 'profile_version_domains.assessment_profile_version_id', '=', 'class_profile_migrations.from_version_id')
            ->join('assessment_profile_versions', 'assessment_profile_versions.id', '=', 'class_profile_migrations.from_version_id')
            ->join('assessment_profiles', 'assessment_profiles.id', '=', 'assessment_profile_versions.assessment_profile_id')
            ->where('class_profile_migrations.class_id', $class->getKey())
            ->whereIn('profile_version_domains.domain_id', $domainIds)
            ->orderByDesc('class_profile_migrations.confirmed_at')->orderByDesc('class_profile_migrations.id')
            ->get(['profile_version_domains.domain_id', 'assessment_profiles.name', 'assessment_profile_versions.version_number']);

        $origins = [];
        foreach ($rows as $row) {
            $origins[(int) $row->getAttribute('domain_id')] ??= [
                'profile_name' => (string) $row->getAttribute('name'),
                'version_number' => (int) $row->getAttribute('version_number'),
            ];
        }

        return $origins;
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
