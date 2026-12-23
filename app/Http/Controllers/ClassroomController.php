<?php

namespace App\Http\Controllers;

use App\Models\Lesson;
use App\Services\Lessons\LessonPreparationContext;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A Sala de Aula (Fase 1, experimental): o ecrã que o professor projeta na aula —
 * temporizador, leitura individual, ambientes, frases, sinal e cortina.
 *
 * Existe só com `lapis.classroom.enabled`; desligada, é 404 como se não existisse.
 *
 * O que o servidor entrega é deliberadamente pouco, porque tudo o que sai daqui
 * pode acabar projetado com o ecrã duplicado:
 *
 *  - NADA de alunos: nem nomes, nem números, nem contagens, nem assiduidade;
 *  - de uma aula, só o que é da turma e do professor (rótulo, disciplina, número,
 *    data, hora de fim, sumário e TPC) — e só se o professor a puder ver E a
 *    organização tiver o módulo das aulas (o mesmo gate das rotas `lessons.*`);
 *    sem `?aula=` não lê dados de nenhum módulo e funciona sem eles;
 *  - o sumário previsto passa pelo mesmo filtro da página da aula
 *    (LessonPreparationContext::publicPlan), que tira as notas privadas;
 *  - os lembretes pessoais da aula nunca vêm;
 *  - uma aula de uma unidade curricular do Ensino Superior não existe aqui (404),
 *    tal como a guarda `school-class` faz às rotas `lessons.*`: a Sala de Aula é
 *    do básico/secundário. A guarda não serve, porque a aula chega por `?aula=` e
 *    não por um parâmetro da rota, por isso a regra repete-se aqui, explícita.
 *
 * Não grava nada: as preferências ficam no navegador, numa chave própria de cada
 * pessoa em cada organização (`storage_scope`), porque o computador da sala é
 * partilhado. Nada se regista por um temporizador ter sido iniciado.
 */
class ClassroomController extends Controller
{
    public function __construct(protected Entitlements $entitlements) {}

    public function index(Request $request, CurrentOrganization $organization): Response
    {
        abort_unless(config('lapis.classroom.enabled'), 404);

        return Inertia::render('classroom/Index', [
            'context' => $this->context($request->query('aula')),
            'storage_scope' => substr(hash('sha256', $request->user()->getKey().'|'.$organization->get()->ulid), 0, 20),
        ]);
    }

    /**
     * O contexto facultativo de uma aula. Uma aula que não existe, de outra
     * organização (o âmbito global nem a encontra) ou que esta pessoa não pode
     * ver dá 404 — a mesma resposta, para não dizer qual das três foi.
     *
     * @return array<string, mixed>|null
     */
    protected function context(mixed $ulid): ?array
    {
        if (! is_string($ulid) || $ulid === '') {
            return null;
        }

        // Sem o módulo das aulas não há aula para mostrar — a mesma resposta que
        // uma aula inexistente, para não dizer qual foi.
        abort_unless($this->entitlements->canRead('lessons'), 404);

        $lesson = Lesson::query()
            ->where('ulid', $ulid)
            ->with(['schoolClass.subject', 'schoolClass.academicYear', 'classGroup', 'summary', 'plan'])
            ->first();

        abort_if($lesson === null || Gate::denies('view', $lesson), 404);
        abort_unless($this->isSchoolLesson($lesson), 404);

        $content = trim((string) $lesson->summary?->content);
        $homework = trim((string) $lesson->summary?->homework);
        $planned = LessonPreparationContext::publicPlan($lesson->plan?->planned_summary);

        return [
            'lesson_ulid' => $lesson->ulid,
            'class_label' => $lesson->contextLabel(),
            'subject' => $lesson->schoolClass->subject?->name,
            'lesson_number' => $lesson->lesson_number,
            'date_label' => $lesson->starts_at->timezone('Europe/Lisbon')->format('d/m'),
            'ends_at' => $lesson->ends_at?->toIso8601String(),
            'summary' => $content !== '' ? $content : ($planned ?: null),
            'homework' => $homework !== '' ? $homework : null,
            'lesson_url' => route('lessons.show', $lesson),
        ];
    }

    /**
     * Uma aula cuja turma é de um ano do superior, ou cuja turma não está em
     * nenhum ano da escola (dados importados ou forjados): fica de fora. Só uma
     * turma num ano do básico/secundário abre aqui — a regra é a do `forSchool`.
     */
    protected function isSchoolLesson(Lesson $lesson): bool
    {
        $year = $lesson->schoolClass?->academicYear;

        return $year !== null && ! $year->isHigherEducation();
    }
}
