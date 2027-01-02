<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Http\Requests\Learnings\LearningRequest;
use App\Models\LearningKind;
use App\Models\LibraryEntryAlias;
use App\Models\ReportLibraryEntry;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A BIBLIOTECA PESSOAL DE APRENDIZAGENS: conteúdos, competências e aprendizagens essenciais que o
 * professor escreve, cada uma com uma identidade estável (o ulid), e associa depois às questões das
 * grelhas (InstrumentLearningLinkController). Vive na biblioteca pedagógica que já existe
 * (`report_library_entries`, §16), com dono, em tipos que nenhum leitor antigo vê.
 *
 * SÓ DO PRÓPRIO: as aprendizagens não se partilham (a partilha na escola, e em que planos, está por
 * decidir). Uma aprendizagem essencial escrita aqui é transcrita pelo professor e apresenta-se como
 * dele: nunca tem referência oficial.
 *
 * NUNCA SE JUNTA POR NOME. Duas aprendizagens com a mesma designação são duas; só se recusa repetir,
 * na mesma pessoa, exatamente o mesmo tipo, designação, disciplina e ano. Alterar a designação não
 * muda o que as associações guardaram do dia em que foram feitas; arquivar nunca apaga e não desfaz
 * associações.
 *
 * Sem dados de alunos; numa sessão de suporte técnico, nenhuma escrita. Atrás da flag
 * `lapis.learnings.enabled` (middleware `learnings`).
 */
class LearningLibraryController extends Controller
{
    use RefusesDuringImpersonation;

    /** Quantas aprendizagens o seletor mostra de uma vez; as restantes, pela pesquisa. */
    public const int PICKER_LIMIT = 300;

    public function __construct(
        protected AuditLog $audit,
        protected CurrentOrganization $currentOrganization,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->user($request);

        $mine = ReportLibraryEntry::query()
            ->learningsVisibleTo($user)
            ->where('user_id', $user->getKey())
            ->with(['subject:id,ulid,name', 'aliases:id,entry_id,text'])
            ->withCount(['links' => fn (Builder $query) => $query->whereNull('removed_at')])
            ->orderBy('label')
            ->get();

        return Inertia::render('learnings/Index', [
            'learnings' => $mine->map(fn (ReportLibraryEntry $entry): array => [
                ...$this->present($entry, $user),
                'body' => $entry->body,
                'archived' => $entry->isArchived(),
                'links_count' => (int) ($entry->links_count ?? 0),
            ])->values()->all(),
            'kinds' => LearningKind::options(),
            'subjects' => $this->subjectsOf($user),
            'max' => ReportLibraryEntry::LEARNINGS_PERSONAL_MAX,
            'labelMax' => ReportLibraryEntry::LEARNING_LABEL_MAX,
            'bodyMax' => ReportLibraryEntry::LEARNING_BODY_MAX,
            'aliasesMax' => LibraryEntryAlias::PER_ENTRY_MAX,
        ]);
    }

    /**
     * O que o seletor da grelha oferece: as aprendizagens ativas que a pessoa pode escolher (as suas e
     * as do sistema). Com `subject`, as dessa disciplina vêm primeiro, depois as sem disciplina. Só
     * texto pedagógico; nada de alunos. Lido a pedido e nunca em cache partilhada.
     */
    public function picker(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $search = is_string($request->query('q')) ? trim((string) $request->query('q')) : '';
        $subjectUlid = is_string($request->query('subject')) ? $request->query('subject') : null;
        $subjectId = $subjectUlid === null ? null : Subject::query()->where('ulid', $subjectUlid)->value('id');

        $query = ReportLibraryEntry::query()
            ->learningsVisibleTo($user)
            ->notArchived()
            ->when($search !== '', fn (Builder $query) => $this->searching($query, $search))
            ->with(['subject:id,ulid,name', 'aliases:id,entry_id,text']);

        $total = (clone $query)->count();
        $entries = $query
            ->when($subjectId !== null, fn (Builder $query) => $query->orderByRaw('CASE WHEN subject_id = ? THEN 0 WHEN subject_id IS NULL THEN 1 ELSE 2 END', [$subjectId]))
            ->orderBy('label')
            ->orderBy('id')
            ->limit(self::PICKER_LIMIT)
            ->get();

        return response()
            ->json([
                'learnings' => $entries->map(fn (ReportLibraryEntry $entry): array => $this->present($entry, $user))->values()->all(),
                'truncated' => $total > self::PICKER_LIMIT,
                'kinds' => LearningKind::options(),
                'manage_url' => route('learnings.index'),
            ])
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(LearningRequest $request): RedirectResponse|JsonResponse
    {
        $user = $this->user($request);
        $this->refuseDuringImpersonation($request);
        $data = $request->learning();
        $subjectId = $this->subjectId($data['subject']);

        $entry = $this->serialised($user, function () use ($user, $data, $subjectId): ReportLibraryEntry {
            $this->refuseRepeated($user, $data, $subjectId);
            $this->refuseOverLimit($user);

            $entry = new ReportLibraryEntry;
            $entry->forceFill([
                'organization_id' => $this->currentOrganization->id(),
                'user_id' => $user->getKey(),
                'created_by' => $user->getKey(),
                'kind' => $data['kind'],
                'label' => $data['label'],
                'body' => $data['body'],
                'subject_id' => $subjectId,
                'grade_level' => $data['grade_level'],
                'active' => true,
            ])->save();

            $this->syncAliases($entry, $data['aliases'], $user);
            $this->audit->record('learning.created', $entry, $user, __('Aprendizagem acrescentada à biblioteca.'), ['kind' => $entry->kind]);

            return $entry;
        });

        if ($request->wantsJson()) {
            return response()->json(['learning' => $this->present($entry->load(['subject:id,ulid,name', 'aliases:id,entry_id,text']), $user)], 201);
        }

        return $this->done(__('Aprendizagem guardada.'));
    }

    public function update(LearningRequest $request, ReportLibraryEntry $learning): RedirectResponse
    {
        $user = $this->user($request);
        $this->refuseDuringImpersonation($request);
        Gate::forUser($user)->authorize('updateLearning', $learning);
        $data = $request->learning();
        $subjectId = $this->subjectId($data['subject']);

        $this->serialised($user, function () use ($user, $data, $subjectId, $learning): void {
            $this->refuseRepeated($user, $data, $subjectId, $learning);

            $learning->forceFill([
                'kind' => $data['kind'],
                'label' => $data['label'],
                'body' => $data['body'],
                'subject_id' => $subjectId,
                'grade_level' => $data['grade_level'],
            ]);
            $changed = $learning->isDirty();
            $learning->save();
            $changed = $this->syncAliases($learning, $data['aliases'], $user) || $changed;

            if ($changed) {
                $this->audit->record('learning.updated', $learning, $user, __('Aprendizagem da biblioteca alterada.'), ['kind' => $learning->kind]);
            }
        });

        return $this->done(__('Aprendizagem guardada. As associações às questões continuam; guardam também a designação do dia em que foram feitas.'));
    }

    public function archive(Request $request, ReportLibraryEntry $learning): RedirectResponse
    {
        $user = $this->user($request);
        $this->refuseDuringImpersonation($request);
        Gate::forUser($user)->authorize('updateLearning', $learning);

        if (! $learning->isArchived()) {
            $learning->forceFill(['archived_at' => now()])->save();
            $this->audit->record('learning.archived', $learning, $user, __('Aprendizagem da biblioteca arquivada.'));
        }

        return $this->done(__('Aprendizagem arquivada: deixa de aparecer no seletor. As questões já associadas continuam associadas.'));
    }

    public function restore(Request $request, ReportLibraryEntry $learning): RedirectResponse
    {
        $user = $this->user($request);
        $this->refuseDuringImpersonation($request);
        Gate::forUser($user)->authorize('updateLearning', $learning);

        if ($learning->isArchived()) {
            $this->serialised($user, function () use ($user, $learning): void {
                $this->refuseOverLimit($user, 'restore');
                $learning->forceFill(['archived_at' => null])->save();
                $this->audit->record('learning.restored', $learning, $user, __('Aprendizagem da biblioteca reativada.'));
            });
        }

        return $this->done(__('Aprendizagem reativada.'));
    }

    /**
     * Uma aprendizagem como o seletor e a biblioteca a mostram.
     *
     * @return array{ulid: string, kind: string, kind_label: string, label: string, aliases: list<string>, subject: array{ulid: string, name: string}|null, grade_level: string|null, mine: bool, system: bool}
     */
    public static function present(ReportLibraryEntry $entry, User $user): array
    {
        $subject = $entry->subject;
        $aliases = $entry->relationLoaded('aliases') ? array_values($entry->aliases->map(fn (LibraryEntryAlias $alias): string => (string) $alias->text)->all()) : [];

        return [
            'ulid' => (string) $entry->ulid,
            'kind' => $entry->kind,
            'kind_label' => $entry->learningKind()?->label() ?? '',
            'label' => $entry->label,
            // Outras designações: o seletor também encontra a aprendizagem por elas.
            'aliases' => $aliases,
            'subject' => $subject instanceof Subject ? ['ulid' => (string) $subject->ulid, 'name' => (string) $subject->name] : null,
            'grade_level' => $entry->grade_level,
            'mine' => $entry->isOwnedBy($user),
            'system' => $entry->isSystem(),
        ];
    }

    /**
     * As disciplinas das turmas onde a pessoa escreve, nesta organização: as que fazem sentido
     * escolher para uma aprendizagem.
     *
     * @return list<array{ulid: string, name: string}>
     */
    private function subjectsOf(User $user): array
    {
        $subjectIds = SchoolClass::query()->writtenBy($user)->inSchool()->distinct()->pluck('subject_id');

        return array_values(Subject::query()
            ->whereIn('id', $subjectIds)
            ->orderBy('name')
            ->get(['ulid', 'name'])
            ->map(fn (Subject $subject): array => ['ulid' => (string) $subject->ulid, 'name' => (string) $subject->name])
            ->all());
    }

    private function subjectId(?string $ulid): ?int
    {
        if ($ulid === null) {
            return null;
        }

        $id = Subject::query()->where('ulid', $ulid)->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * A pesquisa do seletor: na designação e nas outras designações. Em MySQL pela collation da
     * aplicação (sem maiúsculas nem acentos); noutros motores, sem maiúsculas.
     *
     * @param  Builder<ReportLibraryEntry>  $query
     */
    private function searching(Builder $query, string $search): void
    {
        $needle = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
        $mysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
        $label = $mysql ? 'report_library_entries.label COLLATE utf8mb4_unicode_ci LIKE ?' : 'LOWER(report_library_entries.label) LIKE ?';
        $alias = $mysql ? 'library_entry_aliases.text COLLATE utf8mb4_unicode_ci LIKE ?' : 'LOWER(library_entry_aliases.text) LIKE ?';

        $query->where(fn (Builder $matching) => $matching
            ->whereRaw($label, [$needle])
            ->orWhereExists(fn ($aliases) => $aliases->selectRaw('1')
                ->from('library_entry_aliases')
                ->whereColumn('library_entry_aliases.entry_id', 'report_library_entries.id')
                ->whereRaw($alias, [$needle])));
    }

    /**
     * As outras designações passam a ser exatamente as pedidas. Devolve se alguma mudou.
     *
     * @param  list<string>  $aliases
     */
    private function syncAliases(ReportLibraryEntry $entry, array $aliases, User $user): bool
    {
        $current = LibraryEntryAlias::query()->where('entry_id', $entry->getKey())->get();
        $wanted = collect($aliases)->unique(fn (string $alias): string => ReportLibraryEntry::aliasKey($alias))->values();
        $keep = $wanted->map(fn (string $alias): string => ReportLibraryEntry::aliasKey($alias))->all();
        $changed = false;

        foreach ($current as $alias) {
            if (! in_array(ReportLibraryEntry::aliasKey($alias->text), $keep, true)) {
                $alias->delete();
                $changed = true;
            }
        }

        $existing = $current->map(fn (LibraryEntryAlias $alias): string => ReportLibraryEntry::aliasKey($alias->text))->all();

        foreach ($wanted as $text) {
            if (in_array(ReportLibraryEntry::aliasKey($text), $existing, true)) {
                continue;
            }

            (new LibraryEntryAlias)->forceFill([
                'organization_id' => $entry->organization_id,
                'entry_id' => $entry->getKey(),
                'text' => $text,
                'created_by' => $user->getKey(),
            ])->save();
            $changed = true;
        }

        return $changed;
    }

    /**
     * A mesma aprendizagem desta pessoa, tal e qual (tipo, designação, disciplina e ano), ativa ou
     * arquivada. Só para não repetir — nunca para juntar duas que já existem.
     *
     * @param  array{kind: string, label: string, grade_level: string|null}  $data
     */
    private function refuseRepeated(User $user, array $data, ?int $subjectId, ?ReportLibraryEntry $except = null): void
    {
        $key = ReportLibraryEntry::learningKey($data['kind'], $data['label'], $subjectId, $data['grade_level']);

        $twin = ReportLibraryEntry::query()
            ->learningsVisibleTo($user)
            ->where('user_id', $user->getKey())
            ->where('kind', $data['kind'])
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except?->getKey()))
            ->get()
            ->first(fn (ReportLibraryEntry $entry): bool => ReportLibraryEntry::learningKey($entry->kind, $entry->label, $entry->subject_id, $entry->grade_level) === $key);

        if ($twin !== null) {
            throw ValidationException::withMessages(['label' => $twin->isArchived()
                ? __('Esta aprendizagem já está na biblioteca, arquivada: reative-a em «Arquivadas».')
                : __('Esta aprendizagem já está na biblioteca, com a mesma disciplina e o mesmo ano.')]);
        }
    }

    /**
     * O máximo conta as aprendizagens ATIVAS (as que o seletor oferece); arquivar liberta lugar.
     */
    private function refuseOverLimit(User $user, string $field = 'label'): void
    {
        $count = ReportLibraryEntry::query()
            ->whereIn('kind', LearningKind::kinds())
            ->where('user_id', $user->getKey())
            ->whereNotNull('organization_id')
            ->notArchived()
            ->count();

        if ($count >= ReportLibraryEntry::LEARNINGS_PERSONAL_MAX) {
            throw ValidationException::withMessages([$field => __('A biblioteca já tem :max aprendizagens ativas: arquive uma das que já não usa.', ['max' => ReportLibraryEntry::LEARNINGS_PERSONAL_MAX])]);
        }
    }

    /**
     * Uma escrita da biblioteca de UMA pessoa de cada vez: a contagem do máximo e a procura da
     * repetida correm debaixo do bloqueio da linha do utilizador (MySQL).
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function serialised(User $user, callable $write): mixed
    {
        return DB::transaction(function () use ($user, $write): mixed {
            User::query()->whereKey($user->getKey())->lockForUpdate()->first();

            return $write();
        });
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
