<?php

namespace App\Models;

use App\Support\Assessment\FrozenProfileVersionException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where the domain weights live — versioned, unlike the domain itself.
 *
 * @property int $id
 * @property int $assessment_profile_version_id
 * @property int $domain_id
 * @property string $weight_percent
 * @property int $sequence
 * @property int|null $expected_element_count
 * @property int|null $minimum_element_count
 */
#[Fillable(['assessment_profile_version_id', 'domain_id', 'weight_percent', 'sequence', 'expected_element_count', 'minimum_element_count'])]
class ProfileVersionDomain extends Model
{
    /**
     * Escape explícito do restauro de cópias de segurança: as linhas chegam depois
     * de a versão já ter sido congelada. Só aí; nunca num pedido da aplicação.
     */
    protected static bool $allowFrozenWrite = false;

    protected static function booted(): void
    {
        // Os domínios e pesos de uma versão congelada são a regra histórica de que
        // os resultados dependem (§10.2): não se criam, alteram nem apagam.
        $guard = function (self $row): void {
            if (static::$allowFrozenWrite) {
                return;
            }

            $versionId = $row->getOriginal('assessment_profile_version_id') ?? $row->assessment_profile_version_id;
            $version = AssessmentProfileVersion::withoutGlobalScopes()->whereKey($versionId)->first();

            if ($version !== null && $version->frozen_at !== null) {
                throw FrozenProfileVersionException::make($version);
            }
        };

        static::creating($guard);
        static::updating($guard);
        static::deleting($guard);
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function allowingFrozenWrites(callable $callback): mixed
    {
        $previous = static::$allowFrozenWrite;
        static::$allowFrozenWrite = true;

        try {
            return $callback();
        } finally {
            static::$allowFrozenWrite = $previous;
        }
    }

    protected function casts(): array
    {
        return [
            'weight_percent' => 'decimal:4',
            'sequence' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<AssessmentProfileVersion, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(AssessmentProfileVersion::class, 'assessment_profile_version_id');
    }

    /**
     * @return BelongsTo<Domain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }
}
