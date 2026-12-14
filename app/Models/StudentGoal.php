<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Um objetivo individual de um aluno (E13, contributo 1, decisão 3; EE10;
 * docs/domain-model.md §10.15).
 *
 * ANCORADO NUM ACOMPANHAMENTO. Nasce do acompanhamento VIGENTE de quem o cria
 * (`accompaniment_id`), com a autoria preservada (`created_by`). Enquanto essa âncora está
 * em vigor, o objetivo está ATIVO: quem acompanha hoje o aluno lê-o e escreve-o (um só
 * registo, vários leitores). Quando a âncora termina, o objetivo é HISTÓRIA: só se
 * consulta, e quem não o escreveu lê só a existência, o período, o estado e o que foi
 * partilhado (StudentGoalReader).
 *
 * PARTILHA COM A TURMA, por objetivo e desligada por omissão: partilhar mostra aos
 * professores das turmas do aluno a descrição, a área, o prazo, o estado e as estratégias
 * — nunca a situação inicial, o resultado pretendido, os critérios, as observações nem as
 * revisões.
 *
 * Os textos são cifrados em repouso e nunca entram em pesquisas, emails, notificações,
 * títulos de página nem em contexto enviado à IA.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $student_id
 * @property int $accompaniment_id
 * @property int|null $continued_from_goal_id
 * @property int $created_by
 * @property GoalArea|null $area
 * @property string|null $description
 * @property string|null $initial_situation
 * @property string|null $expected_outcome
 * @property Carbon $starts_on
 * @property Carbon|null $due_on
 * @property string|null $strategies
 * @property string|null $monitoring_criteria
 * @property GoalIndicatorType $indicator_type
 * @property string|null $indicator_unit
 * @property string|null $indicator_target
 * @property GoalStatus $status
 * @property Carbon|null $status_changed_on
 * @property int|null $status_changed_by
 * @property bool $share_with_class_teachers
 * @property int|null $updated_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
// SÓ O QUE O FORMULÁRIO ESCREVE. O aluno, a âncora, a autoria, o estado e quem o mudou
// definem-nos as ações (CreateStudentGoal, ChangeStudentGoalStatus) com `forceFill`.
#[Fillable([
    'area', 'description', 'initial_situation', 'expected_outcome', 'starts_on', 'due_on',
    'strategies', 'monitoring_criteria', 'indicator_type', 'indicator_unit', 'indicator_target',
    'share_with_class_teachers',
])]
class StudentGoal extends Model
{
    use BelongsToOrganization, HasUlids;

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
            'area' => GoalArea::class,
            'description' => 'encrypted',
            'initial_situation' => 'encrypted',
            'expected_outcome' => 'encrypted',
            'strategies' => 'encrypted',
            'monitoring_criteria' => 'encrypted',
            'starts_on' => 'date',
            'due_on' => 'date',
            'indicator_type' => GoalIndicatorType::class,
            'indicator_target' => 'decimal:2',
            'status' => GoalStatus::class,
            'status_changed_on' => 'date',
            'share_with_class_teachers' => 'boolean',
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
     * A âncora: o acompanhamento de quem criou o objetivo.
     *
     * @return BelongsTo<Accompaniment, $this>
     */
    public function accompaniment(): BelongsTo
    {
        return $this->belongsTo(Accompaniment::class);
    }

    /**
     * CONTINUIDADE (§10.19): o objetivo de um acompanhamento terminado de que este é a
     * continuação — copiado, nunca movido. O original fica com as observações e as revisões.
     *
     * @return BelongsTo<StudentGoal, $this>
     */
    public function continuedFrom(): BelongsTo
    {
        return $this->belongsTo(StudentGoal::class, 'continued_from_goal_id');
    }

    /**
     * Os objetivos que continuam este (normalmente nenhum ou um).
     *
     * @return HasMany<StudentGoal, $this>
     */
    public function continuations(): HasMany
    {
        return $this->hasMany(StudentGoal::class, 'continued_from_goal_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Os profissionais responsáveis — utilizadores, nunca nomes em texto livre.
     *
     * @return BelongsToMany<User, $this>
     */
    public function responsibles(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'student_goal_responsibles')->withTimestamps();
    }

    /**
     * @return HasMany<StudentGoalObservation, $this>
     */
    public function observations(): HasMany
    {
        return $this->hasMany(StudentGoalObservation::class);
    }

    /**
     * @return HasMany<StudentGoalReview, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(StudentGoalReview::class);
    }

    /**
     * As sessões do diário em que o objetivo foi TRABALHADO (decisão 4 do contributo 1).
     *
     * @return BelongsToMany<TimetableActivitySession, $this>
     */
    public function workedInSessions(): BelongsToMany
    {
        return $this->belongsToMany(TimetableActivitySession::class, 'timetable_activity_session_goals', 'student_goal_id', 'timetable_activity_session_id')
            ->withTimestamps();
    }

    /**
     * As medidas que servem este objetivo (EE06; MeasureGoalLinks). As eliminadas ficam de fora.
     *
     * @return BelongsToMany<Intervention, $this>
     */
    public function measures(): BelongsToMany
    {
        return $this->belongsToMany(Intervention::class, 'intervention_student_goals', 'student_goal_id', 'intervention_id')
            ->withTimestamps();
    }

    /**
     * Os recursos do banco de recursos e estratégias REFERIDOS neste objetivo (EE17, §10.24): quem
     * lê o objetivo por inteiro vê o título, o tipo e a ligação de cada um, por causa da
     * referência. Pela ordem em que foram escolhidos.
     *
     * @return BelongsToMany<PedagogicalResource, $this>
     */
    public function resources(): BelongsToMany
    {
        return $this->belongsToMany(PedagogicalResource::class, 'student_goal_resources', 'student_goal_id', 'pedagogical_resource_id')
            ->withTimestamps()
            ->withPivot('added_by')
            ->orderBy('student_goal_resources.id');
    }

    /**
     * ATIVO: a âncora está em vigor. Um objetivo de um acompanhamento terminado é
     * história — consulta-se, não se escreve.
     */
    public function isActive(): bool
    {
        return $this->accompaniment->isCurrent();
    }
}
