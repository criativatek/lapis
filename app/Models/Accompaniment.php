<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\AccompanimentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * O acompanhamento: a relação contextual entre um profissional e um aluno, numa
 * organização (E13, incremento C; docs/domain-model.md §13). É a SEGUNDA ORIGEM
 * DE ACESSO a um aluno, a par da turma lecionada — e o único sítio onde se diz
 * quando ela está em vigor (`scopeCurrent`/`isCurrent`).
 *
 * Nunca se apaga pela aplicação: terminar preenche `ended_at`/`ended_by` e
 * fecha `ends_on` (App\Actions\Accompaniments\EndAccompaniment). Vários
 * profissionais podem acompanhar o mesmo aluno, e o mesmo profissional pode ter
 * acompanhamentos sucessivos.
 *
 * `purpose` e `shared_note` são texto livre cifrado em repouso. Nunca entram em
 * exportações fora do âmbito de quem os escreveu, em notificações, emails,
 * títulos de página, pesquisa, nem em contexto enviado à IA.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $student_id
 * @property int $user_id
 * @property AccompanimentResponsibility $responsibility
 * @property Carbon $starts_on
 * @property Carbon|null $ends_on
 * @property string|null $purpose
 * @property string|null $shared_note
 * @property int $assigned_by
 * @property int|null $ended_by
 * @property Carbon|null $ended_at
 */
#[Fillable(['student_id', 'user_id', 'responsibility', 'starts_on', 'ends_on', 'purpose', 'shared_note', 'assigned_by'])]
class Accompaniment extends Model
{
    /** @use HasFactory<AccompanimentFactory> */
    use BelongsToOrganization, HasFactory, HasUlids;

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
            'responsibility' => AccompanimentResponsibility::class,
            'starts_on' => 'date',
            'ends_on' => 'date',
            'purpose' => 'encrypted',
            'shared_note' => 'encrypted',
            'ended_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Student, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * O profissional que acompanha.
     *
     * @return BelongsTo<User, $this>
     */
    public function professional(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /**
     * Em vigor HOJE: não terminado, já começado e ainda não passado do fim. É A
     * pergunta de acesso, lida sempre da base de dados no pedido — não há
     * permissões em cache, por isso terminar (ou o fim passar) corta o acesso no
     * pedido seguinte.
     *
     * `whereDate` nos dois lados: são colunas `date` e a comparação textual
     * perderia o dia exato do início ou do fim.
     *
     * @param  Builder<Accompaniment>  $query
     */
    public function scopeCurrent(Builder $query, ?Carbon $on = null): void
    {
        $day = ($on ?? Carbon::today())->toDateString();

        $query->whereNull($query->getModel()->qualifyColumn('ended_at'))
            ->whereDate($query->getModel()->qualifyColumn('starts_on'), '<=', $day)
            ->where(fn (Builder $inner) => $inner
                ->whereNull($query->getModel()->qualifyColumn('ends_on'))
                ->orWhereDate($query->getModel()->qualifyColumn('ends_on'), '>=', $day));
    }

    /**
     * @param  Builder<Accompaniment>  $query
     */
    public function scopeForProfessional(Builder $query, User $user): void
    {
        $query->where($query->getModel()->qualifyColumn('user_id'), $user->getKey());
    }

    /**
     * Ainda por terminar (vigente ou agendado para começar): é o que um
     * encerramento de conta ou a saída de um membro tem de fechar.
     *
     * @param  Builder<Accompaniment>  $query
     */
    public function scopeNotEnded(Builder $query): void
    {
        $query->whereNull($query->getModel()->qualifyColumn('ended_at'));
    }

    public function isCurrent(?Carbon $on = null): bool
    {
        $day = ($on ?? Carbon::today())->startOfDay();

        return $this->ended_at === null
            && ! $this->starts_on->greaterThan($day)
            && ($this->ends_on === null || ! $this->ends_on->lessThan($day));
    }
}
