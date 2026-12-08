<?php

namespace Tests\Feature\Assessment;

use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\Classification;
use App\Models\ClassProfileMigration;
use App\Models\ProfileVersionDomain;
use App\Models\ProfileVersionStatus;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Assessment\ProposeClassifications;
use App\Support\Assessment\FrozenProfileVersionException;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Audit\Concerns\ReadsAuditTrail;
use Tests\TestCase;

/**
 * Arquivo de perfis e de versões disponíveis (9.3): arquivar não elimina nem
 * altera nada do que já foi avaliado; só deixa de se SUGERIR para utilizações
 * novas, no ecrã e no servidor.
 *
 * O relógio fixa-se ANTES de qualquer dado.
 */
class ArchiveProfilesTest extends TestCase
{
    use ReadsAuditTrail, RefreshDatabase;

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
        return $this->inTenant(fn (): AssessmentProfile => $this->demoClass()->profileVersion->profile->refresh()->load('currentVersion'));
    }

    protected function statusOf(AssessmentProfileVersion $version): ProfileVersionStatus
    {
        return $this->inTenant(fn (): ProfileVersionStatus => AssessmentProfileVersion::whereKey($version->id)->firstOrFail()->status);
    }

    /** Uma turma da mesma disciplina e ano, SEM perfil, do mesmo professor. */
    protected function bareClass(): SchoolClass
    {
        return $this->inTenant(function (): SchoolClass {
            $source = $this->demoClass();
            $class = SchoolClass::create([
                'label' => '7.º B',
                'academic_year_id' => $source->academic_year_id,
                'subject_id' => $source->subject_id,
                'grade_level' => '7.º',
                'status' => 'active',
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            return $class;
        });
    }

    /** Um colega membro da organização, sem ser o responsável. */
    protected function colleague(): User
    {
        $user = User::factory()->create();
        $this->teacher->personalOrganization()->members()->attach($user, ['joined_at' => now()]);

        return $user;
    }

    protected function as(User $user): static
    {
        return $this->actingAs($user)->withSession(['organization_id' => $this->teacher->personalOrganization()->id]);
    }

    /** Ativa uma versão 2 com os pesos de Leitura e Escrita trocados. */
    protected function activateSecondVersion(): AssessmentProfileVersion
    {
        return $this->inTenant(function (): AssessmentProfileVersion {
            $profile = $this->profile();
            // A versão da turma é a origem: o perfil pode já não ter versão disponível.
            $source = $this->demoClass()->profileVersion;
            $domains = $source->domains()->with('domain')->get()->values()
                ->map(fn ($row, int $i): array => ['name' => $row->domain->name, 'weight' => (float) $row->weight_percent + ($i === 1 ? 5.0 : ($i === 2 ? -5.0 : 0.0))])->all();

            app(ProfileBuilder::class)->update(
                $profile,
                ['subject_id' => $profile->subject_id, 'name' => $profile->name, 'description' => $profile->description],
                $source->scale_id,
                $domains,
                $profile->gradeLevels->pluck('grade_level')->all(),
            );

            return app(ActivateProfileVersion::class)->activate($profile->refresh()->draftVersion(), $this->teacher);
        });
    }

    /** @return array<string, mixed> */
    protected function history(SchoolClass $class): array
    {
        return $this->inTenant(fn (): array => [
            'version' => SchoolClass::whereKey($class->id)->value('assessment_profile_version_id'),
            'classifications' => Classification::query()->orderBy('id')->get()->map->getAttributes()->all(),
            'moments' => DB::table('assessment_moments')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all(),
            'scores' => DB::table('student_item_scores')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all(),
            'snapshots' => DB::table('calculation_snapshots')->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all(),
        ]);
    }

    /** O resultado de cada aluno no 1.º período, lido pelo cálculo da própria turma. @return list<string|null> */
    protected function results(SchoolClass $class): array
    {
        return $this->inTenant(function () use ($class): array {
            $period = $class->academicYear->periods()->where('sequence', 1)->firstOrFail();

            return collect(app(ClassResultsCalculator::class)->forPeriod(SchoolClass::findOrFail($class->id), $period))
                ->sortBy(fn (array $row) => $row['enrollment']->id)
                ->map(fn (array $row): ?string => $row['outcome']->normalizedValue)
                ->values()->all();
        });
    }

    /** @return array<string, mixed> */
    protected function classPayload(int $versionId): array
    {
        $source = $this->demoClass();

        return [
            'label' => '7.º C',
            'academic_year_id' => $source->academic_year_id,
            'subject_id' => $source->subject_id,
            'grade_level' => '7.º',
            'assessment_profile_version_id' => $versionId,
        ];
    }

    #[Test]
    public function archiving_a_profile_deletes_nothing_and_changes_no_result(): void
    {
        $class = $this->demoClass();
        $profile = $this->profile();
        $this->inTenant(fn () => app(ProposeClassifications::class)->forPeriod($class, $class->academicYear->periods()->where('sequence', 1)->firstOrFail()));
        $before = $this->history($class);
        $resultsBefore = $this->results($class);
        $this->assertNotEmpty($resultsBefore);

        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/archive")
            ->assertRedirect('/assessment-profiles')
            ->assertSessionHasNoErrors();

        $archived = $this->inTenant(fn (): AssessmentProfile => AssessmentProfile::whereKey($profile->id)->firstOrFail());
        $this->assertNotNull($archived->archived_at);
        $this->assertSame($profile->current_version_id, $archived->current_version_id);
        $this->assertSame(ProfileVersionStatus::Active, $archived->currentVersion->status);

        $this->assertSame($before, $this->history($class));
        $this->assertSame($resultsBefore, $this->results($class));

        $event = $this->auditEvent('assessment_profile.archived');
        $this->assertSame($this->teacher->id, $event->causer_id);
        $this->assertSame($profile->ulid, $event->subject_ulid);
        $this->assertAuditRowHasNone($event, [$profile->name]);
    }

    #[Test]
    public function an_archived_profile_is_listed_apart_and_can_be_recovered(): void
    {
        $profile = $this->profile();
        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/archive");

        $this->as($this->teacher)->get('/assessment-profiles')->assertOk()->assertInertia(
            fn (Assert $page) => $page
                ->where('profiles.0.ulid', $profile->ulid)
                ->where('profiles.0.archived', true)
                ->where('profiles.0.status_label', 'Arquivado')
                ->where('profiles.0.can_delete', false),
        );

        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/restore")
            ->assertRedirect('/assessment-profiles')
            ->assertSessionHasNoErrors();

        $this->assertNull($this->profile()->archived_at);
        $this->assertSame($this->teacher->id, $this->auditEvent('assessment_profile.restored')->causer_id);

        $this->as($this->teacher)->get('/assessment-profiles')->assertInertia(
            fn (Assert $page) => $page->where('profiles.0.archived', false)->where('profiles.0.status_label', 'Disponível'),
        );
    }

    #[Test]
    public function archiving_twice_or_recovering_what_is_not_archived_is_a_readable_refusal(): void
    {
        $profile = $this->profile();

        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/restore")->assertSessionHasErrors('archive');

        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/archive")->assertSessionHasNoErrors();
        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/archive")->assertSessionHasErrors('archive');

        $this->assertCount(1, $this->auditEvents('assessment_profile.archived'));
    }

    #[Test]
    public function members_who_do_not_own_the_organization_cannot_archive_or_recover(): void
    {
        $profile = $this->profile();
        $colleague = $this->colleague();

        $this->as($colleague)->post("/assessment-profiles/{$profile->ulid}/archive")->assertForbidden();
        $this->assertNull($this->profile()->archived_at);

        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/archive");

        $this->as($colleague)->post("/assessment-profiles/{$profile->ulid}/restore")->assertForbidden();
        $this->as($colleague)->post("/assessment-profiles/{$profile->ulid}/versions/archive")->assertForbidden();
        $this->assertNotNull($this->profile()->archived_at);
    }

    #[Test]
    public function another_organizations_profile_cannot_be_archived_recovered_or_touched(): void
    {
        $profile = $this->profile();
        $version = $profile->currentVersion;
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->post("/assessment-profiles/{$profile->ulid}/archive")->assertNotFound();
        $this->actingAs($stranger)->post("/assessment-profiles/{$profile->ulid}/restore")->assertNotFound();
        $this->actingAs($stranger)->post("/assessment-profiles/{$profile->ulid}/versions/archive")->assertNotFound();
        $this->actingAs($stranger)->post("/assessment-profiles/{$profile->ulid}/versions/{$version->ulid}/restore")->assertNotFound();

        $this->assertNull($this->profile()->archived_at);
        $this->assertSame(ProfileVersionStatus::Active, $this->statusOf($version));
    }

    #[Test]
    public function archiving_the_available_version_keeps_the_class_on_it_and_its_results(): void
    {
        $class = $this->demoClass();
        $profile = $this->profile();
        $version = $profile->currentVersion;
        $this->inTenant(fn () => app(ProposeClassifications::class)->forPeriod($class, $class->academicYear->periods()->where('sequence', 1)->firstOrFail()));
        $before = $this->history($class);
        $resultsBefore = $this->results($class);
        $rulesBefore = array_merge($version->only(['domain_weight_mode', 'rounding_mode', 'scale_id']), ['frozen_at' => $version->getRawOriginal('frozen_at')]);

        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/versions/archive")
            ->assertRedirect("/assessment-profiles/{$profile->ulid}/versions")
            ->assertSessionHasNoErrors();

        $this->assertSame(ProfileVersionStatus::Retired, $this->statusOf($version));
        $retired = $this->inTenant(fn () => AssessmentProfileVersion::whereKey($version->id)->firstOrFail());
        $this->assertSame($rulesBefore, array_merge($retired->only(['domain_weight_mode', 'rounding_mode', 'scale_id']), ['frozen_at' => $retired->getRawOriginal('frozen_at')]));
        $this->assertNull($this->profile()->current_version_id);

        // A turma mantém a versão e calcula exatamente como antes (lê a própria versão).
        $this->assertSame($before, $this->history($class));
        $this->assertSame($resultsBefore, $this->results($class));
        $this->assertSame($version->id, $this->demoClass()->assessment_profile_version_id);
        $this->as($this->teacher)->get("/classes/{$class->ulid}")->assertOk();

        $this->assertSame($version->id, $this->auditEvent('profile_version.archived')->subject_id);

        // O perfil não parece «em preparação»: não tem versão disponível nem rascunho.
        $this->as($this->teacher)->get('/assessment-profiles')->assertInertia(
            fn (Assert $page) => $page->where('profiles.0.status_label', 'Sem versão disponível')->where('profiles.0.can_delete', false),
        );
    }

    #[Test]
    public function a_version_with_history_never_becomes_deletable_through_the_missing_current_version(): void
    {
        $profile = $this->profile();
        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/versions/archive");

        $this->as($this->teacher)->delete("/assessment-profiles/{$profile->ulid}")->assertForbidden();

        $this->assertNotNull($this->inTenant(fn () => AssessmentProfile::find($profile->id)));
        $this->assertNotNull($this->demoClass()->assessment_profile_version_id);
    }

    #[Test]
    public function a_retired_version_is_recovered_as_the_available_one(): void
    {
        $profile = $this->profile();
        $version = $profile->currentVersion;
        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/versions/archive");

        $this->as($this->teacher)->get("/assessment-profiles/{$profile->ulid}/versions")->assertInertia(
            fn (Assert $page) => $page->where('canRestoreVersion', true)->where('canArchiveVersion', false)->where('versions.0.status', 'retired'),
        );

        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/versions/{$version->ulid}/restore")
            ->assertRedirect("/assessment-profiles/{$profile->ulid}/versions")
            ->assertSessionHasNoErrors();

        $this->assertSame(ProfileVersionStatus::Active, $this->statusOf($version));
        $this->assertSame($version->id, $this->profile()->current_version_id);
        $this->assertSame($version->id, $this->auditEvent('profile_version.restored')->subject_id);
    }

    #[Test]
    public function a_retired_version_is_not_recovered_while_the_profile_has_another_available_one(): void
    {
        $profile = $this->profile();
        $first = $profile->currentVersion;
        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/versions/archive");

        // Uma versão nova torna-se a disponível enquanto a primeira está arquivada.
        $second = $this->activateSecondVersion();

        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/versions/{$first->ulid}/restore")
            ->assertSessionHasErrors('archive');

        $this->assertSame(ProfileVersionStatus::Retired, $this->statusOf($first));
        $this->assertSame($second->id, $this->profile()->current_version_id);
    }

    #[Test]
    public function a_profile_without_an_available_version_can_still_be_edited_into_a_new_draft(): void
    {
        $profile = $this->profile();
        $first = $profile->currentVersion;
        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/versions/archive");

        // A página de edição abre (parte da versão mais recente) e guardar abre um rascunho novo.
        $this->as($this->teacher)->get("/assessment-profiles/{$profile->ulid}/edit")->assertOk()->assertInertia(
            fn (Assert $page) => $page->where('profile.editing_active', false)->has('profile.domains', 5),
        );

        $draft = $this->activateSecondVersionDraftOnly();

        $this->assertSame(ProfileVersionStatus::Draft, $this->statusOf($draft));
        $this->assertSame($first->id, $draft->created_from_version_id);
        $this->assertSame(2, $draft->version_number);
        $this->as($this->teacher)->get('/assessment-profiles')->assertInertia(
            fn (Assert $page) => $page->where('profiles.0.status_label', 'Em preparação')->where('profiles.0.has_draft', true),
        );
    }

    protected function activateSecondVersionDraftOnly(): AssessmentProfileVersion
    {
        return $this->inTenant(function (): AssessmentProfileVersion {
            $profile = $this->profile();
            $source = $this->demoClass()->profileVersion;

            app(ProfileBuilder::class)->update(
                $profile,
                ['subject_id' => $profile->subject_id, 'name' => $profile->name, 'description' => $profile->description],
                $source->scale_id,
                $source->domains()->with('domain')->get()->map(fn ($row): array => ['name' => $row->domain->name, 'weight' => (float) $row->weight_percent])->all(),
                $profile->gradeLevels->pluck('grade_level')->all(),
            );

            return $profile->refresh()->draftVersion();
        });
    }

    #[Test]
    public function a_version_that_was_replaced_cannot_be_recovered(): void
    {
        $profile = $this->profile();
        $first = $profile->currentVersion;
        $this->activateSecondVersion();
        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/versions/archive");

        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/versions/{$first->ulid}/restore")
            ->assertSessionHasErrors('archive');

        $this->assertSame(ProfileVersionStatus::Superseded, $this->statusOf($first));
    }

    #[Test]
    public function archived_things_are_not_suggested_for_new_uses(): void
    {
        $bare = $this->bareClass();
        $profile = $this->profile();
        $versionId = $profile->current_version_id;

        $this->as($this->teacher)->get("/classes/{$bare->ulid}")->assertInertia(
            fn (Assert $page) => $page->where('availableProfiles.0.version_id', $versionId),
        );
        $this->as($this->teacher)->get('/classes/create')->assertInertia(
            fn (Assert $page) => $page->where('profiles.0.version_id', $versionId),
        );

        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/archive");

        $this->as($this->teacher)->get("/classes/{$bare->ulid}")->assertInertia(
            fn (Assert $page) => $page->where('availableProfiles', [])->where('profilesInPreparation', false),
        );
        $this->as($this->teacher)->get('/classes/create')->assertInertia(
            fn (Assert $page) => $page->where('profiles', []),
        );

        // O mesmo para uma versão arquivada (perfil sem versão disponível).
        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/restore");
        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/versions/archive");
        $this->as($this->teacher)->get('/classes/create')->assertInertia(fn (Assert $page) => $page->where('profiles', []));
    }

    #[Test]
    public function a_direct_request_cannot_create_a_class_on_an_archived_profile_or_a_retired_version(): void
    {
        $profile = $this->profile();
        $versionId = $profile->current_version_id;
        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/archive");

        $this->as($this->teacher)->post('/classes', $this->classPayload($versionId))
            ->assertSessionHasErrors('assessment_profile_version_id');
        $this->assertSame(0, $this->inTenant(fn () => SchoolClass::where('label', '7.º C')->count()));

        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/restore");
        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/versions/archive");

        $this->as($this->teacher)->post('/classes', $this->classPayload($versionId))
            ->assertSessionHasErrors('assessment_profile_version_id');
        $this->assertSame(0, $this->inTenant(fn () => SchoolClass::where('label', '7.º C')->count()));

        // E uma versão disponível continua a poder usar-se.
        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/versions/{$profile->currentVersion->ulid}/restore");
        $this->as($this->teacher)->post('/classes', $this->classPayload($versionId))->assertSessionHasNoErrors();
        $this->assertSame(1, $this->inTenant(fn () => SchoolClass::where('label', '7.º C')->count()));
    }

    #[Test]
    public function a_direct_request_cannot_assign_an_archived_profile_or_a_retired_version_to_a_class(): void
    {
        $bare = $this->bareClass();
        $profile = $this->profile();
        $versionId = $profile->current_version_id;

        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/archive");
        $this->as($this->teacher)->put("/classes/{$bare->ulid}/profile", ['assessment_profile_version_id' => $versionId])
            ->assertSessionHasErrors('assessment_profile_version_id');
        $this->assertNull($this->inTenant(fn () => SchoolClass::find($bare->id)->assessment_profile_version_id));

        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/restore");
        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/versions/archive");
        $this->as($this->teacher)->put("/classes/{$bare->ulid}/profile", ['assessment_profile_version_id' => $versionId])
            ->assertSessionHasErrors('assessment_profile_version_id');
        $this->assertNull($this->inTenant(fn () => SchoolClass::find($bare->id)->assessment_profile_version_id));
    }

    #[Test]
    public function a_direct_request_cannot_migrate_a_class_to_an_archived_profile(): void
    {
        $class = $this->demoClass();
        $profile = $this->profile();
        $second = $this->activateSecondVersion();
        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/archive");
        $before = $this->history($class);

        $this->as($this->teacher)->get("/classes/{$class->ulid}/profile-migration?to={$second->ulid}")
            ->assertRedirect("/classes/{$class->ulid}")
            ->assertSessionHasErrors('assessment_profile_version_id');

        $this->as($this->teacher)->post("/classes/{$class->ulid}/profile-migration", ['to_version' => $second->ulid, 'reason' => 'Tentativa direta.'])
            ->assertSessionHasErrors('reason');

        $this->assertSame($before, $this->history($class));
        $this->assertSame(0, ClassProfileMigration::withoutGlobalScopes()->count());
    }

    #[Test]
    public function a_direct_request_cannot_migrate_a_class_to_a_retired_version(): void
    {
        $class = $this->demoClass();
        $profile = $this->profile();
        $first = $profile->currentVersion;
        $second = $this->activateSecondVersion();
        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/versions/archive");

        $this->as($this->teacher)->post("/classes/{$class->ulid}/profile-migration", ['to_version' => $second->ulid, 'reason' => 'Tentativa direta.'])
            ->assertSessionHasErrors('reason');

        $this->assertSame($first->id, $this->demoClass()->assessment_profile_version_id);
        $this->assertSame(0, ClassProfileMigration::withoutGlobalScopes()->count());
    }

    #[Test]
    public function a_class_already_on_an_archived_profile_keeps_working_everywhere(): void
    {
        $class = $this->demoClass();
        $profile = $this->profile();
        $versionId = $profile->current_version_id;
        $resultsBefore = $this->results($class);

        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/archive");

        $this->as($this->teacher)->get("/classes/{$class->ulid}")->assertOk()->assertInertia(
            fn (Assert $page) => $page->where('schoolClass.profile.version_number', 1),
        );
        $this->as($this->teacher)->get("/classes/{$class->ulid}/results")->assertOk();
        $this->as($this->teacher)->get("/classes/{$class->ulid}/results/quadro-sintese")->assertOk();

        // Guardar o formulário da turma com a mesma versão não é uma atribuição nova.
        $this->as($this->teacher)->put("/classes/{$class->ulid}", ['label' => '7.º A (renomeada)', 'assessment_profile_version_id' => $versionId])
            ->assertSessionHasNoErrors();
        $this->assertSame('7.º A (renomeada)', $this->inTenant(fn () => SchoolClass::find($class->id)->label));
        $class = $this->inTenant(fn () => SchoolClass::findOrFail($class->id));

        // Voltar a escolher a versão que a turma já tem não muda nada.
        $this->as($this->teacher)->put("/classes/{$class->ulid}/profile", ['assessment_profile_version_id' => $versionId])->assertSessionHasNoErrors();

        $this->assertSame($versionId, $this->inTenant(fn () => SchoolClass::findOrFail($class->id)->assessment_profile_version_id));
        $this->assertSame($resultsBefore, $this->results($class));
    }

    #[Test]
    public function the_update_offer_is_not_made_for_an_archived_profile(): void
    {
        $class = $this->demoClass();
        $profile = $this->profile();
        $second = $this->activateSecondVersion();

        $this->as($this->teacher)->get("/classes/{$class->ulid}")->assertInertia(
            fn (Assert $page) => $page->where('schoolClass.profile_update.version_number', $second->version_number),
        );

        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/archive");

        $this->as($this->teacher)->get("/classes/{$class->ulid}")->assertInertia(
            fn (Assert $page) => $page->where('schoolClass.profile_update', null),
        );
    }

    #[Test]
    public function an_archived_profile_is_not_a_source_for_duplicating_or_reusing(): void
    {
        $profile = $this->profile();
        $target = $this->inTenant(fn () => AcademicYear::factory()->recycle($this->teacher->personalOrganization())->create(['label' => '2027/2028', 'starts_on' => '2027-09-01', 'ends_on' => '2028-08-31']));
        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/archive");

        $this->as($this->teacher)->get("/assessment-profiles/{$profile->ulid}/duplicate")
            ->assertRedirect("/assessment-profiles/{$profile->ulid}/versions")
            ->assertSessionHasErrors('duplicate');
        // O formulário de reutilização volta à lista com o aviso do costume, não a uma página de erro.
        $this->as($this->teacher)->get("/assessment-profiles/{$profile->ulid}/reuse")
            ->assertRedirect('/assessment-profiles')
            ->assertSessionHas('inertia.flash_data.toast.message', 'Este perfil está arquivado. Recupere-o antes de o reutilizar.');
        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/duplicate", ['name' => 'Cópia'])
            ->assertSessionHasErrors('name');
        $this->as($this->teacher)->post("/assessment-profiles/{$profile->ulid}/reuse/preview", ['target_academic_year' => $target->ulid])
            ->assertStatus(422);

        $this->assertSame(1, $this->inTenant(fn () => AssessmentProfile::count()));
    }

    #[Test]
    public function the_domain_rows_of_a_frozen_version_cannot_be_changed_or_deleted(): void
    {
        $row = $this->inTenant(fn (): ProfileVersionDomain => $this->profile()->currentVersion->domains()->firstOrFail());

        try {
            $row->update(['weight_percent' => 1]);
            $this->fail('A linha de um domínio congelado não devia atualizar-se.');
        } catch (FrozenProfileVersionException) {
            $this->assertTrue(true);
        }

        $this->expectException(FrozenProfileVersionException::class);
        $row->delete();
    }

    #[Test]
    public function the_domain_rows_of_a_frozen_version_cannot_be_created(): void
    {
        [$versionId, $domainId] = $this->inTenant(function (): array {
            $version = $this->profile()->currentVersion;

            return [$version->id, $version->domains()->firstOrFail()->domain_id];
        });

        $this->expectException(FrozenProfileVersionException::class);
        ProfileVersionDomain::create([
            'assessment_profile_version_id' => $versionId,
            'domain_id' => $domainId,
            'weight_percent' => 5,
            'sequence' => 99,
        ]);
    }

    #[Test]
    public function the_domain_rows_of_a_draft_version_can_still_be_edited(): void
    {
        $profile = $this->profile();
        $this->inTenant(function () use ($profile): void {
            app(ProfileBuilder::class)->update(
                $profile,
                ['subject_id' => $profile->subject_id, 'name' => $profile->name, 'description' => $profile->description],
                $profile->currentVersion->scale_id,
                $profile->currentVersion->domains()->with('domain')->get()->map(fn ($row): array => ['name' => $row->domain->name, 'weight' => (float) $row->weight_percent])->all(),
                $profile->gradeLevels->pluck('grade_level')->all(),
            );
        });

        $draft = $this->inTenant(fn () => $profile->refresh()->draftVersion());
        $row = $draft->domains()->firstOrFail();
        $row->update(['weight_percent' => $row->weight_percent]);

        $this->assertNull($draft->frozen_at);
    }
}
