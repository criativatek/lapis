<?php

namespace App\Domain\Records;

use App\Models\RecordMaterialPreference;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * O CATÁLOGO DE MATERIAIS DO SISTEMA (Fase 1, decisão Q3; desenho técnico §3.1). Em código: não
 * é preciso configurar nada antes de registar uma falta de material. Cada professor pode ocultar,
 * reordenar e acrescentar materiais seus (RecordMaterialPreference), dentro da organização atual.
 *
 * As chaves são estáveis e viajam nas cópias; os rótulos são os que o professor vê. Um registo
 * guarda o rótulo do momento (EvidenceRecordMaterial::label), por isso mudar um rótulo aqui
 * nunca reescreve o histórico.
 */
final class MaterialCatalogue
{
    public const string CUSTOM_PREFIX = 'custom:';

    public const int LABEL_MAX = 80;

    /** @var array<string, string> chave → rótulo, pela ordem do catálogo */
    public const array MATERIALS = [
        'textbook' => 'Manual escolar',
        'daily_notebook' => 'Caderno diário',
        'workbook' => 'Caderno de atividades',
        'reading_book' => 'Livro de leitura',
        'writing_materials' => 'Material de escrita',
        'binder' => 'Dossiê',
        'worksheet' => 'Ficha de trabalho',
        'calculator' => 'Calculadora',
        'digital_kit_laptop' => 'Kit digital — computador portátil',
        'charger' => 'Carregador',
        'tablet' => 'Tablet',
        'visual_arts_materials' => 'Material de Educação Visual',
        'physical_education_kit' => 'Equipamento de Educação Física',
        'other' => 'Outro material',
    ];

    /**
     * O material dentro de uma frase, com o artigo: «o manual escolar», «a calculadora». Um
     * material acrescentado pelo professor não tem género conhecido: vai entre aspas, sem artigo.
     */
    public static function inSentence(string $key, string $label): string
    {
        $article = match ($key) {
            'worksheet', 'calculator' => 'a ',
            'other' => '',
            default => self::isCatalogueKey($key) ? 'o ' : null,
        };

        if ($article === null) {
            return '«'.$label.'»';
        }

        return $article.mb_strtolower(mb_substr($label, 0, 1)).mb_substr($label, 1);
    }

    public static function isCatalogueKey(string $key): bool
    {
        return array_key_exists($key, self::MATERIALS);
    }

    public static function isCustomKey(string $key): bool
    {
        return str_starts_with($key, self::CUSTOM_PREFIX) && Str::isUlid(substr($key, strlen(self::CUSTOM_PREFIX)));
    }

    public static function newCustomKey(): string
    {
        return self::CUSTOM_PREFIX.Str::ulid()->toBase32();
    }

    /**
     * A lista efetiva de um professor na organização atual: o catálogo pela sua ordem, sem os
     * que ocultou, com a ordem que escolheu (`position`, quando a definiu) e os materiais que
     * acrescentou no fim (ou na posição que lhes deu).
     *
     * @return list<array{key: string, label: string, custom: bool}>
     */
    public static function effectiveFor(User $user): array
    {
        $preferences = self::preferencesOf($user);
        $items = [];
        $index = 0;

        foreach (self::MATERIALS as $key => $label) {
            $index++;
            $preference = $preferences[$key] ?? null;

            if ($preference !== null && $preference->hidden) {
                continue;
            }

            $items[] = ['key' => $key, 'label' => $label, 'custom' => false, 'rank' => self::rank($preference, $index)];
        }

        foreach ($preferences as $key => $preference) {
            if (! self::isCustomKey($key) || $preference->hidden || trim((string) $preference->label) === '') {
                continue;
            }

            $items[] = ['key' => $key, 'label' => trim((string) $preference->label), 'custom' => true, 'rank' => self::rank($preference, 1000 + $preference->id)];
        }

        usort($items, fn (array $left, array $right): int => $left['rank'] <=> $right['rank']);

        return array_map(fn (array $item): array => ['key' => $item['key'], 'label' => $item['label'], 'custom' => $item['custom']], $items);
    }

    /**
     * Todas as chaves que um registo deste professor pode levar, COM as que ocultou: ocultar é
     * apresentação, e corrigir um registo antigo nunca pode falhar por isso.
     *
     * @return array<string, string> chave → rótulo
     */
    public static function selectableFor(User $user): array
    {
        $selectable = self::MATERIALS;

        foreach (self::preferencesOf($user) as $key => $preference) {
            if (self::isCustomKey($key) && trim((string) $preference->label) !== '') {
                $selectable[$key] = trim((string) $preference->label);
            }
        }

        return $selectable;
    }

    /**
     * @return array<string, RecordMaterialPreference>
     */
    private static function preferencesOf(User $user): array
    {
        return RecordMaterialPreference::query()
            ->where('user_id', $user->getKey())
            ->orderBy('id')
            ->get()
            ->keyBy('material_key')
            ->all();
    }

    private static function rank(?RecordMaterialPreference $preference, int $default): int
    {
        return $preference !== null && $preference->position > 0 ? $preference->position : $default;
    }
}
