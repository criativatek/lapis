<?php

namespace App\Services\Evidence\Communication;

use App\Domain\Records\MaterialCatalogue;
use App\Domain\Records\QuickPhraseLibrary;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\EvidenceRecordMaterial;
use App\Models\HomeworkStatus;
use App\Models\ParticipationLevel;
use App\Services\Reporting\Narrative\Phrase;

/**
 * «PREPARAR COMUNICAÇÃO» — a minuta de um registo, determinística, editável e copiável (Fase 1, §4).
 *
 * Nada é guardado nem enviado. A minuta usa SÓ o que está registado: disciplina, data, a natureza
 * da situação (uma frase simples por tipo) e — apenas se o professor o pedir — a descrição escrita.
 *
 * - Ao encarregado de educação nunca vai o nome do aluno: «o seu educando».
 * - O sistema nunca nomeia outro aluno; só o próprio aluno do registo, para o DT e «outro».
 * - Linguagem disciplinar só numa ocorrência disciplinar.
 * - Frases naturais e curtas (decisão do responsável, 23/12): «chegou atrasado à aula de
 *   Português», «registei um atraso de Pedro Moniz» — sem «do(a) aluno(a)».
 */
final class RecordCommunicationDraft
{
    public const string GUARDIAN = 'guardian';

    public const string CLASS_DIRECTOR = 'class_director';

    public const string OTHER = 'other';

    private const string WHOLE_CLASS = 'a turma';

    private const string UNNAMED_STUDENT = 'o aluno';

    /**
     * @return array{recipients: list<array{key: string, label: string, text: string}>, has_description: bool, description: string|null, needs_description: bool, individual: bool}
     */
    public static function for(EvidenceRecord $record, string $teacherName, bool $includeDescription, bool $ownRecord): array
    {
        $individual = $record->enrollment_id !== null;
        $description = trim((string) $record->description);
        $hasDescription = $description !== '';
        // Uma descrição que é só o texto das frases escolhidas já está na frase principal: não se
        // repete como um parágrafo à parte.
        $onlyPhrases = $record->quick_phrases !== null && $record->quick_phrases !== []
            && $description === QuickPhraseLibrary::compose($record->quick_phrases);
        $included = $includeDescription && $hasDescription && ! $onlyPhrases ? $description : null;
        $generic = self::isGeneric($record->kind);

        $name = null;

        if ($individual) {
            $display = $record->enrollment?->student?->identity?->display_name;
            $name = is_string($display) && trim($display) !== '' ? trim($display) : null;
        }

        $context = [
            'subject' => (string) $record->schoolClass->subject->name,
            'date' => self::dayAndMonth($record->occurred_at),
            'positive' => self::isPositive($record),
            'description' => $included,
            'teacher' => $teacherName,
            'own' => $ownRecord,
        ];

        $recipients = [];

        if ($individual) {
            $recipients[] = ['key' => self::GUARDIAN, 'label' => 'Encarregado de educação', 'text' => self::guardianText($record, $context)];
        }

        $who = $individual ? ($name ?? self::UNNAMED_STUDENT) : self::WHOLE_CLASS;

        $recipients[] = ['key' => self::CLASS_DIRECTOR, 'label' => 'Diretor de turma', 'text' => self::classDirectorText($record, $context, $who)];
        $recipients[] = ['key' => self::OTHER, 'label' => 'Outro destinatário', 'text' => self::otherText($record, $context, $who)];

        return [
            'recipients' => $recipients,
            'has_description' => $hasDescription,
            'description' => $hasDescription ? (string) $record->description : null,
            'needs_description' => $generic && $included === null,
            'individual' => $individual,
        ];
    }

    public static function dayAndMonth(\DateTimeInterface $date): string
    {
        return (string) preg_replace('/ de \d{4}$/', '', Phrase::date($date));
    }

    /**
     * «Informo que, no dia 23 de dezembro, o seu educando chegou atrasado à aula de Português.»
     *
     * @param  array{subject: string, date: string, positive: bool, description: string|null, teacher: string, own: bool}  $context
     */
    private static function guardianText(EvidenceRecord $record, array $context): string
    {
        return self::paragraphs([
            'Caro(a) Encarregado(a) de Educação,',
            "Informo que, no dia {$context['date']}, ".self::guardianFact($record, $context['subject'], $context['own'], $context['description'] !== null),
            $context['description'],
            $context['positive']
                ? 'Partilho esta informação por considerar importante valorizar o percurso do seu educando.'
                : self::guardianClosing($record),
            "Com os melhores cumprimentos,\n".$context['teacher'],
        ]);
    }

    /**
     * «Para teu conhecimento, registei um atraso de Pedro Moniz na aula de Português de 23 de dezembro.»
     *
     * @param  array{subject: string, date: string, positive: bool, description: string|null, teacher: string, own: bool}  $context
     */
    private static function classDirectorText(EvidenceRecord $record, array $context, string $who): string
    {
        return self::paragraphs([
            'Olá!',
            'Para teu conhecimento, '.self::namedFact($record, $who, $context['subject'], $context['date'], $context['own'], $context['description'] !== null),
            $context['description'],
            $context['positive'] ? 'Partilho por ser um aspeto positivo a valorizar.' : null,
            "Cumprimentos,\n".$context['teacher'],
        ]);
    }

    /**
     * @param  array{subject: string, date: string, positive: bool, description: string|null, teacher: string, own: bool}  $context
     */
    private static function otherText(EvidenceRecord $record, array $context, string $who): string
    {
        $fact = self::namedFact($record, $who, $context['subject'], $context['date'], $context['own'], $context['description'] !== null);

        return self::paragraphs([
            'Bom dia,',
            // Quando a frase começa pelo lugar («na aula de …, o aluno …»), a vírgula abre o inciso.
            (str_starts_with($fact, 'na aula ') ? 'Informo que, ' : 'Informo que ').$fact,
            $context['description'],
            $context['positive'] ? null : 'Fico ao dispor para qualquer esclarecimento.',
            "Com os melhores cumprimentos,\n".$context['teacher'],
        ]);
    }

    /**
     * A frase sobre «o seu educando». Uma frase completa e verdadeira: só termina em dois pontos
     * quando a descrição vem mesmo a seguir.
     */
    private static function guardianFact(EvidenceRecord $record, string $subject, bool $own, bool $descriptionFollows): string
    {
        $inClass = "na aula de {$subject}";
        // Um contacto ou um apoio não têm de ter acontecido numa aula.
        $inSubject = "no âmbito da disciplina de {$subject}";
        $domain = self::inDomain($record);
        $end = $descriptionFollows ? ':' : '.';

        return match ($record->kind) {
            EvidenceKind::Lateness => "o seu educando chegou atrasado à aula de {$subject}.",
            EvidenceKind::MissingMaterial => ($materials = self::materialsList($record)) === null
                ? "o seu educando não trouxe o material necessário para a aula de {$subject}."
                : "o seu educando não trouxe {$materials} para a aula de {$subject}.",
            // Não imputável ao aluno: diz o que não estava disponível e porquê, nada mais.
            EvidenceKind::EquipmentUnavailable => (($materials = self::materialsList($record)) === null
                ? "o equipamento necessário não estava disponível para o seu educando {$inClass}"
                : "não estava disponível para o seu educando, {$inClass}, o seguinte equipamento: {$materials}")
                .self::reason($record).'.',
            EvidenceKind::BehaviourObservation => ($phrases = self::phrasesList($record)) === null
                ? self::recorded($own, 'a')." {$inClass} uma observação sobre o comportamento do seu educando."
                : self::recorded($own, 'a')." {$inClass} a seguinte observação sobre o comportamento do seu educando: {$phrases}.",
            EvidenceKind::Engagement => ($phrases = self::phrasesList($record)) === null
                ? self::recorded($own, 'a')." {$inClass} uma observação sobre o empenho do seu educando."
                : self::recorded($own, 'a')." {$inClass} a seguinte observação sobre o empenho do seu educando: {$phrases}.",
            EvidenceKind::Homework => match ($record->homework_status) {
                HomeworkStatus::NotDone => "o seu educando não apresentou o trabalho de casa {$inClass}.",
                HomeworkStatus::PartiallyDone => "o seu educando apresentou o trabalho de casa incompleto {$inClass}.",
                HomeworkStatus::Done => "o seu educando apresentou o trabalho de casa {$inClass}.",
                HomeworkStatus::NotApplicable => "o trabalho de casa do seu educando ficou registado como «não aplicável» {$inClass}.",
                default => self::recorded($own, 'a')." uma observação sobre o trabalho de casa do seu educando {$inClass}.",
            },
            EvidenceKind::Participation => match ($record->participation_level) {
                ParticipationLevel::Positive => "o seu educando participou de forma muito positiva {$inClass}.",
                ParticipationLevel::Adequate => "o seu educando participou de forma adequada {$inClass}.",
                ParticipationLevel::Reduced => "o seu educando participou pouco {$inClass}.",
                default => self::recorded($own, 'a')." uma observação sobre a participação do seu educando {$inClass}.",
            },
            EvidenceKind::PositiveBehaviour => "o seu educando teve, {$inClass}, um comportamento que merece ser valorizado".self::phrasesSuffix($record).'.',
            EvidenceKind::Progress => "o seu educando revelou progressos {$inClass}{$domain}".self::phrasesSuffix($record).'.',
            EvidenceKind::Difficulty => "o seu educando revelou dificuldades {$inClass}{$domain}".self::phrasesSuffix($record).'.',
            EvidenceKind::Incident => "foi registada {$inClass} uma ocorrência disciplinar que envolveu o seu educando"
                .($record->disciplinary_severity === null ? '.' : ' («'.$record->disciplinary_severity->label().'»).'),
            EvidenceKind::Note => $descriptionFollows
                ? self::recorded($own, 'a')." {$inClass} a seguinte observação sobre o seu educando:"
                : self::recorded($own, 'a')." uma observação sobre o seu educando {$inClass}.",
            EvidenceKind::Support => self::recorded($own, 'o')." um apoio ao seu educando, {$inSubject}{$end}",
            EvidenceKind::Contact => self::recorded($own, 'o')." um contacto relativo ao seu educando, {$inSubject}{$end}",
            EvidenceKind::Activity => self::recorded($own, 'a')." uma atividade relativa ao seu educando, {$inSubject}{$end}",
        };
    }

    /** A frase com o nome (DT, outro): «registei um atraso de Pedro Moniz na aula de Português de 23 de dezembro.» */
    private static function namedFact(EvidenceRecord $record, string $who, string $subject, string $date, bool $own, bool $descriptionFollows): string
    {
        $where = "na aula de {$subject} de {$date}";
        $inSubject = "no âmbito da disciplina de {$subject}, em {$date}";
        $domain = self::inDomain($record);
        $of = self::of($who);
        $masculine = self::recorded($own, 'o');
        $feminine = self::recorded($own, 'a');

        $sentence = match ($record->kind) {
            EvidenceKind::Lateness => "{$masculine} um atraso {$of} {$where}",
            EvidenceKind::MissingMaterial => ($materials = self::materialsList($record)) === null
                ? "{$feminine} uma falta de material {$of} {$where}"
                : self::recorded($own, 'o')." que {$who} não trouxe {$materials} para a aula de {$subject} de {$date}",
            EvidenceKind::EquipmentUnavailable => (($materials = self::materialsList($record)) === null
                ? self::recorded($own, 'o')." que o equipamento necessário não estava disponível para {$who} {$where}"
                : self::recorded($own, 'o')." que não estava disponível para {$who}, {$where}, o seguinte equipamento: {$materials}")
                .self::reason($record),
            EvidenceKind::BehaviourObservation => ($phrases = self::phrasesList($record)) === null
                ? "{$feminine} uma observação sobre o comportamento {$of} {$where}"
                : "{$feminine} a seguinte observação sobre o comportamento {$of} {$where}: {$phrases}",
            EvidenceKind::Engagement => ($phrases = self::phrasesList($record)) === null
                ? "{$feminine} uma observação sobre o empenho {$of} {$where}"
                : "{$feminine} a seguinte observação sobre o empenho {$of} {$where}: {$phrases}",
            EvidenceKind::Homework => match ($record->homework_status) {
                HomeworkStatus::NotDone => "{$where}, {$who} não apresentou o trabalho de casa",
                HomeworkStatus::PartiallyDone => "{$where}, {$who} apresentou o trabalho de casa incompleto",
                HomeworkStatus::Done => "{$where}, {$who} apresentou o trabalho de casa",
                HomeworkStatus::NotApplicable => "{$masculine} o trabalho de casa {$of} como «não aplicável» {$where}",
                default => "{$feminine} uma observação sobre o trabalho de casa {$of} {$where}",
            },
            EvidenceKind::Participation => match ($record->participation_level) {
                ParticipationLevel::Positive => "{$feminine} uma participação muito positiva {$of} {$where}",
                ParticipationLevel::Adequate => "{$feminine} uma participação adequada {$of} {$where}",
                ParticipationLevel::Reduced => "{$feminine} uma participação reduzida {$of} {$where}",
                default => "{$feminine} uma observação sobre a participação {$of} {$where}",
            },
            EvidenceKind::PositiveBehaviour => "{$masculine} um comportamento meritório {$of} {$where}".self::phrasesSuffix($record),
            EvidenceKind::Progress => self::recorded($own, 'os')." progressos {$of} {$where}{$domain}".self::phrasesSuffix($record),
            EvidenceKind::Difficulty => self::recorded($own, 'as')." dificuldades {$of} {$where}{$domain}".self::phrasesSuffix($record),
            EvidenceKind::Incident => "{$feminine} uma ocorrência disciplinar envolvendo {$who} {$where}"
                .($record->disciplinary_severity === null ? '' : ' («'.$record->disciplinary_severity->label().'»)'),
            EvidenceKind::Note => $descriptionFollows
                ? "{$feminine} a seguinte observação sobre {$who} {$where}"
                : "{$feminine} uma observação sobre {$who} {$where}",
            EvidenceKind::Support => "{$masculine} um apoio ".self::to($who)." {$inSubject}",
            EvidenceKind::Contact => "{$masculine} um contacto relativo ".self::to($who)." {$inSubject}",
            EvidenceKind::Activity => "{$feminine} uma atividade {$of} {$inSubject}",
        };

        return $sentence.(self::isGeneric($record->kind) && $descriptionFollows ? ':' : '.');
    }

    /** «registei» só quando o registo é de quem prepara a minuta; senão, a forma impessoal. */
    private static function recorded(bool $own, string $agreement): string
    {
        if ($own) {
            return 'registei';
        }

        return match ($agreement) {
            'a' => 'foi registada',
            'os' => 'foram registados',
            'as' => 'foram registadas',
            default => 'foi registado',
        };
    }

    /** «da turma», «do aluno», «de Ana Costa». */
    private static function of(string $who): string
    {
        return match ($who) {
            self::WHOLE_CLASS => 'da turma',
            self::UNNAMED_STUDENT => 'do aluno',
            default => "de {$who}",
        };
    }

    /** «à turma», «ao aluno», «a Ana Costa». */
    private static function to(string $who): string
    {
        return match ($who) {
            self::WHOLE_CLASS => 'à turma',
            self::UNNAMED_STUDENT => 'ao aluno',
            default => "a {$who}",
        };
    }

    private static function guardianClosing(EvidenceRecord $record): string
    {
        $theme = match ($record->kind) {
            EvidenceKind::Lateness => 'a importância da pontualidade',
            EvidenceKind::MissingMaterial => 'a importância de trazer o material necessário',
            EvidenceKind::Homework => 'a importância da realização do trabalho de casa',
            EvidenceKind::Incident => 'a importância de um comportamento adequado na sala de aula',
            EvidenceKind::Participation => $record->participation_level === ParticipationLevel::Reduced ? 'a importância da participação nas aulas' : null,
            default => null,
        };

        if ($theme !== null) {
            return "Agradeço a sua colaboração na sensibilização para {$theme}.";
        }

        if ($record->kind === EvidenceKind::Difficulty) {
            return 'Agradeço a sua colaboração no acompanhamento do trabalho do seu educando nesta disciplina.';
        }

        return 'Fico ao dispor para qualquer esclarecimento.';
    }

    /**
     * «o manual escolar e o caderno diário» — os materiais efetivamente escolhidos, com o rótulo
     * guardado no registo; null quando não há nenhum (um registo anterior à Fase 1).
     */
    private static function materialsList(EvidenceRecord $record): ?string
    {
        $items = array_values($record->materials
            ->map(fn (EvidenceRecordMaterial $material): string => MaterialCatalogue::inSentence($material->material_key, $material->label))
            ->all());

        return $items === [] ? null : Phrase::items($items);
    }

    /**
     * «conversou durante a explicação; interrompeu repetidamente a aula» — as frases escolhidas,
     * sem o ponto final, numa só frase; null quando não há nenhuma.
     */
    private static function phrasesList(EvidenceRecord $record): ?string
    {
        $items = [];

        foreach ($record->quick_phrases ?? [] as $key) {
            $text = QuickPhraseLibrary::text((string) $key);

            if ($text !== null) {
                $items[] = mb_strtolower(mb_substr($text, 0, 1)).rtrim(mb_substr($text, 1), '.');
            }
        }

        return $items === [] ? null : implode('; ', $items);
    }

    private static function phrasesSuffix(EvidenceRecord $record): string
    {
        $phrases = self::phrasesList($record);

        return $phrases === null ? '' : ": {$phrases}";
    }

    private static function reason(EvidenceRecord $record): string
    {
        return $record->unavailability_reason === null ? '' : ' ('.$record->unavailability_reason->phrase().')';
    }

    private static function inDomain(EvidenceRecord $record): string
    {
        $domain = $record->domain?->name;

        return is_string($domain) && trim($domain) !== '' ? ', no domínio «'.trim($domain).'»' : '';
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

    private static function isGeneric(EvidenceKind $kind): bool
    {
        return in_array($kind, [EvidenceKind::Note, EvidenceKind::Support, EvidenceKind::Contact, EvidenceKind::Activity], true);
    }

    /**
     * @param  list<string|null>  $paragraphs
     */
    private static function paragraphs(array $paragraphs): string
    {
        return implode("\n\n", array_values(array_filter($paragraphs, fn (?string $paragraph): bool => $paragraph !== null && $paragraph !== '')));
    }
}
