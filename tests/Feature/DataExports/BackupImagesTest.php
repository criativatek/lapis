<?php

namespace Tests\Feature\DataExports;

use App\Actions\DataExports\GenerateDataExport;
use App\Actions\DataImports\WriteBackupImages;
use App\Actions\DataImports\WritePersonalPlanning;
use App\Http\Controllers\DataImportController;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\DataImportStatus;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\OrganizationIdentity;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Services\Documents\SchoolLogoService;
use App\Services\Import\Backup\ValidateBackupPayload;
use App\Services\StudentPhotoService;
use App\Support\Backup\BackupImages;
use App\Support\Backup\EncryptedBackup;
use App\Support\Backup\UploadLimit;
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
        // What this file is about is the application's own limits, not the PHP of the machine
        // that runs it (BackupUploadLimitTest covers the server's).
        UploadLimit::fakeIni(['upload_max_filesize' => '2G', 'post_max_size' => '0']);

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

    protected function tearDown(): void
    {
        UploadLimit::fakeIni(null);

        parent::tearDown();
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

    /** A photo lost since the copy, in the same account: the restore brings just that, and can be confirmed. */
    #[Test]
    public function a_restore_that_only_brings_back_a_lost_photo_can_be_confirmed(): void
    {
        $file = $this->export(true);
        $this->inOrganization($this->source, fn () => $this->identityOf('Bruno Fictício')->update(['photo_path' => null]));

        $this->subscribeOrganizationTo($this->source, 'pro');
        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->source->id])->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $this->source->id)->latest('id')->firstOrFail();

        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->source->id])
            ->get("/data-imports/{$import->ulid}")
            ->assertInertia(fn ($page) => $page->where('plan.can_confirm', true)->where('images.photos', 1)->where('images.logo', false)
                ->where('images.kept', fn ($kept): bool => collect($kept)->contains(fn (array $entry): bool => $entry['count'] === 1 && str_contains($entry['reason'], 'já tem fotografia'))));

        $this->confirmRestore($import, $this->source, $this->teacher);
        $this->assertSame($this->photos['Bruno Fictício'], $this->photosIn($this->source)['Bruno Fictício']);
    }

    /** In a school the restored classes come without a teacher: the preview says the photos do not go in now. */
    #[Test]
    public function an_institutional_restore_says_before_confirming_that_the_photos_do_not_go_in(): void
    {
        $file = $this->export(true);
        $owner = User::factory()->withoutOrganization()->create();
        $school = Organization::factory()->institutional()->create(['owner_id' => $owner->id]);
        $school->members()->attach($owner, ['joined_at' => now()]);
        $this->subscribeOrganizationTo($school, 'pro');

        $this->actingAs($owner)->withSession(['organization_id' => $school->id])->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $school->id)->latest('id')->firstOrFail();

        $this->actingAs($owner)->withSession(['organization_id' => $school->id])
            ->get("/data-imports/{$import->ulid}")
            ->assertInertia(fn ($page) => $page->where('images.photos', 0)->where('images.logo', true)
                ->where('images.kept', fn ($kept): bool => collect($kept)->contains(fn (array $entry): bool => $entry['count'] === 2 && str_contains($entry['reason'], 'ficam sem professor'))));
    }

    /**
     * An archived class takes no change to its list: the preview says the photos stay in the file, and the
     * restore does exactly that.
     */
    #[Test]
    public function the_photos_of_an_archived_class_are_announced_as_kept_and_then_kept(): void
    {
        $this->inOrganization($this->source, fn () => SchoolClass::query()->get()->each(
            fn (SchoolClass $class) => $class->forceFill(['archived_at' => now()])->save(),
        ));
        $file = $this->export(true);
        [$user, $destination] = $this->newAccount();
        $this->subscribeOrganizationTo($destination, 'pro');

        $this->actingAs($user)->withSession(['organization_id' => $destination->id])->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->latest('id')->firstOrFail();

        $this->actingAs($user)->withSession(['organization_id' => $destination->id])
            ->get("/data-imports/{$import->ulid}")
            ->assertInertia(fn ($page) => $page->where('images.photos', 0)
                ->where('images.kept', [['reason' => 'A turma fica arquivada; a fotografia fica no ficheiro.', 'count' => 2]]));

        $this->confirmRestore($import, $destination, $user);

        $summary = $import->fresh()->summary;
        $this->assertSame(0, $summary['student_photos_restored']);
        $this->assertSame(2, $summary['student_photos_kept']);
    }

    /** A class in a higher-education year is not one `write()` looks at (`inSchool()`): neither does the preview. */
    #[Test]
    public function the_preview_does_not_count_a_photo_through_a_higher_education_class(): void
    {
        [$user, $destination] = $this->newAccount();

        $result = $this->inOrganization($destination, fn () => app(WriteBackupImages::class)->eligibility(
            ['photos' => ['aluno' => 'x']],
            [
                'students' => [['ulid' => 'aluno', 'classification' => 'new']],
                'enrollments' => [['ulid' => 'inscricao', 'classification' => 'new']],
                'classes' => [['ulid' => 'turma', 'classification' => 'new', 'academic_year_ulid' => 'ano']],
                'academic_years' => [['ulid' => 'ano', 'level' => 'higher']],
            ],
            ['enrollments' => [['ulid' => 'inscricao', 'student_ulid' => 'aluno', 'class_ulid' => 'turma']]],
            $destination,
            $user,
        ));

        $this->assertSame(0, $result['photos']);
    }

    #[Test]
    public function a_student_who_left_does_not_travel_with_a_photo(): void
    {
        $this->inOrganization($this->source, function (): void {
            $bruno = $this->identityOf('Bruno Fictício');
            Enrollment::query()->where('student_id', $bruno->student_id)->update(['status' => 'transferred_out', 'left_on' => '2025-11-01']);
        });

        $zip = new ZipArchive;
        $zip->open($this->export(true)->getPathname());
        $index = json_decode((string) $zip->getFromName(BackupImages::INDEX_ENTRY), true);
        $zip->close();

        $this->assertCount(1, $index['student_photos']);
    }

    #[Test]
    public function repeated_index_rows_or_a_row_naming_another_students_entry_are_refused(): void
    {
        $path = $this->export(true)->getPathname();
        $zip = new ZipArchive;
        $zip->open($path);
        $index = json_decode((string) $zip->getFromName(BackupImages::INDEX_ENTRY), true);
        [$first, $second] = $index['student_photos'];
        $index['student_photos'] = [$first, $first, $first, ['student_ulid' => $second['student_ulid'], 'entry' => $first['entry'], 'sha256' => $first['sha256']]];
        $zip->addFromString(BackupImages::INDEX_ENTRY, (string) json_encode($index));
        $zip->close();

        [$user, $destination] = $this->newAccount();
        $this->subscribeOrganizationTo($destination, 'pro');
        $this->actingAs($user)->withSession(['organization_id' => $destination->id])->post('/data-imports', ['file' => new UploadedFile($path, 'backup.zip', 'application/zip', null, true)])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->latest('id')->firstOrFail();

        $stored = $import->canonical_snapshot[DataImportController::IMAGES_KEY];
        $this->assertCount(1, $stored['photos']);
        $this->assertSame(3, $stored['refused']);
    }

    #[Test]
    public function a_json_file_on_its_own_keeps_the_limit_it_always_had(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'grande').'.json';
        file_put_contents($path, '{"schema_version": 62, "x": "'.str_repeat('a', 21 * 1024 * 1024).'"}');

        [$user, $destination] = $this->newAccount();
        $this->subscribeOrganizationTo($destination, 'pro');
        $this->actingAs($user)->withSession(['organization_id' => $destination->id])
            ->post('/data-imports', ['file' => new UploadedFile($path, 'backup.json', 'application/json', null, true)])
            ->assertSessionHasErrors('file');
        $this->assertSame([], Storage::disk('local')->allFiles('data-imports'));
    }

    #[Test]
    public function the_prune_removes_a_folder_of_images_no_import_points_at(): void
    {
        $disk = Storage::disk('local');
        $disk->put('data-imports/perdida-imagens/01j0000000000000000000000a.png', $this->logo);
        touch($disk->path('data-imports/perdida-imagens/01j0000000000000000000000a.png'), now()->subDays(3)->getTimestamp());
        $disk->put('data-imports/recente-imagens/01j0000000000000000000000b.png', $this->logo);

        $this->artisan('data-imports:prune')->assertSuccessful();

        $this->assertFalse($disk->directoryExists('data-imports/perdida-imagens'));
        $this->assertTrue($disk->directoryExists('data-imports/recente-imagens'), 'Uma pasta recente pode ser de um carregamento em curso.');
    }

    #[Test]
    public function an_unexpected_failure_while_reading_the_upload_leaves_nothing_behind(): void
    {
        $file = $this->export(true);
        [$user, $destination] = $this->newAccount();
        $this->subscribeOrganizationTo($destination, 'pro');
        $this->mock(ValidateBackupPayload::class, fn ($mock) => $mock->shouldReceive('validate')->andThrow(new RuntimeException('Falha inesperada.')));

        $this->withoutExceptionHandling();

        try {
            $this->actingAs($user)->withSession(['organization_id' => $destination->id])->post('/data-imports', ['file' => $file]);
            $this->fail('A falha devia ter chegado aqui.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Falha inesperada.', $exception->getMessage());
        }

        $this->assertSame([], Storage::disk('local')->allFiles('data-imports'));
    }

    /** The photos are streamed from the disk into the ZIP: an export with many big photos stays light in memory. */
    #[Test]
    public function an_export_with_many_big_photos_does_not_hold_them_in_memory(): void
    {
        $big = self::png(64, 64, [9, 9, 9]).random_bytes(4 * 1024 * 1024);

        $this->inOrganization($this->source, function () use ($big): void {
            $class = SchoolClass::query()->where('label', '7.º A')->firstOrFail();

            for ($index = 0; $index < 30; $index++) {
                $student = Student::factory()->recycle($this->source)->create();
                $identity = StudentIdentity::create(['student_id' => $student->id, 'organization_id' => $this->source->id, 'display_name' => "Aluno Fictício {$index}"]);
                Enrollment::factory()->recycle($this->source)->create(['class_id' => $class->id, 'student_id' => $student->id, 'class_number' => 10 + $index, 'enrolled_on' => '2025-09-01']);
                Storage::disk('local')->put("student-photos/grande-{$index}.png", $big);
                $identity->update(['photo_path' => "student-photos/grande-{$index}.png"]);
            }
        });

        gc_collect_cycles();
        $before = memory_get_usage(true);
        memory_reset_peak_usage();
        $zip = $this->export(true);
        $peak = memory_get_peak_usage(true) - $before;

        $this->assertGreaterThan(120 * 1024 * 1024, filesize($zip->getPathname()));
        $this->assertLessThan(64 * 1024 * 1024, $peak, 'As fotografias não passam pela memória do processo.');
    }

    /** The preview counts the enrolments the restore creates: an existing student whose enrolment comes back gets the photo, and the preview says so. */
    #[Test]
    public function the_preview_counts_the_enrolment_the_restore_brings_back(): void
    {
        [$studentId, $enrollmentId] = $this->inOrganization($this->source, function (): array {
            $class = SchoolClass::query()->where('label', '7.º A')->firstOrFail();
            $student = Student::factory()->recycle($this->source)->create();
            $identity = StudentIdentity::create(['student_id' => $student->id, 'organization_id' => $this->source->id, 'display_name' => 'Carla Fictícia']);
            $enrollment = Enrollment::factory()->recycle($this->source)->create(['class_id' => $class->id, 'student_id' => $student->id, 'class_number' => 20, 'enrolled_on' => '2025-09-01']);
            app(StudentPhotoService::class)->storeBytes($identity, self::png(64, 64, [5, 5, 5]), 'png');

            return [$student->id, $enrollment->id];
        });
        $file = $this->export(true);

        $this->inOrganization($this->source, function () use ($studentId, $enrollmentId): void {
            Enrollment::query()->whereKey($enrollmentId)->forceDelete();
            StudentIdentity::query()->where('student_id', $studentId)->firstOrFail()->update(['photo_path' => null]);
        });

        $this->subscribeOrganizationTo($this->source, 'pro');
        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->source->id])->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $this->source->id)->latest('id')->firstOrFail();

        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->source->id])
            ->get("/data-imports/{$import->ulid}")->assertInertia(fn ($page) => $page->where('images.photos', 1));

        $this->confirmRestore($import, $this->source, $this->teacher);
        $this->assertSame(1, $import->fresh()->summary['student_photos_restored']);
    }
}
