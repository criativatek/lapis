<?php

namespace App\Services\Accompaniment;

use App\Models\CollaborationRequest;
use App\Models\Enrollment;
use App\Models\EnrollmentStatus;
use App\Models\Intervention;
use App\Models\InterventionTargetType;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Collaboration\DirectCollaborationOrigins;
use App\Support\Accompaniment\CollaborationRequestAccess;
use App\Support\Entitlements\Entitlements;
use App\Support\SupportSessions\ReservedAreas;
use Illuminate\Support\Collection;

/**
 * OS PEDIDOS DE COLABORAÇÃO A PARTIR DE UMA MEDIDA (0.262.0; docs/domain-model.md §10.23), na página
 * «Estratégias e Medidas»: de que alunos se pode pedir colaboração a partir de cada medida da
 * turma, e o estado dos pedidos que QUEM VÊ já fez a partir dela — internos e diretos.
 *
 * UM PEDIDO É SEMPRE SOBRE UM ALUNO (decisão E14-8): numa medida de um aluno é esse; numa de grupo
 * escolhe-se entre os participantes com inscrição ATIVA; uma medida para toda a turma não tem
 * pedido. As regras são as de CollaborationRequestAccess — leciona a turma sem ser observador, a
 * turma não está arquivada, pode criar pedidos nesta organização —, e a rota volta a decidir. Com um
 * pedido seu ainda aberto sobre o mesmo aluno e a mesma medida, dá lugar a «Ver pedido».
 *
 * Dos pedidos só sai o que é de quem vê: o tipo, o estado, a fase, o destinatário e o aluno — nunca
 * texto livre, nunca os pedidos de outros. Sem a capacidade «Colaboração», nada.
 */
final class MeasureCollaboration
{
    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly CollaborationRequestAccess $access,
        private readonly CollaborationRequestReader $reader,
        private readonly DirectCollaborationOrigins $direct,
    ) {}

    /**
     * `$class` nula: as medidas do acompanhamento de um aluno, que já têm a sua ligação «Pedir
     * colaboração» — só se juntam os estados.
     *
     * @param  Collection<int, Intervention>  $measures  as da turma, com `participants.student.identity`
     * @return array<string, array{students: list<array{name: string, href: string}>, requests: list<array<string, mixed>>}> por ulid da medida; só as que têm algo a mostrar
     */
    public function forMeasures(Collection $measures, User $user, ?SchoolClass $class = null): array
    {
        if ($measures->isEmpty() || ! $this->entitlements->canRead('collaboration')
            || ! ReservedAreas::canRead(ReservedAreas::COLLABORATION)) {
            // Em acesso técnico, os pedidos de colaboração são reservados: nem estados nem «Pedir colaboração».
            return [];
        }

        $ids = array_values($measures->map(fn (Intervention $measure): int => (int) $measure->getKey())->all());
        $context = $class !== null && $this->access->mayCreateRequests() && $this->access->mayRequestInClass($user, $class) ? $class : null;

        $internal = CollaborationRequest::query()
            ->where('requester_id', $user->getKey())
            ->whereIn('intervention_id', $ids)
            ->with(['student.identity', 'recipient:id,name'])
            ->orderBy('id')
            ->get()
            ->groupBy('intervention_id');
        $direct = $this->direct->forInterventions($user, $ids);

        $result = [];

        foreach ($measures as $measure) {
            $requests = [];

            foreach ($internal->get($measure->getKey(), []) as $request) {
                $requests[] = [
                    'href' => route('collaboration.requests.show', $request->ulid),
                    'kind_label' => $request->kindLabel(),
                    'status_label' => $request->status->label(),
                    'phase' => $request->status->phase(),
                    'counterpart' => $this->reader->recipientLabel($request, $user),
                    'student' => $request->student->identificationLabel(),
                    'student_id' => (int) $request->student_id,
                ];
            }

            $requests = [...$requests, ...($direct[(int) $measure->getKey()] ?? [])];
            $open = array_column(
                array_filter($requests, fn (array $row): bool => ! in_array($row['phase'], ['completed', 'closed'], true)),
                'student_id',
            );

            $students = $context !== null && ! $measure->status->isClosed() && $measure->target_type !== InterventionTargetType::SchoolClass
                ? array_values($measure->participants
                    ->filter(fn (Enrollment $enrollment): bool => $enrollment->status === EnrollmentStatus::Active
                        && (int) $enrollment->class_id === (int) $context->getKey()
                        && ! in_array((int) $enrollment->student_id, $open, true))
                    ->map(fn (Enrollment $enrollment): array => [
                        'name' => $enrollment->student->identificationLabel(),
                        'href' => route('collaboration.requests.create', ['student' => $enrollment->student->ulid, 'turma' => $context->ulid, 'medida' => $measure->ulid]),
                    ])->all())
                : [];

            if ($students !== [] || $requests !== []) {
                $result[$measure->ulid] = [
                    'students' => $students,
                    // O id do aluno serviu só para decidir: não vai para a página.
                    'requests' => array_map(fn (array $row): array => array_diff_key($row, ['student_id' => true]), $requests),
                ];
            }
        }

        return $result;
    }
}
