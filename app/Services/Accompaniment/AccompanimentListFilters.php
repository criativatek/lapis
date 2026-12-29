<?php

namespace App\Services\Accompaniment;

use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\Intervention;
use App\Models\InterventionSupportMeasure;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Models\SupportModality;
use App\Models\User;
use App\Rules\BelongsToCurrentOrganizationSchoolClass;
use App\Support\Interventions\LegalFrameworkResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * OS FILTROS DA LISTA «ALUNOS ACOMPANHADOS» (EE03). Só ESTREITAM a lista própria de quem lê
 * (`Accompaniment::forProfessional`): nenhum filtro alarga quem aparece, e nenhum lê um dado
 * que a lista, a ficha ou o horário do aluno não mostrem já a quem acompanha.
 *
 * Dois grupos:
 *  - «Responsabilidade» é do próprio acompanhamento, e serve as duas vistas (em curso e terminados);
 *  - turma, ano de escolaridade, medidas, modalidade de apoio e revisão leem o que a lista só mostra
 *    dos acompanhamentos EM CURSO (as turmas, o próximo apoio) e o que a ficha só mostra a quem
 *    acompanha HOJE (as medidas). Por isso só se aplicam à vista «Em curso», e com qualquer um deles
 *    ativo só ficam os acompanhamentos em vigor hoje — um por começar ou terminado nunca é
 *    «encontrado» por uma turma ou uma medida, para o filtro não revelar o que a linha esconde.
 *
 * TURMA E ANO SÃO OS DE AGORA: só as inscrições ATIVAS do aluno, e destas as do ano letivo em curso
 * (ou, se o aluno não tiver nenhuma no ano em curso, as do ano letivo mais recente em que está
 * inscrito). Um aluno transferido do 7.º A para o 8.º B é do 8.º B; o 7.º do ano passado não conta.
 *
 * NENHUMA REGRA NOVA. As medidas são as de AccompaniedMeasures (o leitor único da ficha, com a
 * mesma regra de alcance), «a rever» é `Intervention::scopeNeedingReview`, a modalidade é a do apoio
 * em vigor hoje (SupportStudentSlice), e os valores dos filtros são os dos enums que já existem. As
 * medidas mostram-se agrupadas pelo nível e com a designação que o enquadramento legal em vigor
 * hoje lhes dá (`levelFor`, `measureLabel`).
 *
 * PARÂMETROS NO URL, validados aqui: um valor inválido — de outra organização, fora das opções, fora
 * do vocabulário, um array — é IGNORADO (a lista abre sem esse filtro, e a página diz quais estão
 * aplicados). A turma valida-se na organização corrente e só entre as da escola
 * (BelongsToCurrentOrganizationSchoolClass), nunca por `exists:`, e tem de estar entre as opções.
 */
final class AccompanimentListFilters
{
    /** O único valor do filtro «Revisão»: as medidas cuja revisão chegou (scopeNeedingReview). */
    public const REVIEW_DUE = 'a-rever';

    /** Os filtros que leem dados dos acompanhamentos em curso: só na vista «Em curso». */
    public const CURRENT_ONLY = ['turma', 'ano', 'nivel', 'medida', 'modalidade', 'revisao'];

    /** @var list<string> */
    private const KEYS = ['turma', 'ano', 'responsabilidade', 'nivel', 'medida', 'modalidade', 'revisao'];

    public function __construct(
        protected AccompaniedMeasures $measures,
        protected SupportStudentSlice $supports,
        protected LegalFrameworkResolver $frameworks,
    ) {}

    /**
     * O que os filtros precisam de saber, lido UMA vez por pedido: os alunos que o próprio
     * acompanha hoje e as turmas de agora de cada um (ver a regra no cabeçalho).
     */
    public function context(User $user, CarbonImmutable $today): AccompanimentListContext
    {
        $studentIds = array_values(Accompaniment::query()
            ->current($today)
            ->forProfessional($user)
            ->pluck('student_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->all());

        if ($studentIds === []) {
            return new AccompanimentListContext([], [], collect());
        }

        $day = $today->toDateString();
        $enrollments = Enrollment::query()
            ->inSchool()
            ->whereIn('student_id', $studentIds)
            ->where('status', EnrollmentStatus::Active)
            ->with('schoolClass.academicYear')
            ->get();

        $classesByStudent = [];
        $classes = [];

        foreach ($enrollments->groupBy('student_id') as $studentId => $ownEnrollments) {
            $inForce = $ownEnrollments->filter(fn (Enrollment $enrollment): bool => $enrollment->schoolClass->academicYear->starts_on->toDateString() <= $day
                && $enrollment->schoolClass->academicYear->ends_on->toDateString() >= $day);

            if ($inForce->isEmpty()) {
                $latest = $ownEnrollments->max(fn (Enrollment $enrollment): string => $enrollment->schoolClass->academicYear->starts_on->toDateString());
                $inForce = $ownEnrollments->filter(fn (Enrollment $enrollment): bool => $enrollment->schoolClass->academicYear->starts_on->toDateString() === $latest);
            }

            foreach ($inForce as $enrollment) {
                $classesByStudent[(int) $studentId][] = (int) $enrollment->class_id;
                $classes[(int) $enrollment->class_id] = $enrollment->schoolClass;
            }
        }

        return new AccompanimentListContext($studentIds, $classesByStudent, collect(array_values($classes)));
    }

    /**
     * @return array{classes: list<array{value: string, label: string}>, grade_levels: list<array{value: string, label: string}>, responsibilities: list<array{value: string, label: string}>, measure_groups: list<array{level: string|null, label: string, any_label: string|null, options: list<array{value: string, label: string}>}>, modalities: list<array{value: string, label: string}>}
     */
    public function options(AccompanimentListContext $context, Organization $organization, CarbonImmutable $today): array
    {
        $sorted = $context->classes
            ->sortBy([
                fn (SchoolClass $a, SchoolClass $b): int => strcmp($b->academicYear->starts_on->toDateString(), $a->academicYear->starts_on->toDateString()),
                fn (SchoolClass $a, SchoolClass $b): int => strnatcasecmp($a->label, $b->label),
            ]);

        return [
            'classes' => array_values($sorted->map(fn (SchoolClass $class): array => [
                'value' => $class->ulid,
                'label' => $class->label.' · '.$class->academicYear->label,
            ])->all()),
            'grade_levels' => array_map(fn (string $level): array => ['value' => $level, 'label' => $level], $context->gradeLevels()),
            'responsibilities' => AccompanimentResponsibility::options(),
            'measure_groups' => $this->measureGroups($organization, $today),
            'modalities' => SupportModality::options(),
        ];
    }

    /**
     * As medidas do catálogo agrupadas pelo nível em que o enquadramento legal em vigor hoje as põe,
     * com a designação que esse enquadramento lhes dá — a mesma leitura da ficha. Uma medida que a
     * redação de hoje não nomeia (de uma redação anterior) fica num grupo à parte, com o nome do
     * catálogo: continua a poder procurar-se nos registos antigos.
     *
     * @return list<array{level: string|null, label: string, any_label: string|null, options: list<array{value: string, label: string}>}>
     */
    private function measureGroups(Organization $organization, CarbonImmutable $today): array
    {
        $framework = $this->frameworks->for($organization, $today);
        $byLevel = [];
        $unnamed = [];

        foreach (SupportMeasureCode::cases() as $code) {
            $level = $framework->levelFor($code);

            if ($level === null) {
                $unnamed[] = ['value' => $code->value, 'label' => $code->label()];

                continue;
            }

            $byLevel[$level->value][] = ['value' => $code->value, 'label' => $framework->measureLabel($code)];
        }

        $groups = [];

        foreach (SupportMeasureLevel::cases() as $level) {
            $groups[] = [
                'level' => $level->value,
                'label' => $level->label(),
                'any_label' => match ($level) {
                    SupportMeasureLevel::Universal => 'Qualquer medida universal',
                    SupportMeasureLevel::Selective => 'Qualquer medida seletiva',
                    SupportMeasureLevel::Additional => 'Qualquer medida adicional',
                },
                'options' => $byLevel[$level->value] ?? [],
            ];
        }

        if ($unnamed !== []) {
            $groups[] = ['level' => null, 'label' => 'Designações de redações anteriores', 'any_label' => null, 'options' => $unnamed];
        }

        return $groups;
    }

    /**
     * Os filtros pedidos, validados; os inválidos ficam a null. Na vista «Terminados» só conta
     * a responsabilidade.
     *
     * @param  array<string, mixed>  $query  os parâmetros do URL
     * @return array{turma: string|null, ano: string|null, responsabilidade: string|null, nivel: string|null, medida: string|null, modalidade: string|null, revisao: string|null}
     */
    public function parse(array $query, string $state, AccompanimentListContext $context): array
    {
        $validator = Validator::make($query, [
            'turma' => ['nullable', 'string', 'max:26', new BelongsToCurrentOrganizationSchoolClass('ulid'), Rule::in($context->classes->pluck('ulid')->all())],
            'ano' => ['nullable', 'string', 'max:40', Rule::in($context->gradeLevels())],
            'responsabilidade' => ['nullable', 'string', Rule::enum(AccompanimentResponsibility::class)],
            'nivel' => ['nullable', 'string', Rule::enum(SupportMeasureLevel::class)],
            'medida' => ['nullable', 'string', Rule::enum(SupportMeasureCode::class)],
            'modalidade' => ['nullable', 'string', Rule::enum(SupportModality::class)],
            'revisao' => ['nullable', 'string', Rule::in([self::REVIEW_DUE])],
        ]);

        $valid = $validator->valid();
        $filters = [];

        foreach (self::KEYS as $key) {
            $value = $valid[$key] ?? null;
            $filters[$key] = is_string($value) && $value !== '' ? $value : null;
        }

        if ($state !== 'vigentes') {
            foreach (self::CURRENT_ONLY as $key) {
                $filters[$key] = null;
            }
        }

        return $filters;
    }

    /**
     * @param  array<string, string|null>  $filters
     */
    public function narrowsCurrent(array $filters): bool
    {
        foreach (self::CURRENT_ONLY as $key) {
            if (($filters[$key] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Aplica os filtros à consulta da lista própria.
     *
     * @param  Builder<Accompaniment>  $query
     * @param  array<string, string|null>  $filters
     */
    public function apply(Builder $query, array $filters, AccompanimentListContext $context, User $user, CarbonImmutable $today): void
    {
        if ($filters['responsabilidade'] !== null) {
            $query->holdingResponsibility($filters['responsabilidade']);
        }

        if (! $this->narrowsCurrent($filters)) {
            return;
        }

        $query->current($today)->whereIn('student_id', $this->matchingStudents($filters, $context, $user, $today));
    }

    /**
     * Dos alunos que o próprio acompanha hoje, os que cumprem TODOS os filtros pedidos.
     *
     * @param  array<string, string|null>  $filters
     * @return list<int>
     */
    private function matchingStudents(array $filters, AccompanimentListContext $context, User $user, CarbonImmutable $today): array
    {
        $ids = $context->studentIds;

        if ($ids !== [] && ($filters['turma'] !== null || $filters['ano'] !== null)) {
            $wanted = $context->classes
                ->filter(fn (SchoolClass $class): bool => ($filters['turma'] === null || $class->ulid === $filters['turma'])
                    && ($filters['ano'] === null || $class->grade_level === $filters['ano']))
                ->map(fn (SchoolClass $class): int => (int) $class->getKey())
                ->all();

            $ids = array_values(array_filter($ids, fn (int $id): bool => array_intersect($context->classesByStudent[$id] ?? [], $wanted) !== []));
        }

        if ($ids !== [] && $filters['modalidade'] !== null) {
            $ids = $this->supports->studentsWithModality($ids, SupportModality::from($filters['modalidade']), $today);
        }

        if ($ids !== [] && ($filters['nivel'] !== null || $filters['medida'] !== null)) {
            $level = $filters['nivel'] !== null ? SupportMeasureLevel::from($filters['nivel']) : null;
            $code = $filters['medida'] !== null ? SupportMeasureCode::from($filters['medida']) : null;
            $reaching = $this->measures->interventionsReaching($ids, $user, $today);

            $ids = array_values(array_filter($ids, function (int $id) use ($reaching, $level, $code): bool {
                foreach ($reaching[$id] ?? [] as $intervention) {
                    if ($this->hasMeasure($intervention, $level, $code)) {
                        return true;
                    }
                }

                return false;
            }));
        }

        if ($ids !== [] && $filters['revisao'] === self::REVIEW_DUE) {
            $due = $this->measures->interventionsReaching($ids, $user, $today, needingReview: true);
            $ids = array_values(array_filter($ids, fn (int $id): bool => ($due[$id] ?? []) !== []));
        }

        return $ids;
    }

    /**
     * A medida nomeia, numa mesma designação, o nível e o código pedidos (os dois, quando os dois
     * foram pedidos) — pela coluna da medida ou pelas linhas das várias medidas, como a ficha as lê
     * (MeasureDesignations). O nível é o ESTAMPADO com a medida, nunca recalculado.
     */
    private function hasMeasure(Intervention $intervention, ?SupportMeasureLevel $level, ?SupportMeasureCode $code): bool
    {
        $pairs = [];

        if ($intervention->support_measure_code !== null) {
            $pairs[] = [$intervention->support_measure_level, $intervention->support_measure_code];
        }

        foreach ($intervention->supportMeasures as $measure) {
            /** @var InterventionSupportMeasure $measure */
            $pairs[] = [$measure->support_measure_level, $measure->support_measure_code];
        }

        foreach ($pairs as [$pairLevel, $pairCode]) {
            if (($level === null || $pairLevel === $level) && ($code === null || $pairCode === $code)) {
                return true;
            }
        }

        return false;
    }
}
