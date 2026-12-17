<?php

namespace App\Support\Interventions;

use App\Models\Intervention;
use App\Models\InterventionReadingAnchor;

/**
 * The base `intervention.created` / `intervention.updated` property set,
 * shared by every writer of that event.
 *
 * Before this existed, `InterventionController::record()` and
 * `ApplyCharacterisationImport::createInterventions()` each built the audit
 * payload by hand, and drifted: the import's shape omitted `target_type`,
 * `participants`, `intervention_type` and `status` that the controller's path
 * always carried. Nothing pinned either shape, so nothing caught it. This
 * class is the one place both now read the base shape from — a caller merges
 * ITS OWN extra keys on top (`created_batch_ulid`, `import_batch_ulid`, …),
 * which is exactly the only thing that legitimately differs between the two
 * paths.
 */
final class InterventionAuditProperties
{
    /**
     * @return array<string, mixed>
     */
    public static function base(Intervention $intervention): array
    {
        // Uma medida ancorada no aluno (E13, incremento F) diz a âncora em ids, nunca
        // em texto: o acompanhamento e o aluno, sem nomes nem conteúdo.
        if ($intervention->isStudentAnchored()) {
            return [
                'anchor' => 'accompaniment',
                'accompaniment_id' => (int) $intervention->accompaniment_id,
                'student_id' => (int) $intervention->student_id,
                'intervention_type' => $intervention->intervention_type?->value,
                'status' => $intervention->status->value,
            ];
        }

        return [
            'class_id' => (int) $intervention->class_id,
            'target_type' => $intervention->target_type->value,
            'participants' => $intervention->participants()->count(),
            'intervention_type' => $intervention->intervention_type?->value,
            'status' => $intervention->status->value,
        ];
    }

    /**
     * O que a auditoria da criação diz de uma âncora de leitura (E17, P2): só ids, o critério e uma
     * contagem — nunca um valor, uma banda, um nome nem uma data de aluno.
     *
     * @return array<string, mixed>
     */
    public static function readingAnchor(?InterventionReadingAnchor $anchor): array
    {
        if ($anchor === null) {
            return [];
        }

        return ['reading_anchor' => [
            'source_kind' => $anchor->source_kind->value,
            'criterion' => $anchor->criterion->value,
            'assessment_moment_id' => $anchor->assessment_moment_id === null ? null : (int) $anchor->assessment_moment_id,
            'domain_id' => $anchor->domain_id === null ? null : (int) $anchor->domain_id,
            'students' => is_array($anchor->student_values) ? count($anchor->student_values) : null,
        ]];
    }
}
