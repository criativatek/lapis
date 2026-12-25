<?php

declare(strict_types=1);

namespace App\Actions\ConfigSharing;

use App\Actions\Lessons\SaveLessonSequence;
use App\Models\AcademicYear;
use App\Models\LessonSequence;
use App\Models\LessonSequenceItem;
use App\Models\User;
use App\Rules\AcademicYearAcceptsNewClasses;
use App\Services\Audit\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * «Preparar o ano letivo», bloco das sequências de aulas: copia, para o ano de
 * destino, sequências PESSOAIS do próprio professor que estão noutros anos. As
 * originais ficam como estavam (uma sequência pertence a um ano; editar o ano
 * move-a, não a copia — por isso a cópia é aqui, expressa e facultativa).
 *
 * Só viaja o modelo reutilizável: nome, disciplina, ano de escolaridade e os
 * passos (sumário, notas privadas, recursos, TPC), gravados pelo MESMO
 * `SaveLessonSequence`. Nenhuma ligação a aulas ou a turmas, nenhum estado de
 * aplicação (isso vive nos sumários, não na sequência), nenhum dado de alunos.
 * Uma sequência com a mesma identidade (disciplina e nome) já no ano de destino
 * recusa o conjunto, como os perfis.
 */
final class PrepareYearSequences
{
    public function __construct(
        private readonly SaveLessonSequence $save,
        private readonly AuditLog $audit,
    ) {}

    /**
     * @param  Builder<LessonSequence>|null  $query
     * @return Builder<LessonSequence>
     */
    private function ownOthers(AcademicYear $target, User $user, ?Builder $query = null): Builder
    {
        return ($query ?? LessonSequence::query())
            ->where('user_id', $user->getKey())
            ->where('academic_year_id', '!=', $target->id)
            ->whereIn('academic_year_id', AcademicYear::query()->forSchool()->select('academic_years.id'));
    }

    /**
     * @return list<array{sequence: LessonSequence, exists: bool}>
     */
    public function candidates(AcademicYear $target, User $user): array
    {
        $sequences = $this->ownOthers($target, $user)
            ->with(['subject', 'academicYear'])
            ->withCount('items')
            ->get()
            ->sortBy([
                fn (LessonSequence $a, LessonSequence $b): int => $b->academicYear->starts_on <=> $a->academicYear->starts_on,
                fn (LessonSequence $a, LessonSequence $b): int => strcmp($a->subject->name, $b->subject->name),
                fn (LessonSequence $a, LessonSequence $b): int => strcmp($a->name, $b->name),
            ]);

        $inTarget = LessonSequence::query()
            ->where('user_id', $user->getKey())
            ->where('academic_year_id', $target->id)
            ->get(['subject_id', 'name'])
            ->map(fn (LessonSequence $sequence): string => $this->identity($sequence->subject_id, $sequence->name))
            ->all();

        $candidates = [];

        foreach ($sequences as $sequence) {
            $candidates[] = [
                'sequence' => $sequence,
                'exists' => in_array($this->identity($sequence->subject_id, $sequence->name), $inTarget, true),
            ];
        }

        return $candidates;
    }

    /**
     * Copia as sequências escolhidas, numa só transação (a da confirmação).
     *
     * @param  list<string>  $sequenceUlids
     * @return int quantas sequências foram criadas
     */
    public function handle(AcademicYear $target, array $sequenceUlids, User $actor): int
    {
        // Defesa em profundidade: o controlador já recusa, mas nenhuma sequência se copia para um ano fechado.
        if (($refusal = AcademicYearAcceptsNewClasses::sequencesRefusalFor($target)) !== null) {
            throw new PrepareYearConflictException('sequences', $refusal);
        }

        return DB::transaction(function () use ($target, $sequenceUlids, $actor): int {
            $created = 0;

            foreach (array_values(array_unique($sequenceUlids)) as $ulid) {
                // Só as do próprio e de outro ano: o resto não existe para quem pede.
                $source = $this->ownOthers($target, $actor)->where('ulid', $ulid)->with('items')->firstOrFail();

                $alreadyThere = LessonSequence::query()
                    ->where('user_id', $actor->getKey())
                    ->where('academic_year_id', $target->id)
                    ->where('subject_id', $source->subject_id)
                    ->where('name', $source->name)
                    ->exists();

                if ($alreadyThere) {
                    throw new PrepareYearConflictException('sequences', __('Já existe uma sequência «:name» desta disciplina neste ano letivo.', ['name' => $source->name]));
                }

                $copy = $this->save->execute(
                    null,
                    [
                        'name' => $source->name,
                        'subject_id' => $source->subject_id,
                        'academic_year_id' => $target->id,
                        'grade_level' => $source->grade_level,
                    ],
                    array_values($source->items->map(fn (LessonSequenceItem $item): array => [
                        'summary' => $item->summary,
                        'private_notes' => $item->private_notes,
                        'resources' => $item->resources,
                        'homework' => $item->homework,
                    ])->all()),
                    $actor,
                );

                $this->audit->record(
                    'lesson_sequence.copied_to_year',
                    subject: $copy,
                    causer: $actor,
                    summary: __('Sequência de aulas copiada para outro ano letivo.'),
                    properties: [
                        'source_sequence_id' => $source->id,
                        'target_academic_year' => $target->label,
                        'items_count' => $source->items->count(),
                        'prepared_year' => true,
                    ],
                );

                $created++;
            }

            return $created;
        });
    }

    private function identity(int $subjectId, string $name): string
    {
        return $subjectId.'|'.mb_strtolower(trim($name));
    }
}
