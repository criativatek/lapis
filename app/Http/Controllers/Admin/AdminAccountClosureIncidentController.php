<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Accounts\AttemptAccountClosure;
use App\Actions\Accounts\ClosureAttemptOutcome;
use App\Actions\Accounts\ConfirmAccountClosureResolution;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ConfirmAccountClosureIncidentRequest;
use App\Http\Requests\Admin\RetryAccountClosureIncidentRequest;
use App\Models\AccountClosureIncident;
use App\Models\AccountClosureIncidentStatus;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\User;
use App\Support\Accounts\ClosureFileFailure;
use App\Support\Accounts\ClosureFileFailureReason;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin > Encerramentos — os encerramentos de conta que ficaram PENDENTES porque um ficheiro não
 * pôde ser eliminado: a causa técnica, as tentativas e as datas, «Tentar novamente agora» e
 * «Confirmar resolução».
 *
 * SEM DADOS PESSOAIS NO ECRÃ: a conta aparece pelo número interno (e uma ligação para a ficha da
 * conta, para quem precisar), os ficheiros pela referência técnica (tabela, id do registo,
 * disco) e pelo motivo em vocabulário fechado — nunca o caminho, o nome do ficheiro, o nome de
 * um aluno, nem o nome ou o email do professor.
 *
 * A fronteira de acesso é o middleware `platform-admin`, repetida pela policy. Numa sessão de
 * suporte técnico não se faz nada.
 */
class AdminAccountClosureIncidentController extends Controller
{
    use RefusesDuringImpersonation;

    public function __construct(
        private AttemptAccountClosure $closures,
        private ConfirmAccountClosureResolution $confirmation,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', AccountClosureIncident::class);

        // Por omissão, o que pede atenção (pendentes e resolvidos por confirmar). `all` mostra todos.
        $filter = $request->query('status') === 'all' ? 'all' : 'open';

        $incidents = AccountClosureIncident::query()
            ->with(['user:id,anonymized_at', 'confirmer:id,name'])
            ->when($filter === 'open', fn ($query) => $query->needingAttention())
            // Os pendentes primeiro (o que falta fazer), depois os por confirmar, depois o resto.
            ->orderByRaw("case status when 'pending' then 0 when 'resolved' then 1 else 2 end")
            ->orderByDesc('last_failed_at')
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        $accounts = Organization::query()
            ->where('type', OrganizationType::Personal)
            ->whereNull('sandbox_of_user_id')
            ->whereIn('owner_id', $incidents->getCollection()->pluck('user_id')->all())
            ->pluck('ulid', 'owner_id');

        return Inertia::render('admin/ClosureIncidents', [
            'incidents' => $incidents->through(fn (AccountClosureIncident $incident): array => $this->row($incident, $accounts->get($incident->user_id))),
            'filters' => ['status' => $filter],
            'counts' => [
                'pending' => AccountClosureIncident::query()->pending()->count(),
                'resolved' => AccountClosureIncident::query()->where('status', AccountClosureIncidentStatus::Resolved->value)->count(),
            ],
        ]);
    }

    public function retry(RetryAccountClosureIncidentRequest $request, AccountClosureIncident $incident): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        if (! $incident->isPending()) {
            throw ValidationException::withMessages([
                'incident' => __('Este encerramento já não está pendente. Recarregue a página.'),
            ]);
        }

        // A tentativa é o trabalho inteiro do encerramento desta conta: mais tempo do que um
        // pedido normal, para não ser cortada a meio depois de os ficheiros terem saído.
        @set_time_limit(300);

        /** @var User $operator */
        $operator = $request->user();
        /** @var User $account */
        $account = $incident->user()->firstOrFail();

        try {
            $outcome = $this->closures->attempt($account, AttemptAccountClosure::ORIGIN_BACKOFFICE, $operator, (int) $request->validated('expected_attempts'));
        } catch (\Throwable $exception) {
            report($exception);
            Inertia::flash('toast', ['type' => 'error', 'message' => __('A tentativa falhou por outra razão. O encerramento continua pendente; o registo da aplicação tem o detalhe.')]);

            return back();
        }

        if ($outcome->status === ClosureAttemptOutcome::STALE) {
            throw ValidationException::withMessages([
                'expected_attempts' => __('O estado deste encerramento mudou entretanto. Recarregue a página antes de tentar de novo.'),
            ]);
        }

        Inertia::flash('toast', match ($outcome->status) {
            ClosureAttemptOutcome::DONE => ['type' => 'success', 'message' => __('Ficheiros eliminados e encerramento concluído. Falta confirmar a resolução.')],
            ClosureAttemptOutcome::DEFERRED => ['type' => 'warning', 'message' => __('Continua pendente: :cause. Corrija a causa e tente de novo.', [
                'cause' => $this->cause($outcome->incident->failures ?? []),
            ])],
            ClosureAttemptOutcome::BUSY => ['type' => 'warning', 'message' => __('Já há uma tentativa em curso para esta conta. Recarregue a página daqui a pouco.')],
            default => ['type' => 'info', 'message' => __('Esta conta já não tem um encerramento por concluir.')],
        });

        return back();
    }

    public function confirm(ConfirmAccountClosureIncidentRequest $request, AccountClosureIncident $incident): RedirectResponse
    {
        $this->refuseDuringImpersonation($request);

        /** @var User $operator */
        $operator = $request->user();
        $this->confirmation->confirm($incident, $operator);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Resolução confirmada. O encerramento sai da lista do que pede atenção.')]);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(AccountClosureIncident $incident, ?string $accountUlid): array
    {
        $failures = $incident->failures ?? [];

        return [
            'ulid' => $incident->ulid,
            'status' => $incident->status->value,
            'statusLabel' => $incident->status->label(),
            'accountReference' => __('Conta n.º :id', ['id' => $incident->user_id]),
            'accountUlid' => $accountUlid,
            'anonymised' => $incident->user?->anonymized_at !== null,
            'cause' => $this->cause($failures),
            'filesSummary' => $this->filesSummary($incident),
            'references' => array_map(fn (array $failure): array => [
                'kind' => ClosureFileFailure::kindLabel((string) $failure['kind']),
                'reference' => ClosureFileFailure::kindTable((string) $failure['kind']).' #'.(int) $failure['record_id'].' · '.__('disco :disk', ['disk' => (string) $failure['disk']]),
                'reason' => ClosureFileFailureReason::tryFrom((string) $failure['reason'])?->label() ?? __('motivo desconhecido'),
                'errorClass' => $failure['error_class'] ?? null,
            ], $failures),
            'referencesTruncated' => count($failures) < $incident->student_photos_failed + $incident->evaluation_sheet_files_failed,
            'attempts' => $incident->attempts,
            'firstFailedAt' => $this->date($incident->first_failed_at),
            'lastFailedAt' => $this->date($incident->last_failed_at),
            'lastAttemptAt' => $this->date($incident->last_attempt_at),
            'resolvedAt' => $this->date($incident->resolved_at),
            'confirmedAt' => $this->date($incident->confirmed_at),
            'confirmerName' => $incident->confirmer?->name,
            'canRetry' => $incident->isPending(),
            'canConfirm' => $incident->isResolved(),
        ];
    }

    /**
     * A causa técnica, numa frase: «Ficheiro não eliminado: permissão negada».
     *
     * @param  list<array<string, mixed>>  $failures
     */
    private function cause(array $failures): string
    {
        $reasons = collect($failures)
            ->map(fn (array $failure): string => ClosureFileFailureReason::tryFrom((string) ($failure['reason'] ?? ''))?->label() ?? __('motivo desconhecido'))
            ->unique()
            ->values();

        return $reasons->isEmpty()
            ? __('Ficheiro não eliminado')
            : __('Ficheiro não eliminado: :reasons', ['reasons' => $reasons->implode('; ')]);
    }

    private function filesSummary(AccountClosureIncident $incident): string
    {
        $parts = [];

        if ($incident->student_photos_failed > 0) {
            $parts[] = trans_choice('{1} 1 fotografia de aluno|[2,*] :count fotografias de alunos', $incident->student_photos_failed);
        }

        if ($incident->evaluation_sheet_files_failed > 0) {
            $parts[] = trans_choice('{1} 1 ficheiro de pauta exportada|[2,*] :count ficheiros de pautas exportadas', $incident->evaluation_sheet_files_failed);
        }

        return implode(' · ', $parts);
    }

    private function date(?CarbonInterface $moment): ?string
    {
        return $moment?->setTimezone((string) config('app.timezone'))->format('d/m/Y H:i');
    }
}
