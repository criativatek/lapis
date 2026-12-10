<?php

namespace App\Services\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Report;
use App\Models\ReportType;
use App\Models\Student;
use App\Models\User;
use App\Support\Accompaniment\StudentAccess;
use Illuminate\Support\Collection;

/**
 * O bloco discreto «Acompanhamento» que um professor da turma lê sobre um aluno
 * seu (E13, D7): QUE o aluno é acompanhado, por quem, com que responsabilidade,
 * desde quando — e a informação que quem acompanha partilhou expressamente.
 *
 * NUNCA A FINALIDADE, nunca nada registado sob o acompanhamento. Os observadores
 * da turma leem-no como os restantes professores. `for()` dá os acompanhamentos
 * em vigor; `previous()` os já terminados (decisão de 2026-12-09), que é O ÚNICO
 * leitor da história — o bloco da «Evolução do aluno» e a ficha do aluno
 * acompanhado leem-na daqui.
 */
class AccompanimentNotice
{
    public function __construct(
        protected StudentAccess $access,
        protected SupportStudentSlice $supportSlice,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function for(Student $student, User $viewer): array
    {
        return Accompaniment::query()
            ->current()
            ->where('student_id', $student->getKey())
            ->with('professional:id,name')
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get()
            ->map(fn (Accompaniment $accompaniment): array => [
                'professional' => (int) $accompaniment->user_id === (int) $viewer->getKey() ? (string) __('Você') : $accompaniment->professional->name,
                'responsibility_label' => $accompaniment->responsibility->label(),
                'starts_on' => $accompaniment->starts_on->toDateString(),
                'shared_note' => $accompaniment->shared_note,
            ])
            ->values()
            ->all();
    }

    /**
     * OS ACOMPANHAMENTOS ANTERIORES (já terminados) do aluno nesta organização,
     * do mais recente para o mais antigo: quem, com que responsabilidade, de
     * quando a quando, a informação partilhada (`shared_note`) e as observações e
     * próximos passos partilhados item a item enquanto vigorava
     * (StudentReadingTable::PREVIOUS_ACCOMPANIMENTS).
     *
     * QUEM LÊ decide-o StudentAccess::mayReadAccompanimentHistory (professores
     * das turmas do aluno, observadores incluídos, e quem o acompanha hoje);
     * para qualquer outro, vazio. Nunca a finalidade, o diário nem nada por
     * partilhar. Só leitura: nenhuma linha leva um caminho para editar,
     * terminar ou registar — a chave (`ulid`) só vai quando `$withKeys`, para a
     * ficha a usar como chave de lista.
     *
     * @return list<array<string, mixed>>
     */
    public function previous(Student $student, User $viewer, bool $withKeys = false): array
    {
        if (! $this->access->mayReadAccompanimentHistory($viewer, $student)) {
            return [];
        }

        /** @var Collection<int, Accompaniment> $ended */
        $ended = Accompaniment::query()
            ->ended()
            ->where('student_id', $student->getKey())
            ->with('professional:id,name')
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get();

        if ($ended->isEmpty()) {
            return [];
        }

        $shared = $this->supportSlice->sharedDuring($student, $ended);
        $syntheses = $this->ownSyntheses($ended, $viewer);

        return array_values($ended->map(fn (Accompaniment $accompaniment): array => [
            ...($withKeys ? ['ulid' => $accompaniment->ulid] : []),
            'professional' => (int) $accompaniment->user_id === (int) $viewer->getKey() ? (string) __('Você') : $accompaniment->professional->name,
            'is_own' => (int) $accompaniment->user_id === (int) $viewer->getKey(),
            'responsibility_label' => $accompaniment->responsibility->label(),
            'starts_on' => $accompaniment->starts_on->toDateString(),
            'ends_on' => $accompaniment->lastDay()?->toDateString(),
            'current' => false,
            'shared_note' => $accompaniment->shared_note,
            'shared' => $shared[(int) $accompaniment->getKey()] ?? [],
            ...(isset($syntheses[(int) $accompaniment->getKey()]) ? ['syntheses' => $syntheses[(int) $accompaniment->getKey()]] : []),
        ])->all());
    }

    /**
     * AS SÍNTESES DE AVALIAÇÃO QUE O PRÓPRIO PREPAROU nos seus acompanhamentos terminados
     * (adenda C1; ReportPolicy): continua a abri-las, só para ler, enquanto lê esta
     * história. Só as do leitor — nunca as de outro profissional —, sem o conteúdo, numa
     * consulta.
     *
     * @param  Collection<int, Accompaniment>  $ended
     * @return array<int, list<array{ulid: string, title: string, status: string, status_label: string, href: string}>>
     */
    private function ownSyntheses(Collection $ended, User $viewer): array
    {
        $own = $ended
            ->filter(fn (Accompaniment $accompaniment): bool => (int) $accompaniment->user_id === (int) $viewer->getKey())
            ->map(fn (Accompaniment $accompaniment): int => (int) $accompaniment->getKey())
            ->values()
            ->all();

        if ($own === []) {
            return [];
        }

        $byAccompaniment = [];

        Report::query()
            ->where('type', ReportType::AccompanimentSynthesis->value)
            ->where('created_by', $viewer->getKey())
            ->whereIn('accompaniment_id', $own)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['id', 'ulid', 'title', 'status', 'accompaniment_id', 'created_at'])
            ->each(function (Report $report) use (&$byAccompaniment): void {
                $byAccompaniment[(int) $report->accompaniment_id][] = [
                    'ulid' => $report->ulid,
                    'title' => $report->title,
                    'status' => $report->status->value,
                    'status_label' => $report->status->label(),
                    'href' => route('accompaniment.syntheses.show', $report->ulid),
                ];
            });

        return $byAccompaniment;
    }
}
