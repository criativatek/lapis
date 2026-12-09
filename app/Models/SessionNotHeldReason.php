<?php

namespace App\Models;

/**
 * Porque é que uma sessão de apoio não se realizou (E13, EE09): lista fechada.
 * Distingue as faltas dos alunos, do docente, da escola e do calendário — nunca
 * se confunde com a falta de UM aluno numa sessão que se realizou.
 */
enum SessionNotHeldReason: string
{
    case StudentsAbsent = 'students_absent';
    case TeacherAbsent = 'teacher_absent';
    case SchoolActivity = 'school_activity';
    case HolidayOrBreak = 'holiday_or_break';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::StudentsAbsent => 'Aluno(s) ausente(s)',
            self::TeacherAbsent => 'Docente ausente',
            self::SchoolActivity => 'Atividade da escola',
            self::HolidayOrBreak => 'Interrupção ou feriado',
            self::Other => 'Outra',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $reason): string => $reason->value, self::cases());
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $reason): array => ['value' => $reason->value, 'label' => $reason->label()], self::cases());
    }
}
