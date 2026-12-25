<?php

namespace App\Actions\DataImports;

use App\Models\Organization;
use App\Models\RecordMaterialPreference;
use App\Models\User;

/**
 * Schema v57 (Fase 1 dos registos) — a personalização do catálogo de materiais que o ficheiro
 * traz, escrita para a conta que confirma o restauro, na organização de destino (como as marcas
 * nas etiquetas do sistema, WriteDiaryTags). Só ACRESCENTA: um material para o qual a pessoa já
 * fez uma escolha neste destino fica como está — um restauro nunca desfaz uma preferência.
 */
class WriteRecordMaterialPreferences
{
    /**
     * @param  array<int, array<string, mixed>>  $preferences  the snapshot's validated rows
     */
    public function write(array $preferences, Organization $organization, User $actor): int
    {
        if ($preferences === []) {
            return 0;
        }

        // The materials this person already has a choice for here.
        $taken = [];

        foreach (RecordMaterialPreference::query()
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $actor->getKey())
            ->pluck('material_key') as $existingKey) {
            $taken[(string) $existingKey] = true;
        }

        $created = 0;

        foreach ($preferences as $preference) {
            $key = (string) $preference['material_key'];

            if (isset($taken[$key])) {
                continue;
            }

            $row = new RecordMaterialPreference;
            $row->forceFill([
                'organization_id' => $organization->getKey(),
                'user_id' => $actor->getKey(),
                'material_key' => $key,
                'label' => $preference['label'],
                'hidden' => (bool) $preference['hidden'],
                'position' => (int) $preference['position'],
            ])->save();

            $taken[$key] = true;
            $created++;
        }

        return $created;
    }
}
