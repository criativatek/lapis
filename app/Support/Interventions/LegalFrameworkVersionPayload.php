<?php

namespace App\Support\Interventions;

use App\Models\InterventionType;

/**
 * One version of a legal framework as the UI consumes it.
 *
 * The forms do not receive «the» catalogue; they receive every version that
 * can apply, each with its own dates and its own lists, and pick by the start
 * date the teacher typed. That is what lets a measure planned for January be
 * offered the January list while today's list is still the 2026 one — and
 * keeps the decision about WHICH list on the server's side of the line: the
 * client only compares a date with a window the server wrote.
 */
final class LegalFrameworkVersionPayload
{
    /**
     * @return array{code: string, title: string, legal_reference: string, wording: string, status: string, valid_from: ?string, valid_until: ?string, supportMeasureLevels: array<int, mixed>, evaluationAdaptations: array<int, mixed>, types?: array<int, array<string, mixed>>, entries?: list<array<string, mixed>>}
     */
    public static function for(InterventionLegalFramework $framework, bool $withTypes = false): array
    {
        $payload = [
            'code' => $framework->code(),
            'title' => $framework->title(),
            'legal_reference' => $framework->legalReference(),
            'wording' => $framework->wording(),
            'status' => $framework->status()->value,
            'valid_from' => $framework->validFrom()?->toDateString(),
            'valid_until' => $framework->validUntil()?->toDateString(),
            'supportMeasureLevels' => $framework->supportMeasureLevels(),
            'evaluationAdaptations' => $framework->evaluationAdaptations(),
        ];

        if ($withTypes) {
            $payload['types'] = InterventionType::catalogue($framework);
            // What this wording names that no pedagogical type stands for —
            // drawn by the picker beside the types (MeasureCatalogue).
            $payload['entries'] = MeasureCatalogue::entries($framework);
        }

        return $payload;
    }
}
