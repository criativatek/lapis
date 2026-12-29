<?php

namespace App\Models;

use App\Services\Classes\ClassIdentityTones;
use App\Services\Classes\ClassSubstitutions;
use App\Services\Classes\ClassTeachingHistory;
use App\Support\Sharing\InstrumentSharing;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * A ligação professor ↔ turma (`class_teachers`), com o papel e a cor de
 * identidade que ESSE professor dá à turma.
 *
 * O tom nasce aqui, no `creating`, para que TODO o caminho que associa um
 * professor a uma turma (`$class->teachers()->attach(...)`: criar turma,
 * reatribuir, importar backup, seeders) o receba sem se lembrar de o pedir.
 * O `attach()` de uma relação com pivot personalizado grava pelo modelo e por
 * isso dispara este evento; um `insert` à mão em `class_teachers` não — não o
 * faças. Um tom passado explicitamente é respeitado.
 *
 * O HISTÓRICO DA RESPONSABILIDADE (`class_teaching_periods`) escreve-se aqui também, e só
 * aqui: `created` abre um período, `deleted` fecha o que estava em vigor, e uma mudança de
 * `role` fecha um e abre outro. O `attach()` e o `detach()` de uma relação com pivot
 * personalizado passam pelo modelo e por isso disparam estes eventos. A razão e o autor do ato
 * vêm do caminho (`ClassTeachingHistory::starting()` / `ending()`). Esta tabela continua a ser
 * a única fonte de «quem leciona hoje» e de todas as permissões.
 *
 * UM SUBSTITUTO É UMA LIGAÇÃO `co_teacher`, e quem fica em passagem de testemunho é uma
 * ligação `observer`: papéis que já existiam. O que os distingue é uma linha de
 * `class_substitutions` (`ClassSubstitutions`), que deixa de estar em vigor quando a ligação
 * é apagada, seja por que caminho for.
 *
 * @property int $id
 * @property int $class_id
 * @property int $user_id
 * @property string $role
 * @property ClassIdentityTone|null $identity_tone
 */
#[Fillable(['class_id', 'user_id', 'role', 'identity_tone'])]
class ClassTeacher extends Pivot
{
    protected $table = 'class_teachers';

    public $incrementing = true;

    protected function casts(): array
    {
        return [
            'identity_tone' => ClassIdentityTone::class,
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $pivot): void {
            if ($pivot->identity_tone !== null) {
                return;
            }

            $class = SchoolClass::withoutGlobalScopes()->find($pivot->class_id);

            if ($class !== null) {
                $pivot->identity_tone = app(ClassIdentityTones::class)->nextFor((int) $pivot->user_id, $class);
            }
        });

        static::created(fn (self $pivot) => app(ClassTeachingHistory::class)->opened($pivot));

        static::deleted(function (self $pivot): void {
            app(ClassTeachingHistory::class)->closed($pivot);
            // Uma substituição não fica em vigor sem a ligação que explicava.
            app(ClassSubstitutions::class)->linkRemoved($pivot);
            // Quem perde a turma deixa de sustentar as partilhas dos elementos dela, de vez.
            app(InstrumentSharing::class)->revokeForLostClass((int) $pivot->user_id, (int) $pivot->class_id, 'link_removed');
        });

        static::updated(function (self $pivot): void {
            if ($pivot->wasChanged('role')) {
                app(ClassTeachingHistory::class)->roleChanged($pivot);

                if (! in_array($pivot->role, InstrumentSharing::SHARING_ROLES, true)) {
                    app(InstrumentSharing::class)->revokeForLostClass((int) $pivot->user_id, (int) $pivot->class_id, 'role_changed');
                }
            }
        });
    }
}
