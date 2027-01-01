<?php

namespace Tests\Feature\DataImports;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AccompanimentResponsibility;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\DataImportStatus;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\ItemDomainAllocation;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\ProfileVersionDomain;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\StudentEnrollmentService;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * Um restauro não dá a quem o faz mais do que as permissões que já tem. A estrutura de uma organização
 * (anos letivos, períodos, disciplinas, escalas, domínios, perfis) é de quem a gere; um membro que não é o
 * responsável de uma instituição não a cria pelo restauro. Só dados fictícios.
 */
class RestoreEffectivePermissionsTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** @return array{Organization, User} */
    private function institution(): array
    {
        $head = User::factory()->create();
        $organization = Organization::factory()->institutional()->create(['owner_id' => $head->id]);
        $organization->members()->attach($head, ['joined_at' => now()]);
        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->id,
            'plan_id' => Plan::where('key', 'institutional')->firstOrFail()->id,
            'status' => SubscriptionStatus::Active,
            'starts_at' => now(),
        ]);

        return [$organization, $head];
    }

    /** A cópia pessoal de um professor com ano, disciplina, domínio, perfil e turma. */
    private function personalBackup(User $teacher): UploadedFile
    {
        $organization = $teacher->personalOrganization();

        app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $teacher): void {
            $year = AcademicYear::factory()->recycle($organization)->create(['label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-08-31']);
            $subject = Subject::factory()->recycle($organization)->create(['name' => 'Disciplina Fictícia']);
            $domain = Domain::factory()->recycle($organization)->create(['subject_id' => $subject->id]);
            $profile = AssessmentProfile::factory()->recycle($organization)->create(['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => 'Perfil Fictício']);
            $version = AssessmentProfileVersion::factory()->recycle($organization)->create(['assessment_profile_id' => $profile->id]);
            ProfileVersionDomain::query()->create(['assessment_profile_version_id' => $version->id, 'domain_id' => $domain->id, 'weight_percent' => 100, 'sequence' => 1]);
            $class = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '7.º F', 'assessment_profile_version_id' => $version->id,
            ]);
            $class->teachers()->attach($teacher, ['role' => 'owner']);
            app(StudentEnrollmentService::class)->enrollNew($class, ['name' => 'Aluno Fictício']);
            $period = AcademicPeriod::factory()->recycle($organization)->create(['academic_year_id' => $year->id]);
            $instrument = Instrument::factory()->recycle($organization)->create(['class_id' => $class->id, 'academic_period_id' => $period->id]);
            $group = $instrument->groups()->create(['label' => null, 'sequence' => 1]);
            $item = InstrumentItem::factory()->recycle($organization)->create(['instrument_id' => $instrument->id, 'instrument_group_id' => $group->id]);
            ItemDomainAllocation::query()->create(['instrument_item_id' => $item->id, 'domain_id' => $domain->id, 'allocation_percent' => 100]);
        });

        return $this->exportOf($teacher, $organization);
    }

    private function exportOf(User $teacher, Organization $organization): UploadedFile
    {
        $this->actingAs($teacher)->withSession(['organization_id' => $organization->id])->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $teacher->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    private function restore(UploadedFile $file, User $actor, Organization $organization): DataImport
    {
        $this->actingAs($actor)->withSession(['organization_id' => $organization->id])->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $organization->id)->latest('id')->firstOrFail();
        $this->actingAs($actor)->withSession(['organization_id' => $organization->id])->post("/data-imports/{$import->ulid}/confirm")->assertSessionHasNoErrors();

        return $import->fresh();
    }

    /** O mesmo ano, com os mesmos períodos, criado na organização de destino. */
    private function yearWithPeriods(Organization $destination, AcademicYear $source): AcademicYear
    {
        $year = AcademicYear::factory()->recycle($destination)->create(['label' => $source->label, 'starts_on' => $source->starts_on, 'ends_on' => $source->ends_on, 'status' => $source->status]);

        foreach (AcademicPeriod::withoutGlobalScopes()->where('academic_year_id', $source->id)->get() as $period) {
            $copy = $period->replicate(['ulid']);
            $copy->forceFill(['organization_id' => $destination->id, 'academic_year_id' => $year->id])->save();
        }

        return $year;
    }

    private function grantAccompaniment(Organization $organization): void
    {
        OrganizationModuleOverride::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $organization->id, 'module_id' => Module::where('key', 'accompaniment')->firstOrFail()->id],
            ['enabled' => true],
        );
        app(Entitlements::class)->flush();
    }

    /** @return array<string, int> */
    private function structureOf(Organization $organization): array
    {
        $counts = [];

        foreach ([AcademicYear::class, Subject::class, Domain::class, AssessmentProfile::class, Scale::class, SchoolClass::class, Student::class, Enrollment::class, Instrument::class] as $model) {
            $counts[class_basename($model)] = $model::withoutGlobalScopes()->where('organization_id', $organization->id)->count();
        }

        return $counts;
    }

    #[Test]
    public function a_member_creates_no_school_structure_through_a_restore(): void
    {
        [$institution] = $this->institution();
        $member = User::factory()->create();
        $institution->members()->attach($member, ['joined_at' => now()]);
        $file = $this->personalBackup($member);
        $before = $this->structureOf($institution);

        // O que a pessoa não pode fazer à mão nesta instituição...
        app(CurrentOrganization::class)->runFor($institution, function () use ($member): void {
            foreach ([AcademicYear::class, Subject::class, Scale::class, AssessmentProfile::class] as $model) {
                $this->assertFalse(Gate::forUser($member)->allows('create', $model), $model);
            }
        });

        // ...também não o faz pelo restauro.
        $this->restore($file, $member, $institution);

        $this->assertSame($before, $this->structureOf($institution));
    }

    #[Test]
    public function the_head_of_the_institution_restores_the_same_structure(): void
    {
        [$institution, $head] = $this->institution();
        $file = $this->personalBackup($head);

        $import = $this->restore($file, $head, $institution);

        $this->assertSame(DataImportStatus::Imported, $import->status);
        $counts = $this->structureOf($institution);
        $this->assertSame(1, $counts['AcademicYear']);
        $this->assertSame(1, $counts['Subject']);
        $this->assertSame(1, $counts['Domain']);
        $this->assertSame(1, $counts['AssessmentProfile']);
        $this->assertSame(1, $counts['SchoolClass']);
        $this->assertSame(1, $counts['Student']);
        $this->assertSame(1, $counts['Enrollment']);
        $this->assertSame(1, $counts['Instrument']);
    }

    #[Test]
    public function a_member_still_restores_a_class_into_structure_that_already_exists(): void
    {
        [$institution, $head] = $this->institution();
        $member = User::factory()->create();
        $institution->members()->attach($member, ['joined_at' => now()]);
        $file = $this->personalBackup($member);
        app(CurrentOrganization::class)->runFor($institution, function () use ($institution, $member): void {
            $source = $member->personalOrganization();
            $year = AcademicYear::withoutGlobalScopes()->where('organization_id', $source->id)->firstOrFail();
            $subject = Subject::withoutGlobalScopes()->where('organization_id', $source->id)->firstOrFail();
            $this->yearWithPeriods($institution, $year);
            Subject::factory()->recycle($institution)->create(['name' => $subject->name, 'code' => $subject->code]);
        });

        $this->restore($file, $member, $institution);

        $counts = $this->structureOf($institution);
        $this->assertSame(0, $counts['AssessmentProfile']);
        $this->assertSame(0, $counts['Domain']);
        $this->assertSame(1, $counts['SchoolClass']);
        $this->assertSame(1, $counts['Student']);
        $this->assertSame(1, $counts['Enrollment']);
        // O domínio não existe e o membro não o cria: o elemento que o usa não entra sem ele.
        $this->assertSame(0, $counts['Instrument']);
    }

    #[Test]
    public function a_quick_rating_on_a_scale_that_will_not_exist_is_said_before_and_after(): void
    {
        [$institution] = $this->institution();
        $member = User::factory()->create();
        $institution->members()->attach($member, ['joined_at' => now()]);
        $source = $member->personalOrganization();
        $this->personalBackup($member);
        // Uma apreciação rápida numa escala própria, que o membro não pode criar na instituição.
        app(CurrentOrganization::class)->runFor($source, function () use ($source, $member): void {
            $scale = Scale::factory()->create(['organization_id' => $source->id, 'name' => 'Escala própria fictícia', 'kind' => 'custom']);
            $level = $scale->levels()->create(['code' => 'A', 'label' => 'Nível A', 'sequence' => 1]);
            $class = SchoolClass::query()->firstOrFail();
            EvidenceRecord::create([
                'class_id' => $class->id, 'enrollment_id' => $class->enrollments()->firstOrFail()->id,
                'occurred_at' => '2026-10-21 09:00:00', 'kind' => EvidenceKind::Note, 'description' => 'Registo fictício.',
                'quick_rating_scale_level_id' => $level->id, 'created_by' => $member->id,
            ]);
        });
        $file = $this->exportOf($member, $source);
        app(CurrentOrganization::class)->runFor($institution, function () use ($institution, $source): void {
            $year = AcademicYear::withoutGlobalScopes()->where('organization_id', $source->id)->firstOrFail();
            $subject = Subject::withoutGlobalScopes()->where('organization_id', $source->id)->firstOrFail();
            $this->yearWithPeriods($institution, $year);
            Subject::factory()->recycle($institution)->create(['name' => $subject->name, 'code' => $subject->code]);
        });

        $this->actingAs($member)->withSession(['organization_id' => $institution->id])->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $institution->id)->latest('id')->firstOrFail();
        $warning = 'A apreciação rápida deste registo não é reposta: a escala não está disponível.';

        $this->actingAs($member)->withSession(['organization_id' => $institution->id])->get("/data-imports/{$import->ulid}")
            ->assertInertia(fn ($page) => $page->where('plan.rows.evidence_records', fn ($rows): bool => collect($rows)->contains(fn ($row): bool => ($row['warning'] ?? null) === $warning)));
        $this->actingAs($member)->withSession(['organization_id' => $institution->id])->post("/data-imports/{$import->ulid}/confirm")->assertSessionHasNoErrors();

        $this->assertSame(1, $import->fresh()->summary['quick_ratings_not_restored']);
        $restored = EvidenceRecord::withoutGlobalScope('organization')->where('organization_id', $institution->id)->sole();
        $this->assertNull($restored->quick_rating_scale_level_id);
    }

    /** Um elemento não entra com menos itens, pontuações ou totais do que na cópia. */
    #[Test]
    public function an_element_with_an_item_on_a_scale_only_the_head_may_create_does_not_come_in_at_all(): void
    {
        [$member, $institution, $file] = $this->memberCopyWithOwnStructureOnTheElement(function (Organization $source): void {
            $scale = Scale::factory()->create(['organization_id' => $source->id, 'name' => 'Escala própria fictícia', 'kind' => 'custom']);
            $scale->levels()->create(['code' => 'A', 'label' => 'Nível A', 'sequence' => 1]);
            $first = InstrumentItem::query()->firstOrFail();
            InstrumentItem::factory()->recycle($source)->create([
                'instrument_id' => $first->instrument_id, 'instrument_group_id' => $first->instrument_group_id,
                'code' => 'Q-escala', 'label' => 'Q-escala', 'sequence' => 2, 'scale_id' => $scale->id,
            ]);
        });

        // O domínio já existe na instituição, igual ao da cópia: o que falta é só a escala.
        app(CurrentOrganization::class)->runFor($institution, function () use ($institution, $member): void {
            $domain = Domain::withoutGlobalScopes()->where('organization_id', $member->personalOrganization()->id)->firstOrFail();
            Domain::factory()->recycle($institution)->create(['subject_id' => Subject::query()->firstOrFail()->id, 'code' => $domain->code, 'name' => $domain->name]);
        });

        $this->assertElementStaysOut($file, $member, $institution, 'o item «Q-escala» usa uma escala que só o responsável pode criar');
    }

    #[Test]
    public function an_element_with_a_domain_that_differs_here_does_not_come_in_at_all(): void
    {
        [$member, $institution, $file] = $this->memberCopyWithOwnStructureOnTheElement(fn () => null);
        app(CurrentOrganization::class)->runFor($institution, function () use ($institution, $member): void {
            // O domínio existe na instituição com a mesma disciplina e o mesmo código: em conflito, não se associa.
            $domain = Domain::withoutGlobalScopes()->where('organization_id', $member->personalOrganization()->id)->firstOrFail();
            Domain::factory()->recycle($institution)->create([
                'subject_id' => Subject::query()->firstOrFail()->id, 'code' => $domain->code, 'name' => 'Outro nome',
            ]);
        });

        $this->assertElementStaysOut($file, $member, $institution, 'usa um domínio que não está disponível nesta conta ou é diferente do da cópia');
    }

    /**
     * @return array{User, Organization, UploadedFile} um membro, uma instituição com o ano e a disciplina da cópia dele
     */
    private function memberCopyWithOwnStructureOnTheElement(Closure $addToSource): array
    {
        [$institution] = $this->institution();
        $member = User::factory()->create();
        $institution->members()->attach($member, ['joined_at' => now()]);
        $source = $member->personalOrganization();
        $this->personalBackup($member);
        app(CurrentOrganization::class)->runFor($source, fn () => $addToSource($source));
        $file = $this->exportOf($member, $source);
        app(CurrentOrganization::class)->runFor($institution, function () use ($institution, $source): void {
            $year = AcademicYear::withoutGlobalScopes()->where('organization_id', $source->id)->firstOrFail();
            $subject = Subject::withoutGlobalScopes()->where('organization_id', $source->id)->firstOrFail();
            $this->yearWithPeriods($institution, $year);
            Subject::factory()->recycle($institution)->create(['name' => $subject->name, 'code' => $subject->code]);
        });

        return [$member, $institution, $file];
    }

    private function assertElementStaysOut(UploadedFile $file, User $member, Organization $institution, string $why): void
    {
        $this->actingAs($member)->withSession(['organization_id' => $institution->id])->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $institution->id)->latest('id')->firstOrFail();

        $this->actingAs($member)->withSession(['organization_id' => $institution->id])->get("/data-imports/{$import->ulid}")
            ->assertInertia(fn ($page) => $page->where('plan.rows.instruments.0.classification', 'invalid')
                ->where('plan.rows.instruments.0.reason', fn (string $reason): bool => str_contains($reason, $why))
                ->where('plan.rows.instrument_items', fn ($rows): bool => collect($rows)->every(fn ($row): bool => $row['classification'] === 'invalid' && str_starts_with((string) $row['label'], 'Item «'))));
        $this->actingAs($member)->withSession(['organization_id' => $institution->id])->post("/data-imports/{$import->ulid}/confirm")->assertSessionHasNoErrors();

        $this->assertSame(DataImportStatus::Imported, $import->fresh()->status);
        $this->assertSame(0, Instrument::withoutGlobalScopes()->where('organization_id', $institution->id)->count());
        $this->assertSame(0, InstrumentItem::withoutGlobalScopes()->where('organization_id', $institution->id)->count());
    }

    /** Um aluno sem turma só nasce onde também nasce à mão: numa conta pessoal, e em nenhuma instituição. */
    #[Test]
    public function a_student_without_a_class_is_restored_only_where_one_can_be_created_by_hand(): void
    {
        [$institution, $head] = $this->institution();
        $payload = ['mode' => 'new', 'identification_kind' => 'pseudonym', 'responsibilities' => [AccompanimentResponsibility::cases()[0]->value], 'professional_id' => $head->id, 'confirm_new' => true];

        $this->grantAccompaniment($institution);
        $refused = $this->actingAs($head)->withSession(['organization_id' => $institution->id])->post('/acompanhamento', $payload)->assertForbidden();
        $this->assertSame('Só se criam alunos num acompanhamento numa conta pessoal.', $refused->exception?->getMessage());

        $teacher = User::factory()->create();
        $source = $teacher->personalOrganization();
        $this->subscribeOrganizationTo($source, 'pro');
        $this->grantAccompaniment($source);
        $this->actingAs($teacher)->withSession(['organization_id' => $source->id])->post('/acompanhamento', $payload)->assertSessionHasNoErrors();
        $this->assertSame(1, Student::withoutGlobalScopes()->where('organization_id', $source->id)->count(), 'À mão, cria-se.');
        $file = $this->exportOf($teacher, $source);
        $destination = Organization::factory()->withMember($teacher)->create(['owner_id' => $teacher->id, 'name' => 'Destino fictício']);
        $this->subscribeOrganizationTo($destination, 'pro');
        $this->grantAccompaniment($destination);

        $this->restore($file, $teacher, $destination);

        $this->assertSame(1, Student::withoutGlobalScopes()->where('organization_id', $destination->id)->count());
    }

    #[Test]
    public function the_head_restores_no_student_of_a_class_they_do_not_teach(): void
    {
        [$institution, $head] = $this->institution();
        $member = User::factory()->create();
        $institution->members()->attach($member, ['joined_at' => now()]);
        $file = $this->personalBackup($head);
        // A turma do ficheiro já existe na instituição (mesmo ano, disciplina e designação), lecionada por um colega.
        app(CurrentOrganization::class)->runFor($institution, function () use ($institution, $head, $member): void {
            $source = $head->personalOrganization();
            $year = AcademicYear::withoutGlobalScopes()->where('organization_id', $source->id)->firstOrFail();
            $subject = Subject::withoutGlobalScopes()->where('organization_id', $source->id)->firstOrFail();
            $class = SchoolClass::factory()->recycle($institution)->create([
                'academic_year_id' => AcademicYear::factory()->recycle($institution)->create(['label' => $year->label, 'starts_on' => $year->starts_on, 'ends_on' => $year->ends_on, 'status' => $year->status])->id,
                'subject_id' => Subject::factory()->recycle($institution)->create(['name' => $subject->name, 'code' => $subject->code])->id,
                'label' => '7.º F',
            ]);
            $class->teachers()->attach($member, ['role' => 'owner']);
        });

        $this->restore($file, $head, $institution);

        $counts = $this->structureOf($institution);
        $this->assertSame(0, $counts['Student']);
        $this->assertSame(0, $counts['Enrollment']);
        $this->assertSame(0, $counts['Instrument']);
    }
}
