<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Um recurso do BANCO DE RECURSOS E ESTRATÉGIAS (E13, EE17, primeira versão; docs/domain-model.md
 * §10.23): uma estratégia, atividade, material, ligação/referência externa ou modelo que um
 * profissional guarda para reutilizar no diário e nos objetivos.
 *
 * NÃO É SOBRE ALUNOS. Nenhum campo leva dados de um aluno (a interface di-lo), e a aplicação nunca
 * guarda o ficheiro nem copia o conteúdo externo: regista a ligação (http/https) e a fonte e a
 * nota de licença que o próprio escreve.
 *
 * QUEM O LÊ:
 *  - o DONO (`user_id`), sempre — é privado por omissão;
 *  - os colegas da mesma INSTITUIÇÃO, só quando o dono o partilhou com a escola (`shared_at`),
 *    só leitura, com o nome do autor; podem marcá-lo como favorito e referi-lo;
 *  - quem lê um objetivo ou uma sessão que o refere, só o título, o tipo e a ligação — por
 *    causa da referência (partilha contextual, PedagogicalResourceLinks).
 *
 * Nada privado se partilha sozinho. Arquivar nunca apaga: as referências continuam a lê-lo.
 *
 * Nenhum campo é atribuível em massa: o controlador e o restauro definem tudo com `forceFill`.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $user_id
 * @property PedagogicalResourceKind $kind
 * @property string|null $title
 * @property string|null $description
 * @property string|null $url
 * @property string|null $source
 * @property string|null $licence_note
 * @property Carbon|null $shared_at
 * @property Carbon|null $archived_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class PedagogicalResource extends Model
{
    use BelongsToOrganization;
    use HasUlids;

    public const TITLE_MAX = 150;

    public const DESCRIPTION_MAX = 2000;

    public const URL_MAX = 2048;

    public const SOURCE_MAX = 300;

    public const LICENCE_MAX = 300;

    /** O máximo de recursos por pessoa e organização (uma biblioteca de trabalho, não um arquivo). */
    public const PERSONAL_MAX = 500;

    /** Quantos recursos se referem, no máximo, num objetivo ou numa sessão. */
    public const LINKS_MAX = 20;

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
            'kind' => PedagogicalResourceKind::class,
            'shared_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    public function isOwnedBy(User $user): bool
    {
        return (int) $this->user_id === (int) $user->getKey();
    }

    public function isShared(): bool
    {
        return $this->shared_at !== null;
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * Os que esta pessoa pode ler na biblioteca: os seus e os partilhados com a escola (o âmbito
     * global já os limita à organização corrente).
     *
     * @param  Builder<$this>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->where(fn (Builder $inner) => $inner
            ->where($this->qualifyColumn('user_id'), $user->getKey())
            ->orWhereNotNull($this->qualifyColumn('shared_at')));
    }

    /**
     * @param  Builder<$this>  $query
     */
    public function scopeNotArchived(Builder $query): void
    {
        $query->whereNull($this->qualifyColumn('archived_at'));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return HasMany<PedagogicalResourceTag, $this>
     */
    public function tags(): HasMany
    {
        return $this->hasMany(PedagogicalResourceTag::class)->orderBy('id');
    }

    /**
     * @return HasMany<PedagogicalResourceFavourite, $this>
     */
    public function favourites(): HasMany
    {
        return $this->hasMany(PedagogicalResourceFavourite::class);
    }
}
