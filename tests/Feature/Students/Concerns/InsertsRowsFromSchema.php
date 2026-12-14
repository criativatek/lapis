<?php

namespace Tests\Feature\Students\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Insere UMA linha numa tabela lendo o esquema: preenche o que é obrigatório com valores neutros e
 * liga as chaves estrangeiras a linhas que já existem (ou cria-as, recursivamente).
 *
 * Existe para os testes da unificação de alunos poderem pôr uma linha em CADA tabela que aponta
 * para `students` sem conhecer o detalhe de cada uma: o que interessa é a coluna `student_id`, não
 * o resto. SÓ DADOS FICTÍCIOS. Em MySQL as restrições CHECK obrigam a passar em `$values` os
 * valores das colunas fechadas (estado, tipo, …).
 */
trait InsertsRowsFromSchema
{
    /**
     * @param  array<string, mixed>  $values  o que se quer à força (também colunas anuláveis)
     * @param  array<string, int>  $parents  tabela-pai → id a usar quando uma chave aponta para ela
     */
    protected function insertRow(string $table, array $values = [], array $parents = [], int $depth = 0): int
    {
        if ($depth > 5) {
            throw new RuntimeException("Profundidade a mais ao criar uma linha de {$table}.");
        }

        $foreign = [];

        foreach (Schema::getForeignKeys($table) as $key) {
            if (count($key['columns']) === 1) {
                $foreign[$key['columns'][0]] = $key['foreign_table'];
            }
        }

        $row = [];

        foreach (Schema::getColumns($table) as $column) {
            $name = $column['name'];

            if (array_key_exists($name, $values)) {
                $row[$name] = $values[$name];

                continue;
            }

            if ($column['auto_increment'] || $column['nullable'] || $column['default'] !== null) {
                continue;
            }

            if (isset($foreign[$name])) {
                $parent = $foreign[$name];
                $row[$name] = $parents[$parent]
                    ?? DB::table($parent)->orderBy('id')->value('id')
                    ?? $this->insertRow($parent, [], $parents, $depth + 1);

                continue;
            }

            $row[$name] = $this->neutral($name, (string) $column['type']);
        }

        return (int) DB::table($table)->insertGetId($row);
    }

    protected function neutral(string $name, string $type): mixed
    {
        $type = strtolower($type);

        if (str_contains($name, 'ulid') || $type === 'char(26)') {
            return (string) Str::ulid();
        }

        return match (true) {
            str_contains($type, 'json') => '{}',
            str_contains($type, 'datetime'), str_contains($type, 'timestamp') => now()->toDateTimeString(),
            str_starts_with($type, 'date') => '2026-09-20',
            str_starts_with($type, 'time') => '10:00:00',
            str_contains($type, 'bool'), str_starts_with($type, 'tinyint') => 0,
            str_contains($type, 'int'), str_contains($type, 'decimal'), str_contains($type, 'float'), str_contains($type, 'double') => 1,
            default => Str::lower(Str::random(min(8, $this->length($type)))),
        };
    }

    protected function length(string $type): int
    {
        return preg_match('/\((\d+)\)/', $type, $matches) === 1 ? (int) $matches[1] : 8;
    }
}
