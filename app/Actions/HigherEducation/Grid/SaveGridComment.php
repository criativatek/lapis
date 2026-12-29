<?php

namespace App\Actions\HigherEducation\Grid;

use App\Actions\Privacy\EraseStudentIdentification;
use App\Models\HigherEducationGrid;
use App\Models\HigherEducationGridStudent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Grava o comentário do docente sobre um estudante. Tem versão própria: o mais recente nunca é
 * substituído por um texto escrito sobre uma versão antiga. Não toca no estado nem em pontuações.
 */
class SaveGridComment
{
    /**
     * Quando a identificação do estudante foi retirada, a recusa diz porquê (`reason`): o ecrã não
     * propõe substituir, e o texto escrito fica no ecrã para ser copiado, sem nunca ser gravado.
     * Apagar o comentário (texto vazio) continua permitido: retira informação, não a acrescenta.
     *
     * @return array{result: 'saved'|'conflict', comment: string|null, version: int, reason?: 'identification_removed'}
     */
    public function execute(HigherEducationGrid $grid, string $enrollmentUlid, ?string $comment, int $version, User $actor): array
    {
        $comment = $comment === '' ? null : $comment;

        return DB::transaction(function () use ($grid, $enrollmentUlid, $comment, $version, $actor): array {
            // A mesma ordem de bloqueio da gravação das células.
            $locked = HigherEducationGrid::query()->whereKey($grid->getKey())->lockForUpdate()->firstOrFail();
            $enrollment = $locked->schoolClass->enrollments()->notAnnulled()->where('ulid', $enrollmentUlid)->first();
            if ($enrollment === null) {
                throw ValidationException::withMessages(['comment' => __('O estudante já não está inscrito nesta unidade. Atualize a página.')]);
            }

            // O apagamento bloqueia o mesmo estudante antes de inspecionar os textos.
            $student = $enrollment->student()->lockForUpdate()->firstOrFail();
            $identity = $student->identity()->lockForUpdate()->first();
            $removed = $identity === null || $identity->display_name === EraseStudentIdentification::neutralName($student);

            $stored = HigherEducationGridStudent::query()->where('grid_id', $locked->id)->where('enrollment_id', $enrollment->getKey())->lockForUpdate()->first();
            $current = $stored?->comment;
            if ($removed && $comment !== null) {
                return ['result' => 'conflict', 'reason' => 'identification_removed', 'comment' => null, 'version' => $stored->comment_version ?? 0];
            }
            if ($current === $comment) {
                return ['result' => 'saved', 'comment' => $current, 'version' => $stored->comment_version ?? 0];
            }
            if ($version !== ($stored->comment_version ?? 0)) {
                return ['result' => 'conflict', 'comment' => $current, 'version' => $stored->comment_version ?? 0];
            }

            // Uma linha nova fica com a versão do estado a zero: marcar «faltou» a seguir não é conflito.
            $stored ??= new HigherEducationGridStudent(['grid_id' => $locked->id, 'enrollment_id' => $enrollment->getKey(), 'status' => HigherEducationGridStudent::STATUS_PENDING, 'version' => 0, 'comment_version' => 0]);
            $stored->fill(['comment' => $comment, 'comment_version' => $stored->comment_version + 1, 'updated_by' => $actor->getKey()])->save();

            return ['result' => 'saved', 'comment' => $comment, 'version' => $stored->comment_version];
        }, 3); // Os bloqueios por intervalo podem dar deadlock com uma gravação concorrente: tenta de novo.
    }
}
