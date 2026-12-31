<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\DescriptorDimension;
use App\Models\ReportLibraryEntry;
use App\Models\User;
use App\Services\Assessment\Descriptors\DescriptorTextGuard;
use App\Services\Audit\AuditLog;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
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
 * A BIBLIOTECA PESSOAL DE DESCRITORES (P8.2, D2): consolidadas, dificuldades e orientações, que o
 * professor escreve uma vez e escolhe depois, com um toque, onde escreve a observação de um aluno
 * num elemento de avaliação (`descriptors.picker`, lido pelo editor partilhado pela grelha e pelo
 * separador «Comentários»).
 *
 * Transversal: não está presa a uma turma nem a uma disciplina. Vive na biblioteca pedagógica que já
 * existe (`report_library_entries`, §16), com dono. Nunca leva dados de alunos: o texto é recusado
 * se tiver o nome de um aluno das turmas do autor (DescriptorTextGuard), e a interface di-lo.
 *
 * HISTÓRICO PRESERVADO. Escolher um descritor COPIA o texto para a observação; alterar ou arquivar
 * o descritor depois não muda nenhuma observação onde já foi usado. Arquivar nunca apaga.
 *
 * PARTILHA, sem dados de alunos: numa instituição, o dono pode partilhar um descritor com a escola
 * (só leitura para os colegas, que o podem escolher). Numa conta pessoal não há com quem partilhar.
 *
 * Numa sessão de suporte técnico, nenhuma escrita (RefusesDuringImpersonation); a leitura do
 * seletor continua, porque não tem dados de alunos.
 */
class DescriptorLibraryController extends Controller
{
    use RefusesDuringImpersonation;

    /** Quantos descritores de cada tipo o seletor mostra de uma vez; os restantes, pela pesquisa. */
    public const PICKER_PER_DIMENSION = 200;

    public function __construct(
        protected AuditLog $audit,
        protected CurrentOrganization $currentOrganization,
        protected DescriptorTextGuard $guard,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->user($request);

        $mine = ReportLibraryEntry::query()
            ->descriptorsVisibleTo($user)
            ->where('user_id', $user->getKey())
            ->orderBy('label')
            ->get();

        $shared = $this->isInstitution()
            ? ReportLibraryEntry::query()
                ->descriptorsVisibleTo($user)
                ->where('user_id', '!=', $user->getKey())
                ->notArchived()
                ->with('owner:id,name')
                ->orderBy('label')
                ->get()
            : collect();

        return Inertia::render('descriptors/Index', [
            'descriptors' => $mine->map(fn (ReportLibraryEntry $entry): array => [
                'ulid' => $entry->ulid,
                'dimension' => $entry->kind,
                'text' => $entry->label,
                'shared' => $entry->isShared(),
                'archived' => $entry->isArchived(),
            ])->values()->all(),
            'sharedByColleagues' => $shared->map(fn (ReportLibraryEntry $entry): array => [
                'ulid' => $entry->ulid,
                'dimension' => $entry->kind,
                'text' => $entry->label,
                'author' => $entry->owner?->name,
            ])->values()->all(),
            'dimensions' => DescriptorDimension::options(),
            'canShare' => $this->isInstitution(),
            'max' => ReportLibraryEntry::DESCRIPTORS_PERSONAL_MAX,
            'textMax' => ReportLibraryEntry::DESCRIPTOR_TEXT_MAX,
        ]);
    }

    /**
     * O que o seletor rápido oferece: os descritores ativos que a pessoa pode escolher (os seus e os
     * partilhados por colegas da escola). Só texto pedagógico; nada de alunos. Lido a pedido, quando
     * o professor abre o seletor, e nunca em cache partilhada.
     */
    public function picker(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $search = is_string($request->query('q')) ? trim((string) $request->query('q')) : '';

        $entries = ReportLibraryEntry::query()
            ->descriptorsVisibleTo($user)
            ->notArchived()
            ->when($search !== '', fn ($query) => $this->searching($query, $search))
            ->orderBy('label')
            ->get()
            ->sortBy(fn (ReportLibraryEntry $entry): int => $entry->isOwnedBy($user) ? 0 : 1)
            ->values();

        // No máximo PICKER_PER_DIMENSION por tipo (os do próprio primeiro); o resto encontra-se pela pesquisa.
        $byDimension = $entries->groupBy('kind');
        $offered = $byDimension->flatMap(fn ($group) => $group->take(self::PICKER_PER_DIMENSION))->values();

        return response()
            ->json([
                'descriptors' => $offered->map(fn (ReportLibraryEntry $entry): array => [
                    'ulid' => $entry->ulid,
                    'dimension' => $entry->kind,
                    'text' => $entry->label,
                    'mine' => $entry->isOwnedBy($user),
                ])->all(),
                'truncated' => $byDimension->contains(fn ($group): bool => $group->count() > self::PICKER_PER_DIMENSION),
                'per_dimension' => self::PICKER_PER_DIMENSION,
                'dimensions' => DescriptorDimension::options(),
                'manage_url' => route('descriptors.index'),
            ])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * A pesquisa do seletor. Em MySQL compara o texto com a collation da aplicação
     * (`utf8mb4_unicode_ci`: sem maiúsculas nem acentos, «fracoes» encontra «Frações»); a chave do
     * índice único é binária e não serve para isto. Noutros motores, pela chave normalizada.
     *
     * @param  Builder<ReportLibraryEntry>  $query
     */
    private function searching($query, string $search): void
    {
        $needle = '%'.addcslashes(ReportLibraryEntry::descriptorKey($search), '%_\\').'%';

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $query->whereRaw('report_library_entries.label COLLATE utf8mb4_unicode_ci LIKE ?', [$needle]);

            return;
        }

        $query->where('descriptor_key', 'like', $needle);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $user = $this->user($request);
        $this->refuseDuringImpersonation($request);

        $data = $this->validated($request);

        [$entry, $message] = $this->serialised($user, function () use ($user, $data): array {
            $twin = $this->twin($user, $data['dimension'], $data['text']);

            if ($twin !== null && ! $twin->isArchived()) {
                throw ValidationException::withMessages(['text' => __('Este descritor já está na biblioteca.')]);
            }

            $this->refuseOverLimit($user);

            // O mesmo texto, no mesmo tipo, já está arquivado: reativa-se esse, em vez de nascer um par.
            if ($twin !== null) {
                $twin->forceFill(['archived_at' => null])->save();
                $this->audit->record('descriptor.restored', $twin, $user, __('Descritor da biblioteca reativado.'));

                return [$twin, __('Este descritor estava arquivado: foi reativado.')];
            }

            $entry = new ReportLibraryEntry;
            $entry->forceFill([
                'organization_id' => $this->currentOrganization->id(),
                'user_id' => $user->getKey(),
                'created_by' => $user->getKey(),
                'kind' => $data['dimension'],
                'label' => $data['text'],
                'active' => true,
            ])->save();

            $this->audit->record('descriptor.created', $entry, $user, __('Descritor acrescentado à biblioteca.'), ['dimension' => $entry->kind]);

            return [$entry, __('Descritor guardado.')];
        });

        if ($request->wantsJson()) {
            return response()->json(['descriptor' => [
                'ulid' => $entry->ulid,
                'dimension' => $entry->kind,
                'text' => $entry->label,
                'mine' => true,
            ]], 201);
        }

        return $this->done($message);
    }

    public function update(Request $request, ReportLibraryEntry $descriptor): RedirectResponse
    {
        $user = $this->user($request);
        $this->refuseDuringImpersonation($request);
        Gate::forUser($user)->authorize('updateDescriptor', $descriptor);

        $data = $this->validated($request);

        if ($data['text'] !== $descriptor->label || $data['dimension'] !== $descriptor->kind) {
            $this->serialised($user, function () use ($user, $data, $descriptor): void {
                $twin = $this->twin($user, $data['dimension'], $data['text'], $descriptor);

                if ($twin !== null) {
                    throw ValidationException::withMessages(['text' => $twin->isArchived()
                        ? __('Este descritor já está na biblioteca, arquivado: reative-o em «Arquivados».')
                        : __('Este descritor já está na biblioteca.')]);
                }

                $descriptor->forceFill(['kind' => $data['dimension'], 'label' => $data['text']])->save();
                $this->audit->record('descriptor.updated', $descriptor, $user, __('Descritor da biblioteca alterado.'), ['dimension' => $descriptor->kind]);
            });
        }

        return $this->done(__('Descritor guardado. As observações onde já foi usado ficam como estavam.'));
    }

    public function archive(Request $request, ReportLibraryEntry $descriptor): RedirectResponse
    {
        $user = $this->user($request);
        $this->refuseDuringImpersonation($request);
        Gate::forUser($user)->authorize('updateDescriptor', $descriptor);

        if (! $descriptor->isArchived()) {
            // Arquivar também deixa de partilhar: um descritor arquivado não se oferece a ninguém.
            $descriptor->forceFill(['archived_at' => now(), 'shared_at' => null])->save();
            $this->audit->record('descriptor.archived', $descriptor, $user, __('Descritor da biblioteca arquivado.'));
        }

        return $this->done(__('Descritor arquivado: deixa de aparecer no seletor, e as observações onde já foi usado ficam como estavam.'));
    }

    public function restore(Request $request, ReportLibraryEntry $descriptor): RedirectResponse
    {
        $user = $this->user($request);
        $this->refuseDuringImpersonation($request);
        Gate::forUser($user)->authorize('updateDescriptor', $descriptor);

        if ($descriptor->isArchived()) {
            $this->serialised($user, function () use ($user, $descriptor): void {
                $this->refuseOverLimit($user, 'restore');
                $descriptor->forceFill(['archived_at' => null])->save();
                $this->audit->record('descriptor.restored', $descriptor, $user, __('Descritor da biblioteca reativado.'));
            });
        }

        return $this->done(__('Descritor reativado (continua privado).'));
    }

    /**
     * Partilhar com a escola, ou deixar de partilhar — um gesto expresso do dono, por descritor, só
     * numa instituição. O texto volta a ser verificado contra os nomes dos alunos antes de sair, e
     * aqui não há confirmação: qualquer coincidência recusa.
     */
    public function share(Request $request, ReportLibraryEntry $descriptor): RedirectResponse
    {
        $user = $this->user($request);
        $this->refuseDuringImpersonation($request);
        Gate::forUser($user)->authorize('updateDescriptor', $descriptor);

        $data = $request->validate(['shared' => ['required', 'boolean']]);
        $shared = (bool) $data['shared'];

        if ($shared && ! $this->isInstitution()) {
            throw ValidationException::withMessages(['shared' => __('Numa conta pessoal não há com quem partilhar.')]);
        }

        if ($shared && $descriptor->isArchived()) {
            throw ValidationException::withMessages(['shared' => __('Reative o descritor antes de o partilhar.')]);
        }

        $match = $shared ? $this->guard->inspect($descriptor->label, $user) : null;

        if ($match !== null) {
            throw ValidationException::withMessages(['shared' => trans_choice(
                '{1} O texto tem :words, que coincide com o nome de um aluno: altere-o antes de o partilhar.|[2,*] O texto tem :words, que coincidem com nomes de alunos: altere-o antes de o partilhar.',
                count($match->words),
                ['words' => $match->quoted()],
            )]);
        }

        if ($shared !== $descriptor->isShared()) {
            $descriptor->forceFill(['shared_at' => $shared ? now() : null])->save();
            $this->audit->record(
                $shared ? 'descriptor.shared' : 'descriptor.unshared',
                $descriptor,
                $user,
                $shared ? __('Descritor partilhado com a organização.') : __('Descritor deixou de ser partilhado.'),
            );
        }

        return $this->done($shared ? __('Descritor partilhado com a escola.') : __('Descritor deixou de ser partilhado.'));
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    /**
     * Uma escrita da biblioteca de UMA pessoa de cada vez: a contagem dos 500 e a procura do
     * repetido correm debaixo do bloqueio da linha do utilizador (MySQL), e o índice único apanha o
     * que ainda assim escapar (dois pedidos em SQLite, por exemplo) com a mesma mensagem.
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function serialised(User $user, callable $write): mixed
    {
        try {
            return DB::transaction(function () use ($user, $write): mixed {
                User::query()->whereKey($user->getKey())->lockForUpdate()->first();

                return $write();
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['text' => __('Este descritor já está na biblioteca.')]);
        }
    }

    /**
     * O máximo conta os descritores ATIVOS (os que o seletor oferece); arquivar liberta lugar.
     */
    private function refuseOverLimit(User $user, string $field = 'text'): void
    {
        $count = ReportLibraryEntry::query()
            ->whereIn('kind', DescriptorDimension::kinds())
            ->where('user_id', $user->getKey())
            ->notArchived()
            ->count();

        if ($count >= ReportLibraryEntry::DESCRIPTORS_PERSONAL_MAX) {
            throw ValidationException::withMessages([$field => __('A biblioteca já tem :max descritores ativos: arquive um dos que já não usa.', ['max' => ReportLibraryEntry::DESCRIPTORS_PERSONAL_MAX])]);
        }
    }

    /**
     * O descritor desta pessoa com o mesmo tipo e o mesmo texto normalizado (ativo ou arquivado).
     */
    private function twin(User $user, string $dimension, string $text, ?ReportLibraryEntry $except = null): ?ReportLibraryEntry
    {
        return ReportLibraryEntry::query()
            ->where('user_id', $user->getKey())
            ->where('kind', $dimension)
            ->where('descriptor_key', ReportLibraryEntry::descriptorKey($text))
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except->getKey()))
            ->first();
    }

    /**
     * @return array{dimension: string, text: string}
     */
    private function validated(Request $request): array
    {
        $request->merge(['text' => $this->clean($request->input('text'))]);

        $data = $request->validate([
            'dimension' => ['required', 'string', Rule::in(DescriptorDimension::kinds())],
            'text' => ['required', 'string', 'max:'.ReportLibraryEntry::DESCRIPTOR_TEXT_MAX],
            'confirm' => ['sometimes', 'boolean'],
        ], [
            'dimension.required' => __('Escolha se é uma aprendizagem consolidada, uma dificuldade ou uma orientação.'),
            'dimension.in' => __('Escolha se é uma aprendizagem consolidada, uma dificuldade ou uma orientação.'),
            'text.required' => __('Escreva o texto do descritor.'),
            'text.max' => __('O descritor tem no máximo :max caracteres.', ['max' => ReportLibraryEntry::DESCRIPTOR_TEXT_MAX]),
        ]);

        $match = $this->guard->inspect((string) $data['text'], $this->user($request));

        if ($match !== null && $match->strong) {
            throw ValidationException::withMessages(['text' => trans_choice(
                '{1} O texto tem :words, que é o nome de um aluno. Um descritor serve para vários alunos: escreva-o sem nomes nem dados de alunos.|[2,*] O texto tem :words, que são nomes de alunos. Um descritor serve para vários alunos: escreva-o sem nomes nem dados de alunos.',
                count($match->words),
                ['words' => $match->quoted()],
            )]);
        }

        // Provavelmente uma palavra comum («clara»): pede-se confirmação expressa, a nomear todas.
        if ($match !== null && ! $request->boolean('confirm')) {
            throw ValidationException::withMessages(['confirm' => trans_choice(
                '{1} A palavra :words coincide com o nome de um aluno. Se não se refere a um aluno, confirme.|[2,*] As palavras :words coincidem com nomes de alunos. Se não se referem a alunos, confirme.',
                count($match->words),
                ['words' => $match->quoted()],
            )]);
        }

        return ['dimension' => (string) $data['dimension'], 'text' => (string) $data['text']];
    }

    private function clean(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = \Normalizer::normalize($value, \Normalizer::FORM_C);
        $clean = trim(preg_replace('/\s+/u', ' ', is_string($normalized) ? $normalized : $value) ?? '');

        return $clean === '' ? null : $clean;
    }

    private function isInstitution(): bool
    {
        return ! $this->currentOrganization->get()->isPersonal();
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
