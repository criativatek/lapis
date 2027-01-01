<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\Classes\StudentAlreadyEnrolled;
use App\Support\HigherEducation\ExperimentalStudentLimit;
use App\Support\Limits\LimitKey;
use App\Support\Limits\Limits;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Enrolls a new student into a class: creates the pseudonymous student record,
 * its separate encrypted identity, and the enrollment — in one transaction (§11.2).
 */
class StudentEnrollmentService
{
    public function __construct(
        protected CurrentOrganization $currentOrganization,
        protected Limits $limits,
        protected ExperimentalStudentLimit $experimentalLimit = new ExperimentalStudentLimit,
    ) {}

    /**
     * @param  array{name: string, class_number?: int|null, enrolled_on?: string|null, school_number?: string|null, birth_date?: string|null, photo_path?: string|null, import_note?: string|null, status?: string, status_reason?: string|null}  $data
     */
    public function enrollNew(SchoolClass $class, array $data): Enrollment
    {
        return DB::transaction(function () use ($class, $data): Enrollment {
            $status = $data['status'] ?? EnrollmentStatus::Active->value;

            // This always creates a brand-new Student, so the only question
            // is whether the enrolment it is born with is itself Active
            // (§Lote 3): a roster row can arrive already TransferredOut/Left
            // (EnrollmentSituation, a code the school's own file already
            // carried for a student appearing here for the first time), and
            // that student was never "active" for even one instant — nothing
            // to guard, nothing consumed.
            if ($status === EnrollmentStatus::Active->value) {
                // Row-locked BEFORE counting usage — and before ANY other read: in MySQL the
                // first plain read fixes the transaction's snapshot, and a count taken after
                // that would not see what a concurrent request had just written.
                $organization = $this->lockOrganization();

                if ($this->isHigherEducationUnit($class)) {
                    $this->experimentalLimit->assertRoom($class);
                } else {
                    $this->limits->assertCanIncreaseFor($organization, LimitKey::ActiveStudents);
                }
            }

            $student = Student::create(['pseudonym_code' => $this->uniquePseudonym()]);

            $student->identity()->create([
                'organization_id' => $this->currentOrganization->id(),
                'display_name' => $data['name'],
                'school_number' => $data['school_number'] ?? null,
                'birth_date' => $data['birth_date'] ?? null,
                'photo_path' => $data['photo_path'] ?? null,
            ]);

            $enrolledOn = $data['enrolled_on'] ?? $class->academicYear->starts_on->toDateString();

            // Late entry is a UI marker; the engine uses enrolled_on. We flag it
            // when the entry date is after the class's academic year began.
            $isLate = Carbon::parse($enrolledOn)->greaterThan($class->academicYear->starts_on);

            return $class->enrollments()->create([
                'student_id' => $student->id,
                'class_number' => $data['class_number'] ?? null,
                'enrolled_on' => $enrolledOn,
                'status' => $status,
                // Why, when the roster said so. Null for a plain enrolment.
                'status_reason' => $data['status_reason'] ?? null,
                'is_late_entry' => $isLate,
                'import_note' => $data['import_note'] ?? null,
            ]);
        });
    }

    /**
     * Inscreve numa turma (de apoio ou não) um aluno QUE JÁ EXISTE: um aluno tem uma
     * identidade única na organização, e quem o cria de novo duplica-o.
     *
     * NADA É CRIADO ALÉM DA INSCRIÇÃO. O Student, o pseudonym_code, a
     * identidade cifrada, o n.º de processo e a fotografia são os mesmos: a
     * fotografia aparece na turma de apoio porque pertence ao aluno, não à
     * inscrição. As inscrições noutras turmas ficam exatamente como estavam.
     *
     * O QUE O CHAMADOR JÁ GARANTIU: que este professor pode reutilizar este
     * aluno (ReusableStudents::findEverywhere() ou PossibleStudents::find()). O que se garante aqui, sob bloqueio da
     * turma, é que não fica duas vezes ativo na mesma turma.
     *
     * A QUOTA DE ALUNOS ATIVOS só é consultada se o aluno não estiver já ativo
     * noutra turma — a mesma pergunta que fillFromRoster() faz. Uma pessoa
     * numa turma normal e numa de apoio é um aluno, não dois.
     *
     * UM ESTADO QUE NÃO É «ATIVA» (uma linha de lista de turma já como «mudou
     * de turma», por exemplo) cria a inscrição nesse estado e não consome nada:
     * não há aqui um aluno que passe a contar.
     *
     * @throws StudentAlreadyEnrolled
     */
    public function enrollExisting(SchoolClass $class, Student $student, ?string $enrolledOn = null, ?string $status = null, ?string $statusReason = null): Enrollment
    {
        return DB::transaction(function () use ($class, $student, $enrolledOn, $status, $statusReason): Enrollment {
            $status ??= EnrollmentStatus::Active->value;

            // A organização primeiro e só depois a turma — a mesma ordem de quem reativa ou ativa uma
            // turma (`ClassService::reopening()`): sem bloqueios cruzados, e a contagem lê-se depois.
            $organization = $this->lockOrganization();

            SchoolClass::query()->whereKey($class->getKey())->lockForUpdate()->first();

            if ($class->activeEnrollments()->where('student_id', $student->getKey())->exists()) {
                throw StudentAlreadyEnrolled::inThisClass();
            }

            $enrolledOn ??= $class->academicYear->starts_on->toDateString();

            if ($class->enrollments()->where('student_id', $student->getKey())->whereDate('enrolled_on', $enrolledOn)->exists()) {
                throw StudentAlreadyEnrolled::onThisDate();
            }

            // Já conta se tem outra inscrição ativa OU um acompanhamento vigente
            // (E13, D3): um aluno é uma unidade, qualquer que seja o caminho.
            if ($status === EnrollmentStatus::Active->value && $this->isHigherEducationUnit($class)) {
                $this->experimentalLimit->assertRoom($class, (int) $student->getKey());
            } elseif ($status === EnrollmentStatus::Active->value) {
                if (! $this->limits->studentIsCounted($organization, (int) $student->getKey())) {
                    $this->limits->assertCanIncreaseFor($organization, LimitKey::ActiveStudents);
                }
            }

            return $class->enrollments()->create([
                'student_id' => $student->getKey(),
                'enrolled_on' => $enrolledOn,
                'status' => $status,
                'status_reason' => $statusReason,
                'is_late_entry' => Carbon::parse($enrolledOn)->greaterThan($class->academicYear->starts_on),
            ]);
        });
    }

    /**
     * A DATA DE ENTRADA DE UM ALUNO QUE JÁ EXISTE: hoje, e não o início do ano.
     * Um aluno que começa em dezembro não esteve lá em outubro: com a data de
     * setembro, os instrumentos e as aulas anteriores passariam a contar-lhe
     * (§11.4). Limitada ao ano letivo da turma, e corrigível depois em
     * «Corrigir dados», como qualquer outra inscrição.
     */
    public function entryDateFor(SchoolClass $class): string
    {
        $today = Carbon::now($this->currentOrganization->get()->timezone)->startOfDay();
        $year = $class->academicYear;

        return match (true) {
            $today->lessThan($year->starts_on) => $year->starts_on->toDateString(),
            $today->greaterThan($year->ends_on) => $year->ends_on->toDateString(),
            default => $today->toDateString(),
        };
    }

    /**
     * Corrects the basic data of a student already enrolled: the name (which
     * lives in the encrypted identity) and the number and entry date (which
     * live in the enrollment).
     *
     * Nothing is recreated. The Student row — and with it pseudonym_code, the
     * stable technical identity every result, instrument, record and
     * intervention hangs off — is never touched. A student who was imported
     * without an identity gets one created here, which is what turns
     * "(sem identidade)" into a real name (§11.2).
     *
     * @param  array{name: string, class_number?: int|null, enrolled_on?: string|null}  $data
     */
    public function updateExisting(Enrollment $enrollment, array $data): Enrollment
    {
        return DB::transaction(function () use ($enrollment, $data): Enrollment {
            $student = $enrollment->student;

            // Only display_name is editable here: school_number, birth_date and
            // photo_path belong to other flows and must survive this edit.
            if ($student->identity === null) {
                $student->identity()->create([
                    'organization_id' => $this->currentOrganization->id(),
                    'display_name' => $data['name'],
                ]);
                $student->unsetRelation('identity');
            } else {
                // The blind index follows display_name on save (StudentIdentity::booted).
                $student->identity->update(['display_name' => $data['name']]);
            }

            $enrolledOn = $data['enrolled_on'] ?? $enrollment->enrolled_on->toDateString();

            $enrollment->update([
                'class_number' => $data['class_number'] ?? null,
                'enrolled_on' => $enrolledOn,
                // Recomputed, never carried over: correcting the entry date has
                // to correct the late-entry marker with it.
                'is_late_entry' => Carbon::parse($enrolledOn)
                    ->greaterThan($enrollment->schoolClass->academicYear->starts_on),
            ]);

            return $enrollment;
        });
    }

    /**
     * Fills in what the roster knows and this student's record does not.
     *
     * FOR A RE-IMPORT of the same class: the student is already on the roll, so
     * nothing is created — the Student row, its pseudonym_code and every result
     * hanging off it stay exactly where they are. Only the fields the file
     * actually carries are written.
     *
     * IT NEVER ERASES. A cell the export left empty says nothing about the
     * student, and least of all that what a teacher typed in by hand should go:
     * an absent value leaves the stored one alone (§8). A present value wins,
     * because the school's own export is the better source for a school's own
     * data — and the match is by name within this class, which is unambiguous
     * or the row would have been marked a duplicate.
     *
     * @param  array{name?: string, class_number?: int|null, birth_date?: string|null, school_number?: string|null, import_note?: string|null, situation?: array{status: string, status_reason: ?string}}  $data
     */
    public function fillFromRoster(Enrollment $enrollment, array $data): Enrollment
    {
        return DB::transaction(function () use ($enrollment, $data): Enrollment {
            // The real "reactivation" path (§Lote 3): a re-import can flip an
            // existing enrolment's status back to Active (a student who had
            // left reappears on the school's own file). Guarded ONLY when
            // that is genuinely a NEW unit of usage — computed BEFORE the
            // update below is applied, and excluding this same enrolment
            // from the "already active elsewhere" check, so a student with
            // two enrolments in this organization who is already active via
            // the other one is never double-counted or wrongly blocked.
            $reactivatesStudent = isset($data['situation'])
                && $data['situation']['status'] === EnrollmentStatus::Active->value
                && $enrollment->status !== EnrollmentStatus::Active;

            if ($reactivatesStudent) {
                $this->assertRoomToReactivate($enrollment);
            }

            $student = $enrollment->student;

            $identityFields = array_filter([
                'display_name' => $data['name'] ?? null,
                'school_number' => $data['school_number'] ?? null,
                'birth_date' => $data['birth_date'] ?? null,
            ], fn ($value): bool => $value !== null && $value !== '');

            if ($student->identity === null) {
                $student->identity()->create([
                    'organization_id' => $this->currentOrganization->id(),
                    'display_name' => $data['name'] ?? '',
                    ...$identityFields,
                ]);
                $student->unsetRelation('identity');
            } elseif ($identityFields !== []) {
                $student->identity->update($identityFields);
            }

            $enrollmentFields = array_filter([
                'class_number' => $data['class_number'] ?? null,
                'import_note' => $data['import_note'] ?? null,
            ], fn ($value): bool => $value !== null && $value !== '');

            // THE ADMINISTRATIVE STATE, when the roll stated one.
            //
            // Written whole — status AND reason together — so a student who
            // goes from «mudou de turma» back to «matriculado» does not keep a
            // reason describing a departure that was undone. Absent from $data
            // when the roll's «SIT.» was empty or unknown, in which case
            // whatever the record already said stands (§5, §10, §11).
            if (isset($data['situation'])) {
                $enrollmentFields['status'] = $data['situation']['status'];
                $enrollmentFields['status_reason'] = $data['situation']['status_reason'];
            }

            // E09: an exceptional authorization to enter assessments was given for ONE
            // departure. A roll that moves the enrolment to another state ends it — a
            // student who comes back and leaves again must not still carry it.
            $stateMoves = isset($enrollmentFields['status']) && $enrollment->status->value !== $enrollmentFields['status'];

            if ($enrollmentFields !== []) {
                $enrollment->update($enrollmentFields);
            }

            if ($stateMoves && $enrollment->late_assessment_authorized_at !== null) {
                $enrollment->forceFill([
                    'late_assessment_authorized_at' => null,
                    'late_assessment_authorized_by' => null,
                    'late_assessment_reason' => null,
                ])->save();
            }

            return $enrollment;
        });
    }

    /**
     * The active-students limit check for turning a non-current enrolment back
     * into an active one — shared by the roster re-import and the express
     * reactivation (E09), so the plan limit is applied the same way to both.
     *
     * Must run inside a DB::transaction(): it row-locks the organization before
     * counting. Excludes this same enrolment from the «already active
     * elsewhere» check, so a student already active through another enrolment
     * is never double-counted or wrongly blocked.
     *
     * @throws ValidationException when the plan's limit is reached
     */
    public function assertRoomToReactivate(Enrollment $enrollment): void
    {
        // Primeiro o bloqueio: saber se a turma é do superior já é uma leitura.
        $organization = $this->lockOrganization();

        if ($this->isHigherEducationUnit($enrollment->schoolClass)) {
            $this->experimentalLimit->assertRoom($enrollment->schoolClass, (int) $enrollment->student_id);

            return;
        }

        // Já conta por outra inscrição ativa ou por um acompanhamento vigente
        // (E13, D3) — esta mesma inscrição não conta contra si própria.
        if (! $this->limits->studentIsCounted($organization, (int) $enrollment->student_id, exceptEnrollmentId: (int) $enrollment->getKey())) {
            $this->limits->assertCanIncreaseFor($organization, LimitKey::ActiveStudents);
        }
    }

    /**
     * Sets a student's N.º DE PROCESSO — the school's own identifier for them.
     *
     * Its own method, deliberately. updateExisting() corrects a name and a
     * number in the roll, and says in as many words that the school number must
     * survive that edit; folding this into it would make every name correction
     * a chance to wipe an identifier nobody was editing.
     *
     * ALWAYS A STRING, exactly as typed apart from the surrounding spaces. A
     * leading zero is part of somebody's identifier and not formatting to tidy
     * away, and plenty of schools use letters. An empty field is null — a
     * student who has no process number recorded is a real state, and the one
     * every hand-typed class starts in.
     *
     * A student who never had an identity gets one here, for the same reason
     * updateExisting() does: that is what turns «(sem identidade)» into a
     * record (§11.2).
     */
    public function setProcessNumber(Enrollment $enrollment, ?string $processNumber): Enrollment
    {
        return DB::transaction(function () use ($enrollment, $processNumber): Enrollment {
            $value = $processNumber === null || trim($processNumber) === '' ? null : trim($processNumber);
            $student = $enrollment->student;

            if ($student->identity === null) {
                $student->identity()->create([
                    'organization_id' => $this->currentOrganization->id(),
                    'display_name' => '',
                    'school_number' => $value,
                ]);
                $student->unsetRelation('identity');

                return $enrollment;
            }

            // Only this column. The name, the birth date and the photo belong
            // to other flows and are not this edit's business.
            $student->identity->update(['school_number' => $value]);

            return $enrollment;
        });
    }

    /**
     * O pseudónimo de um aluno novo na organização corrente. Público porque um
     * aluno criado diretamente num acompanhamento (E13) nasce com o mesmo código,
     * e dois sítios a gerar pseudónimos divergiriam.
     */
    public function newPseudonymCode(): string
    {
        return $this->uniquePseudonym();
    }

    protected function uniquePseudonym(): string
    {
        do {
            $code = 'ALU-'.Str::upper(Str::random(4));
        } while (Student::withoutGlobalScope('organization')
            ->where('organization_id', $this->currentOrganization->id())
            ->where('pseudonym_code', $code)
            ->exists());

        return $code;
    }

    private function lockOrganization(): Organization
    {
        return Organization::query()
            ->whereKey($this->currentOrganization->id())
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Uma unidade curricular do ensino superior: a inscrição não consome o limite de alunos
     * (decisão do responsável de 26/12, piloto). `Limits` aplica a mesma regra ao contar, e em troca
     * há o limite experimental próprio (`ExperimentalStudentLimit`): exclusão sempre; limite
     * próprio só na ativação autónoma.
     */
    private function isHigherEducationUnit(SchoolClass $class): bool
    {
        return (bool) $class->academicYear?->isHigherEducation();
    }
}
