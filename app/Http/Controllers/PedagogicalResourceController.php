<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\Accompaniment;
use App\Models\GoalArea;
use App\Models\PedagogicalResource;
use App\Models\PedagogicalResourceFacet;
use App\Models\PedagogicalResourceFavourite;
use App\Models\PedagogicalResourceKind;
use App\Models\PedagogicalResourceTag;
use App\Models\User;
use App\Services\Accompaniment\PedagogicalResourceLibrary;
use App\Services\Audit\AuditLog;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Acompanhamento → Biblioteca → Recursos e estratégias» (E13, EE17, primeira versão;
 * docs/domain-model.md §10.23): o banco PESSOAL de estratégias, atividades, materiais, ligações e
 * modelos de quem acompanha, com a partilha OPCIONAL com a escola numa instituição.
 *
 * PRIVADO POR OMISSÃO. Cada pessoa lê os seus e os que colegas partilharam com a organização;
 * PedagogicalResourcePolicy responde 404 a quem tente abrir o recurso privado de outra pessoa (o
 * responsável da organização incluído) e 403 a quem tente alterar um partilhado que não é seu. A
 * autorização corre ANTES da validação.
 *
 * NÃO É SOBRE ALUNOS, e não guarda ficheiros: título, descrição, ligação (só http/https), fonte e
 * nota de licença escritas pelo próprio. A aplicação nunca copia o conteúdo externo.
 *
 * A auditoria leva ids, códigos e nomes de campos — nunca o texto do recurso.
 */
class PedagogicalResourceController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(
        protected PedagogicalResourceLibrary $library,
        protected AuditLog $audit,
        protected CurrentOrganization $currentOrganization,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $filters = $this->filters($request);

        return Inertia::render('accompaniment/Library', [
            'view' => 'mine',
            'library' => $this->library->mine($user, $filters),
            'filters' => $filters,
        ] + $this->pageProps($user));
    }

    /**
     * «Partilhados na escola»: só numa instituição. Numa conta pessoal não há com quem partilhar.
     */
    public function shared(Request $request): Response|RedirectResponse
    {
        $user = $this->user($request);

        if (! $this->isInstitution()) {
            return redirect()->route('accompaniment.resources.index');
        }

        $filters = $this->filters($request);
        $library = $this->library->sharedByColleagues($user, $filters);

        return Inertia::render('accompaniment/Library', [
            'view' => 'shared',
            'library' => $library + ['archived' => []],
            'filters' => $filters,
        ] + $this->pageProps($user));
    }

    /**
     * O seletor do diário e dos objetivos: um pedido `fetch` que devolve os recursos que se podem
     * referir (os seus e os partilhados, por arquivar), favoritos primeiro.
     */
    public function options(Request $request): JsonResponse
    {
        $query = mb_substr(trim((string) $request->query('q', '')), 0, 100);

        return response()->json(['resources' => $this->library->forPicker($this->user($request), $query)]);
    }

    public function create(Request $request): Response
    {
        $user = $this->user($request);

        return Inertia::render('accompaniment/ResourceForm', [
            'mode' => 'create',
            'resource' => null,
        ] + $this->formProps($user));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);
        $user = $this->user($request);
        $data = $this->validated($request);

        if (PedagogicalResource::query()->where('user_id', $user->getKey())->count() >= PedagogicalResource::PERSONAL_MAX) {
            throw ValidationException::withMessages(['title' => __('Chegou ao limite de recursos: arquive os que já não usa.')]);
        }

        $resource = DB::transaction(function () use ($user, $data): PedagogicalResource {
            $resource = new PedagogicalResource;
            $resource->forceFill([
                'organization_id' => $this->currentOrganization->id(),
                'user_id' => $user->getKey(),
                'kind' => $data['kind'],
                'title' => $data['title'],
                'description' => $data['description'],
                'url' => $data['url'],
                'source' => $data['source'],
                'licence_note' => $data['licence_note'],
            ])->save();

            $this->syncTags($resource, $data['tags']);

            return $resource;
        });

        $this->audit->record('pedagogical_resource.created', $resource, $user, __('Recurso da biblioteca criado.'), [
            'kind' => $resource->kind->value,
            'tags' => count($data['tags']),
            'has_url' => $resource->url !== null,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Recurso criado.']);

        return redirect()->route('accompaniment.resources.index');
    }

    public function edit(Request $request, PedagogicalResource $pedagogicalResource): Response
    {
        $user = $this->user($request);
        Gate::forUser($user)->authorize('update', $pedagogicalResource);

        $pedagogicalResource->load('tags');

        return Inertia::render('accompaniment/ResourceForm', [
            'mode' => 'edit',
            'resource' => [
                'ulid' => $pedagogicalResource->ulid,
                'kind' => $pedagogicalResource->kind->value,
                'title' => (string) $pedagogicalResource->title,
                'description' => $pedagogicalResource->description,
                'url' => $pedagogicalResource->url,
                'source' => $pedagogicalResource->source,
                'licence_note' => $pedagogicalResource->licence_note,
                'areas' => $this->tagValues($pedagogicalResource, PedagogicalResourceFacet::Area),
                'needs' => $this->tagValues($pedagogicalResource, PedagogicalResourceFacet::Need),
                'competences' => $this->tagValues($pedagogicalResource, PedagogicalResourceFacet::Competence),
                'objectives' => $this->tagValues($pedagogicalResource, PedagogicalResourceFacet::Objective),
                'tags' => $this->tagValues($pedagogicalResource, PedagogicalResourceFacet::Free),
                'shared' => $pedagogicalResource->isShared(),
                'archived' => $pedagogicalResource->isArchived(),
            ],
        ] + $this->formProps($user));
    }

    public function update(Request $request, PedagogicalResource $pedagogicalResource): RedirectResponse
    {
        $user = $this->user($request);
        Gate::forUser($user)->authorize('update', $pedagogicalResource);
        $this->refuseDuringImpersonation($request);
        $data = $this->validated($request);

        $fields = DB::transaction(function () use ($pedagogicalResource, $data): array {
            $pedagogicalResource->forceFill([
                'kind' => $data['kind'],
                'title' => $data['title'],
                'description' => $data['description'],
                'url' => $data['url'],
                'source' => $data['source'],
                'licence_note' => $data['licence_note'],
            ]);
            $fields = array_keys($pedagogicalResource->getDirty());
            $pedagogicalResource->save();

            if ($this->syncTags($pedagogicalResource, $data['tags'])) {
                $fields[] = 'tags';
            }

            return $fields;
        });

        if ($fields !== []) {
            $this->audit->record('pedagogical_resource.updated', $pedagogicalResource, $user, __('Recurso da biblioteca alterado.'), ['fields' => $fields]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Recurso guardado.']);

        return redirect()->route('accompaniment.resources.index');
    }

    public function archive(Request $request, PedagogicalResource $pedagogicalResource): RedirectResponse
    {
        $user = $this->user($request);
        Gate::forUser($user)->authorize('update', $pedagogicalResource);
        $this->refuseDuringImpersonation($request);

        if (! $pedagogicalResource->isArchived()) {
            // Arquivar também deixa de partilhar: um recurso arquivado não se oferece a ninguém.
            $pedagogicalResource->forceFill(['archived_at' => now(), 'shared_at' => null])->save();
            $this->audit->record('pedagogical_resource.archived', $pedagogicalResource, $user, __('Recurso da biblioteca arquivado.'));
        }

        return back()->with('success', __('Recurso arquivado: os objetivos e as sessões que o referem continuam a mostrá-lo.'));
    }

    public function restore(Request $request, PedagogicalResource $pedagogicalResource): RedirectResponse
    {
        $user = $this->user($request);
        Gate::forUser($user)->authorize('update', $pedagogicalResource);
        $this->refuseDuringImpersonation($request);

        if ($pedagogicalResource->isArchived()) {
            $pedagogicalResource->forceFill(['archived_at' => null])->save();
            $this->audit->record('pedagogical_resource.restored', $pedagogicalResource, $user, __('Recurso da biblioteca reativado.'));
        }

        return back()->with('success', __('Recurso reativado (continua privado).'));
    }

    /**
     * Partilhar com a escola, ou deixar de partilhar — um gesto expresso do dono, por recurso, só
     * numa instituição. Deixar de partilhar não retira as referências que colegas já fizeram: essas
     * continuam a mostrar o título, o tipo e a ligação a quem lê o objetivo (partilha contextual).
     */
    public function share(Request $request, PedagogicalResource $pedagogicalResource): RedirectResponse
    {
        $user = $this->user($request);
        Gate::forUser($user)->authorize('update', $pedagogicalResource);
        $this->refuseDuringImpersonation($request);

        $data = $request->validate(['shared' => ['required', 'boolean']]);
        $shared = (bool) $data['shared'];

        if ($shared && ! $this->isInstitution()) {
            throw ValidationException::withMessages(['shared' => __('Numa conta pessoal não há com quem partilhar.')]);
        }

        if ($shared && $pedagogicalResource->isArchived()) {
            throw ValidationException::withMessages(['shared' => __('Reative o recurso antes de o partilhar.')]);
        }

        if ($shared !== $pedagogicalResource->isShared()) {
            $pedagogicalResource->forceFill(['shared_at' => $shared ? now() : null])->save();
            $this->audit->record(
                $shared ? 'pedagogical_resource.shared' : 'pedagogical_resource.unshared',
                $pedagogicalResource,
                $user,
                $shared ? __('Recurso partilhado com a organização.') : __('Recurso deixou de ser partilhado.'),
            );
        }

        return back()->with('success', $shared ? __('Recurso partilhado com a escola.') : __('Recurso deixou de ser partilhado.'));
    }

    /**
     * Favorito — também num recurso partilhado por um colega. Sem auditoria: é uma preferência de
     * apresentação de uma pessoa.
     */
    public function favourite(Request $request, PedagogicalResource $pedagogicalResource): RedirectResponse|JsonResponse
    {
        $user = $this->user($request);
        Gate::forUser($user)->authorize('use', $pedagogicalResource);
        $this->refuseDuringImpersonation($request);

        $data = $request->validate(['favourite' => ['required', 'boolean']]);

        $query = PedagogicalResourceFavourite::query()
            ->where('user_id', $user->getKey())
            ->where('pedagogical_resource_id', $pedagogicalResource->getKey());

        if ((bool) $data['favourite']) {
            if (! $query->exists()) {
                $favourite = new PedagogicalResourceFavourite;
                $favourite->forceFill([
                    'user_id' => $user->getKey(),
                    'pedagogical_resource_id' => $pedagogicalResource->getKey(),
                ])->save();
            }
        } else {
            $query->delete();
        }

        if ($request->expectsJson() && ! $request->hasHeader('X-Inertia')) {
            return response()->json(['favourite' => (bool) $data['favourite']]);
        }

        return back();
    }

    /**
     * @return array{kind: string, title: string, description: string|null, url: string|null, source: string|null, licence_note: string|null, tags: list<array{facet: string, value: string}>}
     */
    private function validated(Request $request): array
    {
        $textList = ['nullable', 'array', 'max:'.PedagogicalResourceFacet::PER_FACET_MAX];
        $textItem = ['nullable', 'string', 'max:'.PedagogicalResourceFacet::VALUE_MAX];

        $data = $request->validate([
            'kind' => ['required', 'string', Rule::enum(PedagogicalResourceKind::class)],
            'title' => ['required', 'string', 'max:'.PedagogicalResource::TITLE_MAX],
            'description' => ['nullable', 'string', 'max:'.PedagogicalResource::DESCRIPTION_MAX],
            'url' => ['nullable', 'string', 'max:'.PedagogicalResource::URL_MAX, 'url:http,https'],
            'source' => ['nullable', 'string', 'max:'.PedagogicalResource::SOURCE_MAX],
            'licence_note' => ['nullable', 'string', 'max:'.PedagogicalResource::LICENCE_MAX],
            'areas' => ['nullable', 'array', 'max:'.count(GoalArea::cases())],
            'areas.*' => ['string', Rule::enum(GoalArea::class)],
            'needs' => $textList,
            'needs.*' => $textItem,
            'competences' => $textList,
            'competences.*' => $textItem,
            'objectives' => $textList,
            'objectives.*' => $textItem,
            'tags' => $textList,
            'tags.*' => $textItem,
        ], [
            'url.url' => __('A ligação tem de começar por http:// ou https://.'),
        ], [
            'kind' => 'tipo',
            'title' => 'título',
            'description' => 'descrição',
            'url' => 'ligação',
            'source' => 'fonte ou autoria',
            'licence_note' => 'nota de licença',
            'areas' => 'áreas',
            'needs' => 'necessidades pedagógicas',
            'competences' => 'competências',
            'objectives' => 'objetivos',
            'tags' => 'etiquetas',
        ]);

        $title = $this->clean($data['title']);

        if ($title === null) {
            throw ValidationException::withMessages(['title' => __('Escreva o título do recurso.')]);
        }

        $url = $this->clean($data['url'] ?? null);

        // A regra `url:http,https` aceita, e aqui confirma-se: só ligações web, com servidor — nunca
        // `javascript:`, `data:` nem `file:`.
        if ($url !== null) {
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

            if (! in_array($scheme, ['http', 'https'], true) || (string) parse_url($url, PHP_URL_HOST) === '') {
                throw ValidationException::withMessages(['url' => __('A ligação tem de começar por http:// ou https://.')]);
            }
        }

        $tags = [];

        foreach ((array) ($data['areas'] ?? []) as $area) {
            $tags[PedagogicalResourceFacet::Area->value.':'.$area] = ['facet' => PedagogicalResourceFacet::Area->value, 'value' => (string) $area];
        }

        foreach (['needs' => PedagogicalResourceFacet::Need, 'competences' => PedagogicalResourceFacet::Competence, 'objectives' => PedagogicalResourceFacet::Objective, 'tags' => PedagogicalResourceFacet::Free] as $field => $facet) {
            foreach ((array) ($data[$field] ?? []) as $value) {
                $clean = $this->clean(is_string($value) ? $value : null);

                if ($clean !== null) {
                    // Sem repetições, sem diferença de maiúsculas: a primeira forma escrita fica.
                    $tags[$facet->value.':'.mb_strtolower($clean)] ??= ['facet' => $facet->value, 'value' => $clean];
                }
            }
        }

        return [
            'kind' => (string) $data['kind'],
            'title' => $title,
            'description' => $this->cleanMultiline($data['description'] ?? null),
            'url' => $url,
            'source' => $this->clean($data['source'] ?? null),
            'licence_note' => $this->clean($data['licence_note'] ?? null),
            'tags' => array_values($tags),
        ];
    }

    /**
     * Substitui as etiquetas do recurso. Devolve se mudaram.
     *
     * @param  list<array{facet: string, value: string}>  $tags
     */
    private function syncTags(PedagogicalResource $resource, array $tags): bool
    {
        $current = $resource->tags()->get()
            ->map(fn (PedagogicalResourceTag $tag): string => $tag->facet->value.':'.$tag->value)
            ->sort()->values()->all();
        $wanted = collect($tags)->map(fn (array $tag): string => $tag['facet'].':'.$tag['value'])->sort()->values()->all();

        if ($current === $wanted) {
            return false;
        }

        $resource->tags()->delete();

        foreach ($tags as $tag) {
            $row = new PedagogicalResourceTag;
            $row->forceFill([
                'pedagogical_resource_id' => $resource->getKey(),
                'facet' => $tag['facet'],
                'value' => $tag['value'],
            ])->save();
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function tagValues(PedagogicalResource $resource, PedagogicalResourceFacet $facet): array
    {
        return array_values($resource->tags
            ->filter(fn (PedagogicalResourceTag $tag): bool => $tag->facet === $facet)
            ->map(fn (PedagogicalResourceTag $tag): string => $tag->value)
            ->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function formProps(User $user): array
    {
        return [
            'options' => [
                'kinds' => PedagogicalResourceKind::options(),
                'areas' => GoalArea::options(),
                'needSuggestions' => $this->library->needSuggestions(),
            ],
            'limits' => [
                'title' => PedagogicalResource::TITLE_MAX,
                'description' => PedagogicalResource::DESCRIPTION_MAX,
                'url' => PedagogicalResource::URL_MAX,
                'source' => PedagogicalResource::SOURCE_MAX,
                'licence' => PedagogicalResource::LICENCE_MAX,
                'tag' => PedagogicalResourceFacet::VALUE_MAX,
                'perFacet' => PedagogicalResourceFacet::PER_FACET_MAX,
            ],
            'canShare' => $this->isInstitution(),
            'area' => $this->area($user),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pageProps(User $user): array
    {
        return [
            'options' => [
                'kinds' => PedagogicalResourceKind::options(),
                'areas' => GoalArea::options(),
            ],
            'canShare' => $this->isInstitution(),
            'area' => $this->area($user),
        ];
    }

    /**
     * @return array{q: string, kind: string|null, area: string|null, tag: string|null, favourites: bool}
     */
    private function filters(Request $request): array
    {
        $kind = PedagogicalResourceKind::tryFrom((string) $request->query('tipo', ''));
        $area = GoalArea::tryFrom((string) $request->query('area', ''));
        $tag = $this->library->parseTag($request->query('etiqueta'));

        return [
            'q' => mb_substr(trim((string) $request->query('q', '')), 0, 100),
            'kind' => $kind?->value,
            'area' => $area?->value,
            'tag' => $tag === null ? null : $tag[0]->value.':'.$tag[1],
            'favourites' => $request->boolean('favoritos'),
        ];
    }

    private function clean(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $clean = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return $clean === '' ? null : $clean;
    }

    private function cleanMultiline(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $clean = trim(str_replace("\r\n", "\n", $value));

        return $clean === '' ? null : $clean;
    }

    private function isInstitution(): bool
    {
        return ! $this->currentOrganization->get()->isPersonal();
    }

    /**
     * @return array{organization: bool}
     */
    private function area(User $user): array
    {
        return ['organization' => Gate::forUser($user)->allows('viewOrganizationAssignments', [Accompaniment::class, $this->currentOrganization->get()])];
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
