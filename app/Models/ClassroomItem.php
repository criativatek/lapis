<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Um recurso reutilizável da Sala de Aula que o professor escreveu (opção C): de UMA pessoa,
 * em todas as organizações — segue a pessoa como `users`, sem `organization_id` nem âmbito
 * global. Só o dono o lê ou altera (ClassroomItemPolicy responde 404 a qualquer outra pessoa).
 * Sem dados de alunos: fica fora das cópias da organização e sai com a conta.
 *
 * O significado das colunas depende do tipo (`kind`):
 *
 *  - `phrase`: `title` é a CATEGORIA da frase (leitura, encerramento, estudo, …) e `body` o
 *    texto da frase; sem duração nem ambiente. Até 200 por pessoa.
 *  - `activity`: `title` é o nome, `body` as instruções, `duration_minutes` e `ambient`
 *    facultativos (ambiente nulo = o predefinido do professor). Até 50 por pessoa.
 *  - `reading`: a leitura individual — `title` é o nome, `body` o título discreto (facultativo),
 *    `duration_minutes` e `ambient` obrigatórios. Uma por pessoa.
 *  - `closing`: a mensagem de fecho própria — só `body`. Uma por pessoa.
 *
 * `revision` começa em 1 e sobe a cada gravação: deteta a de outra janela ou dispositivo (409).
 * O tipo nunca muda depois de criado.
 *
 * Nenhum campo é atribuível em massa: ClassroomItemController define tudo com `forceFill`.
 *
 * @property int $id
 * @property string $ulid
 * @property int $user_id
 * @property ClassroomItemKind $kind
 * @property string|null $title
 * @property string|null $body
 * @property int|null $duration_minutes
 * @property ClassroomAmbient|null $ambient
 * @property int $position
 * @property int $revision
 * @property string|null $client_key
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class ClassroomItem extends Model
{
    use HasUlids;

    /** As categorias de uma frase própria — guardada em `title`. */
    public const PHRASE_CATEGORIES = [
        'leitura', 'encerramento', 'estudo', 'concentracao', 'criatividade',
        'colaboracao', 'experimentacao', 'debate', 'avaliacao',
    ];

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
            'kind' => ClassroomItemKind::class,
            'ambient' => ClassroomAmbient::class,
            'duration_minutes' => 'integer',
            'position' => 'integer',
            'revision' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOwnedBy(User $user): bool
    {
        return (int) $this->user_id === (int) $user->getKey();
    }

    /**
     * O contrato JSON de um item, o mesmo em todas as respostas.
     *
     * @return array{ulid: string, kind: string, title: string|null, body: string|null, duration_minutes: int|null, ambient: string|null, position: int, revision: int}
     */
    public function toClassroomArray(): array
    {
        return [
            'ulid' => $this->ulid,
            'kind' => $this->kind->value,
            'title' => $this->title,
            'body' => $this->body,
            'duration_minutes' => $this->duration_minutes,
            'ambient' => $this->ambient?->value,
            'position' => (int) $this->position,
            'revision' => (int) $this->revision,
        ];
    }
}
