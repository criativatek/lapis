<?php

namespace App\Support\Demo;

use InvalidArgumentException;
use JsonException;

/**
 * O cenário da turma de demonstração: SÓ FACTOS.
 *
 * Alunos fictícios, domínios e ponderações de exemplo, elementos de avaliação,
 * cotações, células (pontos, falta, «não aplicável», por registar) e datas.
 * Nenhum resultado: percentagens, níveis e propostas saem do motor real, no
 * gerador (`lapis:demo:build`), e nunca deste ficheiro.
 *
 * As variações também são factos — «estas classificações passam a estar
 * registadas», «estas ponderações em vez daquelas» — e o gerador volta a
 * semear o cenário inteiro com elas, pelo mesmo caminho.
 *
 * A validação aqui é estrutural (chaves conhecidas, pontos dentro da cotação,
 * estados da lista fechada): um cenário mal escrito falha no gerador, nunca
 * numa página.
 */
class DemoScenario
{
    public const FILE = 'resources/demo/portugues-7.v1.json';

    /** Os estados que uma célula do cenário pode ter além de um número de pontos. */
    public const CELL_STATES = ['absent', 'not_applicable'];

    /**
     * @param  array<string, mixed>  $data
     */
    private function __construct(public readonly array $data) {}

    public static function path(): string
    {
        return base_path(self::FILE);
    }

    public static function load(?string $path = null): self
    {
        $contents = @file_get_contents($path ?? self::path());

        if ($contents === false) {
            throw new InvalidArgumentException('O cenário da demonstração não foi encontrado.');
        }

        try {
            $data = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('O cenário da demonstração não é JSON válido: '.$exception->getMessage(), previous: $exception);
        }

        if (! is_array($data)) {
            throw new InvalidArgumentException('O cenário da demonstração tem de ser um objeto.');
        }

        /** @var array<string, mixed> $data */
        $scenario = new self($data);
        $scenario->validate();

        return $scenario;
    }

    /**
     * Uma impressão digital do CONTEÚDO (não dos bytes do ficheiro: um checkout
     * com CRLF não pode mudar o snapshot).
     */
    public function fingerprint(): string
    {
        return hash('sha256', (string) json_encode($this->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * O cenário com uma variação aplicada: as células e as ponderações da
     * variação substituem as do cenário; tudo o resto fica igual. Uma célula a
     * `null` volta a ficar por registar.
     *
     * É O MESMO CAMINHO para as variações pré-calculadas (o gerador), para as
     * variações de teste e para o recálculo livre (`DemoCalculator`): os dois
     * lados da paridade leem os mesmos factos.
     *
     * @param  array<string, mixed>  $variation
     * @return array<string, mixed>
     */
    public function withVariation(array $variation): array
    {
        $data = $this->data;

        foreach ((array) ($variation['cells'] ?? []) as $instrumentKey => $rows) {
            foreach ((array) $rows as $studentKey => $row) {
                foreach ((array) $row as $itemCode => $value) {
                    // `null` numa variação = «por registar»: a célula deixa de existir,
                    // exatamente como uma célula que nunca foi marcada.
                    if ($value === null) {
                        unset($data['cells'][$instrumentKey][$studentKey][$itemCode]);

                        continue;
                    }

                    $data['cells'][$instrumentKey][$studentKey][$itemCode] = $value;
                }
            }
        }

        foreach ((array) ($variation['domain_weights'] ?? []) as $domainKey => $weight) {
            foreach ($data['domains'] as $index => $domain) {
                if ($domain['key'] === $domainKey) {
                    $data['domains'][$index]['weight'] = $weight;
                }
            }
        }

        return $data;
    }

    private function validate(): void
    {
        foreach (['key', 'label', 'subject', 'grade_level', 'academic_year', 'period', 'scale', 'domains', 'students', 'instruments', 'cells'] as $required) {
            if (! array_key_exists($required, $this->data)) {
                throw new InvalidArgumentException("O cenário da demonstração não tem «{$required}».");
            }
        }

        $domainKeys = array_column($this->data['domains'], 'key');
        $studentKeys = array_column($this->data['students'], 'key');
        $items = [];

        foreach ($this->data['instruments'] as $instrument) {
            foreach ($instrument['items'] as $item) {
                foreach (array_keys($item['allocation']) as $domainKey) {
                    if (! in_array($domainKey, $domainKeys, true)) {
                        throw new InvalidArgumentException("Domínio desconhecido «{$domainKey}» em «{$instrument['key']}».");
                    }
                }

                $items[$instrument['key']][$item['code']] = (float) $item['points'];
            }
        }

        $this->validateCells($this->data['cells'], $items, $studentKeys);

        foreach ((array) ($this->data['variations'] ?? []) as $variation) {
            if (! isset($variation['key'], $variation['title'])) {
                throw new InvalidArgumentException('Cada variação da demonstração precisa de «key» e «title».');
            }

            $this->validateCells((array) ($variation['cells'] ?? []), $items, $studentKeys, allowPending: true);

            $weights = (array) ($variation['domain_weights'] ?? []);

            foreach (array_keys($weights) as $domainKey) {
                if (! in_array($domainKey, $domainKeys, true)) {
                    throw new InvalidArgumentException("Domínio desconhecido «{$domainKey}» na variação «{$variation['key']}».");
                }
            }
        }

        // As experiências só ESCOLHEM o que mostrar (que elementos analisar, que
        // alunos seguir); os números saem dos serviços reais no gerador.
        $experiences = (array) ($this->data['experiences'] ?? []);

        foreach ((array) ($experiences['analysis'] ?? []) as $instrumentKey) {
            if (! isset($items[$instrumentKey])) {
                throw new InvalidArgumentException("Elemento desconhecido «{$instrumentKey}» nas experiências.");
            }
        }

        foreach ([...(array) ($experiences['progress'] ?? []), ...array_keys((array) ($experiences['progress_notes'] ?? []))] as $studentKey) {
            if (! in_array($studentKey, $studentKeys, true)) {
                throw new InvalidArgumentException("Aluno desconhecido «{$studentKey}» nas experiências.");
            }
        }

        $example = $this->data['teacher_decision_example'] ?? null;

        if ($example !== null && ! in_array($example['student'] ?? null, $studentKeys, true)) {
            throw new InvalidArgumentException('O exemplo de decisão do professor refere um aluno que não existe no cenário.');
        }
    }

    /**
     * @param  array<array-key, mixed>  $cells
     * @param  array<string, array<string, float>>  $items
     * @param  list<string>  $studentKeys
     * @param  bool  $allowPending  só nas variações: `null` = a célula volta a ficar por registar
     */
    private function validateCells(array $cells, array $items, array $studentKeys, bool $allowPending = false): void
    {
        foreach ($cells as $instrumentKey => $rows) {
            if (! isset($items[$instrumentKey])) {
                throw new InvalidArgumentException("Elemento desconhecido «{$instrumentKey}» nas células.");
            }

            foreach ((array) $rows as $studentKey => $row) {
                if (! in_array($studentKey, $studentKeys, true)) {
                    throw new InvalidArgumentException("Aluno desconhecido «{$studentKey}» em «{$instrumentKey}».");
                }

                foreach ((array) $row as $itemCode => $value) {
                    if (! isset($items[$instrumentKey][$itemCode])) {
                        throw new InvalidArgumentException("Item desconhecido «{$itemCode}» em «{$instrumentKey}».");
                    }

                    if (is_string($value) && in_array($value, self::CELL_STATES, true)) {
                        continue;
                    }

                    if ($value === null && $allowPending) {
                        continue;
                    }

                    if (! is_int($value) && ! is_float($value)) {
                        throw new InvalidArgumentException("Célula inválida em «{$instrumentKey}» / «{$studentKey}» / «{$itemCode}».");
                    }

                    if ($value < 0 || $value > $items[$instrumentKey][$itemCode]) {
                        throw new InvalidArgumentException("Pontos fora da cotação em «{$instrumentKey}» / «{$studentKey}» / «{$itemCode}».");
                    }
                }
            }
        }
    }
}
