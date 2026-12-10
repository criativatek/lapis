<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\Accompaniment;
use App\Models\DiaryTag;
use App\Models\DiaryTagPreference;
use App\Models\GoalArea;
use App\Models\User;
use App\Services\Accompaniment\DiaryTagLibrary;
use App\Services\Audit\AuditLog;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Acompanhamento → Etiquetas» (E13, contributo 1, decisão 4): a biblioteca pessoal de
 * atividades e estratégias frequentes que se marcam numa sessão do diário.
 *
 * PRIVADA. Cada pessoa lê as do sistema e as suas; DiaryTagPolicy responde 404 a quem tente
 * tocar na etiqueta pessoal de outra pessoa (o responsável da organização incluído), e 403
 * a quem tente editar uma do sistema. A autorização corre ANTES da validação.
 *
 * `store` serve também a criação rápida do formulário da sessão («+ nova etiqueta»): um
 * pedido `fetch` que pede JSON recebe a etiqueta criada (ou a que já tinha esse nome), sem
 * recarregar a página nem perder o que já estava escrito.
 *
 * A auditoria nunca leva o texto da etiqueta.
 */
class DiaryTagController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(
        protected DiaryTagLibrary $library,
        protected AuditLog $audit,
        protected CurrentOrganization $currentOrganization,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->user($request);

        return Inertia::render('accompaniment/DiaryTags', [
            'tags' => $this->library->forManagement($user),
            'areas' => GoalArea::options(),
            'limits' => ['label' => DiaryTag::LABEL_MAX, 'sentence' => DiaryTag::SENTENCE_MAX],
            'area' => ['organization' => Gate::forUser($user)->allows('viewOrganizationAssignments', [Accompaniment::class, $this->currentOrganization->get()])],
            // A «Biblioteca» (EE17): as etiquetas são uma das suas secções; «Partilhados na escola»
            // só existe numa instituição.
            'institution' => ! $this->currentOrganization->get()->isPersonal(),
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $this->refuseDuringImpersonation($request);
        $user = $this->user($request);
        $data = $this->validated($request);
        $quick = $this->wantsJson($request);

        $existing = $this->sameLabel($user, $data['label']);

        if ($existing instanceof DiaryTag) {
            if ($quick) {
                return response()->json(['tag' => $this->row($existing)]);
            }

            throw ValidationException::withMessages(['label' => __('Já tem uma etiqueta com este nome.')]);
        }

        if (DiaryTag::query()->where('user_id', $user->getKey())->where('organization_id', $this->currentOrganization->id())->count() >= DiaryTag::PERSONAL_MAX) {
            throw ValidationException::withMessages(['label' => __('Chegou ao limite de etiquetas pessoais: arquive as que já não usa.')]);
        }

        $tag = new DiaryTag;
        $tag->forceFill([
            'organization_id' => $this->currentOrganization->id(),
            'user_id' => $user->getKey(),
            'label' => $data['label'],
            'area' => $data['area'],
            'default_sentence' => $data['default_sentence'],
        ])->save();

        $this->audit->record('diary_tag.created', $tag, $user, __('Etiqueta do diário criada.'));

        if ($quick) {
            return response()->json(['tag' => $this->row($tag)], 201);
        }

        return back()->with('success', __('Etiqueta criada.'));
    }

    public function update(Request $request, DiaryTag $diaryTag): RedirectResponse
    {
        $user = $this->user($request);
        Gate::forUser($user)->authorize('update', $diaryTag);
        $this->refuseDuringImpersonation($request);
        $data = $this->validated($request);

        $existing = $this->sameLabel($user, $data['label']);

        if ($existing instanceof DiaryTag && (int) $existing->getKey() !== (int) $diaryTag->getKey()) {
            throw ValidationException::withMessages(['label' => __('Já tem uma etiqueta com este nome.')]);
        }

        $diaryTag->fill($data);
        $fields = array_keys($diaryTag->getDirty());
        $diaryTag->save();

        if ($fields !== []) {
            $this->audit->record('diary_tag.updated', $diaryTag, $user, __('Etiqueta do diário alterada.'), ['fields' => $fields]);
        }

        return back()->with('success', __('Etiqueta guardada.'));
    }

    public function archive(Request $request, DiaryTag $diaryTag): RedirectResponse
    {
        $user = $this->user($request);
        Gate::forUser($user)->authorize('update', $diaryTag);
        $this->refuseDuringImpersonation($request);

        if ($diaryTag->archived_at === null) {
            $diaryTag->forceFill(['archived_at' => now()])->save();
            $this->audit->record('diary_tag.archived', $diaryTag, $user, __('Etiqueta do diário arquivada.'));
        }

        return back()->with('success', __('Etiqueta arquivada: as sessões que a usaram continuam a mostrá-la.'));
    }

    public function restore(Request $request, DiaryTag $diaryTag): RedirectResponse
    {
        $user = $this->user($request);
        Gate::forUser($user)->authorize('update', $diaryTag);
        $this->refuseDuringImpersonation($request);

        if ($diaryTag->archived_at !== null) {
            $existing = $this->sameLabel($user, (string) $diaryTag->label);

            if ($existing instanceof DiaryTag && (int) $existing->getKey() !== (int) $diaryTag->getKey()) {
                throw ValidationException::withMessages(['label' => __('Já tem uma etiqueta ativa com este nome.')]);
            }

            $diaryTag->forceFill(['archived_at' => null])->save();
            $this->audit->record('diary_tag.restored', $diaryTag, $user, __('Etiqueta do diário reativada.'));
        }

        return back()->with('success', __('Etiqueta reativada.'));
    }

    /**
     * Favorita / escondida — também nas etiquetas do sistema. Sem auditoria: é uma
     * preferência de apresentação de uma pessoa.
     */
    public function preference(Request $request, DiaryTag $diaryTag): RedirectResponse|JsonResponse
    {
        $user = $this->user($request);
        Gate::forUser($user)->authorize('use', $diaryTag);
        $this->refuseDuringImpersonation($request);

        $data = $request->validate([
            'favourite' => ['sometimes', 'boolean'],
            'hidden' => ['sometimes', 'boolean'],
        ]);

        $preference = DiaryTagPreference::query()
            ->where('user_id', $user->getKey())
            ->where('diary_tag_id', $diaryTag->getKey())
            ->first() ?? new DiaryTagPreference;

        $preference->forceFill([
            'user_id' => $user->getKey(),
            'diary_tag_id' => $diaryTag->getKey(),
            'favourite' => array_key_exists('favourite', $data) ? (bool) $data['favourite'] : (bool) $preference->favourite,
            'hidden' => array_key_exists('hidden', $data) ? (bool) $data['hidden'] : (bool) $preference->hidden,
        ]);

        // Uma etiqueta escondida não fica favorita (não apareceria em lado nenhum).
        if ($preference->hidden) {
            $preference->favourite = false;
        }

        $preference->save();

        if ($this->wantsJson($request)) {
            return response()->json(['favourite' => $preference->favourite, 'hidden' => $preference->hidden]);
        }

        return back();
    }

    /**
     * @return array{label: string, area: string|null, default_sentence: string|null}
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:'.DiaryTag::LABEL_MAX],
            'area' => ['nullable', 'string', Rule::enum(GoalArea::class)],
            'default_sentence' => ['nullable', 'string', 'max:'.DiaryTag::SENTENCE_MAX],
        ], [], [
            'label' => 'nome da etiqueta',
            'area' => 'área',
            'default_sentence' => 'frase para o sumário',
        ]);

        $label = trim(preg_replace('/\s+/u', ' ', (string) $data['label']) ?? '');

        if ($label === '') {
            throw ValidationException::withMessages(['label' => __('Escreva o nome da etiqueta.')]);
        }

        $sentence = is_string($data['default_sentence'] ?? null) ? trim($data['default_sentence']) : '';

        return [
            'label' => $label,
            'area' => is_string($data['area'] ?? null) && $data['area'] !== '' ? $data['area'] : null,
            'default_sentence' => $sentence === '' ? null : $sentence,
        ];
    }

    /**
     * Uma etiqueta pessoal ATIVA desta pessoa com o mesmo nome (sem diferença de maiúsculas).
     */
    private function sameLabel(User $user, string $label): ?DiaryTag
    {
        $needle = mb_strtolower($label);

        return DiaryTag::query()
            ->where('user_id', $user->getKey())
            ->where('organization_id', $this->currentOrganization->id())
            ->whereNull('archived_at')
            ->get()
            ->first(fn (DiaryTag $tag): bool => mb_strtolower((string) $tag->label) === $needle);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(DiaryTag $tag): array
    {
        return [
            'ulid' => $tag->ulid,
            'label' => (string) $tag->label,
            'area' => $tag->area?->value,
            'area_label' => $tag->area?->label(),
            'default_sentence' => $tag->default_sentence,
            'system' => false,
            'favourite' => false,
            'hidden' => false,
            'archived' => false,
            'last_used_on' => null,
        ];
    }

    /**
     * Um pedido `fetch` do formulário da sessão (pede JSON e não é uma visita Inertia).
     */
    private function wantsJson(Request $request): bool
    {
        return $request->expectsJson() && ! $request->hasHeader('X-Inertia');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
