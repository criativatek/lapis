<?php

namespace App\Services\Collaboration;

use App\Models\DirectCollaborationRequest;
use App\Models\DirectCollaborationRequestLink;
use App\Models\Instrument;
use App\Models\Student;
use App\Models\User;
use App\Support\Collaboration\PersonalCollaboration;
use App\Support\Entitlements\Entitlements;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * OS PEDIDOS DIRETOS NOS CONTEXTOS DE ORIGEM (0.260.0; docs/colaboracao-entre-contas-pessoais.md,
 * «Integração nos contextos (0.260.0)»; docs/domain-model.md §10.23): para QUEM PEDIU, o estado
 * dos pedidos diretos que fez a partir de um aluno, de uma medida ou de um elemento de avaliação.
 *
 * LÊ-SE SÓ A LIGAÇÃO LOCAL (DirectCollaborationRequestLink), que vive na organização de quem pede
 * e se lê pelo âmbito da organização em uso: noutra organização não há nada. E só os pedidos de que
 * QUEM LÊ É QUEM PEDIU — quem recebe nunca chega a uma ligação, nem aqui nem em lado nenhum.
 *
 * Desligada a chave (`lapis.personal_collaboration_enabled`), ou sem participar, não se devolve
 * nada e cada página fica como era. Das linhas só sai o tipo, o estado, a fase, o nome do colega e a
 * ligação para o pedido — nunca texto livre.
 */
final class DirectCollaborationOrigins
{
    public function __construct(
        private readonly PersonalCollaboration $collaboration,
        private readonly Entitlements $entitlements,
    ) {}

    public function applies(User $user): bool
    {
        return $this->collaboration->participates($user);
    }

    /**
     * Os pedidos diretos que quem lê fez a partir deste aluno (ficha, «Evolução do aluno»).
     *
     * @return list<array{href: string, kind_label: string, status_label: string, phase: string, counterpart: string}>
     */
    public function forStudent(User $user, Student $student): array
    {
        if (! $this->applies($user)) {
            return [];
        }

        return $this->rows($this->links($user)->where('student_id', $student->getKey())->get());
    }

    /**
     * Por id de medida: os pedidos diretos que quem lê fez a partir de cada uma, com o aluno de cada
     * pedido (uma medida de grupo tem vários). `student_id` é para quem chama decidir, no servidor.
     *
     * @param  list<int>  $interventionIds
     * @return array<int, list<array{href: string, kind_label: string, status_label: string, phase: string, counterpart: string, student: string, student_id: int}>>
     */
    public function forInterventions(User $user, array $interventionIds): array
    {
        if ($interventionIds === [] || ! $this->applies($user)) {
            return [];
        }

        $byMeasure = [];

        foreach ($this->links($user)->whereIn('intervention_id', $interventionIds)->with('student.identity')->get() as $link) {
            $byMeasure[(int) $link->intervention_id][] = $this->row($link) + [
                'student' => $link->student->identificationLabel(),
                'student_id' => (int) $link->student_id,
            ];
        }

        return $byMeasure;
    }

    /**
     * Por id de aluno: os pedidos diretos que quem lê fez a partir deste elemento de avaliação.
     *
     * @param  list<int>  $studentIds
     * @return array<int, list<array{href: string, kind_label: string, status_label: string, phase: string, counterpart: string}>>
     */
    public function forInstrument(User $user, Instrument $instrument, array $studentIds): array
    {
        if ($studentIds === [] || ! $this->applies($user)) {
            return [];
        }

        return array_map(
            fn (Collection $links): array => $this->rows($links),
            $this->links($user)->where('instrument_id', $instrument->getKey())->whereIn('student_id', $studentIds)->get()->groupBy('student_id')->all(),
        );
    }

    /**
     * Na página de um pedido direto, para QUEM O FEZ e só na organização onde o ligou: o aluno, a
     * medida e o elemento de onde partiu. Nulo para quem recebe, sem ligação, ou noutra organização.
     *
     * @return array{student: string, measure: string|null, instrument: array{label: string, href: string|null}|null}|null
     */
    public function forRequest(DirectCollaborationRequest $request, User $viewer): ?array
    {
        if ((int) $request->requester_id !== (int) $viewer->getKey() || ! $this->applies($viewer)) {
            return null;
        }

        /** @var DirectCollaborationRequestLink|null $link */
        $link = DirectCollaborationRequestLink::query()
            ->where('direct_collaboration_request_id', $request->getKey())
            ->with(['student.identity', 'intervention', 'instrument.schoolClass'])
            ->first();

        if ($link === null || $link->student === null) {
            return null;
        }

        $instrument = $link->instrument;

        return [
            'student' => $link->student->identificationLabel(),
            'measure' => $link->intervention?->displayTitle(),
            'instrument' => $instrument === null ? null : [
                'label' => $instrument->title.' · '.$instrument->applied_on->format('d/m/Y'),
                'href' => $this->entitlements->canRead('instruments') && Gate::forUser($viewer)->allows('view', $instrument->schoolClass)
                    ? route('instruments.show', $instrument->ulid)
                    : null,
            ],
        ];
    }

    /**
     * @return Builder<DirectCollaborationRequestLink>
     */
    private function links(User $user): Builder
    {
        return DirectCollaborationRequestLink::query()
            ->whereHas('request', fn (Builder $request) => $request->where('requester_id', $user->getKey()))
            ->with(['request:id,ulid,kind,kind_other,status,recipient_id', 'request.recipient:id,name'])
            ->orderBy('id');
    }

    /**
     * @param  Collection<int, DirectCollaborationRequestLink>  $links
     * @return list<array{href: string, kind_label: string, status_label: string, phase: string, counterpart: string}>
     */
    private function rows(Collection $links): array
    {
        return array_values($links->map(fn (DirectCollaborationRequestLink $link): array => $this->row($link))->all());
    }

    /**
     * @return array{href: string, kind_label: string, status_label: string, phase: string, counterpart: string}
     */
    private function row(DirectCollaborationRequestLink $link): array
    {
        return [
            'href' => route('personal-collaboration.requests.show', $link->request->ulid),
            'kind_label' => $link->request->kindLabel(),
            'status_label' => $link->request->status->label(),
            'phase' => $link->request->status->phase(),
            'counterpart' => $link->request->recipient->name,
        ];
    }
}
