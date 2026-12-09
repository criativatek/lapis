<?php

namespace App\Actions\Accompaniments;

use App\Models\Accompaniment;
use App\Models\User;
use App\Services\Audit\AuditLog;

/**
 * Escreve a finalidade e a informação partilhada de um acompanhamento. Só quem
 * acompanha o faz (AccompanimentPolicy::updateContent). A auditoria diz QUE campos
 * mudaram, nunca o que lá está.
 */
class UpdateAccompanimentContent
{
    public function __construct(protected AuditLog $audit) {}

    public function update(Accompaniment $accompaniment, User $by, ?string $purpose, ?string $sharedNote): Accompaniment
    {
        $accompaniment->purpose = $this->nullIfBlank($purpose);
        $accompaniment->shared_note = $this->nullIfBlank($sharedNote);

        $changed = array_values(array_intersect(['purpose', 'shared_note'], array_keys($accompaniment->getDirty())));

        if ($changed === []) {
            return $accompaniment;
        }

        $accompaniment->save();

        $this->audit->record(
            'accompaniment.updated',
            $accompaniment,
            causer: $by,
            summary: __('Acompanhamento atualizado.'),
            properties: ['fields' => $changed],
        );

        return $accompaniment;
    }

    private function nullIfBlank(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $value;
    }
}
