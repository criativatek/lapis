<?php

namespace App\Models;

/**
 * O que um profissional é para um aluno, num acompanhamento. Vocabulário curto
 * e GERAL: serve a quem apoia diretamente, a quem coadjuva, a um tutor, a um
 * diretor de turma ou a quem coordena o plano do aluno — o desenho não assume
 * que quem acompanha é docente de Educação Especial.
 *
 * As designações são texto de apresentação (traduzível); o valor guardado é o
 * código. Nenhuma designação legal é codificada aqui: quando um instrumento
 * legal precisar de uma responsabilidade com nome próprio, vem do enquadramento
 * legal versionado, não deste enum.
 */
enum AccompanimentResponsibility: string
{
    case DirectSupport = 'direct_support';
    case CoTeaching = 'co_teaching';
    case Tutoring = 'tutoring';
    case ClassDirection = 'class_direction';
    case PlanCoordination = 'plan_coordination';
    case Consultation = 'consultation';

    public function label(): string
    {
        return match ($this) {
            self::DirectSupport => __('Apoio direto'),
            self::CoTeaching => __('Coadjuvação em sala'),
            self::Tutoring => __('Tutoria'),
            self::ClassDirection => __('Direção de turma'),
            self::PlanCoordination => __('Coordenação do plano do aluno'),
            self::Consultation => __('Consulta e acompanhamento'),
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $case): array => ['value' => $case->value, 'label' => $case->label()],
            self::cases(),
        );
    }
}
