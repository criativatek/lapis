<?php

namespace App\Services\Assessment\Progress;

use App\Models\AcademicPeriod;
use App\Models\Enrollment;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\HomeworkStatus;
use App\Models\InterventionEffectiveness;
use App\Models\SchoolClass;
use App\Services\Progress\Ai\FollowupContext;
use App\Services\Reporting\Narrative\Phrase;
use App\Support\Privacy\DomainLabels;
use App\Support\Privacy\MeasureDisclosure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * «Pontos fortes», as an explicit Base section (§2 of the Acompanhamento do
 * Aluno brief) — never left for a teacher to piece together from a table of
 * numbers and a scroll through the timeline.
 *
 * ATTENTION + PROGRESS + POTENTIAL, never only the first. This class is the
 * reason the panel is not a list of problems: the highest domain, a rise
 * already computed, a positive record, an objective a follow-up actually
 * marked as met — all of it was already true, already stored, and simply
 * never gathered in one place before now.
 *
 * STILL FACTS, NOT PRAISE. «O resultado mais elevado regista-se em Leitura»
 * is what `domainHighlights()` already says; putting it under a heading
 * called «Pontos fortes» does not turn it into an opinion, and nothing here
 * adds an adjective the data does not support.
 */
class BuildStudentStrengths
{
    /**
     * @param  array<string, mixed>  $progress  the payload BuildStudentProgress::for() already built
     * @return list<array{key: string, sentence: string}>
     */
    public function for(SchoolClass $class, Enrollment $enrollment, array $progress, ?AcademicPeriod $period): array
    {
        return $this->compose($class, $enrollment, $progress, $period, null);
    }

    /**
     * The same points, built only from what an AI context may be told.
     *
     * THE ONLY POINT THAT DIFFERS IS THE FAVOURABLE INTERVENTION. The panel's
     * sentence names the intervention («A intervenção «<título>» regista…»),
     * and a title is free text the engine must not read, or, when the teacher
     * wrote none, the designation of a catalogue measure. The engine's sentence
     * has no name at all, and is derived only from interventions that
     * `MeasureDisclosure` authorises: if the only favourable intervention is a
     * withheld one the point is left out ALTOGETHER — a generic sentence in its
     * place would say that a measure exists. The «comportamento meritório» point
     * is not sent either, and neither is the count of progress records: it was
     * approved for the panel, not as something new for the engine to be told.
     * The others do not concern measures and are the panel's.
     *
     * @param  array<string, mixed>  $progress  the payload BuildStudentProgress::for() already built
     * @return list<array{key: string, sentence: string}>
     */
    public function forAi(SchoolClass $class, Enrollment $enrollment, array $progress, ?AcademicPeriod $period, ?DomainLabels $domainLabels = null): array
    {
        $domainLabels ??= FollowupContext::domainLabelsFor($progress);

        $progress['interventions'] = MeasureDisclosure::authorisedInterventions((array) ($progress['interventions'] ?? []));

        // «Comportamento meritório» is conduct data like the disciplinary kind and
        // is withheld with it: a count of one without the other would give the
        // other back by subtraction.
        return array_values(array_filter(
            $this->compose($class, $enrollment, $progress, $period, $domainLabels),
            fn (array $point): bool => ! in_array($point['key'], ['positive_behaviour', 'progress_records'], strict: true),
        ));
    }

    /**
     * @param  array<string, mixed>  $progress
     * @return list<array{key: string, sentence: string}>
     */
    private function compose(SchoolClass $class, Enrollment $enrollment, array $progress, ?AcademicPeriod $period, ?DomainLabels $domainLabels): array
    {
        $forAi = $domainLabels !== null;
        // As regras são as dos relatórios, não outras: o período pela data da
        // ocorrência, com os dois limites inteiros (`inPeriod`), e nunca o que o
        // professor excluiu dos relatórios (`reportable`) — a ficha também se imprime.
        $records = EvidenceRecord::query()
            ->where('class_id', $class->getKey())
            ->where('enrollment_id', $enrollment->getKey())
            ->reportable()
            ->when($period !== null, fn (Builder $query) => $query->inPeriod($period))
            ->get();

        $periodPhrase = $period === null ? 'no ano letivo até à data' : 'no '.$period->label;

        return array_values(array_filter([
            $this->highestDomain($progress, $domainLabels),
            $this->largestRise($progress, $domainLabels),
            $this->positiveBehaviour($records, $periodPhrase),
            $this->homeworkDone($records, $periodPhrase),
            $this->progressRecords($records, $periodPhrase),
            $this->favourableIntervention($progress, withTitle: ! $forAi),
        ]));
    }

    /**
     * @param  array<string, mixed>  $progress
     * @return array{key: string, sentence: string}|null
     */
    protected function highestDomain(array $progress, ?DomainLabels $domainLabels = null): ?array
    {
        $highest = $progress['domains']['highlights']['highest'] ?? null;

        if (! is_array($highest)) {
            return null;
        }

        $value = Phrase::resultPercentage($highest['value'] ?? null);

        if ($value === null) {
            return null;
        }

        $row = collect((array) ($progress['domains']['rows'] ?? []))->firstWhere('domain_id', $highest['domain_id']);
        $mention = is_array($row) ? ($row['mention']['label'] ?? null) : null;

        return [
            'key' => 'highest_domain',
            'sentence' => ($domainLabels?->label((string) $highest['name']) ?? $highest['name']).' — ponto forte atual — '.$value.($mention === null ? '' : ' · '.$mention).'.',
        ];
    }

    /**
     * @param  array<string, mixed>  $progress
     * @return array{key: string, sentence: string}|null
     */
    protected function largestRise(array $progress, ?DomainLabels $domainLabels = null): ?array
    {
        $rise = $progress['domains']['highlights']['largest_rise'] ?? null;

        if (! is_array($rise)) {
            return null;
        }

        $points = Phrase::number(ltrim((string) ($rise['value'] ?? ''), '+-'));

        if ($points === null) {
            return null;
        }

        return [
            'key' => 'largest_rise',
            'sentence' => ($domainLabels?->label((string) $rise['name']) ?? $rise['name']).' — domínio em progressão — +'.$points.' p.p.',
        ];
    }

    /**
     * @param  Collection<int, EvidenceRecord>  $records
     * @return array{key: string, sentence: string}|null
     */
    protected function positiveBehaviour(Collection $records, string $periodPhrase): ?array
    {
        $count = $records->where('kind', EvidenceKind::PositiveBehaviour)->count();

        if ($count === 0) {
            return null;
        }

        return [
            'key' => 'positive_behaviour',
            'sentence' => $this->plural(
                $count,
                'Existe :n registo de comportamento meritório',
                'Existem :n registos de comportamento meritório',
            ).' '.$periodPhrase.'.',
        ];
    }

    /**
     * @param  Collection<int, EvidenceRecord>  $records
     * @return array{key: string, sentence: string}|null
     */
    protected function homeworkDone(Collection $records, string $periodPhrase): ?array
    {
        $count = $records
            ->where('kind', EvidenceKind::Homework)
            ->where('homework_status', HomeworkStatus::Done)
            ->count();

        if ($count === 0) {
            return null;
        }

        return [
            'key' => 'homework_done',
            'sentence' => $this->plural($count, 'Existe :n TPC realizado', 'Existem :n TPC realizados').' '.$periodPhrase.'.',
        ];
    }

    /**
     * Só a contagem, nunca a descrição: é texto livre e pode nomear outros
     * alunos. Sem registos não há frase nenhuma — a ausência de registos não é
     * ausência de progresso (Q17).
     *
     * @param  Collection<int, EvidenceRecord>  $records
     * @return array{key: string, sentence: string}|null
     */
    protected function progressRecords(Collection $records, string $periodPhrase): ?array
    {
        $count = $records->where('kind', EvidenceKind::Progress)->count();

        if ($count === 0) {
            return null;
        }

        return [
            'key' => 'progress_records',
            'sentence' => $this->plural($count, 'Existe :n registo de progresso', 'Existem :n registos de progresso').' '.$periodPhrase.'.',
        ];
    }

    /**
     * A follow-up the teacher themselves marked «evolução favorável
     * observada» — never derived from a result that moved, exactly as
     * `Intervention::currentEffectiveness()` already refuses to (§35 of
     * BuildStudentProgress: a coincidence is never a cause, in either
     * direction).
     *
     * @param  array<string, mixed>  $progress
     * @param  bool  $withTitle  the panel names the intervention; the engine's sentence never does
     * @return array{key: string, sentence: string}|null
     */
    protected function favourableIntervention(array $progress, bool $withTitle = true): ?array
    {
        foreach ((array) ($progress['interventions']['rows'] ?? []) as $row) {
            if (($row['effectiveness'] ?? null) === InterventionEffectiveness::Effective->shortLabel()) {
                $title = $withTitle ? ($row['title'] ?? null) : null;

                return [
                    'key' => 'favourable_intervention',
                    'sentence' => $title === null
                        ? 'Uma intervenção regista evolução favorável observada.'
                        : 'A intervenção «'.$title.'» regista evolução favorável observada.',
                ];
            }
        }

        return null;
    }

    protected function plural(int $count, string $singular, string $plural): string
    {
        return str_replace(':n', (string) $count, $count === 1 ? $singular : $plural);
    }
}
