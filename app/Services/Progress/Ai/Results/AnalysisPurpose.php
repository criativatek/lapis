<?php

namespace App\Services\Progress\Ai\Results;

/**
 * What the teacher wants the reading for. OPTIONAL, AND A CLOSED LIST: it
 * changes the vocabulary and the length of what is suggested, never the facts
 * that are sent, and it creates no record or message.
 */
enum AnalysisPurpose: string
{
    case General = 'general';
    case NextLesson = 'next_lesson';
    case Period = 'period';
    case ClassCouncil = 'class_council';
    case Guardian = 'guardian';
    case Differentiation = 'differentiation';
    case Enrichment = 'enrichment';

    public function label(): string
    {
        return match ($this) {
            self::General => 'Análise pedagógica geral',
            self::NextLesson => 'Preparar a próxima aula',
            self::Period => 'Apreciação do período',
            self::ClassCouncil => 'Conselho de turma',
            self::Guardian => 'Conversa com o encarregado de educação',
            self::Differentiation => 'Diferenciação',
            self::Enrichment => 'Aprofundamento',
        };
    }

    /** What travels: a fixed sentence about wording, never about the student. */
    public function guidance(): string
    {
        return match ($this) {
            self::General => 'análise pedagógica geral',
            self::NextLesson => 'preparar a próxima aula; estratégias curtas e aplicáveis numa aula',
            self::Period => 'apreciação do período; estratégias para o período seguinte',
            self::ClassCouncil => 'conselho de turma; linguagem concisa',
            self::Guardian => 'conversa com o encarregado de educação; linguagem simples, sem termos técnicos',
            self::Differentiation => 'diferenciação; estratégias com níveis de apoio diferentes',
            self::Enrichment => 'aprofundamento; propostas de enriquecimento e transferência',
        };
    }

    /** What the suggestions are called for this purpose. */
    public function strategiesTitle(): string
    {
        return match ($this) {
            self::General => 'Estratégias sugeridas',
            self::NextLesson => 'Estratégias para a próxima aula',
            self::Period => 'Estratégias para o período seguinte',
            self::ClassCouncil => 'Estratégias a apresentar ao conselho de turma',
            self::Guardian => 'Sugestões para a conversa com o encarregado de educação',
            self::Differentiation => 'Estratégias de diferenciação',
            self::Enrichment => 'Propostas de aprofundamento',
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $purpose): array => ['value' => $purpose->value, 'label' => $purpose->label()], self::cases());
    }
}
