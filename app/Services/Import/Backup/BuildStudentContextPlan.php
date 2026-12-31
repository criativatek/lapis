<?php

namespace App\Services\Import\Backup;

use App\Models\ClassCharacterisation;
use App\Models\DomainAppreciationDecision;
use App\Models\Enrollment;
use App\Models\EnrollmentCharacterisation;
use App\Models\ExternalSubjectResult;
use App\Models\Organization;
use App\Models\ProfileVersionPeriod;
use App\Models\SchoolClass;
use App\Models\StudentDistinction;
use App\Models\SubjectParticipation;
use App\Models\User;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;
use App\Support\Characterisation\CharacterisationSection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Schema v62 — o plano do que se prende a um aluno, a uma inscrição ou a uma turma e que a cópia
 * passou a levar: as caracterizações (do aluno e da turma), as decisões por domínio, os períodos
 * sem frequência de uma disciplina, os resultados externos e as marcas «são alunos diferentes».
 *
 * A MESMA REGRA DE TODO O RESTAURO: só inserção. Nada do que já existe no destino é alterado —
 * uma linha que coincide com o que lá está é `existing`; uma que diverge é `conflict` e fica a do
 * destino. Corre depois das inscrições, das turmas e da estrutura (períodos, domínios, escalas),
 * e resolve contra os mesmos mapas que os outros planos (`new` ∪ `existing`, com as âncoras de
 * história).
 *
 * As linhas do plano nunca levam o texto sobre o aluno (vai na pré-visualização): o escritor lê-o
 * do instantâneo canónico pelo ulid.
 *
 * @phpstan-import-type ScaleResolution from ResolvesBackupReferences
 */
class BuildStudentContextPlan
{
    use ResolvesBackupReferences;

    private StudentContextCoherence $coherence;

    /**
     * @param  array<string, mixed>  $canonical
     * @param  Collection<string, array<string, mixed>>  $classesByUlid
     * @param  Collection<string, array<string, mixed>>  $enrollmentsByUlid
     * @param  Collection<string, array<string, mixed>>  $studentsByUlid
     * @param  Collection<string, array<string, mixed>>  $periodsByUlid
     * @param  Collection<string, array<string, mixed>>  $domainsByUlid
     * @param  Collection<string, array<string, mixed>>  $profileVersionsByUlid
     * @param  ScaleResolution  $scaleResolution
     * @return array{rows: array{enrollment_characterisations: list<array<string, mixed>>, class_characterisations: list<array<string, mixed>>, domain_appreciation_decisions: list<array<string, mixed>>, subject_participations: list<array<string, mixed>>, external_subject_results: list<array<string, mixed>>, student_distinctions: list<array<string, mixed>>}}
     */
    public function build(
        array $canonical,
        Organization $destination,
        User $actor,
        Collection $classesByUlid,
        Collection $enrollmentsByUlid,
        Collection $studentsByUlid,
        Collection $periodsByUlid,
        Collection $domainsByUlid,
        Collection $profileVersionsByUlid,
        array $scaleResolution,
    ): array {
        // A1 — what already exists in the destination receives data only where the actor may write it: the same
        // refusal as the classes themselves (archived, observed, not taught in an institution by someone who is
        // not its head), applied to the REAL class of each enrolment. The rows the other plans see stay as they are.
        $classesByUlid = $this->writableClasses($classesByUlid, $destination, $actor);
        $enrollmentsByUlid = $this->writableEnrollments($enrollmentsByUlid, $classesByUlid, $this->list($canonical['enrollments'] ?? []), $destination, $actor);
        $this->coherence = new StudentContextCoherence;

        return ['rows' => [
            'enrollment_characterisations' => $this->enrollmentCharacterisations($this->list($canonical['enrollment_characterisations'] ?? []), $destination, $actor, $enrollmentsByUlid),
            'class_characterisations' => $this->classCharacterisations($this->list($canonical['class_characterisations'] ?? []), $destination, $actor, $classesByUlid),
            'domain_appreciation_decisions' => $this->decisions($this->list($canonical['domain_appreciation_decisions'] ?? []), $destination, $actor, $enrollmentsByUlid, $periodsByUlid, $domainsByUlid, $scaleResolution),
            'subject_participations' => $this->participations($this->list($canonical['subject_participations'] ?? []), $destination, $enrollmentsByUlid),
            'external_subject_results' => $this->externalResults($this->list($canonical['external_subject_results'] ?? []), $destination, $enrollmentsByUlid, $periodsByUlid, $profileVersionsByUlid, $scaleResolution, $this->list($canonical['profile_version_periods'] ?? [])),
            'student_distinctions' => $this->distinctions($this->list($canonical['student_distinctions'] ?? []), $studentsByUlid, $actor->owns($destination)),
        ]];
    }

    /**
     * @param  list<array<string, mixed>>  $rowsIn
     * @param  Collection<string, array<string, mixed>>  $enrollmentsByUlid
     * @return list<array<string, mixed>>
     */
    private function enrollmentCharacterisations(array $rowsIn, Organization $destination, User $actor, Collection $enrollmentsByUlid): array
    {
        if ($rowsIn === []) {
            return [];
        }

        $lookups = $this->ulidLookups(EnrollmentCharacterisation::class, collect($rowsIn)->pluck('ulid'), $destination);
        $byEnrollment = EnrollmentCharacterisation::query()->where('organization_id', $destination->getKey())
            ->whereIn('enrollment_id', $this->existingIds($enrollmentsByUlid, collect($rowsIn)->pluck('enrollment_ulid')))
            ->get()->keyBy('enrollment_id');

        return array_map(function (array $row) use ($lookups, $byEnrollment, $enrollmentsByUlid, $actor): array {
            $enrollment = $enrollmentsByUlid->get($row['enrollment_ulid']);

            if ($this->isDeleted($enrollment)) {
                return $this->inheritedDeletedRow($row['ulid']);
            }

            if (($enrollment['refused'] ?? false) === true) {
                return $this->invalid($row, (string) $enrollment['reason']);
            }

            $enrollmentId = $this->existingId($enrollment);
            $existing = $lookups['existing']->get($row['ulid']) ?? ($enrollmentId === null ? null : $byEnrollment->get($enrollmentId));

            if ($existing instanceof EnrollmentCharacterisation) {
                if ($enrollmentId === null || (int) $existing->enrollment_id !== $enrollmentId) {
                    return $this->conflict($row, $existing, $this->t('Já existe uma caracterização com esta identidade, associada a outro aluno.'));
                }

                return $this->sameSections($existing, $row, CharacterisationSection::keys())
                    ? $this->existing($row, $existing)
                    : $this->conflict($row, $existing, $this->t('Este aluno já tem uma caracterização nesta conta, diferente da do ficheiro. Fica a que está na conta.'));
            }

            if (! $this->resolvable($enrollment)) {
                return $this->invalid($row, $this->t('O aluno desta caracterização não pode ser restaurado.'));
            }

            return $this->new($row, $lookups['elsewhere'], ['enrollment_ulid' => $row['enrollment_ulid']] + $this->author($row['updated_by_email'] ?? null, $actor, 'updated_by', 'desta caracterização'));
        }, $rowsIn);
    }

    /**
     * @param  list<array<string, mixed>>  $rowsIn
     * @param  Collection<string, array<string, mixed>>  $classesByUlid
     * @return list<array<string, mixed>>
     */
    private function classCharacterisations(array $rowsIn, Organization $destination, User $actor, Collection $classesByUlid): array
    {
        if ($rowsIn === []) {
            return [];
        }

        $lookups = $this->ulidLookups(ClassCharacterisation::class, collect($rowsIn)->pluck('ulid'), $destination);
        $byClass = ClassCharacterisation::query()->where('organization_id', $destination->getKey())
            ->whereIn('class_id', $this->existingIds($classesByUlid, collect($rowsIn)->pluck('class_ulid')))
            ->get()->keyBy('class_id');

        return array_map(function (array $row) use ($lookups, $byClass, $classesByUlid, $actor): array {
            $class = $classesByUlid->get($row['class_ulid']);

            if (($class['refused'] ?? false) === true) {
                return $this->invalid($row, (string) $class['reason']);
            }

            $classId = $this->existingId($class);
            $existing = $lookups['existing']->get($row['ulid']) ?? ($classId === null ? null : $byClass->get($classId));

            if ($existing instanceof ClassCharacterisation) {
                if ($classId === null || (int) $existing->class_id !== $classId) {
                    return $this->conflict($row, $existing, $this->t('Já existe uma caracterização com esta identidade, associada a outra turma.'));
                }

                return $this->sameSections($existing, $row, [CharacterisationSection::Summary->value])
                    ? $this->existing($row, $existing)
                    : $this->conflict($row, $existing, $this->t('Esta turma já tem uma caracterização nesta conta, diferente da do ficheiro. Fica a que está na conta.'));
            }

            if (! $this->resolvable($class)) {
                return $this->invalid($row, $this->t('A turma desta caracterização não pode ser restaurada.'));
            }

            return $this->new($row, $lookups['elsewhere'], ['class_ulid' => $row['class_ulid']] + $this->author($row['updated_by_email'] ?? null, $actor, 'updated_by', 'desta caracterização'));
        }, $rowsIn);
    }

    /**
     * A decision is the teacher's (§3.3): one taken by an account this restore cannot associate is not
     * attributed to whoever restores. It stays out — the Pauta shows the proposal again, and the teacher
     * decides anew.
     *
     * @param  list<array<string, mixed>>  $rowsIn
     * @param  Collection<string, array<string, mixed>>  $enrollmentsByUlid
     * @param  Collection<string, array<string, mixed>>  $periodsByUlid
     * @param  Collection<string, array<string, mixed>>  $domainsByUlid
     * @param  ScaleResolution  $scaleResolution
     * @return list<array<string, mixed>>
     */
    private function decisions(array $rowsIn, Organization $destination, User $actor, Collection $enrollmentsByUlid, Collection $periodsByUlid, Collection $domainsByUlid, array $scaleResolution): array
    {
        if ($rowsIn === []) {
            return [];
        }

        $lookups = $this->ulidLookups(DomainAppreciationDecision::class, collect($rowsIn)->pluck('ulid'), $destination);
        $byKey = DomainAppreciationDecision::query()->where('organization_id', $destination->getKey())
            ->whereIn('enrollment_id', $this->existingIds($enrollmentsByUlid, collect($rowsIn)->pluck('enrollment_ulid')))
            ->with('scaleLevel.scale')
            ->get()
            ->keyBy(fn (DomainAppreciationDecision $decision): string => "{$decision->enrollment_id}:{$decision->academic_period_id}:{$decision->scope->value}:{$decision->domain_id}");

        return array_map(function (array $row) use ($lookups, $byKey, $enrollmentsByUlid, $periodsByUlid, $domainsByUlid, $scaleResolution, $actor): array {
            $enrollment = $enrollmentsByUlid->get($row['enrollment_ulid']);

            if ($this->isDeleted($enrollment)) {
                return $this->inheritedDeletedRow($row['ulid']);
            }

            if (($enrollment['refused'] ?? false) === true) {
                return $this->invalid($row, (string) $enrollment['reason']);
            }

            $period = $periodsByUlid->get($row['academic_period_ulid']);
            $domain = $domainsByUlid->get($row['domain_ulid']);
            [$enrollmentId, $periodId, $domainId] = [$this->existingId($enrollment), $this->existingId($period), $this->existingId($domain)];
            $existing = $lookups['existing']->get($row['ulid'])
                ?? ($enrollmentId !== null && $periodId !== null && $domainId !== null ? $byKey->get("{$enrollmentId}:{$periodId}:{$row['scope']}:{$domainId}") : null);

            if ($existing instanceof DomainAppreciationDecision) {
                $same = $enrollmentId === (int) $existing->enrollment_id && $periodId === (int) $existing->academic_period_id
                    && $domainId === (int) $existing->domain_id && $row['scope'] === $existing->scope->value
                    && $existing->scaleLevel !== null && $existing->scaleLevel->code === $row['scale_level']['code'];

                return $same
                    ? $this->existing($row, $existing)
                    : $this->conflict($row, $existing, $this->t('Já existe nesta conta uma decisão sobre este domínio, diferente da do ficheiro. Fica a que está na conta.'));
            }

            if (! $this->resolvable($enrollment) || ! $this->resolvable($period) || ! $this->resolvable($domain)
                || ! $this->resolveScaleLevelRef($row['scale_level'], $scaleResolution)['resolvable']) {
                return $this->invalid($row, $this->t('O aluno, o período, o domínio ou o nível desta decisão não pode ser restaurado.'));
            }

            $levelId = $this->destinationLevelId($row['scale_level'], $scaleResolution);

            if ($enrollmentId !== null && $domainId !== null && $levelId !== null && ! $this->coherence->decisionFits($enrollmentId, $domainId, $levelId)) {
                return $this->invalid($row, $this->t('O domínio ou o nível desta decisão não pertence ao perfil de avaliação da turma nesta conta: a decisão não é restaurada.'));
            }

            $decidedBy = $this->resolveAuthor($row['decided_by_email'] ?? null, $actor);

            if ($decidedBy === null) {
                return $this->invalid($row, $this->t('Esta decisão sobre um domínio foi tomada por uma conta que não pôde ser associada. Não é atribuída a quem restaura: a pauta volta a mostrar a proposta e a decisão fica consigo.'));
            }

            return $this->new($row, $lookups['elsewhere'], ['enrollment_ulid' => $row['enrollment_ulid'], 'decided_by' => $decidedBy]
                + ($enrollmentId !== null ? ['results_notice' => $this->t('Este aluno já está nesta conta: restaurar esta decisão muda o que a pauta mostra neste domínio.')] : []));
        }, $rowsIn);
    }

    /**
     * The windows never overlap (SubjectParticipationRules): one that overlaps a window the destination
     * already has for the same enrolment is a `conflict` — the destination's stays.
     *
     * @param  list<array<string, mixed>>  $rowsIn
     * @param  Collection<string, array<string, mixed>>  $enrollmentsByUlid
     * @return list<array<string, mixed>>
     */
    private function participations(array $rowsIn, Organization $destination, Collection $enrollmentsByUlid): array
    {
        if ($rowsIn === []) {
            return [];
        }

        $lookups = $this->ulidLookups(SubjectParticipation::class, collect($rowsIn)->pluck('ulid'), $destination);
        $byEnrollment = SubjectParticipation::query()->where('organization_id', $destination->getKey())
            ->whereIn('enrollment_id', $this->existingIds($enrollmentsByUlid, collect($rowsIn)->pluck('enrollment_ulid')))
            ->get()->groupBy('enrollment_id');

        return array_map(function (array $row) use ($lookups, $byEnrollment, $enrollmentsByUlid): array {
            $enrollment = $enrollmentsByUlid->get($row['enrollment_ulid']);

            if ($this->isDeleted($enrollment)) {
                return $this->inheritedDeletedRow($row['ulid']);
            }

            if (($enrollment['refused'] ?? false) === true) {
                return $this->invalid($row, (string) $enrollment['reason']);
            }

            $enrollmentId = $this->existingId($enrollment);
            $existing = $lookups['existing']->get($row['ulid']);

            if ($existing instanceof SubjectParticipation) {
                $same = $enrollmentId === (int) $existing->enrollment_id && $this->sameWindow($existing, $row);

                return $same ? $this->existing($row, $existing) : $this->conflict($row, $existing, $this->t('Já existe nesta conta um período sem frequência com esta identidade, diferente do do ficheiro.'));
            }

            if (! $this->resolvable($enrollment)) {
                return $this->invalid($row, $this->t('O aluno deste período sem frequência não pode ser restaurado.'));
            }

            if ($enrollmentId !== null && ! $this->coherence->participationFits($enrollmentId, (string) $row['effective_from'])) {
                return $this->invalid($row, $this->t('Este período sem frequência começa fora do ano letivo da turma nesta conta e não é restaurado.'));
            }

            foreach ($enrollmentId === null ? [] : $byEnrollment->get($enrollmentId, collect()) as $window) {
                /** @var SubjectParticipation $window */
                if ($this->sameWindow($window, $row)) {
                    return $this->existing($row, $window);
                }

                if (ValidateCompletenessRows::windowsOverlap($row, ['effective_from' => $window->effective_from->toDateString(), 'effective_until' => $window->effective_until?->toDateString()])) {
                    return $this->conflict($row, $window, $this->t('Este período sem frequência sobrepõe-se a outro já registado nesta conta para o mesmo aluno. Fica o da conta.'));
                }
            }

            return $this->new($row, $lookups['elsewhere'], ['enrollment_ulid' => $row['enrollment_ulid']]
                + ($enrollmentId !== null ? ['results_notice' => $this->t('Este aluno já está nesta conta: restaurar este período sem frequência retira-o dos resultados da turma nessas datas.')] : []));
        }, $rowsIn);
    }

    /**
     * @param  list<array<string, mixed>>  $rowsIn
     * @param  Collection<string, array<string, mixed>>  $enrollmentsByUlid
     * @param  Collection<string, array<string, mixed>>  $periodsByUlid
     * @param  Collection<string, array<string, mixed>>  $profileVersionsByUlid
     * @param  ScaleResolution  $scaleResolution
     * @param  list<array<string, mixed>>  $versionPeriodsIn  the file's profile_version_periods
     * @return list<array<string, mixed>>
     */
    private function externalResults(array $rowsIn, Organization $destination, Collection $enrollmentsByUlid, Collection $periodsByUlid, Collection $profileVersionsByUlid, array $scaleResolution, array $versionPeriodsIn): array
    {
        if ($rowsIn === []) {
            return [];
        }

        $lookups = $this->ulidLookups(ExternalSubjectResult::class, collect($rowsIn)->pluck('ulid'), $destination);
        $byEnrollment = ExternalSubjectResult::query()->where('organization_id', $destination->getKey())
            ->whereIn('enrollment_id', $this->existingIds($enrollmentsByUlid, collect($rowsIn)->pluck('enrollment_ulid')))
            ->get()->groupBy('enrollment_id');
        $filePairs = [];

        foreach ($versionPeriodsIn as $pair) {
            $filePairs[($pair['version_ulid'] ?? '').':'.($pair['academic_period_ulid'] ?? '')] = true;
        }

        return array_map(function (array $row) use ($lookups, $byEnrollment, $enrollmentsByUlid, $periodsByUlid, $profileVersionsByUlid, $scaleResolution, $filePairs): array {
            $enrollment = $enrollmentsByUlid->get($row['enrollment_ulid']);

            if ($this->isDeleted($enrollment)) {
                return $this->inheritedDeletedRow($row['ulid']);
            }

            if (($enrollment['refused'] ?? false) === true) {
                return $this->invalid($row, (string) $enrollment['reason']);
            }

            $enrollmentId = $this->existingId($enrollment);
            // The destination period: null = the whole year; false = it does not resolve.
            $periodId = $this->versionPeriodId($row['period'], $periodsByUlid, $profileVersionsByUlid, $filePairs);
            $existing = $lookups['existing']->get($row['ulid']);

            if (! $existing instanceof ExternalSubjectResult && $enrollmentId !== null && $periodId !== false && $periodId !== 'new') {
                $existing = $byEnrollment->get($enrollmentId, collect())->first(fn (ExternalSubjectResult $result): bool => $result->period_id === $periodId);
            }

            if ($existing instanceof ExternalSubjectResult) {
                $existing->loadMissing('scaleLevel');
                $same = $enrollmentId === (int) $existing->enrollment_id && $existing->origin === $row['origin']
                    && $existing->level_code === $row['level_code'] && $existing->recorded_on->toDateString() === $row['recorded_on']
                    && ($existing->numeric_value === null ? null : number_format((float) $existing->numeric_value, 3, '.', '')) === $row['numeric_value']
                    && $existing->note === $row['note'] && $existing->scaleLevel?->code === ($row['scale_level']['code'] ?? null)
                    && (is_int($periodId) ? $existing->period_id === $periodId : ($periodId === null && $existing->period_id === null));

                return $same ? $this->existing($row, $existing) : $this->conflict($row, $existing, $this->t('Já existe nesta conta um resultado externo deste aluno para o mesmo período, diferente do do ficheiro. Fica o da conta.'));
            }

            if (! $this->resolvable($enrollment) || $periodId === false
                || ($row['scale_level'] !== null && ! $this->resolveScaleLevelRef($row['scale_level'], $scaleResolution)['resolvable'])) {
                return $this->invalid($row, $this->t('O aluno, o período ou o nível deste resultado externo não pode ser restaurado.'));
            }

            $levelId = $row['scale_level'] === null ? null : $this->destinationLevelId($row['scale_level'], $scaleResolution);

            if ($enrollmentId !== null && $periodId !== 'new' && ($row['scale_level'] === null || $levelId !== null)
                && ! $this->coherence->externalResultFits($enrollmentId, is_int($periodId) ? $periodId : null, $levelId)) {
                return $this->invalid($row, $this->t('O período ou o nível deste resultado externo não pertence ao perfil de avaliação da turma nesta conta: o resultado não é restaurado.'));
            }

            return $this->new($row, $lookups['elsewhere'], ['enrollment_ulid' => $row['enrollment_ulid']]);
        }, $rowsIn);
    }

    /**
     * @param  array{version_ulid: string, academic_period_ulid: string}|null  $period
     * @param  Collection<string, array<string, mixed>>  $periodsByUlid
     * @param  Collection<string, array<string, mixed>>  $profileVersionsByUlid
     * @param  array<string, true>  $filePairs
     * @return int|'new'|false|null the destination period id; 'new' when it is written by this restore; false when it does not resolve; null = the whole year
     */
    private function versionPeriodId(?array $period, Collection $periodsByUlid, Collection $profileVersionsByUlid, array $filePairs): int|string|false|null
    {
        if ($period === null) {
            return null;
        }

        $version = $profileVersionsByUlid->get($period['version_ulid']);
        $academicPeriod = $periodsByUlid->get($period['academic_period_ulid']);

        if (! $this->resolvable($version) || ! $this->resolvable($academicPeriod)) {
            return false;
        }

        [$versionId, $academicPeriodId] = [$this->existingId($version), $this->existingId($academicPeriod)];

        if ($versionId !== null && $academicPeriodId !== null) {
            $id = ProfileVersionPeriod::query()->where('assessment_profile_version_id', $versionId)->where('academic_period_id', $academicPeriodId)->value('id');

            if ($id !== null) {
                return (int) $id;
            }
        }

        // Written by this restore (the profile's periods travel in profile_version_periods).
        return isset($filePairs[$period['version_ulid'].':'.$period['academic_period_ulid']]) ? 'new' : false;
    }

    /**
     * @param  list<array<string, mixed>>  $rowsIn
     * @param  Collection<string, array<string, mixed>>  $studentsByUlid
     * @param  bool  $ownsDestination  the marks are the responsible's decision (StudentPolicy::merge)
     * @return list<array<string, mixed>>
     */
    private function distinctions(array $rowsIn, Collection $studentsByUlid, bool $ownsDestination): array
    {
        if ($rowsIn === []) {
            return [];
        }

        if (! $ownsDestination) {
            return array_map(fn (array $row): array => ['ulid' => null, 'student_ulids' => $row['student_ulids'], 'classification' => 'invalid',
                'reason' => $this->t('Só o responsável da organização marca dois alunos como diferentes: esta marca não é restaurada.')], $rowsIn);
        }

        $existingPairs = [];
        $ids = $studentsByUlid->map(fn (array $student): ?int => $this->existingId($student))->filter()->values();

        if ($ids->isNotEmpty()) {
            foreach (StudentDistinction::query()->whereIn('student_low_id', $ids)->whereIn('student_high_id', $ids)->get() as $distinction) {
                $existingPairs["{$distinction->student_low_id}:{$distinction->student_high_id}"] = true;
            }
        }

        return array_map(function (array $row) use ($studentsByUlid, $existingPairs): array {
            [$first, $second] = $row['student_ulids'];
            [$one, $other] = [$studentsByUlid->get($first), $studentsByUlid->get($second)];
            $base = ['ulid' => null, 'student_ulids' => [$first, $second]];

            if (! $this->resolvable($one) || ! $this->resolvable($other)) {
                return $base + ['classification' => 'invalid', 'reason' => $this->t('Um dos dois alunos desta marca não pode ser restaurado.')];
            }

            [$oneId, $otherId] = [$this->existingId($one), $this->existingId($other)];

            if ($oneId !== null && $otherId !== null) {
                [$low, $high] = StudentDistinction::orderedPair($oneId, $otherId);

                if (isset($existingPairs["{$low}:{$high}"])) {
                    return $base + ['classification' => 'existing', 'reason' => null];
                }
            }

            return $base + ['classification' => 'new', 'reason' => null];
        }, $rowsIn);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $sections
     */
    private function sameSections(ClassCharacterisation|EnrollmentCharacterisation $existing, array $row, array $sections): bool
    {
        foreach ($sections as $section) {
            $current = trim((string) $existing->{$section});

            if (($current === '' ? null : $current) !== ($row[$section] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function sameWindow(SubjectParticipation $window, array $row): bool
    {
        return $window->effective_from->toDateString() === $row['effective_from']
            && $window->effective_until?->toDateString() === $row['effective_until']
            && $window->state->value === $row['state'] && $window->reason->value === $row['reason']
            && $window->reason_detail === $row['reason_detail'] && $window->note === $row['note'];
    }

    /**
     * @param  array{scale: array{ulid: string|null, name: string, is_system: bool}, code: string}  $ref
     * @param  ScaleResolution  $scaleResolution
     */
    private function destinationLevelId(array $ref, array $scaleResolution): ?int
    {
        $key = $ref['scale']['is_system'] ? "system:{$ref['scale']['name']}" : "custom:{$ref['scale']['ulid']}";
        $scale = $scaleResolution['byRef']->get($key);

        return $scale === null ? null : $this->coherence->levelId((int) $scale['destination_id'], $ref['code']);
    }

    /**
     * @param  Collection<string, array<string, mixed>>  $classesByUlid
     * @return Collection<string, array<string, mixed>>
     */
    private function writableClasses(Collection $classesByUlid, Organization $destination, User $actor): Collection
    {
        $ids = $classesByUlid->map(fn (array $row): ?int => $this->existingId($row))->filter()->values();
        $classes = SchoolClass::query()->whereIn('id', $ids)->get()->keyBy('id');
        $refusal = $this->refusal($destination, $actor);

        return $classesByUlid->map(function (array $row) use ($classes, $refusal): array {
            $class = $classes->get((int) $this->existingId($row));
            $reason = $class instanceof SchoolClass ? $refusal($class) : null;

            return $reason === null ? $row : ['ulid' => $row['ulid'] ?? null, 'classification' => 'invalid', 'refused' => true, 'reason' => $reason];
        });
    }

    /**
     * @param  Collection<string, array<string, mixed>>  $enrollmentsByUlid
     * @param  Collection<string, array<string, mixed>>  $classesByUlid  already masked
     * @param  list<array<string, mixed>>  $enrollmentsIn  the file's enrolments (the class of a new one)
     * @return Collection<string, array<string, mixed>>
     */
    private function writableEnrollments(Collection $enrollmentsByUlid, Collection $classesByUlid, array $enrollmentsIn, Organization $destination, User $actor): Collection
    {
        $ids = $enrollmentsByUlid->map(fn (array $row): ?int => $this->existingId($row))->filter()->values();
        $classIdByEnrollment = Enrollment::query()->whereIn('id', $ids)->pluck('class_id', 'id');
        $classes = SchoolClass::query()->whereIn('id', $classIdByEnrollment->unique()->values())->get()->keyBy('id');
        $fileClassOf = collect($enrollmentsIn)->pluck('class_ulid', 'ulid');
        $refusal = $this->refusal($destination, $actor);

        return $enrollmentsByUlid->map(function (array $row, int|string $ulid) use ($classIdByEnrollment, $classes, $fileClassOf, $classesByUlid, $refusal): array {
            $enrollmentId = $this->existingId($row);

            if ($enrollmentId !== null) {
                $class = $classes->get((int) $classIdByEnrollment->get($enrollmentId));
                $reason = $class instanceof SchoolClass ? $refusal($class) : $this->t('A turma deste aluno não existe nesta conta.');
            } else {
                // A new enrolment goes into the class the file names: refused if that class is.
                $classRow = $classesByUlid->get((string) $fileClassOf->get((string) $ulid));
                $reason = ($classRow['refused'] ?? false) === true ? (string) $classRow['reason'] : null;
            }

            return $reason === null ? $row : ['ulid' => $row['ulid'] ?? $ulid, 'classification' => 'invalid', 'refused' => true, 'reason' => $reason];
        });
    }

    /**
     * The same refusal BuildImportPlan applies to the classes of the file (product-direction §9.1 and §9.2).
     *
     * @return \Closure(SchoolClass): ?string
     */
    private function refusal(Organization $destination, User $actor): \Closure
    {
        $rolesByClass = DB::table('class_teachers')->where('user_id', $actor->getKey())->pluck('role', 'class_id')->all();
        $restrictToTeachers = ! $destination->isPersonal() && ! $actor->owns($destination);

        return function (SchoolClass $class) use ($rolesByClass, $restrictToTeachers): ?string {
            $role = $rolesByClass[$class->getKey()] ?? null;

            return match (true) {
                $class->isArchived() => $this->t('Turma arquivada: reative-a antes de restaurar dados para ela.'),
                $role === 'observer' => $this->t('Só observa esta turma: não pode restaurar dados para ela.'),
                $role === null && $restrictToTeachers => $this->t('Não leciona esta turma: não pode restaurar dados para ela.'),
                default => null,
            };
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function author(?string $email, User $actor, string $column, string $what): array
    {
        $id = $this->resolveAuthor($email, $actor);
        $unresolved = $email !== null && $id === null;

        return [$column => $id, 'author_unresolved' => $unresolved, 'notice' => $unresolved ? $this->unresolvedAuthorNotice($what) : null];
    }

    /**
     * @param  array<string, mixed>|null  $parent
     */
    private function resolvable(?array $parent): bool
    {
        return $parent !== null && in_array($parent['classification'] ?? null, ['new', 'existing'], true);
    }

    /**
     * @param  array<string, mixed>|null  $parent
     */
    private function existingId(?array $parent): ?int
    {
        return $parent !== null && ($parent['classification'] ?? null) === 'existing' && isset($parent['existing_id']) ? (int) $parent['existing_id'] : null;
    }

    /**
     * @param  Collection<string, array<string, mixed>>  $parentsByUlid
     * @param  Collection<int, mixed>  $ulids
     * @return array<int, int>
     */
    private function existingIds(Collection $parentsByUlid, Collection $ulids): array
    {
        return $ulids->map(fn (mixed $ulid): ?int => is_string($ulid) ? $this->existingId($parentsByUlid->get($ulid)) : null)->filter()->unique()->values()->all();
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  Collection<string, int>  $elsewhere
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function new(array $row, Collection $elsewhere, array $extra = []): array
    {
        return ['ulid' => $row['ulid'], 'classification' => 'new', 'reason' => null, 'preserve_ulid' => ! $elsewhere->has($row['ulid'])] + $extra;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function existing(array $row, Model $existing): array
    {
        return ['ulid' => $row['ulid'], 'classification' => 'existing', 'reason' => null, 'existing_id' => (int) $existing->getKey()];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function conflict(array $row, Model $existing, string $reason): array
    {
        return ['ulid' => $row['ulid'], 'classification' => 'conflict', 'reason' => $reason, 'existing_id' => (int) $existing->getKey()];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function invalid(array $row, string $reason): array
    {
        return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $reason];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function list(mixed $rows): array
    {
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }
}
