<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Http\Requests\Classroom\ClassroomItemRequest;
use App\Models\ClassroomItem;
use App\Models\ClassroomItemKind;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Os itens da Sala de Aula na CONTA (opção C): frases próprias, atividades, a leitura e a
 * mensagem de fecho. Da pessoa, em qualquer organização; só o dono os altera ou apaga
 * (ClassroomItemPolicy — 404 para qualquer outra pessoa). Pedidos JSON (fetch), com CSRF.
 *
 *  - `reading` e `closing` são únicos por pessoa: criar um segundo responde 409 com o que já
 *    existe;
 *  - `phrase` e `activity` têm um máximo por pessoa (ClassroomItemKind::limit) — 422;
 *  - alterar exige a revisão que o cliente viu: se outra janela ou dispositivo gravou
 *    entretanto, responde 409 com o item atual em vez de o sobrescrever.
 */
class ClassroomItemController extends Controller
{
    use RefusesDuringImpersonation;

    public function store(ClassroomItemRequest $request): JsonResponse
    {
        // Os textos são do professor: uma sessão de suporte não os escreve por ele.
        $this->refuseDuringImpersonation($request);

        $user = $this->user($request);
        $data = $request->validated();
        $kind = ClassroomItemKind::from($data['kind']);

        return DB::transaction(function () use ($user, $data, $kind): JsonResponse {
            // A linha da pessoa trancada: dois pedidos simultâneos nunca criam duas leituras
            // nem passam os dois o limite.
            User::query()->whereKey($user->getKey())->lockForUpdate()->first();

            // O mesmo pedido outra vez (a resposta perdeu-se): o item já existe.
            $clientKey = $data['client_key'] ?? null;

            if (is_string($clientKey) && $clientKey !== '') {
                $repeated = ClassroomItem::query()
                    ->where('user_id', $user->getKey())
                    ->where('client_key', $clientKey)
                    ->first();

                if ($repeated instanceof ClassroomItem && $repeated->kind === $kind) {
                    // Ninguém lhe mexeu desde a criação (revisão 1): aplica o conteúdo desta
                    // tentativa — entre o pedido perdido e a repetição o professor pode ter
                    // continuado a escrever. A revisão fica: é ainda a mesma criação.
                    if ($repeated->revision === 1) {
                        $repeated->forceFill($this->attributes($data))->save();

                        return response()->json(['item' => $repeated->toClassroomArray()]);
                    }

                    // Já foi alterado noutro sítio: não se sobrescreve; 409 com o atual.
                    return response()->json([
                        'message' => __('Este item foi alterado noutra janela ou dispositivo. Foi reposta a versão mais recente.'),
                        'item' => $repeated->toClassroomArray(),
                    ], 409);
                }
            }

            $mine = ClassroomItem::query()->where('user_id', $user->getKey())->where('kind', $kind->value);

            if ($kind->isSingleton()) {
                $existing = $mine->orderBy('id')->first();

                if ($existing instanceof ClassroomItem) {
                    return response()->json([
                        'message' => $kind === ClassroomItemKind::Reading
                            ? __('Já existe uma leitura guardada: altere-a em vez de criar outra.')
                            : __('Já existe uma mensagem de fecho guardada: altere-a em vez de criar outra.'),
                        'item' => $existing->toClassroomArray(),
                    ], 409);
                }
            }

            $limit = $kind->limit();

            if ($limit !== null && $mine->count() >= $limit) {
                throw ValidationException::withMessages(['kind' => $kind === ClassroomItemKind::Phrase
                    ? __('Chegou ao limite de :limit frases próprias: apague as que já não usa.', ['limit' => $limit])
                    : __('Chegou ao limite de :limit atividades: apague as que já não usa.', ['limit' => $limit]),
                ]);
            }

            $item = new ClassroomItem;
            $item->forceFill($this->attributes($data) + [
                'user_id' => $user->getKey(),
                'kind' => $kind,
                'revision' => 1,
                'client_key' => is_string($clientKey) && $clientKey !== '' ? $clientKey : null,
            ])->save();

            return response()->json(['item' => $item->toClassroomArray()], 201);
        });
    }

    public function update(ClassroomItemRequest $request, ClassroomItem $classroomItem): JsonResponse
    {
        // Os textos são do professor: uma sessão de suporte não os escreve por ele.
        $this->refuseDuringImpersonation($request);

        // A autorização (só o dono, 404 para os outros) já correu no pedido, antes da validação.
        $data = $request->validated();
        $seen = (int) $data['revision'];

        return DB::transaction(function () use ($classroomItem, $data, $seen): JsonResponse {
            $item = ClassroomItem::query()->whereKey($classroomItem->getKey())->lockForUpdate()->firstOrFail();

            if ($seen !== $item->revision) {
                return response()->json([
                    'message' => __('Este item foi alterado noutra janela ou dispositivo. Foi reposta a versão mais recente.'),
                    'item' => $item->toClassroomArray(),
                ], 409);
            }

            $item->forceFill($this->attributes($data) + ['revision' => $item->revision + 1])->save();

            return response()->json(['item' => $item->toClassroomArray()]);
        });
    }

    public function destroy(Request $request, ClassroomItem $classroomItem): Response|JsonResponse
    {
        // Os textos são do professor: uma sessão de suporte não os escreve por ele.
        $this->refuseDuringImpersonation($request);

        Gate::forUser($this->user($request))->authorize('delete', $classroomItem);

        // Com a revisão que a página viu (`?revision=`): se outro dispositivo alterou o item
        // entretanto, não se apaga em silêncio — 409 com o atual, e o professor decide.
        $seen = $request->query('revision');

        return DB::transaction(function () use ($classroomItem, $seen): Response|JsonResponse {
            $item = ClassroomItem::query()->whereKey($classroomItem->getKey())->lockForUpdate()->firstOrFail();

            if (is_string($seen) && ctype_digit($seen) && (int) $seen !== $item->revision) {
                return response()->json([
                    'message' => __('Este item foi alterado noutra janela ou dispositivo. Foi reposta a versão mais recente.'),
                    'item' => $item->toClassroomArray(),
                ], 409);
            }

            $item->delete();

            return response()->noContent();
        });
    }

    /**
     * Os campos editáveis, já validados. Os que o tipo não usa ficam nulos.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function attributes(array $data): array
    {
        return [
            'title' => $data['title'] ?? null,
            'body' => $data['body'] ?? null,
            'duration_minutes' => $data['duration_minutes'] ?? null,
            'ambient' => $data['ambient'] ?? null,
            'position' => $data['position'] ?? 0,
        ];
    }

    protected function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
