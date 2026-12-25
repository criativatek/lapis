<?php

namespace App\Services\Accompaniment;

use App\Models\Accompaniment;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentNotebookContext;
use App\Models\StudentNotebookEntry;
use App\Models\StudentNotebookEntryKind;
use App\Models\StudentNotebookScope;
use App\Models\User;
use App\Support\Accompaniment\StudentAccess;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * O LEITOR ÚNICO da CADERNETA PEDAGÓGICA do aluno (docs/domain-model.md §10.22;
 * StudentReadingTable::NOTEBOOK_*): que registos lê quem pede, e com que contextos pode
 * escrever. Toda a leitura da caderneta passa por `visible()` — nunca há uma consulta à
 * caderneta sem o filtro do âmbito.
 *
 * QUEM LÊ O QUÊ, avaliado contra a relação ATUAL de quem lê (StudentAccess, sem cache):
 *  - o autor lê sempre os seus registos (também depois de deixar de trabalhar com o aluno);
 *  - `accompaniment` — quem acompanha HOJE o aluno;
 *  - `student_teachers` — quem tem HOJE uma relação com o aluno (StudentAccess::writesStudentNotebook:
 *    leciona uma turma atual dele sem ser observador, ou acompanha-o hoje);
 *  - `private` — mais ninguém.
 * Quem não escreve hoje nem tem registos seus não abre a caderneta (404).
 *
 * Nada daqui entra em pesquisas, emails, notificações, títulos de página nem em contexto de
 * IA (AccompanimentAiExclusionTest).
 */
final class StudentNotebookReader
{
    public const SUMMARY_SIZE = 3;

    public function __construct(
        private readonly StudentAccess $access,
        private readonly CurrentOrganization $currentOrganization,
    ) {}

    /**
     * Abre a caderneta: quem escreve hoje, ou quem tem nela registos seus (vivos).
     */
    public function mayOpen(User $viewer, Student $student): bool
    {
        return $this->access->writesStudentNotebook($viewer, $student)
            || StudentNotebookEntry::query()
                ->where('student_id', $student->getKey())
                ->where('author_id', $viewer->getKey())
                ->exists();
    }

    /**
     * Os registos que quem pede lê — a ÚNICA porta de leitura.
     *
     * @return Builder<StudentNotebookEntry>
     */
    public function visible(Student $student, User $viewer): Builder
    {
        $writes = $this->access->writesStudentNotebook($viewer, $student);
        $accompanies = $this->access->currentAccompaniment($viewer, $student) !== null;

        $shared = match (true) {
            $accompanies => [StudentNotebookScope::Accompaniment->value, StudentNotebookScope::StudentTeachers->value],
            $writes => [StudentNotebookScope::StudentTeachers->value],
            default => [],
        };

        return StudentNotebookEntry::query()
            ->where('student_id', $student->getKey())
            ->where(fn (Builder $query) => $query
                ->where('author_id', $viewer->getKey())
                ->when($shared !== [], fn (Builder $inner) => $inner->orWhereIn('scope', $shared)));
    }

    /**
     * O âmbito por omissão de quem escreve: o do último registo que criou nesta organização
     * (eliminados incluídos — a escolha conta), ou `private` quando ainda não escreveu nenhum.
     */
    public function defaultScope(User $author): StudentNotebookScope
    {
        $last = StudentNotebookEntry::withTrashed()
            ->where('author_id', $author->getKey())
            ->orderByDesc('id')
            ->value('scope');

        return $last instanceof StudentNotebookScope ? $last : (StudentNotebookScope::tryFrom((string) $last) ?? StudentNotebookScope::Private);
    }

    /**
     * Os contextos em que quem escreve pode registar HOJE: as turmas do aluno que leciona (sem
     * ser observador), o seu acompanhamento vigente e «geral». Vazio para quem não escreve.
     *
     * @return list<array{value: string, label: string}>
     */
    public function contextsFor(User $author, Student $student): array
    {
        if (! $this->access->writesStudentNotebook($author, $student)) {
            return [];
        }

        $contexts = [];

        foreach ($this->currentAccompaniments($author, $student) as $accompaniment) {
            $contexts[] = ['value' => 'accompaniment:'.$accompaniment->ulid, 'label' => $this->accompanimentLabel($accompaniment)];
        }

        foreach ($this->access->classesTaughtTodayAsWriter($author, $student) as $class) {
            $contexts[] = ['value' => 'class:'.$class->ulid, 'label' => $this->classLabel($class)];
        }

        $contexts[] = ['value' => StudentNotebookContext::General->value, 'label' => (string) __('Geral')];

        return $contexts;
    }

    /**
     * Resolve um contexto escolhido no formulário contra os contextos AUTORIZADOS de quem
     * escreve. `null` quando não é um deles.
     *
     * @return array{context: StudentNotebookContext, class_id: int|null, accompaniment_id: int|null}|null
     */
    public function resolveContext(User $author, Student $student, string $token): ?array
    {
        if ($token === StudentNotebookContext::General->value) {
            return ['context' => StudentNotebookContext::General, 'class_id' => null, 'accompaniment_id' => null];
        }

        [$type, $ulid] = array_pad(explode(':', $token, 2), 2, '');

        if ($type === StudentNotebookContext::Accompaniment->value) {
            $accompaniment = $this->currentAccompaniments($author, $student)->firstWhere('ulid', $ulid);

            return $accompaniment === null ? null : ['context' => StudentNotebookContext::Accompaniment, 'class_id' => null, 'accompaniment_id' => (int) $accompaniment->getKey()];
        }

        if ($type === StudentNotebookContext::SchoolClass->value) {
            $class = $this->access->classesTaughtTodayAsWriter($author, $student)->firstWhere('ulid', $ulid);

            return $class === null ? null : ['context' => StudentNotebookContext::SchoolClass, 'class_id' => (int) $class->getKey(), 'accompaniment_id' => null];
        }

        return null;
    }

    /**
     * O valor do contexto de um registo, como o formulário o envia.
     */
    public function contextToken(StudentNotebookEntry $entry): string
    {
        return match ($entry->context) {
            StudentNotebookContext::SchoolClass => 'class:'.($entry->schoolClass->ulid ?? ''),
            StudentNotebookContext::Accompaniment => 'accompaniment:'.($entry->accompaniment->ulid ?? ''),
            StudentNotebookContext::General => StudentNotebookContext::General->value,
        };
    }

    /**
     * O resumo para a ficha do aluno e para a «Evolução do aluno»: os registos mais recentes
     * que quem lê pode ler e quantos são. `null` a quem não abre a caderneta.
     *
     * @return array{count: int, latest: list<array<string, mixed>>, href: string, can_write: bool}|null
     */
    public function summary(Student $student, User $viewer): ?array
    {
        if (! $this->mayOpen($viewer, $student)) {
            return null;
        }

        $latest = $this->ordered($this->visible($student, $viewer))
            ->with($this->relations())
            ->limit(self::SUMMARY_SIZE)
            ->get();

        return [
            'count' => $this->visible($student, $viewer)->count(),
            'latest' => $this->rows($latest, $viewer, false),
            'href' => "/acompanhamento/alunos/{$student->ulid}/caderneta",
            'can_write' => $this->access->writesStudentNotebook($viewer, $student),
        ];
    }

    /**
     * Mais recente primeiro: a data do acontecimento, depois a da escrita.
     *
     * @param  Builder<StudentNotebookEntry>  $query
     * @return Builder<StudentNotebookEntry>
     */
    public function ordered(Builder $query): Builder
    {
        return $query->orderByDesc('occurred_on')->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * @return array<int|string, mixed>
     */
    public function relations(): array
    {
        return [
            'author:id,name',
            'schoolClass' => fn ($query) => $query->select(['id', 'ulid', 'label', 'subject_id'])->with('subject:id,name'),
            'accompaniment:id,ulid,responsibility',
        ];
    }

    /**
     * @param  iterable<StudentNotebookEntry>  $entries
     * @return list<array<string, mixed>>
     */
    public function rows(iterable $entries, User $viewer, bool $writesToday): array
    {
        $rows = [];

        foreach ($entries as $entry) {
            $rows[] = $this->row($entry, $viewer, $writesToday);
        }

        return $rows;
    }

    /**
     * Um registo para quem lê. O texto vai só a quem o lê (quem chama passou por `visible`).
     *
     * @return array<string, mixed>
     */
    public function row(StudentNotebookEntry $entry, User $viewer, bool $writesToday): array
    {
        $own = (int) $entry->author_id === (int) $viewer->getKey();

        return [
            'ulid' => $entry->ulid,
            'kind' => $entry->kind->value,
            'kind_label' => $entry->kind->label(),
            'body' => $entry->body,
            'occurred_on' => $entry->occurred_on->toDateString(),
            'context' => $entry->context->value,
            'context_label' => $this->contextLabel($entry),
            'scope' => $entry->scope->value,
            'scope_label' => $entry->scope->label(),
            'author' => $own ? (string) $viewer->name : (string) ($entry->author->name ?? __('Outro utilizador')),
            'is_own' => $own,
            'edited' => $entry->edited_at !== null,
            // Editar tudo: o autor, enquanto trabalha hoje com o aluno. Estreitar a partilha e
            // eliminar: o autor, sempre.
            'can_edit' => $own && $writesToday,
            'can_narrow' => $own,
            'can_delete' => $own,
            ...($own ? ['context_token' => $this->contextToken($entry), 'lock_version' => $entry->lock_version] : []),
        ];
    }

    /**
     * As opções dos filtros, a partir de TODOS os registos que quem lê pode ler (sem os filtros):
     * os tipos presentes, os autores e os contextos. O valor de um autor é um código opaco,
     * estável e sem o id do utilizador (`authorKey`).
     *
     * @return array{kinds: list<array{value: string, label: string}>, authors: list<array{value: string, label: string}>, contexts: list<array{value: string, label: string}>}
     */
    public function filterOptions(Student $student, User $viewer): array
    {
        $facets = $this->visible($student, $viewer)
            ->select(['author_id', 'kind', 'context', 'class_id'])
            ->distinct()
            ->get();

        $kinds = $facets->map(fn (StudentNotebookEntry $entry): string => $entry->kind->value)->unique();
        $authorIds = $facets->pluck('author_id')->map(fn ($id): int => (int) $id)->unique()->values();
        $names = User::query()->whereIn('id', $authorIds)->pluck('name', 'id');
        $classIds = $facets->pluck('class_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values();
        $classes = $classIds->isEmpty() ? collect() : SchoolClass::query()->whereIn('id', $classIds)->with('subject:id,name')->orderBy('label')->get();

        $authors = array_values($authorIds
            ->map(fn (int $id): array => [
                'value' => $this->authorKey($id),
                'label' => $id === (int) $viewer->getKey() ? (string) $viewer->name : (string) ($names->get($id) ?? __('Outro utilizador')),
                'own' => $id === (int) $viewer->getKey(),
            ])
            ->sortBy(fn (array $author): string => ($author['own'] ? '0' : '1').mb_strtolower($author['label']))
            ->map(fn (array $author): array => ['value' => $author['value'], 'label' => $author['label']])
            ->all());

        $contexts = [];

        if ($facets->contains(fn (StudentNotebookEntry $entry): bool => $entry->context === StudentNotebookContext::Accompaniment)) {
            $contexts[] = ['value' => 'acompanhamento', 'label' => (string) __('Acompanhamento')];
        }

        foreach ($classes as $class) {
            $contexts[] = ['value' => (string) $class->ulid, 'label' => $this->classLabel($class)];
        }

        if ($facets->contains(fn (StudentNotebookEntry $entry): bool => $entry->context === StudentNotebookContext::General)) {
            $contexts[] = ['value' => 'geral', 'label' => (string) __('Geral')];
        }

        return [
            'kinds' => array_values(array_map(
                fn (StudentNotebookEntryKind $kind): array => ['value' => $kind->value, 'label' => $kind->label()],
                array_filter(StudentNotebookEntryKind::cases(), fn (StudentNotebookEntryKind $kind): bool => $kinds->contains($kind->value)),
            )),
            'authors' => $authors,
            'contexts' => $contexts,
        ];
    }

    /**
     * Aplica os filtros da página (tipo, autor e contexto) a uma consulta de `visible()`. Um
     * valor desconhecido não filtra nada de que quem lê não pudesse ler — só não encontra nada.
     *
     * @param  Builder<StudentNotebookEntry>  $query
     * @param  array{tipo?: string|null, autor?: string|null, contexto?: string|null}  $filters
     * @return Builder<StudentNotebookEntry>
     */
    public function applyFilters(Builder $query, array $filters, Student $student, User $viewer): Builder
    {
        $kind = StudentNotebookEntryKind::tryFrom((string) ($filters['tipo'] ?? ''));

        if ($kind !== null) {
            $query->where('kind', $kind->value);
        }

        $authorKey = (string) ($filters['autor'] ?? '');

        if ($authorKey !== '') {
            $authorIds = $this->visible($student, $viewer)->distinct()->pluck('author_id')->map(fn ($id): int => (int) $id);
            $match = $authorIds->first(fn (int $id): bool => hash_equals($this->authorKey($id), $authorKey));
            $query->where('author_id', $match ?? 0);
        }

        $context = (string) ($filters['contexto'] ?? '');

        if ($context === 'geral') {
            $query->where('context', StudentNotebookContext::General->value);
        } elseif ($context === 'acompanhamento') {
            $query->where('context', StudentNotebookContext::Accompaniment->value);
        } elseif ($context !== '') {
            $query->where('context', StudentNotebookContext::SchoolClass->value)
                ->whereIn('class_id', SchoolClass::query()->inSchool()->where('ulid', $context)->select('id'));
        }

        return $query;
    }

    /**
     * Um código opaco por autor, para o filtro: estável, sem o id sequencial do utilizador na
     * barra de endereço.
     */
    public function authorKey(int $userId): string
    {
        return substr(hash_hmac('sha256', 'student-notebook-author:'.$userId, (string) config('app.key')), 0, 16);
    }

    public function contextLabel(StudentNotebookEntry $entry): string
    {
        return match ($entry->context) {
            StudentNotebookContext::SchoolClass => $entry->schoolClass === null ? (string) __('Turma') : $this->classLabel($entry->schoolClass),
            StudentNotebookContext::Accompaniment => $entry->accompaniment === null ? (string) __('Acompanhamento') : $this->accompanimentLabel($entry->accompaniment),
            StudentNotebookContext::General => (string) __('Geral'),
        };
    }

    private function classLabel(SchoolClass $class): string
    {
        $subject = $class->subject->name ?? null;

        return $subject === null ? (string) $class->label : "{$class->label} · {$subject}";
    }

    private function accompanimentLabel(Accompaniment $accompaniment): string
    {
        return (string) __('Acompanhamento').' · '.$accompaniment->responsibilitiesLabel();
    }

    /**
     * @return Collection<int, Accompaniment>
     */
    private function currentAccompaniments(User $user, Student $student): Collection
    {
        return Accompaniment::query()
            ->current()
            ->forProfessional($user)
            ->where('student_id', $student->getKey())
            ->orderBy('id')
            ->get(['id', 'ulid', 'responsibility'])
            ->toBase();
    }

    /**
     * O hoje da organização (as datas dos registos nunca ficam no futuro).
     */
    public function today(): string
    {
        return $this->currentOrganization->get()->today()->toDateString();
    }
}
