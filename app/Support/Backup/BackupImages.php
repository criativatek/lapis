<?php

namespace App\Support\Backup;

use App\Services\Documents\SchoolLogoService;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * AS FOTOGRAFIAS DOS ALUNOS E O LOGÓTIPO DA ESCOLA NA CÓPIA — por escolha expressa, desligada
 * por omissão (as fotografias de menores passam a circular no ficheiro).
 *
 * SEM MUDAR O ESQUEMA. As imagens são entradas próprias do ZIP, fora do `backup-lapis.json`:
 *
 *   imagens/indice.json                 o índice: que fotografia é de que aluno, e o logótipo,
 *                                       cada um com a soma SHA-256 dos seus bytes
 *   imagens/alunos/<ulid do aluno>.jpg  uma por aluno (jpg, png ou webp, como foi carregada)
 *   imagens/logotipo.png                o logótipo (png, jpg ou webp)
 *
 * Uma versão ANTERIOR da aplicação ignora as imagens se a cópia couber nos limites dela (500
 * entradas, 20 MB por entrada, 50 MB no total) e recusa a cópia se não couber; uma cópia sem
 * imagens não muda. Numa reposição de código para uma versão anterior, as cópias que não
 * couberem nesses limites só voltam a restaurar-se com esta.
 *
 * OS LIMITES. A folha de cálculo, o JSON e os PDF continuam dentro dos 50 MB que o restauro lê
 * (`ReadBackupUpload::MAX_TOTAL_UNCOMPRESSED_BYTES`); as imagens contam à parte, com os limites
 * dos carregamentos da aplicação — 5 MB por fotografia e 2 MB o logótipo — e um total próprio.
 * A exportação nunca escreve o que o restauro recusaria: o que não couber fica de fora e o
 * README diz quantas.
 *
 * AS REGRAS DOS CARREGAMENTOS. Ao restaurar, cada imagem é lida do ZIP só se o índice a nomear,
 * com o nome de um padrão fechado, com a soma certa, dentro do limite, e se os bytes forem mesmo
 * uma imagem JPEG, PNG ou WebP (o tipo lido dos bytes, não da extensão); o logótipo tem também
 * as dimensões que o carregamento exige (32 a 4000 píxeis de lado).
 */
final class BackupImages
{
    public const string DIRECTORY = 'imagens/';

    public const string INDEX_ENTRY = 'imagens/indice.json';

    public const string PHOTO_PATTERN = '#^imagens/alunos/[0-9a-hjkmnp-tv-z]{26}\.(jpg|png|webp)$#';

    public const string LOGO_PATTERN = '#^imagens/logotipo\.(jpg|png|webp)$#';

    /** The photo upload's own limit (StudentPhotoController: `max:5120`). */
    public const int MAX_PHOTO_BYTES = 5 * 1024 * 1024;

    public const int MAX_LOGO_BYTES = SchoolLogoService::MAX_KILOBYTES * 1024;

    /** Every image together: room for a few hundred photographs taken with a phone. */
    public const int MAX_TOTAL_BYTES = 300 * 1024 * 1024;

    public const int MAX_PHOTOS = 1500;

    public const int MAX_INDEX_BYTES = 1024 * 1024;

    /** @var array<int, string> IMAGETYPE_* => extension */
    private const array TYPES = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];

    public static function isImageEntry(string $name): bool
    {
        return str_starts_with($name, self::DIRECTORY);
    }

    /** Whether $name is one of the names an image entry may have (a closed pattern). */
    public static function isAllowedName(string $name): bool
    {
        // The folders themselves, as a ZIP remade with another program writes them.
        if ($name === self::DIRECTORY || $name === self::DIRECTORY.'alunos/') {
            return true;
        }

        return $name === self::INDEX_ENTRY || preg_match(self::PHOTO_PATTERN, $name) === 1 || preg_match(self::LOGO_PATTERN, $name) === 1;
    }

    public static function maxBytesOf(string $name): int
    {
        return match (true) {
            $name === self::INDEX_ENTRY => self::MAX_INDEX_BYTES,
            preg_match(self::LOGO_PATTERN, $name) === 1 => self::MAX_LOGO_BYTES,
            default => self::MAX_PHOTO_BYTES,
        };
    }

    /**
     * The extension for these bytes, read from the bytes themselves, or null when they are not
     * a JPEG, PNG or WebP image.
     */
    public static function extensionOf(string $bytes): ?string
    {
        $info = @getimagesizefromstring($bytes);

        return is_array($info) ? (self::TYPES[$info[2]] ?? null) : null;
    }

    /** The same, for a file on the disk, reading only its header. */
    public static function extensionOfFile(string $absolutePath): ?string
    {
        $info = @getimagesize($absolutePath);

        return is_array($info) ? (self::TYPES[$info[2]] ?? null) : null;
    }

    public static function isValidLogo(string $bytes): bool
    {
        $info = @getimagesizefromstring($bytes);

        return is_array($info)
            && isset(self::TYPES[$info[2]])
            && $info[0] >= 32 && $info[1] >= 32 && $info[0] <= 4000 && $info[1] <= 4000
            && strlen($bytes) <= self::MAX_LOGO_BYTES;
    }

    /**
     * Reads the images a backup ZIP carries into $directory (on the private disk), by the
     * rules above. Returns what was kept — never the bytes — and how many were refused.
     *
     * @param  array<string, true>  $studentUlids  the students the file carries (a photo of anyone else is refused)
     * @return array{photos: array<string, string>, logo: string|null, refused: int}
     */
    public static function extract(string $zipPath, string $directory, array $studentUlids): array
    {
        $kept = ['photos' => [], 'logo' => null, 'refused' => 0];
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true || $zip->locateName(self::INDEX_ENTRY) === false) {
            return $kept;
        }

        try {
            $index = json_decode((string) self::read($zip, self::INDEX_ENTRY), true);

            if (! is_array($index)) {
                return $kept;
            }

            $disk = Storage::disk('local');
            $read = 0;
            $rows = is_array($index['student_photos'] ?? null) ? array_slice($index['student_photos'], 0, self::MAX_PHOTOS + 1) : [];

            foreach ($rows as $photo) {
                $ulid = is_array($photo) ? ($photo['student_ulid'] ?? null) : null;
                // One photo per student, named after that student: a row repeated, or pointing at
                // another student's entry, is refused before anything is read.
                $named = is_string($ulid) && isset($studentUlids[$ulid]) && ! isset($kept['photos'][$ulid])
                    && is_string($photo['entry'] ?? null) && str_starts_with($photo['entry'], "imagens/alunos/{$ulid}.");
                $bytes = $named && $read < self::MAX_TOTAL_BYTES ? self::checked($zip, $photo, self::PHOTO_PATTERN, self::MAX_PHOTO_BYTES) : null;
                $extension = $bytes === null ? null : self::extensionOf($bytes);

                if ($bytes === null || $extension === null || count($kept['photos']) >= self::MAX_PHOTOS || $read + strlen($bytes) > self::MAX_TOTAL_BYTES) {
                    $kept['refused']++;

                    continue;
                }

                $read += strlen($bytes);
                $path = "{$directory}/{$ulid}.{$extension}";

                if (! $disk->put($path, $bytes)) {
                    throw new \RuntimeException('Não foi possível guardar uma imagem do backup.');
                }

                $kept['photos'][$ulid] = $path;
            }

            if (is_array($index['school_logo'] ?? null)) {
                $bytes = self::checked($zip, $index['school_logo'], self::LOGO_PATTERN, self::MAX_LOGO_BYTES);
                $extension = $bytes === null ? null : self::extensionOf($bytes);

                if ($bytes === null || $extension === null || ! self::isValidLogo($bytes)) {
                    $kept['refused']++;
                } else {
                    $path = "{$directory}/logotipo.{$extension}";

                    if (! $disk->put($path, $bytes)) {
                        throw new \RuntimeException('Não foi possível guardar uma imagem do backup.');
                    }

                    $kept['logo'] = $path;
                }
            }
        } finally {
            $zip->close();
        }

        return $kept;
    }

    /**
     * The bytes of an entry the index names, or null: a name outside the pattern, missing,
     * bigger than the limit (checked before reading), damaged, or whose SHA-256 is not the one
     * the index says.
     *
     * @param  mixed  $reference  an index row: `entry` and `sha256`
     */
    private static function checked(ZipArchive $zip, mixed $reference, string $pattern, int $limit): ?string
    {
        if (! is_array($reference) || ! is_string($reference['entry'] ?? null) || ! is_string($reference['sha256'] ?? null)) {
            return null;
        }

        $name = $reference['entry'];
        $stat = preg_match($pattern, $name) === 1 ? $zip->statName($name) : false;

        if ($stat === false || (int) $stat['size'] > $limit) {
            return null;
        }

        $bytes = self::read($zip, $name);

        return is_string($bytes) && hash_equals($reference['sha256'], hash('sha256', $bytes)) ? $bytes : null;
    }

    private static function read(ZipArchive $zip, string $name): string|false
    {
        set_error_handler(static fn (): bool => true);

        try {
            return $zip->getFromName($name);
        } finally {
            restore_error_handler();
        }
    }
}
