<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\AccompanimentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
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
// SÓ O QUE UM FORMULÁRIO PODE ESCREVER. `organization_id` (o tenant), `student_id`, `user_id`,
// `assigned_by`, `ended_by` e `ended_at` NUNCA são atribuíveis em massa: o código fidedigno
// (CreateAccompaniment, EndAccompaniment, WriteAccompaniments) define-os com `forceFill`, a partir do
// aluno resolvido no âmbito da organização, do membro validado e de quem está autenticado.
#[Fillable(['responsibility', 'starts_on', 'ends_on', 'purpose', 'shared_note'])]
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
     * As medidas ancoradas no aluno NESTE acompanhamento (E13, incremento F). Terminado
     * o acompanhamento, ficam como a sua história.
     *
     * @return HasMany<Intervention, $this>
     */
    public function measures(): HasMany
    {
        return $this->hasMany(Intervention::class)->whereNull('class_id');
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
    public function scopeCurrent(Builder $query, ?CarbonInterface $on = null): void
    {
        $day = ($on ?? self::tenantToday())->toDateString();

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

    /**
     * TERMINADO — já vigorou e deixou de vigorar: começou até hoje e foi terminado
     * (`ended_at`) ou o seu fim já passou. Um acompanhamento agendado e cancelado
     * antes de começar nunca vigorou e não entra (decisão de 2026-12-09: a
     * história mostra o que existiu).
     *
     * @param  Builder<Accompaniment>  $query
     */
    public function scopeEnded(Builder $query, ?CarbonInterface $on = null): void
    {
        $day = ($on ?? self::tenantToday())->toDateString();

        $query->whereDate($query->getModel()->qualifyColumn('starts_on'), '<=', $day)
            ->where(fn (Builder $inner) => $inner
                ->whereNotNull($query->getModel()->qualifyColumn('ended_at'))
                ->orWhereDate($query->getModel()->qualifyColumn('ends_on'), '<', $day));
    }

    /**
     * O último dia em que vigorou (ou vigora): o fim, se o tem; senão o dia em que
     * foi terminado; senão nenhum (ainda em aberto).
     */
    public function lastDay(): ?CarbonInterface
    {
        return $this->ends_on ?? $this->ended_at;
    }

    /**
     * O mesmo critério do `scopeCurrent`, em memória — e, de propósito, comparado como DATAS
     * (`Y-m-d`), exatamente como a consulta compara: nunca instantes, que dependeriam do fuso.
     * O dia por omissão é o da ORGANIZAÇÃO do acompanhamento.
     */
    public function isCurrent(?CarbonInterface $on = null): bool
    {
        $day = ($on ?? self::todayFor((int) $this->organization_id))->toDateString();

        return $this->ended_at === null
            && $this->starts_on->toDateString() <= $day
            && ($this->ends_on === null || $this->ends_on->toDateString() >= $day);
    }

    /**
     * «HOJE» PARA UMA ORGANIZAÇÃO — a única fonte, `Organization::today()`. A organização
     * resolvida do pedido, quando é a mesma (sem ir à base de dados), ou a lida pelo id.
     */
    public static function todayFor(int $organizationId): CarbonImmutable
    {
        $tenant = app(CurrentOrganization::class);

        $organization = $tenant->isResolved() && (int) $tenant->id() === $organizationId
            ? $tenant->get()
            : Organization::query()->findOrFail($organizationId);

        return $organization->today();
    }

    /**
     * «Hoje» na organização resolvida; sem organização resolvida (código fora de um pedido), o
     * dia no fuso da aplicação — nunca chega a consultar nada sem tenant.
     */
    public static function tenantToday(): CarbonImmutable
    {
        $tenant = app(CurrentOrganization::class);

        return $tenant->isResolved() ? $tenant->get()->today() : CarbonImmutable::now(config('app.timezone'))->startOfDay();
    }
}
