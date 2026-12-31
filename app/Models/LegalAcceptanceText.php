<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * O texto apresentado numa aceitação (os Termos com a Declaração, o Acordo, a Política e a frase da caixa), guardado
 * uma vez por versão. `content` é a string JSON exata cujo sha256 é `text_hash`: a prova do que se aceitou, mesmo
 * depois de os documentos mudarem. Não se altera nem se apaga.
 *
 * @property int $id
 * @property string $text_hash
 * @property string $terms_version
 * @property string $processing_version
 * @property string $privacy_version
 * @property string $declaration_version
 * @property string $content
 * @property Carbon $created_at
 */
#[Fillable(['text_hash', 'terms_version', 'processing_version', 'privacy_version', 'declaration_version', 'content'])]
class LegalAcceptanceText extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('O texto de uma aceitação não se altera.'));
        static::deleting(fn (): never => throw new LogicException('O texto de uma aceitação não se apaga.'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /**
     * O texto guardado, descodificado.
     *
     * @return array{acceptance: string, versions: array<string, string>, controller: array<string, mixed>, documents: array<string, array<string, mixed>>}
     */
    public function decoded(): array
    {
        /** @var array{acceptance: string, versions: array<string, string>, controller: array<string, mixed>, documents: array<string, array<string, mixed>>} $content */
        $content = json_decode($this->content, true, flags: JSON_THROW_ON_ERROR);

        return $content;
    }
}
