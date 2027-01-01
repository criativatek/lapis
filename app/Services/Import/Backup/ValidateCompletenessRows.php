<?php

namespace App\Services\Import\Backup;

use App\Models\AcademicCalendarExceptionSource;
use App\Models\AcademicCalendarExceptionType;
use App\Models\CalendarEventType;
use App\Models\ClassificationScope;
use App\Models\SubjectParticipationReason;
use App\Models\SubjectParticipationState;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Support\Characterisation\CharacterisationSection;
use App\Support\Interventions\InterventionLegalFramework;
use App\Support\Interventions\LegalFrameworkRegistry;
use Illuminate\Support\Str;

/**
 * Schema v62 — valida as coleções que CompletenessBackupRows escreve. A lista branca é exatamente o que
 * a exportação escreve: `id`, `organization_id` e ids de utilizador caem, mesmo que um ficheiro
 * editado à mão os traga. Ausentes num backup ≤61 ⇒ nenhuma linha, nunca um erro — uma cópia 61
 * restaura exatamente como antes.
 *
 * Uma linha estragada cai sozinha, com um motivo de frase fixa (nunca o texto sobre o aluno), e o
 * resto do ficheiro continua.
 *
 * Os limites são os da aplicação: o que uma pessoa não consegue escrever no ecrã também não entra por
 * um ficheiro.
 *
 * @phpstan-type Issues list<array{domain: string, ulid: string|null, reason: string}>
 */
final class ValidateCompletenessRows
{
    /** O limite de cada secção da caracterização (ClassCharacterisationController). */
    public const int CHARACTERISATION_SECTION_MAX = 5000;

    /** O limite de cada campo de um passo de uma sequência (LessonSequenceRequest). */
    public const int SEQUENCE_TEXT_MAX = 16000;

    /** As medidas de origem de uma caracterização são poucas; mais do que isto não é um ficheiro do Lapispro. */
    private const int SOURCE_MEASURES_MAX = 100;

    /** Os passos de uma sequência. */
    private const int SEQUENCE_ITEMS_MAX = 500;

    /** @var array<string, true> the step ulids of the sequences already accepted in this file */
    private array $sequenceItemUlids = [];

    /**
     * @param  array<string, mixed>  $decoded
     * @param  Issues  $rowIssues
     * @return array{enrollment_characterisations: list<array<string, mixed>>, class_characterisations: list<array<string, mixed>>, domain_appreciation_decisions: list<array<string, mixed>>, subject_participations: list<array<string, mixed>>, external_subject_results: list<array<string, mixed>>, calendar_events: list<array<string, mixed>>, academic_calendar_exceptions: list<array<string, mixed>>, lesson_sequences: list<array<string, mixed>>, student_distinctions: list<array<string, mixed>>}
     */
    public function validate(array $decoded, array &$rowIssues): array
    {
        $this->sequenceItemUlids = [];

        return [
            'enrollment_characterisations' => $this->rows($decoded, 'enrollment_characterisations', $rowIssues, fn (array $row): ?array => $this->enrollmentCharacterisation($row), __('Caracterização do aluno com campos em falta ou inválidos.')),
            'class_characterisations' => $this->rows($decoded, 'class_characterisations', $rowIssues, fn (array $row): ?array => $this->classCharacterisation($row), __('Caracterização da turma com campos em falta ou inválidos.')),
            'domain_appreciation_decisions' => $this->rows($decoded, 'domain_appreciation_decisions', $rowIssues, fn (array $row): ?array => $this->decision($row), __('Decisão sobre um domínio com campos em falta ou inválidos.')),
            'subject_participations' => $this->withoutOverlappingWindows($this->rows($decoded, 'subject_participations', $rowIssues, fn (array $row): ?array => $this->participation($row), __('Período sem frequência da disciplina com campos em falta ou inválidos.')), $rowIssues),
            'external_subject_results' => $this->withoutRepeatedExternalResults($this->rows($decoded, 'external_subject_results', $rowIssues, fn (array $row): ?array => $this->externalResult($row), __('Resultado externo com campos em falta ou inválidos.')), $rowIssues),
            'calendar_events' => $this->rows($decoded, 'calendar_events', $rowIssues, fn (array $row): ?array => $this->calendarEvent($row), __('Acontecimento do calendário com campos em falta ou inválidos.')),
            'academic_calendar_exceptions' => $this->rows($decoded, 'academic_calendar_exceptions', $rowIssues, fn (array $row): ?array => $this->calendarException($row), __('Exceção do calendário escolar com campos em falta ou inválidos.')),
            'lesson_sequences' => $this->rows($decoded, 'lesson_sequences', $rowIssues, fn (array $row): ?array => $this->sequence($row), __('Sequência de aulas com campos em falta ou inválidos.')),
            'student_distinctions' => $this->distinctions($decoded),
        ];
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @param  Issues  $rowIssues
     * @param  callable(array<string, mixed>): (array<string, mixed>|null)  $validate
     * @return list<array<string, mixed>>
     */
    private function rows(array $decoded, string $domain, array &$rowIssues, callable $validate, mixed $reason): array
    {
        $rowsIn = $decoded[$domain] ?? [];

        if (! is_array($rowsIn)) {
            return [];
        }

        $valid = [];
        $seen = [];

        foreach ($rowsIn as $row) {
            if (! is_array($row)) {
                continue;
            }

            $ulid = $this->ulid($row['ulid'] ?? null);
            $clean = $ulid === null ? null : $validate($row);

            if ($clean === null) {
                $rowIssues[] = ['domain' => $domain, 'ulid' => $ulid, 'reason' => (string) $reason];

                continue;
            }

            if (isset($seen[$ulid])) {
                $rowIssues[] = ['domain' => $domain, 'ulid' => $ulid, 'reason' => (string) __('Registo repetido neste ficheiro.')];

                continue;
            }

            $seen[$ulid] = true;
            $valid[] = ['ulid' => $ulid] + $clean;
        }

        return $valid;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function enrollmentCharacterisation(array $row): ?array
    {
        $enrollment = $this->ulid($row['enrollment_ulid'] ?? null);
        $sections = $this->sections($row, CharacterisationSection::keys());
        $measures = $this->sourceMeasures($row['source_measures'] ?? []);

        if ($enrollment === null || $sections === null || $measures === null) {
            return null;
        }

        return ['enrollment_ulid' => $enrollment] + $sections + [
            'updated_by_email' => $this->email($row['updated_by_email'] ?? null),
            'last_updated_at' => $this->dateTime($row['last_updated_at'] ?? null),
            'source_measures' => $measures,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function classCharacterisation(array $row): ?array
    {
        $class = $this->ulid($row['class_ulid'] ?? null);
        $sections = $this->sections($row, [CharacterisationSection::Summary->value]);

        if ($class === null || $sections === null || $sections['summary'] === null) {
            return null;
        }

        return ['class_ulid' => $class] + $sections + [
            'updated_by_email' => $this->email($row['updated_by_email'] ?? null),
            'last_updated_at' => $this->dateTime($row['last_updated_at'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $keys
     * @return array<string, string|null>|null
     */
    private function sections(array $row, array $keys): ?array
    {
        $sections = [];

        foreach ($keys as $key) {
            $value = $row[$key] ?? null;

            if ($value !== null && ! is_string($value)) {
                return null;
            }

            $trimmed = trim((string) $value);

            if (mb_strlen($trimmed) > self::CHARACTERISATION_SECTION_MAX) {
                return null;
            }

            $sections[$key] = $trimmed === '' ? null : $trimmed;
        }

        return $sections;
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function sourceMeasures(mixed $value): ?array
    {
        if ($value === null) {
            return [];
        }

        if (! is_array($value) || count($value) > self::SOURCE_MEASURES_MAX) {
            return null;
        }

        $measures = [];
        $frameworkCodes = array_map(fn (InterventionLegalFramework $framework): string => $framework->code(), app(LegalFrameworkRegistry::class)->versionsFor('PT'));

        foreach ($value as $measure) {
            $ulid = is_array($measure) ? $this->ulid($measure['ulid'] ?? null) : null;
            $token = is_array($measure) && is_string($measure['original_code'] ?? null) ? trim($measure['original_code']) : '';

            if ($ulid === null || $token === '' || mb_strlen($token) > 255) {
                return null;
            }

            $level = $measure['support_measure_level'] ?? null;
            $code = $measure['support_measure_code'] ?? null;
            $annotations = $measure['unresolved_annotations'] ?? null;
            // Opcional: um ficheiro sem o campo continua válido. Um código desconhecido recusa a linha,
            // como o nível e o código da medida.
            $frameworkCode = $measure['legal_framework_code'] ?? null;

            if (($level !== null && SupportMeasureLevel::tryFrom($this->text($level)) === null)
                || ($code !== null && SupportMeasureCode::tryFrom($this->text($code)) === null)
                || ($frameworkCode !== null && ! in_array($frameworkCode, $frameworkCodes, true))
                || ($annotations !== null && (! is_array($annotations) || ! array_is_list($annotations)))) {
                return null;
            }

            $measures[] = [
                'ulid' => $ulid,
                'support_measure_level' => $level === null ? null : $this->text($level),
                'support_measure_code' => $code === null ? null : $this->text($code),
                'original_code' => $token,
                'legal_framework_code' => $frameworkCode,
                'unresolved_annotations' => $annotations === null ? null : array_values(array_filter($annotations, fn (mixed $item): bool => is_scalar($item))),
                'confirmed_by_email' => $this->email($measure['confirmed_by_email'] ?? null),
                'confirmed_at' => $this->dateTime($measure['confirmed_at'] ?? null),
            ];
        }

        return $measures;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function decision(array $row): ?array
    {
        $enrollment = $this->ulid($row['enrollment_ulid'] ?? null);
        $period = $this->ulid($row['academic_period_ulid'] ?? null);
        $domain = $this->ulid($row['domain_ulid'] ?? null);
        $scope = ClassificationScope::tryFrom($this->text($row['scope'] ?? null));
        $level = $this->scaleLevelRef($row['scale_level'] ?? null);

        if ($enrollment === null || $period === null || $domain === null || $level === null
            || ! in_array($scope, [ClassificationScope::Period, ClassificationScope::Accumulated], true)) {
            return null;
        }

        return [
            'enrollment_ulid' => $enrollment,
            'academic_period_ulid' => $period,
            'scope' => $scope->value,
            'domain_ulid' => $domain,
            'scale_level' => $level,
            'decided_by_email' => $this->email($row['decided_by_email'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function participation(array $row): ?array
    {
        $enrollment = $this->ulid($row['enrollment_ulid'] ?? null);
        $state = SubjectParticipationState::tryFrom($this->text($row['state'] ?? null));
        $reason = SubjectParticipationReason::tryFrom($this->text($row['reason'] ?? null));
        $from = $this->date($row['effective_from'] ?? null);
        $until = ($row['effective_until'] ?? null) === null ? null : $this->date($row['effective_until']);
        $detail = $this->optionalText($row['reason_detail'] ?? null, 64);
        $note = $this->optionalText($row['note'] ?? null, 255);

        if ($enrollment === null || $state === null || $reason === null || $from === null
            || (($row['effective_until'] ?? null) !== null && $until === null)
            || ($until !== null && $until < $from)
            || $detail === false || $note === false) {
            return null;
        }

        return [
            'enrollment_ulid' => $enrollment,
            'state' => $state->value,
            'reason' => $reason->value,
            'reason_detail' => $detail,
            'note' => $note,
            'effective_from' => $from,
            'effective_until' => $until,
        ];
    }

    /**
     * Two windows of the same enrolment that overlap cannot both be true; the application never writes
     * them (SubjectParticipationRules). The later one in the file is refused.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  Issues  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function withoutOverlappingWindows(array $rows, array &$rowIssues): array
    {
        $kept = [];
        $byEnrollment = [];

        foreach ($rows as $row) {
            foreach ($byEnrollment[$row['enrollment_ulid']] ?? [] as $other) {
                if (self::windowsOverlap($row, $other)) {
                    $rowIssues[] = ['domain' => 'subject_participations', 'ulid' => is_string($row['ulid'] ?? null) ? $row['ulid'] : null, 'reason' => (string) __('Este período sem frequência sobrepõe-se a outro do mesmo aluno no ficheiro.')];

                    continue 2;
                }
            }

            $byEnrollment[$row['enrollment_ulid']][] = $row;
            $kept[] = $row;
        }

        return $kept;
    }

    /**
     * @param  array{effective_from: string, effective_until: string|null}|array<string, mixed>  $one
     * @param  array{effective_from: string, effective_until: string|null}|array<string, mixed>  $other
     */
    public static function windowsOverlap(array $one, array $other): bool
    {
        $oneUntil = $one['effective_until'] ?? '9999-12-31';
        $otherUntil = $other['effective_until'] ?? '9999-12-31';

        return $one['effective_from'] <= $otherUntil && $other['effective_from'] <= $oneUntil;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function externalResult(array $row): ?array
    {
        $enrollment = $this->ulid($row['enrollment_ulid'] ?? null);
        $origin = $this->optionalText($row['origin'] ?? null, 64);
        $recordedOn = $this->date($row['recorded_on'] ?? null);
        $levelCode = $this->optionalText($row['level_code'] ?? null, 16);
        $note = $this->optionalText($row['note'] ?? null, 255);
        $level = ($row['scale_level'] ?? null) === null ? null : $this->scaleLevelRef($row['scale_level']);
        $numeric = $row['numeric_value'] ?? null;
        $period = $row['period'] ?? null;

        if ($period !== null) {
            $version = is_array($period) ? $this->ulid($period['version_ulid'] ?? null) : null;
            $academicPeriod = is_array($period) ? $this->ulid($period['academic_period_ulid'] ?? null) : null;
            $period = $version === null || $academicPeriod === null ? false : ['version_ulid' => $version, 'academic_period_ulid' => $academicPeriod];
        }

        if ($numeric !== null && (! is_scalar($numeric) || ! is_numeric($numeric) || (float) $numeric < 0 || (float) $numeric > 999.999)) {
            return null;
        }

        if ($enrollment === null || ! is_string($origin) || $recordedOn === null || $levelCode === false || $note === false
            || (($row['scale_level'] ?? null) !== null && $level === null) || $period === false
            || ($level === null && $levelCode === null && $numeric === null)) {
            return null;
        }

        return [
            'enrollment_ulid' => $enrollment,
            'period' => $period,
            'origin' => $origin,
            'scale_level' => $level,
            'level_code' => $levelCode,
            'numeric_value' => $numeric === null ? null : number_format((float) $numeric, 3, '.', ''),
            'recorded_on' => $recordedOn,
            'note' => $note,
        ];
    }

    /**
     * One result per enrolment and period (and only one for the whole year): the table's own rule.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  Issues  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function withoutRepeatedExternalResults(array $rows, array &$rowIssues): array
    {
        $kept = [];
        $seen = [];

        foreach ($rows as $row) {
            $key = $row['enrollment_ulid'].'|'.($row['period'] === null ? 'year' : $row['period']['version_ulid'].':'.$row['period']['academic_period_ulid']);

            if (isset($seen[$key])) {
                $rowIssues[] = ['domain' => 'external_subject_results', 'ulid' => is_string($row['ulid'] ?? null) ? $row['ulid'] : null, 'reason' => (string) __('Já há neste ficheiro um resultado externo deste aluno para o mesmo período.')];

                continue;
            }

            $seen[$key] = true;
            $kept[] = $row;
        }

        return $kept;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function calendarEvent(array $row): ?array
    {
        $type = CalendarEventType::tryFrom($this->text($row['type'] ?? null));
        $title = $this->optionalText($row['title'] ?? null, 200);
        $startsOn = $this->date($row['starts_on'] ?? null);
        $endsOn = $this->date($row['ends_on'] ?? null);
        $startsAt = $this->time($row['starts_at'] ?? null);
        $endsAt = $this->time($row['ends_at'] ?? null);
        $description = $this->optionalText($row['description'] ?? null, 2000);
        $classUlids = $row['class_ulids'] ?? [];

        if ($type === null || ! is_string($title) || $startsOn === null || $endsOn === null || $endsOn < $startsOn
            || $startsAt === false || $endsAt === false || $description === false || ! is_array($classUlids)
            // The table's own rule (calendar_events_times_check): an end needs a start, and comes after it.
            || ($endsAt !== null && ($startsAt === null || $endsAt <= $startsAt))) {
            return null;
        }

        return [
            'author_email' => $this->email($row['author_email'] ?? null),
            'type' => $type->value,
            'title' => $title,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'description' => $description,
            'class_ulids' => array_values(array_unique(array_filter($classUlids, fn (mixed $ulid): bool => $this->ulid($ulid) !== null))),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function calendarException(array $row): ?array
    {
        $year = $this->ulid($row['academic_year_ulid'] ?? null);
        $type = AcademicCalendarExceptionType::tryFrom($this->text($row['type'] ?? null));
        $source = AcademicCalendarExceptionSource::tryFrom($this->text($row['source'] ?? null)) ?? AcademicCalendarExceptionSource::Manual;
        $title = $this->optionalText($row['title'] ?? null, 200);
        $startsOn = $this->date($row['starts_on'] ?? null);
        $endsOn = $this->date($row['ends_on'] ?? null);
        $note = $this->optionalText($row['note'] ?? null, 2000);

        if ($year === null || $type === null || ! is_string($title) || $startsOn === null || $endsOn === null || $endsOn < $startsOn || $note === false) {
            return null;
        }

        return [
            'academic_year_ulid' => $year,
            'type' => $type->value,
            'title' => $title,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'note' => $note,
            'source' => $source->value,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function sequence(array $row): ?array
    {
        // A step ulid is unique in the whole table: two sequences of one file cannot share one.
        $subject = $this->ulid($row['subject_ulid'] ?? null);
        $year = $this->ulid($row['academic_year_ulid'] ?? null);
        $name = $this->optionalText($row['name'] ?? null, 160);
        $gradeLevel = $this->optionalText($row['grade_level'] ?? null, 16);
        $itemsIn = $row['items'] ?? [];

        if ($subject === null || $year === null || ! is_string($name) || $gradeLevel === false || ! is_array($itemsIn) || count($itemsIn) > self::SEQUENCE_ITEMS_MAX) {
            return null;
        }

        $items = [];
        $seen = [];

        foreach ($itemsIn as $item) {
            $ulid = is_array($item) ? $this->ulid($item['ulid'] ?? null) : null;
            $summary = is_array($item) ? $this->optionalText($item['summary'] ?? null, self::SEQUENCE_TEXT_MAX) : false;

            if ($ulid === null || isset($seen[$ulid]) || isset($this->sequenceItemUlids[$ulid]) || ! is_string($summary)) {
                return null;
            }

            $fields = [];

            foreach (['private_notes', 'resources', 'homework'] as $field) {
                $value = $this->optionalText($item[$field] ?? null, self::SEQUENCE_TEXT_MAX);

                if ($value === false) {
                    return null;
                }

                $fields[$field] = $value;
            }

            $seen[$ulid] = true;
            $items[] = ['ulid' => $ulid, 'summary' => $summary] + $fields;
        }

        $this->sequenceItemUlids += $seen;

        return [
            'author_email' => $this->email($row['author_email'] ?? null),
            'subject_ulid' => $subject,
            'academic_year_ulid' => $year,
            'grade_level' => $gradeLevel,
            'name' => $name,
            // The order of the file is the order of the steps (positions are rewritten 1…n, as the application does).
            'items' => $items,
        ];
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @return list<array{student_ulids: array{0: string, 1: string}}>
     */
    private function distinctions(array $decoded): array
    {
        $rowsIn = $decoded['student_distinctions'] ?? [];

        if (! is_array($rowsIn)) {
            return [];
        }

        $pairs = [];

        foreach ($rowsIn as $row) {
            $ulids = is_array($row) && is_array($row['student_ulids'] ?? null) ? array_values($row['student_ulids']) : [];
            $first = $this->ulid($ulids[0] ?? null);
            $second = $this->ulid($ulids[1] ?? null);

            if ($first === null || $second === null || $first === $second || count($ulids) !== 2) {
                continue;
            }

            $pair = $first < $second ? [$first, $second] : [$second, $first];
            $pairs[$pair[0].'|'.$pair[1]] = ['student_ulids' => $pair];
        }

        return array_values($pairs);
    }

    /**
     * @return array{scale: array{ulid: string|null, name: string, is_system: bool}, code: string}|null
     */
    private function scaleLevelRef(mixed $value): ?array
    {
        if (! is_array($value) || ! is_string($value['code'] ?? null) || $value['code'] === '') {
            return null;
        }

        $scale = $value['scale'] ?? null;

        if (! is_array($scale) || ! is_string($scale['name'] ?? null) || $scale['name'] === '' || ! is_bool($scale['is_system'] ?? null)) {
            return null;
        }

        return ['scale' => ['ulid' => $this->ulid($scale['ulid'] ?? null), 'name' => $scale['name'], 'is_system' => $scale['is_system']], 'code' => $value['code']];
    }

    /**
     * A value read as text only when it is one: an array or an object in a field of a vocabulary refuses the row,
     * never an error.
     */
    private function text(mixed $value): string
    {
        return is_string($value) || is_int($value) ? (string) $value : '';
    }

    private function ulid(mixed $value): ?string
    {
        return is_string($value) && Str::isUlid($value) ? $value : null;
    }

    private function email(mixed $value): ?string
    {
        return is_string($value) && $value !== '' && mb_strlen($value) <= 255 ? $value : null;
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) !== 1) {
            return null;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $value : null;
    }

    private function dateTime(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return strtotime($value) === false ? null : $value;
    }

    /**
     * `null` (absent), `false` (present but invalid) or the time as H:i.
     */
    private function time(mixed $value): string|false|null
    {
        if ($value === null) {
            return null;
        }

        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1 ? $value : false;
    }

    /**
     * `null` (absent or empty), `false` (present but not text, or longer than the limit) or the trimmed text.
     */
    private function optionalText(mixed $value, int $max): string|false|null
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            return false;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        return mb_strlen($trimmed) <= $max ? $trimmed : false;
    }
}
