<?php

namespace App\Http\Requests\Demo;

use App\Domain\Assessment\Bc;
use App\Support\Demo\DemoCalculator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * O pedido de recálculo livre da turma de demonstração.
 *
 * TUDO É LISTA FECHADA E TUDO É VALIDADO AQUI, no servidor:
 *  - âmbito: só o cenário fictício, pela chave;
 *  - identificadores: só elementos que contam, alunos e itens do cenário (o
 *    item tem de ser DESSE elemento);
 *  - classificações: 0 ≤ pontos ≤ cotação do item, até duas casas decimais; o
 *    bónus com o seu próprio máximo, como na pauta real (`RecordScores`). Um
 *    bónus que leve o elemento acima da cotação é aceite, como nas turmas
 *    reais: o motor 1.2 só o conta até à margem do elemento em cada domínio;
 *  - estados: avaliado, faltou, não aplicável ou por registar;
 *  - ponderações: os cinco domínios, cada uma entre 0 e 100, a somar 100;
 *  - dimensão: corpo pequeno e no máximo `MAX_CHANGES` células alteradas, sem
 *    repetidas, e nenhuma chave além das conhecidas.
 * A frequência é do `throttle:demo-recalculation` da rota (por utilizador).
 *
 * Nada do pedido chega a uma base de dados: o resultado é uma variação do
 * cenário que o `DemoCalculator` calcula em memória.
 */
class RecalculateDemoRequest extends FormRequest
{
    public const MAX_CHANGES = 40;

    /** Recálculos por minuto e por utilizador (o limite `demo-recalculation`). */
    public const PER_MINUTE = 30;

    /** Mais do que isto não é um pedido de demonstração: recusa-se antes de o ler. */
    public const MAX_BODY_BYTES = 8192;

    /** Os estados que o professor pode escolher numa célula. */
    public const STATES = ['assessed', 'absent', 'not_applicable', 'pending'];

    private const TOP_LEVEL_KEYS = ['scenario', 'cells', 'weights'];

    protected function prepareForValidation(): void
    {
        if (strlen((string) $this->getContent()) > self::MAX_BODY_BYTES) {
            throw new HttpException(413, 'O pedido de recálculo é demasiado grande.');
        }
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $scenario = DemoCalculator::scenario();
        $domainKeys = array_map(fn (array $domain): string => (string) $domain['key'], $scenario->data['domains']);

        return [
            'scenario' => ['required', 'string', Rule::in([(string) $scenario->data['key']])],
            'cells' => ['present', 'array', 'list', 'max:'.self::MAX_CHANGES],
            'cells.*' => ['required', 'array:instrument,student,item,state,points'],
            'cells.*.instrument' => ['required', 'string', Rule::in(DemoCalculator::editableInstrumentKeys())],
            'cells.*.student' => ['required', 'string', Rule::in(array_map(fn (array $student): string => (string) $student['key'], $scenario->data['students']))],
            'cells.*.item' => ['required', 'string', 'max:20'],
            'cells.*.state' => ['required', 'string', Rule::in(self::STATES)],
            'cells.*.points' => ['nullable', 'required_if:cells.*.state,assessed', 'prohibited_unless:cells.*.state,assessed', 'numeric', 'min:0', 'decimal:0,2'],
            'weights' => ['nullable', 'array:'.implode(',', $domainKeys)],
            'weights.*' => ['required', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $unknown = array_diff(array_keys($this->all()), self::TOP_LEVEL_KEYS);

            if ($unknown !== []) {
                $validator->errors()->add('request', 'O pedido tem campos que a demonstração não conhece.');
            }

            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $this->validateCells($validator);
            $this->validateWeights($validator);
        }];
    }

    private function validateCells(Validator $validator): void
    {
        $points = [];
        foreach (DemoCalculator::scenario()->data['instruments'] as $instrument) {
            foreach ($instrument['items'] as $item) {
                $points[(string) $instrument['key']][(string) $item['code']] = (float) $item['points'];
            }
        }

        $seen = [];

        foreach ((array) $this->input('cells', []) as $index => $cell) {
            $maximum = $points[$cell['instrument']][$cell['item']] ?? null;

            if ($maximum === null) {
                $validator->errors()->add("cells.{$index}.item", 'Este item não pertence a este elemento.');

                continue;
            }

            $identity = $cell['instrument'].'|'.$cell['student'].'|'.$cell['item'];

            if (isset($seen[$identity])) {
                $validator->errors()->add("cells.{$index}", 'A mesma célula aparece mais do que uma vez.');
            }

            $seen[$identity] = true;

            if ($cell['state'] === 'assessed' && (float) $cell['points'] > $maximum) {
                $validator->errors()->add(
                    "cells.{$index}.points",
                    'A classificação não pode passar da cotação do item ('.$this->number($maximum).').',
                );
            }
        }
    }

    private function validateWeights(Validator $validator): void
    {
        $weights = $this->input('weights');

        if ($weights === null) {
            return;
        }

        $domainCount = count(DemoCalculator::scenario()->data['domains']);

        if (count((array) $weights) !== $domainCount) {
            $validator->errors()->add('weights', "Indique a ponderação dos {$domainCount} domínios.");

            return;
        }

        $total = '0';
        foreach ((array) $weights as $weight) {
            $total = Bc::add($total, Bc::of((string) $weight));
        }

        if (Bc::compare($total, '100') !== 0) {
            $validator->errors()->add('weights', 'As ponderações têm de somar 100 % (somam '.$this->number((float) $total).' %).');
        }
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'scenario.in' => 'O recálculo só funciona sobre a turma de demonstração.',
            'cells.max' => 'No máximo '.self::MAX_CHANGES.' alterações de cada vez. Reponha o exemplo para começar de novo.',
            'cells.*.instrument.in' => 'Este elemento não existe na demonstração ou não conta para o resultado.',
            'cells.*.student.in' => 'Este aluno não existe na demonstração.',
            'cells.*.state.in' => 'Este estado não existe.',
            'cells.*.points.required_if' => 'Indique a classificação ou escolha outro estado.',
            'cells.*.points.prohibited_unless' => 'Só uma célula avaliada tem classificação.',
            'cells.*.points.min' => 'A classificação não pode ser negativa.',
            'cells.*.points.numeric' => 'A classificação tem de ser um número.',
            'cells.*.points.decimal' => 'A classificação tem no máximo duas casas decimais.',
            'weights.array' => 'Só os domínios da demonstração têm ponderação.',
            'weights.*.min' => 'Uma ponderação não pode ser negativa.',
            'weights.*.max' => 'Uma ponderação não pode passar de 100 %.',
            'weights.*.numeric' => 'A ponderação tem de ser um número.',
            'weights.*.decimal' => 'A ponderação tem no máximo duas casas decimais.',
        ];
    }

    /**
     * As alterações como uma variação do cenário — a forma que o gerador e o
     * `DemoCalculator` leem. «Por registar» é `null`: a célula deixa de existir.
     *
     * @return array{cells: array<string, array<string, array<string, int|float|string|null>>>, domain_weights: array<string, string>}
     */
    public function variation(): array
    {
        $cells = [];

        foreach ((array) $this->validated('cells', []) as $cell) {
            $cells[(string) $cell['instrument']][(string) $cell['student']][(string) $cell['item']] = match ($cell['state']) {
                'assessed' => $this->points($cell['points']),
                'absent' => 'absent',
                'not_applicable' => 'not_applicable',
                default => null,
            };
        }

        $weights = [];
        foreach ((array) ($this->validated('weights') ?? []) as $domainKey => $weight) {
            $weights[(string) $domainKey] = (string) $weight;
        }

        return ['cells' => $cells, 'domain_weights' => $weights];
    }

    public function changeCount(): int
    {
        return count((array) $this->validated('cells', []));
    }

    private function points(mixed $value): int|float
    {
        $number = (float) $value;

        return floor($number) === $number ? (int) $number : $number;
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', ''), '0'), ',');
    }
}
