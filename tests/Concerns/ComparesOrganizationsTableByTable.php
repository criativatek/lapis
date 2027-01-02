<?php

namespace Tests\Concerns;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Compara duas organizações TABELA A TABELA e CAMPO A CAMPO, sem a identidade de base de dados.
 *
 * A regra (é a mesma para todas as tabelas, sem exceções por tabela):
 *
 *  1. Ficam de fora só os campos que identificam a linha na base de dados e não o que o professor
 *     registou: `id` e `ulid` (os ULID regenerados no restauro), `organization_id` (as duas organizações
 *     são, por definição, diferentes) e os carimbos de criação e de alteração da linha (`created_at`,
 *     `updated_at`). Um `*_ulid` (lote, operação) compara-se só por estar ou não preenchido.
 *     Limitação: em algumas tabelas (histórico do superior, caderno, observações, retificações) o
 *     `created_at` é a data do facto e o restauro repõe-na; este comparador não a vê.
 *  2. Uma chave estrangeira não se compara pelo número: substitui-se pela linha para onde aponta,
 *     descrita pelos seus próprios campos (pela mesma regra), pela organização a que pertence
 *     (`própria`, `sistema` ou `OUTRA` — uma ligação a uma linha de outra organização nunca passa por
 *     igual) e, até três níveis, pelas linhas para onde essa aponta. Uma chave para `users`
 *     substitui-se pelo email da conta; para `students`, pelo nome do aluno (que vive cifrado em
 *     `student_identities`) e pelo seu código.
 *  3. O texto cifrado em repouso (a cifra do Laravel e a forma `lapis-enc:v1:`) compara-se decifrado,
 *     marcado como cifrado: a cifra tem um vetor aleatório (o mesmo texto nunca dá os mesmos bytes), e
 *     um texto que o restauro gravasse em claro não passa por igual.
 *  4. Datas e horas comparam-se normalizadas (`AAAA-MM-DD HH:MM:SS`, no fuso da aplicação; uma hora
 *     do dia sem os segundos a zero), e os decimais sem os zeros à direita (a escala da coluna); um JSON
 *     compara-se descodificado.
 *  5. Cada tabela compara-se como um multiconjunto de linhas: a ordem das linhas não conta.
 *  6. Quem usa o trait pode declarar, em `knownDifferences()`, campos de uma tabela (ou, com `*`, de todas) que não se comparam —
 *     cada um com o motivo, para que a exceção fique escrita e não escondida. Esses campos saem da linha
 *     em todos os níveis (também quando a linha é a referência de outra).
 *
 * As linhas de uma organização são as que têm o seu `organization_id` e, nas tabelas que não têm
 * essa coluna (pivôs e linhas filhas), as que apontam para uma linha da organização.
 *
 * Só serve para testes e só com dados fictícios.
 */
trait ComparesOrganizationsTableByTable
{
    /** @var array<string, array{columns: list<string>, foreign: array<string, array{table: string, column: string}>, tenant: bool}> */
    private array $schemaCache = [];

    /** @var array<int, string> */
    private array $emailsAtSnapshot = [];

    /** @var array<string, mixed> */
    private array $referenceCache = [];

    private int $snapshotOrganizationId = 0;

    private const int REFERENCE_DEPTH = 3;

    /** Tabelas que não são dados de nenhuma organização (plataforma, sessões, filas, referência). */
    private const array PLATFORM_TABLES = [
        'cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs', 'migrations', 'sessions', 'password_reset_tokens',
        'users', 'organizations', 'modules', 'plans', 'plan_versions', 'module_plan_version', 'platform_settings',
    ];

    /**
     * O estado de uma organização, tabela a tabela, já normalizado pela regra acima: tabela → lista
     * ordenada das linhas (cada uma em JSON). Só entram as tabelas com pelo menos uma linha.
     *
     * @return array<string, list<string>>
     */
    protected function organizationSnapshot(Organization $organization): array
    {
        $this->emailsAtSnapshot = User::query()->withoutGlobalScopes()->pluck('email', 'id')->map(fn ($email): string => (string) $email)->all();
        $this->referenceCache = [];
        $this->snapshotOrganizationId = (int) $organization->id;
        $snapshot = [];

        foreach ($this->rowsByTable($organization) as $table => $rows) {
            if ($rows === []) {
                continue;
            }

            $normalized = array_map(fn (array $row): string => (string) json_encode($this->normalizedRow($table, $row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $rows);
            sort($normalized);
            $snapshot[$table] = $normalized;
        }

        ksort($snapshot);

        return $snapshot;
    }

    /**
     * As diferenças entre dois instantâneos, tabela a tabela: as linhas que só existem de um dos lados.
     *
     * @param  array<string, list<string>>  $before
     * @param  array<string, list<string>>  $after
     * @param  list<string>  $ignoredTables
     * @return array<string, array{only_before: list<string>, only_after: list<string>}>
     */
    protected function snapshotDifferences(array $before, array $after, array $ignoredTables = []): array
    {
        $differences = [];

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $table) {
            if (in_array($table, $ignoredTables, true)) {
                continue;
            }

            $onlyBefore = $this->multisetMinus($before[$table] ?? [], $after[$table] ?? []);
            $onlyAfter = $this->multisetMinus($after[$table] ?? [], $before[$table] ?? []);

            if ($onlyBefore !== [] || $onlyAfter !== []) {
                $differences[$table] = ['only_before' => $onlyBefore, 'only_after' => $onlyAfter];
            }
        }

        ksort($differences);

        return $differences;
    }

    /**
     * @param  list<string>  $left
     * @param  list<string>  $right
     * @return list<string>
     */
    private function multisetMinus(array $left, array $right): array
    {
        $remaining = array_count_values($right);
        $result = [];

        foreach ($left as $row) {
            if (($remaining[$row] ?? 0) > 0) {
                $remaining[$row]--;

                continue;
            }

            $result[] = $row;
        }

        return $result;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function rowsByTable(Organization $organization): array
    {
        $tables = collect(Schema::getTables(Schema::getCurrentSchemaName()))->pluck('name')->reject(fn (string $table): bool => in_array($table, self::PLATFORM_TABLES, true))->sort()->values()->all();
        $idsByTable = [];
        $rowsByTable = [];

        // Primeiro as tabelas com organization_id; depois, em passagens sucessivas, as filhas.
        foreach ($tables as $table) {
            if ($this->tableSchema($table)['tenant']) {
                $rows = DB::table($table)->where('organization_id', $organization->id)->get()->map(fn (object $row): array => (array) $row)->all();
                $rowsByTable[$table] = $rows;
                $idsByTable[$table] = array_column($rows, 'id');
            }
        }

        $pending = array_values(array_filter($tables, fn (string $table): bool => ! isset($rowsByTable[$table])));

        // Uma linha filha é da organização se QUALQUER das suas chaves apontar para uma linha da organização.
        // Uma tabela filha só se lê depois das tabelas filhas para onde aponta (até cinco níveis).
        for ($pass = 0; $pass < 6 && $pending !== []; $pass++) {
            $lastPass = $pass === 5;

            foreach ($pending as $index => $table) {
                $parents = array_filter($this->tableSchema($table)['foreign'], fn (array $target): bool => $target['column'] === 'id'
                    && (isset($idsByTable[$target['table']]) || in_array($target['table'], $pending, true)) && $target['table'] !== $table);

                if ($parents === []) {
                    unset($pending[$index]);

                    continue;
                }

                $waiting = array_filter($parents, fn (array $target): bool => ! isset($idsByTable[$target['table']]));

                if ($waiting !== [] && ! $lastPass) {
                    continue;
                }

                $query = DB::table($table)->whereRaw('1 = 0');

                foreach ($parents as $column => $target) {
                    $ids = $idsByTable[$target['table']] ?? [];

                    if ($ids !== []) {
                        $query->orWhereIn($column, $ids);
                    }
                }

                $rows = $query->get()->map(fn (object $row): array => (array) $row)->all();
                $rowsByTable[$table] = $rows;
                $idsByTable[$table] = array_key_exists('id', $rows[0] ?? []) ? array_column($rows, 'id') : [];
                unset($pending[$index]);
            }

            $pending = array_values($pending);
        }

        ksort($rowsByTable);

        return $rowsByTable;
    }

    /**
     * @return array{columns: list<string>, foreign: array<string, array{table: string, column: string}>, tenant: bool}
     */
    private function tableSchema(string $table): array
    {
        if (! isset($this->schemaCache[$table])) {
            $columns = collect(Schema::getColumns($table))->pluck('name')->all();
            $foreign = [];

            foreach (Schema::getForeignKeys($table) as $key) {
                if (count($key['columns']) === 1) {
                    $foreign[$key['columns'][0]] = ['table' => $key['foreign_table'], 'column' => $key['foreign_columns'][0]];
                }
            }

            $this->schemaCache[$table] = ['columns' => $columns, 'foreign' => $foreign, 'tenant' => in_array('organization_id', $columns, true)];
        }

        return $this->schemaCache[$table];
    }

    /**
     * Campos que não se comparam, por tabela (ou `*`, todas), com o motivo: tabela → [campo → motivo].
     *
     * @return array<string, array<string, string>>
     */
    protected function knownDifferences(): array
    {
        return [];
    }

    private function isIdentityColumn(string $column): bool
    {
        return in_array($column, ['id', 'ulid', 'organization_id', 'created_at', 'updated_at'], true);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function normalizedRow(string $table, array $row, int $depth = self::REFERENCE_DEPTH): array
    {
        $schema = $this->tableSchema($table);
        $known = ($this->knownDifferences()[$table] ?? []) + ($this->knownDifferences()['*'] ?? []);
        $normalized = [];

        foreach ($row as $column => $value) {
            if ($this->isIdentityColumn($column) || isset($known[$column])) {
                continue;
            }

            if (str_ends_with($column, '_ulid')) {
                $normalized[$column] = $value === null ? null : '(ulid)';

                continue;
            }

            if (isset($schema['foreign'][$column])) {
                if ($depth <= 0 && ! in_array($schema['foreign'][$column]['table'], ['users', 'students'], true)) {
                    continue;
                }

                $normalized[$column] = $this->reference($schema['foreign'][$column]['table'], $schema['foreign'][$column]['column'], $value, $depth - 1);

                continue;
            }

            $normalized[$column] = $this->normalizedValue($value);
        }

        ksort($normalized);

        return $normalized;
    }

    private function reference(string $table, string $column, mixed $value, int $depth): mixed
    {
        if ($value === null) {
            return null;
        }

        if ($table === 'users') {
            return 'conta:'.($this->emailsAtSnapshot[(int) $value] ?? '?');
        }

        if ($table === 'organizations') {
            return 'organização';
        }

        if ($column !== 'id') {
            return $this->normalizedValue($value);
        }

        if ($table === 'students') {
            $raw = DB::table('student_identities')->where('student_id', $value)->value('display_name');
            $student = DB::table('students')->where('id', $value)->first(['pseudonym_code', 'organization_id']);

            $name = $raw === null ? '(sem identidade)' : $this->normalizedValue($raw);

            return 'aluno:'.(is_array($name) ? 'cifrado:'.json_encode($name['cifrado'] ?? $name, JSON_UNESCAPED_UNICODE) : (string) $name).':'.($student->pseudonym_code ?? '?').':'.$this->ownership($student?->organization_id);
        }

        $key = $table.'#'.$value.'#'.$depth;

        if (! array_key_exists($key, $this->referenceCache)) {
            $row = DB::table($table)->where('id', $value)->first();
            $this->referenceCache[$key] = $row === null ? $table.':(desaparecida)' : [$table => $this->normalizedRow($table, (array) $row, max($depth, 0))
                + ($this->tableSchema($table)['tenant'] ? ['@organização' => $this->ownership($row->organization_id ?? null)] : [])];
        }

        return $this->referenceCache[$key];
    }

    private function ownership(mixed $organizationId): string
    {
        return match (true) {
            $organizationId === null => 'sistema',
            (int) $organizationId === $this->snapshotOrganizationId => 'própria',
            default => 'OUTRA',
        };
    }

    private function normalizedValue(mixed $value): mixed
    {
        // Cifra própria das colunas que podem ter as duas formas (sumários, conteúdo selado dos relatórios):
        // `lapis-enc:v1:` + a cifra do Laravel; numa coluna JSON vem como uma string JSON.
        if (is_string($value) && str_starts_with($value, '"lapis-enc:v1:')) {
            $value = json_decode($value);
        }

        if (is_string($value) && str_starts_with($value, 'lapis-enc:v1:')) {
            $value = substr($value, strlen('lapis-enc:v1:'));
        }

        if (is_string($value) && str_starts_with($value, 'eyJpdiI6')) {
            try {
                return ['cifrado' => $this->normalizedValue(Crypt::decryptString($value))];
            } catch (DecryptException) {
                // Não era texto cifrado: compara-se como está.
            }
        }

        if (is_string($value) && $value !== '' && in_array($value[0], ['{', '['], true)) {
            $decoded = json_decode($value, true);

            if (is_array($decoded)) {
                return $this->sortedRecursively($decoded);
            }
        }

        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/', $value) === 1) {
            return Carbon::parse($value)->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
        }

        // Uma hora com os segundos a zero é a mesma hora (o SQLite guarda o texto como veio: «14:00» ou «14:00:00»).
        if (is_string($value) && preg_match('/^\d{2}:\d{2}:00$/', $value) === 1) {
            return substr($value, 0, 5);
        }

        if (is_float($value) || is_int($value)) {
            return (string) $value;
        }

        if (is_string($value) && is_numeric($value) && preg_match('/^-?\d+\.\d+$/', $value) === 1) {
            // DECIMAL: o MySQL devolve a escala da coluna («12.500»), o SQLite o número («12.5»).
            return rtrim(rtrim($value, '0'), '.');
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private function sortedRecursively(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn (mixed $item): mixed => is_array($item) ? $this->sortedRecursively($item) : $this->normalizedValue($item), $value);
    }
}
