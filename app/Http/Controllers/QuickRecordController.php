<?php

namespace App\Http\Controllers;

use App\Models\Lesson;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Evidence\QuickRecordContext;
use App\Support\Entitlements\Entitlements;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * GET /registar — o atalho «Registar» do manifesto (ecrã inicial do telemóvel).
 *
 * Leva o professor à página dos registos da turma certa quando a turma é
 * INEQUÍVOCA: uma única aula a decorrer, ou uma única turma. Em qualquer outro
 * caso — duas aulas ao mesmo tempo, várias turmas sem aula — mostra a escolha,
 * nunca um palpite. `?escolher=1` mostra sempre a escolha: é o destino de
 * «Mudar de turma».
 *
 * Nada pessoal no endereço: os redirecionamentos levam só ULIDs e palavras
 * fixas, e esta página não lê alunos.
 */
class QuickRecordController extends Controller
{
    public function __construct(private readonly QuickRecordContext $context) {}

    public function show(Request $request, Entitlements $entitlements): Response|RedirectResponse
    {
        $now = CarbonImmutable::now();
        /** @var User $teacher */
        $teacher = $request->user();
        $classes = $this->context->candidateClasses($teacher);
        $lessonsAvailable = $entitlements->allows('lessons');
        $lessons = $lessonsAvailable ? $this->context->todayLessons($classes, $now) : new Collection;
        $current = $lessons->filter(fn (Lesson $lesson): bool => $this->context->isCurrent($lesson, $now))->values();

        if ($request->query('escolher') !== '1') {
            if ($current->count() === 1) {
                $lesson = $current->first();

                return redirect()->to(QuickRecordContext::recordsUrl($lesson->schoolClass, $lesson));
            }

            if ($current->isEmpty() && $classes->count() === 1) {
                $class = $classes->first();
                $classLessons = $lessons->where('class_id', $class->id);

                return redirect()->to(QuickRecordContext::recordsUrl($class, $classLessons->count() === 1 ? $classLessons->first() : null));
            }
        }

        return Inertia::render('records/Quick', [
            'lessonsAvailable' => $lessonsAvailable,
            'lessons' => $lessons->map(fn (Lesson $lesson): array => [
                'ulid' => $lesson->ulid,
                'label' => $lesson->contextLabel(),
                'subject' => $lesson->schoolClass->subject->name,
                'starts_at' => $this->time($lesson->starts_at),
                'ends_at' => $lesson->ends_at === null ? null : $this->time($lesson->ends_at),
                'current' => $this->context->isCurrent($lesson, $now),
                'href' => QuickRecordContext::recordsUrl($lesson->schoolClass, $lesson),
            ])->values(),
            'classes' => $classes->map(fn (SchoolClass $class): array => [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
                'href' => QuickRecordContext::recordsUrl($class),
            ])->values(),
        ]);
    }

    private function time(\DateTimeInterface $instant): string
    {
        return CarbonImmutable::instance($instant)->setTimezone((string) config('app.timezone'))->format('H:i');
    }
}
