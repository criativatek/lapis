<?php

namespace App\Services\Accompaniment;

use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\Enrollment;
use App\Models\Intervention;
use App\Models\InterventionSupportMeasure;
use App\Models\SchoolClass;
use App\Models\SupportMeasureCode;
use App\Models\SupportMeasureLevel;
use App\Models\SupportModality;
use App\Models\User;
use App\Rules\BelongsToCurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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
 *    ativo só ficam os acompanhamentos em vigor hoje — um agendado ou terminado nunca é «encontrado»
 *    por uma turma ou uma medida, para o filtro não revelar o que a linha esconde.
 *
 * NENHUMA REGRA NOVA. As medidas são as de AccompaniedMeasures (o leitor único da ficha, com a
 * mesma regra de alcance), «a rever» é `Intervention::scopeNeedingReview`, a modalidade é a do apoio
 * em vigor hoje (SupportStudentSlice), e os valores dos filtros são os dos enums que já existem.
 *
 * PARÂMETROS NO URL, validados aqui: um valor inválido — de outra organização, fora do vocabulário,
 * um array — é IGNORADO (a lista abre sem esse filtro, e a página diz quais estão aplicados). A
 * turma valida-se pela organização corrente (BelongsToCurrentOrganization), nunca por `exists:`.
 */
final class AccompanimentListFilters
{
    /** O único valor do filtro «Revisão»: as medidas cuja revisão chegou (scopeNeedingReview). */
    public const REVIEW_DUE = 'a-rever';

    /** Os filtros que leem dados dos acompanhamentos em curso: só na vista «Em curso». */
    public const CURRENT_ONLY = ['turma', 'ano', 'nivel', 'medida', 'modalidade', 'revisao'];

    public function __construct(
        protected AccompaniedMeasures $measures,
        protected SupportStudentSlice $supports,
    ) {}

    /**
     * As turmas (e os seus anos de escolaridade) dos alunos que o próprio acompanha HOJE — as
     * mesmas que a lista já mostra nessas linhas. Nunca as de um acompanhamento agendado ou
     * terminado.
     *
     * @return Collection<int, SchoolClass>
     */
    public function classesOfCurrent(User $user, CarbonImmutable $today): Collection
    {
        return SchoolClass::query()
            ->inSchool()
            ->whereIn('classes.id', Enrollment::query()
                ->inSchool()
                ->whereIn('student_id', $this->currentStudentIds($user, $today))
                ->select('class_id'))
            ->with('academicYear')
            ->get();
    }

    /**
     * @param  Collection<int, SchoolClass>  $classes
     * @return array{classes: list<array{value: string, label: string}>, grade_levels: list<array{value: string, label: string}>, responsibilities: list<array{value: string, label: string}>, levels: list<array{value: string, label: string}>, measures: list<array{value: string, label: string}>, modalities: list<array{value: string, label: string}>}
     */
    public function options(Collection $classes): array
    {
        $sorted = $classes
            ->sortBy([
                fn (SchoolClass $a, SchoolClass $b): int => strcmp((string) $b->academicYear->starts_on, (string) $a->academicYear->starts_on),
                fn (SchoolClass $a, SchoolClass $b): int => strnatcasecmp($a->label, $b->label),
            ])
            ->values();

        $gradeLevels = $classes
            ->pluck('grade_level')
            ->filter(fn ($value): bool => is_string($value) && trim($value) !== '')
            ->unique()
            ->sort(fn (string $a, string $b): int => strnatcasecmp($a, $b))
            ->values();

        return [
            'classes' => array_values($sorted->map(fn (SchoolClass $class): array => [
                'value' => $class->ulid,
                'label' => $class->label.' · '.$class->academicYear->label,
            ])->all()),
            'grade_levels' => array_values($gradeLevels->map(fn (string $level): array => ['value' => $level, 'label' => $level])->all()),
            'responsibilities' => AccompanimentResponsibility::options(),
            'levels' => array_map(fn (SupportMeasureLevel $level): array => ['value' => $level->value, 'label' => $level->label()], SupportMeasureLevel::cases()),
            'measures' => array_map(fn (SupportMeasureCode $code): array => ['value' => $code->value, 'label' => $code->label()], SupportMeasureCode::cases()),
            'modalities' => SupportModality::options(),
        ];
    }

    /**
     * Os filtros pedidos, validados; os inválidos ficam a null. Na vista «Terminados» só conta
     * a responsabilidade.
     *
     * @param  array<string, mixed>  $query  os parâmetros do URL
     * @param  Collection<int, SchoolClass>  $classes  as turmas que o filtro «Ano» pode ler
     * @return array{turma: string|null, ano: string|null, responsabilidade: string|null, nivel: string|null, medida: string|null, modalidade: string|null, revisao: string|null}
     */
    public function parse(array $query, string $state, Collection $classes): array
    {
        $gradeLevels = $classes->pluck('grade_level')->filter(fn ($value): bool => is_string($value) && $value !== '')->unique()->values()->all();

        // A turma: só as da escola (como as linhas da lista), e sempre na organização corrente.
        $validator = Validator::make($query, [
            'turma' => ['nullable', 'string', 'max:26', new BelongsToCurrentOrganization(SchoolClass::class, 'ulid', fn ($classQuery) => $classQuery->inSchool())],
            'ano' => ['nullable', 'string', 'max:40', Rule::in($gradeLevels)],
            'responsabilidade' => ['nullable', 'string', Rule::enum(AccompanimentResponsibility::class)],
            'nivel' => ['nullable', 'string', Rule::enum(SupportMeasureLevel::class)],
            'medida' => ['nullable', 'string', Rule::enum(SupportMeasureCode::class)],
            'modalidade' => ['nullable', 'string', Rule::enum(SupportModality::class)],
            'revisao' => ['nullable', 'string', Rule::in([self::REVIEW_DUE])],
        ]);

        $valid = $validator->valid();
        $filters = [];

        foreach (['turma', 'ano', 'responsabilidade', 'nivel', 'medida', 'modalidade', 'revisao'] as $key) {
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
    public function apply(Builder $query, array $filters, User $user, CarbonImmutable $today): void
    {
        if ($filters['responsabilidade'] !== null) {
            $query->holdingResponsibility($filters['responsabilidade']);
        }

        if (! $this->narrowsCurrent($filters)) {
            return;
        }

        $query->current($today)->whereIn('student_id', $this->matchingStudents($filters, $user, $today));
    }

    /**
     * Dos alunos que o próprio acompanha hoje, os que cumprem TODOS os filtros pedidos.
     *
     * @param  array<string, string|null>  $filters
     * @return list<int>
     */
    private function matchingStudents(array $filters, User $user, CarbonImmutable $today): array
    {
        $ids = $this->currentStudentIds($user, $today);

        if ($ids !== [] && ($filters['turma'] !== null || $filters['ano'] !== null)) {
            $ids = array_values(Enrollment::query()
                ->inSchool()
                ->whereIn('student_id', $ids)
                ->whereIn('class_id', SchoolClass::query()
                    ->inSchool()
                    ->when($filters['turma'] !== null, fn (Builder $classes) => $classes->where('ulid', $filters['turma']))
                    ->when($filters['ano'] !== null, fn (Builder $classes) => $classes->where('grade_level', $filters['ano']))
                    ->select('classes.id'))
                ->pluck('student_id')
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->all());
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

    /**
     * @return list<int>
     */
    private function currentStudentIds(User $user, CarbonImmutable $today): array
    {
        return array_values(Accompaniment::query()
            ->current($today)
            ->forProfessional($user)
            ->pluck('student_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->all());
    }
}
