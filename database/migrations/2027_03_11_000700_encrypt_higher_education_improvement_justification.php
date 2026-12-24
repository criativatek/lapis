<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Cifra em repouso a justificação das melhorias de nota do Ensino Superior (texto livre sobre um
 * estudante), como a 2027_03_10_000100 fez ao resto: a coluna passa a ser lida e escrita pelo cast
 * `encrypted` do modelo e esta migração converte as linhas que já existem.
 *
 * A coluna já é TEXT (um envelope cifrado cabe). É idempotente: um valor «já cifrado» reconhece-se
 * por abrir com a chave da instalação, por isso correr outra vez — ou a meio, depois de um erro —
 * não volta a cifrar nada. Antes de gravar, o envelope é aberto e comparado com o original, e a
 * gravação só acontece se a linha ainda tiver o valor lido (`WHERE col = lido`; em MySQL
 * byte-a-byte). NENHUMA FALHA APAGA DADOS: uma linha que não se consiga converter fica em claro
 * e conta-se; no fim, se houve falhas, a migração falha e NÃO fica registada. O texto em claro
 * nunca vai para o log: só a tabela e o id.
 *
 * `down()` decifra o que esteja cifrado e deixa o texto simples como está; falha se um envelope
 * reconhecível estiver ilegível. Fazer só rollback do CÓDIGO depois desta migração NÃO é seguro:
 * o código antigo leria o envelope como texto. Sem a APP_KEY, o que está cifrado não se recupera.
 */
return new class extends Migration
{
    private const TABLE = 'higher_education_improvements';

    private const COLUMN = 'justification';

    private const CHUNK = 200;

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        [$sealed, $failed] = $this->convert(true);

        if ($failed !== []) {
            throw new RuntimeException(
                'Cifra das justificações das melhorias incompleta: '.count($failed).' linha(s) por converter (#'
                .implode(', #', array_slice($failed, 0, 20)).'). Nada foi apagado; a migração é idempotente — corrija a causa e volte a correr.',
            );
        }

        Log::info('Justificações das melhorias do Ensino Superior cifradas em repouso.', ['values_sealed' => $sealed]);
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        [, $failed] = $this->convert(false);

        if ($failed !== []) {
            throw new RuntimeException('Reversão da cifra das justificações incompleta: '.count($failed).' linha(s) por converter. Não trocar o código; corrija a causa e volte a correr a reversão.');
        }
    }

    /** Quantas justificações estão em claro (não nulas e que não abrem). Não escreve nada. */
    public function unsealedCount(): int
    {
        $count = 0;

        DB::table(self::TABLE)->whereNotNull(self::COLUMN)->select(['id', self::COLUMN])->orderBy('id')
            ->chunkById(self::CHUNK, function ($rows) use (&$count): void {
                foreach ($rows as $row) {
                    if ($this->open((string) $row->{self::COLUMN}) === null) {
                        $count++;
                    }
                }
            });

        return $count;
    }

    /**
     * @return array{int, list<int>} valores convertidos e ids das linhas que falharam
     */
    private function convert(bool $seal): array
    {
        $converted = 0;
        $failed = [];

        DB::table(self::TABLE)->select(['id', self::COLUMN])->orderBy('id')->chunkById(self::CHUNK, function ($rows) use ($seal, &$converted, &$failed): void {
            foreach ($rows as $row) {
                $stored = $row->{self::COLUMN};

                if ($stored === null) {
                    continue;
                }

                $stored = (string) $stored;

                try {
                    if ($seal) {
                        if ($this->open($stored) !== null) {
                            continue;
                        }

                        $new = Crypt::encryptString($stored);

                        if (Crypt::decryptString($new) !== $stored) {
                            throw new RuntimeException('round-trip');
                        }
                    } else {
                        $new = $this->open($stored);

                        if ($new === null) {
                            continue;
                        }
                    }

                    $query = DB::table(self::TABLE)->where('id', $row->id);

                    if (DB::getDriverName() === 'mysql') {
                        // A colação por omissão pode igualar bytes de texto diferentes.
                        $query->whereRaw('CAST(`justification` AS BINARY) = ?', [$stored]);
                    } else {
                        $query->where(self::COLUMN, $stored);
                    }

                    if ($query->update([self::COLUMN => $new]) !== 1) {
                        $failed[] = (int) $row->id;
                        Log::warning('A linha mudou antes da conversão.', ['table' => self::TABLE, 'id' => $row->id]);

                        continue;
                    }

                    $converted++;
                } catch (Throwable $e) {
                    $failed[] = (int) $row->id;
                    Log::warning('Não foi possível converter uma linha.', ['table' => self::TABLE, 'id' => $row->id, 'error' => $e::class]);
                }
            }
        });

        return [$converted, $failed];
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
};
