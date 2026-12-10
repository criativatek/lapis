<?php

namespace App\Services\Reporting\Sections\Synthesis;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\SectionComposer;
use App\Services\Reporting\Sections\Synthesis\SynthesisWriting as W;

/**
 * «Próximos passos»: parte dos ÚLTIMOS próximos passos registados no intervalo (os do
 * autor e os que outro profissional partilhou), citados, para o profissional os rever e
 * reescrever. Sem registo, a secção fica vazia — não se inventam passos.
 */
class SynthesisNextStepsComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::SynthesisNextSteps;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        $steps = (array) $context->fact('next_steps', []);

        if (! $context->hasFacts() || $steps === []) {
            return ComposedSection::empty();
        }

        $latest = $steps[0];

        $body = 'Últimos próximos passos registados, a '.W::date($latest['date'] ?? null).' ('.$latest['professional'].'):'
            ."\n\n".trim((string) $latest['text']);

        return ComposedSection::of($body, [ContentSource::Accompaniment], [
            'tables' => [W::table('Próximos passos registados no intervalo', ['Data', 'Profissional', 'Próximos passos'], array_map(
                fn (array $row): array => [W::date($row['date'] ?? null), W::cell($row['professional'] ?? null), W::cell($row['text'] ?? null)],
                $steps,
            ))],
        ]);
    }
}
