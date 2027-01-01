<?php

namespace App\Actions\Classes;

use App\Models\SchoolClass;
use App\Services\ClassService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * ARQUIVAR, NUNCA APAGAR — o mesmo gesto que ArchiveClassGroup já dá a um
 * grupo, aqui aplicado à turma inteira.
 *
 * SEM PRÉ-CONDIÇÃO. Ao contrário de ArchiveClassGroup (que recusa se houver
 * tempos do horário ainda em vigor), arquivar uma turma não tem nada a
 * verificar: não pára nenhum processo em curso, só deixa de a mostrar nas
 * listas por omissão. Quem decide que já não há aulas nem avaliações a
 * lançar é o professor, não esta ação.
 *
 * ARQUIVAR LIBERTA LUGAR nos limites de turmas e de alunos do plano; RESTAURAR volta a
 * ocupá-lo e por isso verifica se há lugar (`ClassService::reopening()`).
 * Recusado, a turma fica arquivada, com tudo o que tem.
 */
class ArchiveSchoolClass
{
    public function __construct(private readonly ClassService $classes) {}

    public function execute(SchoolClass $class): void
    {
        DB::transaction(function () use ($class): void {
            /** @var SchoolClass $locked */
            $locked = SchoolClass::query()->whereKey($class->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isArchived()) {
                return;
            }

            $locked->update(['archived_at' => CarbonImmutable::now()]);
        });
    }

    public function restore(SchoolClass $class): void
    {
        $this->classes->reopening(
            $class,
            function () use ($class): void {
                $class->update(['archived_at' => null]);
            },
            'Não é possível restaurar a turma «:label»: o plano permite :limit turmas (ativas ou em preparação) e esse número já foi atingido. A turma continua arquivada, com todos os dados. Para a restaurar, arquive primeiro outra turma.',
            'Não é possível restaurar a turma «:label»: os alunos que só estão nesta turma voltariam a contar (mais :adds, com :used já ativos) e o plano permite :limit alunos ativos. A turma continua arquivada, com todos os dados. Para a restaurar, arquive primeiro outra turma com alunos.',
        );
    }
}
