<?php

namespace App\Services\Import\Backup;

use App\Models\AcademicYear;
use App\Models\AssessmentProfileVersion;
use App\Models\Enrollment;
use App\Models\ProfileVersionDomain;
use App\Models\ProfileVersionPeriod;
use App\Models\ScaleLevel;
use App\Models\SchoolClass;

/**
 * Schema v62 — as mesmas regras de coerência que a aplicação aplica quando estas linhas são escritas no
 * ecrã, aplicadas a uma inscrição que JÁ EXISTE no destino (o plano) ou que o restauro acabou de escrever
 * (a escrita):
 *
 *  - uma decisão por domínio só vale para um domínio do perfil da turma, com um nível da escala desse perfil
 *    (DecideDomainAppreciation);
 *  - um resultado externo só se prende a um período do perfil da turma e só leva um nível da escala dela
 *    (RecordExternalSubjectResultRequest);
 *  - um período sem frequência começa dentro do ano letivo da turma (SubjectParticipationRules).
 *
 * Só ids do destino: o que é coerente decide-se contra o que lá está, nunca contra o que o ficheiro diz.
 */
class StudentContextCoherence
{
    /** @var array<int, array{class: SchoolClass|null, version_id: int|null, scale_id: int|null}> */
    private array $byEnrollment = [];

    public function decisionFits(int $enrollmentId, int $domainId, int $scaleLevelId): bool
    {
        $facts = $this->facts($enrollmentId);

        return $facts['version_id'] !== null && $facts['scale_id'] !== null
            && ProfileVersionDomain::query()->where('assessment_profile_version_id', $facts['version_id'])->where('domain_id', $domainId)->exists()
            && (int) ScaleLevel::query()->whereKey($scaleLevelId)->value('scale_id') === $facts['scale_id'];
    }

    public function externalResultFits(int $enrollmentId, ?int $versionPeriodId, ?int $scaleLevelId): bool
    {
        $facts = $this->facts($enrollmentId);

        if ($versionPeriodId !== null && (int) ProfileVersionPeriod::query()->whereKey($versionPeriodId)->value('assessment_profile_version_id') !== $facts['version_id']) {
            return false;
        }

        return $scaleLevelId === null
            || ($facts['scale_id'] !== null && (int) ScaleLevel::query()->whereKey($scaleLevelId)->value('scale_id') === $facts['scale_id']);
    }

    public function participationFits(int $enrollmentId, string $effectiveFrom): bool
    {
        $class = $this->facts($enrollmentId)['class'];
        $year = $class === null ? null : AcademicYear::query()->find($class->academic_year_id);

        return $year instanceof AcademicYear && $effectiveFrom >= $year->starts_on->toDateString() && $effectiveFrom <= $year->ends_on->toDateString();
    }

    /**
     * The destination level of a scale whose destination id is known, by code.
     */
    public function levelId(int $scaleId, string $code): ?int
    {
        $id = ScaleLevel::query()->where('scale_id', $scaleId)->where('code', $code)->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * @return array{class: SchoolClass|null, version_id: int|null, scale_id: int|null}
     */
    private function facts(int $enrollmentId): array
    {
        if (! array_key_exists($enrollmentId, $this->byEnrollment)) {
            $class = Enrollment::query()->with('schoolClass')->find($enrollmentId)?->schoolClass;
            $versionId = $class?->assessment_profile_version_id === null ? null : (int) $class->assessment_profile_version_id;
            $scaleId = $versionId === null ? null : AssessmentProfileVersion::query()->whereKey($versionId)->value('scale_id');

            $this->byEnrollment[$enrollmentId] = ['class' => $class, 'version_id' => $versionId, 'scale_id' => $scaleId === null ? null : (int) $scaleId];
        }

        return $this->byEnrollment[$enrollmentId];
    }
}
