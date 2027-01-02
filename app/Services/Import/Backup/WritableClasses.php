<?php

namespace App\Services\Import\Backup;

use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * O restauro respeita as turmas que quem restaura pode escrever — na turma e em tudo o que nela se escreve.
 *
 * `BuildImportPlan::classifyClasses` já recusava uma turma do ficheiro que existe no destino e que quem restaura
 * não pode escrever: arquivada, só observada, ou — numa instituição, responsável incluído — não
 * lecionada (product-direction §9.1 e §9.2). Mas o que se escreve nessa turma chega também por outras vias: uma
 * inscrição, um elemento de avaliação, um item ou uma aula que já existem no destino pela sua identidade.
 *
 * Esta classe corre DEPOIS de todos os planos, sobre as linhas finais. Para cada linha que seria escrita (`new`)
 * num domínio escolar, descobre a turma do destino onde ela cairia — pela própria identidade, se
 * o registo já existe, ou pelas referências que leva (turma, inscrição, elemento, item, aula, medida…) — e, se
 * essa turma não pode ser escrita, a linha passa a `invalid` com o motivo da turma; o que dela dependa no mesmo
 * ficheiro também. Uma pontuação cujo item e cuja inscrição são de turmas diferentes não se escreve. Uma linha já
 * `invalid` que caísse numa dessas turmas passa a dizer o motivo da turma. (A recuperação de registos eliminados
 * tem a sua própria regra, DeletedRecordRecovery.)
 *
 * O que já existe continua `existing`: restaurar a própria cópia com turmas arquivadas não enche a
 * pré-visualização de linhas recusadas sobre dados que não mudam. Um ficheiro que não escreve em nenhuma turma
 * recusada planeia exatamente como antes (as mesmas linhas, a mesma impressão digital).
 */
class WritableClasses
{
    /**
     * The domains whose rows land in a class: only those are judged. Personal domains that name a class only as
     * information (other activities, the notebook of a student, collaboration requests…) are not.
     */
    private const array CLASS_BOUND = [
        'instruments', 'instrument_groups', 'instrument_items', 'item_domain_allocations', 'student_item_scores',
        'classifications', 'self_assessment_templates', 'self_assessment_questions', 'self_assessments', 'self_assessment_responses',
        // Parents before what hangs from them: a refusal travels down this list.
        'interim_assessments', 'evidence_records', 'evidence_record_consequences', 'interventions', 'intervention_reviews',
        'evaluation_sheet_exports', 'assessment_moments', 'intervention_reading_anchors', 'reports',
        'class_groups', 'class_group_memberships', 'recurring_lesson_slots', 'cancelled_lesson_occurrences',
        'lessons', 'lesson_summaries', 'lesson_plans', 'lesson_attendances', 'lesson_outcome_rectifications', 'lesson_reminders',
        'results_analysis_notes', 'instrument_student_comments', 'assessment_adaptation_exceptions', 'learning_links',
        'class_notebook_entries', 'record_followup_cases', 'record_followup_confirmations',
        'higher_education_regimes', 'higher_education_components', 'higher_education_component_scores', 'higher_education_improvements',
        'higher_education_exam_attempts', 'higher_education_score_events', 'higher_education_corrections', 'higher_education_grids',
    ];

    /**
     * The records whose identity says where they live: the collection → the table and how to reach its class
     * (`class_id`, an enrolment, or an element of assessment).
     */
    private const array LOCATED = [
        'instruments' => ['instruments', 'class_id'],
        'lessons' => ['lessons', 'class_id'],
        'interventions' => ['interventions', 'class_id'],
        'evidence_records' => ['evidence_records', 'class_id'],
        'interim_assessments' => ['interim_assessments', 'class_id'],
        'assessment_moments' => ['assessment_moments', 'class_id'],
        'evaluation_sheet_exports' => ['evaluation_sheet_exports', 'class_id'],
        'class_groups' => ['class_groups', 'class_id'],
        'recurring_lesson_slots' => ['recurring_lesson_slots', 'class_id'],
        'reports' => ['reports', 'class_id'],
        'class_notebook_entries' => ['class_notebook_entries', 'class_id'],
        'self_assessment_templates' => ['self_assessment_templates', 'class_id'],
        'record_followup_cases' => ['record_followup_cases', 'class_id'],
        'instrument_groups' => ['instrument_groups', 'instrument_id'],
        'instrument_items' => ['instrument_items', 'instrument_id'],
        'self_assessments' => ['self_assessments', 'enrollment_id'],
        'classifications' => ['classifications', 'enrollment_id'],
    ];

    /** The fields that point at a located record, and the collection it belongs to. */
    private const array REFERENCES = [
        'class_ulid' => 'classes',
        'enrollment_ulid' => 'enrollments',
        'instrument_ulid' => 'instruments',
        'item_ulid' => 'instrument_items',
        'group_ulid' => 'instrument_groups',
        'lesson_ulid' => 'lessons',
        'intervention_ulid' => 'interventions',
        'class_group_ulid' => 'class_groups',
        'recurring_lesson_slot_ulid' => 'recurring_lesson_slots',
        'interim_assessment_ulid' => 'interim_assessments',
        'assessment_moment_ulid' => 'assessment_moments',
        'template_ulid' => 'self_assessment_templates',
        'self_assessment_ulid' => 'self_assessments',
        'case_ulid' => 'record_followup_cases',
        'consequence_ulid' => 'evidence_records',
        'fact_ulid' => 'evidence_records',
        'measure_ulid' => 'interventions',
        'moment_ulid' => 'assessment_moments',
        // Only to carry a refusal down the chain (a row whose parent was refused is refused too).
        'regime_ulid' => 'higher_education_regimes',
        'component_ulid' => 'higher_education_components',
        'exam_attempt_ulid' => 'higher_education_exam_attempts',
        'grid_ulid' => 'higher_education_grids',
    ];

    /** The lists inside a row whose items point at enrolments (a grid's cells and students, an anchor's values). */
    private const array NESTED = ['cells', 'students', 'student_values'];

    /** @var array<int, string> the destination classes the actor may not write, with the reason */
    private array $refused = [];

    /** @var array<string, array<string, int|null>> collection → file ulid → destination class id (null: unknown) */
    private array $classOf = [];

    /** @var array<string, array<string, string>> collection → file ulid → the reason it was refused in this pass */
    private array $refusedRows = [];

    public function __construct(private readonly Organization $destination, User $actor)
    {
        $rolesByClass = DB::table('class_teachers')->where('user_id', $actor->getKey())->pluck('role', 'class_id')->all();
        $restrictToTeachers = self::restrictsToTeachers($destination);

        foreach (SchoolClass::query()->where('organization_id', $destination->getKey())->get(['id', 'archived_at']) as $class) {
            $reason = self::refusal($class, $rolesByClass[$class->getKey()] ?? null, $restrictToTeachers);

            if ($reason !== null) {
                $this->refused[(int) $class->getKey()] = $reason;
            }
        }
    }

    /**
     * Numa instituição só escreve numa turma quem a leciona — o responsável incluído, como na aplicação
     * (`SchoolClassPolicy::update`). Numa conta pessoal a turma é sempre de quem a tem.
     */
    public static function restrictsToTeachers(Organization $destination): bool
    {
        return ! $destination->isPersonal();
    }

    /**
     * The one rule, shared with `BuildImportPlan::classifyClasses`.
     */
    public static function refusal(SchoolClass $class, ?string $role, bool $restrictToTeachers): ?string
    {
        return match (true) {
            $class->isArchived() => (string) __('Turma arquivada: reative-a antes de restaurar dados para ela.'),
            $role === 'observer' => (string) __('Só observa esta turma: não pode restaurar dados para ela.'),
            $role === null && $restrictToTeachers => (string) __('Não leciona esta turma: não pode restaurar dados para ela.'),
            default => null,
        };
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $rows  the final plan rows
     * @param  array<string, mixed>  $canonical
     * @param  Collection<array-key, array<string, mixed>>  $classesByUlid  the classes as the dependent plans saw them
     * @param  Collection<array-key, array<string, mixed>>  $enrollmentsByUlid  the enrolments as the dependent plans saw them
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function enforce(array $rows, array $canonical, Collection $classesByUlid, Collection $enrollmentsByUlid): array
    {
        $this->locate($canonical, $classesByUlid, $enrollmentsByUlid);

        foreach (self::CLASS_BOUND as $domain) {
            // With no class refused, only the scores need a look (their item and their student must share a class).
            if (! isset($rows[$domain]) || ($this->refused === [] && $domain !== 'student_item_scores')) {
                continue;
            }

            $fileRows = is_array($canonical[$domain] ?? null) ? array_values(array_filter($canonical[$domain], 'is_array')) : [];
            $fileByUlid = collect($fileRows)->filter(fn (array $row): bool => is_string($row['ulid'] ?? null))->keyBy('ulid');
            $byPosition = count($fileRows) === count($rows[$domain]);

            foreach ($rows[$domain] as $index => $row) {
                $classification = $row['classification'] ?? null;

                if (! in_array($classification, ['new', 'invalid'], true)) {
                    continue;
                }

                $source = is_string($row['ulid'] ?? null) ? ($fileByUlid->get($row['ulid']) ?? []) : ($byPosition ? ($fileRows[$index] ?? []) : []);
                $classIds = $this->classesOf($domain, $row, $source);
                // A row that hangs from a row refused above is refused too, with the same reason.
                $reason = $this->inheritedRefusal($row, $source);

                foreach ($classIds as $classId) {
                    $reason ??= $this->refused[$classId] ?? null;
                }

                if ($reason === null && $domain === 'student_item_scores' && $classification === 'new' && count($classIds) > 1) {
                    $reason = (string) __('O item e o aluno desta pontuação são de turmas diferentes: a pontuação não é restaurada.');
                }

                if ($reason !== null) {
                    if (is_string($row['ulid'] ?? null)) {
                        $this->refusedRows[$domain][$row['ulid']] = $reason;
                    }

                    $rows[$domain][$index] = array_filter([
                        'ulid' => $row['ulid'] ?? null,
                        'label' => $row['label'] ?? null,
                        'title' => $row['title'] ?? null,
                        'classification' => 'invalid',
                        'reason' => $reason,
                    ], fn (mixed $value, string $key): bool => $value !== null || $key === 'ulid', ARRAY_FILTER_USE_BOTH);
                }
            }
        }

        return $rows;
    }

    /**
     * The destination classes a row would land in: by its own identity (when the record already exists here)
     * and by every located record it points at.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $source  the file's row
     * @return list<int>
     */
    private function classesOf(string $domain, array $row, array $source): array
    {
        $ids = [];

        if (is_string($row['ulid'] ?? null) && isset($this->classOf[$domain][$row['ulid']])) {
            $ids[] = (int) $this->classOf[$domain][$row['ulid']];
        }

        foreach ([$row, $source] as $fields) {
            foreach ($fields as $field => $value) {
                $collection = self::REFERENCES[$field] ?? null;
                $classId = $collection !== null && is_string($value) ? $this->classOfReference($collection, $value) : null;

                if ($classId !== null) {
                    $ids[] = $classId;
                }

                if (in_array($field, self::NESTED, true) && is_array($value)) {
                    foreach ($value as $item) {
                        $ulid = is_array($item) ? ($item['enrollment_ulid'] ?? null) : null;
                        $classId = is_string($ulid) ? $this->classOfReference('enrollments', $ulid) : null;

                        if ($classId !== null) {
                            $ids[] = $classId;
                        }
                    }
                }

                if ($field === 'participant_enrollment_ulids' && is_array($value)) {
                    foreach ($value as $ulid) {
                        if (is_string($ulid) && isset($this->classOf['enrollments'][$ulid])) {
                            $ids[] = (int) $this->classOf['enrollments'][$ulid];
                        }
                    }
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $source
     */
    private function inheritedRefusal(array $row, array $source): ?string
    {
        foreach ([$row, $source] as $fields) {
            foreach ($fields as $field => $value) {
                $collection = self::REFERENCES[$field] ?? null;

                if ($collection !== null && is_string($value) && isset($this->refusedRows[$collection][$value])) {
                    return $this->refusedRows[$collection][$value];
                }
            }
        }

        return null;
    }

    /**
     * The class of a referenced record: located from the file, or — for a record the file does not carry, but
     * that exists here — read from the destination.
     */
    private function classOfReference(string $collection, string $ulid): ?int
    {
        if (! array_key_exists($ulid, $this->classOf[$collection] ?? [])) {
            $this->classOf[$collection][$ulid] = $this->destinationClassOf($collection, $ulid);
        }

        $id = $this->classOf[$collection][$ulid];

        return $id === null ? null : (int) $id;
    }

    private function destinationClassOf(string $collection, string $ulid): ?int
    {
        $organizationId = $this->destination->getKey();
        [$table, $key] = match (true) {
            $collection === 'classes' => ['classes', 'id'],
            $collection === 'enrollments' => ['enrollments', 'class_id'],
            isset(self::LOCATED[$collection]) => self::LOCATED[$collection],
            default => [null, null],
        };

        if ($table === null) {
            return null;
        }

        $query = DB::table($table)->where("{$table}.organization_id", $organizationId)->where("{$table}.ulid", $ulid);
        $value = match ($key) {
            'id' => $query->value("{$table}.id"),
            'class_id' => $query->value("{$table}.class_id"),
            'instrument_id' => $query->join('instruments', 'instruments.id', '=', "{$table}.instrument_id")->value('instruments.class_id'),
            default => $query->join('enrollments', 'enrollments.id', '=', "{$table}.enrollment_id")->value('enrollments.class_id'),
        };

        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * Where each located record of the file lives in the destination: the record itself when it already exists
     * here (by its ulid, deleted ones included), otherwise the record it points at in the file.
     *
     * @param  array<string, mixed>  $canonical
     * @param  Collection<array-key, array<string, mixed>>  $classesByUlid
     * @param  Collection<array-key, array<string, mixed>>  $enrollmentsByUlid
     */
    private function locate(array $canonical, Collection $classesByUlid, Collection $enrollmentsByUlid): void
    {
        foreach ($classesByUlid as $ulid => $row) {
            $id = $row['existing_id'] ?? $row['refused_class_id'] ?? null;
            $this->classOf['classes'][(string) $ulid] = is_numeric($id) ? (int) $id : null;
        }

        $organizationId = $this->destination->getKey();
        $enrollmentUlids = $enrollmentsByUlid->keys()->map(fn (mixed $ulid): string => (string) $ulid)->all();
        $existing = DB::table('enrollments')->where('organization_id', $organizationId)->whereIn('ulid', $enrollmentUlids)->pluck('class_id', 'ulid');
        $fileClass = collect(is_array($canonical['enrollments'] ?? null) ? $canonical['enrollments'] : [])->filter(fn (mixed $row): bool => is_array($row))->pluck('class_ulid', 'ulid');

        foreach ($enrollmentUlids as $ulid) {
            $this->classOf['enrollments'][$ulid] = $existing->has($ulid)
                ? (int) $existing->get($ulid)
                : ($this->classOf['classes'][(string) $fileClass->get($ulid)] ?? null);
        }

        // The order matters: a group or an item is located through its element, a classification through its enrolment.
        foreach (self::LOCATED as $domain => [$table, $key]) {
            $rowsIn = collect(is_array($canonical[$domain] ?? null) ? $canonical[$domain] : [])->filter(fn (mixed $row): bool => is_array($row) && is_string($row['ulid'] ?? null));

            if ($rowsIn->isEmpty()) {
                continue;
            }

            $query = DB::table($table)->where("{$table}.organization_id", $organizationId)->whereIn("{$table}.ulid", $rowsIn->pluck('ulid'));
            $found = match ($key) {
                'class_id' => $query->pluck("{$table}.class_id", "{$table}.ulid"),
                'instrument_id' => $query->join('instruments', 'instruments.id', '=', "{$table}.instrument_id")->pluck('instruments.class_id', "{$table}.ulid"),
                default => $query->join('enrollments', 'enrollments.id', '=', "{$table}.enrollment_id")->pluck('enrollments.class_id', "{$table}.ulid"),
            };
            $parent = match ($key) {
                'class_id' => ['class_ulid', 'classes'],
                'instrument_id' => ['instrument_ulid', 'instruments'],
                default => ['enrollment_ulid', 'enrollments'],
            };

            foreach ($rowsIn as $row) {
                $ulid = (string) $row['ulid'];
                $this->classOf[$domain][$ulid] = $found->has($ulid)
                    ? ($found->get($ulid) === null ? null : (int) $found->get($ulid))
                    : ($this->classOf[$parent[1]][(string) ($row[$parent[0]] ?? '')] ?? null);
            }
        }
    }
}
