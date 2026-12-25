<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Http\Requests\Classroom\UpdateClassroomSettingsRequest;
use App\Models\ClassroomSetting;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * As preferências da Sala de Aula na CONTA (opção C): sempre a linha da própria pessoa, em
 * qualquer organização — nunca a de outra. Pedido JSON (fetch), com CSRF.
 *
 * Concorrência otimista: o cliente diz que revisão viu por último. Se entretanto outra janela
 * ou outro dispositivo gravou, responde 409 com o estado atual em vez de o sobrescrever.
 */
class ClassroomSettingsController extends Controller
{
    use RefusesDuringImpersonation;

    public function update(UpdateClassroomSettingsRequest $request): JsonResponse
    {
        // Os textos são do professor: uma sessão de suporte não os escreve por ele.
        $this->refuseDuringImpersonation($request);

        $user = $request->user();
        abort_unless($user instanceof User, 403);

        /** @var array<string, mixed> $preferences */
        $preferences = $request->validated('preferences');
        $seen = (int) $request->validated('revision');

        return DB::transaction(function () use ($user, $preferences, $seen): JsonResponse {
            // A linha da pessoa trancada: dois pedidos simultâneos (a primeira gravação
            // incluída, quando ainda não há linha) nunca passam os dois com a mesma revisão.
            User::query()->whereKey($user->getKey())->lockForUpdate()->first();

            $setting = ClassroomSetting::query()->where('user_id', $user->getKey())->first();
            $current = $setting->revision ?? 0;

            if ($seen !== $current) {
                return response()->json([
                    'message' => __('As preferências da Sala de Aula foram alteradas noutra janela ou dispositivo. Foram repostas as mais recentes.'),
                    'preferences' => $setting?->preferences,
                    'revision' => $current,
                ], 409);
            }

            $setting ??= new ClassroomSetting;
            $setting->forceFill([
                'user_id' => $user->getKey(),
                'preferences' => $preferences,
                'revision' => $current + 1,
            ])->save();

            return response()->json([
                'preferences' => $setting->preferences,
                'revision' => $setting->revision,
            ]);
        });
    }
}
