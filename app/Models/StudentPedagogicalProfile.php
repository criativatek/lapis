<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * O PERFIL PEDAGÓGICO de um aluno (E13, contributo 1, decisão 5; docs/domain-model.md
 * §10.20): interesses, potencialidades e atividades extraescolares pedagogicamente
 * relevantes. UM por aluno, da ORGANIZAÇÃO — não da turma, nem de um acompanhamento. A
 * caracterização de cada turma (`enrollment_characterisations`) continua como está, ao lado.
 *
 * Tudo opcional. Os textos são cifrados em repouso e nunca entram em pesquisas, emails,
 * notificações, títulos de página, registos de auditoria nem em contexto enviado à IA.
 *
 * QUEM: lê e escreve quem tem HOJE uma relação com o aluno
 * (StudentAccess::keepsPedagogicalProfile) — leciona uma turma em que está inscrito hoje,
 * sem ser como observador, ou acompanha-o hoje. Cada parte guarda quem a mudou por último e
 * quando; `lock_version` impede que uma gravação apague outra feita entretanto.
 *
 * Nenhum campo de saúde: o formulário di-lo, e os textos descrevem interesses, potencialidades
 * e atividades — nunca diagnósticos nem terapias.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $student_id
 * @property string|null $interests
 * @property int|null $interests_updated_by
 * @property CarbonImmutable|null $interests_updated_at
 * @property string|null $strengths
 * @property int|null $strengths_updated_by
 * @property CarbonImmutable|null $strengths_updated_at
 * @property int|null $activities_updated_by
 * @property CarbonImmutable|null $activities_updated_at
 * @property int $lock_version
 * @property int $created_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
// Sem atributos preenchíveis em massa: só a ação (SavePedagogicalProfile) escreve, com `forceFill`.
class StudentPedagogicalProfile extends Model
{
    use BelongsToOrganization, HasUlids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    protected function casts(): array
    {
        return [
            'interests' => 'encrypted',
            'strengths' => 'encrypted',
            'interests_updated_at' => 'datetime',
            'strengths_updated_at' => 'datetime',
            'activities_updated_at' => 'datetime',
            'lock_version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Student, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * @return HasMany<StudentExternalActivity, $this>
     */
    public function activities(): HasMany
    {
        return $this->hasMany(StudentExternalActivity::class)->orderBy('position')->orderBy('id');
    }
}
