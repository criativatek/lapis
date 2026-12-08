<?php

namespace App\Services\Assessment;

use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\ProfileVersionStatus;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Assessment\ProfileVersionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Arquivar e recuperar perfis de avaliação e a sua versão disponível (9.3).
 *
 * ARQUIVAR NÃO ELIMINA NEM ALTERA NADA DO QUE JÁ FOI AVALIADO. As turmas
 * continuam a apontar para a versão que têm, e os resultados, classificações,
 * instantâneos e momentos ficam exatamente como estão: o cálculo lê sempre a
 * versão da própria turma. O que muda é só o que se SUGERE para utilizações
 * novas — um perfil arquivado, ou sem versão disponível, deixa de aparecer nos
 * seletores e é recusado pelo servidor numa atribuição nova.
 *
 * Arquivar a versão disponível passa-a de «ativa» a «retirada» e limpa o
 * ponteiro do perfil. Nunca toca no conteúdo da regra: é a mesma escrita
 * controlada que o `ActivateProfileVersion` usa para substituir uma versão.
 */
class ArchiveAssessmentProfile
{
    public function __construct(protected AuditLog $audit) {}

    public function archiveProfile(AssessmentProfile $profile, User $actor): void
    {
        if ($profile->isArchived()) {
            throw ProfileVersionException::alreadyArchived();
        }

        DB::transaction(function () use ($profile, $actor): void {
            $profile->forceFill(['archived_at' => Carbon::now(), 'archived_by' => $actor->getKey()])->save();

            $this->audit->record(
                'assessment_profile.archived',
                $profile,
                $actor,
                'Perfil de avaliação arquivado.',
                ['assessment_profile_id' => $profile->id],
            );
        });
    }

    public function restoreProfile(AssessmentProfile $profile, User $actor): void
    {
        if (! $profile->isArchived()) {
            throw ProfileVersionException::notArchived();
        }

        DB::transaction(function () use ($profile, $actor): void {
            $profile->forceFill(['archived_at' => null, 'archived_by' => null])->save();

            $this->audit->record(
                'assessment_profile.restored',
                $profile,
                $actor,
                'Perfil de avaliação recuperado.',
                ['assessment_profile_id' => $profile->id],
            );
        });
    }

    /**
     * A versão disponível passa a arquivada («retirada») e o perfil fica sem
     * versão disponível.
     */
    public function archiveAvailableVersion(AssessmentProfile $profile, User $actor): int
    {
        return DB::transaction(function () use ($profile, $actor): int {
            $version = $this->lockedAvailableVersion($profile);

            if ($version === null) {
                throw ProfileVersionException::noAvailableVersionToArchive();
            }

            $this->writeFrozen($version, ['status' => ProfileVersionStatus::Retired]);
            $profile->forceFill(['current_version_id' => null])->save();

            $this->audit->record(
                'profile_version.archived',
                $version,
                $actor,
                "Versão {$version->version_number} do perfil arquivada.",
                ['version_number' => $version->version_number, 'assessment_profile_id' => $profile->id],
            );

            return $version->version_number;
        });
    }

    /**
     * Recupera uma versão arquivada como a versão disponível. Recusa-se se o
     * perfil já tem outra versão disponível: só há uma de cada vez.
     */
    public function restoreVersion(AssessmentProfile $profile, AssessmentProfileVersion $version, User $actor): int
    {
        if ($version->assessment_profile_id !== $profile->id || $version->status !== ProfileVersionStatus::Retired) {
            throw ProfileVersionException::notRestorable();
        }

        return DB::transaction(function () use ($profile, $version, $actor): int {
            if ($this->lockedAvailableVersion($profile) !== null || $profile->current_version_id !== null) {
                throw ProfileVersionException::alreadyHasAvailableVersion();
            }

            $this->writeFrozen($version, ['status' => ProfileVersionStatus::Active]);
            $profile->forceFill(['current_version_id' => $version->getKey()])->save();

            $this->audit->record(
                'profile_version.restored',
                $version,
                $actor,
                "Versão {$version->version_number} do perfil recuperada.",
                ['version_number' => $version->version_number, 'assessment_profile_id' => $profile->id],
            );

            return $version->version_number;
        });
    }

    protected function lockedAvailableVersion(AssessmentProfile $profile): ?AssessmentProfileVersion
    {
        return AssessmentProfileVersion::query()
            ->where('assessment_profile_id', $profile->id)
            ->where('status', ProfileVersionStatus::Active->value)
            ->lockForUpdate()
            ->first();
    }

    /**
     * Escrita controlada numa linha congelada: só o estado do ciclo de vida, nunca
     * o conteúdo da regra. O escape fecha logo a seguir.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function writeFrozen(AssessmentProfileVersion $version, array $attributes): void
    {
        $version->allowFrozenWrite = true;
        $version->forceFill($attributes)->save();
        $version->allowFrozenWrite = false;
    }
}
