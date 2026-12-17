<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\AccompanimentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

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
 * RESPONSABILIDADES (docs/domain-model.md §10.11). Um acompanhamento tem UMA OU MAIS
 * responsabilidades — as do PROFISSIONAL para com o aluno, que não são as modalidades dos
 * apoios do horário. A lista vive em `accompaniment_responsibilities` (uma linha por
 * responsabilidade) e lê-se por `responsibilities()`, sempre pela ordem do vocabulário;
 * escreve-se por `syncResponsibilities()`. A coluna `responsibility` é LEGADO: guarda a
 * responsabilidade principal (a primeira da lista), escrita em paralelo para que o código
 * da versão anterior continue a funcionar — a retirar numa versão futura. Nenhuma leitura
 * nova deve decidir por ela.
 *
 * `shared_note` é o campo «O que fazer na aula com este aluno»: indicações só pedagógicas
 * para os professores das turmas do aluno (sem diagnósticos nem informação clínica). A
 * coluna e a chave do backup mantêm o nome antigo.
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
 * @property AccompanimentResponsibility $responsibility legado: a responsabilidade principal
 * @property-read Collection<int, AccompanimentResponsibilityEntry> $responsibilityEntries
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
     * A lista de responsabilidades vem SEMPRE com o acompanhamento (uma consulta por
     * leitura, nunca uma por linha): todas as apresentações a mostram.
     *
     * @var list<string>
     */
    protected $with = ['responsibilityEntries'];

    /**
     * As linhas são um pormenor de armazenamento: nunca seguem numa serialização.
     *
     * @var list<string>
     */
    protected $hidden = ['responsibilityEntries'];

    /**
     * NUNCA ZERO. Qualquer caminho que grave um acompanhamento (formulário, restauro,
     * reatribuição) deixa-o com pelo menos uma linha de responsabilidade: ao criar, a
     * principal; e quando alguém escreve diretamente a coluna antiga, ela passa a ser a
     * única (é o que essa escrita sempre quis dizer). A lista escreve-se por
     * `syncResponsibilities()`, que grava primeiro as linhas — e então isto não mexe em nada.
     */
    protected static function booted(): void
    {
        static::saved(function (self $accompaniment): void {
            if (! $accompaniment->wasRecentlyCreated && ! $accompaniment->wasChanged('responsibility')) {
                return;
            }

            // No evento `saved` os originais ainda não foram sincronizados: lê-se o atributo cru.
            $principal = $accompaniment->getAttributes()['responsibility'] ?? null;

            if (! is_string($principal) || $principal === '') {
                return;
            }

            $rows = $accompaniment->responsibilityEntries()->pluck('responsibility')
                ->map(fn ($value): string => $value instanceof AccompanimentResponsibility ? $value->value : (string) $value)
                ->all();

            if (in_array($principal, $rows, true)) {
                return;
            }

            if ($rows !== [] && $accompaniment->wasChanged('responsibility')) {
                $accompaniment->responsibilityEntries()->delete();
            } elseif ($rows !== []) {
                return;
            }

            $accompaniment->responsibilityEntries()->create(['responsibility' => $principal]);
            $accompaniment->unsetRelation('responsibilityEntries');
        });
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
     * As linhas da lista de responsabilidades. Ler por `responsibilities()`.
     *
     * @return HasMany<AccompanimentResponsibilityEntry, $this>
     */
    public function responsibilityEntries(): HasMany
    {
        return $this->hasMany(AccompanimentResponsibilityEntry::class);
    }

    /**
     * AS RESPONSABILIDADES deste acompanhamento, pela ordem ESTÁVEL do vocabulário (nunca
     * pela ordem em que foram escolhidas). Um acompanhamento gravado por código anterior a
     * esta lista (sem linhas) lê-se pela coluna antiga.
     *
     * @return list<AccompanimentResponsibility>
     */
    public function responsibilities(): array
    {
        $held = $this->responsibilityEntries
            ->map(fn (AccompanimentResponsibilityEntry $entry): string => $entry->responsibility->value)
            ->all();

        if ($held === []) {
            // Sem linhas (gravado por código anterior, ou ainda por gravar): a coluna antiga,
            // lida crua — numa consulta que não a selecionou não há o que devolver.
            $legacy = $this->getAttributes()['responsibility'] ?? null;
            $principal = is_string($legacy) ? AccompanimentResponsibility::tryFrom($legacy) : null;

            return $principal === null ? [] : [$principal];
        }

        return array_values(array_filter(
            AccompanimentResponsibility::cases(),
            fn (AccompanimentResponsibility $case): bool => in_array($case->value, $held, true),
        ));
    }

    /**
     * Os códigos, pela mesma ordem — o que vai para a auditoria, o backup e os formulários.
     *
     * @return list<string>
     */
    public function responsibilityValues(): array
    {
        return array_map(fn (AccompanimentResponsibility $responsibility): string => $responsibility->value, $this->responsibilities());
    }

    /**
     * As designações, pela mesma ordem.
     *
     * @return list<string>
     */
    public function responsibilityLabels(): array
    {
        return array_map(fn (AccompanimentResponsibility $responsibility): string => (string) $responsibility->label(), $this->responsibilities());
    }

    /**
     * Todas as designações numa só linha («Apoio direto, Coadjuvação em sala») — o texto
     * que as apresentações mostram onde antes mostravam uma.
     */
    public function responsibilitiesLabel(): string
    {
        return implode(', ', $this->responsibilityLabels());
    }

    public function holdsResponsibility(AccompanimentResponsibility $responsibility): bool
    {
        return in_array($responsibility, $this->responsibilities(), true);
    }

    /**
     * ALGUMA das responsabilidades implica sessões de apoio no horário? É a pergunta do
     * aviso «Sem apoio marcado» (AccompanimentResponsibility::involvesSupportSessions).
     */
    public function involvesSupportSessions(): bool
    {
        foreach ($this->responsibilities() as $responsibility) {
            if ($responsibility->involvesSupportSessions()) {
                return true;
            }
        }

        return false;
    }

    /**
     * GRAVA A LISTA: exatamente estas responsabilidades (sem repetidas, pelo menos uma), e a
     * principal — a primeira pela ordem do vocabulário — na coluna antiga. O acompanhamento
     * tem de estar gravado. Devolve se alguma coisa mudou.
     *
     * @param  iterable<AccompanimentResponsibility|string>  $responsibilities
     */
    public function syncResponsibilities(iterable $responsibilities): bool
    {
        $wanted = self::normaliseResponsibilities($responsibilities);

        if ($wanted === []) {
            throw new InvalidArgumentException('Um acompanhamento tem sempre pelo menos uma responsabilidade.');
        }

        if (! $this->exists) {
            throw new InvalidArgumentException('O acompanhamento tem de estar gravado antes de receber a lista de responsabilidades.');
        }

        $current = $this->responsibilityEntries()->pluck('responsibility')
            ->map(fn ($value): string => $value instanceof AccompanimentResponsibility ? $value->value : (string) $value)
            ->all();
        $toAdd = array_values(array_diff($wanted, $current));
        $toRemove = array_values(array_diff($current, $wanted));

        if ($toRemove !== []) {
            $this->responsibilityEntries()->whereIn('responsibility', $toRemove)->delete();
        }

        foreach ($toAdd as $value) {
            $this->responsibilityEntries()->create(['responsibility' => $value]);
        }

        $principalChanged = $this->getRawOriginal('responsibility') !== $wanted[0];

        if ($principalChanged) {
            $this->responsibility = AccompanimentResponsibility::from($wanted[0]);
            $this->save();
        }

        $this->unsetRelation('responsibilityEntries');

        return $toAdd !== [] || $toRemove !== [] || $principalChanged;
    }

    /**
     * Uma lista de códigos válidos, sem repetidos, pela ordem do vocabulário.
     *
     * @param  iterable<AccompanimentResponsibility|string>  $responsibilities
     * @return list<string>
     */
    public static function normaliseResponsibilities(iterable $responsibilities): array
    {
        $values = [];

        foreach ($responsibilities as $responsibility) {
            $values[] = $responsibility instanceof AccompanimentResponsibility
                ? $responsibility->value
                : AccompanimentResponsibility::from((string) $responsibility)->value;
        }

        return array_values(array_filter(
            array_map(fn (AccompanimentResponsibility $case): string => $case->value, AccompanimentResponsibility::cases()),
            fn (string $value): bool => in_array($value, $values, true),
        ));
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
     * TEM ESTA RESPONSABILIDADE ENTRE AS SUAS. É A consulta de «quem acompanha com a
     * responsabilidade X» (pedidos de colaboração): uma linha na lista; ou, num
     * acompanhamento gravado por código anterior à lista (sem linha nenhuma), a coluna antiga.
     *
     * @param  Builder<Accompaniment>  $query
     */
    public function scopeHoldingResponsibility(Builder $query, AccompanimentResponsibility|string $responsibility): void
    {
        $value = $responsibility instanceof AccompanimentResponsibility ? $responsibility->value : $responsibility;

        $this->constrainToResponsibility($query, fn ($rows, string $column) => $rows->where($column, $value));
    }

    /**
     * O mesmo, contra uma COLUNA da consulta exterior (p. ex.
     * `collaboration_requests.recipient_responsibility`).
     *
     * @param  Builder<Accompaniment>  $query
     */
    public function scopeHoldingResponsibilityColumn(Builder $query, string $column): void
    {
        $this->constrainToResponsibility($query, fn ($rows, string $own) => $rows->whereColumn($own, $column));
    }

    /**
     * Tem ALGUMA destas responsabilidades.
     *
     * @param  Builder<Accompaniment>  $query
     * @param  list<string>  $responsibilities
     */
    public function scopeHoldingAnyResponsibility(Builder $query, array $responsibilities): void
    {
        $this->constrainToResponsibility($query, fn ($rows, string $column) => $rows->whereIn($column, $responsibilities));
    }

    /**
     * @param  Builder<Accompaniment>  $query
     * @param  callable(mixed, string): mixed  $match  aplica a comparação à coluna indicada
     */
    private function constrainToResponsibility(Builder $query, callable $match): void
    {
        $key = $query->getModel()->qualifyColumn('id');
        $legacy = $query->getModel()->qualifyColumn('responsibility');
        $rows = fn ($sub) => $sub->selectRaw('1')
            ->from('accompaniment_responsibilities')
            ->whereColumn('accompaniment_responsibilities.accompaniment_id', $key);

        $query->where(fn (Builder $held) => $held
            ->whereExists(function ($sub) use ($rows, $match): void {
                $match($rows($sub), 'accompaniment_responsibilities.responsibility');
            })
            ->orWhere(fn (Builder $old) => $match($old, $legacy)
                ->whereNotExists(function ($sub) use ($rows): void {
                    $rows($sub);
                })));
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
