<?php

namespace App\Services\Assessment;

use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Classes\ClassProfileUpdateOffer;
use Illuminate\Support\Facades\Gate;

/**
 * O histórico de versões de um perfil, já legível: cada versão com o seu estado,
 * datas, quem a ativou, a nota de alteração e quantas turmas a usam; e as turmas
 * que o utilizador pode ver, cada uma com a versão que usa.
 *
 * Só leitura. Nada aqui altera uma turma: quem decide aplicar uma versão é o
 * professor da turma, pela pré-visualização de impacto.
 */
class ProfileVersionHistory
{
    public function __construct(protected ClassProfileUpdateOffer $offer) {}

    /**
     * @return array{versions: array<int, array<string, mixed>>, classes: array<int, array<string, mixed>>, hidden_class_count: int}
     */
    public function for(AssessmentProfile $profile): array
    {
        $versions = $profile->versions()->with(['scale', 'domains'])->get();
        $byId = $versions->keyBy('id');

        $classes = SchoolClass::query()
            ->whereIn('assessment_profile_version_id', $versions->modelKeys())
            ->orderBy('label')
            ->get();

        $countByVersion = $classes->countBy('assessment_profile_version_id');
        $visible = $classes->filter(fn (SchoolClass $class): bool => Gate::allows('view', $class))->values();

        $rows = $versions->sortByDesc('version_number')->map(function (AssessmentProfileVersion $version) use ($byId, $countByVersion, $profile): array {
            $activator = $version->activated_by === null ? null : User::query()->whereKey($version->activated_by)->value('name');

            return [
                'ulid' => $version->ulid,
                'number' => $version->version_number,
                'status' => $version->status->value,
                'status_label' => $version->status->userLabel(),
                'is_current' => $profile->current_version_id === $version->id,
                'created_at' => $version->created_at?->format('d/m/Y'),
                'activated_at' => $version->activated_at?->format('d/m/Y'),
                'superseded_at' => $version->superseded_at?->format('d/m/Y'),
                'superseded_by_number' => $version->superseded_by_version_id === null
                    ? null
                    : $byId->get($version->superseded_by_version_id)?->version_number,
                'activated_by' => $activator,
                'change_note' => $version->change_note,
                'scale' => $version->scale?->name,
                'domain_count' => $version->domains->count(),
                'class_count' => (int) ($countByVersion[$version->id] ?? 0),
            ];
        })->values()->all();

        $classRows = $visible->map(function (SchoolClass $class) use ($byId): array {
            $offer = $this->offer->for($class);

            return [
                'ulid' => $class->ulid,
                'label' => $class->label,
                'version_number' => $byId->get($class->assessment_profile_version_id)?->version_number,
                'archived' => $class->isArchived(),
                'review_url' => $offer['review_url'] ?? null,
                'available_version_number' => $offer['version_number'] ?? null,
            ];
        })->values()->all();

        return [
            'versions' => $rows,
            'classes' => $classRows,
            'hidden_class_count' => $classes->count() - $visible->count(),
        ];
    }
}
