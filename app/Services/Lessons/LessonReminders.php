<?php

namespace App\Services\Lessons;

use App\Models\Lesson;
use App\Models\LessonReminder;
use App\Models\User;

/**
 * «Lembretes pessoais das aulas» (issue #76) — A UMA SÓ PORTA.
 *
 * Um lembrete pertence a UM professor numa aula. Toda a leitura e escrita do
 * texto passa por aqui, e é esta classe — e só ela — que decide quem o recebe:
 * o próprio titular, nunca «todos». Ninguém mais o vê: nem um coprofessor, nem
 * um observador, nem o dono da organização, nem a direção; e nunca entra num
 * relatório nem no contexto enviado a uma IA.
 *
 * `lessonHasAny`/`lessonIdsWithAny` são a exceção declarada: respondem só «esta
 * aula tem lembretes de alguém?» (para regras estruturais, como «esta aula leva
 * planeamento?» ou «a aula pode ser retirada?») e nunca devolvem texto.
 *
 * `take`/`put` existem só para o deslocamento do planeamento
 * (ShiftLessonPlanning): os lembretes de todos descem com a aula, cada um com o
 * seu titular, sem nunca passarem pelas mãos de quem desloca.
 *
 * Gravar não sobe `lessons.summary_version`: o lembrete é pessoal, e a edição de
 * um professor não pode invalidar o formulário do colega.
 */
final class LessonReminders
{
    /**
     * O lembrete do próprio, ou null.
     */
    public function for(Lesson $lesson, User $user): ?string
    {
        $body = LessonReminder::query()
            ->where('lesson_id', $lesson->getKey())
            ->where('user_id', $user->getKey())
            ->value('body');

        return is_string($body) && trim($body) !== '' ? $body : null;
    }

    /**
     * Os lembretes do próprio em várias aulas, por id de aula.
     *
     * @param  iterable<int>  $lessonIds
     * @return array<int, string>
     */
    public function forMany(iterable $lessonIds, User $user): array
    {
        $ids = [];

        foreach ($lessonIds as $lessonId) {
            $ids[] = $lessonId;
        }

        if ($ids === []) {
            return [];
        }

        $found = [];

        foreach (LessonReminder::query()
            ->whereIn('lesson_id', $ids)
            ->where('user_id', $user->getKey())
            ->get(['lesson_id', 'body']) as $reminder) {
            if (trim($reminder->body) !== '') {
                $found[(int) $reminder->lesson_id] = $reminder->body;
            }
        }

        return $found;
    }

    /**
     * Grava (ou limpa, com vazio) o lembrete do próprio.
     */
    public function save(Lesson $lesson, User $user, ?string $body): void
    {
        $existing = LessonReminder::query()
            ->where('lesson_id', $lesson->getKey())
            ->where('user_id', $user->getKey())
            ->lockForUpdate()
            ->first();

        if ($body === null || trim($body) === '') {
            $existing?->delete();

            return;
        }

        if ($existing === null) {
            LessonReminder::query()->create([
                'lesson_id' => $lesson->getKey(),
                'user_id' => $user->getKey(),
                'body' => $body,
            ]);

            return;
        }

        if ($existing->body !== $body) {
            $existing->body = $body;
            $existing->save();
        }
    }

    /**
     * Esta aula tem lembretes de ALGUÉM (incluindo sem titular)? Nunca devolve texto.
     */
    public function lessonHasAny(Lesson|int $lesson): bool
    {
        return LessonReminder::query()
            ->where('lesson_id', $lesson instanceof Lesson ? $lesson->getKey() : $lesson)
            ->exists();
    }

    /**
     * Destas aulas, as que têm lembretes de alguém — os ids, nunca o texto.
     *
     * @param  array<int, int>  $lessonIds
     * @return list<int>
     */
    public function lessonIdsWithAny(array $lessonIds): array
    {
        if ($lessonIds === []) {
            return [];
        }

        return array_values(LessonReminder::query()
            ->whereIn('lesson_id', $lessonIds)
            ->distinct()
            ->pluck('lesson_id')
            ->map(fn ($lessonId): int => (int) $lessonId)
            ->all());
    }

    /**
     * Retira TODOS os lembretes da aula (lidos com bloqueio) e devolve o que é
     * preciso para os recriar noutra. Só para o deslocamento do planeamento.
     *
     * @return list<array{ulid: string, organization_id: int, user_id: int|null, body: string, created_at: mixed, updated_at: mixed}>
     */
    public function take(Lesson $lesson): array
    {
        $taken = [];

        foreach (LessonReminder::query()->where('lesson_id', $lesson->getKey())->orderBy('id')->lockForUpdate()->get() as $reminder) {
            $taken[] = [
                'ulid' => $reminder->ulid,
                'organization_id' => (int) $reminder->organization_id,
                'user_id' => $reminder->user_id === null ? null : (int) $reminder->user_id,
                'body' => $reminder->body,
                'created_at' => $reminder->created_at,
                'updated_at' => $reminder->updated_at,
            ];

            $reminder->delete();
        }

        return $taken;
    }

    /**
     * Recria na aula de destino os lembretes retirados por `take`, preservando
     * ulid, titular, texto e datas. Se o mesmo titular já tiver lembrete lá (não
     * deveria acontecer), os textos juntam-se: nunca se perde texto nem se viola
     * o unique.
     *
     * @param  list<array{ulid: string, organization_id: int, user_id: int|null, body: string, created_at: mixed, updated_at: mixed}>  $reminders
     */
    public function put(Lesson $lesson, array $reminders): void
    {
        foreach ($reminders as $taken) {
            $existing = LessonReminder::query()
                ->where('lesson_id', $lesson->getKey())
                ->when(
                    $taken['user_id'] === null,
                    fn ($query) => $query->whereNull('user_id'),
                    fn ($query) => $query->where('user_id', $taken['user_id']),
                )
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                $existing->body = $existing->body."\n\n".$taken['body'];
                $existing->save();

                continue;
            }

            $reminder = new LessonReminder;
            $reminder->forceFill([
                'ulid' => $taken['ulid'],
                'organization_id' => $taken['organization_id'],
                'lesson_id' => $lesson->getKey(),
                'user_id' => $taken['user_id'],
                'body' => $taken['body'],
                'created_at' => $taken['created_at'],
                'updated_at' => $taken['updated_at'],
            ]);
            $reminder->timestamps = false;
            $reminder->save();
        }
    }
}
