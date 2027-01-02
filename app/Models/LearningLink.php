<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A associação entre o que se avalia (uma questão; senão um grupo; senão o elemento inteiro) e uma
 * aprendizagem da biblioteca, com a identidade estável da entrada — não o texto.
 *
 * O MOTOR DE CÁLCULO NÃO A LÊ. Associar, mudar ou desassociar nunca altera pontuações, classificações,
 * pesos ou propostas.
 *
 * NUNCA SE APAGA AO DESASSOCIAR: `removed_at`/`removed_by` ficam preenchidos e a linha continua, para a
 * história da questão. `entry_label_snapshot` guarda a designação do dia da associação; se a entrada
 * sair com a conta, a associação fica só com ela (sem dados de alunos).
 *
 * VÁRIAS APRENDIZAGENS NA MESMA QUESTÃO, SEM DISTRIBUIÇÃO (`share_percent` NULL): a questão é
 * evidência partilhada de todas, e a cotação não se reparte nem se atribui por inteiro a cada uma. Só
 * uma distribuição definida pelo professor (`role = component`) daria um valor por aprendizagem.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $instrument_id
 * @property int|null $instrument_group_id
 * @property int|null $instrument_item_id
 * @property int|null $entry_id
 * @property string|null $role
 * @property string|null $share_percent
 * @property string|null $complexity
 * @property string $entry_label_snapshot
 * @property int $entry_revision
 * @property string|null $source_version_label
 * @property string $origin
 * @property int|null $created_by
 * @property int|null $removed_by
 * @property Carbon|null $removed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'instrument_id', 'instrument_group_id', 'instrument_item_id', 'entry_id', 'role', 'share_percent',
    'complexity', 'entry_label_snapshot', 'entry_revision', 'source_version_label', 'origin', 'created_by',
])]
class LearningLink extends Model
{
    use BelongsToOrganization, HasUlids;

    public const string ORIGIN_TEACHER = 'teacher';

    public const string ORIGIN_BATCH = 'batch';

    public const string ORIGIN_COPY = 'copy';

    public const string ORIGIN_ACCEPTED_SUGGESTION = 'accepted_suggestion';

    /** @var list<string> */
    public const array ORIGINS = [self::ORIGIN_TEACHER, self::ORIGIN_BATCH, self::ORIGIN_COPY, self::ORIGIN_ACCEPTED_SUGGESTION];

    /** @var list<string> */
    public const array ROLES = ['primary', 'complementary', 'component'];

    /** Quantas aprendizagens, no máximo, numa questão (ativas). */
    public const int PER_ITEM_MAX = 10;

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
            'share_percent' => 'decimal:2',
            'entry_revision' => 'integer',
            'removed_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->removed_at === null;
    }

    /**
     * @param  Builder<$this>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('removed_at'));
    }

    /**
     * @return BelongsTo<Instrument, $this>
     */
    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }

    /**
     * @return BelongsTo<InstrumentItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(InstrumentItem::class, 'instrument_item_id');
    }

    /**
     * @return BelongsTo<InstrumentGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(InstrumentGroup::class, 'instrument_group_id');
    }

    /**
     * @return BelongsTo<ReportLibraryEntry, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(ReportLibraryEntry::class, 'entry_id');
    }
}
