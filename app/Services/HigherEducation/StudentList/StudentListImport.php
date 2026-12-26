<?php

namespace App\Services\HigherEducation\StudentList;

use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\HigherEducationRegime;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\Classes\StudentAlreadyEnrolled;
use App\Services\StudentEnrollmentService;
use App\Support\HigherEducation\ExperimentalStudentLimit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Importação de estudantes por colar uma lista (Ensino Superior): pré-visualização
 * sem gravar e confirmação atómica.
 *
 * REGRAS
 * - A pré-visualização não grava nada. A confirmação RECLASSIFICA tudo com os
 *   inscritos e as fichas atuais, dentro de uma transação com a unidade bloqueada,
 *   e nunca confia no que o navegador viu: só compara a «impressão» da
 *   classificação (linha, categoria, ação, ficha) com a da pré-visualização e,
 *   se diferirem, recusa sem gravar (StudentListImportStale).
 * - FICHAS EXISTENTES: só as de estudantes inscritos noutras unidades do superior,
 *   da mesma organização, em que quem importa ESCREVE (titular ou coprofessor,
 *   nunca só observador), cujo ano letivo tenha o
 *   MESMO nome de instituição (comparado sem acentos, maiúsculas nem espaços a
 *   mais). Nunca fichas da escola, nunca de outra instituição, e sem nome de
 *   instituição não há associação nenhuma.
 * - IDEMPOTÊNCIA: o identificador da operação (ULID, do cliente) fica nas notas
 *   das inscrições criadas (`import_note`), por isso repetir o pedido devolve o
 *   mesmo resultado sem duplicar — sem tabela nova.
 * - O texto colado nunca é guardado: vive só no pedido.
 */
final class StudentListImport
{
    public const NOTE_PREFIX = 'lista-colada:';

    public function __construct(
        private readonly StudentListParser $parser,
        private readonly StudentListClassifier $classifier,
        private readonly StudentListNormalizer $normalizer,
        private readonly StudentEnrollmentService $enrollments,
        private readonly ExperimentalStudentLimit $limit = new ExperimentalStudentLimit,
    ) {}

    /**
     * @param  list<string>|null  $columnRoles
     * @param  array<int|string, array<string, mixed>>  $decisions
     * @return array<string, mixed>
     *
     * @throws StudentListTooLarge
     * @throws InvalidArgumentException
     */
    public function preview(SchoolClass $class, User $teacher, string $text, ?array $columnRoles, ?bool $firstRowIsHeader, array $decisions): array
    {
        $parsed = $this->parser->parse($text, $columnRoles, $firstRowIsHeader);
        $classification = $this->classify($class, $teacher, $parsed, $decisions);

        return $this->limitedPayload($class, $teacher, $parsed, $classification, $columnRoles !== null);
    }

    /**
     * O que o ecrã recebe, na pré-visualização e no conflito (409): a confirmação é atómica, por
     * isso uma lista que não cabe no limite experimental não se promete.
     *
     * @return array<string, mixed>
     */
    private function limitedPayload(SchoolClass $class, User $teacher, ParsedStudentList $parsed, ClassificationResult $classification, bool $rolesConfirmed): array
    {
        $payload = $this->payload($parsed, $classification, $rolesConfirmed);
        $shortage = $this->shortage($class, $teacher, $classification);

        if ($shortage !== null) {
            $payload['can_confirm'] = false;
            $payload['limit_message'] = $shortage;
        }

        return $payload;
    }

    private function shortage(SchoolClass $class, User $teacher, ClassificationResult $classification): ?string
    {
        $new = 0;
        $existing = [];
        $records = null;

        foreach ($classification->rows as $row) {
            if ($row->action === EnrollmentAction::CreateStudent) {
                $new++;
            } elseif ($row->action === EnrollmentAction::AssociateExisting && $row->match?->reference !== null) {
                $records ??= $this->recordStudents($class, $teacher);
                $student = $records[$row->match->reference] ?? null;
                if ($student !== null) {
                    $existing[] = (int) $student->getKey();
                }
            }
        }

        return $this->limit->shortage($class, $new, $existing);
    }

    /**
     * @param  list<string>|null  $columnRoles
     * @param  array<int|string, array<string, mixed>>  $decisions
     * @return array{enrolled: int, created: int, associated: int, already_applied: bool}
     *
     * @throws StudentListTooLarge
     * @throws InvalidArgumentException
     * @throws StudentListImportStale
     */
    public function confirm(SchoolClass $class, User $teacher, string $text, ?array $columnRoles, ?bool $firstRowIsHeader, array $decisions, string $operation, string $fingerprint): array
    {
        $parsed = $this->parser->parse($text, $columnRoles, $firstRowIsHeader);
        if ($parsed->requiresColumnConfirmation && $columnRoles === null) {
            throw new InvalidArgumentException(__('Confirme primeiro que coluna é o nome e qual é o número.'));
        }

        return DB::transaction(function () use ($class, $teacher, $parsed, $columnRoles, $decisions, $operation, $fingerprint): array {
            HigherEducationRegime::lockForClassIfPresent($class);
            SchoolClass::query()->whereKey($class->getKey())->lockForUpdate()->first();

            $marker = self::NOTE_PREFIX.$operation;
            $already = $class->enrollments()->where('import_note', $marker)->count();
            if ($already > 0) {
                return ['enrolled' => $already, 'created' => 0, 'associated' => 0, 'already_applied' => true];
            }

            $classification = $this->classify($class, $teacher, $parsed, $decisions);
            if (! hash_equals($this->fingerprint($classification), $fingerprint)) {
                throw new StudentListImportStale($this->limitedPayload($class, $teacher, $parsed, $classification, $columnRoles !== null));
            }

            $created = 0;
            $associated = 0;
            $recordsByReference = null;
            try {
                foreach ($classification->rows as $row) {
                    if ($row->action === EnrollmentAction::CreateStudent) {
                        $this->enrollments->enrollNew($class, ['name' => $row->name, 'school_number' => $row->number, 'import_note' => $marker]);
                        $created++;
                    } elseif ($row->action === EnrollmentAction::AssociateExisting && $row->match?->reference !== null) {
                        $recordsByReference ??= $this->recordStudents($class, $teacher);
                        $student = $recordsByReference[$row->match->reference] ?? null;
                        if ($student === null) {
                            throw new StudentListImportStale($this->limitedPayload($class, $teacher, $parsed, $classification, $columnRoles !== null));
                        }
                        $enrollment = $this->enrollments->enrollExisting($class, $student);
                        $enrollment->update(['import_note' => $marker]);
                        $associated++;
                    }
                }
            } catch (StudentAlreadyEnrolled) {
                throw new StudentListImportStale($this->limitedPayload($class, $teacher, $parsed, $classification, $columnRoles !== null));
            }

            return ['enrolled' => $created + $associated, 'created' => $created, 'associated' => $associated, 'already_applied' => false];
        });
    }

    /** @param  array<int|string, array<string, mixed>>  $decisions */
    private function classify(SchoolClass $class, User $teacher, ParsedStudentList $parsed, array $decisions): ClassificationResult
    {
        $enrolled = [];
        $enrolledStudentIds = [];
        foreach ($class->enrollments()->with('student.identity')->get() as $enrollment) {
            $enrolledStudentIds[] = $enrollment->student_id;
            $identity = $enrollment->student?->identity;
            if ($identity !== null) {
                $enrolled[] = new EnrolledStudent($identity->display_name, $identity->school_number, $enrollment->student->ulid);
            }
        }

        $records = [];
        foreach ($this->recordStudents($class, $teacher) as $reference => $student) {
            if (in_array($student->id, $enrolledStudentIds, true) || $student->identity === null) {
                continue;
            }
            $records[] = new ExistingStudentRecord($reference, $student->identity->display_name, $student->identity->school_number);
        }

        $typed = [];
        foreach ($decisions as $line => $decision) {
            if (is_int($line) || ctype_digit($line)) {
                $typed[(int) $line] = RowDecision::fromArray($decision);
            }
        }

        // Das fichas que o docente só conhece como observador passa-se apenas o número: nem nome nem referência.
        $unavailableNumbers = [];
        foreach ($this->observedOnlyStudents($class, $teacher, $enrolledStudentIds) as $student) {
            $unavailableNumbers[] = (string) $student->identity?->school_number;
        }

        return $this->classifier->classify($parsed, $enrolled, $records, $typed, $unavailableNumbers);
    }

    /**
     * As fichas que se podem usar: estudantes inscritos (em qualquer estado) noutras
     * unidades da MESMA instituição em que `$teacher` escreve. Ser observador não chega;
     * o arquivo da unidade não conta (`writtenBy`, a competência de escrita).
     *
     * @return array<string, Student> indexado pelo ulid do estudante
     */
    private function recordStudents(SchoolClass $class, User $teacher): array
    {
        $classIds = $this->institutionUnits($class)->writtenBy($teacher)->pluck('id')->all();

        $students = [];
        foreach ($this->studentsOf($classIds) as $student) {
            $students[$student->ulid] = $student;
        }

        return $students;
    }

    /**
     * Os estudantes que `$teacher` só conhece por observar uma unidade da instituição: nunca se
     * associam nem se nomeiam; servem para dizer que o número já existe.
     *
     * @param  list<int>  $enrolledStudentIds
     * @return list<Student>
     */
    private function observedOnlyStudents(SchoolClass $class, User $teacher, array $enrolledStudentIds): array
    {
        $observed = $this->studentsOf($this->institutionUnits($class)->taughtBy($teacher)->pluck('id')->all());
        $usable = $this->recordStudents($class, $teacher);

        return array_values(array_filter(
            $observed,
            static fn (Student $student): bool => ! isset($usable[$student->ulid]) && ! in_array($student->id, $enrolledStudentIds, true),
        ));
    }

    /**
     * As outras unidades do superior da mesma instituição, sem olhar a quem as leciona.
     *
     * @return Builder<SchoolClass>
     */
    private function institutionUnits(SchoolClass $class): Builder
    {
        $institution = $this->normalizer->nameKey($class->academicYear->institution_name);
        // Sem nome de instituição não há unidades a comparar (lista vazia).
        $yearIds = $institution === '' ? [] : AcademicYear::query()->forHigherEducation()->whereNotNull('institution_name')->get(['id', 'institution_name'])
            ->filter(fn (AcademicYear $year): bool => $this->normalizer->nameKey($year->institution_name) === $institution)
            ->pluck('id')
            ->all();

        return SchoolClass::query()->whereIn('academic_year_id', $yearIds)->whereKeyNot($class->getKey());
    }

    /**
     * @param  array<int, mixed>  $classIds
     * @return list<Student>
     */
    private function studentsOf(array $classIds): array
    {
        if ($classIds === []) {
            return [];
        }

        $studentIds = Enrollment::query()->whereIn('class_id', $classIds)->distinct()->pluck('student_id')->all();

        return array_values(Student::query()->whereKey($studentIds)->with('identity')->get()->all());
    }

    /** @return array<string, mixed> */
    private function payload(ParsedStudentList $parsed, ClassificationResult $classification, bool $rolesConfirmed): array
    {
        $needsRoles = $parsed->requiresColumnConfirmation && ! $rolesConfirmed;

        return [
            'columns' => [
                'delimiter' => $parsed->delimiter->value,
                'has_header' => $parsed->hasHeader,
                'header_cells' => $parsed->headerCells,
                'count' => $parsed->columnCount,
                'roles' => array_map(static fn (ColumnRole $role): string => $role->value, $parsed->columnRoles),
                'requires_confirmation' => $needsRoles,
                'sample_rows' => array_map(static fn (ParsedStudentRow $row): array => $row->cells, array_slice($parsed->rows, 0, 5)),
            ],
            'rows' => array_map(static fn (ClassifiedRow $row): array => $row->toArray(), $classification->rows),
            'counts_by_category' => $classification->countsByCategory,
            'to_enroll_count' => $classification->toEnrollCount,
            'pending_decision_count' => $classification->pendingDecisionCount,
            'can_confirm' => ! $needsRoles && $parsed->rows !== [],
            'fingerprint' => $this->fingerprint($classification),
        ];
    }

    /**
     * O que o docente viu, resumido: linha, categoria, ação e ficha de cada
     * linha. Serve só para detetar que o estado mudou; não autoriza nada.
     */
    private function fingerprint(ClassificationResult $classification): string
    {
        $summary = array_map(static fn (ClassifiedRow $row): array => [
            $row->lineNumber, $row->name, $row->number, $row->category->value, $row->action->value, $row->match?->source, $row->match?->reference, $row->unambiguousAssociation, $row->sameRecordAsLine,
        ], $classification->rows);

        return hash('sha256', (string) json_encode($summary, JSON_UNESCAPED_UNICODE));
    }
}
