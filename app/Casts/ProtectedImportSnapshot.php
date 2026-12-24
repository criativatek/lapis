<?php

namespace App\Casts;

use ErrorException;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * The parsed backup a restore session works from (`data_imports.canonical_snapshot`),
 * kept ENCRYPTED at rest.
 *
 * It holds everything the restore will write: student names and numbers, observations,
 * the higher-education justifications. Until 0.332.2 it was a plain JSON column with no
 * limit on how long it stayed (`PruneDataImports` removed the upload, never this), which
 * made it a second, unencrypted copy of data the rest of the app only keeps encrypted.
 * Its lifetime is now bounded too: see PruneDataImports and DataImportStatus::isFinal().
 *
 * THE STORED FORM is a JSON string (`"lapis-enc:gz1:…"`), so the column stays a valid
 * JSON column with no migration — the same choice SealedReportContent made for
 * `reports.document`. The payload is the snapshot's JSON, deflated, then encrypted with
 * the application key: a backup compresses well, and the encrypted form must not be
 * larger than the plain one it replaces (MySQL's `max_allowed_packet` caps the column).
 *
 * READING IS TOLERANT of the old form: a row written before this cast — a plain JSON
 * object — is read exactly as before, so a session validated just before the upgrade can
 * still be confirmed within its window. It is never rewritten in place; the prune clears
 * it with the rest. A form this installation cannot open (another key) reads as NULL and
 * is logged by id only: ExecuteDataImport refuses to restore from a missing snapshot
 * instead of restoring nothing and calling it done.
 *
 * @implements CastsAttributes<array<string, mixed>|null, array<string, mixed>|null>
 */
final class ProtectedImportSnapshot implements CastsAttributes
{
    public const string PREFIX = 'lapis-enc:gz1:';

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        $decoded = json_decode((string) $value, true);

        if (! self::isSealed($decoded)) {
            // The pre-0.332.2 form: plain JSON, read as the `array` cast always did.
            return is_array($decoded) ? $decoded : null;
        }

        try {
            $inflated = gzinflate(Crypt::decryptString(substr((string) $decoded, strlen(self::PREFIX))));
        } catch (DecryptException|ErrorException) {
            // ErrorException: a payload that decrypts but does not inflate — Laravel
            // turns gzinflate()'s warning into one. Unreadable either way.
            $inflated = false;
        }

        if ($inflated === false) {
            Log::warning('data_import.snapshot_unreadable', ['data_import_id' => $model->getKey()]);

            return null;
        }

        $opened = json_decode($inflated, true);

        return is_array($opened) ? $opened : null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $deflated = gzdeflate((string) json_encode((array) $value));

        return (string) json_encode(self::PREFIX.Crypt::encryptString((string) $deflated));
    }

    /** Whether a stored value (already JSON-decoded) is the encrypted form. */
    public static function isSealed(mixed $decoded): bool
    {
        return is_string($decoded) && str_starts_with($decoded, self::PREFIX);
    }
}
