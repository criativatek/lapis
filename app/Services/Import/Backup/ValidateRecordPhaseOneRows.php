<?php

namespace App\Services\Import\Backup;

use App\Domain\Records\MaterialCatalogue;
use App\Domain\Records\QuickPhraseLibrary;
use App\Models\DisciplinarySeverity;
use App\Models\EvidenceKind;
use App\Models\UnavailabilityReason;
use Illuminate\Support\Str;

/**
 * Schema v57 (Fase 1 dos registos) — os campos novos de cada `evidence_records[]` e a coleção
 * `record_material_preferences`. Separado de ValidateBackupPayload só para o manter analisável.
 *
 * Tudo aqui é ADITIVO e degrada em silêncio: um valor que esta versão não reconhece cai sozinho
 * (uma frase desconhecida, um material malformado, um motivo fora da lista), nunca o registo.
 * Ausente num backup ≤56 ⇒ null / nenhum material / nenhuma preferência — um registo antigo
 * restaura exatamente como antes.
 */
final class ValidateRecordPhaseOneRows
{
    public const int MATERIALS_MAX = 20;

    public const int PHRASES_MAX = 10;

    /**
     * @param  array<string, mixed>  $row
     * @return array{unavailability_reason: string|null, quick_phrases: list<string>|null, lesson_ulid: string|null, materials: list<array{material_key: string, label: string}>, severity_scheme: string|null}
     */
    public function evidenceFields(array $row, EvidenceKind $kind): array
    {
        $reason = $kind === EvidenceKind::EquipmentUnavailable
            ? UnavailabilityReason::tryFrom(is_string($row['unavailability_reason'] ?? null) ? $row['unavailability_reason'] : '')?->value
            : null;

        $lessonUlid = $row['lesson_ulid'] ?? null;

        return [
            'unavailability_reason' => $reason,
            'quick_phrases' => $this->phrases($row['quick_phrases'] ?? null, $kind),
            'lesson_ulid' => is_string($lessonUlid) && Str::isUlid($lessonUlid) ? $lessonUlid : null,
            'materials' => $kind->carriesMaterials() ? $this->materials($row['materials'] ?? null) : [],
            // Só um esquema conhecido, e só numa ocorrência disciplinar; qualquer outro valor (ou
            // um backup ≤54) é a leitura histórica.
            'severity_scheme' => $kind === EvidenceKind::Incident && ($row['severity_scheme'] ?? null) === DisciplinarySeverity::CURRENT_SCHEME
                ? DisciplinarySeverity::CURRENT_SCHEME
                : null,
        ];
    }

    /**
     * As ligações advertência ↔ facto: dois ulids distintos e o autor. Uma linha malformada ou
     * repetida cai sem ruído — a regra de fundo (os dois registos novos e válidos) aplica-se ao
     * escrever, e o que cai então conta no resumo.
     *
     * @return list<array{consequence_ulid: string, fact_ulid: string, created_by_email: string|null}>
     */
    public function consequences(mixed $rowsIn): array
    {
        if (! is_array($rowsIn)) {
            return [];
        }

        $valid = [];

        foreach ($rowsIn as $row) {
            $consequence = is_array($row) ? ($row['consequence_ulid'] ?? null) : null;
            $fact = is_array($row) ? ($row['fact_ulid'] ?? null) : null;

            if (! is_string($consequence) || ! is_string($fact) || ! Str::isUlid($consequence) || ! Str::isUlid($fact)
                || $consequence === $fact || isset($valid[$fact])) {
                continue;
            }

            $email = $row['created_by_email'] ?? null;

            $valid[$fact] = [
                'consequence_ulid' => $consequence,
                'fact_ulid' => $fact,
                'created_by_email' => is_string($email) && $email !== '' ? $email : null,
            ];
        }

        return array_values($valid);
    }

    /**
     * As preferências do exportador sobre o catálogo de materiais. Uma linha malformada cai sem
     * ruído: é uma preferência de apresentação.
     *
     * @return list<array{material_key: string, label: string|null, hidden: bool, position: int}>
     */
    public function preferences(mixed $rowsIn): array
    {
        if (! is_array($rowsIn)) {
            return [];
        }

        $valid = [];

        foreach ($rowsIn as $row) {
            $key = is_array($row) ? ($row['material_key'] ?? null) : null;

            if (! is_string($key) || isset($valid[$key]) || ! $this->isMaterialKey($key)) {
                continue;
            }

            $label = is_string($row['label'] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $row['label'])) : '';
            $custom = MaterialCatalogue::isCustomKey($key);
            $position = $row['position'] ?? 0;

            // Um material acrescentado precisa do seu nome; os do catálogo têm-no no código.
            if (($custom && ($label === '' || mb_strlen($label) > MaterialCatalogue::LABEL_MAX))
                || ! is_bool($row['hidden'] ?? false) || ! is_int($position) || $position < 0 || $position > 65535) {
                continue;
            }

            $valid[$key] = [
                'material_key' => $key,
                'label' => $custom ? $label : null,
                'hidden' => ($row['hidden'] ?? false) === true,
                'position' => $position,
            ];
        }

        return array_values($valid);
    }

    /**
     * @return list<string>|null
     */
    private function phrases(mixed $phrases, EvidenceKind $kind): ?array
    {
        if (! is_array($phrases)) {
            return null;
        }

        $known = QuickPhraseLibrary::keysFor($kind);
        $valid = [];

        foreach ($phrases as $key) {
            if (is_string($key) && in_array($key, $known, true) && ! in_array($key, $valid, true)) {
                $valid[] = $key;
            }
        }

        $valid = array_slice($valid, 0, self::PHRASES_MAX);

        return $valid === [] ? null : $valid;
    }

    /**
     * @return list<array{material_key: string, label: string}>
     */
    private function materials(mixed $materials): array
    {
        if (! is_array($materials)) {
            return [];
        }

        $valid = [];

        foreach ($materials as $material) {
            $key = is_array($material) ? ($material['material_key'] ?? null) : null;
            $label = is_array($material) && is_string($material['label'] ?? null) ? trim($material['label']) : '';

            if (! is_string($key) || ! $this->isMaterialKey($key) || isset($valid[$key])
                || $label === '' || mb_strlen($label) > MaterialCatalogue::LABEL_MAX) {
                continue;
            }

            $valid[$key] = ['material_key' => $key, 'label' => $label];
        }

        return array_slice(array_values($valid), 0, self::MATERIALS_MAX);
    }

    private function isMaterialKey(string $key): bool
    {
        return MaterialCatalogue::isCatalogueKey($key) || MaterialCatalogue::isCustomKey($key);
    }
}
