<?php

namespace App\Support\Import;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Short-lived, per-import scratch space for uploaded photos, on the private
 * `local` disk (never `public` — never web-reachable directly). No database
 * row backs this: the token is just a folder name. Deleted in full once the
 * import is confirmed or abandoned (docs/superpowers/specs/2026-07-28-*:
 * "o ficheiro carregado não é retido indefinidamente").
 */
class RosterImportTempStorage
{
    protected const ROOT = 'roster-imports';

    /**
     * Um token nasce SEMPRE ligado à turma para que foi emitido.
     *
     * A turma é argumento e não um `markClass()` à parte de propósito: quem
     * lê a pasta mais tarde tem de poder provar de quem ela é, e uma marca que
     * depende de o chamador se lembrar acaba esquecida — foi assim que dois
     * testes criaram tokens órfãos sem ninguém dar por isso.
     */
    public function newToken(int $classId): string
    {
        $token = (string) Str::uuid();

        $this->markClass($token, $classId);

        return $token;
    }

    public function storePhoto(string $token, int $index, string $bytes, string $extension): string
    {
        $relativePath = self::ROOT."/{$token}/{$index}.{$extension}";
        Storage::disk('local')->put($relativePath, $bytes);

        return $relativePath;
    }

    /**
     * Stamps $token with the class it was created for, so a later reader
     * (previewPhoto) can prove the token was actually issued for THIS class
     * before serving anything from it — a token alone identifies a folder,
     * never who it belongs to.
     */
    public function markClass(string $token, int $classId): void
    {
        Storage::disk('local')->put(self::ROOT."/{$token}/class_id", (string) $classId);
    }

    /** A pasta deste token ainda existe (não foi confirmada, abandonada nem apagada pelo prune). */
    public function exists(string $token): bool
    {
        return Storage::disk('local')->exists(self::ROOT."/{$token}/class_id");
    }

    public function belongsToClass(string $token, int $classId): bool
    {
        $stored = Storage::disk('local')->get(self::ROOT."/{$token}/class_id");

        return $stored !== null && (int) $stored === $classId;
    }

    /**
     * A pré-visualização tal como o servidor a construiu (linhas, fotografias, fluxo), para a
     * página de revisão viver num endereço GET: recarregar ou voltar a abrir o endereço mostra
     * a mesma revisão em vez de um 405 (N7, revisão crítica de 25/12/2026).
     *
     * São nomes, números de processo e datas de nascimento de alunos: ficam cifrados com a
     * chave da aplicação, na mesma pasta temporária das fotografias, e saem com ela — no
     * confirm(), ao desistir, ou pelo prune agendado.
     *
     * @param  array<string, mixed>  $preview
     */
    public function storePreview(string $token, array $preview): void
    {
        Storage::disk('local')->put(
            self::ROOT."/{$token}/preview",
            Crypt::encryptString(json_encode($preview, JSON_THROW_ON_ERROR)),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function readPreview(string $token): ?array
    {
        $sealed = Storage::disk('local')->get(self::ROOT."/{$token}/preview");

        if ($sealed === null) {
            return null;
        }

        try {
            $preview = json_decode(Crypt::decryptString($sealed), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }

        return is_array($preview) ? $preview : null;
    }

    public function readPhoto(string $relativePath): ?string
    {
        $contents = Storage::disk('local')->get($relativePath);

        return $contents === null ? null : $contents;
    }

    public function path(string $token): string
    {
        return self::ROOT."/{$token}";
    }

    public function delete(string $token): void
    {
        Storage::disk('local')->deleteDirectory($this->path($token));
    }
}
