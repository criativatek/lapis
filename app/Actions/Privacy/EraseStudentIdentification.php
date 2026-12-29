<?php

namespace App\Actions\Privacy;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\Student;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Retirada assistida da IDENTIFICAÇÃO de um estudante do Ensino Superior: o nome passa a
 * uma designação neutra, e saem o número, a data de nascimento e os textos livres. As classificações
 * ficam sob o pseudónimo — NÃO é anonimização. Corre dentro da organização do estudante (runFor).
 */
class EraseStudentIdentification
{
    public const EVENT = 'privacy.student_erased';

    public function __construct(private AuditLog $audit) {}

    public static function neutralName(Student $student): string
    {
        return "Estudante removido ({$student->pseudonym_code})";
    }

    /**
     * O que há para retirar. Só contagens e sim/não: nunca nomes, números ou textos.
     *
     * @return array<string, int|bool>
     */
    public function inspect(Student $student): array
    {
        $identity = $student->identity;
        $enrollmentIds = $student->enrollments()->pluck('id');

        return [
            'identity' => $identity !== null,
            'neutral_name' => $identity !== null && $identity->display_name === self::neutralName($student),
            'number' => $identity?->school_number !== null,
            'birth_date' => $identity?->birth_date !== null,
            'photo' => filled($identity?->photo_path),
            'higher_enrollments' => $student->enrollments()->count() - $student->enrollments()->inSchool()->count(),
            'school_enrollments' => $student->enrollments()->inSchool()->count(),
            'improvement_texts' => DB::table('higher_education_improvements')
                ->where('organization_id', $student->organization_id)->whereIn('enrollment_id', $enrollmentIds)->pluck('justification')
                ->reject(fn (string $value): bool => Crypt::decryptString($value) === AnonymiseClosedAccount::ERASED_HIGHER_EDUCATION_JUSTIFICATION)
                ->count(),
            'event_texts' => $this->texts($student, 'higher_education_score_events', ['justification', 'reason'])->count(),
            'correction_texts' => $this->texts($student, 'higher_education_corrections', ['previous', 'new', 'reason'])->count(),
            // Comentário do docente na grelha de correção: texto livre sobre o estudante.
            'grid_comments' => $this->texts($student, 'higher_education_grid_students', ['comment'])->count(),
            // Identificação que uma união de registos descartou (nome, número, data, fotografia).
            'merge_identities' => $this->mergeIdentities($student)->count(),
        ];
    }

    /** @param  array<string, int|bool>  $found */
    public function isDone(array $found): bool
    {
        return $found['neutral_name'] && ! $found['number'] && ! $found['birth_date']
            && $found['improvement_texts'] === 0 && $found['event_texts'] === 0 && $found['correction_texts'] === 0 && $found['grid_comments'] === 0 && $found['merge_identities'] === 0;
    }

    public function apply(Student $student, User $operator, int $instructedBy, string $reference): void
    {
        DB::transaction(function () use ($student, $operator, $instructedBy, $reference): void {
            $student = Student::query()->whereKey($student->getKey())->lockForUpdate()->firstOrFail();
            // A mesma ordem de bloqueio da gravação do comentário: estudante, depois identidade.
            $student->setRelation('identity', $student->identity()->lockForUpdate()->first());
            $found = $this->inspect($student);
            $enrollmentIds = $student->enrollments()->pluck('id');

            // Pelo Eloquent: cifra e índice cego.
            $student->identity?->update(['display_name' => self::neutralName($student), 'school_number' => null, 'birth_date' => null]);

            // Pela tabela, como no encerramento de conta: os modelos do histórico recusam escritas.
            DB::table('higher_education_improvements')
                ->where('organization_id', $student->organization_id)->whereIn('enrollment_id', $enrollmentIds)
                ->update(['justification' => Crypt::encryptString(AnonymiseClosedAccount::ERASED_HIGHER_EDUCATION_JUSTIFICATION)]);
            $this->texts($student, 'higher_education_score_events', ['justification', 'reason'])
                ->update(['justification' => null, 'reason' => null]);
            $this->texts($student, 'higher_education_corrections', ['previous', 'new', 'reason'])
                ->update(['previous' => null, 'new' => null, 'reason' => null]);
            // A versão sobe para que um separador ainda aberto não volte a gravar o texto antigo.
            $this->texts($student, 'higher_education_grid_students', ['comment'])
                ->update(['comment' => null, 'comment_version' => DB::raw('comment_version + 1')]);
            $this->mergeIdentities($student)->update(['discarded_identity' => null]);

            $this->audit->record(self::EVENT, $student, $operator,
                'Retirada assistida da identificação de estudante do Ensino Superior, por instrução do titular da conta.',
                [
                    'instructed_by' => $instructedBy,
                    'register_ref' => $reference,
                    'enrollments' => $enrollmentIds->count(),
                    'improvement_texts' => $found['improvement_texts'],
                    'event_texts' => $found['event_texts'],
                    'correction_texts' => $found['correction_texts'],
                    'grid_comments' => $found['grid_comments'],
                    'merge_identities' => $found['merge_identities'],
                ]);
        });
    }

    private function mergeIdentities(Student $student): Builder
    {
        return DB::table('student_merges')
            ->where('organization_id', $student->organization_id)
            ->where('kept_student_id', $student->getKey())
            ->whereNotNull('discarded_identity');
    }

    /** @param  list<string>  $columns */
    private function texts(Student $student, string $table, array $columns): Builder
    {
        return DB::table($table)
            ->where('organization_id', $student->organization_id)
            ->whereIn('enrollment_id', $student->enrollments()->pluck('id'))
            ->where(function ($query) use ($columns): void {
                foreach ($columns as $column) {
                    $query->orWhereNotNull($column);
                }
            });
    }
}
