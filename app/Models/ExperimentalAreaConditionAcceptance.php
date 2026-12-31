<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A aceitação de uma versão das condições específicas de uma área experimental. Só se acrescenta.
 *
 * @property int $id
 * @property int $organization_id
 * @property int|null $user_id
 * @property string $module_key
 * @property string $version
 * @property string|null $conditions_until
 * @property string $text_hash
 * @property string $accepted_text a string JSON exata cujo sha256 é `text_hash`
 * @property string $terms_version
 * @property string $processing_version
 * @property string $privacy_version
 * @property Carbon $accepted_at
 */
#[Fillable(['user_id', 'module_key', 'version', 'conditions_until', 'text_hash', 'accepted_text', 'terms_version', 'processing_version', 'privacy_version', 'accepted_at'])]
class ExperimentalAreaConditionAcceptance extends Model
{
    use BelongsToOrganization;

    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('O registo das aceitações não se altera.'));
        static::deleting(fn (): never => throw new LogicException('O registo das aceitações não se apaga.'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['accepted_at' => 'datetime'];
    }

    /**
     * O texto aceite, já descodificado.
     *
     * @return array{version: string, title: string, intro: string, items: list<array{title: string, body: string}>, acceptance: string, sections: list<array{heading: string, body: list<string>}>}
     */
    public function acceptedText(): array
    {
        /** @var array{version: string, title: string, intro: string, items: list<array{title: string, body: string}>, declaration?: array{title: string, body: string}, acceptance: string, sections: list<array{heading: string, body: list<string>}>} $text */
        $text = json_decode($this->accepted_text, true, flags: JSON_THROW_ON_ERROR);

        return $text;
    }
}
