<?php

namespace App\Services\Import\Backup;

use App\Models\AssessmentMomentKind;
use App\Models\AssessmentMomentOrigin;
use App\Models\AssessmentMomentStatus;
use App\Models\ClassificationScope;
use App\Support\Hashing\CanonicalPayload;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Schema v25 (E08; v26 adds the annulled state) — the two collections that carry the history of the Pauta:
 * `evaluation_sheet_exports` (the saved Pautas, with their frozen payload and
 * hash) and `assessment_moments` (the header that groups two Pautas, or one
 * interim assessment, into a consolidation moment, and chains its versions).
 * Absent in a backup ≤24: `?? []`, zero rows, never an error, and nothing in
 * the destination is touched because of it (docs/backup-schema.md).
 *
 * Its own class rather than more methods on ValidateBackupPayload, for the same
 * reason the plan is split: a file that size strains PHPStan.
 *
 * WHAT IS CHECKED HERE is what the file says about itself, before the
 * destination is looked at:
 *
 *  - every row on its own: a whitelist of keys (`id`, `organization_id`, the
 *    numeric foreign keys and `file_*` are dropped even if a hand-edited file
 *    carries them), the enums, the dates, and THE HASH — a payload or a basis
 *    that no longer matches its own hash is not evidence of anything and is not
 *    restored, like every other document with a hash;
 *  - the chains of versions as a whole (`validateChains()`): linear, one valid
 *    version per chain, versions in sequence, one content per moment. A chain
 *    that cannot be trusted is refused WHOLE — a restored chain with a link
 *    missing is a history with a hole, and one without a valid version is a
 *    moment that nothing stands behind.
 *
 * Every refusal is a fixed sentence with the row's ulid, never its content: the
 * title and the rectification reason are text the teacher wrote.
 */
final class ValidateAssessmentMomentRows
{
    private const array SHEET_KEYS = [
        'ulid', 'class_ulid', 'academic_period_ulid', 'scope', 'interim_assessment_ulid', 'adapter',
        'moment_label', 'effective_at', 'interval_starts_on', 'interval_ends_on', 'payload', 'payload_hash',
        'exported_with_warnings', 'warning_count', 'exported_by_email', 'exported_at',
    ];

    private const array MOMENT_KEYS = [
        'ulid', 'class_ulid', 'academic_period_ulid', 'kind', 'label', 'reference_date', 'interval_starts_on',
        'interval_ends_on', 'origin', 'period_sheet_ulid', 'accumulated_sheet_ulid', 'interim_assessment_ulid',
        'assessment_profile_version_ulid', 'basis', 'basis_hash', 'synthesis', 'synthesis_hash', 'statistics', 'statistics_hash', 'version', 'root_ulid', 'rectifies_ulid',
        'rectification_reason', 'status', 'superseded_at', 'annulled_at', 'annulled_by_email', 'annulment_reason',
        'confirmed_by_email', 'confirmed_at',
    ];

    /** The column is TEXT. */
    private const int REASON_MAX_BYTES = 65535;

    /**
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array{sheets: list<array<string, mixed>>, moments: list<array<string, mixed>>}
     */
    public function validate(array $decoded, array &$rowIssues): array
    {
        // `use (&$rowIssues)`, never an arrow function: `fn` captures by value, and a
        // refusal recorded on the copy never reaches «Pontos a rever».
        $sheets = $this->rows($decoded['evaluation_sheet_exports'] ?? [], self::SHEET_KEYS, function (array $row) use (&$rowIssues): ?array {
            return $this->sheetRow($row, $rowIssues);
        });
        $moments = $this->rows($decoded['assessment_moments'] ?? [], self::MOMENT_KEYS, function (array $row) use (&$rowIssues): ?array {
            return $this->momentRow($row, $rowIssues);
        });

        foreach (['evaluation_sheet_exports' => $sheets, 'assessment_moments' => $moments] as $domain => $result) {
            foreach ($result['duplicates'] as $ulid) {
                $rowIssues[] = ['domain' => $domain, 'ulid' => $ulid, 'reason' => $this->t('Linha duplicada neste ficheiro.')];
            }
        }

        $keptMoments = $this->validateChains($moments['valid'], $sheets['valid'], $rowIssues);

        return ['sheets' => $this->withoutSheetsOfRefusedMoments($sheets['valid'], $decoded['assessment_moments'] ?? [], $keptMoments, $rowIssues), 'moments' => $keptMoments];
    }

    /**
     * A Pauta that a moment of the file points at is restored only WITH that moment. When the
     * moment is in the file but was refused (a basis that does not match its hash, a broken
     * chain, …) its Pautas are refused too: restoring them would leave loose entries, in a
     * history whose header the file does have. A Pauta no moment of the file points at (those kept
     * before the moments existed) is restored loose.
     *
     * @param  list<array<string, mixed>>  $sheets
     * @param  list<array<string, mixed>>  $kept
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function withoutSheetsOfRefusedMoments(array $sheets, mixed $rawMoments, array $kept, array &$rowIssues): array
    {
        $claimed = [];

        foreach (is_array($rawMoments) ? $rawMoments : [] as $row) {
            foreach (['period_sheet_ulid', 'accumulated_sheet_ulid'] as $key) {
                if (is_array($row) && $this->isUlid($row[$key] ?? null)) {
                    $claimed[(string) $row[$key]] = true;
                }
            }
        }

        $referenced = [];

        foreach ($kept as $moment) {
            foreach (['period_sheet_ulid', 'accumulated_sheet_ulid'] as $key) {
                if ($moment[$key] !== null) {
                    $referenced[(string) $moment[$key]] = true;
                }
            }
        }

        $result = [];

        foreach ($sheets as $sheet) {
            $ulid = (string) $sheet['ulid'];

            if (isset($claimed[$ulid]) && ! isset($referenced[$ulid])) {
                $rowIssues[] = ['domain' => 'evaluation_sheet_exports', 'ulid' => $ulid, 'reason' => $this->t('Esta pauta pertence a um momento que o ficheiro traz mas não pôde ser restaurado; só se restaura com ele.')];

                continue;
            }

            $result[] = $sheet;
        }

        return $result;
    }

    /**
     * The valid rows (the first of each ulid is kept) and the ulids seen twice.
     *
     * @param  list<string>  $allowed
     * @param  callable(array<string, mixed>): ?array<string, mixed>  $validate
     * @return array{valid: list<array<string, mixed>>, duplicates: list<string>}
     */
    private function rows(mixed $rowsIn, array $allowed, callable $validate): array
    {
        $seen = [];
        $valid = [];
        $duplicates = [];

        if (! is_array($rowsIn)) {
            return ['valid' => [], 'duplicates' => []];
        }

        foreach ($rowsIn as $row) {
            if (! is_array($row)) {
                continue;
            }

            $result = $validate(array_intersect_key($row, array_flip($allowed)));

            if ($result === null) {
                continue;
            }

            $ulid = (string) $result['ulid'];

            if (isset($seen[$ulid])) {
                $duplicates[] = $ulid;

                continue;
            }

            $seen[$ulid] = true;
            $valid[] = $result;
        }

        return ['valid' => $valid, 'duplicates' => $duplicates];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function sheetRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;

        $issue = function (string $reason) use ($ulid, &$rowIssues): null {
            $rowIssues[] = ['domain' => 'evaluation_sheet_exports', 'ulid' => $this->isUlid($ulid) ? $ulid : null, 'reason' => $this->t($reason)];

            return null;
        };

        if (! $this->isUlid($ulid) || ! $this->isUlid($row['class_ulid'] ?? null) || ! $this->isUlid($row['academic_period_ulid'] ?? null)) {
            return $issue('Pauta guardada sem identificação, turma ou período válidos.');
        }

        $scope = ClassificationScope::tryFrom((string) ($row['scope'] ?? ''));
        $interim = $this->optionalUlid($row['interim_assessment_ulid'] ?? null);
        $adapter = $row['adapter'] ?? null;
        $label = $row['moment_label'] ?? null;
        $effectiveAt = $row['effective_at'] ?? null;

        if ($scope === null || ! $interim['ok']
            || ! is_string($adapter) || $adapter === '' || mb_strlen($adapter) > 32
            || ! is_string($label) || trim($label) === '' || mb_strlen($label) > 200
            || ($effectiveAt !== null && ! $this->isDate($effectiveAt))
            || ! is_bool($row['exported_with_warnings'] ?? null)
            || ! is_int($row['warning_count'] ?? null) || $row['warning_count'] < 0 || $row['warning_count'] > 65535
        ) {
            return $issue('Pauta guardada com campos obrigatórios em falta ou inválidos.');
        }

        $payload = $row['payload'] ?? null;
        $hash = $row['payload_hash'] ?? null;

        if (! is_array($payload) || $payload === [] || ! $this->isHash($hash)) {
            return $issue('Pauta guardada sem conteúdo ou sem impressão digital válidos.');
        }

        // A payload that no longer matches its own hash is not evidence of anything.
        if (! hash_equals((string) $hash, CanonicalPayload::hash($payload))) {
            return $issue('O conteúdo desta pauta guardada não corresponde à sua impressão digital e não é restaurado.');
        }

        $exportedAt = $this->requiredDateTime($row['exported_at'] ?? null);

        if ($exportedAt === null) {
            return $issue('Pauta guardada sem data de criação válida.');
        }

        // Schema v28 — the interval of a custom moment's reading: both or neither, start ≤ end, and
        // the frozen payload says the same (`payload.interval`). Absent in a backup ≤27: no interval.
        $intervalStarts = $row['interval_starts_on'] ?? null;
        $intervalEnds = $row['interval_ends_on'] ?? null;

        if (($intervalStarts === null) !== ($intervalEnds === null)
            || ($intervalStarts !== null && (! $this->isDate($intervalStarts) || ! $this->isDate($intervalEnds) || $intervalStarts > $intervalEnds))
        ) {
            return $issue('Pauta guardada com um intervalo de datas inválido (as duas datas vão sempre juntas, com início não posterior ao fim).');
        }

        $payloadInterval = $payload['interval'] ?? null;

        if ($intervalStarts === null ? $payloadInterval !== null
            : (! is_array($payloadInterval)
                || ($payloadInterval['starts_on'] ?? null) !== $intervalStarts
                || ($payloadInterval['ends_on'] ?? null) !== $intervalEnds)
        ) {
            return $issue('O intervalo de datas desta pauta guardada não corresponde ao seu conteúdo e não é restaurada.');
        }

        return [
            'ulid' => $ulid,
            'class_ulid' => $row['class_ulid'],
            'academic_period_ulid' => $row['academic_period_ulid'],
            'scope' => $scope->value,
            'interim_assessment_ulid' => $interim['value'],
            'adapter' => $adapter,
            'moment_label' => $label,
            'effective_at' => $effectiveAt,
            'interval_starts_on' => $intervalStarts,
            'interval_ends_on' => $intervalEnds,
            'payload' => $payload,
            'payload_hash' => (string) $hash,
            'exported_with_warnings' => $row['exported_with_warnings'],
            'warning_count' => $row['warning_count'],
            'exported_by_email' => $this->nullableString($row['exported_by_email'] ?? null),
            'exported_at' => $exportedAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array<string, mixed>|null
     */
    private function momentRow(array $row, array &$rowIssues): ?array
    {
        $ulid = $row['ulid'] ?? null;

        $issue = function (string $reason) use ($ulid, &$rowIssues): null {
            $rowIssues[] = ['domain' => 'assessment_moments', 'ulid' => $this->isUlid($ulid) ? $ulid : null, 'reason' => $this->t($reason)];

            return null;
        };

        if (! $this->isUlid($ulid) || ! $this->isUlid($row['class_ulid'] ?? null)) {
            return $issue('Momento sem identificação ou turma válidas.');
        }

        $period = $this->optionalUlid($row['academic_period_ulid'] ?? null);
        $periodSheet = $this->optionalUlid($row['period_sheet_ulid'] ?? null);
        $accumulatedSheet = $this->optionalUlid($row['accumulated_sheet_ulid'] ?? null);
        $interim = $this->optionalUlid($row['interim_assessment_ulid'] ?? null);
        $profileVersion = $this->optionalUlid($row['assessment_profile_version_ulid'] ?? null);
        $root = $this->optionalUlid($row['root_ulid'] ?? null);
        $rectifies = $this->optionalUlid($row['rectifies_ulid'] ?? null);
        $kind = AssessmentMomentKind::tryFrom((string) ($row['kind'] ?? ''));
        $origin = AssessmentMomentOrigin::tryFrom((string) ($row['origin'] ?? ''));
        $status = AssessmentMomentStatus::tryFrom((string) ($row['status'] ?? ''));
        $label = $row['label'] ?? null;

        if (! $period['ok'] || ! $periodSheet['ok'] || ! $accumulatedSheet['ok'] || ! $interim['ok']
            || ! $profileVersion['ok'] || ! $root['ok'] || ! $rectifies['ok']
            || $kind === null || $origin === null || $status === null
            || ! is_string($label) || trim($label) === '' || mb_strlen($label) > 200
        ) {
            return $issue('Momento com campos obrigatórios em falta ou inválidos.');
        }

        $reference = $row['reference_date'] ?? null;
        $starts = $row['interval_starts_on'] ?? null;
        $ends = $row['interval_ends_on'] ?? null;

        if (! $this->isDate($reference) || ! $this->isDate($starts) || ! $this->isDate($ends) || $starts > $ends) {
            return $issue('Momento com datas inválidas.');
        }

        // The content: the two Pautas and no interim assessment, or the interim assessment and no Pauta
        // (the table's own CHECK) — and the origin says which. Schema v29: a moment converted from
        // the history before the consolidation (`legacy_conversion`) carries exactly ONE Pauta, or
        // the interim assessment; never the two Pautas, and never a year-final.
        $withSheets = $periodSheet['value'] !== null && $accumulatedSheet['value'] !== null && $interim['value'] === null;
        $withOneSheet = ($periodSheet['value'] === null) !== ($accumulatedSheet['value'] === null) && $interim['value'] === null;
        $withInterim = $periodSheet['value'] === null && $accumulatedSheet['value'] === null && $interim['value'] !== null;

        if ($origin === AssessmentMomentOrigin::LegacyConversion) {
            if (! $withOneSheet && ! $withInterim) {
                return $issue('Momento convertido do histórico anterior sem uma só pauta ou uma avaliação intercalar.');
            }

            if ($kind === AssessmentMomentKind::YearFinal || ($row['rectifies_ulid'] ?? null) !== null) {
                return $issue('Momento convertido do histórico anterior com tipo ou versão que não lhe cabem.');
            }
        } else {
            if (! $withSheets && ! $withInterim) {
                return $issue('Momento sem o conteúdo que o define (as duas pautas, ou uma avaliação intercalar).');
            }

            if ($withInterim !== ($origin === AssessmentMomentOrigin::InterimAssessment)) {
                return $issue('Momento cuja origem não corresponde ao seu conteúdo.');
            }
        }

        $basis = $row['basis'] ?? null;
        $basisHash = $row['basis_hash'] ?? null;

        if (! is_array($basis) || $basis === [] || ! $this->isHash($basisHash)) {
            return $issue('Momento sem fundamentação ou sem impressão digital válidas.');
        }

        // A basis that no longer matches its own hash is not evidence of anything.
        if (! hash_equals((string) $basisHash, CanonicalPayload::hash($basis))) {
            return $issue('A fundamentação deste momento não corresponde à sua impressão digital e não é restaurada.');
        }

        // Schema v27 — the year-final's frozen continuous assessment: both or none, only on a
        // year-final, and its hash must match the content as read back (never recomputed).
        $synthesis = $row['synthesis'] ?? null;
        $synthesisHash = $row['synthesis_hash'] ?? null;

        if (($synthesis === null) !== ($synthesisHash === null)) {
            return $issue('Momento com a avaliação contínua incompleta (conteúdo e impressão digital vão sempre juntos).');
        }

        if ($synthesis !== null) {
            if ($kind !== AssessmentMomentKind::YearFinal) {
                return $issue('Momento que não é o final do ano com avaliação contínua do Quadro Síntese.');
            }

            if (! is_array($synthesis) || $synthesis === [] || ! $this->isHash($synthesisHash)
                || ! hash_equals((string) $synthesisHash, CanonicalPayload::hash($synthesis))) {
                return $issue('A avaliação contínua deste momento não corresponde à sua impressão digital e não é restaurada.');
            }
        }

        // Schema v52 (M5) — the class statistics reading frozen at consolidation: both or none,
        // never on an interim moment (the photograph is its reading), and its hash must match
        // the content as read back (never recomputed).
        $statistics = $row['statistics'] ?? null;
        $statisticsHash = $row['statistics_hash'] ?? null;

        if (($statistics === null) !== ($statisticsHash === null)) {
            return $issue('Momento com a leitura estatística incompleta (conteúdo e impressão digital vão sempre juntos).');
        }

        if ($statistics !== null) {
            if ($kind === AssessmentMomentKind::Interim) {
                return $issue('Momento intercalar com leitura estatística própria: a fotografia da avaliação intercalar já é a sua leitura.');
            }

            if (! is_array($statistics) || $statistics === [] || ! $this->isHash($statisticsHash)
                || ! hash_equals((string) $statisticsHash, CanonicalPayload::hash($statistics))) {
                return $issue('A leitura estatística deste momento não corresponde à sua impressão digital e não é restaurada.');
            }
        }

        // The version and the chain on their own (what the table's CHECK also says).
        $version = $row['version'] ?? null;
        $reason = $row['rectification_reason'] ?? null;

        if (! is_int($version) || $version < 1 || $version > 65535) {
            return $issue('Momento com número de versão inválido.');
        }

        $isRectification = $rectifies['value'] !== null;

        if ($isRectification) {
            if ($root['value'] === null || $version < 2 || ! is_string($reason) || trim($reason) === '' || strlen($reason) > self::REASON_MAX_BYTES) {
                return $issue('Momento retificado sem motivo, versão ou raiz da cadeia válidos.');
            }
        } elseif ($root['value'] !== null || $version !== 1 || $reason !== null) {
            return $issue('Momento inicial com dados de retificação.');
        }

        $supersededAt = $this->optionalDateTime($row['superseded_at'] ?? null);
        $annulledAt = $this->optionalDateTime($row['annulled_at'] ?? null);
        $annulmentReason = $row['annulment_reason'] ?? null;

        // The table's own CHECK: valid has no dates; superseded has `superseded_at` and no annulment;
        // annulled has `annulled_at` and a reason, and was never superseded.
        if (! $supersededAt['ok'] || ! $annulledAt['ok']
            || ($status === AssessmentMomentStatus::Superseded) !== ($supersededAt['value'] !== null)) {
            return $issue('Momento cujo estado não corresponde à data de substituição.');
        }

        $annulled = $status === AssessmentMomentStatus::Annulled;

        if ($annulled !== ($annulledAt['value'] !== null)
            || $annulled !== ($annulmentReason !== null)
            || ($annulled && (! is_string($annulmentReason) || trim($annulmentReason) === '' || strlen($annulmentReason) > self::REASON_MAX_BYTES))
        ) {
            return $issue('Momento cujo estado não corresponde aos dados da anulação.');
        }

        $confirmedAt = $this->requiredDateTime($row['confirmed_at'] ?? null);

        if ($confirmedAt === null) {
            return $issue('Momento sem data de confirmação válida.');
        }

        return [
            'ulid' => $ulid,
            'class_ulid' => $row['class_ulid'],
            'academic_period_ulid' => $period['value'],
            'kind' => $kind->value,
            'label' => $label,
            'reference_date' => $reference,
            'interval_starts_on' => $starts,
            'interval_ends_on' => $ends,
            'origin' => $origin->value,
            'period_sheet_ulid' => $periodSheet['value'],
            'accumulated_sheet_ulid' => $accumulatedSheet['value'],
            'interim_assessment_ulid' => $interim['value'],
            'assessment_profile_version_ulid' => $profileVersion['value'],
            'basis' => $basis,
            'basis_hash' => (string) $basisHash,
            'synthesis' => $synthesis,
            'synthesis_hash' => $synthesis === null ? null : (string) $synthesisHash,
            'statistics' => $statistics,
            'statistics_hash' => $statistics === null ? null : (string) $statisticsHash,
            'version' => $version,
            'root_ulid' => $root['value'],
            'rectifies_ulid' => $rectifies['value'],
            'rectification_reason' => $isRectification ? trim((string) $reason) : null,
            'status' => $status->value,
            'superseded_at' => $supersededAt['value'],
            'annulled_at' => $annulledAt['value'],
            'annulled_by_email' => $this->nullableString($row['annulled_by_email'] ?? null),
            'annulment_reason' => $annulled ? trim((string) $annulmentReason) : null,
            'confirmed_by_email' => $this->nullableString($row['confirmed_by_email'] ?? null),
            'confirmed_at' => $confirmedAt,
        ];
    }

    /**
     * The chains of versions, judged as a whole once every row is valid on its own.
     * A chain that cannot be trusted is refused WHOLE: the offending row says why,
     * the others of its chain say they went with it.
     *
     * - a rectification points at a row of the same file, of the same class, period and kind,
     *   which is exactly one version before it, and carries the chain's root;
     * - each row has at most one successor; a superseded row has one;
     * - one valid version per chain (or, when annulled, one annulled version, the last, and no valid one);
     * - a Pauta or an interim assessment belongs to one moment only.
     *
     * @param  list<array<string, mixed>>  $moments
     * @param  list<array<string, mixed>>  $sheets  the valid Pautas of the file
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function validateChains(array $moments, array $sheets, array &$rowIssues): array
    {
        $sheetsByUlid = [];

        foreach ($sheets as $sheet) {
            $sheetsByUlid[(string) $sheet['ulid']] = $sheet;
        }

        /** @var array<string, array<string, mixed>> $byUlid */
        $byUlid = [];

        foreach ($moments as $moment) {
            $byUlid[(string) $moment['ulid']] = $moment;
        }

        $rootOf = fn (array $moment): string => (string) ($moment['root_ulid'] ?? $moment['ulid']);

        /** @var array<string, array<string, string>> $problems chain => row ulid => reason */
        $problems = [];
        $note = function (array $moment, string $reason) use (&$problems, $rootOf): void {
            $problems[$rootOf($moment)][(string) $moment['ulid']] ??= $reason;
        };

        $successors = [];
        $contentOwner = [];

        foreach ($moments as $moment) {
            $ulid = (string) $moment['ulid'];

            $incoherent = $this->intervalIncoherence($moment, $sheetsByUlid);

            if ($incoherent !== null) {
                $note($moment, $incoherent);
            }

            if ($moment['rectifies_ulid'] !== null) {
                $previous = $byUlid[(string) $moment['rectifies_ulid']] ?? null;

                if ($previous === null) {
                    $note($moment, 'A versão que este momento retifica não consta do ficheiro.');
                } elseif ($previous['class_ulid'] !== $moment['class_ulid']
                    || $previous['academic_period_ulid'] !== $moment['academic_period_ulid']
                    || $previous['kind'] !== $moment['kind']) {
                    $note($moment, 'A cadeia de versões mistura momentos de turmas, períodos ou tipos diferentes.');
                } elseif ((int) $moment['version'] !== (int) $previous['version'] + 1 || $rootOf($previous) !== (string) $moment['root_ulid']) {
                    $note($moment, 'A cadeia de versões não é uma sequência contínua a partir da raiz.');
                } elseif ($previous['status'] !== AssessmentMomentStatus::Superseded->value) {
                    $note($moment, 'A versão anterior de uma retificação tem de constar como substituída.');
                }

                $successors[(string) $moment['rectifies_ulid']][] = $ulid;
            }

            // A converted moment's only Pauta is in the column of its own reading.
            if ($moment['origin'] === AssessmentMomentOrigin::LegacyConversion->value) {
                foreach (['period_sheet_ulid' => 'period', 'accumulated_sheet_ulid' => 'accumulated'] as $key => $scope) {
                    $sheet = $moment[$key] === null ? null : ($sheetsByUlid[(string) $moment[$key]] ?? null);

                    if ($sheet !== null && $sheet['scope'] !== $scope) {
                        $note($moment, 'A pauta deste momento não corresponde à leitura em que consta.');
                    }
                }
            }

            foreach (['period_sheet_ulid', 'accumulated_sheet_ulid', 'interim_assessment_ulid'] as $key) {
                $content = $moment[$key];

                if ($content === null) {
                    continue;
                }

                if (isset($contentOwner[$content]) && $contentOwner[$content] !== $ulid) {
                    $note($moment, 'O conteúdo deste momento já pertence a outro momento do ficheiro.');
                }

                $contentOwner[$content] ??= $ulid;
            }
        }

        foreach ($moments as $moment) {
            $ulid = (string) $moment['ulid'];
            $next = $successors[$ulid] ?? [];

            if (count($next) > 1) {
                $note($moment, 'Esta versão tem mais de uma retificação no ficheiro.');
            }

            if ($moment['status'] === AssessmentMomentStatus::Superseded->value && $next === []) {
                $note($moment, 'Esta versão consta como substituída mas a versão que a substitui não consta do ficheiro.');
            }

            if ($moment['status'] === AssessmentMomentStatus::Valid->value && $next !== []) {
                $note($moment, 'Esta versão consta como válida mas tem uma retificação.');
            }

            // An annulled version is the LAST of its chain: nothing follows it.
            if ($moment['status'] === AssessmentMomentStatus::Annulled->value && $next !== []) {
                $note($moment, 'Esta versão consta como anulada mas tem uma retificação.');
            }
        }

        // One valid version per chain — or, when the chain was annulled, exactly one annulled
        // version (its last) and no valid one.
        $valid = [];
        $annulled = [];

        foreach ($moments as $moment) {
            if ($moment['status'] === AssessmentMomentStatus::Valid->value) {
                $valid[$rootOf($moment)][] = (string) $moment['ulid'];
            }

            if ($moment['status'] === AssessmentMomentStatus::Annulled->value) {
                $annulled[$rootOf($moment)][] = (string) $moment['ulid'];
            }
        }

        foreach ($moments as $moment) {
            $validCount = count($valid[$rootOf($moment)] ?? []);
            $annulledCount = count($annulled[$rootOf($moment)] ?? []);

            if ($annulledCount > 1) {
                $note($moment, 'A cadeia de versões tem mais de uma versão anulada.');
            } elseif ($annulledCount === 1 && $validCount > 0) {
                $note($moment, 'A cadeia de versões foi anulada mas ainda tem uma versão válida.');
            } elseif ($annulledCount === 0 && $validCount !== 1) {
                $note($moment, $validCount === 0
                    ? 'A cadeia de versões não tem nenhuma versão válida.'
                    : 'A cadeia de versões tem mais de uma versão válida.');
            }
        }

        $kept = [];

        foreach ($moments as $moment) {
            $chain = $rootOf($moment);

            if (! isset($problems[$chain])) {
                $kept[] = $moment;

                continue;
            }

            $rowIssues[] = [
                'domain' => 'assessment_moments',
                'ulid' => (string) $moment['ulid'],
                'reason' => $this->t($problems[$chain][(string) $moment['ulid']] ?? 'A cadeia de versões deste momento não pode ser restaurada por inteiro.'),
            ];
        }

        return $kept;
    }

    /**
     * Schema v28 — the interval of a moment against the interval of its Pautas, as the file says
     * both. A moment whose Pautas are the reading of an interval is `custom`, carries exactly that
     * interval, takes its reference date from the end of it, and both Pautas agree. A Pauta of the
     * moment that the file does not carry (refused on its own) leaves nothing to compare.
     *
     * @param  array<string, mixed>  $moment
     * @param  array<string, array<string, mixed>>  $sheetsByUlid
     */
    private function intervalIncoherence(array $moment, array $sheetsByUlid): ?string
    {
        $intervals = [];

        foreach (['period_sheet_ulid', 'accumulated_sheet_ulid'] as $key) {
            $sheet = $moment[$key] === null ? null : ($sheetsByUlid[(string) $moment[$key]] ?? null);

            if ($sheet !== null) {
                $intervals[] = $sheet['interval_starts_on'] === null ? null : [$sheet['interval_starts_on'], $sheet['interval_ends_on']];
            }
        }

        if ($intervals === []) {
            return null;
        }

        $keys = array_map(fn (?array $interval): string => $interval === null ? '' : implode('|', $interval), $intervals);

        if (count(array_unique($keys)) !== 1) {
            return 'As duas pautas deste momento não têm o mesmo intervalo de datas.';
        }

        if ($intervals[0] === null) {
            return null;
        }

        /** @var array{0: string, 1: string} $interval */
        $interval = $intervals[0];

        if ($moment['kind'] !== AssessmentMomentKind::Custom->value) {
            return 'Um momento com intervalo de datas próprio só pode ser personalizado.';
        }

        if ($moment['interval_starts_on'] !== $interval[0] || $moment['interval_ends_on'] !== $interval[1] || $moment['reference_date'] !== $interval[1]) {
            return 'O intervalo deste momento não corresponde ao das suas pautas.';
        }

        return null;
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function t(string $key, array $replace = []): string
    {
        return (string) __($key, $replace);
    }

    private function isUlid(mixed $value): bool
    {
        return is_string($value) && Str::isUlid($value);
    }

    /**
     * Absent or `null` is "there is none"; a value that is present and is not a ulid is
     * never read as "none" — it would turn a reference that cannot be read into one that
     * does not exist.
     *
     * @return array{ok: bool, value: string|null}
     */
    private function optionalUlid(mixed $value): array
    {
        if ($value === null) {
            return ['ok' => true, 'value' => null];
        }

        return $this->isUlid($value) ? ['ok' => true, 'value' => (string) $value] : ['ok' => false, 'value' => null];
    }

    private function isHash(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{64}$/', $value) === 1;
    }

    private function isDate(mixed $value): bool
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) !== 1) {
            return false;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function requiredDateTime(mixed $value): ?string
    {
        $parsed = $this->optionalDateTime($value);

        return $parsed['ok'] ? $parsed['value'] : null;
    }

    /**
     * ISO 8601, normalised to the application's time zone so the writer stores the same
     * instant the export described, whatever offset the file carried.
     *
     * @return array{ok: bool, value: string|null}
     */
    private function optionalDateTime(mixed $value): array
    {
        if ($value === null) {
            return ['ok' => true, 'value' => null];
        }

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/', $value) !== 1) {
            return ['ok' => false, 'value' => null];
        }

        try {
            $parsed = Carbon::parse($value);
        } catch (Throwable) {
            return ['ok' => false, 'value' => null];
        }

        return ['ok' => true, 'value' => $parsed->setTimezone((string) config('app.timezone'))->toIso8601String()];
    }
}
