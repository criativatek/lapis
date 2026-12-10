<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\Accompaniment;
use App\Models\Report;
use App\Models\ReportScopeKind;
use App\Models\ReportStatus;
use App\Models\ReportTone;
use App\Models\ReportType;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Escreve as `accompaniment_syntheses` que o plano classificou como `new` (schema v38),
 * DEPOIS dos acompanhamentos. Só numa organização pessoal (o plano já o garantiu) e
 * sempre em nome da conta que confirma, como os outros dados do acompanhamento.
 *
 * O DOCUMENTO CONGELADO COPIA-SE TAL COMO ESTÁ, com o seu hash (o validador já o
 * conferiu): um restauro nunca recompõe, nunca regenera e nunca reescreve uma síntese
 * finalizada. O aluno é o do acompanhamento-âncora. Nada de linhas de rascunho.
 */
class WriteAccompanimentSyntheses
{
    use ResolvesWrittenReferences;

    /**
     * @param  array<int, array<string, mixed>>  $rows  the plan rows
     * @param  array<int, array<string, mixed>>  $canonical  the snapshot's syntheses
     * @param  array<string, int>  $accompanimentsByUlid  the accompaniments this restore wrote or found, by the file's ulid
     */
    public function write(array $rows, array $canonical, array $accompanimentsByUlid, User $actor): int
    {
        $details = collect($canonical)->keyBy('ulid');
        $created = 0;
        $writtenByUlid = [];

        foreach ($rows as $row) {
            if ($row['classification'] !== 'new') {
                continue;
            }

            $detail = $details->get($row['ulid']);

            if ($detail === null) {
                continue;
            }

            $anchorId = $accompanimentsByUlid[(string) $row['accompaniment_ulid']]
                ?? Accompaniment::query()->where('ulid', $row['accompaniment_ulid'])->where('user_id', $actor->getKey())->value('id');
            $anchor = $anchorId === null ? null : Accompaniment::query()->whereKey((int) $anchorId)->first();

            if ($anchor === null || (int) $anchor->user_id !== (int) $actor->getKey()) {
                continue;
            }

            $report = new Report;
            $report->forceFill([
                'ulid' => $this->writableUlid($row),
                'type' => ReportType::AccompanimentSynthesis,
                'status' => ReportStatus::Finalized,
                'title' => $detail['title'],
                'tone' => ReportTone::Objective,
                'student_id' => $anchor->student_id,
                'accompaniment_id' => $anchor->getKey(),
                'scope_kind' => ReportScopeKind::DateRange,
                'scope_label' => $detail['scope_label'],
                'starts_on' => $detail['starts_on'],
                'ends_on' => $detail['ends_on'],
                'options' => ['show_logo' => false],
                'teacher_input_version' => Report::CURRENT_TEACHER_INPUT_VERSION,
                'document' => $detail['document'],
                'document_version' => $detail['document_version'],
                'document_hash' => $detail['document_hash'],
                'finalized_at' => Carbon::parse($detail['finalized_at']),
                'finalized_by' => $actor->getKey(),
                'created_by' => $actor->getKey(),
            ])->save();

            $writtenByUlid[(string) $row['ulid']] = (int) $report->getKey();
            $created++;
        }

        // A proveniência (`based_on`) liga-se depois de todas escritas, e só entre sínteses
        // deste restauro — nunca a um relatório que não seja uma síntese do mesmo autor.
        foreach ($writtenByUlid as $ulid => $id) {
            $basedOn = $details->get($ulid)['based_on_ulid'] ?? null;

            if (is_string($basedOn) && isset($writtenByUlid[$basedOn])) {
                Report::query()->whereKey($id)->toBase()->update(['based_on_report_id' => $writtenByUlid[$basedOn]]);
            }
        }

        return $created;
    }
}
