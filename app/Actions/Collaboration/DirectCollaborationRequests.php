<?php

namespace App\Actions\Collaboration;

use App\Actions\Accompaniments\Requests\TransitionCollaborationRequest;
use App\Models\CollaborationBlock;
use App\Models\CollaborationRelationship;
use App\Models\CollaborationRequestEventType;
use App\Models\CollaborationRequestKind;
use App\Models\CollaborationRequestStatus;
use App\Models\DirectCollaborationRequest;
use App\Models\DirectCollaborationRequestEvent;
use App\Models\DirectCollaborationRequestLink;
use App\Models\Instrument;
use App\Models\Intervention;
use App\Models\Student;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Accompaniment\CollaborationRequestAccess as Internal;
use App\Support\Collaboration\DirectCollaborationAccess;
use App\Support\Collaboration\PersonalCollaborationNotice;
use App\Support\Collaboration\PersonalCollaborationNotifier;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Criar um pedido direto entre contas pessoais e cada um dos seus gestos
 * (docs/colaboracao-entre-contas-pessoais.md, secções 3, 4 e 6).
 *
 * OS MESMOS ESTADOS, EVENTOS E GESTOS DOS PEDIDOS INTERNOS a um membro nomeado
 * (TransitionCollaborationRequest): a tabela das transições, as notas obrigatórias, a frase
 * determinística do prazo. Só o destinatário muda — uma pessoa, noutra conta — e por isso o
 * pedido vive no envelope (`direct_collaboration_requests`) e não numa organização.
 *
 * O ALUNO É OPCIONAL e, quando existe, é só a identificação mínima que quem pede escreveu; quem
 * pede pode alterá-la, acrescentá-la ou retirá-la enquanto o pedido não fecha (evento
 * `student_changed`, sem texto: a outra parte lê o valor novo no pedido).
 *
 * Avisos por email SEM CONTEÚDO: «tem um pedido» a quem recebe, ao criar; «tem uma resposta» a
 * quem pediu, a cada gesto de quem recebe. Auditoria só com ids e códigos.
 */
class DirectCollaborationRequests
{
    /** @var list<string> */
    private const NOTE_REQUIRED = [
        Internal::UNAVAILABLE, Internal::PROPOSE_ALTERNATIVE, Internal::ANSWER, Internal::FOLLOW_UP, Internal::CANCEL_COMMITMENT,
    ];

    /** @var list<string> os gestos de quem recebe: cada um avisa quem pediu */
    private const RECIPIENT_GESTURES = [
        Internal::ACCEPT, Internal::UNAVAILABLE, Internal::PROPOSE_ALTERNATIVE, Internal::ANSWER, Internal::COMPLETE, Internal::CANCEL_COMMITMENT,
    ];

    public const STUDENT_LABEL_MAX = 60;

    public function __construct(
        private readonly DirectCollaborationAccess $access,
        private readonly AuditLog $audit,
        private readonly PersonalCollaborationNotifier $notifier,
    ) {}

    /**
     * O MOMENTO (0.260.0), opcional: o dia e, se quiser, o intervalo de horas — no envelope, que as
     * duas partes leem. A LIGAÇÃO LOCAL (`$origin`, 0.260.0), opcional: o aluno, a medida e o
     * elemento de avaliação de onde o pedido parte, já autorizados pelo controlador — gravada na
     * organização em uso de quem pede (DirectCollaborationRequestLink), nunca no envelope.
     *
     * @param  array{kind: string, kind_other?: string|null, student_label?: string|null, purpose: string, observations?: string|null, strategies_tried?: string|null, due_on?: string|null, moment?: array{on: string, starts_at: string|null, ends_at: string|null}|null}  $data
     * @param  array{student: Student, intervention?: Intervention|null, instrument?: Instrument|null}|null  $origin
     */
    public function create(User $requester, CollaborationRelationship $relationship, array $data, ?array $origin = null): DirectCollaborationRequest
    {
        return DB::transaction(function () use ($requester, $relationship, $data, $origin): DirectCollaborationRequest {
            /** @var CollaborationRelationship $locked */
            $locked = CollaborationRelationship::query()->whereKey($relationship->getKey())->lockForUpdate()->firstOrFail();
            $locked->load(['userOne', 'userTwo']);

            if (! $locked->involves($requester) || ! $locked->isActive()) {
                abort(404);
            }

            $recipient = $locked->other($requester);

            if ($recipient->anonymized_at !== null || CollaborationBlock::between((int) $requester->getKey(), (int) $recipient->getKey())) {
                abort(404);
            }

            $request = new DirectCollaborationRequest;
            $request->forceFill([
                'relationship_id' => $locked->getKey(),
                'requester_id' => $requester->getKey(),
                'recipient_id' => $recipient->getKey(),
                'kind' => CollaborationRequestKind::from($data['kind']),
                'kind_other' => self::clean($data['kind_other'] ?? null),
                'student_label' => self::clean($data['student_label'] ?? null),
                'purpose' => self::clean($data['purpose']),
                'observations' => self::clean($data['observations'] ?? null),
                'strategies_tried' => self::clean($data['strategies_tried'] ?? null),
                'due_on' => $data['due_on'] ?? null,
                'moment_on' => $data['moment']['on'] ?? null,
                'moment_starts_at' => $data['moment']['starts_at'] ?? null,
                'moment_ends_at' => $data['moment']['ends_at'] ?? null,
                'status' => CollaborationRequestStatus::Sent,
                'status_changed_at' => now(),
            ])->save();

            if ($origin !== null) {
                $link = new DirectCollaborationRequestLink;
                $link->forceFill([
                    'direct_collaboration_request_id' => $request->getKey(),
                    'student_id' => $origin['student']->getKey(),
                    'intervention_id' => ($origin['intervention'] ?? null)?->getKey(),
                    'instrument_id' => ($origin['instrument'] ?? null)?->getKey(),
                ])->save();
            }

            $this->event($request, CollaborationRequestEventType::Created, null, CollaborationRequestStatus::Sent, $requester, null);

            $this->audit->recordPlatform('direct_collaboration_request.created', $requester, (string) __('Pedido de colaboração direto criado.'), [
                'request_id' => $request->getKey(),
                'relationship_id' => $locked->getKey(),
                'kind' => $request->kind->value,
                'has_student' => $request->student_label !== null,
                'has_due_on' => $request->due_on !== null,
                'has_moment' => $request->moment_on !== null,
                'has_origin' => $origin !== null,
            ]);

            $this->notifier->notify($recipient, PersonalCollaborationNotice::Request);

            return $request;
        });
    }

    /**
     * @param  array{on: string, starts_at: string|null, ends_at: string|null}|null  $moment  só em `change_moment`; nulo retira-o
     */
    public function apply(
        DirectCollaborationRequest $request,
        User $actor,
        string $action,
        ?string $note,
        ?CarbonInterface $dueOn = null,
        ?string $studentLabel = null,
        ?CarbonInterface $completedOn = null,
        ?array $moment = null,
    ): DirectCollaborationRequest {
        $note = self::clean($note);

        if (in_array($action, [Internal::CHANGE_DUE, Internal::CHANGE_MOMENT, DirectCollaborationAccess::CHANGE_STUDENT], true)) {
            $note = null;
        }

        if ($note === null && in_array($action, self::NOTE_REQUIRED, true)) {
            throw ValidationException::withMessages(['note' => (string) match ($action) {
                Internal::UNAVAILABLE => __('Indique o motivo da indisponibilidade.'),
                Internal::PROPOSE_ALTERNATIVE => __('Descreva a alternativa que propõe.'),
                Internal::ANSWER => __('Escreva a resposta.'),
                Internal::CANCEL_COMMITMENT => __('Indique o motivo por que cancela o compromisso.'),
                default => __('Escreva a nota de seguimento.'),
            }]);
        }

        return DB::transaction(function () use ($request, $actor, $action, $note, $dueOn, $studentLabel, $completedOn, $moment): DirectCollaborationRequest {
            /** @var DirectCollaborationRequest $locked */
            $locked = DirectCollaborationRequest::query()->whereKey($request->getKey())->lockForUpdate()->firstOrFail();

            if (! $this->access->may($actor, $locked, $action)) {
                throw new AuthorizationException((string) __('Este pedido não permite essa ação agora.'));
            }

            $from = $locked->status;
            [$to, $type] = $this->outcome($action, $from);
            $changes = [];
            $today = Carbon::now('Europe/Lisbon')->toDateString();

            if ($action === Internal::CHANGE_DUE) {
                $previous = $locked->due_on?->toDateString();
                $new = $dueOn?->toDateString();

                if ($previous === $new) {
                    throw ValidationException::withMessages(['due_on' => (string) ($new === null
                        ? __('Este pedido já não tem prazo.')
                        : __('O prazo indicado é o que o pedido já tem.'))]);
                }

                if ($new !== null && $new < $today) {
                    throw ValidationException::withMessages(['due_on' => (string) __('O prazo não pode ser anterior a hoje.')]);
                }

                $changes['due_on'] = $new;
                $note = TransitionCollaborationRequest::dueChangeNote($previous, $new);
            }

            if ($action === Internal::CHANGE_MOMENT) {
                $previous = $locked->moment();

                if ($previous === $moment) {
                    throw ValidationException::withMessages(['moment_on' => (string) ($moment === null
                        ? __('Este pedido já não tem momento.')
                        : __('O momento indicado é o que o pedido já tem.'))]);
                }

                if ($moment !== null && $moment['on'] < $today) {
                    throw ValidationException::withMessages(['moment_on' => (string) __('O momento não pode ser anterior a hoje.')]);
                }

                $changes['moment_on'] = $moment['on'] ?? null;
                $changes['moment_starts_at'] = $moment['starts_at'] ?? null;
                $changes['moment_ends_at'] = $moment['ends_at'] ?? null;
                $note = TransitionCollaborationRequest::momentChangeNote($previous, $moment);
            }

            if ($action === DirectCollaborationAccess::CHANGE_STUDENT) {
                $new = self::clean($studentLabel);

                if ($new === $locked->student_label) {
                    throw ValidationException::withMessages(['student_label' => (string) ($new === null
                        ? __('Este pedido já não identifica nenhum aluno.')
                        : __('A identificação indicada é a que o pedido já tem.'))]);
                }

                $changes['student_label'] = $new;
                // Sem texto livre: a outra parte lê o valor novo no próprio pedido.
                $note = (string) match (true) {
                    $locked->student_label === null => __('Identificação do aluno acrescentada.'),
                    $new === null => __('Identificação do aluno retirada.'),
                    default => __('Identificação do aluno alterada.'),
                };
            }

            if ($action === Internal::COMPLETE && $completedOn !== null) {
                if ($completedOn->toDateString() > $today) {
                    throw ValidationException::withMessages(['completed_on' => (string) __('A data em que a intervenção ocorreu não pode ser futura.')]);
                }

                $changes['completed_on'] = $completedOn->toDateString();
            }

            if ($to !== $from) {
                $changes['status'] = $to;
                $changes['status_changed_at'] = now();
            }

            $locked->forceFill($changes);
            $locked->isDirty() ? $locked->save() : $locked->touch();

            $this->event($locked, $type, $from, $to === $from ? null : $to, $actor, $note);

            $this->audit->recordPlatform('direct_collaboration_request.transitioned', $actor, (string) __('Pedido de colaboração direto alterado.'), [
                'request_id' => $locked->getKey(),
                'action' => $action,
                'from' => $from->value,
                'to' => $to->value,
                'has_note' => ! in_array($action, [Internal::CHANGE_DUE, Internal::CHANGE_MOMENT, DirectCollaborationAccess::CHANGE_STUDENT], true) && $note !== null,
                ...($action === Internal::CHANGE_DUE ? ['has_due_on' => $locked->due_on !== null] : []),
                ...($action === Internal::CHANGE_MOMENT ? ['has_moment' => $locked->moment_on !== null, 'has_moment_hours' => $locked->moment_starts_at !== null] : []),
                ...($action === DirectCollaborationAccess::CHANGE_STUDENT ? ['has_student' => $locked->student_label !== null] : []),
            ]);

            if (in_array($action, self::RECIPIENT_GESTURES, true)) {
                $this->notifier->notify($locked->requester()->first(), PersonalCollaborationNotice::Response);
            }

            return $locked;
        });
    }

    /**
     * @return array{0: CollaborationRequestStatus, 1: CollaborationRequestEventType}
     */
    private function outcome(string $action, CollaborationRequestStatus $from): array
    {
        return match ($action) {
            Internal::ACCEPT => [CollaborationRequestStatus::Accepted, CollaborationRequestEventType::Accepted],
            Internal::UNAVAILABLE => [CollaborationRequestStatus::Unavailable, CollaborationRequestEventType::Unavailable],
            Internal::PROPOSE_ALTERNATIVE => [CollaborationRequestStatus::AlternativeProposed, CollaborationRequestEventType::AlternativeProposed],
            Internal::ACCEPT_ALTERNATIVE => [CollaborationRequestStatus::Accepted, CollaborationRequestEventType::AlternativeAccepted],
            Internal::ANSWER => [CollaborationRequestStatus::Answered, CollaborationRequestEventType::Answered],
            Internal::COMPLETE => [CollaborationRequestStatus::Completed, CollaborationRequestEventType::Completed],
            Internal::WITHDRAW => [CollaborationRequestStatus::Withdrawn, CollaborationRequestEventType::Withdrawn],
            Internal::FOLLOW_UP => [$from, CollaborationRequestEventType::FollowUp],
            Internal::CANCEL_COMMITMENT => [CollaborationRequestStatus::Unavailable, CollaborationRequestEventType::CommitmentCancelled],
            Internal::CHANGE_DUE => [$from, CollaborationRequestEventType::DueChanged],
            Internal::CHANGE_MOMENT => [$from, CollaborationRequestEventType::MomentChanged],
            DirectCollaborationAccess::CHANGE_STUDENT => [$from, CollaborationRequestEventType::StudentChanged],
            default => throw new \InvalidArgumentException("Ação desconhecida: {$action}"),
        };
    }

    private function event(DirectCollaborationRequest $request, CollaborationRequestEventType $type, ?CollaborationRequestStatus $from, ?CollaborationRequestStatus $to, User $actor, ?string $note): void
    {
        $event = new DirectCollaborationRequestEvent;
        $event->forceFill([
            'direct_collaboration_request_id' => $request->getKey(),
            'type' => $type,
            'from_status' => $from,
            'to_status' => $to,
            'actor_id' => $actor->getKey(),
            'note' => $note,
            'occurred_at' => now(),
        ])->save();
    }

    public static function clean(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
