<?php

namespace App\Services\Import\Backup;

use App\Support\Backup\BackupImages;
use App\Support\Import\Backup\BackupValidationException;
use ZipArchive;

/**
 * Reads `backup-lapis.json` out of an uploaded file — a ZIP produced by
 * GenerateDataExport, or the JSON file on its own (§2 of the import
 * brief). Never calls ZipArchive::extractTo() and never writes anything to
 * disk: the single entry it needs is read directly into memory via
 * getFromName(), after the whole archive has been checked entry-by-entry.
 * That sidesteps Zip Slip entirely (§17) — there is no extraction path for
 * a crafted entry name to escape — while the entry-count and size checks
 * below (§18) still stop a decompression bomb before any bytes are read.
 */
class ReadBackupUpload
{
    protected const string BACKUP_ENTRY_NAME = 'backup-lapis.json';

    /*
     * PUBLIC: the export reads the SAME limits to guarantee it never writes a file this reader
     * would refuse (GenerateDataExport). One source, never a copy.
     */
    public const int MAX_ENTRIES = 500;

    public const int MAX_ENTRY_UNCOMPRESSED_BYTES = 20 * 1024 * 1024;

    public const int MAX_TOTAL_UNCOMPRESSED_BYTES = 50 * 1024 * 1024;

    /** The only names the saved-Pauta blocks may have (schema v25): a closed pattern. */
    public const string SHEET_BLOCK_DIRECTORY = 'pautas-guardadas/';

    public const string SHEET_BLOCK_PATTERN = '#^pautas-guardadas/\d{3}\.json$#';

    /**
     * @return string the raw JSON text of backup-lapis.json
     *
     * @throws BackupValidationException
     */
    public function readZip(string $absolutePath): string
    {
        $zip = new ZipArchive;

        if ($zip->open($absolutePath) !== true) {
            throw BackupValidationException::corruptZip();
        }

        try {
            return $this->readEntrySafely($zip);
        } finally {
            $zip->close();
        }
    }

    /**
     * @return string the raw JSON text, read directly (no ZIP involved)
     */
    public function readJson(string $absolutePath): string
    {
        $contents = file_get_contents($absolutePath);

        if ($contents === false) {
            throw BackupValidationException::invalidJson();
        }

        return $contents;
    }

    protected function readEntrySafely(ZipArchive $zip): string
    {
        $entries = $zip->numFiles;

        // The images (up to `BackupImages::MAX_PHOTOS` photographs, the logo and their index)
        // are on top of the entries of the copy itself, which are counted in the loop.
        if ($entries > self::MAX_ENTRIES + BackupImages::MAX_PHOTOS + 2) {
            throw BackupValidationException::tooManyEntries();
        }

        $copyEntries = 0;

        $totalUncompressed = 0;
        $imagesUncompressed = 0;
        $entryFound = false;

        for ($index = 0; $index < $entries; $index++) {
            $stat = $zip->statIndex($index);

            if ($stat === false) {
                throw BackupValidationException::corruptZip();
            }

            $name = (string) $stat['name'];
            $size = (int) $stat['size'];

            if (str_contains($name, '..') || str_starts_with($name, '/') || str_starts_with($name, '\\')) {
                throw BackupValidationException::unsafeZipEntry();
            }

            // Anything under the Pauta directory has to be a block with a name of the closed pattern.
            if (str_starts_with($name, self::SHEET_BLOCK_DIRECTORY) && preg_match(self::SHEET_BLOCK_PATTERN, $name) !== 1) {
                throw BackupValidationException::unsafeZipEntry();
            }

            // The optional images (`BackupImages`) count apart, each within the limit of its own
            // upload and all of them within their own total: a closed set of names, never mixed
            // with the 50 MB of the spreadsheet, the JSON and the PDF.
            if (BackupImages::isImageEntry($name)) {
                if (! BackupImages::isAllowedName($name)) {
                    throw BackupValidationException::unsafeZipEntry();
                }

                if ($size > BackupImages::maxBytesOf($name)) {
                    throw BackupValidationException::tooLarge();
                }

                $imagesUncompressed += $size;

                if ($imagesUncompressed > BackupImages::MAX_TOTAL_BYTES) {
                    throw BackupValidationException::tooLarge();
                }

                continue;
            }

            if (++$copyEntries > self::MAX_ENTRIES) {
                throw BackupValidationException::tooManyEntries();
            }

            if ($size > self::MAX_ENTRY_UNCOMPRESSED_BYTES) {
                throw BackupValidationException::tooLarge();
            }

            $totalUncompressed += $size;

            if ($totalUncompressed > self::MAX_TOTAL_UNCOMPRESSED_BYTES) {
                throw BackupValidationException::tooLarge();
            }

            if ($name === self::BACKUP_ENTRY_NAME) {
                $entryFound = true;
            }
        }

        if (! $entryFound) {
            throw BackupValidationException::missingBackupEntry();
        }

        $json = $this->entry($zip, self::BACKUP_ENTRY_NAME);

        if ($json === false) {
            throw BackupValidationException::corruptZip();
        }

        return $this->withSheetPayloads($zip, $json);
    }

    /**
     * The bytes of one entry, or false when they cannot be read. An entry whose data no longer matches its
     * checksum (a file damaged or altered after the export) makes ZipArchive raise a warning, which the
     * framework would turn into an exception and an error page; here it is the same «danificado» as any
     * other unreadable entry.
     */
    protected function entry(ZipArchive $zip, string $name): string|false
    {
        set_error_handler(static fn (): bool => true);

        try {
            return $zip->getFromName($name);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Schema v25 — the payloads of the saved Pautas travel in numbered blocks of their own
     * (`pautas-guardadas/001.json`, compact JSON, an object `ulid => payload`), so the main
     * file stays small. They are read here, block by block and only the blocks the rows name
     * (a name outside the closed pattern is never opened), and put back into their rows; the
     * validator then checks every payload against its canonical hash exactly as it did when
     * the payload was inline. A row whose block or entry is missing keeps no payload and is
     * refused by the validator, never read as empty.
     */
    protected function withSheetPayloads(ZipArchive $zip, string $json): string
    {
        $decoded = json_decode($json, true);

        if (! is_array($decoded) || ! is_array($decoded['evaluation_sheet_exports'] ?? null)) {
            return $json;
        }

        /** @var array<string, array<string, mixed>> $blocks */
        $blocks = [];

        foreach ($decoded['evaluation_sheet_exports'] as $index => $row) {
            if (! is_array($row) || ! array_key_exists('payload_block', $row)) {
                continue;
            }

            $name = $row['payload_block'];
            unset($decoded['evaluation_sheet_exports'][$index]['payload_block']);

            if (! is_string($name) || preg_match(self::SHEET_BLOCK_PATTERN, $name) !== 1) {
                continue;
            }

            if (! array_key_exists($name, $blocks)) {
                $raw = $this->entry($zip, $name);
                $parsed = $raw === false ? null : json_decode($raw, true);
                $blocks[$name] = is_array($parsed) ? $parsed : [];
            }

            $ulid = $row['ulid'] ?? null;

            if (is_string($ulid) && is_array($blocks[$name][$ulid] ?? null)) {
                $decoded['evaluation_sheet_exports'][$index]['payload'] = $blocks[$name][$ulid];
            }
        }

        $merged = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        return $merged === false ? $json : $merged;
    }
}
