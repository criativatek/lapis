<?php

namespace App\Services\Evidence\Communication;

use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\HomeworkStatus;
use App\Models\ParticipationLevel;
use App\Services\Reporting\Narrative\Phrase;

/**
 * «PREPARAR COMUNICAÇÃO» — the draft a teacher may copy after writing a
 * record, for the encarregado de educação, the diretor de turma or anyone
 * else. Deterministic (no AI), built only from what the record holds, NEVER
 * stored and never sent: the teacher edits it in the browser and decides
 * where, and whether, to send it.
 *
 * What it will not do:
 * - name the student to the family — the guardian draft says «o seu educando»;
 * - name anybody else: the only name the system inserts is the record's own
 *   student (the teacher's description, which may name others, enters only
 *   when the teacher asks for it);
 * - say more than was recorded: no recurrence, no consequence, no
 *   disciplinary wording for anything that is not an ocorrência disciplinar;
 * - write to families about a whole-class record (no guardian draft at all).
 */
final class RecordCommunicationDraft
{
    public const string GUARDIAN = 'guardian';

    public const string CLASS_DIRECTOR = 'class_director';

    public const string OTHER = 'other';

    /**
     * @return array{
     *     recipients: list<array{key: string, label: string, text: string}>,
     *     has_description: bool,
     *     description: string|null,
     *     needs_description: bool,
     *     individual: bool
     * }
     */
    public static function for(EvidenceRecord $record, string $teacherName, bool $includeDescription): array
    {
        $individual = $record->enrollment_id !== null;
        $description = trim((string) $record->description);
        $hasDescription = $description !== '';
        $generic = self::isGeneric($record->kind);
        $includedDescription = $includeDescription && $hasDescription ? $description : null;

        $subject = (string) $record->schoolClass->subject->name;
        $date = self::dayAndMonth($record->occurred_at);
        $positive = self::isPositive($record);

        $studentName = null;

        if ($individual) {
            $name = $record->enrollment?->student?->identity?->display_name;
            $studentName = is_string($name) && trim($name) !== '' ? trim($name) : null;
        }

        $recipients = [];

        if ($individual) {
            $recipients[] = [
                'key' => self::GUARDIAN,
                'label' => 'Encarregado de educação',
                'text' => self::guardianText($record, $subject, $date, $positive, $includedDescription, $teacherName),
            ];
        }

        $namedReferent = $individual
            ? ['subject' => self::studentPhrase($studentName), 'of' => 'do(a) '.self::studentPhrase($studentName, withArticle: false)]
            : ['subject' => 'a turma', 'of' => 'da turma'];

        $recipients[] = [
            'key' => self::CLASS_DIRECTOR,
            'label' => 'Diretor de turma',
            'text' => self::classDirectorText($record, $subject, $date, $positive, $includedDescription, $teacherName, $namedReferent, $individual),
        ];

        $recipients[] = [
            'key' => self::OTHER,
            'label' => 'Outro destinatário',
            'text' => self::otherText($record, $subject, $date, $positive, $includedDescription, $teacherName, $namedReferent, $individual),
        ];

        return [
            'recipients' => $recipients,
            'has_description' => $hasDescription,
            'description' => $hasDescription ? (string) $record->description : null,
            'needs_description' => $generic && $includedDescription === null,
            'individual' => $individual,
        ];
    }

    /**
     * «15 de dezembro» — Phrase::date() without the year: inside a school
     * year the day and the month say which lesson it was.
     */
    public static function dayAndMonth(\DateTimeInterface $date): string
    {
        return (string) preg_replace('/ de \d{4}$/', '', Phrase::date($date));
    }

    private static function guardianText(EvidenceRecord $record, string $subject, string $date, bool $positive, ?string $description, string $teacherName): string
    {
        $referent = ['subject' => 'o seu educando', 'of' => 'do seu educando'];

        $closing = $positive
            ? 'Partilho esta informação por considerar importante valorizar o percurso do seu educando.'
            : self::guardianRequest($record);

        return self::paragraphs([
            'Exmo.(a) Sr.(a) Encarregado(a) de Educação,',
            self::opening($record, $subject, $date, $referent, $description),
            $description,
            $closing,
            "Com os melhores cumprimentos,\n".$teacherName,
        ]);
    }

    /**
     * @param  array{subject: string, of: string}  $referent
     */
    private static function classDirectorText(EvidenceRecord $record, string $subject, string $date, bool $positive, ?string $description, string $teacherName, array $referent, bool $individual): string
    {
        $core = self::core($record, $referent, $description !== null && self::isGeneric($record->kind));

        $closing = $positive
            ? 'Partilho por ser um aspeto positivo a valorizar.'
            : 'Agradeço que tenhas esta informação em consideração no acompanhamento '.($individual ? 'do(a) aluno(a).' : 'da turma.');

        return self::paragraphs([
            'Olá, colega!',
            sprintf('Para teu conhecimento, na aula de %s do dia %s, %s', $subject, $date, $core),
            $description,
            $closing,
            $teacherName,
        ]);
    }

    /**
     * @param  array{subject: string, of: string}  $referent
     */
    private static function otherText(EvidenceRecord $record, string $subject, string $date, bool $positive, ?string $description, string $teacherName, array $referent, bool $individual): string
    {
        $closing = $positive
            ? 'Partilho esta informação por considerar importante valorizar o percurso '.($individual ? 'do(a) aluno(a).' : 'da turma.')
            : 'Fico ao dispor para qualquer esclarecimento.';

        return self::paragraphs([
            'Bom dia,',
            self::opening($record, $subject, $date, $referent, $description),
            $description,
            $closing,
            "Com os melhores cumprimentos,\n".$teacherName,
        ]);
    }

    /**
     * «Informo que, na aula de Matemática do dia 12 de outubro, registei …».
     *
     * @param  array{subject: string, of: string}  $referent
     */
    private static function opening(EvidenceRecord $record, string $subject, string $date, array $referent, ?string $description): string
    {
        return sprintf(
            'Informo que, na aula de %s do dia %s, %s',
            $subject,
            $date,
            self::core($record, $referent, $description !== null && self::isGeneric($record->kind)),
        );
    }

    /**
     * The one sentence that says what was recorded — with its final
     * punctuation: «.» or, when the teacher's observation follows, «:».
     *
     * @param  array{subject: string, of: string}  $referent
     */
    private static function core(EvidenceRecord $record, array $referent, bool $observationFollows): string
    {
        $who = $referent['subject'];
        $of = $referent['of'];
        $domain = $record->domain?->name;
        $inDomain = is_string($domain) && trim($domain) !== '' ? ', no domínio «'.trim($domain).'»' : '';

        $sentence = match ($record->kind) {
            EvidenceKind::Lateness => "registei um atraso {$of}",
            EvidenceKind::MissingMaterial => "registei que {$who} não trouxe o material necessário",
            EvidenceKind::Homework => match ($record->homework_status) {
                HomeworkStatus::NotDone => "registei que {$who} não apresentou o trabalho de casa",
                HomeworkStatus::PartiallyDone => "registei que {$who} apresentou o trabalho de casa parcialmente realizado",
                HomeworkStatus::Done => "registei que {$who} apresentou o trabalho de casa",
                null => "registei uma observação sobre o trabalho de casa {$of}",
            },
            EvidenceKind::Participation => match ($record->participation_level) {
                ParticipationLevel::Positive => "registei uma participação positiva {$of}",
                ParticipationLevel::Adequate => "registei uma participação adequada {$of}",
                ParticipationLevel::Reduced => "registei uma participação reduzida {$of}",
                null => "registei uma observação sobre a participação {$of}",
            },
            EvidenceKind::PositiveBehaviour => "registei um comportamento meritório {$of}",
            EvidenceKind::Progress => "registei progressos na aprendizagem {$of}{$inDomain}",
            EvidenceKind::Difficulty => "registei dificuldades na aprendizagem {$of}{$inDomain}",
            EvidenceKind::Incident => "registei uma ocorrência disciplinar envolvendo {$who}"
                .($record->disciplinary_severity === null ? '' : ', classificada como «'.$record->disciplinary_severity->label().'»'),
            EvidenceKind::Note, EvidenceKind::Support, EvidenceKind::Contact, EvidenceKind::Activity => $observationFollows
                ? "registei a seguinte observação sobre {$who}"
                : "registei uma observação sobre {$who}",
        };

        return $sentence.($observationFollows ? ':' : '.');
    }

    /**
     * The guardian's closing for anything that is not positive: a request
     * tied to what was recorded, or — when there is nothing to ask — an
     * offer to clarify. Never a consequence.
     */
    private static function guardianRequest(EvidenceRecord $record): string
    {
        $theme = match ($record->kind) {
            EvidenceKind::Lateness => 'a importância da pontualidade',
            EvidenceKind::MissingMaterial => 'a importância de trazer o material necessário',
            EvidenceKind::Homework => 'a importância da realização do trabalho de casa',
            EvidenceKind::Incident => 'a importância de um comportamento adequado em sala de aula',
            EvidenceKind::Participation => $record->participation_level === ParticipationLevel::Reduced ? 'a importância da participação nas atividades da aula' : null,
            default => null,
        };

        if ($theme !== null) {
            return "Solicito a sua colaboração no sentido de sensibilizar o seu educando para {$theme}.";
        }

        if ($record->kind === EvidenceKind::Difficulty) {
            return 'Solicito a sua colaboração no acompanhamento do trabalho do seu educando nesta disciplina.';
        }

        return 'Fico ao dispor para qualquer esclarecimento.';
    }

    private static function isPositive(EvidenceRecord $record): bool
    {
        return match ($record->kind) {
            EvidenceKind::PositiveBehaviour, EvidenceKind::Progress => true,
            EvidenceKind::Homework => $record->homework_status === HomeworkStatus::Done,
            EvidenceKind::Participation => $record->participation_level === ParticipationLevel::Positive,
            default => false,
        };
    }

    /**
     * The kinds whose only content is what the teacher wrote: without the
     * description the draft can only say that there is an observation.
     */
    private static function isGeneric(EvidenceKind $kind): bool
    {
        return in_array($kind, [EvidenceKind::Note, EvidenceKind::Support, EvidenceKind::Contact, EvidenceKind::Activity], true);
    }

    /**
     * «o(a) aluno(a) Ana Costa» — or «o(a) aluno(a)» when the identity is gone.
     */
    private static function studentPhrase(?string $studentName, bool $withArticle = true): string
    {
        $noun = $withArticle ? 'o(a) aluno(a)' : 'aluno(a)';

        return $studentName === null ? $noun : $noun.' '.$studentName;
    }

    /**
     * @param  list<string|null>  $paragraphs
     */
    private static function paragraphs(array $paragraphs): string
    {
        return implode("\n\n", array_values(array_filter($paragraphs, fn (?string $paragraph): bool => $paragraph !== null && $paragraph !== '')));
    }
}
