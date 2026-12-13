<?php

namespace App\Services\Assessment;

use App\Domain\Assessment\Bc;
use App\Models\AssessmentProfileVersion;
use App\Models\ProfileVersionDomain;
use App\Models\Scale;

/**
 * O que difere entre duas versões de um perfil, dito uma só vez: escala,
 * domínios, ponderações e regras de cálculo. Só leitura.
 *
 * Serve a pré-visualização de impacto sobre uma turma (MigrateClassProfile) e a
 * comparação autónoma entre duas versões do mesmo perfil — as duas leem o
 * mesmo documento, por isso nunca discordam sobre o que mudou.
 */
class ProfileVersionComparison
{
    /** @var array<string, string> */
    public const RULE_LABELS = [
        'domain_weight_mode' => 'Ponderação dos domínios',
        'period_result_mode' => 'Resultado do período',
        'accumulated_mode' => 'Resultado acumulado',
        'absence_mode' => 'Faltas',
        'rounding_mode' => 'Arredondamento',
        'rounding_scale' => 'Casas decimais',
        'rounding_stage' => 'Momento do arredondamento',
        'minimum_rules' => 'Regras de mínimos',
    ];

    /** @var array<string, string> */
    public const RULE_VALUE_LABELS = [
        'must_total_100' => 'Soma 100%',
        'weighted_domain_average' => 'Média ponderada dos domínios',
        'simple_domain_average' => 'Média simples dos domínios',
        'weighted_instrument_average' => 'Média ponderada dos instrumentos',
        'all_valid_year_elements' => 'Todos os elementos válidos do ano',
        'weighted_period_average' => 'Média ponderada dos períodos',
        'last_period_only' => 'Apenas o último período',
        'disabled' => 'Desativado',
        'exclude_all' => 'Excluir todas as faltas',
        'exclude_all_warn' => 'Excluir todas as faltas, com aviso',
        'zero_all' => 'Zero em todas as faltas',
        'zero_unjustified_only' => 'Zero só nas faltas injustificadas',
        'half_up' => 'Meio para cima',
        'half_down' => 'Meio para baixo',
        'half_even' => 'Meio para o par',
        'ceil' => 'Para cima',
        'floor' => 'Para baixo',
        'none' => 'Sem arredondamento',
        'final_only' => 'Só no resultado final',
        'each_domain' => 'Em cada domínio',
        'each_stage' => 'Em cada etapa',
    ];

    /**
     * @return array<string, mixed>
     */
    public function summary(AssessmentProfileVersion $version, ?Scale $scale): array
    {
        return [
            'version' => $version->version_number,
            'name' => $version->profile->name,
            'scale' => $scale === null ? null : ['name' => (string) $scale->name, 'kind' => (string) $scale->kind],
            'domains' => $version->domains()->with('domain')->get()
                ->map(fn (ProfileVersionDomain $profileDomain): array => [
                    'name' => (string) $profileDomain->domain->name,
                    'weight' => self::trimZeros((string) $profileDomain->weight_percent),
                ])
                ->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function compare(?AssessmentProfileVersion $from, AssessmentProfileVersion $to): array
    {
        $toDomains = $to->domains()->with('domain')->get();
        $fromDomains = $from === null ? collect() : $from->domains()->with('domain')->get();

        $fromByDomain = $fromDomains->keyBy('domain_id');
        $toByDomain = $toDomains->keyBy('domain_id');

        // Union by domain: the target's own order first, then what only the
        // origin had.
        $union = [];
        foreach ($toDomains as $profileDomain) {
            $union[(int) $profileDomain->domain_id] = (string) $profileDomain->domain->name;
        }
        foreach ($fromDomains as $profileDomain) {
            $union[(int) $profileDomain->domain_id] ??= (string) $profileDomain->domain->name;
        }

        $domains = [];
        $weightsSame = $from !== null;

        foreach ($union as $domainId => $name) {
            $fromWeight = $fromByDomain->get($domainId)?->weight_percent;
            $toWeight = $toByDomain->get($domainId)?->weight_percent;
            $sameWeight = $fromWeight !== null && $toWeight !== null
                && Bc::compare(Bc::of((string) $fromWeight), Bc::of((string) $toWeight)) === 0;

            if (! $sameWeight) {
                $weightsSame = false;
            }

            $domains[] = [
                'name' => $name,
                // O estado, dito pelo servidor: novo (só no destino), removido (só na
                // origem), alterado (nos dois, peso diferente) ou inalterado.
                'status' => $fromWeight === null ? 'new' : ($toWeight === null ? 'removed' : ($sameWeight ? 'unchanged' : 'changed')),
                'from_weight' => $fromWeight === null ? null : self::trimZeros((string) $fromWeight),
                'to_weight' => $toWeight === null ? null : self::trimZeros((string) $toWeight),
                'changed' => ! $sameWeight,
            ];
        }

        $domainsSame = $from !== null
            && $fromByDomain->keys()->sort()->values()->all() === $toByDomain->keys()->sort()->values()->all();

        return [
            'scale_changes' => $from !== null && $from->scale_id !== $to->scale_id,
            'domains_same' => $domainsSame,
            'weights_same' => $domainsSame && $weightsSame,
            'rules_same' => $from !== null && $this->rulesOf($from) === $this->rulesOf($to),
            'domains' => $domains,
        ];
    }

    /**
     * Uma linha por regra de cálculo, já legível: o valor de cada versão e se
     * mudou. É o que a comparação autónoma mostra; a pré-visualização de impacto
     * usa apenas os totais acima.
     *
     * @return list<array{field: string, label: string, from: string|null, to: string, changed: bool}>
     */
    public function ruleRows(?AssessmentProfileVersion $from, AssessmentProfileVersion $to): array
    {
        $fromRules = $from === null ? [] : $this->rulesOf($from);
        $toRules = $this->rulesOf($to);
        $rows = [];

        foreach (array_keys(self::RULE_LABELS) as $field) {
            $fromText = $from === null ? null : $this->ruleText($field, $fromRules[$field] ?? null);
            $toText = $this->ruleText($field, $toRules[$field] ?? null);

            $rows[] = [
                'field' => $field,
                'label' => self::RULE_LABELS[$field],
                'from' => $fromText,
                'to' => $toText,
                'changed' => $fromText !== $toText,
            ];
        }

        return $rows;
    }

    protected function ruleText(string $field, mixed $value): string
    {
        if ($field === 'minimum_rules') {
            return $this->minimumRulesText($value);
        }

        if ($value === null || $value === [] || $value === '') {
            return '—';
        }

        if (is_array($value)) {
            return $this->readable($value);
        }

        return self::RULE_VALUE_LABELS[(string) $value] ?? (string) $value;
    }

    /**
     * As regras de mínimos em texto, nunca JSON cru. O formato é livre (a coluna
     * é do utilizador), por isso lê-se qualquer estrutura: «chave: valor»
     * separados por «; », com as chaves em palavras.
     */
    protected function minimumRulesText(mixed $value): string
    {
        return is_array($value) && $value !== [] ? $this->readable($value) : __('Sem mínimos');
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    protected function readable(array $values): string
    {
        $parts = [];

        foreach ($values as $key => $value) {
            $text = match (true) {
                is_array($value) => '('.$this->readable($value).')',
                is_bool($value) => $value ? __('sim') : __('não'),
                default => (string) $value,
            };

            $parts[] = is_int($key) ? $text : str_replace('_', ' ', (string) $key).': '.$text;
        }

        return implode('; ', $parts);
    }

    /**
     * The calculation rules a version carries, in a form two versions can be
     * compared in.
     *
     * @return array<string, mixed>
     */
    protected function rulesOf(AssessmentProfileVersion $version): array
    {
        return $this->sortedKeys([
            'domain_weight_mode' => $version->domain_weight_mode,
            'period_result_mode' => $version->period_result_mode,
            'accumulated_mode' => $version->accumulated_mode,
            'absence_mode' => $version->absence_mode,
            'rounding_mode' => $version->rounding_mode,
            'rounding_scale' => $version->rounding_scale,
            'rounding_stage' => $version->rounding_stage,
            'minimum_rules' => $version->minimum_rules,
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    protected function sortedKeys(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = $this->sortedKeys($value);
            }
        }

        ksort($values);

        return $values;
    }

    public static function trimZeros(string $value): string
    {
        if (! str_contains($value, '.')) {
            return $value;
        }

        $trimmed = rtrim(rtrim($value, '0'), '.');

        return $trimmed === '' || $trimmed === '-' ? '0' : $trimmed;
    }
}
