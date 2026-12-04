<?php

namespace App\Services\Assessment\Moments;

use App\Models\SchoolClass;
use App\Services\Assessment\BuildClassSynopsis;
use App\Support\Hashing\CanonicalPayload;
use Throwable;

/**
 * A AVALIAÇÃO CONTÍNUA DO QUADRO SÍNTESE, congelada no momento do final do ano
 * (product-direction §3, E08).
 *
 * NENHUM CÁLCULO NOVO. Lê-se `BuildClassSynopsis` — o mesmo motor que o ecrã do
 * Quadro Síntese usa — e copia-se, literalmente, o que ele diz da avaliação
 * contínua: por aluno, o resultado global e por domínio, com a contribuição de
 * cada unidade (valor, peso, se contou).
 *
 * AUTOSSUFICIENTE. Rótulos de unidades, nomes de domínios e identificação dos
 * alunos viajam como cópias literais: abrir o documento nunca lê nada vivo, e
 * renomear uma unidade depois não reescreve o que foi consolidado.
 *
 * NUNCA INVENTA. Se não há resultados formais de onde o ler (turma sem perfil,
 * sem unidades ou sem alunos com resultado), devolve null e o momento cria-se
 * na mesma sem síntese; a interface diz que a avaliação contínua não ficou
 * registada.
 *
 * Só listas e valores escalares: as chaves numéricas de um mapa não sobrevivem
 * a uma coluna JSON do MySQL, e o hash canónico tem de se manter.
 */
class CaptureYearSynthesis
{
    /** A forma deste documento. Só cresce. */
    public const VERSION = 1;

    public function __construct(protected BuildClassSynopsis $synopsis) {}

    /**
     * @return array{synthesis: array<string, mixed>, hash: string}|null
     */
    public function capture(SchoolClass $class): ?array
    {
        try {
            $read = $this->synopsis->for($class);
        } catch (Throwable) {
            return null;
        }

        $units = $read['continuous']['units'] ?? [];

        if ($units === [] || $read['students'] === []) {
            return null;
        }

        $domains = [];
        foreach ($read['domains'] as $domain) {
            $domains[(int) $domain['domain_id']] = (string) $domain['name'];
        }

        $document = [
            'version' => self::VERSION,
            'weights_declared' => (bool) $read['continuous']['weights_declared'],
            'units' => array_map(fn (array $unit): array => [
                'label' => (string) $unit['label'],
                'weight_percent' => $unit['weight_percent'] === null ? null : (string) $unit['weight_percent'],
            ], array_values($units)),
            'domains' => array_values(array_map(fn (string $name): array => ['name' => $name], $domains)),
            'students' => [],
        ];

        foreach ($read['students'] as $student) {
            $continuous = $student['continuous'] ?? null;

            if ($continuous === null) {
                continue;
            }

            $byDomain = [];
            foreach ($student['continuous_domains'] ?? [] as $domainId => $reading) {
                if (isset($domains[(int) $domainId])) {
                    $byDomain[] = ['name' => $domains[(int) $domainId], ...$this->reading($reading)];
                }
            }

            $document['students'][] = [
                'enrollment_id' => (int) $student['enrollment_id'],
                'class_number' => $student['class_number'] ?? null,
                'name' => (string) $student['name'],
                ...$this->reading($continuous),
                'domains' => $byDomain,
            ];
        }

        if ($document['students'] === []) {
            return null;
        }

        return ['synthesis' => $document, 'hash' => CanonicalPayload::hash($document)];
    }

    /**
     * Uma leitura contínua (global ou de um domínio), sem nada vivo.
     *
     * @param  array<string, mixed>  $reading
     * @return array<string, mixed>
     */
    protected function reading(array $reading): array
    {
        return [
            'value' => $reading['normalized_value'] ?? null,
            'proposal' => $reading['proposal']['value'] ?? null,
            'level' => $this->level($reading['level'] ?? null),
            'decision' => $this->decision($reading['decision'] ?? null),
            'units' => array_map(fn (array $part): array => [
                'label' => (string) $part['label'],
                'weight_percent' => $part['weight_percent'] === null ? null : (string) $part['weight_percent'],
                'value' => $part['normalized_value'] ?? null,
                'counted' => (bool) $part['counted'],
            ], array_values($reading['units'] ?? [])),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $level
     * @return array{code: string, label: string}|null
     */
    protected function level(?array $level): ?array
    {
        return $level === null ? null : ['code' => (string) $level['code'], 'label' => (string) $level['label']];
    }

    /**
     * @param  array<string, mixed>|null  $decision
     * @return array<string, mixed>|null
     */
    protected function decision(?array $decision): ?array
    {
        if ($decision === null) {
            return null;
        }

        return [
            'status' => (string) $decision['status'],
            'level' => $this->level($decision['final'] ?? null),
            'value' => $decision['final_value'] ?? null,
        ];
    }
}
