<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Um pedido de colaboração (E14, primeira versão; docs/domain-model.md §10.23).
 *
 * CONTEXTUAL: um aluno a que quem pede já chega (StudentAccess — leciona a turma sem ser
 * observador, ou acompanha-o hoje) e o contexto que o autoriza (`context_class_id` OU
 * `context_accompaniment_id`). Dirige-se a um membro nomeado, a quem acompanha hoje o
 * aluno (a responsabilidade competente) ou, numa conta pessoal, a uma pessoa de fora.
 *
 * NÃO DÁ ACESSO NOVO AO ALUNO. Quem recebe lê o conteúdo do pedido, a identificação do
 * aluno e o rótulo do contexto — e mais nada; o resto continua a decidir-se em
 * StudentAccess (CollaborationRequestAccess).
 *
 * NÃO É UM PROCEDIMENTO LEGAL: não é a identificação da necessidade de medidas.
 *
 * Os textos são cifrados em repouso e nunca entram em notificações, emails, títulos de
 * página, pesquisa, registos de auditoria nem em contexto enviado à IA.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $student_id
 * @property int $requester_id
 * @property int|null $context_class_id
 * @property int|null $context_accompaniment_id
 * @property int|null $intervention_id
 * @property int|null $instrument_id
 * @property CollaborationRequestKind $kind
 * @property string|null $kind_other
 * @property CollaborationRecipientType $recipient_type
 * @property int|null $recipient_id
 * @property AccompanimentResponsibility|null $recipient_responsibility
 * @property string|null $external_recipient
 * @property int|null $assignee_id
 * @property string|null $purpose
 * @property string|null $observations
 * @property string|null $strategies_tried
 * @property Carbon|null $due_on
 * @property Carbon|null $moment_on
 * @property string|null $moment_starts_at
 * @property string|null $moment_ends_at
 * @property CollaborationRequestStatus $status
 * @property Carbon|null $status_changed_at
 * @property int|null $completed_accompaniment_id
 * @property Carbon|null $completed_on
 * @property int|null $completed_session_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
// SÓ O QUE O FORMULÁRIO ESCREVE. O aluno, o contexto, quem pede, o destinatário, o estado
// e quem assumiu definem-nos as ações (CreateCollaborationRequest,
// TransitionCollaborationRequest) com `forceFill`, a partir do que o servidor resolveu.
#[Fillable(['kind', 'purpose', 'observations', 'strategies_tried', 'due_on', 'external_recipient'])]
class CollaborationRequest extends Model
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
            'kind' => CollaborationRequestKind::class,
            'recipient_type' => CollaborationRecipientType::class,
            'recipient_responsibility' => AccompanimentResponsibility::class,
            'status' => CollaborationRequestStatus::class,
            'external_recipient' => 'encrypted',
            'kind_other' => 'encrypted',
            'purpose' => 'encrypted',
            'observations' => 'encrypted',
            'strategies_tried' => 'encrypted',
            'due_on' => 'date',
            'moment_on' => 'date',
            'completed_on' => 'date',
            'status_changed_at' => 'datetime',
        ];
    }

    /**
     * A designação CURTA do tipo (só a categoria): a de defeito, para notificações, emails, agendas,
     * resumos e registos. Nunca leva a especificação de «Outros».
     */
    public function kindLabel(): string
    {
        return $this->kind->label();
    }

    /**
     * A designação COMPLETA («Outros — {especificação}»): só para os ecrãs de quem pode ler o pedido.
     */
    public function kindFullLabel(): string
    {
        return $this->kind->displayLabel($this->kind_other);
    }

    /**
     * @return BelongsTo<Student, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    /**
     * @return BelongsTo<SchoolClass, $this>
     */
    public function contextClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'context_class_id');
    }

    /**
     * @return BelongsTo<Accompaniment, $this>
     */
    public function contextAccompaniment(): BelongsTo
    {
        return $this->belongsTo(Accompaniment::class, 'context_accompaniment_id');
    }

    /**
     * @return BelongsTo<Intervention, $this>
     */
    public function intervention(): BelongsTo
    {
        return $this->belongsTo(Intervention::class);
    }

    /**
     * O elemento de avaliação de onde o pedido partiu (opcional). Só quem pede o lê.
     *
     * @return BelongsTo<Instrument, $this>
     */
    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }

    /**
     * @return BelongsTo<Accompaniment, $this>
     */
    public function completedAccompaniment(): BelongsTo
    {
        return $this->belongsTo(Accompaniment::class, 'completed_accompaniment_id');
    }

    /**
     * A sessão de apoio de quem concluiu, referida na conclusão (E14-5). Só quem concluiu a
     * pode abrir: quem pede lê apenas que o pedido foi «concretizado numa sessão de apoio».
     *
     * @return BelongsTo<TimetableActivitySession, $this>
     */
    public function completedSession(): BelongsTo
    {
        return $this->belongsTo(TimetableActivitySession::class, 'completed_session_id');
    }

    /**
     * O momento do pedido (E14-3): o dia e, se indicado, o intervalo de horas («HH:MM»).
     *
     * @return array{on: string, starts_at: string|null, ends_at: string|null}|null
     */
    public function moment(): ?array
    {
        if ($this->moment_on === null) {
            return null;
        }

        return [
            'on' => $this->moment_on->toDateString(),
            'starts_at' => $this->moment_starts_at === null ? null : substr($this->moment_starts_at, 0, 5),
            'ends_at' => $this->moment_ends_at === null ? null : substr($this->moment_ends_at, 0, 5),
        ];
    }

    /**
     * @return HasMany<CollaborationRequestEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(CollaborationRequestEvent::class);
    }

    public function isExternal(): bool
    {
        return $this->recipient_type === CollaborationRecipientType::External;
    }
}
