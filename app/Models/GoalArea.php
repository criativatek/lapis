<?php

namespace App\Models;

/**
 * A área de um objetivo individual (E13; referencial funcional, «Requisitos pedagógicos →
 * Objetivos»). Lista FECHADA e curta, com «outra» para o que não cabe — nunca organizada
 * por diagnóstico. O código fica guardado; a designação é texto de apresentação.
 */
enum GoalArea: string
{
    case Communication = 'communication';
    case Language = 'language';
    case Reading = 'reading';
    case Writing = 'writing';
    case Mathematics = 'mathematics';
    case Autonomy = 'autonomy';
    case Organisation = 'organisation';
    case WorkMethods = 'work_methods';
    case SocialSkills = 'social_skills';
    case SelfRegulation = 'self_regulation';
    case Participation = 'participation';
    case FunctionalSkills = 'functional_skills';
    case Transition = 'transition';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Communication => __('Comunicação'),
            self::Language => __('Linguagem'),
            self::Reading => __('Leitura'),
            self::Writing => __('Escrita'),
            self::Mathematics => __('Matemática'),
            self::Autonomy => __('Autonomia'),
            self::Organisation => __('Organização'),
            self::WorkMethods => __('Métodos de trabalho'),
            self::SocialSkills => __('Competências sociais'),
            self::SelfRegulation => __('Autorregulação'),
            self::Participation => __('Participação'),
            self::FunctionalSkills => __('Competências funcionais'),
            self::Transition => __('Transição'),
            self::Other => __('Outra'),
        };
    }

    /**
     * As dificuldades da biblioteca pedagógica (ReportLibraryEntry, `related_code` das
     * estratégias) que servem a área — só para ORDENAR/FILTRAR as sugestões de texto. Não
     * é uma classificação pedagógica: uma área sem correspondência mostra a biblioteca toda.
     *
     * @return list<string>
     */
    public function libraryDifficultyCodes(): array
    {
        return match ($this) {
            self::Communication, self::Language => ['oral_expression'],
            self::Reading => ['implicit_information', 'statement_interpretation'],
            self::Writing => ['writing_planning', 'text_organisation', 'error_review'],
            self::Mathematics => ['statement_interpretation', 'answer_justification'],
            self::Autonomy => ['autonomy'],
            self::Organisation, self::WorkMethods => ['study_methods', 'error_review', 'content_consolidation'],
            self::SelfRegulation => ['attention_span', 'task_persistence'],
            self::Participation, self::SocialSkills => ['oral_expression', 'task_persistence'],
            self::FunctionalSkills, self::Transition, self::Other => [],
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $case): array => ['value' => $case->value, 'label' => $case->label()], self::cases());
    }
}
