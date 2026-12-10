<?php

namespace App\Services\Reporting\Sections\Synthesis;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\SectionComposer;
use App\Services\Reporting\Sections\Synthesis\SynthesisWriting as W;

/**
 * «Intervenção realizada»: sessões previstas pelo horário, registadas por estado (com os
 * motivos das não realizadas que o autor pode ler) e as presenças do aluno nas
 * realizadas. CONTAGENS, NUNCA APRECIAÇÃO: «12 sessões realizadas» é tudo o que se diz —
 * a frequência das intervenções não é a eficácia de nada (decisão 1 do contributo 1).
 */
class SynthesisInterventionsComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::SynthesisInterventions;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        if (! $context->hasFacts()) {
            return ComposedSection::empty();
        }

        $sessions = (array) $context->fact('sessions', []);
        $foreseen = (int) ($sessions['foreseen'] ?? 0);
        $recorded = (int) ($sessions['recorded'] ?? 0);
        $status = (array) ($sessions['by_status'] ?? []);
        $presence = (array) ($sessions['presence'] ?? []);
        $done = (int) ($status['done'] ?? 0);
        $partial = (int) ($status['partial'] ?? 0);
        $notHeld = (int) ($status['not_held'] ?? 0);
        $planned = (int) ($status['planned'] ?? 0);
        $withoutRecord = (int) ($sessions['without_record'] ?? 0);

        $paragraphs = [];

        if ($foreseen > 0) {
            // O horário é o do ALUNO: os apoios de todos os profissionais, não só os do autor.
            $paragraphs[] = 'Pelo horário dos apoios de todos os profissionais, e não só dos de quem preparou esta síntese, estavam previstas '.W::sessions($foreseen).' com o aluno, em dias letivos do intervalo.';
        }

        if ($recorded === 0) {
            $paragraphs[] = 'Não há sessões registadas com o aluno no intervalo.';
        } else {
            $parts = [];

            if ($done > 0) {
                $parts[] = $done.' '.($done === 1 ? 'realizada' : 'realizadas');
            }

            if ($partial > 0) {
                $parts[] = $partial.' '.($partial === 1 ? 'parcialmente realizada' : 'parcialmente realizadas');
            }

            if ($notHeld > 0) {
                $reasons = array_map(
                    fn (array $reason): string => $reason['label'].' — '.$reason['count'],
                    (array) ($sessions['not_held_reasons'] ?? []),
                );
                $parts[] = $notHeld.' '.($notHeld === 1 ? 'não realizada' : 'não realizadas').($reasons === [] ? '' : ' (motivos: '.implode('; ', $reasons).')');
            }

            if ($planned > 0) {
                $parts[] = $planned.' por realizar';
            }

            $text = ($recorded === 1 ? 'Foi registada 1 sessão' : "Foram registadas {$recorded} sessões").': '.W::items($parts).'.';
            $hidden = (int) ($sessions['not_held_reasons_not_shown'] ?? 0);

            if ($hidden > 0) {
                $text .= ' O motivo de '.W::count($hidden, 'sessão não realizada', 'sessões não realizadas').' registada por outro profissional não se inclui.';
            }

            $paragraphs[] = $text;
        }

        if ($withoutRecord > 0) {
            $paragraphs[] = W::count($withoutRecord, 'sessão prevista', 'sessões previstas').' pelo horário '.($withoutRecord === 1 ? 'não tem' : 'não têm').' registo.';
        }

        $held = $done + $partial;

        if ($held > 0) {
            $presences = [];

            foreach ([['present', 'presente em'], ['partial', 'com presença parcial em'], ['absent', 'ausente em']] as [$key, $words]) {
                $count = (int) ($presence[$key] ?? 0);

                if ($count > 0) {
                    $presences[] = $words.' '.$count;
                }
            }

            if ($presences !== []) {
                $paragraphs[] = 'Nas '.($held === 1 ? 'sessão realizada' : $held.' sessões realizadas').', total ou parcialmente, o aluno esteve '.W::items($presences).'.';
            }
        }

        $rows = array_map(fn (array $row): array => [
            W::date($row['date'] ?? null),
            W::cell($row['status_label'] ?? null),
            W::cell($row['reason_label'] ?? null),
            W::cell($row['presence_label'] ?? null),
            W::cell($row['professional'] ?? null),
        ], (array) ($sessions['rows'] ?? []));

        $tables = [W::table('Sessões no intervalo', ['Sessões', 'N.º'], [
            ['Previstas pelo horário (dias letivos, todos os profissionais)', (string) $foreseen],
            ['Registadas', (string) $recorded],
            ['Realizadas', (string) $done],
            ['Parcialmente realizadas', (string) $partial],
            ['Não realizadas', (string) $notHeld],
            ['Por realizar', (string) $planned],
            ['Previstas sem registo', (string) $withoutRecord],
        ]), W::table('Presenças do aluno nas sessões realizadas', ['Presença', 'N.º'], [
            ['Presente', (string) (int) ($presence['present'] ?? 0)],
            ['Presença parcial', (string) (int) ($presence['partial'] ?? 0)],
            ['Ausente', (string) (int) ($presence['absent'] ?? 0)],
        ])];

        if ($rows !== []) {
            $tables[] = W::table('Sessões registadas', ['Data', 'Estado', 'Motivo', 'Presença', 'Profissional'], $rows);
        }

        return ComposedSection::of(implode("\n\n", $paragraphs), [ContentSource::Accompaniment], ['tables' => $tables]);
    }
}
