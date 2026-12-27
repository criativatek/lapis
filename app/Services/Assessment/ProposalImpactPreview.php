<?php

namespace App\Services\Assessment;

use App\Domain\Assessment\Bc;
use App\Domain\Assessment\CalculationOutcome;
use App\Models\AcademicPeriod;
use App\Models\AssessmentProfileVersion;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\Enrollment;
use App\Models\Scale;
use App\Models\SchoolClass;

/**
 * O impacto sobre as propostas de classificação de uma turma, por aluno e por
 * período, dito uma só vez (§10.2). Serve a migração de perfil
 * (MigrateClassProfile) e a reassociação dos elementos aos domínios
 * (ReassociateClassDomains): as duas mostram as mesmas células, com os mesmos
 * textos, na mesma escala — nunca discordam sobre o que o professor vai ler.
 *
 * Só LÊ. Reflete o que as duas operações fazem: apenas as propostas ABERTAS
 * recalculam (`refreshed`, antes/depois); as decisões confirmadas ou publicadas
 * ficam `kept`; uma célula sem classificação é `none` — nenhuma operação cria uma.
 *
 * O «depois» vem de `FormalProposalBasis` — o MESMO caminho por que
 * `ProposeClassifications` grava a proposta (nas unidades 2+, a avaliação
 * contínua, e não o resultado isolado da unidade). Um segundo cálculo aqui
 * mostraria um número e gravaria outro.
 *
 * Aparece tudo o que a operação toca: as propostas do período, as ACUMULADAS
 * (numa coluna própria, só onde existem) e os alunos que não frequentam a
 * disciplina mas têm classificações.
 *
 * É calculado sobre os dados que EXISTEM no momento da chamada: quem quer
 * mostrar um estado hipotético (a reassociação) põe-no na base de dados, dentro
 * de uma transação que desfaz depois de chamar isto.
 */
class ProposalImpactPreview
{
    public function __construct(
        protected FormalProposalBasis $basis,
        protected ScaleProposalResolver $proposals,
        protected DecisionScaleReader $decisionScales,
    ) {}

    /**
     * @return array{periods: list<string>, unit_count: int, rows: list<array<string, mixed>>, affected_enrollment_count: int, recalculated_result_count: int, kept_result_count: int}
     */
    public function forClass(SchoolClass $class, ?AssessmentProfileVersion $fromVersion, AssessmentProfileVersion $toVersion): array
    {
        $periods = AcademicPeriod::query()
            ->where('academic_year_id', $class->academic_year_id)
            ->orderBy('sequence')->get();

        // The live classifications of both scopes, keyed enrollment:period:scope —
        // the rows an operation would touch (proposed) or leave (frozen).
        $live = Classification::query()
            ->with('finalScaleLevel')
            ->whereIn('enrollment_id', $class->enrollments()->select('id'))
            ->whereNot('status', ClassificationStatus::Superseded)
            ->get()
            ->keyBy(fn (Classification $classification) => $this->cellKey($classification->enrollment_id, $classification->academic_period_id, $classification->scope));

        // As colunas: cada período e, só onde há classificações acumuladas, a
        // coluna acumulada a seguir — é reescrita pela operação como as outras.
        $columns = [];
        foreach ($periods as $period) {
            $columns[] = ['period' => $period, 'scope' => ClassificationScope::Period, 'label' => (string) $period->label];

            if ($live->contains(fn (Classification $classification): bool => $classification->scope === ClassificationScope::Accumulated && $classification->academic_period_id === $period->id)) {
                $columns[] = ['period' => $period, 'scope' => ClassificationScope::Accumulated, 'label' => $period->label.' (acumulado)'];
            }
        }

        // A turma como fica DEPOIS: a mesma que `MigrateClassProfile` entrega ao
        // `ProposeClassifications`, sem tocar na de quem chamou.
        $target = clone $class;
        $target->assessment_profile_version_id = $toVersion->id;
        $target->setRelation('profileVersion', $toVersion);

        // The "after" outcomes — the WHOLE outcome, because reading it on the
        // target's scale needs its level and rounded value as well as the percentage.
        /** @var array<string, CalculationOutcome> $after */
        $after = [];
        foreach ($columns as $column) {
            foreach ($this->basis->forScope($target, $column['period'], $column['scope']) as $row) {
                $after[$this->cellKey($row['enrollment']->id, $column['period']->id, $column['scope'])] = $row['outcome'];
            }
        }

        $fromScale = $fromVersion?->scale()->with('levels')->first();
        $toScale = $toVersion->scale()->with('levels')->first();

        $rows = [];
        $affected = 0;
        $recalculated = 0;
        $kept = 0;

        // ClassCohort::for() — o resolver único de «que alunos entram na
        // análise desta disciplina» (ver o seu docblock). Quem não a frequenta
        // só aparece se tiver classificações: a operação reescreve-as à mesma.
        //
        // H5: SEM DATA ÚNICA AQUI DE PROPÓSITO — percorre TODOS os períodos do
        // ano para a mesma matrícula, não um só período selecionado; fica
        // «hoje», que é a pergunta que o ecrã de facto faz.
        $cohort = ClassCohort::for($class);
        $attendingIds = $cohort->attending()->map(fn (Enrollment $enrollment): int => (int) $enrollment->getKey())->flip();
        $withClassification = $live->pluck('enrollment_id')->flip();
        $listed = $cohort->all()->filter(fn (Enrollment $enrollment): bool => $attendingIds->has($enrollment->id) || $withClassification->has($enrollment->id));

        foreach ($listed as $enrollment) {
            $cells = [];
            $enrollmentChanged = false;

            foreach ($columns as $column) {
                $key = $this->cellKey($enrollment->id, $column['period']->id, $column['scope']);
                /** @var Classification|null $classification */
                $classification = $live->get($key);

                if ($classification === null) {
                    $cells[] = ['period_label' => $column['label'], 'state' => 'none', 'before' => null, 'after' => null, 'before_text' => null, 'after_text' => null, 'changed' => false];

                    continue;
                }

                if ($classification->status->isFrozen()) {
                    // A confirmed or published decision is history — left exactly
                    // as it is (§10.2). Shown, never changed. Read on the scale it
                    // was TAKEN on.
                    $decisionText = $this->decisionText($classification);
                    $kept++;

                    $cells[] = ['period_label' => $column['label'], 'state' => 'kept', 'before' => $classification->final_value, 'after' => $classification->final_value, 'before_text' => $decisionText, 'after_text' => $decisionText, 'changed' => false];

                    continue;
                }

                // An open proposal: this is what recalculates. Before is what it
                // currently holds; after is the value under the target version.
                $beforeValue = $classification->proposed_normalized_value;
                $afterOutcome = $after[$key] ?? null;
                $afterValue = $afterOutcome?->normalizedValue;

                $beforeText = $this->currentProposalText($classification, $fromVersion, $fromScale);
                $afterText = $this->outcomeText($afterOutcome, $toVersion, $toScale);

                // Changed when what the teacher would READ changes, or when the
                // percentage underneath does.
                $cellChanged = $beforeText !== $afterText || ! $this->sameValue($beforeValue, $afterValue);

                $recalculated++;
                if ($cellChanged) {
                    $enrollmentChanged = true;
                }

                $cells[] = ['period_label' => $column['label'], 'state' => 'refreshed', 'before' => $beforeValue, 'after' => $afterValue, 'before_text' => $beforeText, 'after_text' => $afterText, 'changed' => $cellChanged];
            }

            if ($enrollmentChanged) {
                $affected++;
            }

            $rows[] = [
                'name' => optional($enrollment->student->identity)->display_name ?? '(sem identidade)',
                'class_number' => $enrollment->class_number,
                'attending' => $attendingIds->has($enrollment->id),
                'cells' => $cells,
                'changed' => $enrollmentChanged,
            ];
        }

        return [
            'periods' => array_column($columns, 'label'),
            // Os períodos de avaliação, sem contar as colunas acumuladas.
            'unit_count' => $periods->count(),
            'rows' => $rows,
            'affected_enrollment_count' => $affected,
            'recalculated_result_count' => $recalculated,
            'kept_result_count' => $kept,
        ];
    }

    protected function cellKey(int $enrollmentId, int $periodId, ClassificationScope $scope): string
    {
        return $enrollmentId.':'.$periodId.':'.$scope->value;
    }

    /**
     * The open proposal as it stands now, read on the scale of the ORIGIN
     * version — what the teacher sees today, before anything changes.
     */
    protected function currentProposalText(Classification $classification, ?AssessmentProfileVersion $fromVersion, ?Scale $fromScale): string
    {
        return $this->proposalText(
            $fromScale,
            $classification->proposed_scale_level_id,
            $classification->proposed_normalized_value,
            $classification->proposed_value,
            $fromVersion->rounding_mode ?? 'half_up',
            (int) ($fromVersion->rounding_scale ?? 0),
        );
    }

    /**
     * A calculated outcome as the teacher reads it on a version's scale — the
     * same text the profile migration and the reassociation show. Public for the
     * impact of correcting an element's cotação (InstrumentChangeImpact), so
     * the three previews never disagree on how a result is written.
     */
    public function readingText(?CalculationOutcome $outcome, AssessmentProfileVersion $version, ?Scale $scale): string
    {
        return $this->outcomeText($outcome, $version, $scale);
    }

    /**
     * The proposal the TARGET version produces, read on the target's scale.
     */
    protected function outcomeText(?CalculationOutcome $outcome, AssessmentProfileVersion $toVersion, ?Scale $toScale): string
    {
        return $this->proposalText(
            $toScale,
            $outcome?->scaleLevelId,
            $outcome?->normalizedValue,
            $outcome?->proposedValue,
            $toVersion->rounding_mode ?? 'half_up',
            (int) ($toVersion->rounding_scale ?? 0),
        );
    }

    /**
     * One proposal as a string ready to print: «78%» on a percentage scale,
     * «4 — Bom» on a scale of levels, the value on an interval, and «—» when
     * there is nothing to say (never a zero).
     */
    protected function proposalText(?Scale $scale, ?int $scaleLevelId, ?string $normalizedValue, ?string $roundedValue, string $roundingMode, int $roundingScale): string
    {
        $proposal = $this->proposals->resolve($scale, $scaleLevelId, $normalizedValue, $roundedValue, $roundingMode, $roundingScale);

        if (! $proposal->isResolved() || $proposal->value === null) {
            return '—';
        }

        if ($proposal->isPercentage) {
            return $proposal->value.'%';
        }

        $level = $scaleLevelId === null ? null : $scale?->levels->firstWhere('id', $scaleLevelId);

        return $level !== null && (string) $level->label !== '' && (string) $level->label !== $proposal->value
            ? $proposal->value.' — '.$level->label
            : $proposal->value;
    }

    /**
     * A frozen decision, read on the scale it was taken on: «3 — Suficiente» for
     * a level, «65%» for a percentage, the bare number on an interval.
     */
    protected function decisionText(Classification $classification): string
    {
        $level = $classification->finalScaleLevel;

        if ($level !== null) {
            $code = (string) $level->code;

            return (string) $level->label !== '' && (string) $level->label !== $code ? $code.' — '.$level->label : $code;
        }

        if ($classification->final_value === null) {
            return '—';
        }

        $text = ProfileVersionComparison::trimZeros((string) $classification->final_value);

        return $this->decisionScales->decidedScale($classification)?->kind === 'percentage' ? $text.'%' : $text;
    }

    protected function sameValue(?string $before, ?string $after): bool
    {
        if ($before === null || $after === null) {
            return $before === $after;
        }

        return Bc::compare(Bc::of($before), Bc::of($after)) === 0;
    }
}
