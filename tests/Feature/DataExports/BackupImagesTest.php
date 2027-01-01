<?php

namespace Tests\Feature\DataExports;

use App\Actions\DataExports\GenerateDataExport;
use App\Actions\DataImports\WritePersonalPlanning;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\DataImportStatus;
use App\Models\Organization;
use App\Models\OrganizationIdentity;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Services\Documents\SchoolLogoService;
use App\Services\StudentPhotoService;
use App\Support\Backup\BackupImages;
use App\Support\Backup\EncryptedBackup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\BuildsCompleteBackupScenario;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;
use ZipArchive;

/**
 * AS FOTOGRAFIAS E O LOGÓTIPO NA CÓPIA (`BackupImages`): por escolha expressa, desligada por
 * omissão; repostos só onde faltam, pelas regras dos carregamentos; dentro de limites próprios,
 * à parte dos 50 MB do resto do ficheiro; cifrados com a cópia protegida; e, se o restauro falhar,
 * sem ficheiros órfãos.
 */
class BackupImagesTest extends TestCase
{
    use BuildsCompleteBackupScenario;
    use RefreshDatabase;
    use SubscribesOrganizations;

    private User $teacher;

    private Organization $source;

    /** @var array<string, string> student display name => photo bytes */
    private array $photos = [];

    private string $logo;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->teacher = $this->scenarioTeacher();
        $this->source = $this->teacher->personalOrganization();
        $this->buildCompleteScenario($this->teacher);

        $this->inOrganization($this->source, function (): void {
            foreach (['Ana Fictícia' => [200, 40, 40], 'Bruno Fictício' => [40, 200, 40]] as $name => $colour) {
                $identity = $this->identityOf($name);
                $bytes = self::png(64, 80, $colour);
                app(StudentPhotoService::class)->storeBytes($identity, $bytes, 'png');
                $this->photos[$name] = $bytes;
            }

            $this->logo = self::png(120, 60, [20, 20, 160]);
            $path = SchoolLogoService::DIRECTORY.'/logo-teste.png';
            Storage::disk('local')->put($path, $this->logo);
            (OrganizationIdentity::query()->first() ?? new OrganizationIdentity)->forceFill(['organization_id' => $this->source->id, 'logo_path' => $path])->save();
        });
    }

    /** The name is encrypted at rest: found by reading, never by a WHERE. */
    private function identityOf(string $name): StudentIdentity
    {
        return StudentIdentity::query()->get()->firstOrFail(fn (StudentIdentity $identity): bool => $identity->display_name === $name);
    }

    /**
     * @param  array{0: int, 1: int, 2: int}  $colour
     */
    private static function png(int $width, int $height, array $colour): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, ...$colour));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function export(bool $images): UploadedFile
    {
        $export = $this->inOrganization($this->source, fn () => app(GenerateDataExport::class)->generate($this->source, $this->teacher, null, $images));

        return new UploadedFile(Storage::disk('local')->path((string) $export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    /**
     * @return array{0: User, 1: Organization}
     */
    private function newAccount(): array
    {
        $user = User::factory()->create();

        return [$user, $user->personalOrganization()];
    }

    private function restoreInto(UploadedFile $file, Organization $destination, User $user, ?string $secret = null): DataImport
    {
        $this->subscribeOrganizationTo($destination, 'pro');
        $this->actingAs($user)->withSession(['organization_id' => $destination->id])
            ->post('/data-imports', array_filter(['file' => $file, 'secret' => $secret]))->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->latest('id')->firstOrFail();
        $this->confirmRestore($import, $destination, $user);

        return $import->fresh();
    }

    /**
     * @return array<string, string> display name => photo bytes, in $organization
     */
    private function photosIn(Organization $organization): array
    {
        return $this->inOrganization($organization, fn (): array => StudentIdentity::query()->whereNotNull('photo_path')->get()
            ->mapWithKeys(fn (StudentIdentity $identity): array => [$identity->display_name => (string) Storage::disk('local')->get((string) $identity->photo_path)])
            ->sortKeys()->all());
    }

    #[Test]
    public function without_the_option_no_image_travels_and_with_it_each_one_does_with_its_checksum(): void
    {
        $plain = new ZipArchive;
        $plain->open($this->export(false)->getPathname());
        for ($index = 0; $index < $plain->numFiles; $index++) {
            $this->assertFalse(BackupImages::isImageEntry((string) $plain->getNameIndex($index)));
        }
        $this->assertStringContainsString('pode incluí-los', (string) $plain->getFromName('README.txt'));
        $plain->close();

        $zip = new ZipArchive;
        $zip->open($this->export(true)->getPathname());
        $index = json_decode((string) $zip->getFromName(BackupImages::INDEX_ENTRY), true);
        $this->assertCount(2, $index['student_photos']);

        foreach ($index['student_photos'] as $photo) {
            $this->assertMatchesRegularExpression(BackupImages::PHOTO_PATTERN, $photo['entry']);
            $this->assertSame($photo['sha256'], hash('sha256', (string) $zip->getFromName($photo['entry'])));
        }

        $this->assertSame($this->logo, $zip->getFromName($index['school_logo']['entry']));
        $this->assertStringContainsString('muitos deles menores', (string) $zip->getFromName('README.txt'));
        $zip->close();
    }

    #[Test]
    public function a_restore_into_a_new_account_brings_the_photos_and_the_logo_back_byte_for_byte(): void
    {
        $file = $this->export(true);
        [$user, $destination] = $this->newAccount();

        $import = $this->restoreInto($file, $destination, $user);

        $this->assertSame(DataImportStatus::Imported, $import->status);
        $this->assertSame(2, $import->summary['student_photos_restored']);
        $this->assertSame(1, $import->summary['school_logo_restored']);
        $this->assertSame(['Ana Fictícia' => $this->photos['Ana Fictícia'], 'Bruno Fictício' => $this->photos['Bruno Fictício']], $this->photosIn($destination));

        $logo = OrganizationIdentity::withoutGlobalScope('organization')->where('organization_id', $destination->id)->value('logo_path');
        $this->assertSame($this->logo, Storage::disk('local')->get((string) $logo));

        // The images read at upload are gone with the upload.
        $this->assertSame([], Storage::disk('local')->directories('data-imports'));
    }

    #[Test]
    public function an_existing_photo_or_logo_is_never_replaced(): void
    {
        $file = $this->export(true);
        $other = self::png(50, 50, [1, 2, 3]);

        $this->inOrganization($this->source, function () use ($other): void {
            app(StudentPhotoService::class)->storeBytes($this->identityOf('Ana Fictícia'), $other, 'png');
            $this->identityOf('Bruno Fictício')->update(['photo_path' => null]);
        });

        $import = $this->restoreInto($file, $this->source, $this->teacher);

        $this->assertSame(1, $import->summary['student_photos_restored'], 'Só o Bruno, que ficou sem fotografia.');
        $this->assertSame(0, $import->summary['school_logo_restored'], 'A escola já tem logótipo.');
        $this->assertSame(['Ana Fictícia' => $other, 'Bruno Fictício' => $this->photos['Bruno Fictício']], $this->photosIn($this->source));
    }

    #[Test]
    public function an_image_that_is_not_an_image_does_not_match_its_checksum_or_belongs_to_nobody_is_refused_and_the_rest_restores(): void
    {
        $path = $this->export(true)->getPathname();
        $zip = new ZipArchive;
        $zip->open($path);
        $index = json_decode((string) $zip->getFromName(BackupImages::INDEX_ENTRY), true);

        // 1. Not an image, with a checksum that matches. 2. An image whose checksum is wrong.
        $fake = '<?php echo "não sou uma imagem";';
        $zip->addFromString($index['student_photos'][0]['entry'], $fake);
        $index['student_photos'][0]['sha256'] = hash('sha256', $fake);
        $index['student_photos'][1]['sha256'] = str_repeat('0', 64);
        // 3. A photo for a student the file does not carry.
        $stranger = 'imagens/alunos/'.strtolower((string) Str::ulid()).'.png';
        $zip->addFromString($stranger, $this->logo);
        $index['student_photos'][] = ['student_ulid' => basename($stranger, '.png'), 'entry' => $stranger, 'sha256' => hash('sha256', $this->logo)];
        $zip->addFromString(BackupImages::INDEX_ENTRY, (string) json_encode($index));
        $zip->close();

        [$user, $destination] = $this->newAccount();
        $import = $this->restoreInto(new UploadedFile($path, 'backup.zip', 'application/zip', null, true), $destination, $user);

        $this->assertSame(DataImportStatus::Imported, $import->status);
        $this->assertSame(0, $import->summary['student_photos_restored']);
        $this->assertSame([], $this->photosIn($destination));
    }

    #[Test]
    public function an_image_above_the_upload_limit_is_refused_before_reading_and_nothing_is_kept(): void
    {
        $path = $this->export(true)->getPathname();
        $zip = new ZipArchive;
        $zip->open($path);
        $name = json_decode((string) $zip->getFromName(BackupImages::INDEX_ENTRY), true)['student_photos'][0]['entry'];
        $zip->addFromString($name, random_bytes(BackupImages::MAX_PHOTO_BYTES + 1));
        $zip->setCompressionName($name, ZipArchive::CM_STORE);
        $zip->close();

        [$user, $destination] = $this->newAccount();
        $this->subscribeOrganizationTo($destination, 'pro');
        $this->actingAs($user)->withSession(['organization_id' => $destination->id])
            ->post('/data-imports', ['file' => new UploadedFile($path, 'backup.zip', 'application/zip', null, true)])
            ->assertSessionHasErrors('file');

        $this->assertSame(0, DataImport::withoutGlobalScope('organization')->count());
        $this->assertSame([], Storage::disk('local')->directories('data-imports'));
    }

    /** The images count apart: beyond the 50 MB the rest of the file may use, within their own total. */
    #[Test]
    public function images_beyond_fifty_megabytes_fit_and_an_unknown_image_name_does_not(): void
    {
        $path = $this->export(true)->getPathname();
        $zip = new ZipArchive;
        $zip->open($path);

        for ($index = 0; $index < 12; $index++) {
            $name = 'imagens/alunos/'.strtolower((string) Str::ulid()).'.jpg';
            $zip->addFromString($name, random_bytes(BackupImages::MAX_PHOTO_BYTES - 1024));
            $zip->setCompressionName($name, ZipArchive::CM_STORE);
        }

        $zip->close();
        $this->assertGreaterThan(55 * 1024 * 1024, filesize($path));

        [$user, $destination] = $this->newAccount();
        $this->subscribeOrganizationTo($destination, 'pro');
        $this->actingAs($user)->withSession(['organization_id' => $destination->id])
            ->post('/data-imports', ['file' => new UploadedFile($path, 'backup.zip', 'application/zip', null, true)])
            ->assertSessionHasNoErrors();

        $odd = $this->export(true)->getPathname();
        $zip = new ZipArchive;
        $zip->open($odd);
        $zip->addFromString('imagens/outra-coisa.exe', 'x');
        $zip->close();
        $this->actingAs($user)->withSession(['organization_id' => $destination->id])
            ->post('/data-imports', ['file' => new UploadedFile($odd, 'backup.zip', 'application/zip', null, true)])
            ->assertSessionHasErrors('file');
    }

    #[Test]
    public function with_the_protected_copy_the_images_travel_encrypted_and_come_back(): void
    {
        if (! EncryptedBackup::supported()) {
            getenv('CI') ? $this->fail('A libzip da CI não cifra AES-256.') : $this->markTestSkipped('Sem AES-256 nesta instalação.');
        }

        $password = 'frase longa e secreta 2027';
        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->source->id])
            ->post('/data-exports', ['protect' => true, 'backup_password' => $password, 'backup_password_confirmation' => $password, 'include_images' => true])
            ->assertOk();
        $export = DataExport::withoutGlobalScope('organization')->latest('id')->firstOrFail();
        $packagePath = Storage::disk('local')->path((string) $export->disk_path);
        $this->assertStringNotContainsString($this->photos['Ana Fictícia'], (string) file_get_contents($packagePath));

        [$user, $destination] = $this->newAccount();
        $import = $this->restoreInto(new UploadedFile($packagePath, 'copia.zip', 'application/zip', null, true), $destination, $user, $password);

        $this->assertSame(2, $import->summary['student_photos_restored']);
        $this->assertSame(['Ana Fictícia' => $this->photos['Ana Fictícia'], 'Bruno Fictício' => $this->photos['Bruno Fictício']], $this->photosIn($destination));
    }

    #[Test]
    public function a_restore_that_fails_leaves_no_photo_file_behind(): void
    {
        $file = $this->export(true);
        [$user, $destination] = $this->newAccount();
        $this->subscribeOrganizationTo($destination, 'pro');
        $this->actingAs($user)->withSession(['organization_id' => $destination->id])->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->latest('id')->firstOrFail();
        $before = count(Storage::disk('local')->files(StudentPhotoService::DIRECTORY));

        $this->mock(WritePersonalPlanning::class, fn ($mock) => $mock->shouldReceive('write')->andThrow(new RuntimeException('Falha simulada.')));
        $this->actingAs($user)->withSession(['organization_id' => $destination->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertSessionHasErrors('import');

        $this->assertCount($before, Storage::disk('local')->files(StudentPhotoService::DIRECTORY));
        $this->assertSame([], $this->photosIn($destination));
    }

    #[Test]
    public function the_logo_is_only_restored_by_the_owner(): void
    {
        $file = $this->export(true);
        $owner = User::factory()->withoutOrganization()->create();
        $school = Organization::factory()->institutional()->create(['owner_id' => $owner->id]);
        $school->members()->attach($owner, ['joined_at' => now()]);
        $member = User::factory()->withoutOrganization()->create();
        $school->members()->attach($member, ['joined_at' => now()]);

        $import = $this->restoreInto($file, $school, $member);

        $this->assertSame(0, $import->summary['school_logo_restored']);
        $this->assertNull(OrganizationIdentity::withoutGlobalScope('organization')->where('organization_id', $school->id)->value('logo_path'));
    }

    #[Test]
    public function cancelling_the_import_deletes_the_images_read_at_upload(): void
    {
        [$user, $destination] = $this->newAccount();
        $this->subscribeOrganizationTo($destination, 'pro');
        $this->actingAs($user)->withSession(['organization_id' => $destination->id])->post('/data-imports', ['file' => $this->export(true)])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->latest('id')->firstOrFail();

        $this->assertCount(1, Storage::disk('local')->directories('data-imports'));
        $this->actingAs($user)->withSession(['organization_id' => $destination->id])
            ->get("/data-imports/{$import->ulid}")->assertInertia(fn ($page) => $page->where('images.photos', 2)->where('images.logo', true));

        $this->actingAs($user)->withSession(['organization_id' => $destination->id])->delete("/data-imports/{$import->ulid}")->assertRedirect();

        $this->assertSame([], Storage::disk('local')->directories('data-imports'));
    }
}
