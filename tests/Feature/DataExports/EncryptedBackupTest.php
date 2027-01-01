<?php

namespace Tests\Feature\DataExports;

use App\Models\AuditEvent;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Organization;
use App\Models\User;
use App\Support\Backup\EncryptedBackup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsCompleteBackupScenario;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;
use ZipArchive;

/**
 * A CÓPIA PROTEGIDA COM PALAVRA-PASSE (`EncryptedBackup`), de ponta a ponta.
 *
 * Exportar protegida, restaurar com a palavra-passe e com a chave de recuperação (dados e resultados
 * do motor iguais aos da conta de origem), recusar a palavra-passe errada, a cópia alterada e a cópia
 * sem segredo com mensagens claras, e — o requisito que mais pesa — ABRIR A CÓPIA SEM O LAPISPRO:
 * com o 7-Zip, a chave de recuperação e a palavra-passe abrem o ficheiro e o que sai é, byte a byte,
 * a cópia em claro. As cópias sem proteção continuam a sair e a restaurar como sempre.
 */
class EncryptedBackupTest extends TestCase
{
    use BuildsCompleteBackupScenario;
    use RefreshDatabase;
    use SubscribesOrganizations;

    private const string PASSWORD = 'frase longa e secreta 2027';

    private User $teacher;

    private Organization $source;

    protected function setUp(): void
    {
        parent::setUp();

        if (! EncryptedBackup::supported()) {
            $this->markTestSkipped('A libzip desta instalação não cifra AES-256.');
        }

        $this->teacher = $this->scenarioTeacher();
        $this->source = $this->teacher->personalOrganization();
        $this->buildCompleteScenario($this->teacher);
    }

    /**
     * @return array{0: DataExport, 1: array<string, mixed>}
     */
    private function protectedExport(array $extra = []): array
    {
        $props = [];

        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->source->id])
            ->post('/data-exports', ['protect' => true, 'backup_password' => self::PASSWORD, 'backup_password_confirmation' => self::PASSWORD, ...$extra])
            ->assertOk()
            ->assertInertia(function ($page) use (&$props): void {
                $props = $page->toArray()['props'];
            });

        return [DataExport::withoutGlobalScope('organization')->latest('id')->firstOrFail(), $props];
    }

    private function fileOf(DataExport $export, string $name = 'copia-protegida.zip'): UploadedFile
    {
        return new UploadedFile(Storage::disk('local')->path((string) $export->disk_path), $name, 'application/zip', null, true);
    }

    private function destination(): array
    {
        $user = User::factory()->create();
        $organization = $user->personalOrganization();
        $this->subscribeOrganizationTo($organization, 'pro');

        return [$user, $organization];
    }

    private function upload(UploadedFile $file, Organization $destination, User $user, ?string $secret)
    {
        return $this->actingAs($user)->withSession(['organization_id' => $destination->id])
            ->post('/data-imports', array_filter(['file' => $file, 'secret' => $secret], fn ($value) => $value !== null));
    }

    private static function sevenZip(): ?string
    {
        foreach ([getenv('LAPIS_7Z') ?: null, 'C:/Program Files/7-Zip/7z.exe', '/usr/bin/7z', '/usr/bin/7za', '/usr/local/bin/7z'] as $candidate) {
            if (is_string($candidate) && is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return array{0: int, 1: string}
     */
    private static function run7z(string $binary, array $arguments): array
    {
        $command = escapeshellarg($binary).' '.implode(' ', array_map('escapeshellarg', $arguments)).' 2>&1';
        exec($command, $output, $code);

        return [$code, implode("\n", $output)];
    }

    #[Test]
    public function a_protected_export_gives_the_recovery_key_once_and_keeps_nothing_in_the_clear(): void
    {
        [$export, $props] = $this->protectedExport();

        $key = $props['sealed']['recovery_key'];
        $this->assertMatchesRegularExpression('/^[0-9A-Z]{5}(-[0-9A-Z]{5}){7}$/', $key);
        $this->assertFalse($props['sealed']['reused']);

        $this->assertTrue($export->encrypted);
        $path = Storage::disk('local')->path((string) $export->disk_path);
        $this->assertTrue(EncryptedBackup::isPackage($path));
        $this->assertSame(['copia-protegida.zip'], array_map('basename', Storage::disk('local')->files(dirname((string) $export->disk_path))), 'A cópia em claro foi apagada.');

        // The outer ZIP holds no personal data: not the names of the files inside, not the data.
        $bytes = (string) file_get_contents($path);
        foreach (['Ana Fictícia', 'backup-lapis.json', 'Exportacao-Lapispro.xlsx', 'Aluna atenta'] as $secret) {
            $this->assertStringNotContainsString($secret, $bytes);
        }

        // Neither the password nor the key are stored anywhere in the database.
        $dump = json_encode([DataExport::withoutGlobalScope('organization')->get()->toArray(), AuditEvent::withoutGlobalScope('organization')->get()->toArray()]);
        $this->assertStringNotContainsString(self::PASSWORD, (string) $dump);
        $this->assertStringNotContainsString($key, (string) $dump);
        $this->assertSame(1, AuditEvent::withoutGlobalScope('organization')->where('event', 'data_export.protected')->count());

        // The next visit does not show the key again.
        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->source->id])->get('/data-exports')
            ->assertInertia(fn ($page) => $page->missing('sealed')->where('exports.0.encrypted', true));
    }

    #[Test]
    public function restoring_with_the_password_gives_the_same_data_and_the_same_results(): void
    {
        $sourceState = $this->tenantState($this->source);
        $sourceEngine = $this->engineReading($this->source, '7.º A');
        [$export] = $this->protectedExport();

        $destination = Organization::factory()->withMember($this->teacher)->create(['owner_id' => $this->teacher->id, 'name' => 'Conta nova']);
        $this->subscribeOrganizationTo($destination, 'pro');
        $this->upload($this->fileOf($export), $destination, $this->teacher, self::PASSWORD)->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->latest('id')->firstOrFail();
        $this->confirmRestore($import, $destination, $this->teacher);

        $this->assertSame($sourceState, $this->tenantState($destination));
        $this->assertSame($sourceEngine, $this->engineReading($destination, '7.º A'));
        $this->assertTrue(AuditEvent::withoutGlobalScope('organization')->where('event', 'data_import.uploaded')->latest('id')->firstOrFail()->properties['protected']);
    }

    #[Test]
    public function restoring_with_the_recovery_key_works_even_typed_loosely(): void
    {
        [$export, $props] = $this->protectedExport();
        [$user, $destination] = $this->destination();

        $loose = strtolower(str_replace('-', ' ', $props['sealed']['recovery_key']));
        $this->upload($this->fileOf($export), $destination, $user, $loose)->assertSessionHasNoErrors();

        $this->assertSame(1, DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->count());
    }

    #[Test]
    public function a_wrong_secret_or_none_is_refused_beside_the_field_and_nothing_is_kept(): void
    {
        [$export] = $this->protectedExport();
        [$user, $destination] = $this->destination();
        $onDisk = count(Storage::disk('local')->files('data-imports'));

        $this->upload($this->fileOf($export), $destination, $user, null)
            ->assertSessionHasErrors(['secret' => 'Esta cópia está protegida com palavra-passe: escreva a palavra-passe ou a chave de recuperação.']);
        $this->upload($this->fileOf($export), $destination, $user, 'outra palavra-passe')
            ->assertSessionHasErrors(['secret' => 'A palavra-passe ou a chave de recuperação não abre esta cópia. Confirme maiúsculas, minúsculas e hífenes, e tente de novo.']);
        $this->upload($this->fileOf($export), $destination, $user, EncryptedBackup::newRecoveryKey())->assertSessionHasErrors('secret');

        $this->assertSame(0, DataImport::withoutGlobalScope('organization')->count());
        $this->assertCount($onDisk, Storage::disk('local')->files('data-imports'), 'Nem o carregamento nem uma cópia aberta ficam no disco.');
    }

    #[Test]
    public function an_altered_protected_copy_is_refused_as_damaged(): void
    {
        [$export] = $this->protectedExport();
        [$user, $destination] = $this->destination();
        $path = Storage::disk('local')->path((string) $export->disk_path);

        // Flip bytes in the middle of the encrypted data (inside `copia-cifrada.zip`).
        $bytes = (string) file_get_contents($path);
        $middle = intdiv(strlen($bytes), 2);
        $bytes[$middle] = chr(ord($bytes[$middle]) ^ 0xFF);
        $bytes[$middle + 1] = chr(ord($bytes[$middle + 1]) ^ 0xFF);
        $altered = tempnam(sys_get_temp_dir(), 'alterada').'.zip';
        file_put_contents($altered, $bytes);

        $this->upload(new UploadedFile($altered, 'copia.zip', 'application/zip', null, true), $destination, $user, self::PASSWORD)
            ->assertSessionHasErrors(['file' => 'O backup está danificado.']);
        $this->assertSame(0, DataImport::withoutGlobalScope('organization')->count());
    }

    /** Altered INSIDE the encrypted entry, with the outer checksum made right again: the AES-256 authentication refuses it. */
    #[Test]
    public function an_encrypted_entry_altered_behind_a_valid_outer_checksum_is_refused_as_damaged(): void
    {
        [$export] = $this->protectedExport();
        [$user, $destination] = $this->destination();
        $path = Storage::disk('local')->path((string) $export->disk_path);

        $outer = new ZipArchive;
        $outer->open($path);
        $data = (string) $outer->getFromName(EncryptedBackup::DATA_ENTRY);
        $keys = (string) $outer->getFromName(EncryptedBackup::PASSWORD_ENTRY);
        $outer->close();

        $middle = intdiv(strlen($data), 2);
        $data[$middle] = chr(ord($data[$middle]) ^ 0x01);

        $forged = tempnam(sys_get_temp_dir(), 'forjada').'.zip';
        $zip = new ZipArchive;
        $zip->open($forged, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString(EncryptedBackup::README_ENTRY, EncryptedBackup::readme());
        $zip->addFromString(EncryptedBackup::DATA_ENTRY, $data);
        $zip->addFromString(EncryptedBackup::PASSWORD_ENTRY, $keys);
        $zip->close();

        $this->upload(new UploadedFile($forged, 'copia.zip', 'application/zip', null, true), $destination, $user, self::PASSWORD)
            ->assertSessionHasErrors(['file' => 'O backup está danificado.']);
        $this->assertSame(0, DataImport::withoutGlobalScope('organization')->count());
    }

    #[Test]
    public function the_same_recovery_key_can_serve_several_copies(): void
    {
        [, $first] = $this->protectedExport();
        $key = $first['sealed']['recovery_key'];

        [$second, $props] = $this->protectedExport(['recovery_key' => $key]);
        $this->assertTrue($props['sealed']['reused']);

        [$user, $destination] = $this->destination();
        $this->upload($this->fileOf($second), $destination, $user, $key)->assertSessionHasNoErrors();
    }

    #[Test]
    public function the_password_and_the_key_are_validated(): void
    {
        $post = fn (array $data) => $this->actingAs($this->teacher)->withSession(['organization_id' => $this->source->id])->post('/data-exports', ['protect' => true, ...$data]);

        $post(['backup_password' => 'curta', 'backup_password_confirmation' => 'curta'])->assertSessionHasErrors(['backup_password' => 'A palavra-passe tem de ter pelo menos 12 caracteres.']);
        $post(['backup_password' => self::PASSWORD, 'backup_password_confirmation' => 'outra coisa qualquer'])->assertSessionHasErrors('backup_password');
        $post(['backup_password' => self::PASSWORD, 'backup_password_confirmation' => self::PASSWORD, 'recovery_key' => 'ABC'])->assertSessionHasErrors('recovery_key');

        $this->assertSame(0, DataExport::withoutGlobalScope('organization')->count());
        $this->assertArrayNotHasKey('backup_password', session()->getOldInput());
    }

    #[Test]
    public function without_protection_the_export_is_the_plain_copy_as_before(): void
    {
        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->source->id])
            ->post('/data-exports', ['protect' => false])->assertRedirect('/data-exports');

        $export = DataExport::withoutGlobalScope('organization')->latest('id')->firstOrFail();
        $this->assertFalse($export->encrypted);
        $this->assertFalse(EncryptedBackup::isPackage(Storage::disk('local')->path((string) $export->disk_path)));

        [$user, $destination] = $this->destination();
        $this->upload($this->fileOf($export, 'backup.zip'), $destination, $user, null)->assertSessionHasNoErrors();
    }

    #[Test]
    public function older_unprotected_copies_still_restore(): void
    {
        [$user, $destination] = $this->destination();

        foreach (['backup-v60', 'backup-v61'] as $fixture) {
            $file = new UploadedFile(base_path("tests/Fixtures/Backup/{$fixture}.json"), "{$fixture}.json", 'application/json', null, true);
            $this->upload($file, $destination, $user, null)->assertSessionHasNoErrors();
        }

        $this->assertSame(2, DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->count());
    }

    /**
     * THE COPY OPENS WITHOUT THE LAPISPRO: 7-Zip, the recovery key and the password — and what comes
     * out is the plain copy, byte for byte.
     */
    #[Test]
    public function the_copy_opens_with_seven_zip_and_gives_back_the_plain_copy_byte_for_byte(): void
    {
        $binary = self::sevenZip();

        if ($binary === null) {
            $this->markTestSkipped('O 7-Zip não está instalado nesta máquina (LAPIS_7Z).');
        }

        $plain = $this->exportZip($this->teacher, $this->source)->getPathname();
        $work = sys_get_temp_dir().DIRECTORY_SEPARATOR.'copia-7z-'.bin2hex(random_bytes(4));
        mkdir($work);
        $package = $work.DIRECTORY_SEPARATOR.'copia-protegida.zip';
        $key = EncryptedBackup::newRecoveryKey();
        EncryptedBackup::seal($plain, $package, self::PASSWORD, $key);

        // 1. The outer ZIP opens with no password at all.
        [$code, $output] = self::run7z($binary, ['x', '-y', '-o'.$work.DIRECTORY_SEPARATOR.'fora', $package]);
        $this->assertSame(0, $code, $output);
        $this->assertFileExists($work.'/fora/LEIA-ME.txt');

        // 2. The recovery key opens the data, and the copy inside is the plain one, byte for byte.
        [$code, $output] = self::run7z($binary, ['x', '-y', '-p'.$key, '-o'.$work.DIRECTORY_SEPARATOR.'chave', $work.'/fora/'.EncryptedBackup::DATA_ENTRY]);
        $this->assertSame(0, $code, $output);
        $this->assertSame(hash_file('sha256', $plain), hash_file('sha256', $work.'/chave/'.EncryptedBackup::INNER_ENTRY));

        // 3. The password opens the key file, which carries the recovery key.
        [$code, $output] = self::run7z($binary, ['x', '-y', '-p'.self::PASSWORD, '-o'.$work.DIRECTORY_SEPARATOR.'senha', $work.'/fora/'.EncryptedBackup::PASSWORD_ENTRY]);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString($key, (string) file_get_contents($work.'/senha/'.EncryptedBackup::KEY_ENTRY));

        // 4. A wrong password opens nothing.
        [$code] = self::run7z($binary, ['x', '-y', '-perrada-errada', '-o'.$work.DIRECTORY_SEPARATOR.'errada', $work.'/fora/'.EncryptedBackup::DATA_ENTRY]);
        $this->assertNotSame(0, $code);

        // 5. And the plain copy inside is a normal backup ZIP.
        $inner = new ZipArchive;
        $this->assertTrue($inner->open($work.'/chave/'.EncryptedBackup::INNER_ENTRY) === true);
        $this->assertNotFalse($inner->locateName('backup-lapis.json'));
        $inner->close();
    }
}
