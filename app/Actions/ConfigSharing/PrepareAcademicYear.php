<?php

declare(strict_types=1);

namespace App\Actions\ConfigSharing;

use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\User;
use App\Rules\AcademicYearAcceptsNewClasses;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/**
 * «Preparar o ano letivo» (9.4): reutiliza, de uma só vez, perfis de outros anos
 * no ano de destino, pelo MESMO mecanismo da reutilização de um perfil
 * (`BuildYearReusePackage` + `WriteConfigurationImport`). Não há lógica nova de
 * cópia: cada perfil escolhido segue o caminho que a reutilização individual já
 * percorre, e a regra que recusa duplicados é a do plano de importação.
 *
 * O QUE NUNCA SE COPIA: turmas, alunos, classificações, pontuações, registos,
 * medidas e intervenções. O pacote de configuração só transporta o perfil
 * (critérios/domínios, ponderações, escala, regras) — as cópias nascem em
 * preparação, para o professor as rever e ativar.
 */
final class PrepareAcademicYear
{
    public function __construct(
        private readonly BuildYearReusePackage $buildPackage,
        private readonly BuildConfigurationImportPlan $plans,
        private readonly WriteConfigurationImport $write,
        private readonly AuditLog $audit,
    ) {}

    /**
     * Os perfis de OUTROS anos que se podem reutilizar neste, cada um com a
     * indicação de já existir um equivalente no ano de destino.
     *
     * @return list<array{profile: AssessmentProfile, exists: bool}>
     */
    public function candidates(AcademicYear $target): array
    {
        $profiles = AssessmentProfile::query()
            ->suggestible()
            ->where('academic_year_id', '!=', $target->id)
            ->whereIn('academic_year_id', AcademicYear::query()->forSchool()->select('academic_years.id'))
            ->with(['academicYear', 'subject', 'gradeLevels'])
            ->get()
            ->sortBy([
                fn (AssessmentProfile $a, AssessmentProfile $b): int => $b->academicYear->starts_on <=> $a->academicYear->starts_on,
                fn (AssessmentProfile $a, AssessmentProfile $b): int => strcmp($a->subject->name, $b->subject->name),
                fn (AssessmentProfile $a, AssessmentProfile $b): int => strcmp($a->name, $b->name),
            ]);

        $candidates = [];

        foreach ($profiles as $profile) {
            $candidates[] = ['profile' => $profile, 'exists' => ! $this->isNewIn($profile, $target)];
        }

        return $candidates;
    }

    /**
     * Reutiliza os perfis escolhidos, numa só transação: ou entram todos ou nenhum.
     * Um perfil que já existe no destino, que é de outro ano inexistente ou que
     * não é sugerível (arquivado) recusa o conjunto — nunca se ignora em silêncio.
     *
     * @param  list<string>  $profileUlids
     * @return int quantos perfis foram criados
     */
    public function handle(AcademicYear $target, array $profileUlids, User $actor): int
    {
        // Defesa em profundidade: o controlador já recusa, mas nenhum perfil novo se prepara num ano fechado.
        if (($refusal = AcademicYearAcceptsNewClasses::profilesRefusalFor($target)) !== null) {
            throw new PrepareYearConflictException('profiles', $refusal);
        }

        return DB::transaction(function () use ($target, $profileUlids, $actor): int {
            $created = 0;

            foreach (array_values(array_unique($profileUlids)) as $ulid) {
                $profile = AssessmentProfile::query()
                    ->suggestible()
                    ->where('academic_year_id', '!=', $target->id)
                    ->whereIn('academic_year_id', AcademicYear::query()->forSchool()->select('academic_years.id'))
                    ->where('ulid', $ulid)
                    ->firstOrFail();

                $package = $this->buildPackage->handle($profile, $target);
                $result = $this->write->handle($package, ['assessment_profile']);

                if ($result['created'] === 0) {
                    throw new AlreadyInTargetYearException($profile->name);
                }

                $this->audit->record(
                    'configuration_package.reused',
                    subject: $profile,
                    causer: $actor,
                    summary: __('Perfil de avaliação reutilizado.'),
                    properties: ['profile_name' => $profile->name, 'target_academic_year' => $target->label, 'prepared_year' => true, ...$result],
                );

                $created += $result['created'];
            }

            return $created;
        });
    }

    private function isNewIn(AssessmentProfile $profile, AcademicYear $target): bool
    {
        $plan = $this->plans->handle($this->buildPackage->handle($profile, $target));

        foreach ($plan['rows'] as $row) {
            if ($row['type'] === 'assessment_profile') {
                return $row['status'] === 'new';
            }
        }

        return false;
    }
}
