<?php

declare(strict_types=1);

namespace App\Actions\ConfigSharing;

use App\Models\AssessmentProfile;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Assessment\ProfileVersionException;
use Illuminate\Support\Facades\DB;

/**
 * Duplica um perfil NO MESMO ano letivo, pelo caminho da reutilização entre
 * anos: o pacote de configuração é gerado a partir da versão corrente e escrito
 * pelo mesmo escritor, por isso a cópia é fiel (domínios, ponderações, escala,
 * regras, contagens) e nasce como perfil novo com a versão 1 em preparação.
 * Não copia turmas, classificações nem decisões.
 */
final class DuplicateAssessmentProfile
{
    public function __construct(
        private readonly GenerateConfigurationPackage $generate,
        private readonly WriteConfigurationImport $write,
        private readonly AuditLog $audit,
    ) {}

    public function handle(AssessmentProfile $source, string $name, User $actor): AssessmentProfile
    {
        // Um perfil arquivado não é sugerido como origem: recupera-se primeiro.
        if ($source->current_version_id === null || $source->isArchived()) {
            throw ProfileVersionException::nothingToDuplicate();
        }

        $name = trim($name);

        if (AssessmentProfile::query()
            ->where('academic_year_id', $source->academic_year_id)
            ->where('subject_id', $source->subject_id)
            ->where('name', $name)
            ->exists()) {
            throw ProfileVersionException::nameTaken();
        }

        return DB::transaction(function () use ($source, $name, $actor): AssessmentProfile {
            $package = $this->generate->handle(['assessment_profiles' => [$source->ulid]]);
            $package['payload']['assessment_profiles'][0]['name'] = $name;
            $package['payload']['academic_years'] = [];
            $package['components'] = array_values(array_filter(
                $package['components'],
                fn (string $component): bool => $component !== 'academic_years',
            ));

            $result = $this->write->handle($package, ['assessment_profile']);

            if ($result['created'] === 0) {
                throw ProfileVersionException::nameTaken();
            }

            /** @var AssessmentProfile $copy */
            $copy = AssessmentProfile::query()
                ->where('academic_year_id', $source->academic_year_id)
                ->where('subject_id', $source->subject_id)
                ->where('name', $name)
                ->firstOrFail();

            // O escritor procura a escala pelo nome e tipo; a cópia fica na MESMA
            // escala da versão de origem, sem depender de nomes.
            $draft = $copy->draftVersion();
            if ($draft !== null && $draft->scale_id !== $source->currentVersion?->scale_id) {
                $draft->update(['scale_id' => $source->currentVersion?->scale_id]);
            }

            $this->audit->record(
                'assessment_profile.duplicated',
                $copy,
                $actor,
                'Perfil de avaliação duplicado no mesmo ano letivo.',
                ['source_profile_id' => $source->id, 'assessment_profile_id' => $copy->id],
            );

            return $copy;
        });
    }
}
