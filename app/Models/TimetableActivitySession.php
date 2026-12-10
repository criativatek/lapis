<?php

namespace App\Models;

use App\Casts\ProtectedSessionSummary;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * O registo de UMA sessão de uma «outra atividade» do horário de um professor
 * (0.170.0): o sumário do apoio, da reunião ou do clube numa data concreta.
 *
 * NÃO É UMA AULA. Nunca é um `Lesson`, nunca entra em `LessonNumbering`, nunca
 * toca nas aulas de nenhuma turma. A turma (opcional) é uma referência
 * informativa copiada do bloco.
 *
 * Só existe quando o professor guarda. A identificação (`activity_kind`,
 * `activity_title`, `class_id`, as horas) é uma CÓPIA tirada na criação: a
 * sessão continua legível e identificável se o bloco for alterado, fechado ou
 * eliminado (a FK é `nullOnDelete`).
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $user_id
 * @property int|null $timetable_activity_id
 * @property string $activity_kind
 * @property string $activity_title
 * @property int|null $class_id
 * @property int|null $academic_year_id
 * @property Carbon $occurs_on
 * @property string $starts_at
 * @property string $ends_at
 * @property int|null $duration_minutes
 * @property string|null $summary
 * @property string|null $next_steps
 * @property bool $share_next_steps
 * @property TimetableActivitySessionStatus $status
 * @property SessionNotHeldReason|null $not_held_reason
 * @property bool $has_participants
 * @property int|null $rescheduled_from_id
 * @property int|null $session_number
 */
#[Fillable([
    'user_id', 'timetable_activity_id', 'activity_kind', 'activity_title', 'class_id', 'academic_year_id',
    'occurs_on', 'starts_at', 'ends_at', 'duration_minutes', 'summary', 'next_steps', 'share_next_steps',
    'status', 'not_held_reason', 'has_participants', 'rescheduled_from_id', 'session_number',
])]
class TimetableActivitySession extends Model
{
    use BelongsToOrganization, HasUlids;

    /** O limite do sumário, em caracteres: o mesmo da validação. */
    public const int SUMMARY_MAX = 16000;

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
            'occurs_on' => 'date',
            'duration_minutes' => 'integer',
            // Em claro sem participantes, cifrado com eles (ver o cast).
            'summary' => ProtectedSessionSummary::class,
            // Texto novo sobre crianças (E13, D9): cifrado desde a primeira escrita.
            'next_steps' => 'encrypted',
            'share_next_steps' => 'boolean',
            'status' => TimetableActivitySessionStatus::class,
            'not_held_reason' => SessionNotHeldReason::class,
            'has_participants' => 'boolean',
            'session_number' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<TimetableActivity, $this>
     */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(TimetableActivity::class, 'timetable_activity_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<SchoolClass, $this>
     */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    /**
     * @return BelongsTo<AcademicYear, $this>
     */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    /**
     * Os registos por aluno desta sessão (E13, EE09). Uma linha aqui faz da
     * sessão história do acompanhamento.
     *
     * @return HasMany<TimetableActivitySessionParticipant, $this>
     */
    public function participants(): HasMany
    {
        return $this->hasMany(TimetableActivitySessionParticipant::class);
    }

    /**
     * As medidas ativas dos participantes a que esta sessão se liga (opcional).
     *
     * @return BelongsToMany<Intervention, $this>
     */
    public function interventions(): BelongsToMany
    {
        return $this->belongsToMany(Intervention::class, 'timetable_activity_session_interventions', 'timetable_activity_session_id', 'intervention_id')
            ->withTimestamps();
    }

    /**
     * As etiquetas da sessão (diário com etiquetas, decisão 4 do contributo 1): do sistema ou
     * pessoais do autor. Só o autor as lê, como o sumário.
     *
     * @return BelongsToMany<DiaryTag, $this>
     */
    public function tags(): BelongsToMany
    {
        // Pela ordem em que foram escolhidas: é a ordem do sumário gerado.
        return $this->belongsToMany(DiaryTag::class, 'timetable_activity_session_tags', 'timetable_activity_session_id', 'diary_tag_id')
            ->withTimestamps()
            ->orderBy('timetable_activity_session_tags.id');
    }

    /**
     * Os recursos do banco de recursos e estratégias REFERIDOS na sessão (EE17, §10.24). Só o
     * autor os lê, como o sumário e as etiquetas.
     *
     * @return BelongsToMany<PedagogicalResource, $this>
     */
    public function resources(): BelongsToMany
    {
        return $this->belongsToMany(PedagogicalResource::class, 'timetable_activity_session_resources', 'timetable_activity_session_id', 'pedagogical_resource_id')
            ->withTimestamps()
            ->orderBy('timetable_activity_session_resources.id');
    }

    /**
     * Os objetivos individuais TRABALHADOS na sessão, de cada aluno participante — escolhidos,
     * nunca pré-selecionados. O aluno é o do objetivo.
     *
     * @return BelongsToMany<StudentGoal, $this>
     */
    public function workedGoals(): BelongsToMany
    {
        return $this->belongsToMany(StudentGoal::class, 'timetable_activity_session_goals', 'timetable_activity_session_id', 'student_goal_id')
            ->withTimestamps();
    }

    /**
     * A sessão original, quando esta foi criada ao reagendar uma que não se
     * realizou.
     *
     * @return BelongsTo<TimetableActivitySession, $this>
     */
    public function rescheduledFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'rescheduled_from_id');
    }

    /**
     * A sessão em que esta foi reagendada, se houver.
     *
     * @return HasOne<TimetableActivitySession, $this>
     */
    public function rescheduledTo(): HasOne
    {
        return $this->hasOne(self::class, 'rescheduled_from_id');
    }

    public function hasSummary(): bool
    {
        return trim((string) $this->summary) !== '';
    }

    /**
     * «Tem registos»: texto não vazio OU estado diferente de «por realizar».
     * É o que nunca se perde nem se desloca quando o bloco muda.
     */
    public function hasRecords(): bool
    {
        return $this->hasSummary()
            || $this->status !== TimetableActivitySessionStatus::Planned
            || $this->rescheduled_from_id !== null
            || $this->has_participants
            || trim((string) $this->next_steps) !== ''
            || ($this->exists && DB::table('timetable_activity_session_tags')->where('timetable_activity_session_id', $this->getKey())->exists())
            || ($this->exists && DB::table('timetable_activity_session_resources')->where('timetable_activity_session_id', $this->getKey())->exists());
    }

    /**
     * @param  Builder<TimetableActivitySession>  $query
     * @return Builder<TimetableActivitySession>
     */
    public function scopeWithRecords(Builder $query): Builder
    {
        return $query->where(function (Builder $inner): void {
            $inner->where('status', '!=', TimetableActivitySessionStatus::Planned->value)
                ->orWhereNotNull('rescheduled_from_id')
                ->orWhere('has_participants', true)
                // Pela tabela de ligação, sem o âmbito das etiquetas: corre também sem organização resolvida.
                ->orWhereExists(fn ($tags) => $tags->select(DB::raw(1))->from('timetable_activity_session_tags')
                    ->whereColumn('timetable_activity_session_tags.timetable_activity_session_id', 'timetable_activity_sessions.id'))
                // Os recursos referidos (EE17) contam como as etiquetas.
                ->orWhereExists(fn ($resources) => $resources->select(DB::raw(1))->from('timetable_activity_session_resources')
                    ->whereColumn('timetable_activity_session_resources.timetable_activity_session_id', 'timetable_activity_sessions.id'))
                ->orWhere(function (Builder $text): void {
                    $text->whereNotNull('summary')->where('summary', '!=', '');
                })
                ->orWhere(function (Builder $text): void {
                    $text->whereNotNull('next_steps')->where('next_steps', '!=', '');
                });
        });
    }

    /**
     * @param  Builder<TimetableActivitySession>  $query
     * @return Builder<TimetableActivitySession>
     */
    public function scopeWithoutRecords(Builder $query): Builder
    {
        return $query->where('status', TimetableActivitySessionStatus::Planned->value)
            ->whereNull('rescheduled_from_id')
            ->where('has_participants', false)
            ->whereNotExists(fn ($tags) => $tags->select(DB::raw(1))->from('timetable_activity_session_tags')
                ->whereColumn('timetable_activity_session_tags.timetable_activity_session_id', 'timetable_activity_sessions.id'))
            ->whereNotExists(fn ($resources) => $resources->select(DB::raw(1))->from('timetable_activity_session_resources')
                ->whereColumn('timetable_activity_session_resources.timetable_activity_session_id', 'timetable_activity_sessions.id'))
            ->where(function (Builder $inner): void {
                $inner->whereNull('summary')->orWhere('summary', '');
            })
            ->where(function (Builder $inner): void {
                $inner->whereNull('next_steps')->orWhere('next_steps', '');
            });
    }
}
