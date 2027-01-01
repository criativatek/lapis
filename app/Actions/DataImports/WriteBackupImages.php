<?php

namespace App\Actions\DataImports;

use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\OrganizationIdentity;
use App\Models\SchoolClass;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Services\Documents\SchoolLogoService;
use App\Services\StudentPhotoService;
use App\Support\Backup\BackupImages;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Repõe as fotografias dos alunos e o logótipo que a cópia trazia (`BackupImages`), já lidos e
 * verificados no carregamento, DENTRO da transação do restauro.
 *
 * SÓ ACRESCENTA, como o resto do restauro: uma fotografia só entra num aluno que ficou sem
 * fotografia (criado agora, ou que já existia sem ela), e o logótipo só numa escola sem logótipo.
 *
 * AS REGRAS DOS CARREGAMENTOS: a fotografia de um aluno só se põe por quem pode gerir a lista de
 * uma turma onde o aluno está (`SchoolClassPolicy::manageRoster`), como na ficha do aluno; o
 * logótipo só pelo dono da organização (`OrganizationPolicy::updateIdentity`). Os bytes voltam a
 * ser confirmados como imagem antes de escritos.
 *
 * OS FICHEIROS NÃO SÃO TRANSACIONAIS: cada ficheiro escrito fica registado, e se a transação
 * falhar (`ExecuteDataImport`) `discardWritten()` apaga-os — a conta fica como estava, sem
 * ficheiros órfãos.
 */
class WriteBackupImages
{
    /** @var list<string> */
    private array $written = [];

    public function __construct(private readonly StudentPhotoService $photos) {}

    /**
     * @param  array<string, mixed>  $images  `canonical_snapshot[DataImportController::IMAGES_KEY]`
     * @param  array<string, int>  $studentIdsByUlid  the students this restore created or found
     * @return array{photos_restored: int, photos_kept: int, logo_restored: bool}
     */
    public function write(array $images, array $studentIdsByUlid, Organization $organization, User $actor): array
    {
        $this->written = [];
        $disk = Storage::disk('local');
        $restored = 0;
        $kept = 0;

        foreach (is_array($images['photos'] ?? null) ? $images['photos'] : [] as $ulid => $path) {
            $studentId = $studentIdsByUlid[(string) $ulid] ?? null;
            $identity = $studentId === null ? null : StudentIdentity::query()->where('student_id', $studentId)->first();
            $bytes = is_string($path) && $disk->exists($path) ? (string) $disk->get($path) : null;
            $extension = $bytes === null ? null : BackupImages::extensionOf($bytes);

            if ($identity === null || $identity->photo_path !== null || $extension === null || strlen((string) $bytes) > BackupImages::MAX_PHOTO_BYTES
                || ! $this->canManageRosterOf((int) $studentId, $actor)) {
                $kept++;

                continue;
            }

            $this->written[] = $this->photos->storeBytes($identity, (string) $bytes, $extension);
            $restored++;
        }

        return ['photos_restored' => $restored, 'photos_kept' => $kept, 'logo_restored' => $this->logo($images['logo'] ?? null, $organization, $actor)];
    }

    /** Deletes every file this restore wrote: the transaction around it was rolled back. */
    public function discardWritten(): void
    {
        foreach ($this->written as $path) {
            Storage::disk('local')->delete($path);
        }

        $this->written = [];
    }

    private function logo(mixed $path, Organization $organization, User $actor): bool
    {
        $disk = Storage::disk('local');

        if (! is_string($path) || ! $disk->exists($path) || Gate::forUser($actor)->denies('updateIdentity', $organization)) {
            return false;
        }

        $identity = OrganizationIdentity::query()->where('organization_id', $organization->getKey())->first();

        if ($identity !== null && $identity->logo_path !== null) {
            return false;
        }

        $bytes = (string) $disk->get($path);
        $extension = BackupImages::extensionOf($bytes);

        if ($extension === null || ! BackupImages::isValidLogo($bytes)) {
            return false;
        }

        $target = SchoolLogoService::DIRECTORY.'/'.Str::uuid().'.'.$extension;
        $disk->put($target, $bytes);
        $this->written[] = $target;

        $identity ??= new OrganizationIdentity;
        $identity->forceFill(['organization_id' => $organization->getKey(), 'logo_path' => $target])->save();

        return true;
    }

    private function canManageRosterOf(int $studentId, User $actor): bool
    {
        $classIds = Enrollment::query()->where('student_id', $studentId)->pluck('class_id')->unique();

        return SchoolClass::query()->whereKey($classIds)->get()
            ->contains(fn (SchoolClass $class): bool => Gate::forUser($actor)->allows('manageRoster', $class));
    }
}
