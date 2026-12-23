<?php

namespace App\Support\Accompaniment;

use App\Models\Accompaniment;
use App\Models\CollaborationRecipientType;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestEvent;
use App\Models\CollaborationRequestStatus;
use App\Models\EnrollmentStatus;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * O ÚNICO SÍTIO que responde a «quem é parte deste pedido de colaboração, e o que pode
 * fazer com ele?» (E14; docs/domain-model.md §10.23). Lê sempre da base de dados, sem
 * cache: deixar de lecionar a turma, terminar o acompanhamento ou sair da organização
 * corta as ações novas no pedido seguinte — a história e a autoria ficam.
 *
 * UM PEDIDO NÃO DÁ ACESSO NOVO AO ALUNO. Quem o recebe lê o conteúdo do PEDIDO, a
 * identificação do aluno e o rótulo do contexto (StudentReadingTable::COLLABORATION_*);
 * tudo o resto do aluno continua a decidir-se em StudentAccess.
 *
 * QUEM PEDE: um professor que leciona, SEM SER OBSERVADOR, uma turma em que o aluno tem
 * inscrição ativa, ou quem o acompanha hoje. O contexto do pedido é essa turma ou esse
 * acompanhamento, e é ele que tem de continuar a valer para quem pede agir depois.
 *
 * QUEM RECEBE: o membro nomeado; ou, sendo o destinatário a responsabilidade competente
 * (`accompaniers`), quem acompanha HOJE o aluno com a responsabilidade indicada (ou com
 * qualquer uma), resolvido a cada pedido. Quem aceita ou propõe uma alternativa assume-o
 * (`assignee`) e, a partir daí, é só dele. Quem pede nunca é destinatário de si próprio.
 *
 * INDISPONIBILIDADE NUM PEDIDO A UMA RESPONSABILIDADE (decisão E14-2, 0.241.0): a
 * indisponibilidade de um detentor NÃO fecha o pedido — fica aberto aos restantes detentores
 * atuais, e só fecha quando todos a tiverem indicado (ou quem pede o retirar). O mesmo para
 * o cancelamento do compromisso: o pedido volta a ficar por assumir. Nada se guarda além dos
 * eventos: «quem já recusou» são os autores dos eventos `unavailable` e
 * `commitment_cancelled` do pedido (`hasDeclined`), e esses não voltam a responder nem o
 * contam como pendente. Quem escreveu um evento continua a ler o pedido (a história e a
 * autoria ficam).
 *
 * QUEM ASSUMIU E PERDEU A RELAÇÃO (decisão E14-7): deixa de responder e de concluir, mas
 * pode ainda CANCELAR O COMPROMISSO — e só isso — enquanto for membro da organização.
 */
final class CollaborationRequestAccess
{
    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly CurrentOrganization $currentOrganization,
    ) {}

    // ------------------------------------------------------------ capacidades

    /**
     * A organização tem a área «Educação Especial e Inclusão»? Os pedidos já não dependem
     * dela (0.242.0), mas TUDO o que nasce de um acompanhamento continua a depender: o
     * contexto «acompanhamento» de quem pede e os pedidos dirigidos a quem acompanha o
     * aluno (a responsabilidade competente). Sem a área, esses ramos não existem.
     */
    public function areaGranted(): bool
    {
        return $this->entitlements->allows('accompaniment');
    }

    /**
     * Pode CRIAR pedidos nesta organização? Numa conta pessoal o pedido é externo —
     * preparado e seguido à mão, a modalidade individual — e basta a capacidade
     * `collaboration`. Numa instituição criar é iniciar um pedido direto a outro
     * profissional, e exige `collaboration_initiate`. Receber e responder nunca passam por
     * aqui: bastam `collaboration` e ser parte do pedido.
     */
    public function mayCreateRequests(): bool
    {
        if (! $this->entitlements->allows('collaboration')) {
            return false;
        }

        return $this->currentOrganization->get()->isPersonal() || $this->entitlements->allows('collaboration_initiate');
    }

    // As ações, uma a uma. As de quem pede e as de quem recebe nunca se cruzam.
    public const ACCEPT = 'accept';

    public const UNAVAILABLE = 'unavailable';

    public const PROPOSE_ALTERNATIVE = 'propose_alternative';

    public const ANSWER = 'answer';

    public const COMPLETE = 'complete';

    public const ACCEPT_ALTERNATIVE = 'accept_alternative';

    public const WITHDRAW = 'withdraw';

    public const FOLLOW_UP = 'follow_up';

    public const MARK_SENT = 'mark_sent';

    public const MARK_ANSWERED = 'mark_answered';

    public const MARK_COMPLETED = 'mark_completed';

    /** Quem assumiu desiste do compromisso (aceite → indisponível, com o motivo). */
    public const CANCEL_COMMITMENT = 'cancel_commitment';

    /** Quem pede altera ou retira o prazo de um pedido que ainda não fechou. */
    public const CHANGE_DUE = 'change_due';

    /** Quem pede define, altera ou retira o momento (dia e horas) de um pedido que ainda não fechou (E14-3). */
    public const CHANGE_MOMENT = 'change_moment';

    /** @var list<string> */
    public const ACTIONS = [
        self::ACCEPT, self::UNAVAILABLE, self::PROPOSE_ALTERNATIVE, self::ANSWER, self::COMPLETE,
        self::ACCEPT_ALTERNATIVE, self::WITHDRAW, self::FOLLOW_UP, self::MARK_SENT, self::MARK_ANSWERED, self::MARK_COMPLETED,
        self::CANCEL_COMMITMENT, self::CHANGE_DUE, self::CHANGE_MOMENT,
    ];

    /**
     * Os eventos com que alguém se põe de fora de um pedido: indicar indisponibilidade e
     * cancelar o compromisso. Quem os escreveu não volta a responder a esse pedido.
     *
     * @var list<string>
     */
    public const DECLINING_EVENTS = ['unavailable', 'commitment_cancelled'];

    /** Quantos dias à frente um prazo conta como «a chegar» (etiqueta e pendência). */
    public const DUE_SOON_DAYS = 7;

    // ------------------------------------------------------------ criar

    /**
     * As turmas que autorizam um pedido sobre este aluno: lecionadas pelo utilizador SEM
     * ser observador, não arquivadas, com o aluno inscrito e ativo.
     *
     * @return Collection<int, SchoolClass>
     */
    public function contextClasses(User $user, Student $student): Collection
    {
        return $this->requestableClasses($user)
            ->whereHas('enrollments', fn (Builder $enrollments) => $enrollments
                ->where('student_id', $student->getKey())
                ->where('status', EnrollmentStatus::Active))
            ->with('subject:id,name')
            ->orderBy('label')
            ->get();
    }

    /**
     * As turmas que podem ser contexto de um pedido deste utilizador: não arquivadas e
     * lecionadas por ele SEM ser observador. (Falta o aluno: inscrição ativa nela.)
     *
     * @return Builder<SchoolClass>
     */
    private function requestableClasses(User $user): Builder
    {
        return SchoolClass::query()
            ->inSchool()
            ->whereNull('archived_at')
            ->whereHas('teachers', fn (Builder $teachers) => $teachers
                ->whereKey($user->getKey())
                ->where('class_teachers.role', '!=', 'observer'));
    }

    /**
     * Esta turma pode ser o contexto de um pedido deste utilizador sobre um aluno com
     * inscrição ATIVA nela? A mesma regra de `contextClasses`, sem o aluno — para decidir
     * de uma vez as sugestões de um elemento de avaliação (uma consulta, não uma por aluno).
     */
    public function mayRequestInClass(User $user, SchoolClass $class): bool
    {
        return $this->requestableClasses($user)->whereKey($class->getKey())->exists();
    }

    /**
     * Os acompanhamentos VIGENTES do utilizador a este aluno (o contexto de quem acompanha).
     *
     * @return Collection<int, Accompaniment>
     */
    public function contextAccompaniments(User $user, Student $student): Collection
    {
        if (! $this->areaGranted()) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        return Accompaniment::query()
            ->current()
            ->forProfessional($user)
            ->where('student_id', $student->getKey())
            ->orderBy('id')
            ->get();
    }

    /**
     * Acompanha hoje este aluno, com a área «Educação Especial e Inclusão» concedida? É a
     * condição para referir uma sessão de apoio sua ao concluir um pedido (E14-5).
     */
    public function accompaniesWithArea(User $user, int $studentId): bool
    {
        return $this->areaGranted() && Accompaniment::query()
            ->current()
            ->forProfessional($user)
            ->where('student_id', $studentId)
            ->exists();
    }

    public function mayRequestAbout(User $user, Student $student): bool
    {
        return $this->contextClasses($user, $student)->isNotEmpty()
            || $this->contextAccompaniments($user, $student)->isNotEmpty();
    }

    // ------------------------------------------------------------ ler

    public function isRequester(User $user, CollaborationRequest $request): bool
    {
        return (int) $request->requester_id === (int) $user->getKey();
    }

    /**
     * É destinatário AGORA (pode responder a um pedido ainda por assumir): o membro
     * nomeado, ou — destinatário `accompaniers` — quem acompanha hoje o aluno com a
     * responsabilidade pedida. Quem pede nunca é destinatário.
     */
    public function isRecipient(User $user, CollaborationRequest $request): bool
    {
        if ($this->isRequester($user, $request)) {
            return false;
        }

        return match ($request->recipient_type) {
            CollaborationRecipientType::Member => (int) $request->recipient_id === (int) $user->getKey(),
            CollaborationRecipientType::Accompaniers => $this->holdsResponsibility($user, $request),
            CollaborationRecipientType::External => false,
        };
    }

    /**
     * Quem lê o pedido: quem pede, o membro nomeado, quem o assumiu, e — enquanto está por
     * assumir — quem detém hoje a responsabilidade pedida. Ninguém mais: nem o responsável
     * da organização, nem os outros professores da turma (404).
     */
    public function mayView(User $user, CollaborationRequest $request): bool
    {
        if ($this->isRequester($user, $request)) {
            return true;
        }

        if ($request->assignee_id !== null) {
            return (int) $request->assignee_id === (int) $user->getKey()
                || ($request->recipient_type === CollaborationRecipientType::Member && (int) $request->recipient_id === (int) $user->getKey())
                || $this->hasActed($user, $request);
        }

        return $this->isRecipient($user, $request) || $this->hasActed($user, $request);
    }

    /**
     * Já escreveu um evento neste pedido (aceitou, indicou indisponibilidade, cancelou…): é
     * parte da sua história e continua a lê-lo, mesmo que outro o tenha assumido depois ou
     * que tenha deixado de acompanhar o aluno.
     */
    public function hasActed(User $user, CollaborationRequest $request): bool
    {
        return CollaborationRequestEvent::query()
            ->where('collaboration_request_id', $request->getKey())
            ->where('actor_id', $user->getKey())
            ->exists();
    }

    /**
     * Já indicou indisponibilidade ou cancelou um compromisso NESTE pedido: não volta a
     * responder-lhe nem o conta como pendente (E14-2). Derivado dos eventos, sem estado novo.
     */
    public function hasDeclined(User $user, CollaborationRequest $request): bool
    {
        return CollaborationRequestEvent::query()
            ->where('collaboration_request_id', $request->getKey())
            ->where('actor_id', $user->getKey())
            ->whereIn('type', self::DECLINING_EVENTS)
            ->exists();
    }

    /**
     * Num pedido a uma responsabilidade: TODOS os detentores atuais (sem quem pede) já
     * indicaram indisponibilidade ou cancelaram? `$including` é quem o está a fazer agora
     * (o seu evento ainda não existe). Sem nenhum detentor atual a resposta é sim — não
     * resta ninguém a quem o pedido possa ficar aberto.
     */
    public function everyHolderDeclined(CollaborationRequest $request, User $including): bool
    {
        $holders = Accompaniment::query()
            ->current()
            ->where('student_id', $request->student_id)
            ->where('user_id', '!=', $request->requester_id)
            ->when($request->recipient_responsibility !== null, fn (Builder $query) => $query->holdingResponsibility((string) $request->recipient_responsibility?->value))
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id)
            ->unique();

        $declined = CollaborationRequestEvent::query()
            ->where('collaboration_request_id', $request->getKey())
            ->whereIn('type', self::DECLINING_EVENTS)
            ->pluck('actor_id')
            ->map(fn ($id): int => (int) $id)
            ->push((int) $including->getKey());

        return $holders->diff($declined)->isEmpty();
    }

    /**
     * O contexto de quem pede continua a valer: ainda leciona a turma sem ser observador,
     * ou o acompanhamento do pedido continua em vigor e é dele.
     */
    public function contextHolds(User $user, CollaborationRequest $request): bool
    {
        if ($request->context_accompaniment_id !== null) {
            return $this->areaGranted() && Accompaniment::query()
                ->current()
                ->forProfessional($user)
                ->whereKey($request->context_accompaniment_id)
                ->exists();
        }

        return $request->context_class_id !== null && SchoolClass::query()
            ->inSchool()
            ->whereKey($request->context_class_id)
            ->whereHas('teachers', fn (Builder $teachers) => $teachers
                ->whereKey($user->getKey())
                ->where('class_teachers.role', '!=', 'observer'))
            ->exists();
    }

    /**
     * Quem assumiu continua a poder agir: um membro nomeado, enquanto é membro (a pertença
     * já a garante o tenant); quem acompanha, enquanto acompanha o aluno com a
     * responsabilidade pedida.
     */
    private function assigneeHolds(User $user, CollaborationRequest $request): bool
    {
        if ((int) $request->assignee_id !== (int) $user->getKey()) {
            return false;
        }

        return $request->recipient_type !== CollaborationRecipientType::Accompaniers
            || $this->holdsResponsibility($user, $request);
    }

    // ------------------------------------------------------------ agir

    /**
     * As ações que este utilizador pode fazer AGORA neste pedido. É a regra única: a
     * política e a interface leem-na daqui.
     *
     * @return list<string>
     */
    public function actionsFor(User $user, CollaborationRequest $request): array
    {
        $status = $request->status;
        $actions = [];

        if ($this->isRequester($user, $request)) {
            if (! $this->contextHolds($user, $request)) {
                return [];
            }

            if ($request->isExternal()) {
                if ($status === CollaborationRequestStatus::Prepared) {
                    $actions[] = self::MARK_SENT;
                }

                if ($status === CollaborationRequestStatus::Sent) {
                    $actions[] = self::MARK_ANSWERED;
                }

                if (in_array($status, [CollaborationRequestStatus::Sent, CollaborationRequestStatus::Answered], true)) {
                    $actions[] = self::MARK_COMPLETED;
                }

                if (in_array($status, [CollaborationRequestStatus::Prepared, CollaborationRequestStatus::Sent, CollaborationRequestStatus::Answered], true)) {
                    $actions[] = self::FOLLOW_UP;
                }
            } else {
                if ($status === CollaborationRequestStatus::AlternativeProposed) {
                    $actions[] = self::ACCEPT_ALTERNATIVE;
                }

                if (in_array($status, [CollaborationRequestStatus::Sent, CollaborationRequestStatus::AlternativeProposed, CollaborationRequestStatus::Accepted, CollaborationRequestStatus::Answered], true)) {
                    $actions[] = self::FOLLOW_UP;
                }
            }

            // O prazo é de quem pede: altera-se ou retira-se enquanto o pedido não fechou.
            if (! $status->isClosed()) {
                $actions[] = self::CHANGE_DUE;
                $actions[] = self::CHANGE_MOMENT;
            }

            if (! in_array($status, [CollaborationRequestStatus::Completed, CollaborationRequestStatus::Withdrawn], true)) {
                $actions[] = self::WITHDRAW;
            }

            return $actions;
        }

        if ($request->isExternal()) {
            return [];
        }

        if ($status === CollaborationRequestStatus::Sent && $request->assignee_id === null && $this->isRecipient($user, $request)) {
            // Quem já indicou indisponibilidade (ou cancelou) neste pedido não lhe responde de novo.
            return $this->hasDeclined($user, $request) ? [] : [self::ACCEPT, self::UNAVAILABLE, self::PROPOSE_ALTERNATIVE];
        }

        if ($status === CollaborationRequestStatus::Accepted && (int) $request->assignee_id === (int) $user->getKey()) {
            // Responder, ou desistir do compromisso (com o motivo). Quem assumiu e deixou de
            // acompanhar o aluno já não responde — mas pode ainda cancelar, e só isso (E14-7).
            return $this->assigneeHolds($user, $request) ? [self::ANSWER, self::CANCEL_COMMITMENT] : [self::CANCEL_COMMITMENT];
        }

        if ($status === CollaborationRequestStatus::Answered && $this->assigneeHolds($user, $request)) {
            return [self::COMPLETE];
        }

        return [];
    }

    public function may(User $user, CollaborationRequest $request, string $action): bool
    {
        return in_array($action, $this->actionsFor($user, $request), true);
    }

    // ------------------------------------------------------------ listas

    /**
     * Os pedidos RECEBIDOS pelo utilizador: dirigidos a ele, assumidos por ele, ou ainda
     * por assumir com uma responsabilidade que ele detém hoje. Nunca os que ele próprio fez.
     *
     * @param  Builder<CollaborationRequest>  $query
     */
    public function receivedBy(Builder $query, User $user): void
    {
        $query->where('collaboration_requests.requester_id', '!=', $user->getKey())
            ->where('collaboration_requests.recipient_type', '!=', CollaborationRecipientType::External->value)
            ->where(fn (Builder $inner) => $inner
                ->where('collaboration_requests.assignee_id', $user->getKey())
                ->orWhere(fn (Builder $member) => $member
                    ->where('collaboration_requests.recipient_type', CollaborationRecipientType::Member->value)
                    ->where('collaboration_requests.recipient_id', $user->getKey()))
                ->orWhere(fn (Builder $open) => $open
                    ->where('collaboration_requests.recipient_type', CollaborationRecipientType::Accompaniers->value)
                    ->whereNull('collaboration_requests.assignee_id')
                    ->where('collaboration_requests.status', CollaborationRequestStatus::Sent->value)
                    ->whereExists($this->holdingAccompaniment($user)))
                // Aqueles em que escreveu um evento (indicou indisponibilidade, cancelou…): a
                // sua história, mesmo depois de outro os assumir.
                ->orWhereExists($this->eventsBy($user)));
    }

    /**
     * Os ids dos pedidos (de entre os dados) em que o utilizador já indicou indisponibilidade
     * ou cancelou — para as listas, numa só consulta.
     *
     * @param  list<int>  $requestIds
     * @return list<int>
     */
    public function declinedAmong(User $user, array $requestIds): array
    {
        if ($requestIds === []) {
            return [];
        }

        return array_values(CollaborationRequestEvent::query()
            ->whereIn('collaboration_request_id', $requestIds)
            ->where('actor_id', $user->getKey())
            ->whereIn('type', self::DECLINING_EVENTS)
            ->pluck('collaboration_request_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->all());
    }

    /**
     * A subconsulta «o utilizador escreveu um evento neste pedido» (opcionalmente só dos
     * tipos dados).
     *
     * @param  list<string>|null  $types
     */
    private function eventsBy(User $user, ?array $types = null): \Illuminate\Database\Query\Builder
    {
        return DB::table('collaboration_request_events')
            ->select(DB::raw(1))
            ->whereColumn('collaboration_request_events.collaboration_request_id', 'collaboration_requests.id')
            ->where('collaboration_request_events.actor_id', $user->getKey())
            ->when($types !== null, fn ($query) => $query->whereIn('collaboration_request_events.type', (array) $types));
    }

    /**
     * A CONTAGEM DA NAVEGAÇÃO (só um número, nunca conteúdo): os pedidos que esperam uma
     * ação DESTE utilizador — os enviados a que pode responder, e as alternativas
     * propostas aos seus pedidos (cujo contexto ainda vale). Os compromissos em curso não
     * contam: estão na página, à parte.
     */
    public function awaitingCount(User $user): int
    {
        $toAnswer = CollaborationRequest::query()
            ->where('status', CollaborationRequestStatus::Sent->value)
            ->whereNull('assignee_id')
            ->where('requester_id', '!=', $user->getKey())
            ->where(fn (Builder $inner) => $inner
                ->where(fn (Builder $member) => $member
                    ->where('recipient_type', CollaborationRecipientType::Member->value)
                    ->where('recipient_id', $user->getKey()))
                ->orWhere(fn (Builder $open) => $open
                    ->where('recipient_type', CollaborationRecipientType::Accompaniers->value)
                    ->whereExists($this->holdingAccompaniment($user))
                    // Quem já indicou indisponibilidade não o tem como pendente (E14-2).
                    ->whereNotExists($this->eventsBy($user, self::DECLINING_EVENTS))))
            ->count();

        $alternatives = CollaborationRequest::query()
            ->where('status', CollaborationRequestStatus::AlternativeProposed->value)
            ->where('requester_id', $user->getKey())
            ->where($this->requesterContextHolds($user))
            ->count();

        return $toAnswer + $alternatives;
    }

    /**
     * «O contexto de quem pede continua a valer», como condição de consulta (a mesma regra
     * de `contextHolds`): o acompanhamento do pedido continua vigente e é dele, ou ainda
     * leciona a turma sem ser observador.
     *
     * @return \Closure(Builder<CollaborationRequest>): void
     */
    private function requesterContextHolds(User $user): \Closure
    {
        return function (Builder $context) use ($user): void {
            $context
                ->whereExists(Accompaniment::query()
                    ->select(DB::raw(1))
                    ->when(! $this->areaGranted(), fn (Builder $query) => $query->whereRaw('1 = 0'))
                    ->current()
                    ->forProfessional($user)
                    ->whereColumn('accompaniments.id', 'collaboration_requests.context_accompaniment_id')
                    ->toBase())
                ->orWhereExists(DB::table('class_teachers')
                    ->select(DB::raw(1))
                    ->whereColumn('class_teachers.class_id', 'collaboration_requests.context_class_id')
                    ->where('class_teachers.user_id', $user->getKey())
                    ->where('class_teachers.role', '!=', 'observer'));
        };
    }

    /**
     * OS PRAZOS COMO PENDÊNCIA DERIVADA (só números, nunca conteúdo nem alunos; nada se
     * guarda, nada se envia): os COMPROMISSOS que o utilizador assumiu (`accepted`,
     * `answered`) e em que ainda pode agir, com o prazo ultrapassado ou nos próximos
     * DUE_SOON_DAYS dias; e os pedidos DELE ainda abertos (contexto em vigor) com o prazo
     * ultrapassado. Não entra na contagem da navegação (`awaitingCount`).
     *
     * @return array{commitments: int, overdue_sent: int}
     */
    public function deadlineCounts(User $user, CarbonInterface $today): array
    {
        $commitments = CollaborationRequest::query()
            ->where('assignee_id', $user->getKey())
            ->whereIn('status', [CollaborationRequestStatus::Accepted->value, CollaborationRequestStatus::Answered->value])
            ->whereNotNull('due_on')
            ->whereDate('due_on', '<=', $today->copy()->addDays(self::DUE_SOON_DAYS)->toDateString())
            ->where(fn (Builder $holds) => $holds
                ->where('recipient_type', '!=', CollaborationRecipientType::Accompaniers->value)
                ->orWhereExists($this->holdingAccompaniment($user)))
            ->count();

        $overdueSent = CollaborationRequest::query()
            ->where('requester_id', $user->getKey())
            ->whereNotIn('status', array_map(
                fn (CollaborationRequestStatus $status): string => $status->value,
                array_values(array_filter(CollaborationRequestStatus::cases(), fn (CollaborationRequestStatus $status): bool => $status->isClosed())),
            ))
            ->whereNotNull('due_on')
            ->whereDate('due_on', '<', $today->toDateString())
            ->where($this->requesterContextHolds($user))
            ->count();

        return ['commitments' => $commitments, 'overdue_sent' => $overdueSent];
    }

    /**
     * O CALENDÁRIO COMO INFORMAÇÃO DERIVADA (decisão E14-4): os pedidos que têm um lugar no
     * calendário deste utilizador entre duas datas (inclusivas), lidos dos pedidos a cada
     * pedido — nunca um acontecimento guardado, por isso nada fica duplicado nem desatualizado.
     *
     * - `commitments`: os compromissos que assumiu (`accepted`, `answered`) e em que ainda pode
     *   agir (a mesma regra da pendência de `deadlineCounts`);
     * - `own`: os pedidos DELE ainda abertos, com o contexto em vigor.
     *
     * O dia de cada um é o do MOMENTO (E14-3), se existir, e senão o do PRAZO; sem nenhum dos
     * dois o pedido não tem lugar no calendário.
     *
     * @return array{commitments: \Illuminate\Database\Eloquent\Collection<int, CollaborationRequest>, own: \Illuminate\Database\Eloquent\Collection<int, CollaborationRequest>}
     */
    public function datedBetween(User $user, string $from, string $to): array
    {
        $inRange = fn (Builder $query) => $query->where(fn (Builder $dated) => $dated
            ->where(fn (Builder $moment) => $moment
                ->whereNotNull('moment_on')
                ->whereDate('moment_on', '>=', $from)
                ->whereDate('moment_on', '<=', $to))
            ->orWhere(fn (Builder $due) => $due
                ->whereNull('moment_on')
                ->whereNotNull('due_on')
                ->whereDate('due_on', '>=', $from)
                ->whereDate('due_on', '<=', $to)));

        // UMA consulta para as duas espécies (o Painel tem orçamento de consultas); a partição
        // faz-se a seguir, por quem pede.
        $closed = array_map(
            fn (CollaborationRequestStatus $status): string => $status->value,
            array_values(array_filter(CollaborationRequestStatus::cases(), fn (CollaborationRequestStatus $status): bool => $status->isClosed())),
        );

        $dated = CollaborationRequest::query()
            ->where(fn (Builder $either) => $either
                ->where(fn (Builder $commitment) => $commitment
                    ->where('assignee_id', $user->getKey())
                    ->where('requester_id', '!=', $user->getKey())
                    ->whereIn('status', [CollaborationRequestStatus::Accepted->value, CollaborationRequestStatus::Answered->value])
                    ->where(fn (Builder $holds) => $holds
                        ->where('recipient_type', '!=', CollaborationRecipientType::Accompaniers->value)
                        ->orWhereExists($this->holdingAccompaniment($user))))
                ->orWhere(fn (Builder $own) => $own
                    ->where('requester_id', $user->getKey())
                    ->whereNotIn('status', $closed)
                    ->where($this->requesterContextHolds($user))))
            ->tap($inRange)
            ->orderBy('id')
            ->get();

        $commitments = $dated->filter(fn (CollaborationRequest $request): bool => (int) $request->requester_id !== (int) $user->getKey())->values();
        $own = $dated->filter(fn (CollaborationRequest $request): bool => (int) $request->requester_id === (int) $user->getKey())->values();

        return ['commitments' => $commitments, 'own' => $own];
    }

    // ------------------------------------------------------------ a responsabilidade

    private function holdsResponsibility(User $user, CollaborationRequest $request): bool
    {
        return $this->areaGranted() && Accompaniment::query()
            ->current()
            ->forProfessional($user)
            ->where('student_id', $request->student_id)
            ->when($request->recipient_responsibility !== null, fn (Builder $query) => $query->holdingResponsibility((string) $request->recipient_responsibility?->value))
            ->exists();
    }

    /**
     * A subconsulta «o utilizador acompanha hoje o aluno do pedido, com a responsabilidade
     * pedida (ou qualquer uma, se o pedido não a indica)» — a mesma regra de
     * `holdsResponsibility`, sobre `Accompaniment::scopeCurrent`. Um acompanhamento pode ter
     * várias responsabilidades: vale quando a pedida está ENTRE as suas
     * (`Accompaniment::scopeHoldingResponsibility`).
     */
    private function holdingAccompaniment(User $user): \Illuminate\Database\Query\Builder
    {
        return Accompaniment::query()
            ->select(DB::raw(1))
            // Sem a área «Educação Especial e Inclusão» ninguém detém uma responsabilidade.
            ->when(! $this->areaGranted(), fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->current()
            ->forProfessional($user)
            ->whereColumn('accompaniments.student_id', 'collaboration_requests.student_id')
            ->where(fn (Builder $responsibility) => $responsibility
                ->whereNull('collaboration_requests.recipient_responsibility')
                ->orWhere(fn (Builder $held) => $held->holdingResponsibilityColumn('collaboration_requests.recipient_responsibility')))
            ->toBase();
    }

    /**
     * Quem detém hoje a responsabilidade competente para um aluno (sem quem pede) — para o
     * formulário mostrar a quem chega o pedido, e para recusar um destinatário vazio.
     *
     * @return Collection<int, Accompaniment>
     */
    public function holders(Student $student, ?string $responsibility, User $except): Collection
    {
        if (! $this->areaGranted()) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        return Accompaniment::query()
            ->current()
            ->where('student_id', $student->getKey())
            ->where('user_id', '!=', $except->getKey())
            ->when($responsibility !== null, fn (Builder $query) => $query->holdingResponsibility((string) $responsibility))
            ->with('professional:id,name')
            ->orderBy('id')
            ->get();
    }
}
