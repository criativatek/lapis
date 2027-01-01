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
use Illuminate\Support\Collection;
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
            // Locked: a photo uploaded by hand at the same moment is never overwritten.
            $identity = $studentId === null ? null : StudentIdentity::query()->where('student_id', $studentId)->lockForUpdate()->first();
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

    /**
     * What `write()` would do, for the preview, by the same rules: how many photos go in, how
     * many stay out and why, and whether the logo goes in. Computed on the plan (a student or
     * class the restore creates counts as the restore will leave it).
     *
     * @param  array<string, mixed>  $images
     * @param  array<string, array<int, array<string, mixed>>>  $rows
     * @param  array<string, mixed>  $canonical
     * @return array{photos: int, kept: list<array{reason: string, count: int}>, logo: bool, logo_in_file: bool}
     */
    public function eligibility(array $images, array $rows, array $canonical, Organization $organization, User $actor): array
    {
        $students = collect($rows['students'] ?? [])->keyBy('ulid');
        $classes = collect($rows['classes'] ?? [])->keyBy('ulid');
        $higherYears = collect($rows['academic_years'] ?? [])->where('level', 'higher')->pluck('ulid')->flip();
        // Only the enrolments this restore WILL create (`new` in the plan): `write()` runs after
        // them, so they count — for a new student and for one that already exists alike.
        $newEnrollments = collect($rows['enrollments'] ?? [])->where('classification', 'new')->pluck('ulid')->flip();
        $classesOfStudent = collect(is_array($canonical['enrollments'] ?? null) ? $canonical['enrollments'] : [])
            ->filter(fn (mixed $row): bool => is_array($row) && $newEnrollments->has($row['ulid'] ?? null))
            ->groupBy('student_ulid')->map(fn ($group) => $group->pluck('class_ulid')->all());
        $eligible = 0;
        $kept = [];

        foreach (array_keys(is_array($images['photos'] ?? null) ? $images['photos'] : []) as $ulid) {
            $reason = $this->photoRefusal((string) $ulid, $students->get((string) $ulid), $classesOfStudent->get((string) $ulid, []), $classes, $higherYears, $organization, $actor);

            if ($reason === null) {
                $eligible++;
            } else {
                $kept[$reason] = ($kept[$reason] ?? 0) + 1;
            }
        }

        $logoInFile = is_string($images['logo'] ?? null);
        $logo = $logoInFile && Gate::forUser($actor)->allows('updateIdentity', $organization)
            && OrganizationIdentity::query()->where('organization_id', $organization->getKey())->whereNotNull('logo_path')->doesntExist();

        return [
            'photos' => $eligible,
            'kept' => array_map(fn (string $reason, int $count): array => ['reason' => $reason, 'count' => $count], array_keys($kept), $kept),
            'logo' => $logo,
            'logo_in_file' => $logoInFile,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $student
     * @param  array<mixed>  $classUlids
     * @param  Collection<string, array<string, mixed>>  $classes
     * @param  Collection<array-key, mixed>  $higherYears  os anos do Ensino Superior do plano, por ulid
     */
    private function photoRefusal(string $ulid, ?array $student, array $classUlids, Collection $classes, Collection $higherYears, Organization $organization, User $actor): ?string
    {
        $classification = $student['classification'] ?? null;

        if (($classification === 'existing' || ($student['history_anchor'] ?? false) === true) && isset($student['existing_id'])) {
            $identity = StudentIdentity::query()->where('student_id', $student['existing_id'])->first();

            if ($identity === null) {
                return (string) __('O aluno ainda não tem nome na conta.');
            }

            if ($identity->photo_path !== null) {
                return (string) __('O aluno já tem fotografia: fica a de hoje.');
            }

            if ($this->canManageRosterOf((int) $student['existing_id'], $actor)) {
                return null;
            }
        } elseif ($classification !== 'new') {
            return (string) __('O aluno não é restaurado.');
        }

        // A turma arquivada não aceita alterações à lista (`manageRoster`), seja a que já existe ou a que o restauro cria.
        $archived = false;

        // The classes of the enrolments this restore creates for the student.
        foreach ($classUlids as $classUlid) {
            $class = $classes->get((string) $classUlid);

            // Uma turma criada pelo restauro, pelas regras com que `write()` a vai encontrar: num ano da
            // escola (`inSchool()`) e não arquivada.
            if (($class['classification'] ?? null) === 'new' && $organization->isPersonal()) {
                if ($higherYears->has($class['academic_year_ulid'] ?? '')) {
                    continue;
                }

                if (($class['archived_at'] ?? null) === null) {
                    return null;
                }

                $archived = true;
            }

            // As `writeClasses()` maps them: an existing class, or one whose data changed (anchor).
            if ((($class['classification'] ?? null) === 'existing' || ($class['history_anchor'] ?? false) === true) && isset($class['existing_id'])) {
                $model = SchoolClass::query()->inSchool()->find($class['existing_id']);

                if ($model instanceof SchoolClass && Gate::forUser($actor)->allows('manageRoster', $model)) {
                    return null;
                }

                $archived = $archived || ($model instanceof SchoolClass && $model->isArchived());
            }
        }

        if ($archived) {
            return (string) __('A turma fica arquivada; a fotografia fica no ficheiro.');
        }

        return $organization->isPersonal()
            ? (string) __('Não gere a lista de nenhuma turma deste aluno.')
            : (string) __('Numa escola, as turmas restauradas ficam sem professor até serem atribuídas: as fotografias destes alunos não entram agora. Guarde a cópia para as repor depois.');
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

        $identity = OrganizationIdentity::query()->where('organization_id', $organization->getKey())->lockForUpdate()->first();

        if ($identity !== null && $identity->logo_path !== null) {
            return false;
        }

        $bytes = (string) $disk->get($path);
        $extension = BackupImages::extensionOf($bytes);

        if ($extension === null || ! BackupImages::isValidLogo($bytes)) {
            return false;
        }

        $target = SchoolLogoService::DIRECTORY.'/'.Str::uuid().'.'.$extension;

        if (! $disk->put($target, $bytes)) {
            throw new \RuntimeException('Não foi possível guardar o logótipo do backup.');
        }

        $this->written[] = $target;

        $identity ??= new OrganizationIdentity;
        $identity->forceFill(['organization_id' => $organization->getKey(), 'logo_path' => $target])->save();

        return true;
    }

    private function canManageRosterOf(int $studentId, User $actor): bool
    {
        $classIds = Enrollment::query()->where('student_id', $studentId)->pluck('class_id')->unique();

        return SchoolClass::query()->inSchool()->whereKey($classIds)->get()
            ->contains(fn (SchoolClass $class): bool => Gate::forUser($actor)->allows('manageRoster', $class));
    }
}
