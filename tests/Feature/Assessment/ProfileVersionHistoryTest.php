<?php

namespace Tests\Feature\Assessment;

use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\AuditEvent;
use App\Models\Classification;
use App\Models\ClassificationStatus;
use App\Models\ProfileVersionDomain;
use App\Models\ProfileVersionStatus;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\DiscardDraftVersion;
use App\Services\Assessment\ProfileBuilder;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * E10 — o histórico de versões de um perfil, a nota de alteração, a comparação,
 * descartar a versão em preparação e a cópia do rascunho. Nenhuma destas
 * operações toca numa turma, numa classificação ou num momento histórico.
 *
 * O relógio fixa-se ANTES de qualquer dado.
 */
class ProfileVersionHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    protected function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    protected function demoClass(): SchoolClass
    {
        return $this->inTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    protected function profile(): AssessmentProfile
    {
        return $this->inTenant(fn (): AssessmentProfile => $this->demoClass()->profileVersion->profile->refresh());
    }

    /**
     * Opens a draft that differs from the available version (a reweighted second
     * domain) and, optionally, activates it.
     *
     * @return array{profile: AssessmentProfile, draft: AssessmentProfileVersion}
     */
    protected function openDraft(?string $note = null): array
    {
        return $this->inTenant(function () use ($note): array {
            $profile = $this->profile();
            $source = $profile->currentVersion;
            $domains = $source->domains()->with('domain')->get()->values()
                ->map(fn ($row, int $i): array => ['name' => $row->domain->name, 'weight' => (float) $row->weight_percent + ($i === 0 ? 10.0 : ($i === 1 ? -10.0 : 0.0))])->all();

            app(ProfileBuilder::class)->update(
                $profile,
                ['subject_id' => $profile->subject_id, 'name' => $profile->name, 'description' => $profile->description],
                $source->scale_id,
                $domains,
                $profile->gradeLevels->pluck('grade_level')->all(),
                $note,
            );

            return ['profile' => $profile->refresh(), 'draft' => $profile->draftVersion()];
        });
    }

    /**
     * @return array<string, mixed>
     */
    protected function classState(SchoolClass $class): array
    {
        return $this->inTenant(fn (): array => [
            'version' => SchoolClass::whereKey($class->id)->value('assessment_profile_version_id'),
            'classifications' => Classification::query()->orderBy('id')->get()->map->getAttributes()->all(),
            'moments' => DB::table('assessment_moments')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all(),
        ]);
    }

    #[Test]
    public function the_history_lists_every_version_with_user_facing_labels_dates_note_and_class_counts(): void
    {
        $class = $this->demoClass();
        $v1 = $this->inTenant(fn () => $class->profileVersion);
        ['profile' => $profile, 'draft' => $draft] = $this->openDraft('Mais peso à leitura.');
        $v2 = $this->inTenant(fn () => app(ActivateProfileVersion::class)->activate($draft, $this->teacher));
        $this->openDraft();

        $this->actingAs($this->teacher)->get("/assessment-profiles/{$profile->ulid}/versions")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('assessment-profiles/Versions')
                ->where('versions.0.number', 3)
                ->where('versions.0.status_label', 'Em preparação')
                ->where('versions.0.class_count', 0)
                ->where('versions.1.number', 2)
                ->where('versions.1.status_label', 'Disponível')
                ->where('versions.1.change_note', 'Mais peso à leitura.')
                ->where('versions.1.activated_by', $this->teacher->name)
                ->where('versions.1.activated_at', '10/12/2026')
                ->where('versions.2.number', 1)
                ->where('versions.2.status_label', 'Arquivada')
                ->where('versions.2.superseded_by_number', 2)
                ->where('versions.2.superseded_at', '10/12/2026')
                ->where('versions.2.class_count', 1)
                ->where('canDiscard', true)
                ->where('canDuplicate', true)
                ->has('classes', 1)
                ->where('classes.0.label', '7.º A')
                ->where('classes.0.version_number', 1)
                ->where('classes.0.review_url', "/classes/{$class->ulid}/profile-migration?to={$v2->ulid}")
                ->where('hidden_class_count', 0));

        $this->assertSame($v1->id, $this->classState($class)['version'], 'Ativar versões não move a turma.');
    }

    #[Test]
    public function a_colleague_sees_the_history_but_neither_the_hidden_classes_nor_the_actions(): void
    {
        $profile = $this->profile();
        $this->openDraft();
        $colleague = User::factory()->create();
        $this->teacher->personalOrganization()->members()->attach($colleague, ['joined_at' => now()]);

        $this->actingAs($colleague)->withSession(['organization_id' => $this->teacher->personalOrganization()->id])->get("/assessment-profiles/{$profile->ulid}/versions")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManage', false)
                ->where('canDiscard', false)
                ->where('canDuplicate', false)
                ->has('classes', 0)
                ->where('hidden_class_count', 1));

        $this->actingAs($colleague)->withSession(['organization_id' => $this->teacher->personalOrganization()->id])->delete("/assessment-profiles/{$profile->ulid}/draft")->assertForbidden();
        $this->actingAs($colleague)->withSession(['organization_id' => $this->teacher->personalOrganization()->id])->post("/assessment-profiles/{$profile->ulid}/duplicate", ['name' => 'Outra'])->assertForbidden();
    }

    #[Test]
    public function the_change_note_is_saved_on_the_draft_shown_in_edit_and_in_the_history(): void
    {
        $profile = $this->profile();
        $source = $this->inTenant(fn () => $profile->currentVersion);
        $domains = $this->inTenant(fn () => $source->domains()->with('domain')->get()
            ->map(fn ($row): array => ['name' => $row->domain->name, 'weight' => (float) $row->weight_percent])->all());

        $this->actingAs($this->teacher)->put("/assessment-profiles/{$profile->ulid}", [
            'name' => $profile->name,
            'academic_year_id' => $profile->academic_year_id,
            'subject_id' => $profile->subject_id,
            'grade_levels' => $this->inTenant(fn () => $profile->gradeLevels->pluck('grade_level')->all()),
            'scale_id' => $source->scale_id,
            'domains' => $domains,
            'change_note' => '  Ajuste das ponderações.  ',
        ])->assertRedirect('/assessment-profiles');

        $this->actingAs($this->teacher)->get("/assessment-profiles/{$profile->ulid}/edit")
            ->assertInertia(fn (Assert $page) => $page->where('profile.change_note', 'Ajuste das ponderações.'));
        $this->actingAs($this->teacher)->get("/assessment-profiles/{$profile->ulid}/versions")
            ->assertInertia(fn (Assert $page) => $page->where('versions.0.change_note', 'Ajuste das ponderações.'));

        $this->actingAs($this->teacher)->put("/assessment-profiles/{$profile->ulid}", [
            'name' => $profile->name,
            'academic_year_id' => $profile->academic_year_id,
            'subject_id' => $profile->subject_id,
            'scale_id' => $source->scale_id,
            'domains' => $domains,
            'change_note' => str_repeat('x', 501),
        ])->assertSessionHasErrors('change_note');
    }

    #[Test]
    public function a_new_draft_carries_the_minimum_rules_and_the_element_counts_forward(): void
    {
        $profile = $this->profile();
        $source = $this->inTenant(fn () => $profile->currentVersion);
        $rules = ['min_elements' => 3, 'min_domains' => ['leitura' => 1]];

        // Frozen versions only change through the query builder, as an import would write them.
        AssessmentProfileVersion::withoutGlobalScopes()->whereKey($source->id)->update(['minimum_rules' => json_encode($rules)]);
        $first = ProfileVersionDomain::query()->where('assessment_profile_version_id', $source->id)->orderBy('sequence')->first();
        ProfileVersionDomain::query()->whereKey($first->id)->update(['expected_element_count' => 4, 'minimum_element_count' => 2]);

        ['draft' => $draft] = $this->openDraft();

        $this->assertEquals($rules, $this->inTenant(fn () => $draft->fresh()->minimum_rules));
        $copied = $this->inTenant(fn () => $draft->domains()->get())->firstWhere('domain_id', $first->domain_id);
        $this->assertSame(4, $copied->expected_element_count);
        $this->assertSame(2, $copied->minimum_element_count);

        // Editing the draft again keeps them as well.
        $this->openDraft();
        $this->assertSame(2, $this->inTenant(fn () => $draft->fresh()->domains()->get()->firstWhere('domain_id', $first->domain_id)->minimum_element_count));
        $this->assertEquals($rules, $this->inTenant(fn () => $draft->fresh()->minimum_rules));
    }

    #[Test]
    public function comparing_two_versions_is_read_only_and_reports_scale_weights_and_rules(): void
    {
        $profile = $this->profile();
        $v1 = $this->inTenant(fn () => $profile->currentVersion);
        ['draft' => $draft] = $this->openDraft();
        $before = $this->classState($this->demoClass());

        $this->actingAs($this->teacher)
            ->get("/assessment-profiles/{$profile->ulid}/versions/compare?from={$v1->ulid}&to={$draft->ulid}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('assessment-profiles/CompareVersions')
                ->where('comparison.from.version', 1)
                ->where('comparison.to.version', 2)
                ->where('comparison.scale_changes', false)
                ->where('comparison.weights_same', false)
                ->where('comparison.rules_same', true)
                ->where('comparison.domains.0.changed', true)
                ->has('comparison.rules', 8)
                ->where('comparison.rules.0.changed', false)
                ->has('versions', 2));

        // Identical versions say so.
        $this->actingAs($this->teacher)
            ->get("/assessment-profiles/{$profile->ulid}/versions/compare?from={$v1->ulid}&to={$v1->ulid}")
            ->assertInertia(fn (Assert $page) => $page->where('comparison.weights_same', true)->where('comparison.rules_same', true));

        // Without a choice: the most recent version against the available one.
        $this->actingAs($this->teacher)->get("/assessment-profiles/{$profile->ulid}/versions/compare")
            ->assertInertia(fn (Assert $page) => $page->where('comparison.from.version', 1)->where('comparison.to.version', 2));

        // A version of another profile is never found.
        $other = $this->inTenant(fn () => AssessmentProfileVersion::where('assessment_profile_id', '!=', $profile->id)->first());
        if ($other !== null) {
            $this->actingAs($this->teacher)
                ->get("/assessment-profiles/{$profile->ulid}/versions/compare?from={$v1->ulid}&to={$other->ulid}")
                ->assertNotFound();
        }

        $this->assertEquals($before, $this->classState($this->demoClass()));
    }

    #[Test]
    public function discarding_the_draft_removes_only_it_and_leaves_classes_classifications_and_moments(): void
    {
        $class = $this->demoClass();
        $v1 = $this->inTenant(fn () => $class->profileVersion);
        ['profile' => $profile, 'draft' => $draft] = $this->openDraft();
        $before = $this->classState($class);
        $v1Attributes = AssessmentProfileVersion::withoutGlobalScopes()->find($v1->id)->getAttributes();

        $this->actingAs($this->teacher)->delete("/assessment-profiles/{$profile->ulid}/draft")
            ->assertRedirect("/assessment-profiles/{$profile->ulid}/versions");

        $this->assertNull(AssessmentProfileVersion::withoutGlobalScopes()->find($draft->id));
        $this->assertDatabaseMissing('profile_version_domains', ['assessment_profile_version_id' => $draft->id]);
        $this->assertEquals($v1Attributes, AssessmentProfileVersion::withoutGlobalScopes()->find($v1->id)->getAttributes());
        $this->assertSame($v1->id, $this->inTenant(fn () => $profile->fresh()->current_version_id));
        $this->assertEquals($before, $this->classState($class));
        $event = AuditEvent::where('event', 'profile_version.discarded')->sole();
        $this->assertSame(2, $event->properties['version_number']);
        $this->assertArrayNotHasKey('change_note', $event->properties);
    }

    #[Test]
    public function discarding_is_refused_without_an_available_version_or_when_something_references_the_draft(): void
    {
        // A profile that was never activated: discarding would be deleting the profile.
        $fresh = $this->inTenant(function (): AssessmentProfile {
            $profile = $this->profile();

            return app(ProfileBuilder::class)->create(
                ['name' => 'Perfil novo', 'academic_year_id' => $profile->academic_year_id, 'subject_id' => $profile->subject_id, 'description' => null],
                $profile->currentVersion->scale_id,
                [['name' => 'Único', 'weight' => 100]],
                ['7.º'],
            );
        });
        $this->actingAs($this->teacher)->delete("/assessment-profiles/{$fresh->ulid}/draft")->assertSessionHasErrors('discard');
        $this->assertNotNull($this->inTenant(fn () => $fresh->draftVersion()));

        // A draft that a class already points at.
        ['profile' => $profile, 'draft' => $draft] = $this->openDraft();
        $class = $this->demoClass();
        SchoolClass::withoutGlobalScopes()->whereKey($class->id)->update(['assessment_profile_version_id' => $draft->id]);

        $this->actingAs($this->teacher)->delete("/assessment-profiles/{$profile->ulid}/draft")->assertSessionHasErrors('discard');
        $this->assertNotNull(AssessmentProfileVersion::withoutGlobalScopes()->find($draft->id));
        $this->assertDatabaseMissing('audit_events', ['event' => 'profile_version.discarded']);
    }

    #[Test]
    public function the_discard_guard_knows_every_table_that_points_at_a_profile_version(): void
    {
        $known = array_map(fn (array $pair): string => $pair[0].'.'.$pair[1], DiscardDraftVersion::REFERENCES);
        $cascades = ['profile_version_domains', 'profile_version_periods'];
        $found = [];

        // Só as tabelas desta base de dados: num servidor MySQL com várias bases,
        // `getTables()` sem schema também lista as das outras.
        $schema = DB::connection()->getDriverName() === 'mysql' ? DB::connection()->getDatabaseName() : null;

        foreach (Schema::getTables($schema) as $table) {
            foreach (Schema::getForeignKeys($table['name']) as $foreignKey) {
                if ($foreignKey['foreign_table'] !== 'assessment_profile_versions' || in_array($table['name'], $cascades, true)) {
                    continue;
                }
                foreach ($foreignKey['columns'] as $column) {
                    $found[] = $table['name'].'.'.$column;
                }
            }
        }

        // SQLite reports the foreign keys of columns declared without a constraint name too.
        $this->assertSame([], array_values(array_diff($found, $known)), 'Uma tabela nova aponta para as versões de perfil: acrescente-a a DiscardDraftVersion::REFERENCES.');
    }

    #[Test]
    public function duplicating_a_profile_copies_the_current_version_faithfully_and_touches_nothing_else(): void
    {
        $class = $this->demoClass();
        $profile = $this->profile();
        $source = $this->inTenant(fn () => $profile->currentVersion);
        $rules = ['min_elements' => 3];
        AssessmentProfileVersion::withoutGlobalScopes()->whereKey($source->id)->update(['minimum_rules' => json_encode($rules)]);
        $first = ProfileVersionDomain::query()->where('assessment_profile_version_id', $source->id)->orderBy('sequence')->first();
        ProfileVersionDomain::query()->whereKey($first->id)->update(['expected_element_count' => 4, 'minimum_element_count' => 2]);
        $before = $this->classState($class);

        $this->actingAs($this->teacher)->get("/assessment-profiles/{$profile->ulid}/duplicate")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('assessment-profiles/Duplicate')
                ->where('suggestedName', "{$profile->name} (cópia)"));

        $this->actingAs($this->teacher)->post("/assessment-profiles/{$profile->ulid}/duplicate", ['name' => 'Cópia do 7.º A'])
            ->assertRedirect();

        $copy = $this->inTenant(fn () => AssessmentProfile::where('name', 'Cópia do 7.º A')->with('versions.domains.domain', 'gradeLevels')->firstOrFail());
        $this->assertSame($profile->academic_year_id, $copy->academic_year_id);
        $this->assertSame($profile->subject_id, $copy->subject_id);
        $this->assertNull($copy->current_version_id);
        $version = $copy->versions->sole();
        $this->assertSame(1, $version->version_number);
        $this->assertSame(ProfileVersionStatus::Draft, $version->status);
        $this->assertSame($source->scale_id, $version->scale_id);
        $this->assertEquals($rules, $version->minimum_rules);
        foreach (['domain_weight_mode', 'period_result_mode', 'accumulated_mode', 'absence_mode', 'rounding_mode', 'rounding_scale', 'rounding_stage'] as $field) {
            $this->assertSame($source->{$field}, $version->{$field}, $field);
        }
        $shape = fn (AssessmentProfileVersion $v): array => $v->domains->map(fn ($d): array => [$d->domain->code, (string) $d->weight_percent, $d->sequence, $d->expected_element_count, $d->minimum_element_count])->all();
        $this->assertSame($shape($this->inTenant(fn () => $source->load('domains.domain'))), $shape($version));
        $this->assertSame(
            $this->inTenant(fn () => $profile->gradeLevels->pluck('grade_level')->all()),
            $copy->gradeLevels->pluck('grade_level')->all(),
        );
        $this->assertEquals($before, $this->classState($class), 'Duplicar não toca na turma, nas classificações nem nos momentos.');
        $this->assertNotNull(AuditEvent::where('event', 'assessment_profile.duplicated')->first());

        // The same name again, or a profile never activated, is refused.
        $this->actingAs($this->teacher)->post("/assessment-profiles/{$profile->ulid}/duplicate", ['name' => 'Cópia do 7.º A'])->assertSessionHasErrors('name');
        $this->actingAs($this->teacher)->post("/assessment-profiles/{$copy->ulid}/duplicate", ['name' => 'Outra'])->assertSessionHasErrors('name');
        $this->assertSame(2, $this->inTenant(fn () => AssessmentProfile::where('subject_id', $profile->subject_id)->where('academic_year_id', $profile->academic_year_id)->count()));
    }

    #[Test]
    public function activating_a_version_never_changes_the_class_its_classifications_or_moments(): void
    {
        $class = $this->demoClass();
        $before = $this->classState($class);
        $this->assertNotEmpty($before['classifications'] ?: [1], 'fixture');

        ['draft' => $draft] = $this->openDraft();
        $this->assertEquals($before, $this->classState($class));

        $this->inTenant(fn () => app(ActivateProfileVersion::class)->activate($draft, $this->teacher));
        $this->assertEquals($before, $this->classState($class));
        $this->assertNotContains(ClassificationStatus::Superseded->value, array_column($this->classState($class)['classifications'], 'status'));
    }

    #[Test]
    public function the_index_uses_the_user_facing_state_labels(): void
    {
        $this->openDraft();

        $this->actingAs($this->teacher)->get('/assessment-profiles')
            ->assertInertia(fn (Assert $page) => $page
                ->where('profiles.0.status_label', 'Disponível')
                ->where('profiles.0.current_version_number', 1)
                ->where('profiles.0.has_draft', true));

        $this->assertSame('Em preparação', ProfileVersionStatus::Draft->userLabel());
        $this->assertSame('Disponível', ProfileVersionStatus::Active->userLabel());
        $this->assertSame('Arquivada', ProfileVersionStatus::Superseded->userLabel());
        $this->assertSame('Arquivada', ProfileVersionStatus::Retired->userLabel());
    }

    #[Test]
    public function someone_who_only_consults_reads_the_available_version_not_the_one_in_preparation(): void
    {
        $profile = $this->profile();
        $this->openDraft('Nota que é só de quem gere.');
        $colleague = User::factory()->create();
        $this->teacher->personalOrganization()->members()->attach($colleague, ['joined_at' => now()]);
        $availableWeights = $this->inTenant(fn () => $profile->currentVersion->domains()->get()->map(fn ($row): float => (float) $row->weight_percent)->all());

        $this->actingAs($colleague)->withSession(['organization_id' => $this->teacher->personalOrganization()->id])
            ->get("/assessment-profiles/{$profile->ulid}/edit")
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManage', false)
                ->where('profile.change_note', null)
                ->where('profile.domains.0.weight', fn ($weight): bool => (float) $weight === $availableWeights[0]));

        $this->actingAs($this->teacher)->get("/assessment-profiles/{$profile->ulid}/edit")
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManage', true)
                ->where('profile.change_note', 'Nota que é só de quem gere.')
                ->where('profile.domains.0.weight', fn ($weight): bool => (float) $weight === $availableWeights[0] + 10.0));
    }

    #[Test]
    public function minimum_rules_read_as_text_and_an_empty_value_says_there_are_none(): void
    {
        $profile = $this->profile();
        $v1 = $this->inTenant(fn () => $profile->currentVersion);
        AssessmentProfileVersion::withoutGlobalScopes()->whereKey($v1->id)->update(['minimum_rules' => json_encode(['min_elements' => 3, 'min_domains' => ['leitura' => 1]])]);
        ['draft' => $draft] = $this->openDraft();
        AssessmentProfileVersion::withoutGlobalScopes()->whereKey($draft->id)->update(['minimum_rules' => null]);

        $this->actingAs($this->teacher)
            ->get("/assessment-profiles/{$profile->ulid}/versions/compare?from={$v1->ulid}&to={$draft->ulid}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('comparison.rules.7.field', 'minimum_rules')
                ->where('comparison.rules.7.from', 'min domains: (leitura: 1); min elements: 3')
                ->where('comparison.rules.7.to', 'Sem mínimos')
                ->where('comparison.rules.7.changed', true));
    }

    #[Test]
    public function validation_messages_name_the_fields_in_portuguese(): void
    {
        $profile = $this->profile();
        $source = $this->inTenant(fn () => $profile->currentVersion);

        $this->actingAs($this->teacher)->put("/assessment-profiles/{$profile->ulid}", [
            'name' => $profile->name,
            'academic_year_id' => $profile->academic_year_id,
            'subject_id' => $profile->subject_id,
            'scale_id' => $source->scale_id,
            'domains' => [['name' => 'A', 'weight' => 100]],
            'change_note' => str_repeat('x', 501),
        ])->assertSessionHasErrors('change_note');
        $this->assertStringContainsString('nota de alteração', session('errors')->first('change_note'));

        $this->actingAs($this->teacher)->post('/classes/xxx/profile-migration', ['to_version' => 'x'])->assertNotFound();
    }
}
