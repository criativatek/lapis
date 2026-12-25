<?php

namespace App\Services\Reporting\Sections;

use App\Domain\Assessment\NotApplicableReason;
use App\Domain\Reporting\ContentSource;
use App\Domain\Reporting\SectionKey;
use App\Services\Reporting\ComposedSection;
use App\Services\Reporting\Narrative\Phrase;
use App\Services\Reporting\ReportContext;

/**
 * «Identificação» — who this report is about, and over what stretch of time.
 *
 * AN INDIVIDUAL REPORT NAMES ITS SUBJECT. That is not a privacy decision to be
 * weighed: the document exists to be about one student, is read by people
 * already entitled to know who, and would be useless anonymised (§28). What is
 * governed is everything else — a class report naming individuals is the case
 * that needs permission, and it is handled elsewhere.
 *
 * LATE ENTRY AND DEPARTURE ARE STATED AS CIRCUMSTANCE, NOT AS DEFICIT (§11.4,
 * §58). A student who arrived in November did not fail the instruments applied
 * in October, and a report that let the reader assume otherwise would be
 * misreporting the very thing the assessment core is careful about.
 */
class StudentIdentificationComposer implements SectionComposer
{
    public function key(): SectionKey
    {
        return SectionKey::StudentIdentification;
    }

    public function compose(ReportContext $context): ComposedSection
    {
        $enrollment = $context->fact('enrollment');
        $class = $context->fact('class');

        if (! is_array($enrollment) || ($enrollment['available'] ?? false) !== true || ! is_array($class)) {
            return ComposedSection::empty();
        }

        $number = $enrollment['class_number'];

        return ComposedSection::of(
            Phrase::body([
                Phrase::paragraph([
                    Phrase::sentence(
                        (string) $enrollment['name'],
                        $number === null ? null : ', n.º '.$number,
                        ', da turma',
                        (string) $class['label'],
                        ', na disciplina de',
                        (string) $class['subject'],
                    ),
                    Phrase::sentence('O presente relatório reporta-se', $context->scopeClause()),
                ]),
                Phrase::paragraph([
                    $this->lateEntrySentence($enrollment),
                    $this->departureSentence($enrollment),
                    $this->leftSentence($enrollment),
                    $this->notAttendingSentence($enrollment),
                ]),
            ]),
            [ContentSource::Results, ContentSource::Identity],
            ['enrollment' => $enrollment, 'class' => $class],
        );
    }

    /**
     * @param  array<string, mixed>  $enrollment
     */
    protected function lateEntrySentence(array $enrollment): ?string
    {
        // A11: pelas DATAS dos elementos do âmbito (NotApplicableReason), quando a fonte as leu; sem
        // elas (fonte antiga), pela marca da inscrição, como antes.
        $reasons = $enrollment['not_applicable_reasons'] ?? null;
        $late = is_array($reasons)
            ? in_array(NotApplicableReason::LateEntry->value, $reasons, true)
            : ($enrollment['is_late_entry'] ?? false) === true;

        if (! $late) {
            return null;
        }

        return 'Integrou a turma após o início do ano letivo, pelo que não realizou os instrumentos anteriores à sua entrada. Essa ausência não é considerada como resultado.';
    }

    /**
     * A11 (c): esteve inscrito mas sem frequentar a disciplina durante parte do âmbito. Dito como
     * circunstância, como a entrada tardia: os elementos desse intervalo não se lhe aplicam.
     *
     * @param  array<string, mixed>  $enrollment
     */
    protected function notAttendingSentence(array $enrollment): ?string
    {
        $reasons = $enrollment['not_applicable_reasons'] ?? null;

        if (! is_array($reasons) || ! in_array(NotApplicableReason::NotAttending->value, $reasons, true)) {
            return null;
        }

        return 'Durante parte do período a que este relatório se reporta não frequentou a disciplina; os elementos de avaliação aplicados nesse intervalo não lhe são aplicáveis e não são considerados como resultado.';
    }

    /**
     * @param  array<string, mixed>  $enrollment
     */
    protected function departureSentence(array $enrollment): ?string
    {
        if (($enrollment['is_current'] ?? true) === true) {
            return null;
        }

        $reason = is_string($enrollment['status_reason'] ?? null) ? $enrollment['status_reason'] : null;
        $left = is_string($enrollment['left_on'] ?? null) ? $enrollment['left_on'] : null;

        return Phrase::sentence(
            'À data deste relatório já não integra a turma',
            $reason === null ? null : '('.mb_strtolower($reason).')',
            // Without a recorded date the sentence does not invent one (§58).
            $left === null ? null : ', desde '.$left,
            '. Os resultados obtidos enquanto integrou a turma mantêm-se no historial',
        );
    }

    /**
     * A11 (b): elementos do âmbito aplicados depois da saída da turma não se lhe aplicam.
     *
     * @param  array<string, mixed>  $enrollment
     */
    protected function leftSentence(array $enrollment): ?string
    {
        $reasons = $enrollment['not_applicable_reasons'] ?? null;

        if (! is_array($reasons) || ! in_array(NotApplicableReason::Left->value, $reasons, true)) {
            return null;
        }

        return 'Os elementos de avaliação aplicados depois da sua saída da turma não lhe são aplicáveis e não são considerados como resultado.';
    }
}
