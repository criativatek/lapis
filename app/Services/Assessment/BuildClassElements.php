<?php

namespace App\Services\Assessment;

use App\Domain\Assessment\Bc;
use App\Domain\Assessment\CalculationEngine;
use App\Domain\Assessment\CalculationRule;
use App\Domain\Assessment\NotApplicableReason;
use App\Domain\Assessment\ScaleBand;
use App\Domain\Assessment\ScoreInput;
use App\Models\AcademicPeriod;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\SubjectParticipation;
use Illuminate\Support\Collection;

/**
 * OS ELEMENTOS DE AVALIAÇÃO DE UMA TURMA, aluno a aluno, com o resultado que
 * cada um deu — o terceiro nível do Quadro Síntese (§11).
 *
 * O RESULTADO DE UM ELEMENTO É A CLASSIFICAÇÃO DO ELEMENTO (DEC-RESP-20261227-S,
 * docs/adr/0022): a pontuação obtida sobre a cotação aplicável, pela fonte única
 * `InstrumentPointsSummary::figureFor()` — o mesmo número que a grelha e
 * «Resultados» mostram, com a regra de faltas do perfil, os «não aplicável» fora
 * do denominador e a regra do bónus do motor. Não é a média ponderada dos
 * domínios: essa é a regra do período e do acumulado, que continuam no motor.
 * `CalculationEngine` continua a ser chamado uma vez por (aluno, elemento), com as
 * regras congeladas do perfil, para o estado, o bónus e os domínios retirados.
 *
 * TRÊS CONSULTAS PARA A TURMA INTEIRA, e não uma por aluno. Os elementos, os
 * seus itens com as alocações por domínio, e todas as notas, chegam de uma vez;
 * o resto é aritmética pura em memória. Uma turma de trinta alunos com vinte
 * elementos são seiscentas chamadas ao motor, que não tocam na base de dados
 * nenhuma vez (§24).
 *
 * O QUE NÃO FOI REALIZADO NÃO TEM CLASSIFICAÇÃO. Um elemento por corrigir, uma
 * falta, um elemento anterior ao ingresso do aluno — cada um tem o seu estado
 * dito por palavras, e nenhum deles vira um zero (§13.3, §11.4). Um elemento
 * que não conta para a classificação vem marcado como tal e continua a
 * aparecer: é trabalho que existiu, e escondê-lo do professor seria dizer que
 * não.
 */
class BuildClassElements
{
    public function __construct(
        protected CalculationEngine $engine,
        protected ScaleProposalResolver $proposals,
        protected InstrumentEligibility $eligibility = new InstrumentEligibility,
        protected RemovedDomainContext $removedDomains = new RemovedDomainContext,
        protected InstrumentPointsSummary $points = new InstrumentPointsSummary,
    ) {}

    /**
     * Todos os elementos do ano, por matrícula.
     *
     * @param  Collection<int, AcademicPeriod>  $periods
     * @return array{
     *     elements: list<array<string, mixed>>,
     *     by_student: array<int, list<array<string, mixed>>>,
     * }
     */
    public function for(SchoolClass $class, Collection $periods): array
    {
        $version = $class->profileVersion;

        if ($version === null || $periods->isEmpty()) {
            return ['elements' => [], 'by_student' => []];
        }

        $instruments = Instrument::query()
            ->where('class_id', $class->getKey())
            ->whereIn('academic_period_id', $periods->pluck('id'))
            ->with(['type', 'items.domainAllocations'])
            ->orderBy('applied_on')
            ->orderBy('id')
            ->get();

        if ($instruments->isEmpty()) {
            return ['elements' => [], 'by_student' => []];
        }

        // DECISÃO DO PRODUCT OWNER (regra das duas perguntas): esta lista é
        // por ELEMENTO, e um elemento é uma pergunta do tipo (A) — decidida
        // pela data DELE, nunca pelo cohort a uma data de referência única.
        // Todas as matrículas entram (`all()`, nunca `attending()`); é
        // `resultRow()` que decide, elemento a elemento, se ele se aplicava
        // àquele aluno naquele dia (`ClassCohort::wasAttendingOn()`) — para
        // que um instrumento de outubro continue a contar para um aluno cuja
        // janela de não-frequência só abriu em janeiro.
        $enrollments = ClassCohort::enrollmentsFor($class)->values();
        $windows = ClassCohort::windowsFor($enrollments->map(fn (Enrollment $enrollment): int => (int) $enrollment->getKey()));

        $scores = StudentItemScore::query()
            ->whereIn('instrument_id', $instruments->pluck('id'))
            ->get()
            ->keyBy(fn (StudentItemScore $score): string => $score->enrollment_id.':'.$score->instrument_item_id);

        [$rule, $domainWeights, $scaleBands] = $this->configuration($version);
        $scale = $version->scale()->with('levels')->first();
        $domainNames = $this->removedDomains->for($class, $this->domainIds($instruments));

        $elements = [];
        foreach ($instruments as $instrument) {
            $elements[] = $this->elementRow($instrument, $domainNames);
        }

        $byStudent = [];

        foreach ($enrollments as $enrollment) {
            $rows = [];

            foreach ($instruments as $instrument) {
                $rows[] = $this->resultRow(
                    $enrollment,
                    $instrument,
                    $scores,
                    $rule,
                    $domainWeights,
                    $scaleBands,
                    $scale,
                    $windows,
                    $domainNames,
                );
            }

            $byStudent[(int) $enrollment->getKey()] = $rows;
        }

        return ['elements' => $elements, 'by_student' => $byStudent];
    }

    /**
     * O que o elemento É — o mesmo para toda a turma, dito uma vez.
     *
     * @param  array<int, array{name: string, outside_calculation: bool, last_version_number: int|null, label: string, note: string|null}>  $domainNames
     * @return array<string, mixed>
     */
    protected function elementRow(Instrument $instrument, array $domainNames): array
    {
        $domains = [];

        foreach ($instrument->items as $item) {
            foreach ($item->domainAllocations as $allocation) {
                $domainId = (int) $allocation->domain_id;
                // Um domínio que a versão da turma já não tem diz-se no contexto da
                // versão em que foi usado (9.6): as pontuações ficam e vêem-se, mas
                // fora do cálculo do período (contam para a classificação do elemento, §6.0).
                // A marca só existe quando é verdade: o documento de um domínio que
                // continua na versão fica byte a byte como era.
                $domains[$domainId] ??= [
                    'domain_id' => $domainId,
                    'name' => $domainNames[$domainId]['label'] ?? __('Domínio removido'),
                    ...(($domainNames[$domainId]['outside_calculation'] ?? true) ? ['outside_calculation' => true] : []),
                ];
            }
        }

        return [
            'instrument_id' => (int) $instrument->getKey(),
            'ulid' => (string) $instrument->ulid,
            'title' => (string) $instrument->title,
            'type' => $instrument->type?->name,
            'purpose_label' => AssessmentSummaryQuery::purposeLabel((string) $instrument->purpose),
            'applied_on' => $instrument->applied_on->toDateString(),
            'academic_period_id' => (int) $instrument->academic_period_id,
            'status_label' => AssessmentSummaryQuery::stateLabel($instrument),
            'counts_toward_classification' => $this->eligibility->isConfiguredToCount($instrument),
            // O peso do próprio elemento, quando a escola lhe deu um. Null é
            // «não foi declarado», e não «pesa zero» — a diferença importa.
            'weight' => $instrument->weight === null ? null : (string) $instrument->weight,
            'total_points' => $instrument->total_points === null ? null : (string) $instrument->total_points,
            'domains' => array_values($domains),
        ];
    }

    /**
     * O resultado de UM aluno NUM elemento, pelo motor canónico.
     *
     * @param  Collection<string, StudentItemScore>  $scores
     * @param  array<int, string>  $domainWeights
     * @param  list<ScaleBand>  $scaleBands
     * @param  Collection<int, Collection<int, SubjectParticipation>>  $windows  o resultado de `ClassCohort::windowsFor()`
     * @param  array<int, array{name: string, outside_calculation: bool, last_version_number: int|null, label: string, note: string|null}>  $domainNames
     * @return array<string, mixed>
     */
    protected function resultRow(
        Enrollment $enrollment,
        Instrument $instrument,
        Collection $scores,
        CalculationRule $rule,
        array $domainWeights,
        array $scaleBands,
        ?Scale $scale,
        Collection $windows,
        array $domainNames = [],
    ): array {
        // A mesma regra de ingresso tardio que o motor aplica (§11.4): um
        // elemento aplicado antes de o aluno entrar, ou depois de sair, não é
        // dele — e não é um zero dele.
        //
        // MAIS UMA CLÁUSULA (decisão do product owner, regra das duas
        // perguntas): um elemento é uma pergunta do tipo (A), decidida pela
        // SUA data. Um instrumento aplicado enquanto o aluno frequentava esta
        // disciplina continua dele mesmo que uma janela de não-frequência
        // tenha aberto depois — e um instrumento aplicado depois de essa
        // janela abrir não é dele, mesmo que a matrícula continue aberta.
        // M3: as DUAS causas de inaplicabilidade são factos diferentes e
        // dizem-se com palavras diferentes (ver `stateLabel()`) — um aluno
        // fora da janela de matrícula não está a frequentar a disciplina, mas
        // um aluno fora da janela de frequência (regra das duas perguntas)
        // continua matriculado. Confundir as duas dizia «fora do período de
        // matrícula» a um aluno que, à data do instrumento, estava matriculado
        // e apenas não frequentava a disciplina.
        $withinEnrollmentWindow = $enrollment->enrolled_on->lessThanOrEqualTo($instrument->applied_on)
            && ($enrollment->left_on === null || $enrollment->left_on->greaterThanOrEqualTo($instrument->applied_on));
        $wasAttending = ClassCohort::wasAttendingOn($windows, (int) $enrollment->getKey(), $instrument->applied_on->toDateString());
        $applicable = $withinEnrollmentWindow && $wasAttending;

        $inputs = [];
        $states = [];
        $normalStates = [];
        $byItem = [];

        foreach ($instrument->items as $item) {
            $score = $scores->get($enrollment->getKey().':'.$item->getKey());
            $state = $score !== null ? $score->result_state : ResultState::Pending;

            if ($score !== null) {
                $byItem[(int) $item->getKey()] = $score;
            }
            $states[] = $state;

            if (! $item->is_bonus) {
                $normalStates[] = $state;
            }

            $allocations = [];
            foreach ($item->domainAllocations as $allocation) {
                $allocations[] = [
                    'domain_id' => (int) $allocation->domain_id,
                    'allocation_percent' => (string) $allocation->allocation_percent,
                ];
            }

            $inputs[] = new ScoreInput(
                instrumentId: (int) $instrument->getKey(),
                itemCode: $item->code,
                // Questão sem cotação e sem pontos: pesa 0 em 0 (como em ClassResultsCalculator).
                // Com pontos já lançados não se inventa um denominador: fica vazio e o motor recusa.
                pointsPossible: (string) ($item->points_possible ?? ((float) $score?->points_earned === 0.0 ? '0' : '')),
                state: $state,
                pointsEarned: $score !== null ? $score->points_earned : null,
                isBonus: $item->is_bonus,
                eligible: $applicable,
                allocations: $allocations,
            );
        }

        $outcome = $this->engine->calculate($inputs, $domainWeights, $rule, $scaleBands);

        // A CLASSIFICAÇÃO DO ELEMENTO e as suas parcelas: os pontos obtidos e a cotação
        // aplicável, de que a percentagem é a razão. Um elemento que não se aplica não
        // tem classificação (§11.4), e não é um zero.
        $figure = $applicable
            ? $this->points->figureFor($instrument->items, $byItem, $rule->absenceMode, InstrumentPointsSummary::bonusAdjustment($outcome), array_map('intval', array_keys($domainWeights)))
            : null;
        $classification = $figure['percent_exact'] ?? null;
        $level = $this->proposals->bandFor($scale, $classification);

        $row = [
            'instrument_id' => (int) $instrument->getKey(),
            'applicable' => $applicable,
            'normalized_value' => $classification,
            'points_earned' => $figure['counted_exact'] ?? Bc::truncate('0', 4),
            'points_possible' => $figure['possible_exact'] ?? Bc::truncate('0', 4),
            'result_state' => $outcome->resultState,
            'state_label' => $this->stateLabel($applicable ? null : NotApplicableReason::ofExcludedByDates($enrollment->enrolled_on, $enrollment->left_on, $instrument->applied_on), $states, $classification),
            'level' => $level === null ? null : [
                'scale_level_id' => (int) $level->id,
                'code' => (string) $level->code,
                'label' => (string) $level->label,
                'sequence' => (int) $level->sequence,
                'is_negative' => (bool) $level->is_negative,
            ],
        ];

        // Faltou a tudo neste elemento: a participação diz-se, o número fica o do motor.
        $absence = $applicable ? FullAbsence::of($normalStates) : null;

        if ($absence !== null) {
            $row['state_label'] = FullAbsence::LABEL;
            $row['full_absence'] = $absence;
        }

        // A MARCA SÓ EXISTE QUANDO É VERDADE (9.6): sem domínios retirados o
        // documento fica byte a byte como era.
        $removed = $this->removedDomainReadings($instrument, $inputs, $rule, $domainNames);

        if ($removed !== []) {
            $row['removed_domains'] = $removed;
        }

        return $row;
    }

    /**
     * O que foi registado sob os domínios que a versão atual já não tem, dito
     * por domínio, com os pontos e a percentagem do PRÓPRIO elemento. Passa
     * pelo mesmo motor (um domínio de cada vez, com o peso à parte porque aqui
     * não há combinação): a aritmética exata é a do resto da grelha. É só
     * apresentação, ao lado da classificação do elemento — que já conta estes pontos,
     * como todas as questões aplicáveis (ADR-0022) —; nunca entra no período.
     *
     * @param  list<ScoreInput>  $inputs
     * @param  array<int, array{name: string, outside_calculation: bool, last_version_number: int|null, label: string, note: string|null}>  $domainNames
     * @return list<array{domain_id: int, name: string, points_earned: string, points_possible: string, normalized_value: string|null}>
     */
    protected function removedDomainReadings(Instrument $instrument, array $inputs, CalculationRule $rule, array $domainNames): array
    {
        $ids = [];

        foreach ($instrument->items as $item) {
            foreach ($item->domainAllocations as $allocation) {
                $domainId = (int) $allocation->domain_id;

                if (($domainNames[$domainId]['outside_calculation'] ?? false) === true) {
                    $ids[$domainId] = true;
                }
            }
        }

        $readings = [];

        foreach (array_keys($ids) as $domainId) {
            $domain = $this->engine->calculate($inputs, [$domainId => '100'], $rule, [])->domains[0] ?? null;

            if ($domain === null) {
                continue;
            }

            $readings[] = [
                'domain_id' => $domainId,
                'name' => $domainNames[$domainId]['label'],
                'points_earned' => $domain->pointsEarned,
                'points_possible' => $domain->pointsPossible,
                'normalized_value' => $domain->normalizedValue,
            ];
        }

        return $readings;
    }

    /**
     * O estado deste aluno neste elemento, em palavras.
     *
     * NÃO REPETE A LEITURA DE `AssessmentSummaryQuery`, que responde a outra
     * pergunta — «em que ponto está a correção deste elemento» — e é escrita
     * para o ecrã de Avaliações. Aqui a pergunta é «o que aconteceu a este
     * aluno neste elemento», e a resposta mais importante é a primeira: o
     * elemento não se aplicava a ele.
     *
     * M3 e 13.6: «Não aplicável» com o motivo, o mesmo em todas as
     * superfícies (NotApplicableReason): entrou depois, já tinha saído, não
     * frequentava a disciplina. Dizer «fora do período de matrícula» a um
     * aluno matriculado que só não frequentava seria falso.
     *
     * «Por avaliar», e não «Por corrigir»: é o mesmo estado que a grelha e a
     * pauta dizem com esse nome.
     *
     * @param  list<ResultState>  $states
     */
    protected function stateLabel(?NotApplicableReason $notApplicable, array $states, ?string $value): string
    {
        if ($notApplicable !== null) {
            return $notApplicable->label();
        }

        if ($states === []) {
            return 'Sem itens definidos';
        }

        if ($value !== null) {
            return 'Realizado';
        }

        $unique = array_unique(array_map(fn (ResultState $state): string => $state->value, $states));

        if ($unique === [ResultState::Pending->value]) {
            return ResultState::Pending->label();
        }

        // Estados sem valor: falta, dispensa, anulação. Cada um diz-se pelo seu
        // próprio nome — «faltou» e «dispensado» não são a mesma coisa, e
        // nenhum deles é um zero (§13.3).
        $labels = [];
        foreach ($states as $state) {
            $labels[$state->label()] = true;
        }

        return implode(' · ', array_keys($labels));
    }

    /**
     * @return array{0: CalculationRule, 1: array<int, string>, 2: list<ScaleBand>}
     */
    protected function configuration(mixed $version): array
    {
        $absence = match ($version->absence_mode) {
            'exclude_all', 'zero_all', 'zero_unjustified_only', 'exclude_all_warn' => $version->absence_mode,
            default => 'exclude_all_warn',
        };
        $rounding = match ($version->rounding_mode) {
            'half_up', 'half_down', 'half_even', 'ceil', 'floor', 'none' => $version->rounding_mode,
            default => 'half_up',
        };
        $stage = match ($version->rounding_stage) {
            'final_only', 'each_domain', 'each_stage' => $version->rounding_stage,
            default => 'final_only',
        };

        $rule = new CalculationRule(
            absenceMode: $absence,
            roundingMode: $rounding,
            roundingScale: $version->rounding_scale,
            roundingStage: $stage,
        );

        /** @var array<int, string> $domainWeights */
        $domainWeights = $version->domains()->pluck('weight_percent', 'domain_id')->all();

        /** @var list<ScaleBand> $bands */
        $bands = $version->scale->levels()
            ->whereNotNull('band_min_normalized')
            ->whereNotNull('band_max_normalized')
            ->get()
            ->map(fn ($level): ScaleBand => new ScaleBand(
                id: $level->id,
                bandMin: (string) $level->band_min_normalized,
                bandMax: (string) $level->band_max_normalized,
            ))
            ->all();

        return [$rule, $domainWeights, $bands];
    }

    /**
     * @param  Collection<int, Instrument>  $instruments
     * @return list<int>
     */
    protected function domainIds(Collection $instruments): array
    {
        $ids = [];

        foreach ($instruments as $instrument) {
            foreach ($instrument->items as $item) {
                foreach ($item->domainAllocations as $allocation) {
                    $ids[(int) $allocation->domain_id] = true;
                }
            }
        }

        return array_keys($ids);
    }
}
