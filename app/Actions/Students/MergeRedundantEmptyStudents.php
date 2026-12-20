<?php

namespace App\Actions\Students;

use App\Models\Organization;
use App\Models\Student;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Students\FindRedundantEmptyStudents;
use App\Services\Students\PlanStudentMerge;
use App\Services\Students\StudentMergeRefused;
use Illuminate\Support\Facades\DB;

/**
 * UNE, DE UMA VEZ, AS FICHAS SEM TURMA NEM DADOS NA GÉMEA QUE TEM TURMA (docs/domain-model.md §10.25).
 *
 * Nunca é automático: só corre com a confirmação explícita de quem pode unir. Para CADA ficha
 * pedida, dentro de uma transação com a organização e os dois registos bloqueados, volta a
 * verificar as condições (FindRedundantEmptyStudents): se alguma deixou de se cumprir — ou a
 * ficha nem existe, ou é de outra organização — salta-a e conta-a. A união em si é a
 * MergeStudents de sempre, ficha a ficha (um registo de união e uma auditoria por cada), com a
 * gémea a ficar com tudo. O que recusar também se salta.
 */
class MergeRedundantEmptyStudents
{
    public function __construct(
        protected FindRedundantEmptyStudents $finder,
        protected PlanStudentMerge $planner,
        protected MergeStudents $merger,
        protected AuditLog $audit,
    ) {}

    /**
     * @param  list<string>  $ulids  as fichas a unir, pelo ulid (no máximo FindRedundantEmptyStudents::MAX_ITEMS)
     * @return array{merged: int, skipped: int}
     */
    public function execute(User $actor, int $organizationId, array $ulids): array
    {
        $ulids = array_slice(array_values(array_unique($ulids)), 0, FindRedundantEmptyStudents::MAX_ITEMS);
        $merged = 0;

        DB::transaction(function () use ($actor, $organizationId, $ulids, &$merged): void {
            // A organização primeiro: serializa com qualquer outra união, como MergeStudents.
            Organization::query()->whereKey($organizationId)->lockForUpdate()->firstOrFail();

            // Calculado já com a organização bloqueada.
            $twins = collect($this->finder->find($organizationId)['items'])->keyBy('absorbed');
            $students = Student::query()->withoutGlobalScope('organization')
                ->where('organization_id', $organizationId)
                ->whereIn('ulid', $ulids)
                ->get()
                ->keyBy('ulid');

            foreach ($ulids as $ulid) {
                $absorbed = $students->get($ulid);
                $item = $absorbed === null ? null : $twins->get((int) $absorbed->getKey());

                if ($absorbed === null || $item === null) {
                    continue;
                }

                // Os dois registos bloqueados por ordem de id, e só então a verificação que conta.
                $locked = Student::query()->withoutGlobalScope('organization')
                    ->where('organization_id', $organizationId)
                    ->whereIn('id', [$absorbed->getKey(), $item['kept']])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $absorbedRow = $locked->get($absorbed->getKey());
                $keptRow = $locked->get($item['kept']);

                if ($absorbedRow === null || $keptRow === null || ! $this->finder->stillEligible($organizationId, $absorbedRow, $keptRow)) {
                    continue;
                }

                try {
                    $plan = $this->planner->plan($keptRow, $absorbedRow);

                    // `kept`: o nome, o n.º de processo e a data de nascimento da gémea ficam; a
                    // ficha que sai não tem nada que a gémea não tenha (condição c).
                    $this->merger->execute($actor, $keptRow, $absorbedRow, 'kept', $plan->signature, [
                        'process_number' => 'kept', 'birth_date' => 'kept', 'photo' => 'kept',
                    ]);
                } catch (StudentMergeRefused) {
                    continue;
                }

                $merged++;
            }

            // O resumo do lote, na mesma transação das uniões: só contagens, nunca nomes. Cada
            // união já deixou o seu `student.merged` (MergeStudents).
            $this->audit->record(
                'student.merge_batch',
                null,
                $actor,
                (string) __('Registos repetidos sem turma nem dados unidos em lote.'),
                ['requested' => count($ulids), 'merged' => $merged, 'skipped' => count($ulids) - $merged],
            );
        });

        return ['merged' => $merged, 'skipped' => count($ulids) - $merged];
    }
}
