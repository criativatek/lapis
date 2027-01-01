<?php

namespace App\Support\Import\Backup;

use RuntimeException;

/**
 * The import was no longer open for confirmation when the restore obtained its lock: another confirmation of the
 * same import finished first (it is applied), or it was cancelled or failed meanwhile. Not a failure of THIS
 * request — nothing was written by it — so it never turns the import into «falhada».
 */
final class ImportNoLongerConfirmableException extends RuntimeException
{
    public static function make(): self
    {
        return new self((string) __('Esta importação já não pode ser confirmada.'));
    }
}
