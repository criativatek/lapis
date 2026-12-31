<?php

// app/Http/Controllers/RosterImportController.php

namespace App\Http\Controllers;

use App\Domain\Import\EnrollmentSituation;
use App\Domain\Import\PhotoMatch;
use App\Domain\Import\RosterRow;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Classes\StudentAlreadyEnrolled;
use App\Services\Import\MatchRosterToEnrollments;
use App\Services\Import\PhotoFileParser;
use App\Services\Import\RosterFileParseException;
use App\Services\Import\RosterFileParser;
use App\Services\Import\RosterImportPreviewBuilder;
use App\Services\StudentEnrollmentService;
use App\Services\StudentPhotoService;
use App\Services\Students\PossibleStudents;
use App\Support\Help\HelpArticle;
use App\Support\Help\HelpCenter;
use App\Support\Import\RosterImportTempStorage;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Usage\UsageEventType;
use App\Support\Usage\UsageRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Throwable;

class RosterImportController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(
        protected RosterFileParser $rosterParser,
        protected PhotoFileParser $photoParser,
        protected RosterImportPreviewBuilder $previewBuilder,
        protected RosterImportTempStorage $tempStorage,
        protected StudentEnrollmentService $enrollmentService,
        protected StudentPhotoService $photoService,
        protected MatchRosterToEnrollments $matcher,
        protected CurrentOrganization $currentOrganization,
        protected HelpCenter $helpCenter,
        protected AuditLog $audit,
        protected PossibleStudents $possibleStudents,
    ) {}

    /**
     * "Precisa de ajuda?" (A2, Onboarding & Help) — one of the 3 pages the
     * brief names explicitly. Shared by store() and attachPhotos(), which
     * both re-render the SAME roster-imports/Preview page; passing it from
     * only one of them would make the block disappear after the photo step.
     *
     * @return list<array<string, mixed>>
     */
    protected function helpArticles(): array
    {
        return array_values($this->helpCenter->forContext('classes.roster-imports.store')
            ->map(fn (HelpArticle $article): array => $article->toArray())
            ->all());
    }

    /**
     * The per-row validation rules, shared by attachPhotos() and confirm() so
     * the two can never drift into disagreeing about what a row is.
     *
     * NAME AND «SIT.» ARE BOTH NULLABLE, and both used to be `required`.
     *
     * The situation code was the older mistake: a Relação de Turma whose SIT.
     * column is blank sends an empty string, ConvertEmptyStringsToNull turns
     * it into null, and `required` then rejected the whole import — for a
     * file the preview had already explained ("sem situação no ficheiro — o
     * estado da matrícula fica como está"). A rule and a screen were saying
     * opposite things about the same file.
     *
     * The name became nullable when the photo-correction flow arrived: it
     * previews students already on the roll, and a student imported without
     * an identity genuinely has no name yet. Refusing that row would lock the
     * photo correction out of exactly the records that need it most, and
     * filling it with a placeholder would write "(sem identidade)" into
     * somebody's record as though it were their name. So the row travels
     * without one, and confirm() below writes nothing where there is nothing.
     *
     * @return array<string, list<string>>
     */
    protected function rowRules(): array
    {
        return [
            'rows' => ['required', 'array'],
            'rows.*.name' => ['nullable', 'string', 'max:255'],
            'rows.*.class_number' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'rows.*.birth_date' => ['nullable', 'date'],
            'rows.*.situation_code' => ['nullable', 'string', 'max:32'],
            'rows.*.note' => ['nullable', 'string', 'max:255'],
            'rows.*.process_number' => ['nullable', 'string', 'max:64'],
            // Deliberately NOT a path: the client only ever names a photo by
            // its position in the original photo pool (photo_index) and its
            // extension (photo_extension). The server is the only party that
            // ever builds an actual filesystem path, and it does so using
            // $token from the route — never anything the client sends — so
            // there is no client-controlled string that could ever resolve
            // outside this request's own temp folder. The regex on
            // photo_extension is an allowlist (alphanumeric only): it makes a
            // '/' or '..' in that value structurally impossible, not merely
            // unlikely. required_with in both directions means a row must
            // supply both fields together or neither — never just one.
            'rows.*.photo_index' => ['nullable', 'integer', 'min:0', 'required_with:rows.*.photo_extension'],
            'rows.*.photo_extension' => ['nullable', 'string', 'regex:/^[a-zA-Z0-9]+$/', 'max:10', 'required_with:rows.*.photo_index'],
            'rows.*.include' => ['required', 'boolean'],
            // Which enrolment this row updates, when the student is already on
            // the roll. Re-resolved through the class before it is used.
            'rows.*.enrollment_id' => ['nullable', 'integer'],
            // O aluno que já existe e esta linha usa em vez de criar um novo. Revalidado no
            // servidor (PossibleStudents::find) — o ULID que o ecrã devolve não autoriza nada.
            'rows.*.student_ulid' => ['nullable', 'string', 'size:26'],
            // «É um aluno diferente (criar novo)», dito pelo professor. Só conta quando a linha
            // tem duas ou mais fichas candidatas: aí criar um aluno novo exige este «sim» explícito.
            'rows.*.new_student' => ['nullable', 'boolean'],
        ];
    }

    public function store(Request $request, SchoolClass $class): RedirectResponse
    {
        Gate::authorize('manageRoster', $class);

        $data = $request->validate([
            'roster' => ['required', 'file', 'mimes:xls,xlsx'],
        ]);

        try {
            $rosterRows = $this->rosterParser->parse($data['roster']->getRealPath());
        } catch (RosterFileParseException $exception) {
            return back()->withErrors(['roster' => $exception->getMessage()]);
        }

        if ($rosterRows === []) {
            return back()->withErrors(['roster' => 'Não foi possível encontrar nenhum aluno neste ficheiro.']);
        }

        // Photos are no longer part of this step — they are a separate,
        // later phase (attachPhotos() below), reusing the token created
        // here. Every row therefore starts with photo_index/photo_extension
        // null.
        $token = $this->tempStorage->newToken($class->id);

        // WHICH student, recognised HOW, and whether more than one answered —
        // by process number first, by name only when it is not a guess. The
        // whole of that reasoning lives in MatchRosterToEnrollments; this
        // controller only decides that a re-import must ask the question.
        $matcher = $this->matcher->forClass($class);

        // No photos at this step (see the comment above $token) — the
        // preview page always starts with an empty photo pool; attachPhotos()
        // below is the only place that ever populates it.
        // What the record says today, so the preview can show a CHANGE rather
        // than only a destination. Resolved from one query for the whole class,
        // never one per row.
        $currentStates = $class->enrollments()
            ->get(['id', 'status', 'status_reason'])
            ->mapWithKeys(fn (Enrollment $enrollment): array => [
                $enrollment->id => $enrollment->status_reason?->label() ?? $enrollment->status->label(),
            ]);

        $rows = $this->previewBuilder->build(
            $rosterRows,
            [],
            $matcher,
            fn (int $enrollmentId): ?string => $currentStates->get($enrollmentId),
            // Só as linhas que criariam um aluno novo perguntam se ele já existe.
            fn (RosterRow $row): array => $this->possibleStudents->candidates($this->user($request), $row->name, $row->processNumber, $row->birthDate, $class),
        );

        // A revisão vive num endereço GET (show): recarregar a página já não dá 405 (N7).
        $this->tempStorage->storePreview($token, ['rows' => $rows, 'photos' => [], 'flow' => 'roster', 'user_id' => $this->user($request)->id]);

        return to_route('classes.roster-imports.show', ['class' => $class->ulid, 'token' => $token]);
    }

    /**
     * A REVISÃO DA IMPORTAÇÃO, NUM ENDEREÇO QUE SE PODE RECARREGAR (N7, revisão crítica de
     * 25/12/2026). Antes vivia na resposta do POST que carregava o ficheiro: F5 ou abrir o
     * endereço dava 405 e as correções dos nomes perdiam-se. Agora o POST guarda a
     * pré-visualização (cifrada, na pasta temporária do token) e redireciona para aqui.
     *
     * Serve as duas entradas que usam esta página — a lista de alunos e a correção de
     * fotografias (ClassPhotoImportController) — com as mesmas guardas de previewPhoto():
     * a permissão sobre a turma e, enquanto a pasta existir, a prova de que o token é desta
     * turma. Uma pré-visualização
     * que já não existe (confirmada, abandonada, apagada pelo prune) volta à turma com um
     * aviso, nunca a um erro.
     */
    public function show(Request $request, SchoolClass $class, string $token): \Inertia\Response|RedirectResponse
    {
        Gate::authorize('manageRoster', $class);

        // Uma pasta que ainda existe tem de ser desta turma; uma que já não existe (confirmada,
        // abandonada, apagada pelo prune) não diz nada a ninguém e devolve à turma.
        abort_if($this->tempStorage->exists($token) && ! $this->tempStorage->belongsToClass($token, $class->id), 404);

        $preview = $this->tempStorage->exists($token) ? $this->tempStorage->readPreview($token) : null;

        $this->assertOwnsReview($request, $preview);

        if ($preview === null) {
            Inertia::flash('toast', [
                'type' => 'info',
                'message' => __('Esta revisão da importação já não está disponível. Volte a carregar o ficheiro.'),
            ]);

            return to_route('classes.show', $class->ulid);
        }

        return Inertia::render('roster-imports/Preview', [
            'schoolClassUlid' => $class->ulid,
            'token' => $token,
            'rows' => is_array($preview['rows'] ?? null) ? array_values($preview['rows']) : [],
            'photos' => is_array($preview['photos'] ?? null) ? array_values($preview['photos']) : [],
            'flow' => ($preview['flow'] ?? null) === 'photos' ? 'photos' : 'roster',
            'helpArticles' => $this->helpArticles(),
        ]);
    }

    /**
     * Second, separate phase of the import: attaches a Word photo file to an
     * ALREADY-created preview, in place — reusing the roster upload's own
     * $token so both phases' temp files land in the same
     * roster-imports/{token}/ folder (the scheduled prune command and
     * confirm()'s own cleanup keep working unchanged).
     *
     * The row data validated/used here is whatever the CLIENT currently
     * holds — i.e. the teacher's own edits already made on the preview page
     * — never a fresh re-parse of the roster file. Matching therefore runs
     * against the CURRENT names, not the original ones.
     *
     * It is also the way BACK: choosing a different photo file simply posts
     * here again. Photos are staged under the same token, and a row that the
     * new file has nothing to say about keeps whatever it already had — so a
     * second attempt corrects the first instead of starting from zero.
     */
    public function attachPhotos(Request $request, SchoolClass $class, string $token): RedirectResponse
    {
        Gate::authorize('manageRoster', $class);

        // The photo pool is a place on disk; the permission on the class says
        // who may import into it, not whose folder this is. Proven before a
        // single byte is written into it.
        abort_unless($this->tempStorage->belongsToClass($token, $class->id), 404);

        // Juntar fotografias a uma revisão é continuar a de quem a começou.
        $this->assertOwnsReview($request, $this->tempStorage->readPreview($token));

        $validated = $request->validate([
            'photos' => ['required', 'file', 'mimes:doc,docx'],
            ...$this->rowRules(),
        ]);

        try {
            $photoMatches = $this->photoParser->parse($validated['photos']->getRealPath());
        } catch (RosterFileParseException $exception) {
            return back()->withErrors(['photos' => $exception->getMessage()]);
        }

        foreach ($photoMatches as $index => $photo) {
            $this->tempStorage->storePhoto($token, $index, $photo->imageBytes, $photo->extension);
        }

        // $request->validate() only returns the fields it was told to
        // validate, dropping every other key — but the preview page's row
        // shape also carries display-only fields (situation_recognized,
        // duplicate_in_file, already_enrolled, matched_by, current_name…)
        // that were never part of those rules and must still round-trip
        // unchanged. So the raw, as-submitted row is merged with its
        // validated/cast counterpart: validated fields win (sanitized
        // types), everything else survives.
        $rawRows = $request->input('rows', []);
        $rows = [];

        foreach ($rawRows as $index => $rawRow) {
            $rows[] = array_merge($rawRow, $validated['rows'][$index]);
        }

        $rows = $this->previewBuilder->matchPhotosToRows($rows, $photoMatches);

        $this->tempStorage->storePreview($token, [
            'rows' => $rows,
            'photos' => $this->photoPool($photoMatches),
            'flow' => $request->string('flow')->value() === 'photos' ? 'photos' : 'roster',
            'user_id' => $this->user($request)->id,
        ]);

        return to_route('classes.roster-imports.show', ['class' => $class->ulid, 'token' => $token]);
    }

    /**
     * Every parsed photo offered to the preview, whether or not it auto-matched
     * a row by name — and, since PhotoFileParser started returning images from
     * a file exported without captions, whether or not it has a name at all.
     *
     * `named` is what lets the preview say «5 fotos sem nome no ficheiro» out
     * loud instead of leaving the teacher to work out why nothing matched. The
     * names themselves never travel: they are children's names, and the pool
     * is browsed by thumbnail.
     *
     * @param  list<PhotoMatch>  $photoMatches
     * @return list<array{index: int, extension: string, named: bool}>
     */
    protected function photoPool(array $photoMatches): array
    {
        $photos = [];

        foreach ($photoMatches as $index => $photo) {
            $photos[] = [
                'index' => $index,
                'extension' => $photo->extension,
                'named' => trim($photo->name) !== '',
            ];
        }

        return $photos;
    }

    /**
     * DESISTIR DA IMPORTAÇÃO — a saída que faltava.
     *
     * A pré-visualização só sabia confirmar. Quem chegasse aqui com o ficheiro
     * errado tinha um único caminho de volta: o botão «anterior» do browser, um
     * mecanismo do browser e não da aplicação, que reenvia o POST original
     * conforme o que o professor responder à caixa que o próprio browser
     * levanta. Um passo com uma só saída não é um passo, é um beco.
     *
     * NÃO INSCREVE NINGUÉM E NÃO ESCREVE NADA. É o oposto de confirm(): o que
     * faz é apagar — a pasta temporária deste token, com as fotografias que lá
     * estivessem. O PruneRosterImportTempStorage continua a fazer falta (quem
     * fecha o separador nunca passa por aqui), mas quem desiste de propósito
     * deixa de ter fotografias de alunos à espera de um cron.
     *
     * O token nunca chega ao disco sem primeiro se provar desta turma: o
     * `belongsToClass` é a mesma guarda de previewPhoto() e de confirm(), pela
     * mesma razão — a permissão sobre a turma diz quem pode importar para ela,
     * não de quem é uma pasta.
     */
    public function discard(Request $request, SchoolClass $class, string $token): RedirectResponse
    {
        // `discardPending` e não `update`: só apaga a pasta temporária do utilizador, e desistir
        // continua possível numa turma arquivada.
        Gate::authorize('discardPending', $class);

        if ($this->tempStorage->belongsToClass($token, $class->id)) {
            $this->assertOwnsReview($request, $this->tempStorage->readPreview($token));
            $this->tempStorage->delete($token);
        }

        // De volta ao passo de carregamento, não apenas à turma: reabre o
        // diálogo de onde o ficheiro anterior saiu, para que escolher outro
        // seja um clique e não uma caça ao botão. Qual dos dois diálogos
        // depende de por onde se entrou — corrigir fotos e importar a lista
        // são pontos de partida diferentes.
        return $request->string('flow')->value() === 'photos'
            ? to_route('classes.show', ['class' => $class->ulid, 'fotos' => 1])
            : to_route('classes.show', ['class' => $class->ulid, 'importar' => 1]);
    }

    public function previewPhoto(Request $request, SchoolClass $class, string $token, int $index): Response
    {
        Gate::authorize('manageRoster', $class);
        abort_unless($this->tempStorage->belongsToClass($token, $class->id), 404);
        $this->assertOwnsReview($request, $this->tempStorage->readPreview($token));

        $extension = $this->guessExtension($token, $index);

        abort_if($extension === null, 404);

        $bytes = $this->tempStorage->readPhoto($this->tempStorage->path($token)."/{$index}.{$extension}");

        abort_if($bytes === null, 404);

        return response($bytes, 200, ['Content-Type' => "image/{$extension}"]);
    }

    /**
     * A revisão é de quem carregou o ficheiro: os candidatos («este aluno já existe?») e as
     * fotografias dizem respeito ao que essa pessoa trouxe, não a um colega com acesso à mesma
     * turma que tenha o endereço. Vale para todos os endpoints que usam o token; sem
     * pré-visualização guardada não há dono a comparar.
     *
     * @param  array<string, mixed>|null  $preview
     */
    protected function assertOwnsReview(Request $request, ?array $preview): void
    {
        abort_if($preview !== null && ($preview['user_id'] ?? null) !== $this->user($request)->id, 404);
    }

    protected function guessExtension(string $token, int $index): ?string
    {
        foreach (['jpg', 'jpeg', 'png'] as $extension) {
            if (Storage::disk('local')->exists($this->tempStorage->path($token)."/{$index}.{$extension}")) {
                return $extension;
            }
        }

        return null;
    }

    public function confirm(Request $request, SchoolClass $class, string $token, UsageRecorder $usage): RedirectResponse
    {
        // Numa sessão de suporte, a confirmação não cria nem inscreve alunos: a deteção de
        // parecidos não vê os que só existem pela Educação Especial e Inclusão.
        $this->refuseDuringImpersonation($request);

        // Authorization and validation run BEFORE the try/finally below, on
        // purpose: they never touch the temp folder, so a rejected request
        // (wrong permissions, or a row that fails validation — e.g. a name
        // over 255 chars) leaves the teacher's uploaded photos untouched and
        // resubmittable. Only the row-processing loop actually needs the temp
        // photos and must guarantee their cleanup regardless of outcome, so
        // only IT sits inside try/finally.
        Gate::authorize('manageRoster', $class);
        $this->assertOwnsReview($request, $this->tempStorage->readPreview($token));

        $data = $request->validate($this->rowRules());

        // Os alunos que já existem e as linhas escolheram usar — revalidados AQUI, antes de
        // escrever fosse o que fosse, para um pedido recusado deixar a pasta temporária (e as
        // fotografias) como estava.
        $chosen = $this->chosenStudents($this->user($request), $class, $data['rows']);
        $this->assertManyMatchesResolved($this->user($request), $class, $data['rows']);

        // The temp token folder is ALWAYS cleaned up on the way out of this
        // block — whether a row throws partway through the loop, or it
        // completes normally. Rows already enrolled before such a throw are
        // deliberately NOT rolled back (no outer DB::transaction() here):
        // partial success is the accepted behavior, matching the "N
        // inscritos, M ignorados" partial-completion design elsewhere in this
        // flow. Only the temp-folder cleanup is unconditional; the exception
        // itself still propagates so the teacher sees the failure.
        $created = 0;
        $updated = 0;
        $reused = 0;
        $photosWritten = 0;
        // Para a métrica de utilização: linhas existentes em que algo mudou
        // de facto, e linhas que vieram iguais (docs/usage-insights.md).
        $rowsChanged = 0;
        $rowsUnchanged = 0;
        // Os ficheiros não entram na transação: os novos apagam-se se ela reverter, e os que
        // ficam sem dono (uma fotografia substituída) só se apagam depois de ela confirmar.
        $writtenPhotos = [];
        $obsoletePhotos = [];
        $succeeded = false;

        try {
            try {
                DB::transaction(function () use ($request, $class, $token, $usage, $data, $chosen, &$created, &$updated, &$reused, &$photosWritten, &$rowsChanged, &$rowsUnchanged, &$writtenPhotos, &$obsoletePhotos): void {
                    // A organização bloqueada à cabeça serializa importações simultâneas e é o mesmo
                    // bloqueio que a criação de inscrições usa para o limite de alunos ativos.
                    Organization::query()->whereKey($this->currentOrganization->id())->lockForUpdate()->firstOrFail();

                    // CADA INSCRIÇÃO É ESCRITA UMA VEZ SÓ POR PEDIDO.
                    //
                    // A pré-visualização já marca duas linhas com o mesmo destino como
                    // duplicadas e deixa-as de fora, mas isso é apresentação: as
                    // linhas chegam do cliente, e nada impede que duas tragam o mesmo
                    // `enrollment_id` — um separador antigo, uma ambiguidade resolvida
                    // duas vezes para o mesmo aluno, um pedido feito à mão. Sem esta
                    // guarda a segunda linha escreveria por cima da primeira em
                    // silêncio: um nome perdido e uma foto no aluno errado, com um
                    // «2 aluno(s) atualizado(s)» a dizer que correu bem. Quem recusa é
                    // o servidor, como em todo o resto desta aplicação.
                    $alreadyWritten = [];

                    foreach ($data['rows'] as $rowIndex => $row) {
                        if (! $row['include']) {
                            continue;
                        }

                        $name = trim((string) ($row['name'] ?? ''));

                        // An enrolment id from the client is re-resolved THROUGH this
                        // class, never trusted: a forged id belonging to another class
                        // finds nothing and the row is enrolled as new instead.
                        $existing = isset($row['enrollment_id'])
                            ? $class->enrollments()->whereKey((int) $row['enrollment_id'])->first()
                            : null;

                        if ($existing !== null) {
                            if (isset($alreadyWritten[$existing->getKey()])) {
                                continue;
                            }

                            $alreadyWritten[$existing->getKey()] = true;
                        }

                        // Nobody on the roll and nothing to call them. This is the
                        // photo-correction flow's row for a student who never got an
                        // identity, ticked without a name being typed in — there is
                        // no student here to create, and inventing a placeholder name
                        // to satisfy the loop would put it in somebody's record.
                        if ($existing === null && $name === '') {
                            continue;
                        }

                        // READ, not yet written. The bytes go to permanent storage by
                        // two different routes depending on the branch below, and the
                        // old code's shortcut — write first, delete again if the row
                        // turned out to be an update — is exactly how a re-import
                        // ended up unable to correct a photo at all.
                        $photoBytes = null;
                        $photoExtension = null;
                        $photoIndex = $row['photo_index'] ?? null;
                        $requestedExtension = $row['photo_extension'] ?? null;

                        if ($photoIndex !== null && $requestedExtension !== null) {
                            // A permissão sobre a turma não chega para LER a pasta do
                            // token: ele nomeia um sítio no disco, não diz de quem é.
                            // Sem esta ligação, um token de outro professor trazia as
                            // fotografias dos alunos dele para esta turma. A guarda
                            // vive aqui, e não no topo do método, porque confirmar SEM
                            // fotografias nunca toca na pasta — e nesse caso o token
                            // não é mais do que um número por usar.
                            abort_unless($this->tempStorage->belongsToClass($token, $class->id), 404);

                            $photoBytes = $this->tempStorage->readPhoto(
                                $this->tempStorage->path($token)."/{$photoIndex}.{$requestedExtension}"
                            );
                            $photoExtension = $requestedExtension;
                        }

                        if ($existing !== null) {
                            // ALREADY ON THE ROLL. Nothing is created and nothing is
                            // erased: fillFromRoster() fills in what the file knows and
                            // the record does not, and the Student row — with it the
                            // pseudonym_code every result, record, intervention and
                            // piece of evidence hangs off — is never touched (§7).
                            //
                            // THE ROLL IS A SNAPSHOT OF THE CLASS AS IT STANDS, so
                            // a re-import is where «X → MT» actually gets recorded:
                            // filling in a name and skipping the state would leave
                            // a student on a roll the school says they left.
                            $stateBefore = $this->rosterRowSnapshot($usage, $existing);

                            $this->enrollmentService->fillFromRoster($existing, array_filter([
                                'name' => $name,
                                'class_number' => $row['class_number'] ?? null,
                                'birth_date' => $row['birth_date'] ?? null,
                                'import_note' => $row['note'] ?? null,
                                'school_number' => $row['process_number'] ?? null,
                                'situation' => $this->situationFor($row['situation_code'] ?? null),
                            ], fn ($value): bool => $value !== null && $value !== ''));

                            // THE PHOTO IS WRITTEN HERE, and this is the fix.
                            //
                            // This branch used to move the staged photo into permanent
                            // storage and then delete it again, saying in as many words
                            // that an update "is simply not what this path writes". The
                            // consequence was a dead end with no way out: once a class
                            // existed, no re-import could ever correct its photos, and
                            // the only remaining move was to delete the students —
                            // their results with them — and start the year again.
                            //
                            // storeBytes() is the same single writer the manual,
                            // one-student path uses: it points the identity at the new
                            // file and only then removes the one it pointed at before,
                            // so replacing a wrong photo leaves nothing orphaned. The
                            // enrolment, the results and the history are not its
                            // business and it does not touch them (§4, §7).
                            if ($photoBytes !== null && $photoExtension !== null) {
                                $identity = $existing->student?->identity;

                                if ($identity !== null) {
                                    $this->replacePhoto($identity, $photoBytes, $photoExtension, $writtenPhotos, $obsoletePhotos);
                                    $photosWritten++;
                                }
                            }

                            // Depois da foto, porque a fotografia faz parte do estado
                            // comparado (o caminho do ficheiro, nunca o seu conteúdo).
                            $stateAfter = $this->rosterRowSnapshot($usage, $existing);

                            if ($usage->changed($stateBefore, $stateAfter)) {
                                $rowsChanged++;
                            } elseif ($stateBefore !== UsageRecorder::UNAVAILABLE && $stateAfter !== UsageRecorder::UNAVAILABLE) {
                                $rowsUnchanged++;
                            }

                            $updated++;

                            continue;
                        }

                        // UM ALUNO QUE JÁ EXISTE, escolhido pelo professor: inscreve-se, não se cria
                        // outro. A identidade e o pseudónimo ficam como estavam; a lista só completa.
                        if (isset($chosen[$rowIndex])) {
                            $enrollment = $this->enrolChosenStudent($class, $chosen[$rowIndex], $row, $name);

                            if ($photoBytes !== null && $photoExtension !== null) {
                                $identity = $enrollment->student?->identity;

                                if ($identity !== null) {
                                    $this->replacePhoto($identity, $photoBytes, $photoExtension, $writtenPhotos, $obsoletePhotos);
                                    $photosWritten++;
                                }
                            }

                            $rowsChanged++;
                            $reused++;

                            continue;
                        }

                        $photoPath = $photoBytes !== null && $photoExtension !== null
                            ? $this->photoService->putBytes($photoBytes, $photoExtension)
                            : null;

                        if ($photoPath !== null) {
                            $writtenPhotos[] = $photoPath;
                        }

                        try {
                            // An unrecognised «SIT.» enrols the student plainly rather
                            // than guessing at a state — the preview already told the
                            // teacher the code was not understood (§10, §11).
                            $situation = $this->situationFor($row['situation_code'] ?? null);

                            $this->enrollmentService->enrollNew($class, [
                                'name' => $name,
                                'class_number' => $row['class_number'] ?? null,
                                'birth_date' => $row['birth_date'] ?? null,
                                'import_note' => $row['note'] ?? null,
                                'school_number' => $row['process_number'] ?? null,
                                'photo_path' => $photoPath,
                                'status' => $situation['status'] ?? EnrollmentStatus::Active->value,
                                'status_reason' => $situation['status_reason'] ?? null,
                            ]);
                        } catch (Throwable $exception) {
                            // enrollNew() rolls its own transaction back, so nothing in
                            // the database points at the photo we just wrote for this
                            // row. Compensate for it here — the temp folder cleanup
                            // below only covers the staging area, not permanent storage.
                            if ($photoPath !== null) {
                                Storage::disk(StudentPhotoService::DISK)->delete($photoPath);
                            }

                            throw $exception;
                        }

                        if ($photoPath !== null) {
                            $photosWritten++;
                        }

                        $created++;
                    }

                    if ($created > 0 || $updated > 0 || $reused > 0 || $photosWritten > 0) {
                        $this->audit->record(
                            'roster_import.confirmed',
                            $class,
                            $request->user(),
                            "Lista de turma importada — {$class->label}.",
                            [
                                'class_id' => $class->id,
                                'created' => $created,
                                'updated' => $updated,
                                'photos_written' => $photosWritten,
                                // Alunos que já existiam e foram inscritos sem criar outro: só a contagem.
                                ...($reused > 0 ? ['reused' => $reused] : []),
                            ],
                        );
                    }

                });
                $succeeded = true;
            } catch (ValidationException $refusal) {
                $this->discardPhotos($writtenPhotos);

                throw $refusal;
            } catch (Throwable $failure) {
                // TUDO OU NADA: a transação já reverteu as inscrições, os alunos, as alterações e a
                // auditoria; aqui só se apagam os ficheiros novos. O registo técnico leva a classe do
                // erro e nunca a mensagem (pode citar valores), e o professor lê uma frase clara.
                $this->discardPhotos($writtenPhotos);
                Log::error('Importação da lista de turma revertida.', ['class_id' => $class->id, 'exception' => $failure::class]);

                throw ValidationException::withMessages(['rows' => 'A importação não foi concluída e nada foi gravado: nenhum aluno foi criado nem alterado. Tente de novo; se voltar a falhar, contacte o suporte.']);
            }

            // Só depois de a transação confirmar: o que a importação deixou sem dono.
            $this->discardPhotos($obsoletePhotos);

            // Uma ação com N elementos, nunca N ações: alunos criados, linhas
            // existentes em que algo mudou de facto e linhas que vieram
            // iguais. Uma importação só com linhas iguais não é uma ação.
            $usage->action(
                UsageEventType::StudentsImported,
                'roster:'.$token,
                created: $created,
                changed: $rowsChanged,
                unchanged: $rowsUnchanged,
            );

            Inertia::flash('toast', [
                'type' => 'success',
                'message' => $this->outcomeMessage($created, $updated, $photosWritten, $reused),
            ]);

            return to_route('classes.show', $class->ulid);
        } finally {
            // Depois de uma reversão a pasta fica, como numa recusa de validação: o professor
            // pode confirmar outra vez sem voltar a carregar o ficheiro nem as fotografias.
            if ($succeeded) {
                $this->tempStorage->delete($token);
            }
        }
    }

    /**
     * Troca a fotografia de uma identidade SEM apagar a anterior: o ficheiro novo escreve-se já
     * (e apaga-se se a importação reverter) e o antigo só se apaga depois de a transação confirmar.
     *
     * @param  list<string>  $written
     * @param  list<string>  $obsolete
     */
    protected function replacePhoto(StudentIdentity $identity, string $bytes, string $extension, array &$written, array &$obsolete): void
    {
        $path = $this->photoService->putBytes($bytes, $extension);
        $written[] = $path;
        $previous = $identity->photo_path;

        $identity->update(['photo_path' => $path]);

        if ($previous !== null && $previous !== $path) {
            $obsolete[] = $previous;
        }
    }

    /**
     * @param  list<string>  $paths
     */
    protected function discardPhotos(array $paths): void
    {
        foreach ($paths as $path) {
            if (! Storage::disk(StudentPhotoService::DISK)->delete($path)) {
                Log::warning('Student photo file could not be deleted.', ['path' => $path]);
            }
        }
    }

    /**
     * Os alunos que já existem e as linhas escolheram usar, por posição da linha.
     *
     * O ULID vem do cliente e não autoriza nada: PossibleStudents::find() volta a
     * perguntar, no âmbito de quem confirma, e um aluno fora dele responde como um
     * que não existe. Duas linhas não podem usar o mesmo aluno, e um aluno já ativo
     * nesta turma não se inscreve outra vez. Uma linha que já aponta a uma inscrição
     * da turma (`enrollment_id`) atualiza-a — nunca usa um aluno de fora.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<int, Student>
     */
    protected function chosenStudents(User $user, SchoolClass $class, array $rows): array
    {
        $chosen = [];
        $used = [];

        foreach ($rows as $index => $row) {
            $ulid = trim((string) ($row['student_ulid'] ?? ''));

            if (! $row['include'] || $ulid === '' || isset($row['enrollment_id'])) {
                continue;
            }

            $student = $this->possibleStudents->find($user, $ulid);

            if ($student === null) {
                throw ValidationException::withMessages(["rows.{$index}.student_ulid" => 'Aluno não encontrado entre os seus alunos.']);
            }

            if (isset($used[$student->getKey()])) {
                throw ValidationException::withMessages(["rows.{$index}.student_ulid" => 'Duas linhas não podem usar o mesmo aluno existente.']);
            }

            if ($class->activeEnrollments()->where('student_id', $student->getKey())->exists()) {
                throw ValidationException::withMessages(["rows.{$index}.student_ulid" => 'Este aluno já pertence a esta turma.']);
            }

            $used[$student->getKey()] = true;
            $chosen[$index] = $student;
        }

        return $chosen;
    }

    /**
     * VÁRIAS CORRESPONDÊNCIAS EXIGEM UMA ESCOLHA. Uma linha que criaria um aluno novo e encontra
     * duas ou mais fichas candidatas (mesmo âmbito da pré-visualização) não cria uma por omissão:
     * ou usa uma das existentes (`student_ulid`) ou o professor diz que é um aluno diferente
     * (`new_student`). Os candidatos voltam a calcular-se aqui, a partir do nome que vem agora, e
     * não do que a pré-visualização mostrou: é o servidor que recusa, e a mensagem não leva nomes.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    protected function assertManyMatchesResolved(User $user, SchoolClass $class, array $rows): void
    {
        $errors = [];

        foreach ($rows as $index => $row) {
            $name = trim((string) ($row['name'] ?? ''));

            if (! $row['include'] || $name === '' || isset($row['enrollment_id'])) {
                continue;
            }

            if (trim((string) ($row['student_ulid'] ?? '')) !== '' || ! empty($row['new_student'])) {
                continue;
            }

            $candidates = $this->possibleStudents->candidates($user, $name, $row['process_number'] ?? null, $row['birth_date'] ?? null, $class);

            if (count($candidates) >= 2) {
                $errors["rows.{$index}.student_ulid"] = 'Há mais do que uma ficha parecida: é preciso escolher uma das existentes ou indicar que é um aluno diferente.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Inscreve um aluno que já existe e completa-o com o que a lista sabe.
     *
     * A inscrição nasce no estado da linha (a «SIT.»), sem consumir o limite se não for
     * «ativa». fillFromRoster() nunca apaga: acrescenta o n.º na turma, a nota, a data de
     * nascimento e o n.º de processo que o aluno ainda não tinha. O NOME só vem da lista
     * quando o aluno não tem nenhum — um nome já escrito não se troca por este caminho.
     *
     * @param  array<string, mixed>  $row
     */
    protected function enrolChosenStudent(SchoolClass $class, Student $student, array $row, string $name): Enrollment
    {
        $situation = $this->situationFor($row['situation_code'] ?? null);

        try {
            return DB::transaction(function () use ($class, $student, $row, $name, $situation): Enrollment {
                $enrollment = $this->enrollmentService->enrollExisting(
                    $class,
                    $student,
                    null,
                    $situation['status'] ?? null,
                    $situation['status_reason'] ?? null,
                );

                $hasName = trim((string) $student->identity?->display_name) !== '';

                return $this->enrollmentService->fillFromRoster($enrollment, array_filter([
                    'name' => $hasName ? null : $name,
                    'class_number' => $row['class_number'] ?? null,
                    'birth_date' => $row['birth_date'] ?? null,
                    'import_note' => $row['note'] ?? null,
                    'school_number' => $row['process_number'] ?? null,
                ], fn ($value): bool => $value !== null && $value !== ''));
            });
        } catch (StudentAlreadyEnrolled $refusal) {
            throw ValidationException::withMessages(['rows' => $refusal->getMessage()]);
        }
    }

    protected function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    /**
     * Impressão digital da matrícula e da identidade de uma linha existente,
     * lida com consultas NOVAS e calculada em memória: os campos cifrados
     * comparam-se decifrados e nunca são guardados.
     */
    protected function rosterRowSnapshot(UsageRecorder $usage, Enrollment $enrollment): string
    {
        return $usage->snapshot(function () use ($enrollment): array {
            $fresh = Enrollment::query()->whereKey($enrollment->getKey())->firstOrFail();
            $identity = StudentIdentity::query()->where('student_id', $fresh->student_id)->first();

            return [
                'enrollment' => [
                    'class_number' => $fresh->getAttributes()['class_number'] ?? null,
                    'import_note' => $fresh->getAttributes()['import_note'] ?? null,
                    'status' => $fresh->getAttributes()['status'] ?? null,
                    'status_reason' => $fresh->getAttributes()['status_reason'] ?? null,
                ],
                'identity' => $identity === null ? null : [
                    'display_name' => $identity->display_name,
                    'school_number' => $identity->school_number,
                    'birth_date' => $identity->birth_date?->toDateString(),
                    'photo_path' => $identity->photo_path,
                ],
            ];
        });
    }

    /**
     * What actually happened, in the words of the thing the teacher came to do.
     *
     * A photo correction that enrols nobody used to report «0 aluno(s)
     * inscrito(s)», which reads as a failure and is not one. Each clause is
     * only there when its number is: nothing enrolled, nothing said about
     * enrolments.
     */
    protected function outcomeMessage(int $created, int $updated, int $photosWritten, int $reused = 0): string
    {
        $clauses = [];

        if ($reused > 0) {
            $clauses[] = "{$reused} aluno(s) existente(s) inscrito(s)";
        }

        if ($created > 0) {
            $clauses[] = "{$created} aluno(s) inscrito(s)";
        }

        if ($updated > 0) {
            $clauses[] = "{$updated} aluno(s) atualizado(s)";
        }

        if ($photosWritten > 0) {
            $clauses[] = "{$photosWritten} foto(s) associada(s)";
        }

        if ($clauses === []) {
            return 'Nada foi alterado — nenhuma linha estava selecionada.';
        }

        return implode(', ', $clauses).'.';
    }

    /**
     * The administrative state a roster row asks for.
     *
     * AN UNKNOWN OR EMPTY «SIT.» CHANGES NOTHING. The preview already flags it
     * for the teacher; turning it into «matriculado» here would be the
     * application guessing, and on a re-import that guess would silently put a
     * student back on a roll they had left (§10, §11).
     *
     * @return array{status: string, status_reason: ?string}|null
     */
    protected function situationFor(?string $code): ?array
    {
        $situation = EnrollmentSituation::tryFromCode($code);

        if ($situation === null) {
            return null;
        }

        return [
            'status' => $situation->status()->value,
            'status_reason' => $situation->reason()?->value,
        ];
    }
}
