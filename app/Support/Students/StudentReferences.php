<?php

namespace App\Support\Students;

/**
 * O INVENTÁRIO de tudo o que aponta para `students.id`, e o que a unificação de alunos faz
 * a cada coisa (App\Actions\Students\MergeStudents).
 *
 * UM SÓ SÍTIO. Uma tabela nova com uma chave para `students` que não esteja aqui deixava a
 * unificação a apagar um aluno que ainda tem linhas — a base de dados recusava (todas as
 * chaves são RESTRICT) e a unificação reverteria, mas só o utilizador o descobria. O teste
 * StudentReferencesInventoryTest lê o esquema e falha se aparecer uma tabela que isto não conhece.
 *
 * REFERÊNCIAS SEM CHAVE ESTRANGEIRA, para que não se percam de vista:
 *  - `audit_events` (subject_type = Student): imutável, não se toca; o ulid absorvido continua a
 *    resolver-se por `student_merges`.
 *  - A fotografia: um ficheiro no disco privado, apontado por `student_identities.photo_path`.
 *  - Cópias de segurança já exportadas: levam o ulid do aluno (AbsorbedStudents resolve-o).
 *  - Texto livre que cite o aluno (relatórios, pedidos de colaboração): é texto, não chave.
 */
final class StudentReferences
{
    /**
     * Tabelas em que `student_id` passa simplesmente do registo absorvido para o que fica,
     * pela ordem em que se movem. Mantêm o id, o ulid, as datas e a autoria.
     *
     * `enrollments` vem primeiro: as inscrições vazias duplicadas já saíram antes.
     *
     * @var list<string>
     */
    public const MOVED = [
        'enrollments',
        'lesson_attendances',
        'accompaniments',
        'interventions',
        'reports',
        'student_goals',
        'support_handovers',
        'student_notebook_entries',
        'collaboration_requests',
        'direct_collaboration_request_links',
        'timetable_activity_participants',
        'timetable_activity_session_participants',
    ];

    /**
     * Tabelas com regras próprias na unificação:
     *  - `student_identities` e `student_pedagogical_profiles` (um por aluno): fundem-se;
     *  - `student_merges.kept_student_id`: quem absorveu o absorvido passa a apontar para o que fica;
     *  - `student_distinctions`: os pares do absorvido passam para o que fica.
     *
     * @var list<string>
     */
    public const SPECIAL = [
        'student_identities',
        'student_pedagogical_profiles',
        'student_merges',
        'student_distinctions',
    ];

    /**
     * Colunas das tabelas especiais que apontam para `students` — além de `student_id`.
     *
     * @var array<string, list<string>>
     */
    public const SPECIAL_COLUMNS = [
        'student_merges' => ['kept_student_id'],
        'student_distinctions' => ['student_low_id', 'student_high_id'],
    ];

    /**
     * @return list<string>
     */
    public static function known(): array
    {
        return [...self::MOVED, ...self::SPECIAL];
    }
}
