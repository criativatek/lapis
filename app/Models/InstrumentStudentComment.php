<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

/**
 * O comentário privado do professor sobre um aluno num elemento de avaliação.
 * Texto sobre uma criança: nunca entra em cálculo, nunca viaja na importação de
 * uma grelha para outra turma e só sai no PDF se o professor o escolher.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $instrument_id
 * @property int $enrollment_id
 * @property string $body
 * @property int $lock_version
 * @property int|null $created_by
 * @property int|null $updated_by
 */
#[Fillable(['instrument_id', 'enrollment_id', 'body', 'lock_version', 'created_by', 'updated_by'])]
class InstrumentStudentComment extends Model
{
    use BelongsToOrganization, HasUlids;

    /** O que o professor vê: caracteres do comentário (0.331: de 2 000 para 10 000, sem migração). */
    public const int BODY_MAX_LENGTH = 10000;

    /**
     * O que a coluna TEXT do MySQL guarda: 65 535 BYTES — e o que se mede é o texto JÁ CIFRADO. O cast
     * `encrypted` grava base64(JSON{iv, value: base64(cifra), mac}), que ocupa ≈ 16/9 do texto original:
     * 10 000 caracteres de 4 bytes (emojis) dariam ≈ 71 KB e não cabem. Por isso o limite em caracteres
     * não basta, e o tamanho cifrado é verificado ANTES de gravar (`bodyLimitViolation`).
     */
    public const int BODY_MAX_BYTES = 65535;

    /**
     * Que limite um corpo ultrapassa, se algum: `'characters'`, `'bytes'` ou null.
     * Um só sítio para o formulário e para o importador de cópias de segurança.
     */
    public static function bodyLimitViolation(string $body): ?string
    {
        if (mb_strlen($body, 'UTF-8') > self::BODY_MAX_LENGTH) {
            return 'characters';
        }

        if (strlen(self::sealBody($body)) > self::BODY_MAX_BYTES) {
            return 'bytes';
        }

        return null;
    }

    /**
     * Quebras de linha de Windows/Mac passam a «\n» e as pontas aparadas: o servidor guarda sempre a
     * mesma forma, cada quebra conta como UM carácter (o contador do navegador já assim o faz) e
     * um texto colado do Word não duplica a contagem. Tudo o resto (NBSP, tabulações, linhas em
     * branco, listas) fica exatamente como foi escrito.
     */
    public static function normalizeBody(string $body): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $body));
    }

    /**
     * O texto de um comentário pronto a gravar SEM passar pelo modelo (uma gravação condicional por
     * SQL): cifra-o como o cast.
     */
    public static function sealBody(string $body): string
    {
        return Crypt::encryptString($body);
    }

    /**
     * O texto de um comentário lido SEM passar pelo modelo (uma junção que traz a coluna
     * `body` em bruto): abre o que está cifrado, tal como o faz o cast.
     */
    public static function openBody(string $stored): string
    {
        return (new self)->fromEncryptedString($stored);
    }

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    protected function casts(): array
    {
        return [
            'lock_version' => 'integer',
            // Comentário sobre um aluno, cifrado em repouso (0.294.0).
            'body' => 'encrypted',
        ];
    }

    /**
     * @return BelongsTo<Instrument, $this>
     */
    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }

    /**
     * @return BelongsTo<Enrollment, $this>
     */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }
}
