<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;

/**
 * UM APOIO POR AGENDAR (E13, EE19; docs/domain-model.md §10.19): numa reatribuição, quem a fez
 * escolheu que este aluno passa, de um apoio do profissional anterior, para um apoio do novo
 * profissional — que ainda não existe. A participação antiga terminou na véspera (ou hoje, se
 * a mudança foi hoje); o novo profissional agenda o apoio no SEU horário, com o dia, a hora e o
 * local que escolher. Nada do horário de quem saía se copia.
 *
 * DERIVADO, NUNCA FECHADO À MÃO: está por agendar enquanto o acompanhamento novo vigora e o
 * aluno não está em nenhum apoio do novo profissional desde essa data (`scopePendingFor`).
 * Pô-lo num apoio — novo ou um que já exista — resolve-o, sem escrita aqui.
 *
 * Só ids, uma modalidade e datas: nenhum texto sobre o aluno.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $student_id
 * @property int $accompaniment_id
 * @property int $from_accompaniment_id
 * @property int|null $from_activity_id
 * @property SupportModality|null $modality
 * @property Carbon $starts_on
 * @property int $created_by
 */
class SupportHandover extends Model
{
    use BelongsToOrganization, HasUlids;

    /**
     * Nada se escreve em massa: só ReassignAccompaniment cria estas linhas, com `forceFill`.
     *
     * @var list<string>
     */
    protected $guarded = ['*'];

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
            'modality' => SupportModality::class,
            'starts_on' => 'date',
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
     * O acompanhamento NOVO: o de quem agenda.
     *
     * @return BelongsTo<Accompaniment, $this>
     */
    public function accompaniment(): BelongsTo
    {
        return $this->belongsTo(Accompaniment::class);
    }

    /**
     * Por agendar para este profissional: dos seus acompanhamentos vigentes, e o aluno ainda
     * não entrou em nenhum apoio dele que vigore desde a data da passagem (uma participação
     * aberta, ou que acabe nessa data ou depois). Uma consulta.
     *
     * @param  Builder<SupportHandover>  $query
     */
    public function scopePendingFor(Builder $query, User $professional): void
    {
        $table = $query->getModel()->getTable();

        $query->whereIn($query->getModel()->qualifyColumn('accompaniment_id'), Accompaniment::query()->current()->forProfessional($professional)->select('id'))
            ->whereNotExists(fn (QueryBuilder $placed) => $placed->selectRaw('1')
                ->from('timetable_activity_participants')
                ->join('timetable_activities', 'timetable_activities.id', '=', 'timetable_activity_participants.timetable_activity_id')
                ->whereColumn('timetable_activity_participants.student_id', "{$table}.student_id")
                ->whereColumn('timetable_activity_participants.organization_id', "{$table}.organization_id")
                ->where('timetable_activities.user_id', $professional->getKey())
                ->where('timetable_activities.kind', TimetableActivityKind::StudentSupport->value)
                ->where(fn (QueryBuilder $open) => $open
                    ->whereNull('timetable_activity_participants.ends_on')
                    ->orWhereColumn('timetable_activity_participants.ends_on', '>=', "{$table}.starts_on")));
    }
}
