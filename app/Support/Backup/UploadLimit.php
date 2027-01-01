<?php

namespace App\Support\Backup;

use App\Http\Controllers\DataImportController;

/**
 * O MAIOR FICHEIRO DE CÓPIA QUE ESTE SERVIDOR DEIXA CARREGAR NO RESTAURO.
 *
 * A aplicação aceita até `DataImportController::MAX_UPLOAD_KILOBYTES` (50 MB mais o total das
 * fotografias facultativas), mas o pedido só chega à aplicação se o PHP o deixar passar: o menor
 * de `upload_max_filesize` e `post_max_size`, lidos em tempo de execução, e — quando o operador o
 * diz na configuração (`lapis.backup.web_server_max_upload_mb`), porque o PHP não o consegue ver —
 * o limite do servidor web. Este é o limite que vale: o que a validação do carregamento usa, o que
 * a página de importação diz antes de enviar, e o que a exportação compara para avisar que uma
 * cópia grande demais não poderá ser reposta por aqui (continua a abrir fora da aplicação).
 */
final class UploadLimit
{
    /** Room the rest of a multipart request takes besides the file (fields, boundaries). */
    private const int FORM_OVERHEAD_BYTES = 64 * 1024;

    /** @var array<string, string>|null test seam: ini values as PHP would report them */
    private static ?array $ini = null;

    public static function bytes(): int
    {
        $limits = [DataImportController::MAX_UPLOAD_KILOBYTES * 1024];

        $upload = self::iniBytes(self::ini('upload_max_filesize'));
        if ($upload !== null) {
            $limits[] = $upload;
        }

        $post = self::iniBytes(self::ini('post_max_size'));
        if ($post !== null) {
            $limits[] = max(0, $post - self::FORM_OVERHEAD_BYTES);
        }

        $webServer = config('lapis.backup.web_server_max_upload_mb');
        if (is_numeric($webServer) && (int) $webServer > 0) {
            $limits[] = (int) $webServer * 1024 * 1024 - self::FORM_OVERHEAD_BYTES;
        }

        return max(0, min($limits));
    }

    public static function kilobytes(): int
    {
        return intdiv(self::bytes(), 1024);
    }

    /**
     * «99 MB», for a person. A limit is rounded down and the size of a file rounded up
     * (`$roundUp`), so that a file over the limit never reads as the same number as the limit.
     */
    public static function label(?int $bytes = null, bool $roundUp = false): string
    {
        $bytes ??= self::bytes();
        $round = $roundUp ? ceil(...) : floor(...);

        return $bytes >= 1024 * 1024
            ? number_format($round($bytes / (1024 * 1024)), 0, ',', ' ').' MB'
            : number_format(max(1, $round($bytes / 1024)), 0, ',', ' ').' KB';
    }

    /**
     * A php.ini size («100M», «1G», «512K», «1048576»), in bytes; null when it means no limit
     * (an empty value or 0, as `post_max_size = 0` does).
     */
    public static function iniBytes(string|false $value): ?int
    {
        $value = trim((string) $value);

        if ($value === '' || $value === '0') {
            return null;
        }

        $number = (float) $value;
        $unit = strtolower(substr($value, -1));

        $bytes = match ($unit) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };

        return $bytes > 0 ? (int) $bytes : null;
    }

    /**
     * For tests: the ini values to read instead of the real ones (`upload_max_filesize` and
     * `post_max_size` cannot be changed at run time). `null` goes back to the real ones.
     *
     * @param  array<string, string>|null  $values
     */
    public static function fakeIni(?array $values): void
    {
        self::$ini = $values;
    }

    private static function ini(string $key): string|false
    {
        if (self::$ini !== null) {
            return self::$ini[$key] ?? '';
        }

        // Under PHPUnit no request passes through the PHP upload limits (the files are built in
        // memory), and the CLI's own `upload_max_filesize` says nothing about the server: the
        // tests that are about the server's limit set it with `fakeIni()`.
        return app()->runningUnitTests() ? '' : ini_get($key);
    }
}
