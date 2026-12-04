<?php

namespace App\Services\Assessment\Moments;

use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentStatus;
use App\Models\EvaluationSheetExport;
use App\Models\InterimAssessment;
use App\Models\SchoolClass;
use App\Support\Assessment\AssessmentInterval;
use Illuminate\Support\Collection;

/**
 * O que os ecrãs dizem de um momento — só LEITURA do que ficou guardado.
 *
 * Os rótulos temporais vêm dos payloads congelados e nunca do período como
 * está configurado hoje: renomear «1.º Semestre» em fevereiro não reescreve o
 * que o histórico diz de dezembro.
 *
 * DUAS AUTORIAS, SEMPRE DISTINTAS. O AUTOR ORIGINAL é quem confirmou a versão 1
 * da cadeia e nunca muda; QUEM RETIFICOU é quem criou cada versão seguinte.
 * Uma versão anulada diz também quem a anulou, quando e porquê.
 */
class PresentAssessmentMoment
{
    /**
     * As cadeias da turma, com a versão válida primeiro e as substituídas a
     * seguir, da mais recente para a mais antiga.
     *
     * AS CADEIAS ORDENAM-SE PELA DATA DE REFERÊNCIA da avaliação (a da versão
     * em vigor; numa cadeia anulada, a da versão anulada), da mais recente para
     * a mais antiga — e não pelo instante da gravação: retificar um momento
     * antigo não o faz saltar para o topo. Desempate determinístico: instante
     * de confirmação dessa versão e, por fim, o `id`, ambos descendentes.
     *
     * @param  callable(EvaluationSheetExport): array<string, mixed>  $sheetEntry  a linha de uma pauta, como o histórico a diz
     * @return array<int, array<string, mixed>>
     */
    public function chains(SchoolClass $class, callable $sheetEntry): array
    {
        $moments = AssessmentMoment::query()
            ->where('class_id', $class->id)
            ->with(['periodSheet.exporter', 'accumulatedSheet.exporter', 'interimAssessment', 'confirmer', 'annuller', 'root.confirmer'])
            ->orderByDesc('version')
            ->get();

        return $moments
            ->groupBy(fn (AssessmentMoment $moment): int => $moment->chainRootId())
            ->map(function (Collection $versions) use ($class, $sheetEntry): array {
                $versions = $versions->sortByDesc('version')->values();
                // A versão em vigor, ou — se a cadeia foi anulada — a anulada,
                // que é sempre a última; nunca uma substituída ao acaso.
                $valid = $versions->first(fn (AssessmentMoment $moment): bool => $moment->isValid())
                    ?? $versions->first(fn (AssessmentMoment $moment): bool => $moment->isAnnulled())
                    ?? $versions->first();

                return [
                    'key' => $valid->ulid,
                    'versions' => $versions->sortBy(fn (AssessmentMoment $moment): int => $moment->status === AssessmentMomentStatus::Superseded ? 1 : 0)
                        ->values()
                        ->map(fn (AssessmentMoment $moment): array => $this->version($class, $moment, $sheetEntry))
                        ->all(),
                    'sort' => [$valid->reference_date->toDateString(), $valid->confirmed_at->getTimestamp(), $valid->id],
                ];
            })
            ->sort(fn (array $a, array $b): int => $b['sort'] <=> $a['sort'])
            ->map(fn (array $chain): array => ['key' => $chain['key'], 'versions' => $chain['versions']])
            ->values()
            ->all();
    }

    /**
     * @param  callable(EvaluationSheetExport): array<string, mixed>  $sheetEntry
     * @return array<string, mixed>
     */
    protected function version(SchoolClass $class, AssessmentMoment $moment, callable $sheetEntry): array
    {
        $readings = null;

        if (! $moment->isInterim()) {
            $readings = [];

            foreach ([$moment->periodSheet, $moment->accumulatedSheet] as $sheet) {
                if ($sheet !== null) {
                    $readings[] = $sheetEntry($sheet);
                }
            }
        }

        return [
            ...$this->summary($moment),
            'readings' => $readings,
            'interim' => $moment->interimAssessment === null ? null : [
                'ulid' => $moment->interimAssessment->ulid,
                'name' => $moment->interimAssessment->name,
            ],
        ];
    }

    /**
     * Os campos de um momento que qualquer ecrã usa.
     *
     * @return array<string, mixed>
     */
    public function summary(AssessmentMoment $moment): array
    {
        $periodLabel = $this->periodLabel($moment);

        return [
            'ulid' => $moment->ulid,
            'kind' => $moment->kind->value,
            'kind_label' => $moment->kind->displayLabel($periodLabel),
            'title' => $moment->label,
            'period_label' => $periodLabel,
            'reference_date' => $moment->reference_date->toDateString(),
            'interval_starts_on' => $moment->interval_starts_on->toDateString(),
            'interval_ends_on' => $moment->interval_ends_on->toDateString(),
            ...$this->customInterval($moment),
            'confirmed_at' => $moment->confirmed_at->toIso8601String(),
            'confirmed_by' => $moment->confirmer?->name,
            'origin' => $moment->origin->value,
            'origin_label' => $moment->origin->label(),
            'version' => $moment->version,
            'status' => $moment->status->value,
            'status_label' => $moment->status->label(),
            'is_valid' => $moment->isValid(),
            'is_annulled' => $moment->isAnnulled(),
            // Se este momento preservou a avaliação contínua do Quadro
            // Síntese (só o final do ano, e só quando pôde ser construída).
            'has_synthesis' => $moment->hasSynthesis(),
            'superseded_at' => $moment->superseded_at?->toIso8601String(),
            'rectification_reason' => $moment->rectification_reason,
            // A AUTORIA ORIGINAL: quem confirmou a versão 1 da cadeia. Null só
            // num momento restaurado cuja autoria não foi possível associar.
            'original_author' => $this->originalAuthor($moment),
            // QUEM RETIFICOU esta versão (as retificações são versões ≥ 2) e
            // quando. Null na versão original.
            'rectified_by' => $moment->rectifies_id === null ? null : $moment->confirmer?->name,
            'rectified_at' => $moment->rectifies_id === null ? null : $moment->confirmed_at->toIso8601String(),
            'annulled_at' => $moment->annulled_at?->toIso8601String(),
            'annulled_by' => $moment->annuller?->name,
            'annulment_reason' => $moment->annulment_reason,
            // Só num registo anterior à consolidação histórica (só tem o cabeçalho, e o que o
            // conteúdo não diz sozinho — os critérios da altura — nunca ficou registado): os
            // momentos que nunca estiveram nesse caso respondem exatamente o que sempre responderam.
            ...($moment->isLegacy() ? ['is_legacy' => true, 'legacy_note' => $this->legacyNote($moment)] : []),
            ...$this->criteria($moment),
        ];
    }

    /**
     * O que um momento convertido NÃO tem, dito em poucas palavras.
     */
    protected function legacyNote(AssessmentMoment $moment): ?string
    {
        if (! $moment->isLegacy()) {
            return null;
        }

        $what = match (true) {
            $moment->isInterim() => 'só existe a fotografia da altura',
            $moment->period_sheet_id !== null => 'só existe a leitura do período',
            default => 'só existe a leitura acumulada do ano',
        };

        return "Guardado antes da consolidação histórica: {$what}; os critérios da altura não ficaram registados.";
    }

    /**
     * O INTERVALO PRÓPRIO, dito pelo servidor para os ecrãs nunca compararem
     * datas: `has_custom_interval` é a pergunta, e os rótulos já vêm escritos.
     * Lê-se da pauta congelada — é ela que diz que foi lida por um intervalo —
     * e nunca do período de hoje.
     *
     * @return array{has_custom_interval: bool, interval_label: string|null, circumscribed_reading_label: string|null, accumulated_reading_label: string|null}
     */
    protected function customInterval(AssessmentMoment $moment): array
    {
        if ($moment->periodSheet?->hasCustomInterval() !== true) {
            return [
                'has_custom_interval' => false,
                'interval_label' => null,
                'circumscribed_reading_label' => null,
                'accumulated_reading_label' => null,
            ];
        }

        return [
            'has_custom_interval' => true,
            'interval_label' => AssessmentInterval::label($moment->interval_starts_on, $moment->interval_ends_on),
            'circumscribed_reading_label' => 'Leitura circunscrita ao intervalo',
            'accumulated_reading_label' => AssessmentInterval::accumulatedReadingLabel($moment->interval_ends_on),
        ];
    }

    protected function originalAuthor(AssessmentMoment $moment): ?string
    {
        if ($moment->root_id === null) {
            return $moment->confirmer?->name;
        }

        return $moment->root?->confirmer?->name;
    }

    /**
     * O que mudou nos CRITÉRIOS desta versão em relação à anterior, tal como a
     * fundamentação o registou ao retificar. Só as retificações a partir da
     * fundamentação v2 o dizem; nas outras `criteria_comparable` é null («não
     * sabemos»), e nunca «sim» por omissão.
     *
     * @return array{criteria_changes: list<array{code: string, label: string}>, criteria_comparable: bool|null}
     */
    protected function criteria(AssessmentMoment $moment): array
    {
        $block = $moment->basis['rectification'] ?? null;

        if ($moment->rectifies_id === null || ! is_array($block) || ! is_array($block['changed'] ?? null)) {
            return ['criteria_changes' => [], 'criteria_comparable' => null];
        }

        $changes = [];

        foreach ($block['changed'] as $code) {
            $changes[] = ['code' => (string) $code, 'label' => AssessmentMomentBasis::changeLabel((string) $code)];
        }

        return ['criteria_changes' => $changes, 'criteria_comparable' => $changes === []];
    }

    /**
     * A faixa de uma pauta guardada aberta: o momento a que pertence, a
     * leitura que mostra e, se foi substituída, a versão válida.
     *
     * @return array<string, mixed>|null null nas pautas guardadas antes da consolidação
     */
    public function bannerForSheet(EvaluationSheetExport $export): ?array
    {
        $moment = AssessmentMoment::query()
            ->where(fn ($query) => $query->where('period_sheet_id', $export->id)->orWhere('accumulated_sheet_id', $export->id))
            ->with(['periodSheet', 'accumulatedSheet', 'confirmer', 'annuller', 'root.confirmer'])
            ->first();

        if ($moment === null) {
            return null;
        }

        $isPeriod = (int) $moment->period_sheet_id === (int) $export->id;
        $other = $isPeriod ? $moment->accumulatedSheet : $moment->periodSheet;

        $valid = $this->validVersionOf($moment);
        $validSheet = $valid === null ? null : ($isPeriod ? $valid->periodSheet : $valid->accumulatedSheet);

        return [
            ...$this->summary($moment),
            'reading' => $export->scope->value,
            'reading_label' => $this->readingLabel($moment, $isPeriod),
            'other_reading' => $other === null ? null : [
                'ulid' => $other->ulid,
                'scope_label' => $other->scope->label(),
                // Como o texto da ligação diz a outra leitura («Ver a leitura acumulada do ano»).
                'reading_label' => $this->readingLabel($moment, ! $isPeriod),
            ],
            'valid_version' => $this->validVersionLink($moment, $valid, $validSheet?->ulid, null),
            'superseded_by' => $this->supersededBy($moment),
            'chain_annulment' => $this->chainAnnulment($moment),
        ];
    }

    /** A leitura circunscrita ou acumulada de um momento, dita pelo que ele é. */
    protected function readingLabel(AssessmentMoment $moment, bool $circumscribed): string
    {
        if ($moment->periodSheet?->hasCustomInterval() === true) {
            return $circumscribed ? 'Leitura circunscrita ao intervalo' : AssessmentInterval::accumulatedReadingLabel($moment->interval_ends_on);
        }

        return $circumscribed ? 'Leitura circunscrita ao período' : 'Leitura acumulada do ano';
    }

    /**
     * A etiqueta de uma avaliação intercalar.
     *
     * @return array<string, mixed>|null null nas anteriores à consolidação
     */
    public function bannerForInterim(InterimAssessment $interim): ?array
    {
        $moment = AssessmentMoment::query()
            ->where('interim_assessment_id', $interim->id)
            ->with(['confirmer', 'annuller', 'root.confirmer'])
            ->first();

        if ($moment === null) {
            return null;
        }

        $valid = $this->validVersionOf($moment);

        return [
            ...$this->summary($moment),
            'valid_version' => $this->validVersionLink($moment, $valid, null, $valid?->interimAssessment?->ulid),
            'superseded_by' => $this->supersededBy($moment),
            'chain_annulment' => $this->chainAnnulment($moment),
        ];
    }

    protected function validVersionOf(AssessmentMoment $moment): ?AssessmentMoment
    {
        return AssessmentMoment::query()
            ->inChainOf($moment)
            ->where('status', AssessmentMomentStatus::Valid->value)
            ->with(['periodSheet', 'accumulatedSheet', 'interimAssessment'])
            ->first();
    }

    /**
     * Para onde ir a partir de uma versão substituída. Null na versão válida.
     *
     * @return array<string, mixed>|null
     */
    protected function validVersionLink(AssessmentMoment $moment, ?AssessmentMoment $valid, ?string $sheetUlid, ?string $interimUlid): ?array
    {
        if ($valid === null || $moment->isValid()) {
            return null;
        }

        return [
            'ulid' => $valid->ulid,
            'version' => $valid->version,
            'sheet_ulid' => $sheetUlid,
            'interim_ulid' => $interimUlid,
        ];
    }

    /**
     * Numa versão SUBSTITUÍDA cuja cadeia acabou anulada: a anulação, para a
     * faixa dizer que o momento deixou de valer. Null na própria versão anulada
     * (já o diz) e quando a cadeia não foi anulada.
     *
     * @return array<string, mixed>|null
     */
    protected function chainAnnulment(AssessmentMoment $moment): ?array
    {
        if ($moment->isAnnulled() || $moment->isValid()) {
            return null;
        }

        $annulled = AssessmentMoment::query()
            ->inChainOf($moment)
            ->where('status', AssessmentMomentStatus::Annulled->value)
            ->with('annuller')
            ->first();

        return $annulled === null ? null : [
            'version' => $annulled->version,
            'reason' => $annulled->annulment_reason,
            'annulled_at' => $annulled->annulled_at?->toIso8601String(),
            'annulled_by' => $annulled->annuller?->name,
        ];
    }

    /**
     * A retificação que substituiu esta versão, com o motivo que a justificou.
     *
     * @return array<string, mixed>|null
     */
    protected function supersededBy(AssessmentMoment $moment): ?array
    {
        $next = AssessmentMoment::query()->where('rectifies_id', $moment->id)->with('confirmer')->first();

        return $next === null ? null : [
            'version' => $next->version,
            'reason' => $next->rectification_reason,
            'confirmed_at' => $next->confirmed_at->toIso8601String(),
            'confirmed_by' => $next->confirmer?->name,
        ];
    }

    /** O período, tal como o conteúdo congelado o diz. */
    protected function periodLabel(AssessmentMoment $moment): ?string
    {
        $payload = ($moment->periodSheet ?? $moment->accumulatedSheet)?->payload;

        if (is_array($payload)) {
            return isset($payload['period']['label']) ? (string) $payload['period']['label'] : null;
        }

        $snapshot = $moment->interimAssessment?->snapshot;

        return is_array($snapshot) && isset($snapshot['period']['label_snapshot'])
            ? (string) $snapshot['period']['label_snapshot']
            : null;
    }
}
