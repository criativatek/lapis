<?php

namespace App\Services\Evidence;

use App\Models\AcademicYearStatus;
use App\Models\Lesson;
use App\Models\LessonOutcome;
use App\Models\SchoolClass;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * «Registar» — o atalho do telemóvel (/registar). Responde a duas perguntas e
 * a mais nenhuma: em que turmas pode esta pessoa registar AGORA, e que aulas
 * dessas turmas são de hoje.
 *
 * Nunca adivinha: uma aula só é «a de agora» quando é a ÚNICA na janela; duas
 * em simultâneo devolvem as duas e a página pergunta. Não lê alunos — o atalho
 * não precisa de saber quem está na turma para levar o professor até ela.
 */
final class QuickRecordContext
{
    /** Uma aula que começa daqui a pouco já é «a de agora». */
    public const int MINUTES_BEFORE_START = 15;

    /** E continua a sê-lo um pouco depois do toque de saída. */
    public const int MINUTES_AFTER_END = 15;

    /**
     * Resultados que dizem que a aula não aconteceu com o professor: não houve
     * aula, ou o professor faltou. Uma atividade da turma noutro sítio
     * continua a ser uma aula em que se pode registar.
     *
     * @var list<LessonOutcome>
     */
    private const array NOT_HAPPENING = [LessonOutcome::NotHeld, LessonOutcome::TeacherAbsent];

    /**
     * As turmas da organização corrente (âmbito global) em que esta pessoa
     * pode registar: leciona-as sem ser observador, não estão arquivadas, e o
     * ano letivo ainda está em curso (rascunho ou ativo). Nunca a turma de um
     * colega — nem a de quem é dono da organização sem a lecionar.
     *
     * @return Collection<int, SchoolClass>
     */
    public function candidateClasses(User $teacher): Collection
    {
        $editableYears = array_values(array_map(
            fn (AcademicYearStatus $status): string => $status->value,
            array_filter(AcademicYearStatus::cases(), fn (AcademicYearStatus $status): bool => $status->isEditable()),
        ));

        // #365: aplicar ->inSchool() (SchoolClass) quando a #365 estiver na main.
        // O atalho só pode devolver turmas do básico/secundário, nunca uma UC do
        // ensino superior — nem insinuar que ela existe. Esta base ainda não
        // distingue o superior (não há `education_level`), por isso o filtro
        // entra aqui, e só aqui, quando o conceito chegar.
        return SchoolClass::query()
            ->writtenBy($teacher)
            ->notArchived()
            ->whereHas('academicYear', fn ($years) => $years->whereIn('status', $editableYears))
            ->with('subject')
            ->orderBy('label')
            ->orderBy('id')
            ->get()
            // A política tem a última palavra: o atalho não decide permissões.
            ->filter(fn (SchoolClass $class): bool => Gate::forUser($teacher)->allows('writeRecords', $class))
            ->values();
    }

    /**
     * As aulas de hoje (no fuso da aplicação) destas turmas, por hora de
     * início, sem as que não aconteceram.
     *
     * @param  Collection<int, SchoolClass>  $classes
     * @return Collection<int, Lesson>
     */
    public function todayLessons(Collection $classes, CarbonImmutable $now): Collection
    {
        if ($classes->isEmpty()) {
            return new Collection;
        }

        $local = $now->setTimezone((string) config('app.timezone'));

        return Lesson::query()
            ->whereIn('class_id', $classes->modelKeys())
            ->whereBetween('starts_at', [$local->startOfDay(), $local->endOfDay()])
            ->where(fn ($query) => $query
                ->whereNull('outcome')
                ->orWhereNotIn('outcome', array_map(fn (LessonOutcome $outcome): string => $outcome->value, self::NOT_HAPPENING)))
            ->with(['schoolClass.subject', 'classGroup'])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * Uma aula é «de agora» desde 15 minutos antes de começar até 15 minutos
     * depois de acabar. Sem fim registado, conta só o início.
     */
    public function isCurrent(Lesson $lesson, CarbonImmutable $now): bool
    {
        $start = CarbonImmutable::instance($lesson->starts_at);
        $end = CarbonImmutable::instance($lesson->ends_at ?? $lesson->starts_at);

        return $start->subMinutes(self::MINUTES_BEFORE_START)->lessThanOrEqualTo($now)
            && $end->addMinutes(self::MINUTES_AFTER_END)->greaterThanOrEqualTo($now);
    }

    /**
     * A página dos registos da turma, com a aula quando há uma, e sempre com o
     * caminho de volta ao atalho («Mudar de turma»). Só ULIDs e palavras fixas.
     */
    public static function recordsUrl(SchoolClass $class, ?Lesson $lesson = null): string
    {
        $query = $lesson === null ? '' : 'aula='.$lesson->ulid.'&';

        return '/classes/'.$class->ulid.'/records?'.$query.'voltar=/registar';
    }
}
