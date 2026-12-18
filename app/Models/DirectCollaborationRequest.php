<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Um PEDIDO DIRETO entre duas contas pessoais — o «envelope de troca»
 * (docs/colaboracao-entre-contas-pessoais.md, secção 3; docs/domain-model.md §10.23).
 *
 * FORA DO ISOLAMENTO POR ORGANIZAÇÃO, e por isso SEM NADA DE NENHUMA ORGANIZAÇÃO: nenhuma chave
 * para alunos, turmas ou acompanhamentos. Guarda só o que foi escrito para as duas partes
 * lerem — o tipo, a finalidade, as observações, as estratégias já tentadas, o prazo, o momento e, se quem
 * pede quis, uma IDENTIFICAÇÃO MÍNIMA do aluno escrita por ele (`student_label`). Tudo cifrado.
 *
 * Os tipos, os estados e os eventos são OS DOS PEDIDOS INTERNOS (CollaborationRequestKind,
 * CollaborationRequestStatus, CollaborationRequestEventType) e os gestos os de um pedido a um
 * membro nomeado (DirectCollaborationAccess): não é um segundo mecanismo, é o mesmo com outro
 * destinatário — uma pessoa, noutra conta.
 *
 * Só as duas partes o leem (404 a todos os outros). Nada daqui entra em IA, pesquisa,
 * títulos de página, emails com conteúdo nem auditoria com texto.
 *
 * @property int $id
 * @property string $ulid
 * @property int $relationship_id
 * @property int $requester_id
 * @property int $recipient_id
 * @property CollaborationRequestKind $kind
 * @property string|null $kind_other
 * @property string|null $student_label
 * @property string|null $purpose
 * @property string|null $observations
 * @property string|null $strategies_tried
 * @property Carbon|null $due_on
 * @property Carbon|null $moment_on
 * @property string|null $moment_starts_at
 * @property string|null $moment_ends_at
 * @property CollaborationRequestStatus $status
 * @property Carbon|null $status_changed_at
 * @property Carbon|null $completed_on
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class DirectCollaborationRequest extends Model
{
    use HasUlids;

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
            'status' => CollaborationRequestStatus::class,
            'student_label' => 'encrypted',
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
     * @return BelongsTo<CollaborationRelationship, $this>
     */
    public function relationship(): BelongsTo
    {
        return $this->belongsTo(CollaborationRelationship::class, 'relationship_id');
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
     * @return HasMany<DirectCollaborationRequestEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(DirectCollaborationRequestEvent::class);
    }

    /**
     * O momento do pedido (0.260.0, como o dos pedidos internos, E14-3): o dia e, se indicado, o
     * intervalo de horas («HH:MM»). Escrito por quem pede, lido pelas duas partes.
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

    public function isParty(User $user): bool
    {
        return in_array((int) $user->getKey(), [(int) $this->requester_id, (int) $this->recipient_id], true);
    }
}
