<?php

namespace App\Actions\Classes;

use App\Models\AssessmentProfileVersion;
use App\Models\SchoolClass;
use App\Support\Assessment\GradeLevelLabel;

/**
 * As duas guardas da associação do perfil a partir do F1 (o «Associar» do
 * ProfileRequirementResolver e da faixa de regresso), antes de
 * ClassController::updateProfile fazer o que sempre fez (troca direta auditada
 * ou migração auditável).
 *
 * B3 — o estado esperado: o cliente diz que perfil viu na turma (nenhum, ou a
 * versão que lá estava). Se entretanto outro separador ou outra pessoa associou
 * outro, nada muda e o professor é informado. O controller chama isto DENTRO da
 * transação, com a turma bloqueada (lockForUpdate): dois pedidos com o mesmo
 * esperado não passam os dois.
 *
 * B2 — o ano de escolaridade (não o ano letivo): um perfil de outro ano de
 * escolaridade pode ser pedagogicamente legítimo, por isso não se proíbe; pede-se
 * só uma escolha explícita. Sem ano de escolaridade na turma, ou sem nenhum no
 * perfil, não há nada a comparar e não se pergunta nada.
 */
final class GuardProfileAssociation
{
    /**
     * O perfil não declara o ano de escolaridade da turma? Os anos de
     * escolaridade são texto livre: só se igualam as grafias de um número de ano
     * («7», «7º», «7.º», «7.°», com ou sem «ano»), para não avisar em falso. O resto compara-se tal
     * como está, sem espaços nas pontas.
     *
     * @param  list<string>  $profileGradeLevels
     */
    public static function gradeLevelMismatch(?string $classGradeLevel, array $profileGradeLevels): bool
    {
        $classGradeLevel = self::comparable((string) $classGradeLevel);
        $profileGradeLevels = array_values(array_filter(array_map(self::comparable(...), $profileGradeLevels), fn (string $gradeLevel): bool => $gradeLevel !== ''));

        if ($classGradeLevel === '' || $profileGradeLevels === []) {
            return false;
        }

        return ! in_array($classGradeLevel, $profileGradeLevels, true);
    }

    private static function comparable(string $gradeLevel): string
    {
        $gradeLevel = trim($gradeLevel);

        return preg_replace('/^(\d+)\s*\.?\s*[º°]?(\s*ano)?$/iu', '$1', $gradeLevel) ?? $gradeLevel;
    }

    /** Para as frases que já dizem «ano»: «7.º ano» fica «7.º». */
    public static function withoutYearWord(string $gradeLevel): string
    {
        return preg_replace('/\s+ano$/iu', '', trim($gradeLevel)) ?? $gradeLevel;
    }

    /**
     * A recusa, como erro de validação (chave => frase), ou nulo para seguir.
     *
     * @param  int|null  $currentVersionId  o perfil da turma, lido com a turma bloqueada
     * @return array<string, string>|null
     */
    public function refusal(
        SchoolClass $class,
        ?int $currentVersionId,
        AssessmentProfileVersion $version,
        ?string $expectedVersionUlid,
        bool $gradeLevelConfirmed,
    ): ?array {
        $current = $currentVersionId === null
            ? null
            : AssessmentProfileVersion::query()->with('profile:id,name')->whereKey($currentVersionId)->first();

        if (($current?->ulid) !== $expectedVersionUlid) {
            $message = $current === null
                ? 'Entretanto, esta turma deixou de ter perfil de avaliação. Nada foi alterado.'
                : "Entretanto, esta turma passou a usar o perfil «{$this->nameOf($current)}» (noutro separador ou por outra pessoa). Nada foi alterado.";

            return ['expected_profile_version' => $message];
        }

        if (! $gradeLevelConfirmed) {
            $profile = $version->profile()->with('gradeLevels')->first();
            $profileGradeLevels = array_values($profile?->gradeLevels->pluck('grade_level')->all() ?? []);

            if (self::gradeLevelMismatch($class->grade_level, $profileGradeLevels)) {
                $profileName = $profile->name ?? '';

                return ['grade_level_confirmed' => "O perfil «{$profileName}» está definido para o "
                    .GradeLevelLabel::forList(array_map(self::withoutYearWord(...), $profileGradeLevels))
                    .' ano de escolaridade, e esta turma é do '.self::withoutYearWord((string) $class->grade_level)
                    .' ano. Confirme que pretende usá-lo nesta turma.'];
            }
        }

        return null;
    }

    private function nameOf(AssessmentProfileVersion $version): string
    {
        return $version->profile->name ?? '';
    }
}
