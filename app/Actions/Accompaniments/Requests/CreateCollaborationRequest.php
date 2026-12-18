<?php

namespace App\Actions\Accompaniments\Requests;

use App\Models\Accompaniment;
use App\Models\AccompanimentResponsibility;
use App\Models\CollaborationRecipientType;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestEvent;
use App\Models\CollaborationRequestEventType;
use App\Models\CollaborationRequestKind;
use App\Models\CollaborationRequestStatus;
use App\Models\Instrument;
use App\Models\Intervention;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/**
 * Cria um pedido de colaboração (E14). O controlador já resolveu e validou tudo no âmbito
 * da organização: o aluno (que quem pede alcança), o contexto (a turma que leciona sem ser
 * observador, ou o seu acompanhamento vigente), o destinatário. Aqui só se escreve — o
 * pedido e o seu primeiro evento, numa transação — e se audita SEM TEXTO NEM NOMES.
 *
 * Um pedido interno nasce `sent` (fica à espera de quem recebe); um externo (conta
 * pessoal) nasce `prepared`: a aplicação não envia nada, quem pede marca-o enviado
 * quando o enviar por fora.
 */
class CreateCollaborationRequest
{
    public function __construct(protected AuditLog $audit) {}

    /**
     * @param  array{kind: CollaborationRequestKind, kind_other?: ?string, purpose: string, observations: ?string, strategies_tried: ?string, due_on: ?string, recipient_type: CollaborationRecipientType, recipient: ?User, recipient_responsibility: ?AccompanimentResponsibility, external_recipient: ?string, intervention: ?Intervention, instrument?: ?Instrument, moment?: array{on: string, starts_at: string|null, ends_at: string|null}|null}  $data
     */
    public function create(Student $student, SchoolClass|Accompaniment $context, User $requester, array $data): CollaborationRequest
    {
        return DB::transaction(function () use ($student, $context, $requester, $data): CollaborationRequest {
            $status = $data['recipient_type'] === CollaborationRecipientType::External
                ? CollaborationRequestStatus::Prepared
                : CollaborationRequestStatus::Sent;

            $request = new CollaborationRequest;
            $request->forceFill([
                'student_id' => $student->getKey(),
                'requester_id' => $requester->getKey(),
                'context_class_id' => $context instanceof SchoolClass ? $context->getKey() : null,
                'context_accompaniment_id' => $context instanceof Accompaniment ? $context->getKey() : null,
                'intervention_id' => $data['intervention']?->getKey(),
                'instrument_id' => ($data['instrument'] ?? null)?->getKey(),
                'kind' => $data['kind'],
                'kind_other' => $data['kind_other'] ?? null,
                'recipient_type' => $data['recipient_type'],
                'recipient_id' => $data['recipient']?->getKey(),
                'recipient_responsibility' => $data['recipient_responsibility'],
                'external_recipient' => $data['external_recipient'],
                'purpose' => $data['purpose'],
                'observations' => $data['observations'],
                'strategies_tried' => $data['strategies_tried'],
                'due_on' => $data['due_on'],
                // O momento (E14-3): o dia e, opcionalmente, as horas.
                'moment_on' => $data['moment']['on'] ?? null,
                'moment_starts_at' => $data['moment']['starts_at'] ?? null,
                'moment_ends_at' => $data['moment']['ends_at'] ?? null,
                'status' => $status,
                'status_changed_at' => now(),
            ])->save();

            $event = new CollaborationRequestEvent;
            $event->forceFill([
                'collaboration_request_id' => $request->getKey(),
                'type' => CollaborationRequestEventType::Created,
                'from_status' => null,
                'to_status' => $status,
                'actor_id' => $requester->getKey(),
                'note' => null,
                'occurred_at' => now(),
            ])->save();

            $this->audit->record(
                'collaboration_request.created',
                $request,
                causer: $requester,
                summary: __('Pedido de colaboração criado.'),
                properties: [
                    'kind' => $data['kind']->value,
                    'recipient_type' => $data['recipient_type']->value,
                    'recipient_id' => $data['recipient']?->getKey(),
                    'recipient_responsibility' => $data['recipient_responsibility']?->value,
                    'context' => $context instanceof SchoolClass ? 'class' : 'accompaniment',
                    'student_id' => $student->getKey(),
                    'has_due_on' => $data['due_on'] !== null,
                    'has_moment' => ($data['moment'] ?? null) !== null,
                    'from_measure' => $data['intervention'] !== null,
                    'from_instrument' => ($data['instrument'] ?? null) !== null,
                    'instrument_id' => ($data['instrument'] ?? null)?->getKey(),
                ],
            );

            return $request;
        });
    }
}
