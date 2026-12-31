<?php

namespace Tests\Feature\Retention\Concerns;

use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Support\Retention\RetentionPolicy;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;

/**
 * Uma conta pessoal com o encerramento devido e a fotografia de um aluno no disco privado, e um
 * disco que recusa eliminar os caminhos dados. Nomes fictícios, com marcas para procurar fugas.
 */
trait StagesPendingClosures
{
    protected const STUDENT_NAME = 'Aluno Ficticio Marca';

    protected const TEACHER_NAME = 'Professora Ficticia Marca';

    protected const TEACHER_EMAIL = 'professora.ficticia@exemplo.invalid';

    /**
     * @return array{user: User, photo: string, identity: int}
     */
    protected function dueAccountWithPhoto(): array
    {
        $user = User::factory()->create(['name' => self::TEACHER_NAME, 'email' => self::TEACHER_EMAIL]);
        $personal = $user->personalOrganization();
        $this->assertNotNull($personal);

        $photo = 'student-photos/'.Str::ulid().'.jpg';
        Storage::disk('local')->put($photo, 'fotografia');

        $identity = app(CurrentOrganization::class)->runFor($personal, function () use ($personal, $photo): int {
            $student = Student::factory()->recycle($personal)->create();

            return (int) StudentIdentity::create([
                'student_id' => $student->getKey(),
                'organization_id' => $personal->getKey(),
                'display_name' => self::STUDENT_NAME,
                'photo_path' => $photo,
            ])->getKey();
        });

        $days = app(RetentionPolicy::class)->personalAccountClosureDays();
        $user->forceFill([
            'closure_requested_at' => now()->subDays($days + 1),
            'scheduled_deletion_at' => now()->subDay(),
        ])->save();

        return ['user' => $user->refresh(), 'photo' => $photo, 'identity' => $identity];
    }

    /**
     * Põe no lugar do disco `local` um que não elimina os caminhos dados: lança a exceção dada,
     * ou responde `false` (sem exceção). Devolve o disco original, para o repor.
     *
     * @param  list<string>  $paths
     */
    protected function refuseToDelete(array $paths, ?\Throwable $exception = null, bool $answerFalse = false): FilesystemAdapter
    {
        /** @var FilesystemAdapter $working */
        $working = Storage::disk('local');
        $refusing = Mockery::mock($working);
        $refusing->shouldReceive('delete')->andReturnUsing(function (mixed $path) use ($working, $paths, $exception, $answerFalse): bool {
            if (in_array($path, $paths, true)) {
                if ($answerFalse) {
                    return false;
                }

                throw $exception ?? new \RuntimeException('disco indisponível');
            }

            return $working->delete($path);
        });
        Storage::set('local', $refusing);

        return $working;
    }
}
