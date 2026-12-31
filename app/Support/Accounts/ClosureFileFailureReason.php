<?php

namespace App\Support\Accounts;

/**
 * Porque é que um ficheiro não saiu no encerramento de uma conta. Vocabulário fechado: é o que o
 * Backoffice mostra como causa técnica, sem nunca repetir a mensagem do disco.
 *
 * - `permission_denied`: o sistema de ficheiros recusou por falta de permissão (a pasta não
 *   permite escrita ao utilizador do processo, ou o disco disse «Permission denied»);
 * - `refused`: o disco respondeu que não eliminou, sem dizer porquê;
 * - `disk_error`: o disco lançou outra exceção (disco indisponível, por exemplo).
 */
enum ClosureFileFailureReason: string
{
    case PermissionDenied = 'permission_denied';
    case Refused = 'refused';
    case DiskError = 'disk_error';

    public function label(): string
    {
        return match ($this) {
            self::PermissionDenied => __('permissão negada'),
            self::Refused => __('o disco recusou a eliminação'),
            self::DiskError => __('erro do disco'),
        };
    }
}
