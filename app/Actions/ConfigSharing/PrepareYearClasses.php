<?php

declare(strict_types=1);

namespace App\Actions\ConfigSharing;

use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\SchoolClass;
use App\Models\User;
use App\Rules\AcademicYearAcceptsNewClasses;
use App\Services\Audit\AuditLog;
use App\Services\ClassService;
use App\Support\Usage\UsageEventType;
use App\Support\Usage\UsageRecorder;
use Illuminate\Support\Facades\DB;

/**
 * «Preparar o ano letivo», bloco das turmas: cria, no ano de destino, turmas EM
 * PREPARAÇÃO a partir de turmas do próprio professor noutros anos — disciplina,
 * ano de escolaridade (sugerido: o seguinte, editável) e designação. SEM
 * alunos: nada de inscrições, classificações, pontuações, registos, medidas,
 * comentários nem horário. A turma nasce pelo caminho único da criação
 * (`ClassService`, que aplica o limite do plano e regista o titular).
 *
 * Identidade de uma turma (a de `ClassRequest`): organização, ano letivo,
 * disciplina e designação. Uma escolha que repita uma turma já existente no
 * destino, ou outra do mesmo pedido, recusa o conjunto inteiro, como os perfis.
 *
 * Perfil: a turma só nasce associada a um perfil do PRÓPRIO ano de destino, e só
 * se a escolha for inequívoca (um único perfil disponível dessa disciplina que
 * cubra o ano de escolaridade); nunca a um perfil do ano anterior.
 */
final class PrepareYearClasses
{
    public function __construct(
        private readonly ClassService $classes,
        private readonly AuditLog $audit,
        private readonly UsageRecorder $usage,
    ) {}

    /**
     * «7.º» passa a «8.º». Só um ano de escolaridade numérico (1 a 11) avança;
     * qualquer outro valor (ou o último ano) fica em branco para a pessoa escolher.
     */
    public static function suggestGradeLevel(?string $gradeLevel): ?string
    {
        if ($gradeLevel === null || preg_match('/^\s*(\d{1,2})\s*\.?\s*[ºo]?\s*$/u', $gradeLevel, $matches) !== 1) {
            return null;
        }

        $next = (int) $matches[1] + 1;

        return $next >= 2 && $next <= 12 ? $next.'.º' : null;
    }

    /**
     * @return list<array{class: SchoolClass, suggested_grade_level: string|null, exists: bool}>
     */
    public function candidates(AcademicYear $target, User $user): array
    {
        $sources = SchoolClass::query()
            ->inSchool()
            ->where('academic_year_id', '!=', $target->id)
            ->whereHas('teachers', fn ($query) => $query->whereKey($user->getKey())->where('class_teachers.role', '!=', 'observer'))
            ->with(['subject', 'academicYear'])
            ->get()
            ->sortBy([
                fn (SchoolClass $a, SchoolClass $b): int => $b->academicYear->starts_on <=> $a->academicYear->starts_on,
                fn (SchoolClass $a, SchoolClass $b): int => strcmp($a->subject->name, $b->subject->name),
                fn (SchoolClass $a, SchoolClass $b): int => strcmp($a->label, $b->label),
            ]);

        $inTarget = SchoolClass::query()->where('academic_year_id', $target->id)->get(['subject_id', 'label'])
            ->map(fn (SchoolClass $class): string => $this->identity($class->subject_id, $class->label))
            ->all();

        $candidates = [];

        foreach ($sources as $class) {
            $candidates[] = [
                'class' => $class,
                'suggested_grade_level' => self::suggestGradeLevel($class->grade_level),
                'exists' => in_array($this->identity($class->subject_id, $class->label), $inTarget, true),
            ];
        }

        return $candidates;
    }

    /**
     * @param  list<array{source: string, label: string, grade_level?: string|null}>  $rows
     * @return int quantas turmas foram criadas
     */
    public function handle(AcademicYear $target, array $rows, User $actor): int
    {
        // Defesa em profundidade: o controlador já recusa, mas nenhuma turma nova nasce num ano fechado.
        if (($refusal = AcademicYearAcceptsNewClasses::refusalFor($target)) !== null) {
            throw new PrepareYearConflictException('classes', $refusal);
        }

        return DB::transaction(function () use ($target, $rows, $actor): int {
            $created = 0;
            $seen = [];

            foreach ($rows as $row) {
                $source = SchoolClass::query()
                    ->inSchool()
                    ->where('academic_year_id', '!=', $target->id)
                    ->whereHas('teachers', fn ($query) => $query->whereKey($actor->getKey())->where('class_teachers.role', '!=', 'observer'))
                    ->where('ulid', $row['source'])
                    ->firstOrFail();

                $label = trim($row['label']);
                $gradeLevel = isset($row['grade_level']) && trim($row['grade_level']) !== '' ? trim($row['grade_level']) : null;
                $identity = $this->identity($source->subject_id, $label);

                $alreadyThere = SchoolClass::query()
                    ->where('academic_year_id', $target->id)
                    ->where('subject_id', $source->subject_id)
                    ->where('label', $label)
                    ->exists();

                if ($alreadyThere || in_array($identity, $seen, true)) {
                    throw new PrepareYearConflictException('classes', __('Já existe, ou foi escolhida duas vezes, uma turma «:label» desta disciplina neste ano letivo.', ['label' => $label]));
                }

                $seen[] = $identity;

                $class = $this->classes->create([
                    'label' => $label,
                    'academic_year_id' => $target->id,
                    'subject_id' => $source->subject_id,
                    'grade_level' => $gradeLevel,
                    'is_support_class' => $source->is_support_class,
                    'assessment_profile_version_id' => $this->unambiguousVersionId($target, $source->subject_id, $gradeLevel),
                    'status' => 'preparation',
                ], $actor);

                $this->audit->record(
                    'class.created',
                    $class,
                    $actor,
                    "Turma {$class->label} criada.",
                    ['class_id' => $class->id, 'prepared_year' => true, 'source_class_id' => $source->id, 'profile_attached' => $class->assessment_profile_version_id !== null],
                );

                $this->usage->action(UsageEventType::ClassCreated, $class);

                $created++;
            }

            return $created;
        });
    }

    /**
     * A versão disponível do único perfil do ano de destino para esta disciplina
     * e este ano de escolaridade; nulo se não houver, se houver mais de um ou se
     * o ano de escolaridade estiver em branco.
     */
    private function unambiguousVersionId(AcademicYear $target, int $subjectId, ?string $gradeLevel): ?int
    {
        if ($gradeLevel === null) {
            return null;
        }

        $profiles = AssessmentProfile::query()
            ->suggestible()
            ->where('academic_year_id', $target->id)
            ->where('subject_id', $subjectId)
            ->whereHas('gradeLevels', fn ($query) => $query->where('grade_level', $gradeLevel))
            ->with('currentVersion.profile')
            ->limit(2)
            ->get();

        if ($profiles->count() !== 1) {
            return null;
        }

        $version = $profiles->first()?->currentVersion;

        return $version !== null && $version->assignmentRefusal() === null ? $version->id : null;
    }

    private function identity(int $subjectId, string $label): string
    {
        return $subjectId.'|'.mb_strtolower(trim($label));
    }
}
