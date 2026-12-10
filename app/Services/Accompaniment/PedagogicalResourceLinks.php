<?php

namespace App\Services\Accompaniment;

use App\Models\PedagogicalResource;
use App\Models\StudentGoal;
use App\Models\TimetableActivitySession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * As REFERÊNCIAS a recursos do banco de recursos e estratégias num objetivo individual ou numa
 * sessão do diário (E13, EE17; docs/domain-model.md §10.24) — a partilha contextual.
 *
 * O QUE SE PODE REFERIR (`resolve`): um recurso do próprio ou partilhado com a escola, por
 * arquivar. Um recurso privado de outra pessoa, de outra organização, desconhecido, ou arquivado e
 * ainda não referido ali responde «O recurso indicado não existe.» — nunca confirma que exista.
 * Uma referência que JÁ ESTAVA ali fica, seja qual for o estado do recurso (arquivado, deixou de
 * ser partilhado): mantê-la nunca é um erro; só se retira por um gesto expresso.
 *
 * O QUE SE LÊ (`forGoal`): quem lê o objetivo por inteiro vê, de cada recurso referido, o título,
 * o tipo e a ligação — por causa da referência, mesmo que o recurso seja privado de um colega.
 * Retirar a referência acaba com isso no pedido seguinte. Nas sessões, só o autor lê (como o
 * sumário e as etiquetas).
 */
final class PedagogicalResourceLinks
{
    public function __construct(private readonly PedagogicalResourceLibrary $library) {}

    /**
     * Os ids dos recursos pedidos, na ordem pedida, ou um 422 se algum não se pode referir.
     *
     * @param  list<string>  $ulids
     * @param  list<int>  $alreadyLinked  os ids já referidos no objetivo ou na sessão
     * @return list<int>
     */
    public function resolve(User $user, array $ulids, array $alreadyLinked = []): array
    {
        $wanted = array_values(array_unique(array_map('strval', $ulids)));

        if ($wanted === []) {
            return [];
        }

        if (count($wanted) > PedagogicalResource::LINKS_MAX) {
            throw ValidationException::withMessages([
                'resources' => __('Refira no máximo :max recursos.', ['max' => PedagogicalResource::LINKS_MAX]),
            ]);
        }

        $already = array_flip($alreadyLinked);
        $resources = PedagogicalResource::query()->whereIn('ulid', $wanted)->get()->keyBy('ulid');
        $ids = [];

        foreach ($wanted as $ulid) {
            $resource = $resources->get($ulid);

            $allowed = $resource instanceof PedagogicalResource && (
                isset($already[(int) $resource->getKey()])
                || (($resource->isOwnedBy($user) || $resource->isShared()) && ! $resource->isArchived() && $resource->title !== null)
            );

            if (! $allowed) {
                throw ValidationException::withMessages([
                    'resources' => __('O recurso indicado não existe.'),
                ]);
            }

            $ids[] = (int) $resource->getKey();
        }

        return $ids;
    }

    /**
     * Substitui as referências do objetivo pelas pedidas (`null` = não mexer). Devolve quantas se
     * acrescentaram e retiraram, para a auditoria.
     *
     * @param  list<string>|null  $ulids
     * @return array{added: int, removed: int}
     */
    public function syncGoal(StudentGoal $goal, User $user, ?array $ulids): array
    {
        if ($ulids === null) {
            return ['added' => 0, 'removed' => 0];
        }

        $current = $this->linkedToGoal($goal);
        $ids = $this->resolve($user, $ulids, $current);

        $removed = array_values(array_diff($current, $ids));
        $added = array_values(array_diff($ids, $current));

        if ($removed !== []) {
            DB::table('student_goal_resources')->where('student_goal_id', $goal->getKey())->whereIn('pedagogical_resource_id', $removed)->delete();
        }

        $now = now();

        foreach ($added as $id) {
            DB::table('student_goal_resources')->insertOrIgnore([
                'student_goal_id' => $goal->getKey(),
                'pedagogical_resource_id' => $id,
                'added_by' => $user->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return ['added' => count($added), 'removed' => count($removed)];
    }

    /**
     * Valida as referências pedidas para um objetivo ANTES de o gravar (um 422 nunca deixa um
     * objetivo meio gravado).
     *
     * @param  list<string>|null  $ulids
     */
    public function assertLinkableToGoal(User $user, ?array $ulids, ?StudentGoal $goal = null): void
    {
        if ($ulids !== null) {
            $this->resolve($user, $ulids, $goal === null ? [] : $this->linkedToGoal($goal));
        }
    }

    /**
     * Substitui as referências da sessão (`null` = não mexer). O autor é o da sessão. Devolve
     * quantas ficaram.
     *
     * @param  list<string>|null  $ulids
     */
    public function syncSession(TimetableActivitySession $session, ?array $ulids): int
    {
        $current = DB::table('timetable_activity_session_resources')
            ->where('timetable_activity_session_id', $session->getKey())
            ->orderBy('id')
            ->pluck('pedagogical_resource_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($ulids === null) {
            return count($current);
        }

        $author = $ulids === [] ? null : User::query()->find($session->user_id);

        if ($ulids !== [] && ! $author instanceof User) {
            throw ValidationException::withMessages(['resources' => __('O recurso indicado não existe.')]);
        }

        $ids = $author instanceof User ? $this->resolve($author, $ulids, array_values($current)) : [];
        $removed = array_values(array_diff($current, $ids));

        if ($removed !== []) {
            DB::table('timetable_activity_session_resources')->where('timetable_activity_session_id', $session->getKey())->whereIn('pedagogical_resource_id', $removed)->delete();
        }

        $now = now();

        foreach (array_diff($ids, $current) as $id) {
            DB::table('timetable_activity_session_resources')->insertOrIgnore([
                'timetable_activity_session_id' => $session->getKey(),
                'pedagogical_resource_id' => $id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return count($ids);
    }

    /**
     * O que quem lê o objetivo POR INTEIRO vê dos recursos referidos: título, tipo e ligação.
     * Quem chama decide se o lê por inteiro (StudentGoalReader).
     *
     * @return list<array<string, mixed>>
     */
    public function forGoal(StudentGoal $goal, User $viewer): array
    {
        return array_values($goal->resources()
            ->withoutGlobalScope('organization')
            ->where('pedagogical_resources.organization_id', $goal->organization_id)
            ->get()
            ->filter(fn (PedagogicalResource $resource): bool => $resource->title !== null)
            ->map(fn (PedagogicalResource $resource): array => $this->library->reference($resource, $viewer))
            ->values()
            ->all());
    }

    /**
     * @return list<int>
     */
    private function linkedToGoal(StudentGoal $goal): array
    {
        return array_values(DB::table('student_goal_resources')
            ->where('student_goal_id', $goal->getKey())
            ->orderBy('id')
            ->pluck('pedagogical_resource_id')
            ->map(fn ($id): int => (int) $id)
            ->all());
    }
}
