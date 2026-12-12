<?php

namespace App\Services\Reporting\Sections\Handover;

use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\ReportContext;
use App\Services\Reporting\Sections\SectionComposer;

/**
 * «Nota de quem passa a turma»: o texto livre do autor, tal como o escreveu
 * (`teacher_input.handover_note`, cifrado em repouso como os outros contributos do
 * professor). Sem nota, a secção não existe — o sistema não escreve por ele.
 *
 * NUNCA REESCREVÍVEL PELA IA: é texto livre sobre uma turma e os seus alunos.
 */
class HandoverNoteComposer implements SectionComposer
{
    /** O campo dos contributos do professor onde a nota vive. */
    public const INPUT_KEY = 'handover_note';

    public function key(): SectionKey
    {
        return SectionKey::HandoverNote;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        $note = trim((string) $context->input(self::INPUT_KEY, ''));

        if ($note === '') {
            return ComposedSection::empty();
        }

        // Só a fonte «professor»: a frase é dele, não um facto que o sistema apurou.
        return new ComposedSection($note, [], [ContentSource::TeacherInput]);
    }
}
