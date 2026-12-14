<?php

namespace App\Services\Assessment;

use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\ProfileVersionStatus;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Assessment\ProfileVersionException;
use Illuminate\Support\Facades\DB;

/**
 * Descarta a versão em preparação de um perfil que já tem uma versão disponível.
 *
 * Não confundir com eliminar o perfil: a versão disponível, as turmas, as
 * classificações e os momentos ficam exatamente como estão. Só se descarta um
 * rascunho que nunca foi ativado e que nada referencia — se alguma tabela
 * apontar para ele, recusa-se, em vez de apagar o que não se vê.
 */
class DiscardDraftVersion
{
    /**
     * Tudo o que pode apontar para uma versão de perfil e impedir a sua remoção.
     * As tabelas com `cascadeOnDelete` (domínios e períodos da versão) não
     * entram: são partes da própria versão. Um teste confere esta lista com as
     * chaves estrangeiras do esquema.
     *
     * @var list<array{0: string, 1: string}>
     */
    public const REFERENCES = [
        ['classes', 'assessment_profile_version_id'],
        ['calculation_snapshots', 'assessment_profile_version_id'],
        ['classifications', 'assessment_profile_version_id'],
        ['class_profile_migrations', 'from_version_id'],
        ['class_profile_migrations', 'to_version_id'],
        ['class_domain_reassociations', 'profile_version_id'],
        ['self_assessment_templates', 'assessment_profile_version_id'],
        ['assessment_moments', 'assessment_profile_version_id'],
        ['assessment_profiles', 'current_version_id'],
        ['assessment_profile_versions', 'created_from_version_id'],
        ['assessment_profile_versions', 'superseded_by_version_id'],
    ];

    public function __construct(protected AuditLog $audit) {}

    public function discard(AssessmentProfile $profile, User $actor): int
    {
        $draft = $profile->draftVersion();

        if ($draft === null) {
            throw ProfileVersionException::noDraft();
        }

        if ($draft->status !== ProfileVersionStatus::Draft || $draft->isFrozen() || $draft->activated_at !== null) {
            throw ProfileVersionException::draftInUse();
        }

        $hasAvailable = $profile->current_version_id !== null
            && $profile->versions()->where('status', ProfileVersionStatus::Active->value)->exists();

        if (! $hasAvailable) {
            throw ProfileVersionException::noAvailableVersion();
        }

        return DB::transaction(function () use ($profile, $draft, $actor): int {
            if ($this->isReferenced($draft)) {
                throw ProfileVersionException::draftInUse();
            }

            $number = $draft->version_number;
            $draft->delete();

            $this->audit->record(
                'profile_version.discarded',
                $profile,
                $actor,
                "Versão {$number} do perfil em preparação descartada.",
                ['version_number' => $number, 'assessment_profile_id' => $profile->id],
            );

            return $number;
        });
    }

    protected function isReferenced(AssessmentProfileVersion $version): bool
    {
        foreach (self::REFERENCES as [$table, $column]) {
            if (DB::table($table)->where($column, $version->getKey())->exists()) {
                return true;
            }
        }

        return false;
    }
}
