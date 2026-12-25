<?php

namespace App\Services\Assessment;

use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\Domain;
use App\Models\ProfileVersionStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates and edits assessment profiles and their draft versions (§10).
 *
 * A profile is created with its first draft version in one transaction. Editing
 * an active profile does not mutate it — it opens a fresh draft copy (§10.2).
 * Weights are not validated to 100 here; that gate belongs to activation
 * (ActivateProfileVersion), because a draft is allowed to be incomplete (§10.3).
 */
class ProfileBuilder
{
    /**
     * @param  array<string, mixed>  $attributes  name, academic_year_id, subject_id, description
     * @param  list<array{name: string, weight: float|string}>  $domains  weight as a decimal string where possible (DECIMAL column)
     * @param  list<string>  $gradeLevels
     */
    public function create(array $attributes, int $scaleId, array $domains, array $gradeLevels = []): AssessmentProfile
    {
        return DB::transaction(function () use ($attributes, $scaleId, $domains, $gradeLevels): AssessmentProfile {
            $profile = AssessmentProfile::create($attributes);

            // organization_id is stamped by the BelongsToOrganization creating
            // hook from the resolved tenant — not passed here (it is not fillable).
            // The calculation-rule defaults are the ones the product owner decided
            // (see docs/adr/0004-pedagogical-calculation-rules.md); they are
            // versioned with the profile and editable per version later.
            $version = $profile->versions()->create([
                'version_number' => 1,
                'status' => ProfileVersionStatus::Draft,
                'scale_id' => $scaleId,
                'domain_weight_mode' => 'must_total_100',
                'period_result_mode' => 'weighted_domain_average',
                'accumulated_mode' => 'all_valid_year_elements',
                'absence_mode' => 'exclude_all_warn',
                'rounding_mode' => 'half_up',
                'rounding_scale' => 0,
                'rounding_stage' => 'final_only',
            ]);

            $this->syncDomains($version, (int) $attributes['subject_id'], $domains);
            $this->syncGradeLevels($profile, $gradeLevels);

            return $profile;
        });
    }

    /**
     * Edit the profile. If its current version is a frozen active one, a new draft
     * copy is opened; if a draft already exists, that draft is updated in place.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<array{name: string, weight: float}>  $domains
     * @param  list<string>  $gradeLevels
     */
    public function update(AssessmentProfile $profile, array $attributes, int $scaleId, array $domains, array $gradeLevels = [], ?string $changeNote = null): AssessmentProfile
    {
        return DB::transaction(function () use ($profile, $attributes, $scaleId, $domains, $gradeLevels, $changeNote): AssessmentProfile {
            $profile->update($attributes);

            $existingDraft = $profile->draftVersion();
            $draft = $existingDraft ?? $this->openNewDraft($profile);

            // The form edits the weights, not the expected/minimum element counts a
            // domain may carry (they arrive with an import): they follow the
            // domain over to the rewritten rows instead of being dropped.
            $countsSource = $existingDraft ?? $profile->currentVersion
                ?? AssessmentProfileVersion::query()->whereKey($draft->created_from_version_id)->first();
            $counts = $countsSource?->domains()->get()
                ->mapWithKeys(fn ($row): array => [(int) $row->domain_id => [
                    'expected_element_count' => $row->expected_element_count,
                    'minimum_element_count' => $row->minimum_element_count,
                ]])->all() ?? [];

            $note = $changeNote === null ? null : trim($changeNote);

            $draft->update(['scale_id' => $scaleId, 'change_note' => $note === '' ? null : $note]);
            $draft->domains()->delete();
            $this->syncDomains($draft, (int) $attributes['subject_id'], $domains, $counts);
            $this->syncGradeLevels($profile, $gradeLevels);

            return $profile->refresh();
        });
    }

    /**
     * Replaces the profile's grade levels with the given set. The set of
     * grade levels is metadata of the profile itself, not of a calculation
     * version — it is not versioned/frozen the way domains and weights are.
     *
     * @param  list<string>  $gradeLevels
     */
    protected function syncGradeLevels(AssessmentProfile $profile, array $gradeLevels): void
    {
        $profile->gradeLevels()->delete();

        foreach (array_unique($gradeLevels) as $gradeLevel) {
            $profile->gradeLevels()->create(['grade_level' => $gradeLevel]);
        }
    }

    /**
     * Opens the next draft version, carrying the settings of the current active
     * one forward. This is what "editing" an activated profile actually does.
     */
    protected function openNewDraft(AssessmentProfile $profile): AssessmentProfileVersion
    {
        // Reached only when there is no draft, which for an existing profile means
        // it has been activated — so it has a version to carry settings forward
        // from: the current (active) one or, when the available version was
        // archived, the most recent one the profile has.
        $latest = $profile->versions()->max('version_number') ?? 0;
        $source = $profile->currentVersion
            ?? $profile->versions()->reorder()->orderByDesc('version_number')->firstOrFail();

        return $profile->versions()->create([
            'version_number' => $latest + 1,
            'status' => ProfileVersionStatus::Draft,
            'scale_id' => $source->scale_id,
            'domain_weight_mode' => $source->domain_weight_mode,
            'period_result_mode' => $source->period_result_mode,
            'accumulated_mode' => $source->accumulated_mode,
            'absence_mode' => $source->absence_mode,
            'rounding_mode' => $source->rounding_mode,
            'rounding_scale' => $source->rounding_scale,
            'rounding_stage' => $source->rounding_stage,
            'minimum_rules' => $source->minimum_rules,
            'created_from_version_id' => $source->id,
        ]);
    }

    /**
     * @param  list<array{name: string, weight: float|string}>  $domains
     * @param  array<int, array{expected_element_count: int|null, minimum_element_count: int|null}>  $counts  by domain id
     */
    protected function syncDomains(AssessmentProfileVersion $version, int $subjectId, array $domains, array $counts = []): void
    {
        foreach ($domains as $index => $row) {
            $domain = $this->resolveDomain($subjectId, $row['name'], $index);

            $version->domains()->create([
                'domain_id' => $domain->id,
                'weight_percent' => $row['weight'],
                'sequence' => $index + 1,
                'expected_element_count' => $counts[$domain->id]['expected_element_count'] ?? null,
                'minimum_element_count' => $counts[$domain->id]['minimum_element_count'] ?? null,
            ]);
        }
    }

    /**
     * A domain is a stable identity: find the existing one for this subject by its
     * derived code, or create it. Renaming later fixes the label everywhere without
     * a new version (§2.4).
     */
    protected function resolveDomain(int $subjectId, string $name, int $index): Domain
    {
        return Domain::firstOrCreate(
            ['subject_id' => $subjectId, 'code' => self::domainCode($name, $index)],
            ['name' => $name, 'sequence' => $index + 1],
        );
    }

    /**
     * The derived code that identifies a domain within its subject. Public so a
     * caller can say BEFORE creating which domains already exist (and under
     * which name) — the demo's «Usar este perfil como ponto de partida».
     */
    public static function domainCode(string $name, int $index): string
    {
        $code = Str::upper(Str::slug($name, ''));

        return $code === '' ? 'DOM'.($index + 1) : Str::limit($code, 32, '');
    }
}
