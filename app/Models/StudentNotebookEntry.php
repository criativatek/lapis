<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Um registo da CADERNETA PEDAGÓGICA do aluno (docs/domain-model.md §10.22): uma anotação
 * rápida — uma conquista, uma dificuldade, uma estratégia que resultou… — ANCORADA NO ALUNO,
 * não numa turma nem numa sessão. Distinta do diário de intervenção (sessões de apoio), do
 * caderno da turma (o grupo) e dos lembretes pessoais.
 *
 * O texto é curto e CIFRADO EM REPOUSO (cast `encrypted`). Nunca entra em pesquisas, emails,
 * notificações, títulos de página, registos de auditoria nem em contexto enviado à IA.
 *
 * QUEM ESCREVE: quem tem HOJE uma relação com o aluno (StudentAccess::writesStudentNotebook).
 * QUEM LÊ: o autor, sempre; os outros pelo ÂMBITO (`scope`), avaliado contra a relação ATUAL
 * de quem lê (StudentNotebookReader). Ninguém edita o registo de outra pessoa; eliminar é
 * soft delete (a história e a autoria ficam).
 *
 * `lock_version` e `edited_at` dizem respeito ao conteúdo (como no caderno da turma).
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $student_id
 * @property int $author_id
 * @property StudentNotebookEntryKind $kind
 * @property string $body
 * @property CarbonImmutable $occurred_on
 * @property StudentNotebookContext $context
 * @property int|null $class_id
 * @property int|null $accompaniment_id
 * @property StudentNotebookScope $scope
 * @property int $lock_version
 * @property CarbonImmutable|null $edited_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 */
// Sem atributos preenchíveis em massa: só as ações (o controlador e o restauro) escrevem, com `forceFill`.
class StudentNotebookEntry extends Model
{
    use BelongsToOrganization, HasUlids, SoftDeletes;

    /** O texto é curto de propósito: uma anotação, não um relatório. */
    public const int BODY_MAX_LENGTH = 1000;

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
            'kind' => StudentNotebookEntryKind::class,
            'body' => 'encrypted',
            'occurred_on' => 'date',
            'context' => StudentNotebookContext::class,
            'scope' => StudentNotebookScope::class,
            'lock_version' => 'integer',
            'edited_at' => 'datetime',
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
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /**
     * @return BelongsTo<SchoolClass, $this>
     */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    /**
     * @return BelongsTo<Accompaniment, $this>
     */
    public function accompaniment(): BelongsTo
    {
        return $this->belongsTo(Accompaniment::class);
    }
}
