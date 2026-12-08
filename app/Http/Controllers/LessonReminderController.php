<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\Lesson;
use App\Models\User;
use App\Services\Lessons\LessonReminders;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * O lembrete pessoal de uma aula, SOZINHO (issue #76 e product-direction §9.1).
 *
 * É dado pessoal de quem o escreve, não da turma: quem só observa a turma
 * consulta a aula e pode, mesmo assim, guardar o seu próprio lembrete. Por isso
 * a porta é `view` da aula e não `update`, e grava SÓ o lembrete do próprio
 * (`LessonReminders` é a única porta), sem tocar no sumário, no estado, na
 * assiduidade nem em `summary_version`.
 */
class LessonReminderController extends Controller implements HasMiddleware
{
    use RefusesDuringImpersonation;

    public function __construct(protected LessonReminders $reminders) {}

    /** @return list<string> */
    public static function middleware(): array
    {
        return ['module:lessons'];
    }

    public function update(Request $request, Lesson $lesson): RedirectResponse
    {
        Gate::authorize('view', $lesson);
        $this->refuseDuringImpersonation($request);

        $validated = $request->validate([
            'private_notes' => ['nullable', 'string', 'max:16000'],
        ]);

        /** @var User $user */
        $user = $request->user();

        DB::transaction(fn () => $this->reminders->save($lesson, $user, $validated['private_notes'] ?? null));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Lembrete guardado.')]);

        return back();
    }
}
