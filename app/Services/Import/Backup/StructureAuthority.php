<?php

namespace App\Services\Import\Backup;

use App\Models\Organization;
use App\Models\User;

/**
 * Um restauro não cria o que quem o faz não pode criar à mão.
 *
 * Os anos letivos e os seus períodos, as disciplinas, as escalas, os domínios e os perfis de avaliação são de quem
 * gere a organização (AcademicYearPolicy, SubjectPolicy, ScalePolicy, AssessmentProfilePolicy). Numa instituição,
 * para um membro que não é o responsável, as linhas desses domínios que seriam novas ficam recusadas com o motivo;
 * o que já existe na organização continua a servir de referência, e o resto do ficheiro restaura-se. O que deles
 * depende é recusado pelos próprios planos (um ano ou uma disciplina que não existem não se resolvem).
 */
final class StructureAuthority
{
    public static function mayCreate(Organization $destination, User $actor): bool
    {
        return $destination->isPersonal() || $actor->owns($destination);
    }

    /**
     * @template TRow of array<string, mixed>
     *
     * @param  TRow  $row
     * @param  string  $kind  o domínio do plano a que a linha pertence, para a recusa o nomear
     * @return array<string, mixed>
     */
    public static function refuseNew(array $row, bool $mayCreate, string $kind): array
    {
        if ($mayCreate || ($row['classification'] ?? null) !== 'new') {
            return $row;
        }

        return [
            ...$row,
            'classification' => 'invalid',
            // Distingue esta recusa das outras: o que dependa de um domínio assim recusado também não entra.
            'structure_refused' => true,
            'reason' => self::reason($kind),
        ];
    }

    /** Uma frase por tipo: «elemento» confundia-se com o elemento de avaliação. */
    private static function reason(string $kind): string
    {
        [$thing, $pronoun] = match ($kind) {
            'academic_years' => [__('este ano letivo'), 'o'],
            'academic_periods' => [__('este período letivo'), 'o'],
            'subjects' => [__('esta disciplina'), 'a'],
            'scales' => [__('esta escala'), 'a'],
            'domains' => [__('este domínio'), 'o'],
            'assessment_profiles' => [__('este perfil de avaliação'), 'o'],
            'assessment_profile_versions' => [__('esta versão do perfil de avaliação'), 'a'],
            'profile_version_domains' => [__('este domínio do perfil de avaliação'), 'o'],
            default => [__('este período do perfil de avaliação'), 'o'],
        };

        return (string) __('Só o responsável da organização pode criar :this: o restauro não :pronoun cria. Peça ao responsável que :pronoun crie e volte a carregar a cópia.', ['this' => (string) $thing, 'pronoun' => $pronoun]);
    }
}
