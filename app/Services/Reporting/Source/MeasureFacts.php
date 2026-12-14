<?php

namespace App\Services\Reporting\Source;

use App\Models\Intervention;
use App\Models\InterventionReview;
use App\Models\Organization;
use App\Support\Interventions\CurricularAdaptationContent;
use App\Support\Interventions\LegalFrameworkResolver;
use App\Support\Interventions\MeasureReferences;
use App\Support\Interventions\PedagogicalText;

/**
 * OS FACTOS DE UMA MEDIDA PARA UM DOCUMENTO — os mesmos na síntese de avaliação e no relatório
 * individual (docs/domain-model.md §10.17). Só o que foi registado: nada aqui se deduz nem se
 * calcula, e o que falta vem em falta.
 *
 * As exceções à aplicação não se leem aqui: junta-as quem chama, pelo leitor único delas, que é
 * quem sabe a quem as pode dar.
 */
final class MeasureFacts
{
    public function __construct(private readonly LegalFrameworkResolver $frameworks) {}

    /**
     * @param  bool  $detail  quem escreve o documento lê o pormenor e as revisões desta medida
     * @return array<string, mixed>
     */
    public function row(Intervention $intervention, Organization $organization, ?string $from, ?string $to, bool $detail): array
    {
        // «Designação (nível) · referência», na redação da data de início da medida
        // (contributo 3) — a mesma leitura do Mapa de Medidas. Um documento finalizado
        // guarda o seu texto e não volta a ler isto.
        $framework = $this->frameworks->for($organization, $intervention->started_on);
        $references = MeasureReferences::forIntervention($intervention, $framework);
        $designations = array_map(
            fn (array $row): string => ($row['level_label'] === null ? $row['label'] : $row['label'].' ('.$row['level_label'].')').($row['reference'] === null ? '' : ' · '.$row['reference']),
            array_values(array_filter($references, fn (array $row): bool => $row['kind'] !== 'adaptation')),
        );
        $adaptation = array_values(array_filter($references, fn (array $row): bool => $row['kind'] === 'adaptation'))[0] ?? null;

        $reviews = $intervention->reviews
            ->filter(fn (InterventionReview $review): bool => ($from === null || $review->reviewed_on->toDateString() >= $from)
                && ($to === null || $review->reviewed_on->toDateString() <= $to))
            ->sortBy(fn (InterventionReview $review): string => $review->reviewed_on->toDateString().'|'.str_pad((string) $review->getKey(), 12, '0', STR_PAD_LEFT))
            ->values();

        return [
            'ulid' => $intervention->ulid,
            'designation' => implode('; ', $designations),
            'adaptation' => $adaptation === null ? null : MeasureReferences::text($adaptation),
            'target' => $intervention->target_type->value,
            'status_label' => $intervention->status->label(),
            'started_on' => $intervention->started_on->toDateString(),
            'expected_end_on' => $intervention->expected_end_on?->toDateString(),
            'concluded_on' => $intervention->concluded_on?->toDateString(),
            'detail' => $detail,
            'strategy' => $detail ? PedagogicalText::meaningful($intervention->strategy_label) : null,
            // O bloco «Adaptação curricular» (EE06), como a estratégia: só com o pormenor.
            'curricular_adaptation' => $detail ? CurricularAdaptationContent::for($intervention) : null,
            'reviews' => $detail ? array_values($reviews->map(fn (InterventionReview $review): array => [
                'date' => $review->reviewed_on->toDateString(),
                'implementation_label' => $review->implementation?->label(),
                'effectiveness_label' => $review->effectiveness?->label(),
                'adequacy_label' => $review->adequacy?->label(),
                'decision_label' => $review->decision?->label(),
                'notes' => trim((string) $review->notes) === '' ? null : trim((string) $review->notes),
            ])->all()) : [],
            // Só quem escreve as pode ler é que as recebe; `withheld` diz que podia haver o que
            // não se lê — e é verdade haja ou não alguma.
            'exceptions' => [],
            'exceptions_withheld' => false,
        ];
    }
}
