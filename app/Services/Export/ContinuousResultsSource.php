<?php

namespace App\Services\Export;

use App\Models\AcademicPeriod;
use App\Models\ClassificationScope;
use App\Models\DomainAppreciationDecision;
use App\Models\Enrollment;
use App\Models\ScaleLevel;
use App\Models\SchoolClass;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\ContinuousAssessment;
use App\Services\Assessment\CoverageExplanation;
use App\Services\Assessment\DomainAppreciationDecisions;
use Illuminate\Support\Collection;

/**
 * A AVALIAÇÃO CONTÍNUA ATÉ A UNIDADE QUE SE EXPORTA — a única fonte do que vai
 * para as colunas de domínio da grelha do Inovar.
 *
 * DECISÃO PERMANENTE DE 2026-12-21 (product-direction §3.10). O que se exporta
 * é a avaliação contínua formal até ao momento em causa, com o perfil e as
 * decisões do professor. Nunca a fotografia de um intervalo (a avaliação
 * intercalar guardada, a pauta de um período lida isoladamente) e nunca o
 * desempenho acumulado, que é uma leitura analítica.
 *
 * COMO SE LÊ. Para cada unidade formal do ano até à exportada (inclusive), o
 * resultado PRÓPRIO de cada domínio, tal como o motor o calcula para essa
 * unidade (`ClassResultsCalculator::forPeriod`). Esses resultados entram em
 * `ContinuousAssessment::forDomains`, que é onde vive a média ponderada pelos
 * pesos do perfil. Daqui sai a banda de cada domínio. Esta classe não faz conta
 * nenhuma:
 *
 *  - NUNCA UMA MÉDIA DE MÉDIAS ACUMULADAS. Cada unidade entra com o seu
 *    resultado próprio; reprocessar o acumulado contaria duas vezes o que já
 *    foi dito.
 *  - AS UNIDADES POSTERIORES NUNCA ENTRAM. Os pesos são os da configuração
 *    inteira do perfil, mas as unidades que vêm depois da exportada ficam sem
 *    resultado — e uma unidade ou um domínio sem resultado nunca conta como
 *    zero nem entra no denominador.
 *  - NA PRIMEIRA UNIDADE a banda é a da própria unidade: a exportação do 1.º
 *    período ou do 1.º semestre é exatamente a que sempre foi.
 *  - NUMA EXPORTAÇÃO INTERCALAR a unidade em curso entra com os resultados
 *    que já existem hoje. É a mesma leitura: a avaliação contínua à data.
 *
 * O AVISO DE COBERTURA vem da mesma leitura. Avisa-se quando alguma unidade que
 * entrou tem cobertura parcial nesse domínio, ou não tem resultado nenhum para
 * ele. As razões (instrumento, data, estado registado) são as que o motor
 * explica em cada unidade, juntas.
 *
 * ONDE O PROFESSOR DECIDIU, É A DECISÃO DELE QUE VAI PARA A ESCOLA. Uma decisão
 * de âmbito PERÍODO sobre o domínio, na unidade exportada, substitui a banda — e
 * só ela; a leitura do sistema fica onde estava (§3.3). A decisão final do ano
 * por domínio (âmbito acumulado, na última unidade) é um passo à parte e tem o
 * seu lugar em `accumulatedDecision()`.
 *
 * O CÓDIGO ESCRITO É O `inovar_code` DA BANDA, decidida ou calculada. Nunca o
 * `code` da escala nem o rótulo — ver InovarCodeResolver.
 */
class ContinuousResultsSource implements InovarExportSource
{
    public const READING = 'continuous_assessment';

    /** @var list<array{period_id: int, sequence: int, label: string}>|null */
    protected ?array $unitsCache = null;

    public function __construct(
        protected SchoolClass $class,
        protected AcademicPeriod $period,
        protected ClassResultsCalculator $calculator,
        protected CoverageExplanation $coverage,
        protected ContinuousAssessment $continuous,
        protected InovarCodeResolver $codes,
        protected ?DomainAppreciationDecisions $decisions = null,
    ) {}

    public function label(): string
    {
        return "Final do {$this->period->label}";
    }

    public function referenceLabel(): ?string
    {
        // A avaliação contínua à data de hoje não tem data de referência.
        return null;
    }

    public function reading(): array
    {
        return [
            'kind' => self::READING,
            'through_label' => (string) $this->period->label,
            'statement' => "As menções vêm da avaliação contínua até ao {$this->period->label}.",
            'units' => $this->units(),
        ];
    }

    public function cells(): array
    {
        $scale = $this->class->profileVersion?->scale()->with('levels')->first();

        $all = $this->formalUnits();
        $included = $all->filter(
            fn (AcademicPeriod $unit): bool => (int) $unit->sequence <= (int) $this->period->sequence,
        );

        // O que cada unidade que entra diz, por aluno e domínio. Uma passagem do
        // motor por unidade, reaproveitada para o valor e para a explicação do
        // aviso: o valor e a razão nunca podem ser lidos de cálculos diferentes.
        $formalByPeriodByDomain = [];
        $partial = [];
        $notes = [];

        foreach ($included as $unit) {
            $unitId = (int) $unit->getKey();
            $lines = $this->calculator->forPeriod($this->class, $unit);
            $notes[$unitId] = $this->coverage->forResults($lines);
            $formalByPeriodByDomain[$unitId] = [];

            foreach ($lines as $line) {
                $enrollmentId = (int) $line['enrollment']->getKey();

                foreach ($line['outcome']->domains as $domain) {
                    $formalByPeriodByDomain[$unitId][$domain->domainId][$enrollmentId] = $domain->normalizedValue;

                    if ($domain->coverageWarning) {
                        $partial[$unitId][$enrollmentId][$domain->domainId] = true;
                    }
                }
            }
        }

        // OS PESOS SÃO OS DA CONFIGURAÇÃO INTEIRA (`$all`); só os RESULTADOS
        // são cortados na unidade exportada — as posteriores não têm resultado
        // e, por isso, não pesam nem entram no denominador.
        $continuous = $this->continuous->forDomains($this->class, $all, $formalByPeriodByDomain);

        // UMA consulta para a turma inteira, e nunca uma por célula (§44).
        $decided = ($this->decisions ?? new DomainAppreciationDecisions)->for(
            array_values(Enrollment::query()->where('class_id', $this->class->getKey())->pluck('id')->map(fn ($id): int => (int) $id)->all()),
            (int) $this->period->getKey(),
            ClassificationScope::Period,
        );

        $cells = [];

        foreach ($continuous['students'] as $enrollmentId => $byDomain) {
            foreach ($byDomain as $domainId => $reading) {
                $levelId = $reading['level']['scale_level_id'] ?? null;
                $level = $levelId === null ? null : $scale?->levels->firstWhere('id', $levelId);

                $units = [];
                $warning = false;
                $elements = [];

                foreach ($included as $unit) {
                    $unitId = (int) $unit->getKey();
                    $counted = $this->hasResult($formalByPeriodByDomain, $unitId, (int) $domainId, (int) $enrollmentId);

                    if ($counted) {
                        $units[] = $unitId;
                    }

                    // Sem banda não há nada escrito: o aviso fica o do motor
                    // para a unidade exportada, como sempre foi. Com banda, a
                    // falta de resultado numa unidade que devia entrar também
                    // avisa — a média não a viu.
                    $unitPartial = (bool) ($partial[$unitId][$enrollmentId][$domainId] ?? false);

                    if ($unitPartial || ($level !== null && ! $counted)) {
                        $warning = true;
                    }

                    if ($unitPartial) {
                        foreach ($notes[$unitId][$enrollmentId]['domains'][$domainId]['absences'] ?? [] as $absence) {
                            $elements[] = $absence;
                        }
                    }
                }

                $cells[$enrollmentId][$domainId] = [
                    'band_label' => $level === null ? null : (string) $level->label,
                    'inovar_code' => $this->codes->forLevel($level),
                    'coverage_warning' => $warning,
                    'coverage_elements' => $elements,
                    'decided_by_teacher' => false,
                    'units' => $units,
                ];
            }
        }

        return $this->withDecisions($cells, $decided);
    }

    public function isExportable(): bool
    {
        return $this->codes->covers($this->class->profileVersion?->scale()->with('levels')->first());
    }

    public function missingBands(): array
    {
        return $this->codes->missingFrom($this->class->profileVersion?->scale()->with('levels')->first());
    }

    /**
     * A decisão do professor sobre o domínio, na unidade exportada, por cima da
     * banda calculada. A percentagem, a cobertura e a explicação continuam a ser
     * as da leitura.
     *
     * @param  array<int, array<int, array{band_label: string|null, inovar_code: string|null, coverage_warning: bool, coverage_elements: list<array<string, mixed>>, decided_by_teacher?: bool, units?: list<int>}>>  $cells
     * @param  array<int, array<int, DomainAppreciationDecision>>  $decided
     * @return array<int, array<int, array{band_label: string|null, inovar_code: string|null, coverage_warning: bool, coverage_elements: list<array<string, mixed>>, decided_by_teacher?: bool, units?: list<int>}>>
     */
    protected function withDecisions(array $cells, array $decided): array
    {
        foreach ($decided as $enrollmentId => $byDomain) {
            foreach ($byDomain as $domainId => $decision) {
                $level = $this->accumulatedDecision((int) $enrollmentId, (int) $domainId) ?? $decision->scaleLevel;

                $cells[$enrollmentId][$domainId] = [
                    'band_label' => (string) $level->label,
                    'inovar_code' => $this->codes->forLevel($level),
                    'coverage_warning' => (bool) ($cells[$enrollmentId][$domainId]['coverage_warning'] ?? false),
                    'coverage_elements' => $cells[$enrollmentId][$domainId]['coverage_elements'] ?? [],
                    'decided_by_teacher' => true,
                    'units' => $cells[$enrollmentId][$domainId]['units'] ?? [],
                ];
            }
        }

        return $cells;
    }

    /**
     * O LUGAR DA DECISÃO FINAL DO ANO POR DOMÍNIO, que ainda não é lida aqui.
     *
     * Na unidade que fecha o ano, a decisão de âmbito ACUMULADO sobre o domínio
     * (`DomainAppreciationDecision`, última unidade) passará a ser a que vai
     * para a escola. É o passo seguinte desta decisão e não faz parte desta
     * leitura: devolve sempre null, e o resto do método não muda quando passar a
     * devolver um nível.
     */
    protected function accumulatedDecision(int $enrollmentId, int $domainId): ?ScaleLevel
    {
        return null;
    }

    /**
     * @param  array<int, array<int, array<int, string|null>>>  $formal
     */
    protected function hasResult(array $formal, int $unitId, int $domainId, int $enrollmentId): bool
    {
        return ($formal[$unitId][$domainId][$enrollmentId] ?? null) !== null;
    }

    /**
     * As unidades formais do ano, por ordem.
     *
     * @return Collection<int, AcademicPeriod>
     */
    protected function formalUnits(): Collection
    {
        return AcademicPeriod::query()
            ->where('academic_year_id', $this->class->academic_year_id)
            ->orderBy('sequence')
            ->get();
    }

    /**
     * As unidades que entram nesta leitura — a exportada e as anteriores.
     *
     * @return list<array{period_id: int, sequence: int, label: string}>
     */
    protected function units(): array
    {
        return $this->unitsCache ??= array_values($this->formalUnits()
            ->filter(fn (AcademicPeriod $unit): bool => (int) $unit->sequence <= (int) $this->period->sequence)
            ->map(fn (AcademicPeriod $unit): array => [
                'period_id' => (int) $unit->getKey(),
                'sequence' => (int) $unit->sequence,
                'label' => (string) $unit->label,
            ])
            ->values()
            ->all());
    }
}
