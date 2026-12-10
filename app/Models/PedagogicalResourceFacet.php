<?php

namespace App\Models;

/**
 * As facetas por que se organiza um recurso (E13, EE17): etiquetas ESTRUTURADAS, nunca por
 * diagnóstico — não há, de propósito, faceta nem filtro de diagnóstico.
 *
 *  - `area`: a lista fechada das áreas dos objetivos (`GoalArea`), o mesmo vocabulário do
 *    diário e dos objetivos;
 *  - `need`: a necessidade pedagógica a que o recurso responde («interpretação de enunciados»),
 *    com sugestões da biblioteca pedagógica que já existe;
 *  - `competence`: a competência que trabalha;
 *  - `objective`: o objetivo pedagógico que serve (texto curto, nunca um objetivo de um aluno);
 *  - `free`: etiqueta livre.
 */
enum PedagogicalResourceFacet: string
{
    case Area = 'area';
    case Need = 'need';
    case Competence = 'competence';
    case Objective = 'objective';
    case Free = 'free';

    /** O comprimento máximo do valor de uma etiqueta (a coluna tem 60). */
    public const VALUE_MAX = 60;

    /** Quantos valores, no máximo, por faceta e recurso. */
    public const PER_FACET_MAX = 10;

    public function label(): string
    {
        return match ($this) {
            self::Area => __('Área'),
            self::Need => __('Necessidade pedagógica'),
            self::Competence => __('Competência'),
            self::Objective => __('Objetivo'),
            self::Free => __('Etiqueta'),
        };
    }

    /**
     * As facetas de texto (todas menos a área, que é uma lista fechada).
     *
     * @return list<self>
     */
    public static function textual(): array
    {
        return [self::Need, self::Competence, self::Objective, self::Free];
    }
}
