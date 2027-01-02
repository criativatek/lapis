<?php

namespace App\Http\Controllers;

use App\Models\ClassroomItem;
use App\Models\ClassroomSetting;
use App\Models\Lesson;
use App\Models\User;
use App\Services\Lessons\LessonPreparationContext;
use App\Support\Classroom\ClassroomAccess;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * A Sala de Aula (Fase 1, experimental): o ecrã que o professor projeta na aula —
 * temporizador, leitura individual, ambientes, frases, sinal e cortina.
 *
 * Existe só para quem a tem (ClassroomAccess); para os outros é 404 como se não existisse.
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
 * Abrir não grava nada. Persistência híbrida (opção C): os recursos reutilizáveis do
 * professor — preferências do ecrã, frases próprias, atividades, leitura e mensagem de
 * fecho — ficam na CONTA (`account`; gravam-se em ClassroomSettingsController e
 * ClassroomItemController) e seguem a pessoa em todas as organizações. No navegador fica
 * só a configuração do equipamento (volume, ecrã inteiro, contraste, esconder os controlos),
 * sem texto, e a atividade em curso como uma referência SEM TEXTO no sessionStorage do
 * separador, numa chave própria de cada pessoa em cada organização (`storage_scope`),
 * porque o computador da sala é partilhado. Nada se regista por um temporizador ter sido
 * iniciado.
 */
class ClassroomController extends Controller
{
    public function __construct(protected Entitlements $entitlements) {}

    public function index(Request $request, CurrentOrganization $organization): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        abort_unless(ClassroomAccess::allows($user), 404);

        // Os textos do professor (atividades, frases) e o sumário da aula vão nas props: no
        // histórico do navegador ficam cifrados, e o logout (clearHistory) torna-os ilegíveis
        // para quem carregar «Atrás» a seguir, no mesmo computador.
        Inertia::encryptHistory();

        $page = Inertia::render('classroom/Index', [
            'context' => $this->context($request->query('aula')),
            // HMAC com a chave da aplicação e não um hash simples: o id e o ulid da organização
            // não são segredos, e sem a chave ninguém reconstrói o âmbito a partir deles (nem
            // reconhece, num navegador partilhado, de quem é cada chave guardada).
            'storage_scope' => self::storageScope($user, $organization),
            'account_scope' => self::accountScope($user),
            // Uma sessão de suporte não lê os textos privados do professor («só o próprio»).
            'account' => $request->session()->has('impersonator_id')
                ? ['preferences' => null, 'revision' => 0, 'items' => []]
                : $this->account($user),
        ]);

        // Sem cópia em cache nem na cache de retrocesso do navegador: «Atrás» depois de
        // terminar a sessão volta a pedir a página ao servidor (que pede o login).
        $response = $page->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    /**
     * O âmbito opaco desta pessoa nesta organização: a chave da atividade em curso no
     * `sessionStorage` do separador.
     */
    public static function storageScope(User $user, CurrentOrganization $organization): string
    {
        return substr(hash_hmac('sha256', $user->getKey().'|'.$organization->get()->ulid, (string) config('app.key')), 0, 20);
    }

    /**
     * O âmbito opaco só da pessoa (os textos são da pessoa, não da organização). As gravações
     * enviam-no no cabeçalho `X-Classroom-Scope`: um separador antigo com uma alteração por
     * gravar não escreve na conta de outra pessoa que entretanto entrou no mesmo navegador —
     * e mudar de organização noutro separador não o invalida.
     */
    public static function accountScope(User $user): string
    {
        return substr(hash_hmac('sha256', 'classroom-account|'.$user->getKey(), (string) config('app.key')), 0, 20);
    }

    /**
     * O que a Sala de Aula guarda na CONTA desta pessoa (opção C) — o mesmo em todas as
     * organizações: as preferências (null e revisão 0 enquanto não gravou nenhuma) e os itens
     * que escreveu. Só os seus, nunca os de outra pessoa; nada de alunos.
     *
     * @return array{preferences: array<string, mixed>|null, revision: int, items: list<array<string, mixed>>}
     */
    protected function account(User $user): array
    {
        $setting = ClassroomSetting::query()->where('user_id', $user->getKey())->first();

        $items = ClassroomItem::query()
            ->where('user_id', $user->getKey())
            ->orderBy('kind')
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->map(fn (ClassroomItem $item): array => $item->toClassroomArray())
            ->all();

        return [
            'preferences' => $setting?->preferences,
            'revision' => $setting->revision ?? 0,
            'items' => array_values($items),
        ];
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
            // Sem sumário escrito, o que vai é o planeado: a página di-lo antes de projetar.
            'summary_is_planned' => $content === '' && $planned !== '',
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
