<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\ClassCharacterisation;
use App\Models\DomainAppreciationDecision;
use App\Models\EnrollmentCharacterisation;
use App\Models\EnrollmentCharacterisationSourceMeasure;
use App\Models\ExternalSubjectResult;
use App\Models\Organization;
use App\Models\ProfileVersionPeriod;
use App\Models\StudentDistinction;
use App\Models\SubjectParticipation;
use App\Models\User;
use App\Services\Import\Backup\StudentContextCoherence;
use App\Services\Import\Backup\ValidateCompletenessRows;
use Illuminate\Support\Carbon;

/**
 * Escreve o que BuildStudentContextPlan classificou como `new` (schema v62): as caracterizações do
 * aluno (com as medidas de origem) e da turma, as decisões por domínio, os períodos sem frequência,
 * os resultados externos e as marcas «são alunos diferentes».
 *
 * O texto lê-se do instantâneo canónico pelo ulid; as linhas do plano não o levam. Só inserção: antes de
 * cada escrita volta a verificar-se o que a tabela impõe (uma caracterização por inscrição, uma decisão
 * por domínio, janelas que não se sobrepõem, um resultado externo por período) — o destino pode ter
 * mudado entre o plano e a escrita — e a linha em conflito fica de fora, contada em `$skipped`.
 *
 * Uma caracterização restaurada não escreve revisões: o histórico de alterações não viaja (o texto chega
 * tal como estava na origem, com a data e o autor da última alteração).
 */
class WriteStudentContext
{
    use ResolvesWrittenReferences;

    /** @var array<string, int> the rows planned as `new` that were not written, by domain */
    public array $skipped = [];

    private ?StudentContextCoherence $coherence = null;

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $rows  the plan rows
     * @param  array<string, mixed>  $canonical
     * @param  array<string, int>  $classesByUlid
     * @param  array<string, int>  $enrollmentsByUlid
     * @param  array<string, int>  $studentsByUlid
     * @param  array<string, int>  $periodsByUlid
     * @param  array<string, int>  $domainsByUlid
     * @param  array<string, int>  $profileVersionsByUlid
     * @param  array<string, int>  $scalesByRef
     * @param  array<string, int>  $scaleLevelsByRef
     * @return array<string, int> created, by domain
     */
    public function write(
        array $rows,
        array $canonical,
        Organization $organization,
        array $classesByUlid,
        array $enrollmentsByUlid,
        array $studentsByUlid,
        array $periodsByUlid,
        array $domainsByUlid,
        array $profileVersionsByUlid,
        array $scalesByRef,
        array $scaleLevelsByRef,
    ): array {
        $organizationId = (int) $organization->getKey();

        return [
            'enrollment_characterisations' => $this->enrollmentCharacterisations($rows['enrollment_characterisations'] ?? [], $this->details($canonical, 'enrollment_characterisations'), $enrollmentsByUlid, $organizationId),
            'class_characterisations' => $this->classCharacterisations($rows['class_characterisations'] ?? [], $this->details($canonical, 'class_characterisations'), $classesByUlid, $organizationId),
            'domain_appreciation_decisions' => $this->decisions($rows['domain_appreciation_decisions'] ?? [], $this->details($canonical, 'domain_appreciation_decisions'), $enrollmentsByUlid, $periodsByUlid, $domainsByUlid, $scalesByRef, $scaleLevelsByRef, $organizationId),
            'subject_participations' => $this->participations($rows['subject_participations'] ?? [], $this->details($canonical, 'subject_participations'), $enrollmentsByUlid, $organizationId),
            'external_subject_results' => $this->externalResults($rows['external_subject_results'] ?? [], $this->details($canonical, 'external_subject_results'), $enrollmentsByUlid, $periodsByUlid, $profileVersionsByUlid, $scalesByRef, $scaleLevelsByRef, $organizationId),
            'student_distinctions' => $this->distinctions($rows['student_distinctions'] ?? [], $studentsByUlid, $organizationId),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, array<mixed>>  $details
     * @param  array<string, int>  $enrollmentsByUlid
     */
    private function enrollmentCharacterisations(array $rows, array $details, array $enrollmentsByUlid, int $organizationId): int
    {
        $created = 0;

        foreach ($this->newRows($rows) as $row) {
            $detail = $details[$row['ulid']] ?? null;
            $enrollmentId = $this->resolveRequiredId($row['enrollment_ulid'], $enrollmentsByUlid, 'enrollment');

            if ($detail === null || $enrollmentId === null) {
                continue;
            }

            if (EnrollmentCharacterisation::query()->where('enrollment_id', $enrollmentId)->lockForUpdate()->exists()) {
                $this->skip('enrollment_characterisations');

                continue;
            }

            $characterisation = new EnrollmentCharacterisation;
            $characterisation->forceFill([
                'ulid' => $this->writableUlid($row),
                'organization_id' => $organizationId,
                'enrollment_id' => $enrollmentId,
                'summary' => $detail['summary'], 'strengths' => $detail['strengths'], 'interests' => $detail['interests'],
                'needs' => $detail['needs'], 'barriers' => $detail['barriers'], 'participation' => $detail['participation'],
                'updated_by' => $row['updated_by'] ?? null,
                'last_updated_at' => $this->dateTime($detail['last_updated_at'] ?? null),
            ])->save();

            foreach ($detail['source_measures'] ?? [] as $measure) {
                $source = new EnrollmentCharacterisationSourceMeasure;
                $source->forceFill([
                    // A measure ulid already taken elsewhere gets a new one (the characterisation itself may keep its own).
                    'ulid' => EnrollmentCharacterisationSourceMeasure::query()->withoutGlobalScopes()->where('ulid', $measure['ulid'])->exists() ? null : $measure['ulid'],
                    'organization_id' => $organizationId,
                    'enrollment_characterisation_id' => $characterisation->getKey(),
                    'support_measure_level' => $measure['support_measure_level'],
                    'support_measure_code' => $measure['support_measure_code'],
                    'raw_token' => $measure['original_code'],
                    'legal_framework_code' => $measure['legal_framework_code'] ?? null,
                    'unresolved_annotations' => $measure['unresolved_annotations'],
                    // The import batch is operational history and does not travel; the confirmation stays only
                    // when its author is the account that restores (like every other author field).
                    'import_batch_id' => null,
                    'confirmed_by' => $confirmedBy = $this->sameAuthor($measure['confirmed_by_email'] ?? null, $row),
                    // Both or neither: a confirmation without its author is not a confirmation.
                    'confirmed_at' => $confirmedBy === null ? null : $this->dateTime($measure['confirmed_at'] ?? null),
                ])->save();
            }

            $created++;
        }

        return $created;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, array<mixed>>  $details
     * @param  array<string, int>  $classesByUlid
     */
    private function classCharacterisations(array $rows, array $details, array $classesByUlid, int $organizationId): int
    {
        $created = 0;

        foreach ($this->newRows($rows) as $row) {
            $detail = $details[$row['ulid']] ?? null;
            $classId = $this->resolveRequiredId($row['class_ulid'], $classesByUlid, 'class');

            if ($detail === null || $classId === null) {
                continue;
            }

            if (ClassCharacterisation::query()->where('class_id', $classId)->lockForUpdate()->exists()) {
                $this->skip('class_characterisations');

                continue;
            }

            (new ClassCharacterisation)->forceFill([
                'ulid' => $this->writableUlid($row),
                'organization_id' => $organizationId,
                'class_id' => $classId,
                'summary' => $detail['summary'],
                'updated_by' => $row['updated_by'] ?? null,
                'last_updated_at' => $this->dateTime($detail['last_updated_at'] ?? null),
            ])->save();
            $created++;
        }

        return $created;
    }

    /**
     * The same guards as DecideDomainAppreciation: the domain belongs to the profile of the enrolment's class,
     * and the level to that profile's scale. Otherwise the decision would point at nothing the Pauta reads.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, array<mixed>>  $details
     * @param  array<string, int>  $enrollmentsByUlid
     * @param  array<string, int>  $periodsByUlid
     * @param  array<string, int>  $domainsByUlid
     * @param  array<string, int>  $scalesByRef
     * @param  array<string, int>  $scaleLevelsByRef
     */
    private function decisions(array $rows, array $details, array $enrollmentsByUlid, array $periodsByUlid, array $domainsByUlid, array $scalesByRef, array $scaleLevelsByRef, int $organizationId): int
    {
        $created = 0;

        foreach ($this->newRows($rows) as $row) {
            $detail = $details[$row['ulid']] ?? null;
            $enrollmentId = $this->resolveRequiredId($row['enrollment_ulid'], $enrollmentsByUlid, 'enrollment');

            if ($detail === null || $enrollmentId === null) {
                continue;
            }

            $periodId = $this->resolveId($detail['academic_period_ulid'], $periodsByUlid);
            $domainId = $this->resolveId($detail['domain_ulid'], $domainsByUlid);
            $levelId = $this->resolveScaleLevelId($detail['scale_level'], $scalesByRef, $scaleLevelsByRef);
            $coherent = $periodId !== null && $domainId !== null && $levelId !== null
                && $this->coherence()->decisionFits($enrollmentId, $domainId, $levelId);

            if (! $coherent || DomainAppreciationDecision::query()->where('enrollment_id', $enrollmentId)->where('academic_period_id', $periodId)
                ->where('scope', $detail['scope'])->where('domain_id', $domainId)->lockForUpdate()->exists()) {
                $this->skip('domain_appreciation_decisions');

                continue;
            }

            (new DomainAppreciationDecision)->forceFill([
                'ulid' => $this->writableUlid($row),
                'organization_id' => $organizationId,
                'enrollment_id' => $enrollmentId,
                'academic_period_id' => $periodId,
                'scope' => $detail['scope'],
                'domain_id' => $domainId,
                'scale_level_id' => $levelId,
                'decided_by' => $row['decided_by'],
            ])->save();
            $created++;
        }

        return $created;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, array<mixed>>  $details
     * @param  array<string, int>  $enrollmentsByUlid
     */
    private function participations(array $rows, array $details, array $enrollmentsByUlid, int $organizationId): int
    {
        $created = 0;

        foreach ($this->newRows($rows) as $row) {
            $detail = $details[$row['ulid']] ?? null;
            $enrollmentId = $this->resolveRequiredId($row['enrollment_ulid'], $enrollmentsByUlid, 'enrollment');

            if ($detail === null || $enrollmentId === null) {
                continue;
            }

            $overlaps = SubjectParticipation::query()->where('enrollment_id', $enrollmentId)->lockForUpdate()->get()
                ->contains(fn (SubjectParticipation $window): bool => ValidateCompletenessRows::windowsOverlap($detail, [
                    'effective_from' => $window->effective_from->toDateString(),
                    'effective_until' => $window->effective_until?->toDateString(),
                ]));

            if ($overlaps || ! $this->coherence()->participationFits($enrollmentId, (string) $detail['effective_from'])) {
                $this->skip('subject_participations');

                continue;
            }

            (new SubjectParticipation)->forceFill([
                'ulid' => $this->writableUlid($row),
                'organization_id' => $organizationId,
                'enrollment_id' => $enrollmentId,
                'state' => $detail['state'],
                'reason' => $detail['reason'],
                'reason_detail' => $detail['reason_detail'],
                'note' => $detail['note'],
                'effective_from' => $detail['effective_from'],
                'effective_until' => $detail['effective_until'],
            ])->save();
            $created++;
        }

        return $created;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, array<mixed>>  $details
     * @param  array<string, int>  $enrollmentsByUlid
     * @param  array<string, int>  $periodsByUlid
     * @param  array<string, int>  $profileVersionsByUlid
     * @param  array<string, int>  $scalesByRef
     * @param  array<string, int>  $scaleLevelsByRef
     */
    private function externalResults(array $rows, array $details, array $enrollmentsByUlid, array $periodsByUlid, array $profileVersionsByUlid, array $scalesByRef, array $scaleLevelsByRef, int $organizationId): int
    {
        $created = 0;

        foreach ($this->newRows($rows) as $row) {
            $detail = $details[$row['ulid']] ?? null;
            $enrollmentId = $this->resolveRequiredId($row['enrollment_ulid'], $enrollmentsByUlid, 'enrollment');

            if ($detail === null || $enrollmentId === null) {
                continue;
            }

            $periodId = null;

            if ($detail['period'] !== null) {
                $versionId = $this->resolveId($detail['period']['version_ulid'], $profileVersionsByUlid);
                $academicPeriodId = $this->resolveId($detail['period']['academic_period_ulid'], $periodsByUlid);
                $periodId = $versionId === null || $academicPeriodId === null ? null : ProfileVersionPeriod::query()
                    ->where('assessment_profile_version_id', $versionId)->where('academic_period_id', $academicPeriodId)->value('id');

                if ($periodId === null) {
                    $this->skip('external_subject_results');

                    continue;
                }
            }

            $levelId = $detail['scale_level'] === null ? null : $this->resolveScaleLevelId($detail['scale_level'], $scalesByRef, $scaleLevelsByRef);
            $taken = ExternalSubjectResult::query()->where('enrollment_id', $enrollmentId)
                ->when($periodId === null, fn ($query) => $query->whereNull('period_id'), fn ($query) => $query->where('period_id', $periodId))
                ->lockForUpdate()->exists();

            if ($taken || ($levelId === null && $detail['level_code'] === null && $detail['numeric_value'] === null)
                || ($detail['scale_level'] !== null && $levelId === null)
                || ! $this->coherence()->externalResultFits($enrollmentId, $periodId === null ? null : (int) $periodId, $levelId)) {
                $this->skip('external_subject_results');

                continue;
            }

            (new ExternalSubjectResult)->forceFill([
                'ulid' => $this->writableUlid($row),
                'organization_id' => $organizationId,
                'enrollment_id' => $enrollmentId,
                'period_id' => $periodId,
                'origin' => $detail['origin'],
                'scale_level_id' => $levelId,
                'level_code' => $detail['level_code'],
                'numeric_value' => $detail['numeric_value'],
                'recorded_on' => $detail['recorded_on'],
                'note' => $detail['note'],
            ])->save();
            $created++;
        }

        return $created;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $studentsByUlid
     */
    private function distinctions(array $rows, array $studentsByUlid, int $organizationId): int
    {
        $created = 0;

        foreach ($rows as $row) {
            if (($row['classification'] ?? null) !== 'new') {
                continue;
            }

            [$first, $second] = $row['student_ulids'];
            [$oneId, $otherId] = [$studentsByUlid[$first] ?? null, $studentsByUlid[$second] ?? null];

            if ($oneId === null || $otherId === null || $oneId === $otherId) {
                $this->skip('student_distinctions');

                continue;
            }

            [$low, $high] = StudentDistinction::orderedPair($oneId, $otherId);

            if (StudentDistinction::query()->where('student_low_id', $low)->where('student_high_id', $high)->exists()) {
                $this->skip('student_distinctions');

                continue;
            }

            (new StudentDistinction)->forceFill(['organization_id' => $organizationId, 'student_low_id' => $low, 'student_high_id' => $high, 'created_by' => null])->save();
            $created++;
        }

        return $created;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function newRows(array $rows): array
    {
        return array_values(array_filter($rows, fn (array $row): bool => ($row['classification'] ?? null) === 'new' && is_string($row['ulid'] ?? null)));
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return array<string, array<mixed>>
     */
    private function details(array $canonical, string $domain): array
    {
        $byUlid = [];

        foreach (is_array($canonical[$domain] ?? null) ? $canonical[$domain] : [] as $row) {
            if (is_array($row) && is_string($row['ulid'] ?? null)) {
                $byUlid[$row['ulid']] = $row;
            }
        }

        return $byUlid;
    }

    /**
     * The confirmation of a source measure keeps its author only when it is the same account that wrote the
     * characterisation and restores it (the plan resolved that author already).
     *
     * @param  array<string, mixed>  $row
     */
    private function sameAuthor(?string $email, array $row): ?int
    {
        if ($email === null || ($row['updated_by'] ?? null) === null) {
            return null;
        }

        $author = User::query()->withoutGlobalScopes()->whereKey($row['updated_by'])->value('email');

        return is_string($author) && strcasecmp($author, $email) === 0 ? (int) $row['updated_by'] : null;
    }

    /**
     * A fresh reader per restore: it caches by enrolment, and the enrolments are the ones this restore wrote.
     */
    private function coherence(): StudentContextCoherence
    {
        return $this->coherence ??= new StudentContextCoherence;
    }

    private function skip(string $domain): void
    {
        $this->skipped[$domain] = ($this->skipped[$domain] ?? 0) + 1;
    }

    private function dateTime(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return Carbon::parse($value)->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
    }
}
