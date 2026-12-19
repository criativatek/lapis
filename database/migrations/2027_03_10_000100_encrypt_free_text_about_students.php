<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Cifra em repouso o texto livre sobre um aluno que ainda estava em claro (0.309.0).
 *
 * Cada coluna da lista passa a ser lida e escrita pelo cast `encrypted` do seu modelo;
 * esta migração faz o que o cast não faz — converte as linhas que já existem.
 *
 * O QUE FAZ, por esta ordem:
 *  1. LARGURA. Um valor cifrado ocupa bastante mais do que o texto (JSON com IV, MAC e
 *     base64: ~2x + ~200 bytes), pelo que as colunas `varchar` e a coluna JSON passam a
 *     TEXT/LONGTEXT, mantendo a nulidade. Só em MySQL — o SQLite não impõe larguras.
 *  2. DADOS. Cada valor não nulo que ainda não esteja cifrado é cifrado, por blocos de 200
 *     linhas. Um valor «já cifrado» reconhece-se por abrir com a chave da instalação (um
 *     formato conhecido não basta: um envelope reconhecível que não abre é erro).
 *     Correr a migração outra vez — ou a meio, depois de um erro — não volta a cifrar nada.
 *  3. PROVA. Antes de gravar, o valor cifrado é aberto e comparado com o original; uma
 *     linha cujo valor não volte igual não é tocada. A gravação só acontece se a linha
 *     ainda tiver o valor lido (`WHERE col = lido`), por isso nunca atropela uma edição.
 *
 * NENHUMA FALHA APAGA DADOS. Uma linha que não se consiga converter fica como estava
 * (em claro) e conta-se; no fim, se houve falhas, a migração falha e NÃO fica registada —
 * volta a correr-se com segurança (é idempotente). O texto em claro nunca vai para o log:
 * só a tabela e o id da linha.
 *
 * REVERSÃO. `down()` decifra o que esteja cifrado, deixa o texto simples como está e
 * falha se um envelope reconhecível estiver ilegível. As colunas ficam TEXT/LONGTEXT — encolhê-las
 * outra vez poderia truncar texto —, o que o código anterior lê sem diferença. ATENÇÃO:
 * fazer só rollback do CÓDIGO depois desta migração NÃO é seguro: o código antigo lê o
 * valor cifrado como texto (ilegível). Para voltar a uma versão anterior, corre-se
 * primeiro `migrate:rollback` desta migração (ou `down()`), e só depois se troca o código.
 * Sem a APP_KEY da instalação, o que está cifrado não se recupera.
 */
return new class extends Migration
{
    private const CHUNK = 200;

    /**
     * Tabela => colunas a cifrar. `characterisation_revisions.previous_values` é JSON e passa
     * a LONGTEXT (o envelope cifrado não é JSON válido).
     *
     * @var array<string, list<string>>
     */
    private const COLUMNS = [
        'interventions' => ['title', 'description', 'objective', 'motive_label', 'strategy_label', 'frequency', 'tracking_indicator'],
        'intervention_reviews' => ['notes'],
        'evidence_records' => ['description'],
        'instrument_student_comments' => ['body'],
        'subject_participations' => ['note'],
        'external_subject_results' => ['note'],
        'self_assessments' => ['reflection'],
        'self_assessment_responses' => ['text_value'],
        'enrollment_characterisations' => ['summary', 'strengths', 'interests', 'needs', 'barriers', 'participation'],
        'characterisation_revisions' => ['previous_values'],
    ];

    public function up(): void
    {
        $this->widenColumns();

        $failed = [];
        $sealed = 0;

        foreach (self::COLUMNS as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            [$done, $bad] = $this->convert($table, $columns, true);
            $sealed += $done;

            foreach ($bad as $id) {
                $failed[] = "{$table}#{$id}";
            }
        }

        if ($failed !== []) {
            throw new RuntimeException(
                'Cifra de texto sobre alunos incompleta: '.count($failed).' linha(s) por converter ('
                .implode(', ', array_slice($failed, 0, 20)).'). Nada foi apagado; a migração é idempotente — corrija a causa e volte a correr.',
            );
        }

        Log::info('Texto livre sobre alunos cifrado em repouso.', ['values_sealed' => $sealed]);
    }

    public function down(): void
    {
        $failed = 0;

        foreach (self::COLUMNS as $table => $columns) {
            if (Schema::hasTable($table)) {
                [, $bad] = $this->convert($table, $columns, false);
                $failed += count($bad);
            }
        }

        if ($failed > 0) {
            throw new RuntimeException(
                "Reversão da cifra de texto sobre alunos incompleta: {$failed} linha(s) por converter. "
                .'Não trocar o código; corrija a causa e volte a correr a reversão.',
            );
        }
    }

    /**
     * Conta quantos valores de cada coluna estão em claro (não nulos e que não abrem). Serve
     * a verificação pós-migração e os testes; não escreve nada.
     *
     * @return array<string, int>
     */
    public function unsealedCounts(): array
    {
        $counts = [];

        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $count = 0;

                DB::table($table)->whereNotNull($column)->select(['id', $column])->orderBy('id')
                    ->chunkById(self::CHUNK, function ($rows) use ($column, &$count): void {
                        foreach ($rows as $row) {
                            if (! $this->isSealed((string) $row->{$column})) {
                                $count++;
                            }
                        }
                    });

                $counts["{$table}.{$column}"] = $count;
            }
        }

        return $counts;
    }

    /**
     * @param  list<string>  $columns
     * @return array{int, list<int>} valores convertidos e ids das linhas que falharam
     */
    private function convert(string $table, array $columns, bool $seal): array
    {
        $converted = 0;
        $failed = [];

        DB::table($table)->select(['id', ...$columns])->orderBy('id')->chunkById(self::CHUNK, function ($rows) use ($table, $columns, $seal, &$converted, &$failed): void {
            foreach ($rows as $row) {
                $changes = [];
                $guards = [];

                try {
                    foreach ($columns as $column) {
                        $stored = $row->{$column};

                        if ($stored === null) {
                            continue;
                        }

                        $stored = (string) $stored;

                        if ($seal) {
                            if ($this->isSealed($stored)) {
                                continue;
                            }

                            $envelope = Crypt::encryptString($stored);

                            // Prova: o que se vai gravar tem de abrir e dar exatamente o original.
                            if (Crypt::decryptString($envelope) !== $stored) {
                                throw new RuntimeException('round-trip');
                            }

                            $changes[$column] = $envelope;
                        } else {
                            $plain = $this->open($stored);

                            if ($plain === null) {
                                continue;
                            }

                            $changes[$column] = $plain;
                        }

                        $guards[$column] = $stored;
                    }

                    if ($changes === []) {
                        continue;
                    }

                    // Só grava se a linha ainda tem o que foi lido: nunca atropela uma edição.
                    $query = DB::table($table)->where('id', $row->id);

                    foreach ($guards as $column => $was) {
                        if (DB::getDriverName() === 'mysql') {
                            // The default collation can equate different text bytes.
                            $query->whereRaw($this->mysqlGuard($column), [$was]);
                        } else {
                            $query->where($column, $was);
                        }
                    }

                    if ($query->update($changes) !== 1) {
                        $failed[] = (int) $row->id;
                        Log::warning('A linha mudou antes da conversão.', ['table' => $table, 'id' => $row->id]);

                        continue;
                    }

                    $converted += count($changes);
                } catch (Throwable $e) {
                    $failed[] = (int) $row->id;
                    Log::warning('Não foi possível converter uma linha.', ['table' => $table, 'id' => $row->id, 'error' => $e::class]);
                }
            }
        });

        return [$converted, $failed];
    }

    /**
     * Only the fixed migration columns can become SQL identifiers; the old
     * value is always a binding. New columns must declare their guard here.
     *
     * @return literal-string
     */
    private function mysqlGuard(string $column): string
    {
        return match ($column) {
            'title' => 'CAST(`title` AS BINARY) = ?',
            'description' => 'CAST(`description` AS BINARY) = ?',
            'objective' => 'CAST(`objective` AS BINARY) = ?',
            'motive_label' => 'CAST(`motive_label` AS BINARY) = ?',
            'strategy_label' => 'CAST(`strategy_label` AS BINARY) = ?',
            'frequency' => 'CAST(`frequency` AS BINARY) = ?',
            'tracking_indicator' => 'CAST(`tracking_indicator` AS BINARY) = ?',
            'notes' => 'CAST(`notes` AS BINARY) = ?',
            'body' => 'CAST(`body` AS BINARY) = ?',
            'note' => 'CAST(`note` AS BINARY) = ?',
            'reflection' => 'CAST(`reflection` AS BINARY) = ?',
            'text_value' => 'CAST(`text_value` AS BINARY) = ?',
            'summary' => 'CAST(`summary` AS BINARY) = ?',
            'strengths' => 'CAST(`strengths` AS BINARY) = ?',
            'interests' => 'CAST(`interests` AS BINARY) = ?',
            'needs' => 'CAST(`needs` AS BINARY) = ?',
            'barriers' => 'CAST(`barriers` AS BINARY) = ?',
            'participation' => 'CAST(`participation` AS BINARY) = ?',
            'previous_values' => 'CAST(`previous_values` AS BINARY) = ?',
            default => throw new LogicException('Missing byte-exact guard for a migration column.'),
        };
    }

    private function isSealed(string $value): bool
    {
        return $this->open($value) !== null;
    }

    private function open(string $value): ?string
    {
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException $exception) {
            if (Encrypter::appearsEncrypted($value)) {
                throw new RuntimeException('Envelope cifrado reconhecível mas ilegível; não o alterar.', previous: $exception);
            }

            return null;
        }
    }

    /**
     * As colunas que ainda não são TEXT passam a sê-lo (MySQL), sem mudar a nulidade.
     */
    private function widenColumns(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        foreach (self::COLUMNS as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $present = collect(Schema::getColumns($table))->keyBy('name');

            foreach ($columns as $column) {
                $definition = $present->get($column);

                if ($definition === null || in_array($definition['type_name'], ['text', 'mediumtext', 'longtext'], true)) {
                    continue;
                }

                $nullable = (bool) $definition['nullable'];

                Schema::table($table, function (Blueprint $blueprint) use ($column, $nullable, $definition): void {
                    // O JSON passa a LONGTEXT: o envelope cifrado não é JSON válido.
                    $type = $definition['type_name'] === 'json'
                        ? $blueprint->longText($column)
                        : $blueprint->text($column);

                    $type->nullable($nullable)->change();
                });
            }
        }
    }
};
