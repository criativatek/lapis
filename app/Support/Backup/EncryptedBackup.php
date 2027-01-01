<?php

namespace App\Support\Backup;

use App\Support\Import\Backup\BackupValidationException;
use RuntimeException;
use ZipArchive;

/**
 * A CÓPIA DE SEGURANÇA CIFRADA — um formato aberto, que se abre sem a Lapispro.
 *
 * PORQUÊ ESTE FORMATO. A cópia tem de se poder abrir mesmo que o serviço deixe de existir,
 * com ferramentas comuns e auditadas. O mais simples e robusto é o ZIP com AES-256 (WinZip
 * AE-2), que o 7-Zip, o PeaZip, o WinZip, o Keka e o `7z` de Linux abrem, e que o PHP escreve
 * e lê pela libzip. Um contentor libsodium próprio seria mais forte na derivação da chave, mas
 * obrigaria a instalar uma ferramenta nossa para abrir a cópia.
 *
 * O FICHEIRO QUE O PROFESSOR DESCARREGA é um ZIP sem cifra com três entradas:
 *
 *   LEIA-ME.txt                    como abrir, sem dados pessoais
 *   copia-cifrada.zip              ZIP com AES-256, cuja palavra-passe é a CHAVE DE RECUPERAÇÃO;
 *                                  leva uma só entrada, `copia-lapispro.zip` — a cópia normal,
 *                                  inteira (folha de cálculo, JSON, PDF, README) —, para que nem
 *                                  os nomes dos ficheiros de dentro fiquem à vista
 *   abrir-com-palavra-passe.zip    ZIP com AES-256, cuja palavra-passe é a do PROFESSOR; leva
 *                                  `chave-de-recuperacao.txt`
 *
 * Duas portas para a mesma cópia: com a chave de recuperação abre-se `copia-cifrada.zip`
 * diretamente; com a palavra-passe abre-se `abrir-com-palavra-passe.zip`, lê-se a chave de
 * recuperação e abre-se `copia-cifrada.zip` com ela. Os dados são cifrados uma só vez.
 *
 * A CHAVE DE RECUPERAÇÃO é aleatória (40 símbolos base32: 38 ao acaso, 190 bits, e 2 de
 * controlo, que recusam uma chave mal escrita), gerada no momento ou trazida pelo professor de
 * uma cópia anterior, e mostrada uma vez. Como é a palavra-passe dos dados e tem 190 bits, a derivação fraca do formato (PBKDF2-SHA1 com 1000 iterações) não a
 * enfraquece. A porta da palavra-passe é tão forte como a palavra-passe: por isso se exigem
 * pelo menos 12 caracteres, sem acentos (o 7-Zip para Windows lê a palavra-passe na página de
 * códigos do sistema, e uma palavra-passe com «ç» ou «ã» deixaria de abrir fora do Lapispro).
 * Reutilizar a chave em várias cópias liga-as todas: a palavra-passe mais fraca abre-as.
 *
 * INTEGRIDADE: o AE-2 autentica cada entrada (HMAC-SHA1 com uma chave derivada da
 * palavra-passe). Uma cópia alterada ou danificada é recusada, não lida pela metade. Só se aceita
 * a forma exata que esta classe escreve: as três entradas exteriores (os dois ZIP guardados sem
 * compressão, para nada se expandir antes de o segredo ser verificado), e dentro de cada uma uma
 * só entrada com AES-256 — nunca em claro nem com a cifra antiga do ZIP.
 *
 * NADA DISTO É GUARDADO: a palavra-passe e a chave de recuperação passam pela memória do
 * servidor no momento de cifrar (ou de restaurar) e não ficam na base de dados, nos registos
 * nem no ficheiro em claro, que é apagado logo a seguir a ser cifrado.
 */
final class EncryptedBackup
{
    public const string DATA_ENTRY = 'copia-cifrada.zip';

    public const string PASSWORD_ENTRY = 'abrir-com-palavra-passe.zip';

    public const string README_ENTRY = 'LEIA-ME.txt';

    public const string INNER_ENTRY = 'copia-lapispro.zip';

    public const string KEY_ENTRY = 'chave-de-recuperacao.txt';

    public const int MIN_PASSWORD_LENGTH = 12;

    /** 7-Zip for Windows cuts a longer password. */
    public const int MAX_PASSWORD_LENGTH = 99;

    /** Crockford base32 — no I, L, O or U, so nothing reads as another symbol. */
    private const string ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public static function supported(): bool
    {
        return defined(ZipArchive::class.'::EM_AES_256')
            && ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256, true)
            && ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256, false);
    }

    /**
     * A new recovery key: eight groups of five symbols — 38 random (190 bits) and two check
     * symbols, so that a key typed with a mistake is refused instead of sealing a copy with it.
     */
    public static function newRecoveryKey(): string
    {
        $symbols = '';

        for ($index = 0; $index < 38; $index++) {
            $symbols .= self::ALPHABET[random_int(0, 31)];
        }

        return implode('-', str_split($symbols.self::checkSymbols($symbols), 5));
    }

    /**
     * The canonical form of a recovery key typed by a person (spaces, lower case and the
     * symbols that read alike are forgiven), or null when it is not one — wrong length, a
     * symbol outside the alphabet, or check symbols that do not match (a typing mistake).
     */
    public static function normalizeRecoveryKey(#[\SensitiveParameter] string $typed): ?string
    {
        $symbols = strtr(strtoupper(preg_replace('/[\s-]+/', '', $typed) ?? ''), ['O' => '0', 'I' => '1', 'L' => '1']);

        if (strlen($symbols) !== 40 || strspn($symbols, self::ALPHABET) !== 40) {
            return null;
        }

        if (! hash_equals(self::checkSymbols(substr($symbols, 0, 38)), substr($symbols, 38))) {
            return null;
        }

        return implode('-', str_split($symbols, 5));
    }

    /** Two symbols (10 bits) from a hash of the other 38: one typing mistake in 1024 passes. */
    private static function checkSymbols(string $symbols): string
    {
        $hash = hash('sha256', $symbols, true);
        $bits = (ord($hash[0]) << 2) | (ord($hash[1]) >> 6);

        return self::ALPHABET[($bits >> 5) & 31].self::ALPHABET[$bits & 31];
    }

    /**
     * Wraps a plain backup ZIP into the encrypted package, at $packagePath.
     */
    public static function seal(string $plainZipPath, string $packagePath, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $recoveryKey): void
    {
        if (! self::supported()) {
            throw new RuntimeException('A cifra AES-256 dos ficheiros ZIP não está disponível neste servidor.');
        }

        $directory = dirname($packagePath);
        $data = $directory.DIRECTORY_SEPARATOR.'cifra-'.bin2hex(random_bytes(6)).'.zip';
        $keys = $directory.DIRECTORY_SEPARATOR.'chave-'.bin2hex(random_bytes(6)).'.zip';

        try {
            self::encryptedZip($data, self::INNER_ENTRY, $plainZipPath, null, $recoveryKey);
            self::encryptedZip($keys, self::KEY_ENTRY, null, self::keyFile($recoveryKey), $password);

            $package = new ZipArchive;

            if ($package->open($packagePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Não foi possível criar a cópia cifrada.');
            }

            $package->addFromString(self::README_ENTRY, self::readme());
            $package->addFile($data, self::DATA_ENTRY);
            $package->setCompressionName(self::DATA_ENTRY, ZipArchive::CM_STORE);
            $package->addFile($keys, self::PASSWORD_ENTRY);
            $package->setCompressionName(self::PASSWORD_ENTRY, ZipArchive::CM_STORE);

            if (! $package->close()) {
                throw new RuntimeException('Não foi possível fechar a cópia cifrada.');
            }
        } finally {
            foreach ([$data, $keys] as $temporary) {
                if (is_file($temporary)) {
                    @unlink($temporary);
                }
            }
        }
    }

    /**
     * Whether the file at $path is an encrypted package (by its entries, never by its name).
     */
    public static function isPackage(string $path): bool
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }

        try {
            return $zip->locateName(self::DATA_ENTRY) !== false && $zip->locateName(self::PASSWORD_ENTRY) !== false;
        } finally {
            $zip->close();
        }
    }

    /**
     * Opens the package with the password OR the recovery key and writes the plain backup ZIP
     * to $plainZipPath. The caller deletes it when done.
     *
     * @throws BackupValidationException wrong secret, or a package altered or damaged
     */
    public static function open(string $packagePath, string $plainZipPath, #[\SensitiveParameter] ?string $password, #[\SensitiveParameter] ?string $recoveryKey): void
    {
        if (! self::supported()) {
            throw BackupValidationException::encryptionUnavailable();
        }

        $directory = dirname($plainZipPath);
        $data = $directory.DIRECTORY_SEPARATOR.'cifra-'.bin2hex(random_bytes(6)).'.zip';
        $keys = $directory.DIRECTORY_SEPARATOR.'chave-'.bin2hex(random_bytes(6)).'.zip';

        try {
            $package = new ZipArchive;

            if ($package->open($packagePath, ZipArchive::RDONLY) !== true) {
                throw BackupValidationException::corruptZip();
            }

            try {
                // Only the package this class writes: exactly the three entries, the two ZIPs
                // stored (never compressed — a compressed entry could expand without limit before
                // any secret is checked) and no bigger than the package itself.
                self::assertOuter($package, (int) filesize($packagePath));
                self::copyEntry($package, self::DATA_ENTRY, $data);

                if ($recoveryKey === null) {
                    self::copyEntry($package, self::PASSWORD_ENTRY, $keys);
                }
            } finally {
                $package->close();
            }

            if ($recoveryKey === null) {
                $recoveryKey = self::recoveryKeyBehind($keys, (string) $password);
            }

            self::decryptEntry($data, self::INNER_ENTRY, $recoveryKey, $plainZipPath);
        } finally {
            foreach ([$data, $keys] as $temporary) {
                if (is_file($temporary)) {
                    @unlink($temporary);
                }
            }
        }
    }

    /**
     * The outer ZIP: exactly our three entries, none of them encrypted, the two inner ZIPs
     * stored and each no bigger than the package.
     */
    private static function assertOuter(ZipArchive $package, int $packageSize): void
    {
        $expected = [self::README_ENTRY, self::DATA_ENTRY, self::PASSWORD_ENTRY];

        if ($package->numFiles !== count($expected)) {
            throw BackupValidationException::corruptZip();
        }

        foreach ($expected as $name) {
            $stat = $package->statName($name);

            if ($stat === false || (int) $stat['encryption_method'] !== ZipArchive::EM_NONE || (int) $stat['size'] > $packageSize) {
                throw BackupValidationException::corruptZip();
            }

            if ($name !== self::README_ENTRY && (int) $stat['comp_method'] !== ZipArchive::CM_STORE) {
                throw BackupValidationException::corruptZip();
            }
        }
    }

    /**
     * An inner ZIP: exactly one entry, with that name, encrypted with AES-256 (never in the
     * clear, never ZipCrypto), no bigger than $maxSize.
     */
    private static function assertInner(ZipArchive $zip, string $entry, int $maxSize, bool $stored): void
    {
        $stat = $zip->numFiles === 1 ? $zip->statName($entry) : false;

        if ($stat === false
            || (int) $stat['encryption_method'] !== ZipArchive::EM_AES_256
            || (int) $stat['size'] > $maxSize
            || ($stored && (int) $stat['comp_method'] !== ZipArchive::CM_STORE)) {
            throw BackupValidationException::corruptZip();
        }
    }

    public static function readme(): string
    {
        return <<<'TXT'
        CÓPIA DE SEGURANÇA DO LAPISPRO, PROTEGIDA COM PALAVRA-PASSE
        ===========================================================

        Esta cópia está cifrada (ZIP com AES-256). Para a repor no Lapispro, carregue
        este ficheiro em «Importar dados» e escreva a palavra-passe ou a chave de
        recuperação.

        Para a abrir SEM o Lapispro, use um programa que leia ZIP com AES-256, por
        exemplo o 7-Zip (Windows, https://www.7-zip.org), o Keka (macOS) ou o comando
        `7z` (Linux). O explorador de ficheiros do Windows e o Arquivador do macOS não
        abrem este tipo de ZIP.

        Com a CHAVE DE RECUPERAÇÃO (os oito grupos de cinco letras e números que
        guardou ao fazer a cópia):
          1. Abra «copia-cifrada.zip» e escreva a chave de recuperação, com os hífenes,
             em maiúsculas, tal como foi mostrada.
          2. Lá dentro está «copia-lapispro.zip»: é a cópia normal (a folha de cálculo
             Exportacao-Lapispro.xlsx, o backup-lapis.json, os relatórios em PDF e o
             README.txt). Abra-a como qualquer ZIP.

        Com a PALAVRA-PASSE que escolheu:
          1. Abra «abrir-com-palavra-passe.zip» e escreva a palavra-passe.
          2. Lá dentro está «chave-de-recuperacao.txt», com a chave de recuperação.
          3. Siga os passos de cima com essa chave.

        Sem a palavra-passe e sem a chave de recuperação, esta cópia não pode ser
        aberta por ninguém, nem pela equipa do Lapispro.
        TXT;
    }

    private static function keyFile(string $recoveryKey): string
    {
        return "Chave de recuperação desta cópia do Lapispro:\r\n\r\n{$recoveryKey}\r\n\r\nUse-a, com os hífenes, para abrir «copia-cifrada.zip».\r\n";
    }

    private static function encryptedZip(string $path, string $entry, ?string $sourceFile, ?string $contents, #[\SensitiveParameter] string $password): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Não foi possível criar a cópia cifrada.');
        }

        $added = $sourceFile !== null ? $zip->addFile($sourceFile, $entry) : $zip->addFromString($entry, (string) $contents);

        if (! $added || ! $zip->setEncryptionName($entry, ZipArchive::EM_AES_256, $password)) {
            $zip->close();

            throw new RuntimeException('Não foi possível cifrar a cópia.');
        }

        if ($sourceFile !== null) {
            $zip->setCompressionName($entry, ZipArchive::CM_STORE);
        }

        if (! $zip->close()) {
            throw new RuntimeException('Não foi possível cifrar a cópia.');
        }
    }

    private static function copyEntry(ZipArchive $zip, string $entry, string $target): void
    {
        $stream = $zip->getStream($entry);

        if ($stream === false) {
            throw BackupValidationException::corruptZip();
        }

        $out = fopen($target, 'wb');

        if ($out === false) {
            fclose($stream);

            throw new RuntimeException('Não foi possível ler a cópia cifrada.');
        }

        // The outer entry is checked too: a package altered after the export fails its CRC here.
        $copied = self::copyCleanly($stream, $out);
        fclose($stream);
        fclose($out);

        if ($copied === false) {
            throw BackupValidationException::corruptZip();
        }
    }

    private static function recoveryKeyBehind(string $keysZip, #[\SensitiveParameter] string $password): string
    {
        $contents = self::decryptToString($keysZip, self::KEY_ENTRY, $password);

        if (preg_match('/[0-9A-Z]{5}(?:-[0-9A-Z]{5}){7}/', $contents, $match) !== 1) {
            throw BackupValidationException::corruptZip();
        }

        return $match[0];
    }

    private static function decryptToString(string $zipPath, string $entry, #[\SensitiveParameter] string $secret): string
    {
        $zip = self::openEncrypted($zipPath, $secret);

        try {
            self::assertInner($zip, $entry, 1024, false);

            $contents = self::quietly(fn (): string|false => $zip->getFromName($entry));

            if ($contents === false) {
                throw self::failureOf($zip);
            }

            return $contents;
        } finally {
            $zip->close();
        }
    }

    private static function decryptEntry(string $zipPath, string $entry, #[\SensitiveParameter] string $secret, string $target): void
    {
        $zip = self::openEncrypted($zipPath, $secret);

        try {
            self::assertInner($zip, $entry, (int) filesize($zipPath), true);

            $stream = self::quietly(fn () => $zip->getStream($entry));

            if ($stream === false) {
                throw self::failureOf($zip);
            }

            $out = fopen($target, 'wb');

            if ($out === false) {
                fclose($stream);

                throw new RuntimeException('Não foi possível ler a cópia cifrada.');
            }

            $copied = self::copyCleanly($stream, $out);
            fclose($stream);
            fclose($out);

            // A wrong key or an altered entry shows up while reading: libzip checks the
            // password verifier and the authentication code of the entry, and warns.
            if ($copied === false || $zip->status !== ZipArchive::ER_OK) {
                throw self::failureOf($zip);
            }

            $stat = $zip->statName($entry);

            if ($stat === false || filesize($target) !== (int) $stat['size']) {
                throw BackupValidationException::corruptZip();
            }
        } finally {
            $zip->close();
        }
    }

    private static function openEncrypted(string $zipPath, #[\SensitiveParameter] string $secret): ZipArchive
    {
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw BackupValidationException::corruptZip();
        }

        $zip->setPassword($secret);

        return $zip;
    }

    private static function failureOf(ZipArchive $zip): BackupValidationException
    {
        return $zip->status === ZipArchive::ER_WRONGPASSWD
            ? BackupValidationException::wrongSecret()
            : BackupValidationException::corruptZip();
    }

    /**
     * Copies a ZIP entry stream, or false when libzip warned while reading it — an entry whose
     * authentication code (AES) or checksum (CRC) does not match: altered or damaged.
     *
     * @param  resource  $from
     * @param  resource  $to
     */
    private static function copyCleanly($from, $to): int|false
    {
        $warned = false;
        set_error_handler(static function () use (&$warned): bool {
            $warned = true;

            return true;
        });

        try {
            $copied = stream_copy_to_stream($from, $to);
        } finally {
            restore_error_handler();
        }

        return $warned ? false : $copied;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    private static function quietly(callable $read): mixed
    {
        set_error_handler(static fn (): bool => true);

        try {
            return $read();
        } finally {
            restore_error_handler();
        }
    }
}
