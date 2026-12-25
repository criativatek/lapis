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
use App\Services\Assessment\FullAbsence;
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
 * só ela; a leitura do sistema fica onde estava (§3.3). Na unidade que FECHA O
 * ANO, a decisão final por domínio (âmbito acumulado, nessa última unidade,
 * tomada na leitura anual do Quadro Síntese) é a que conclui a avaliação
 * contínua e tem precedência sobre a de período. Nas outras unidades uma
 * decisão acumulada não conta: é uma conclusão do ano, não do momento.
 *
 * NUNCA SE MISTURA. A banda e a decisão que a substitui vêm da mesma leitura
 * (`ContinuousAssessment::forDomains`), que é quem lê as decisões acumuladas.
 *
 * UMA UNIDADE EM QUE O ALUNO AINDA NÃO ESTAVA MATRICULADO (entrada tardia) não
 * é uma lacuna: não avisa, e nunca conta como zero.
 *
 * O CÓDIGO ESCRITO É O `inovar_code` DA BANDA, decidida ou calculada. Nunca o
 * `code` da escala nem o rótulo — ver InovarCodeResolver.
 */
class ContinuousResultsSource implements InovarExportSource
{
    public const READING = 'continuous_assessment';

    public const DECISION_FINAL_YEAR = 'final_year';

    public const DECISION_PERIOD = 'period';

    /** @var list<array{period_id: int, sequence: int, label: string}>|null */
    protected ?array $unitsCache = null;

    /**
     * A decisão final do ano por domínio, tal como a leitura contínua a trouxe:
     * matrícula => domínio => id do nível. Só se preenche na unidade que fecha o
     * ano.
     *
     * @var array<int, array<int, int>>
     */
    protected array $finalDecisions = [];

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
        $statement = "As menções vêm da avaliação contínua até ao {$this->period->label}";
        $final = $this->formalUnits()->last();
        $statement .= $final !== null && (int) $final->getKey() === (int) $this->period->getKey()
            ? ', com as decisões finais por domínio do professor.'
            : '.';

        return [
            'kind' => self::READING,
            'through_label' => (string) $this->period->label,
            'statement' => $statement,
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
        /** @var array<int, array<int, array<int, string>>> $absentByUnit D-6: unidade => aluno => domínio => estado */
        $absentByUnit = [];

        foreach ($included as $unit) {
            $unitId = (int) $unit->getKey();
            $lines = $this->calculator->forPeriod($this->class, $unit);
            $notes[$unitId] = $this->coverage->forResults($lines);
            $formalByPeriodByDomain[$unitId] = [];

            foreach ($lines as $line) {
                $enrollmentId = (int) $line['enrollment']->getKey();

                foreach ($line['full_absence']['domains'] as $absentDomainId => $absentState) {
                    $absentByUnit[$unitId][$enrollmentId][(int) $absentDomainId] = $absentState;
                }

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

        // A decisão final do ano só vale na unidade que fecha o ano — a última
        // do ano, a mesma que `FormalProposalBasis::isFinalUnit` reconhece. A
        // leitura é a de `forDomains`: o que a proposta e a decisão dizem nunca
        // vem de duas consultas diferentes.
        $this->finalDecisions = [];

        if ($all->isNotEmpty() && (int) $all->last()->getKey() === (int) $this->period->getKey()) {
            foreach ($continuous['students'] as $enrollmentId => $byDomain) {
                foreach ($byDomain as $domainId => $reading) {
                    $finalId = $reading['decision']['final']['scale_level_id'] ?? null;

                    if ($finalId !== null) {
                        $this->finalDecisions[(int) $enrollmentId][(int) $domainId] = (int) $finalId;
                    }
                }
            }
        }

        $enrollments = Enrollment::query()->where('class_id', $this->class->getKey())->get(['id', 'enrolled_on', 'left_on'])->keyBy('id');

        // UMA decisão final sobre um aluno/domínio SEM nenhum resultado formal
        // não aparece na leitura contínua, mas é do professor e não se perde:
        // uma consulta para a turma, só na unidade que fecha o ano.
        if ($all->isNotEmpty() && (int) $all->last()->getKey() === (int) $this->period->getKey()) {
            $final = ($this->decisions ?? new DomainAppreciationDecisions)->for(
                array_values($enrollments->keys()->map(fn ($id): int => (int) $id)->all()),
                (int) $this->period->getKey(),
                ClassificationScope::Accumulated,
            );

            foreach ($final as $enrollmentId => $byDomain) {
                foreach ($byDomain as $domainId => $decision) {
                    $this->finalDecisions[(int) $enrollmentId][(int) $domainId] ??= (int) $decision->scale_level_id;
                }
            }
        }

        // UMA consulta para a turma inteira, e nunca uma por célula (§44).
        $decided = ($this->decisions ?? new DomainAppreciationDecisions)->for(
            array_values($enrollments->keys()->map(fn ($id): int => (int) $id)->all()),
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
                // D-6: faltou a tudo no domínio em todas as unidades com resultado ou falta (e em pelo menos uma).
                $fullAbsence = null;
                $presentElsewhere = false;

                foreach ($included as $unit) {
                    $unitId = (int) $unit->getKey();

                    // Ainda não estava na turma nesta unidade (ou já saíra):
                    // não há lacuna a avisar — e também não há zero.
                    if (! $this->wasEnrolledIn($enrollments->get($enrollmentId), $unit)) {
                        continue;
                    }

                    $counted = $this->hasResult($formalByPeriodByDomain, $unitId, (int) $domainId, (int) $enrollmentId);
                    $unitAbsence = $absentByUnit[$unitId][(int) $enrollmentId][(int) $domainId] ?? null;

                    if ($unitAbsence !== null) {
                        $fullAbsence = $fullAbsence === FullAbsence::ABSENT ? $fullAbsence : $unitAbsence;
                    } elseif ($counted) {
                        $presentElsewhere = true;
                    }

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
                    'decision_kind' => null,
                    'units' => $units,
                ] + FullAbsence::key($presentElsewhere ? null : $fullAbsence);
            }
        }

        // D-6: quem faltou a tudo e, sem as faltas a contar, não tem leitura nenhuma no domínio — a célula
        // fica por preencher como sempre (sem banda nem código), mas diz porquê.
        foreach ($absentByUnit as $byEnrollment) {
            foreach ($byEnrollment as $enrollmentId => $byDomain) {
                foreach ($byDomain as $domainId => $state) {
                    if (! isset($cells[$enrollmentId][$domainId])) {
                        $cells[$enrollmentId][$domainId] = [
                            'band_label' => null,
                            'inovar_code' => null,
                            'coverage_warning' => false,
                            'coverage_elements' => [],
                            'decided_by_teacher' => false,
                            'decision_kind' => null,
                            'units' => [],
                        ] + FullAbsence::key($state);
                    }
                }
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
     * as da leitura. A decisão final do ano, quando existe, vence a de período.
     *
     * @param  array<int, array<int, array{band_label: string|null, inovar_code: string|null, coverage_warning: bool, coverage_elements: list<array<string, mixed>>, decided_by_teacher?: bool, decision_kind?: string|null, units?: list<int>, full_absence?: string}>>  $cells
     * @param  array<int, array<int, DomainAppreciationDecision>>  $decided
     * @return array<int, array<int, array{band_label: string|null, inovar_code: string|null, coverage_warning: bool, coverage_elements: list<array<string, mixed>>, decided_by_teacher?: bool, decision_kind?: string|null, units?: list<int>, full_absence?: string}>>
     */
    protected function withDecisions(array $cells, array $decided): array
    {
        $keys = [];

        foreach ($decided as $enrollmentId => $byDomain) {
            foreach (array_keys($byDomain) as $domainId) {
                $keys[(int) $enrollmentId][(int) $domainId] = true;
            }
        }

        foreach ($this->finalDecisions as $enrollmentId => $byDomain) {
            foreach (array_keys($byDomain) as $domainId) {
                $keys[(int) $enrollmentId][(int) $domainId] = true;
            }
        }

        foreach ($keys as $enrollmentId => $byDomain) {
            foreach (array_keys($byDomain) as $domainId) {
                $final = $this->accumulatedDecision((int) $enrollmentId, (int) $domainId);
                $level = $final ?? ($decided[$enrollmentId][$domainId] ?? null)?->scaleLevel;

                if ($level === null) {
                    continue;
                }

                $cells[$enrollmentId][$domainId] = [
                    'band_label' => (string) $level->label,
                    'inovar_code' => $this->codes->forLevel($level),
                    'coverage_warning' => (bool) ($cells[$enrollmentId][$domainId]['coverage_warning'] ?? false),
                    'coverage_elements' => $cells[$enrollmentId][$domainId]['coverage_elements'] ?? [],
                    'decided_by_teacher' => true,
                    'decision_kind' => $final !== null ? self::DECISION_FINAL_YEAR : self::DECISION_PERIOD,
                    'units' => $cells[$enrollmentId][$domainId]['units'] ?? [],
                ];
            }
        }

        return $cells;
    }

    /**
     * A decisão final do ano sobre o domínio — só na unidade que fecha o ano,
     * lida de `ContinuousAssessment` (âmbito acumulado nessa última unidade).
     */
    protected function accumulatedDecision(int $enrollmentId, int $domainId): ?ScaleLevel
    {
        $levelId = $this->finalDecisions[$enrollmentId][$domainId] ?? null;

        if ($levelId === null) {
            return null;
        }

        $scale = $this->class->profileVersion?->scale()->with('levels')->first();

        return $scale?->levels->firstWhere('id', $levelId);
    }

    /**
     * O aluno estava matriculado nesta unidade? Entrou até ao fim dela e não
     * saíra antes de ela começar. Sem matrícula conhecida, assume-se que sim.
     */
    protected function wasEnrolledIn(?Enrollment $enrollment, AcademicPeriod $unit): bool
    {
        if ($enrollment === null) {
            return true;
        }

        if ($enrollment->enrolled_on->toDateString() > $unit->ends_on->toDateString()) {
            return false;
        }

        return ! ($enrollment->left_on !== null
            && $enrollment->left_on->toDateString() < $unit->starts_on->toDateString());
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
