<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\InstrumentItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The one and only scoring unit (§4.2). A written question, a rubric criterion,
 * or an oral observation are all items — the UI hides the uniformity, the engine
 * always sees the same shape.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $instrument_id
 * @property int $instrument_group_id
 * @property string $code
 * @property string|null $label
 * @property int $sequence
 * @property string|null $points_possible
 * @property string $scoring_mode
 * @property bool $is_bonus
 * @property string|null $source_group_label
 * @property string|null $criterion_note
 */
#[Fillable([
    'instrument_id', 'instrument_group_id', 'code', 'label', 'sequence', 'points_possible',
    'scoring_mode', 'scale_id', 'is_bonus', 'source_group_label', 'criterion_note',
])]
class InstrumentItem extends Model
{
    /**
     * The teacher's note on a question (`criterion_note`, TEXT in clear): up to 10 000
     * characters since 0.33x (2 000 before). 10 000 × 4 bytes still fits the column.
     * The backup reader and the form requests read this one constant.
     */
    public const int NOTE_MAX_LENGTH = 10000;

    /** @use HasFactory<InstrumentItemFactory> */
    use BelongsToOrganization, HasFactory, HasUlids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    /** Quebras de linha → «\n» e pontas aparadas; o resto do texto fica como foi escrito. */
    public static function normalizeNote(string $note): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $note));
    }

    /**
     * Whether a question of this shape takes a NEGATIVE mark. Only a deduction does: a bonus item
     * with cotação 0, outside the denominator, whose negative mark lowers its domain — today the
     * only penalty there is. Every other question takes 0 to its cotação, and a negative there has
     * no reading (it would quietly lower the student's result).
     *
     * Static, on the two canonical properties, so the backup restore can ask it of a row that is
     * not a model yet. Mirrors `isDeduction()` in instruments/Grid.vue and the bounds of the
     * Lapispro grid (WriteLapisGrid::bounds()).
     */
    public static function shapeTakesNegativeMarks(bool $isBonus, mixed $pointsPossible): bool
    {
        return $isBonus && is_numeric($pointsPossible) && (float) $pointsPossible === 0.0;
    }

    public function takesNegativeMarks(): bool
    {
        return self::shapeTakesNegativeMarks($this->is_bonus, $this->points_possible);
    }

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'points_possible' => 'decimal:4',
            'is_bonus' => 'boolean',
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
     * The section of the instrument this question sits in. Kept alongside
     * instrument_id rather than replacing it: every reader of an instrument's
     * items (the correction grid, the engine, the results) fetches them by
     * instrument, and going through groups would add a join to each of them for
     * no gain. The two are kept consistent by InstrumentBuilder.
     *
     * @return BelongsTo<InstrumentGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(InstrumentGroup::class, 'instrument_group_id');
    }

    /**
     * How this item's points spread across domains. An item with no allocations
     * enters no domain at all — only the instrument total. That is legitimate
     * (a "presentation" question may belong to no domain) and the engine says so
     * in its explanation.
     *
     * @return HasMany<ItemDomainAllocation, $this>
     */
    public function domainAllocations(): HasMany
    {
        return $this->hasMany(ItemDomainAllocation::class);
    }

    /**
     * Every score recorded against this question — the deciding factor in
     * whether it may still be removed or have its points_possible lowered
     * during an edit (see InstrumentBuilder::update()).
     *
     * @return HasMany<StudentItemScore, $this>
     */
    public function scores(): HasMany
    {
        return $this->hasMany(StudentItemScore::class);
    }
}
