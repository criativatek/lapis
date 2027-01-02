<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Outra designação de uma entrada da biblioteca («frações» para «Números racionais»). Só serve para
 * pesquisar e sugerir: nunca identifica, nunca junta duas entradas e nunca viaja para fora da conta.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $entry_id
 * @property string $text
 * @property int|null $created_by
 */
#[Fillable(['entry_id', 'text', 'created_by'])]
class LibraryEntryAlias extends Model
{
    use BelongsToOrganization;

    /** Quantas designações alternativas por entrada. */
    public const int PER_ENTRY_MAX = 10;

    /** O comprimento de cada uma (a coluna). */
    public const int TEXT_MAX = 200;

    /**
     * @return BelongsTo<ReportLibraryEntry, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(ReportLibraryEntry::class, 'entry_id');
    }
}
