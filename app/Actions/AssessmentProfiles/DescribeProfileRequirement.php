<?php

namespace App\Actions\AssessmentProfiles;

use App\Actions\Classes\GuardProfileAssociation;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\Organization;
use App\Models\ProfileVersionStatus;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Assessment\GradeLevelLabel;
use App\Support\Entitlements\Entitlements;
use Illuminate\Support\Facades\Gate;

/**
 * O que falta a uma turma sem perfil de avaliação, e como se resolve no próprio
 * ecrã onde o professor tropeçou nisso (F1 da experiência inicial).
 *
 * Só DESCREVE: não associa nada. A associação continua a ser a de sempre —
 * `PUT classes/{class}/profile` (ClassController::updateProfile), com a policy
 * `applyProfileVersion` e `AssessmentProfileVersion::assignmentRefusal` a
 * decidir. Aqui pergunta-se à mesma policy, para não oferecer um botão que o
 * servidor depois recusaria.
 *
 * «Compatível» é a regra do `soleProfileFor` de classes/Create.vue: um perfil
 * disponível (versão ativa, não arquivado) do MESMO ano letivo e da MESMA
 * disciplina da turma. Os perfis em preparação seguem a MESMA regra (ano e
 * disciplina): oferecer o rascunho de outra disciplina levava o professor a
 * tornar disponível um perfil que não serve a turma. E só contam os que têm
 * mesmo uma versão em preparação — não os que só têm versões arquivadas.
 *
 * Tudo corre dentro do tenant (global scope): perfis de outra organização nunca
 * entram. Nada de alunos: só nomes de perfis e de quem os pode gerir.
 */
class DescribeProfileRequirement
{
    public function __construct(protected Entitlements $entitlements) {}

    /**
     * @return array{
     *     class: array{ulid: string, label: string, grade_level: string|null},
     *     has_profile: bool,
     *     current_profile: array{version_ulid: string, name: string}|null,
     *     archived: bool,
     *     state: 'resolved'|'compatible'|'in_preparation'|'none',
     *     can_associate: bool,
     *     can_manage_profiles: bool,
     *     associate_url: string,
     *     profiles_url: string,
     *     create_profile_url: string,
     *     return_url: string|null,
     *     profiles: array<int, array{version_id: int, name: string, grade_levels_label: string, grade_level_mismatch: bool}>,
     *     sole_profile: array{version_id: int, name: string, grade_levels_label: string, grade_level_mismatch: bool}|null,
     *     drafts: array<int, array{ulid: string, name: string}>,
     *     who_can_associate: string|null,
     *     who_can_manage: string|null,
     * }
     */
    public function handle(SchoolClass $class, User $user, ?string $returnUrl = null): array
    {
        $hasProfile = $class->assessment_profile_version_id !== null;

        $profiles = $hasProfile ? [] : AssessmentProfile::suggestible()
            ->where('academic_year_id', $class->academic_year_id)
            ->where('subject_id', $class->subject_id)
            ->with('gradeLevels')
            ->orderBy('name')
            ->get(['id', 'name', 'current_version_id'])
            ->map(function (AssessmentProfile $profile) use ($class): array {
                $gradeLevels = array_values($profile->gradeLevels->pluck('grade_level')->all());

                return [
                    'version_id' => (int) $profile->current_version_id,
                    'name' => $profile->name,
                    // B2: o ano de escolaridade (não o ano letivo) do perfil, e se
                    // não inclui o da turma — o ecrã pede então uma escolha explícita.
                    'grade_levels_label' => GradeLevelLabel::forList(array_map(GuardProfileAssociation::withoutYearWord(...), $gradeLevels)),
                    'grade_level_mismatch' => GuardProfileAssociation::gradeLevelMismatch($class->grade_level, $gradeLevels),
                ];
            })
            ->values()
            ->all();

        $drafts = $hasProfile || $profiles !== [] ? [] : AssessmentProfile::query()
            ->whereNull('current_version_id')
            ->whereNull('archived_at')
            ->where('academic_year_id', $class->academic_year_id)
            ->where('subject_id', $class->subject_id)
            ->whereHas('versions', fn ($versions) => $versions->where('status', ProfileVersionStatus::Draft->value))
            ->orderBy('name')
            ->get(['id', 'ulid', 'name'])
            ->map(fn (AssessmentProfile $profile): array => [
                'ulid' => $profile->ulid,
                'name' => $profile->name,
            ])
            ->values()
            ->all();

        $state = match (true) {
            $hasProfile => 'resolved',
            $profiles !== [] => 'compatible',
            $drafts !== [] => 'in_preparation',
            default => 'none',
        };

        $canAssociate = Gate::forUser($user)->allows('applyProfileVersion', $class);
        // Criar e tornar disponível é de quem gere os perfis, e o módulo tem de
        // estar no plano: sem ele, a ligação levava a uma página bloqueada.
        $canManageProfiles = Gate::forUser($user)->allows('create', AssessmentProfile::class)
            && $this->entitlements->allows('assessment_profiles');

        return [
            'class' => ['ulid' => $class->ulid, 'label' => $class->label, 'grade_level' => $class->grade_level],
            'has_profile' => $hasProfile,
            // B3: o perfil que este ecrã viu — volta no `expected_profile_version`
            // da associação, e o servidor recusa se entretanto mudou.
            'current_profile' => $this->currentProfile($class),
            // Uma turma arquivada não recebe perfil novo (a policy recusa-o): a
            // resolução diz porquê, sem ações.
            'archived' => $class->isArchived(),
            'state' => $state,
            'can_associate' => $canAssociate,
            'can_manage_profiles' => $canManageProfiles,
            'associate_url' => "/classes/{$class->ulid}/profile",
            'profiles_url' => '/assessment-profiles',
            // Leva a turma consigo, para o formulário abrir com a disciplina dela.
            'create_profile_url' => "/assessment-profiles/create?class={$class->ulid}",
            'return_url' => $returnUrl,
            'profiles' => $profiles,
            'sole_profile' => count($profiles) === 1 ? $profiles[0] : null,
            'drafts' => $drafts,
            'who_can_associate' => $canAssociate || $hasProfile ? null : $this->whoCanAssociate($class),
            'who_can_manage' => $canManageProfiles || $hasProfile ? null : $this->whoCanManage($class),
        ];
    }

    /**
     * Quem pode associar, com o nome — a policy `applyProfileVersion`: o titular
     * da turma ou, numa organização pessoal sem titular, o dono.
     */
    protected function whoCanAssociate(SchoolClass $class): string
    {
        $titulars = $class->teachers()
            ->wherePivot('role', 'owner')
            ->orderBy('name')
            ->pluck('name')
            ->all();

        if ($class->isArchived()) {
            return 'Esta turma está arquivada: está disponível só para consulta e não recebe um perfil de avaliação novo. Reative-a primeiro para a avaliar.';
        }

        if ($titulars !== []) {
            $names = implode(', ', $titulars);

            return count($titulars) === 1
                ? "Só o professor titular da turma, {$names}, pode associar o perfil de avaliação. Peça-lhe que o faça."
                : "Só os professores titulares da turma ({$names}) podem associar o perfil de avaliação. Peça-lhes que o façam.";
        }

        $owner = $this->ownerName($class);

        return $owner !== null
            ? "Esta turma ainda não tem professor titular, e só o titular associa o perfil de avaliação. Peça ao responsável da organização, {$owner}, que trate disso."
            : 'Esta turma ainda não tem professor titular, e só o titular associa o perfil de avaliação. Peça ao responsável da organização que trate disso.';
    }

    /**
     * @return array{version_ulid: string, name: string}|null
     */
    protected function currentProfile(SchoolClass $class): ?array
    {
        if ($class->assessment_profile_version_id === null) {
            return null;
        }

        $version = AssessmentProfileVersion::query()->with('profile:id,name')->whereKey($class->assessment_profile_version_id)->first();

        return $version === null ? null : ['version_ulid' => $version->ulid, 'name' => $version->profile->name ?? ''];
    }

    protected function whoCanManage(SchoolClass $class): string
    {
        $owner = $this->ownerName($class);

        return $owner !== null
            ? "Os perfis de avaliação são criados e tornados disponíveis pelo responsável da organização, {$owner}. Peça-lhe que o faça."
            : 'Os perfis de avaliação são criados e tornados disponíveis pelo responsável da organização. Peça-lhe que o faça.';
    }

    protected function ownerName(SchoolClass $class): ?string
    {
        $organization = Organization::query()->with('owner:id,name')->find($class->organization_id);

        return $organization?->owner?->name;
    }
}
