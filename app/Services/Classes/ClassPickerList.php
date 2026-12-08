<?php

namespace App\Services\Classes;

use App\Models\SchoolClass;
use Illuminate\Support\Collection;

/**
 * A lista «Escolha a turma» das páginas de entrada de Pautas, Análise da
 * Turma e Acompanhamento do Aluno — uma só ordem e uma só forma de linha, para
 * que a mesma turma esteja no mesmo sítio nas três (E11).
 *
 * A ordem é a do trabalho do professor: o ano letivo mais recente primeiro e,
 * dentro dele, a designação da turma (ordem natural: «7.º B» antes de «10.º A»).
 * O ano letivo vem sempre na linha («disciplina · ano»), por isso quem tem
 * turmas de dois anos lê a que ano cada uma pertence.
 *
 * Só apresentação: quem decide que turmas se oferecem é o chamador.
 */
final class ClassPickerList
{
    /**
     * @param  Collection<int, SchoolClass>  $classes  com `academicYear` e `subject` carregados
     * @return Collection<int, SchoolClass>
     */
    public static function ordered(Collection $classes): Collection
    {
        return $classes
            ->sort(fn (SchoolClass $a, SchoolClass $b): int => ($b->academicYear->starts_on <=> $a->academicYear->starts_on)
                ?: strnatcasecmp($a->label, $b->label))
            ->values();
    }

    /**
     * @return array{ulid: string, label: string, subject: string, academic_year: string, has_profile: bool}
     */
    public static function row(SchoolClass $class): array
    {
        return [
            'ulid' => $class->ulid,
            'label' => $class->label,
            'subject' => $class->subject->name,
            'academic_year' => $class->academicYear->label,
            'has_profile' => $class->assessment_profile_version_id !== null,
        ];
    }
}
