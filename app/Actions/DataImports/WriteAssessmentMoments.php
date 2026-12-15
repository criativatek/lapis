<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentStatus;
use App\Support\Import\Backup\UnresolvedRestoreReferenceException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Writes the `assessment_moments` tier (consolidation moments, schema v25, E08) a
 * validated backup's plan already classified. INSERT-ONLY: only rows classified `new`
 * are written, nothing is ever updated — a moment is immutable, and a moment the
 * destination already has stays exactly as the account has it.
 *
 * ORDER. The plan hands the rows chain by chain, root first, so that every moment finds
 * the one it rectifies already written; the ids are resolved through the map this writer
 * builds as it goes (`new` ∪ `existing`) and through the Pautas and interim assessments
 * written before it. A reference the plan vouched for that does not resolve aborts the
 * restore (`resolveRequiredId`) — a moment is never written with a content left null or
 * pointing at another record. The profile version is the one reference that may be empty:
 * `basis` keeps its textual identification.
 *
 * STATUS AND DATES are the file's (the plan only lets a whole chain in, so its statuses
 * are coherent). No consolidation, no rectification, no audit event per moment: the
 * restore leaves its single aggregate event.
 *
 * AFTER WRITING, the invariant «one valid version per chain» is checked again for every
 * chain this run touched; if it does not hold the transaction is rolled back.
 */
class WriteAssessmentMoments
{
    use ResolvesWrittenReferences;

    /**
     * Source ulid → id of every moment of the file the destination now has.
     *
     * @var array<string, int>
     */
    public array $idsByUlid = [];

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $classesByUlid
     * @param  array<string, int>  $periodsByUlid
     * @param  array<string, int>  $sheetsByUlid  new ∪ existing
     * @param  array<string, int>  $interimByUlid
     * @param  array<string, int>  $profileVersionsByUlid
     */
    public function write(
        array $rows,
        array $classesByUlid,
        array $periodsByUlid,
        array $sheetsByUlid,
        array $interimByUlid,
        array $profileVersionsByUlid,
        int $organizationId,
    ): int {
        $this->idsByUlid = [];
        $created = 0;
        $touchedChains = [];

        foreach ($rows as $row) {
            if ($row['classification'] === 'existing' && isset($row['existing_id'])) {
                $this->idsByUlid[$row['ulid']] = (int) $row['existing_id'];

                continue;
            }

            if ($row['classification'] !== 'new') {
                continue;
            }

            $moment = new AssessmentMoment;
            $moment->forceFill([
                'ulid' => $this->writableUlid($row),
                'organization_id' => $organizationId,
                'class_id' => $this->resolveRequiredId($row['class_ulid'], $classesByUlid, 'class') ?? throw UnresolvedRestoreReferenceException::for('class'),
                'academic_period_id' => $this->resolveRequiredId($row['academic_period_ulid'], $periodsByUlid, 'academic_period'),
                'kind' => $row['kind'],
                'label' => $row['label'],
                'reference_date' => $row['reference_date'],
                'interval_starts_on' => $row['interval_starts_on'],
                'interval_ends_on' => $row['interval_ends_on'],
                'origin' => $row['origin'],
                'period_sheet_id' => $this->resolveRequiredId($row['period_sheet_ulid'], $sheetsByUlid, 'evaluation_sheet'),
                'accumulated_sheet_id' => $this->resolveRequiredId($row['accumulated_sheet_ulid'], $sheetsByUlid, 'evaluation_sheet'),
                'interim_assessment_id' => $this->resolveRequiredId($row['interim_assessment_ulid'], $interimByUlid, 'interim_assessment'),
                'assessment_profile_version_id' => $row['assessment_profile_version_id'] ?? $this->resolveId($row['assessment_profile_version_ulid'], $profileVersionsByUlid),
                'basis' => $row['basis'],
                'basis_hash' => $row['basis_hash'],
                'synthesis' => $row['synthesis'] ?? null,
                'synthesis_hash' => $row['synthesis_hash'] ?? null,
                'statistics' => $row['statistics'] ?? null,
                'statistics_hash' => $row['statistics_hash'] ?? null,
                'version' => $row['version'],
                'root_id' => $this->resolveRequiredId($row['root_ulid'], $this->idsByUlid, 'assessment_moment'),
                'rectifies_id' => $this->resolveRequiredId($row['rectifies_ulid'], $this->idsByUlid, 'assessment_moment'),
                'rectification_reason' => $row['rectification_reason'],
                'status' => $row['status'],
                'superseded_at' => $row['superseded_at'] === null ? null : $this->databaseDateTime($row['superseded_at']),
                'annulled_at' => ($row['annulled_at'] ?? null) === null ? null : $this->databaseDateTime($row['annulled_at']),
                'annulled_by' => $row['annulled_by'] ?? null,
                'annulment_reason' => $row['annulment_reason'] ?? null,
                'confirmed_by' => $row['confirmed_by'],
                'confirmed_at' => $this->databaseDateTime($row['confirmed_at']),
            ]);
            $moment->save();

            $this->idsByUlid[$row['ulid']] = (int) $moment->getKey();
            $touchedChains[$moment->chainRootId()] = true;
            $created++;
        }

        $this->assertOneValidVersionPerChain(array_keys($touchedChains));

        return $created;
    }

    /**
     * Schema v52 (M5): liga cada relatório finalizado restaurado à versão do momento em que
     * se apoiava, agora que os momentos existem — os do ficheiro e os que a conta já tinha.
     * Um momento que não vem nem existe deixa o relatório sem base (o documento não é afetado).
     *
     * Atualização em massa, e de propósito: um relatório finalizado não se reescreve pelo
     * modelo, e esta coluna não faz parte do seu documento.
     *
     * @param  array<int, array<string, mixed>>  $reportRows
     * @param  array<string, int>  $reportIdsByUlid  as relatórios que este restauro escreveu
     */
    public function anchorReports(array $reportRows, array $reportIdsByUlid, int $organizationId): int
    {
        $anchored = 0;

        foreach ($reportRows as $row) {
            $momentUlid = $row['assessment_moment_ulid'] ?? null;
            $reportId = $reportIdsByUlid[$row['ulid']] ?? null;

            if ($row['classification'] !== 'new' || $momentUlid === null || $reportId === null) {
                continue;
            }

            $momentId = $this->idsByUlid[$momentUlid]
                ?? AssessmentMoment::query()->where('organization_id', $organizationId)->where('ulid', $momentUlid)->value('id');

            if ($momentId === null) {
                continue;
            }

            // Só se o momento é da mesma turma que o relatório: nunca uma ligação por cima de turmas.
            $sameClass = DB::table('reports')->where('id', $reportId)
                ->whereIn('class_id', AssessmentMoment::query()->whereKey($momentId)->select('class_id'))->exists();

            if ($sameClass) {
                DB::table('reports')->where('id', $reportId)->update(['assessment_moment_id' => $momentId]);
                $anchored++;
            }
        }

        return $anchored;
    }

    /**
     * @param  list<int>  $roots
     */
    private function assertOneValidVersionPerChain(array $roots): void
    {
        foreach ($roots as $root) {
            $statuses = AssessmentMoment::query()
                ->where(fn ($query) => $query->where('id', $root)->orWhere('root_id', $root))
                ->whereIn('status', [AssessmentMomentStatus::Valid->value, AssessmentMomentStatus::Annulled->value])
                ->pluck('status')
                ->map(fn ($status): string => $status instanceof AssessmentMomentStatus ? $status->value : (string) $status);

            $valid = $statuses->filter(fn (string $status): bool => $status === AssessmentMomentStatus::Valid->value)->count();
            $annulled = $statuses->count() - $valid;

            // Exactly one version in force, or an annulled chain: one annulled version and none valid.
            if (! (($valid === 1 && $annulled === 0) || ($valid === 0 && $annulled === 1))) {
                throw new RuntimeException('Cadeia de momentos restaurada sem exatamente uma versão válida (ou uma só anulada); o restauro foi revertido.');
            }
        }
    }

    private function databaseDateTime(string $value): string
    {
        return Carbon::parse($value)->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
    }
}
