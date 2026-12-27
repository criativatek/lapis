<?php

namespace Tests\Feature\Classes;

use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentKind;
use App\Models\AssessmentMomentOrigin;
use App\Models\AssessmentProfileVersion;
use App\Models\AuditEvent;
use App\Models\ClassDomainReassociation;
use App\Models\Classification;
use App\Models\Domain;
use App\Models\InterimAssessment;
use App\Models\Organization;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\MigrateClassProfile;
use App\Services\Assessment\ProfileBuilder;
use App\Services\Assessment\ReassociateClassDomains;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\MigratesPercentageClassToLevels;
use Tests\TestCase;

/**
 * Reassociar, em conjunto, os elementos de uma turma aos domínios do perfil atual
 * (decisão 9.6): move/funde as alocações, mostra o impacto nas propostas abertas
 * antes de confirmar e nunca toca em pontuações, momentos ou decisões.
 */
class ClassDomainReassociationTest extends TestCase
{
    use MigratesPercentageClassToLevels, RefreshDatabase;

    protected User $teacher;

    protected SchoolClass $class;

    protected AssessmentProfileVersion $frenchVersion;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seedTeacherAndDemo();

        // A turma de Português, com propostas abertas e uma decisão publicada,
        // passa para um perfil de Francês com dois domínios: um homónimo de um
        // domínio de Português (Escrita) e um novo (Compreensão).
        ['class' => $class] = $this->percentageClassWithProposals('65');

        $this->frenchVersion = $this->inTenant(function () use ($class): AssessmentProfileVersion {
            $french = Subject::factory()->recycle($this->teacher->personalOrganization())->create(['name' => 'Francês']);
            $profile = app(ProfileBuilder::class)->create(
                ['name' => 'Francês 7', 'academic_year_id' => $class->academic_year_id, 'subject_id' => $french->id],
                Scale::where('name', 'Percentagem (0 a 100)')->firstOrFail()->id,
                [['name' => 'Escrita', 'weight' => 50], ['name' => 'Compreensão', 'weight' => 50]],
                ['7.º'],
            );

            return app(ActivateProfileVersion::class)->activate($profile->refresh()->draftVersion(), $this->teacher);
        });

        $this->inTenant(fn () => app(MigrateClassProfile::class)->migrate(
            SchoolClass::whereKey($class->id)->firstOrFail(),
            $this->frenchVersion,
            'A turma passa a Francês.',
            $this->teacher,
        ));

        $this->class = SchoolClass::withoutGlobalScopes()->findOrFail($class->id);
    }

    private function service(): ReassociateClassDomains
    {
        return app(ReassociateClassDomains::class);
    }

    private function klass(): SchoolClass
    {
        return SchoolClass::whereKey($this->class->id)->firstOrFail();
    }

    /** @return array<string, Domain> */
    private function domains(string $subject): array
    {
        return $this->inTenant(fn (): array => Domain::query()
            ->whereHas('subject', fn ($query) => $query->where('name', $subject))
            ->get()->keyBy('name')->all());
    }

    /** O mapeamento por nome: Leitura → Compreensão, Escrita (PT) → Escrita (FR), Gramática → Compreensão. */
    private function mapping(): array
    {
        $pt = $this->domains('Português');
        $fr = $this->domains('Francês');

        return [
            $pt['Leitura']->id => $fr['Compreensão']->id,
            $pt['Escrita']->id => $fr['Escrita']->id,
            $pt['Gramática']->id => $fr['Compreensão']->id,
        ];
    }

    /** Tudo o que esta operação nunca pode tocar, por linhas inteiras. */
    private function untouched(): array
    {
        $tables = ['student_item_scores', 'instrument_items', 'instruments', 'assessment_moments', 'interim_assessments', 'evaluation_sheet_exports'];

        return collect($tables)->mapWithKeys(fn (string $table): array => [
            $table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ])->all();
    }

    private function frozenClassifications(): array
    {
        return $this->inTenant(fn (): array => Classification::query()
            ->whereNotNull('final_value')->orderBy('id')->get()->map(fn (Classification $c): array => $c->getAttributes())->all());
    }

    private function counts(): array
    {
        return collect(['item_domain_allocations', 'classifications', 'calculation_snapshots', 'class_domain_reassociations', 'audit_events', 'student_item_scores'])
            ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
    }

    private function allocationsOf(): array
    {
        return DB::table('item_domain_allocations')->orderBy('instrument_item_id')->orderBy('domain_id')
            ->get(['instrument_item_id', 'domain_id', 'allocation_percent'])->map(fn ($row) => (array) $row)->all();
    }

    #[Test]
    public function a_migration_to_another_subject_clears_the_open_proposals_until_the_elements_are_reassociated(): void
    {
        $open = fn () => Classification::withoutGlobalScopes()->whereNull('final_value')->where('scope', 'period')->orderBy('id')->get();

        // A migração do setUp deixou as propostas abertas sem valor e na versão nova.
        $this->assertNotEmpty($open());
        foreach ($open() as $classification) {
            $this->assertNull($classification->proposed_normalized_value);
            $this->assertNull($classification->proposed_value);
            $this->assertNull($classification->proposed_scale_level_id);
            $this->assertSame($this->frenchVersion->id, $classification->assessment_profile_version_id);
        }

        // A decisão confirmada/publicada ficou na versão e com os valores que tinha.
        $frozen = Classification::withoutGlobalScopes()->whereNotNull('final_value')->firstOrFail();
        $this->assertSame($this->percentageVersion->id, $frozen->assessment_profile_version_id);
        $this->assertNotNull($frozen->proposed_normalized_value ?? $frozen->final_value);

        $this->inTenant(fn () => $this->service()->apply($this->klass(), $this->mapping(), 'Reassociar.', $this->teacher));

        foreach ($open() as $classification) {
            $this->assertNotNull($classification->proposed_normalized_value);
            $this->assertSame($this->frenchVersion->id, $classification->assessment_profile_version_id);
        }
        $this->assertEquals($frozen->getAttributes(), Classification::withoutGlobalScopes()->whereKey($frozen->id)->firstOrFail()->getAttributes());
    }

    #[Test]
    public function the_state_lists_only_the_domains_outside_the_calculation_with_their_counts_and_a_suggestion_by_name(): void
    {
        $state = $this->inTenant(fn (): array => $this->service()->state($this->klass()));

        $this->assertTrue($state['has_profile']);
        $names = array_column($state['sources'], 'name');
        sort($names);
        $this->assertSame(['Escrita', 'Gramática', 'Leitura', 'Oralidade'], $names);

        $fr = $this->domains('Francês');
        $escrita = collect($state['sources'])->firstWhere('name', 'Escrita');
        $this->assertSame('Português', $escrita['subject']);
        $this->assertSame('removed', $escrita['status']);
        $this->assertSame($fr['Escrita']->id, $escrita['suggested_target_id']);
        $this->assertGreaterThan(0, $escrita['element_count']);
        $this->assertGreaterThan(0, $escrita['item_count']);
        $this->assertTrue($escrita['has_scores']);

        $leitura = collect($state['sources'])->firstWhere('name', 'Leitura');
        $this->assertNull($leitura['suggested_target_id']);

        $this->assertSame(['Compreensão', 'Escrita'], collect($state['targets'])->pluck('name')->sort()->values()->all());
        // Nenhum elemento usa ainda estes domínios: são «novos» para a turma.
        $this->assertSame(['new'], collect($state['targets'])->pluck('status')->unique()->values()->all());
        $this->assertSame(4, $this->inTenant(fn (): int => $this->service()->outsideCount($this->klass())));
    }

    #[Test]
    public function a_domain_from_another_profile_says_which_profile_and_version_it_came_from_and_falls_back_to_the_plain_note(): void
    {
        $profile = $this->inTenant(fn (): string => $this->percentageVersion->profile->name);
        $expected = $profile.', versão '.$this->percentageVersion->version_number.' · fora do cálculo do período';

        $state = $this->inTenant(fn (): array => $this->service()->state($this->klass()));
        foreach ($state['sources'] as $source) {
            $this->assertSame($expected, $source['note']);
            $this->assertSame($this->percentageVersion->version_number, $source['last_version_number']);
        }

        // Sem registo de migração (uma troca direta): a nota genérica de sempre.
        DB::table('class_profile_migrations')->delete();
        $state = $this->inTenant(fn (): array => $this->service()->state($this->klass()));
        foreach ($state['sources'] as $source) {
            $this->assertSame('fora do cálculo do período', $source['note']);
            $this->assertNull($source['last_version_number']);
        }
    }

    #[Test]
    public function the_preview_writes_nothing_and_shows_the_open_proposals_coming_back_to_count(): void
    {
        $before = ['allocations' => $this->allocationsOf(), 'counts' => $this->counts(), 'untouched' => $this->untouched(), 'frozen' => $this->frozenClassifications(), 'classifications' => DB::table('classifications')->orderBy('id')->get()->all()];

        $preview = $this->inTenant(fn (): array => $this->service()->preview($this->klass(), $this->mapping()));

        $this->assertSame($before['allocations'], $this->allocationsOf());
        $this->assertSame($before['counts'], $this->counts());
        $this->assertSame($before['untouched'], $this->untouched());
        $this->assertSame($before['frozen'], $this->frozenClassifications());
        $this->assertEquals($before['classifications'], DB::table('classifications')->orderBy('id')->get()->all());

        $this->assertSame(3, $preview['mapped_count']);
        $this->assertGreaterThan(0, $preview['recalculated_result_count']);
        $this->assertGreaterThan(0, $preview['affected_enrollment_count']);
        $this->assertSame(1, $preview['kept_result_count']);

        $kept = collect($preview['rows'])->flatMap(fn (array $row) => $row['cells'])->firstWhere('state', 'kept');
        $this->assertSame($kept['before_text'], $kept['after_text']);

        $changed = collect($preview['rows'])->flatMap(fn (array $row) => $row['cells'])->filter(fn (array $cell): bool => $cell['state'] === 'refreshed' && $cell['changed']);
        $this->assertTrue($changed->isNotEmpty());
        // O que o professor lê muda: a proposta antiga (de antes de os domínios contarem) dá lugar à nova.
        $cell = $changed->first();
        $this->assertTrue($cell['before_text'] !== $cell['after_text'] || $cell['before'] !== $cell['after']);
    }

    #[Test]
    public function applying_moves_the_allocations_keeps_each_question_at_one_hundred_and_refreshes_only_open_proposals(): void
    {
        $scoresBefore = $this->untouched();
        $frozenBefore = $this->frozenClassifications();
        $fr = $this->domains('Francês');
        $pt = $this->domains('Português');

        $record = $this->inTenant(fn (): ClassDomainReassociation => $this->service()->apply($this->klass(), $this->mapping(), 'Perfil de Francês adotado.', $this->teacher));

        // Nenhuma alocação a domínios de Português nos elementos movidos.
        $this->assertSame(0, DB::table('item_domain_allocations')->whereIn('domain_id', [$pt['Leitura']->id, $pt['Escrita']->id, $pt['Gramática']->id])->count());
        // Oralidade ficou como estava (não foi mapeada).
        $this->assertGreaterThan(0, DB::table('item_domain_allocations')->where('domain_id', $pt['Oralidade']->id)->count());

        // A soma por pergunta continua a ser 100 %.
        $sums = DB::table('item_domain_allocations')->selectRaw('instrument_item_id, SUM(allocation_percent) AS total')->groupBy('instrument_item_id')->pluck('total');
        foreach ($sums as $total) {
            $this->assertEqualsWithDelta(100.0, (float) $total, 0.0001);
        }

        // Pontuações, cotações, elementos e decisões confirmadas não mudaram.
        $this->assertSame($scoresBefore, $this->untouched());
        $this->assertSame($frozenBefore, $this->frozenClassifications());

        // O registo guarda o estado anterior e o novo, o motivo e as contagens.
        $record = $this->inTenant(fn (): ClassDomainReassociation => ClassDomainReassociation::query()->findOrFail($record->id));
        $this->assertSame('Perfil de Francês adotado.', $record->reason);
        $this->assertSame($this->frenchVersion->id, $record->profile_version_id);
        $this->assertSame($this->teacher->id, $record->confirmed_by);
        $this->assertNull($record->on_behalf_of_user_id);
        $this->assertNotEmpty($record->allocations_before);
        $this->assertNotEmpty($record->allocations_after);
        $this->assertContains($pt['Leitura']->id, array_column($record->allocations_before, 'domain_id'));
        $this->assertNotContains($pt['Leitura']->id, array_column($record->allocations_after, 'domain_id'));
        $this->assertContains($fr['Compreensão']->id, array_column($record->allocations_after, 'domain_id'));
        $this->assertGreaterThan(0, $record->recalculated_result_count);

        // As propostas abertas passam a contar.
        $open = Classification::withoutGlobalScopes()->whereNull('final_value')->whereNotNull('proposed_normalized_value')->count();
        $this->assertGreaterThan(0, $open);

        $event = $this->inTenant(fn (): AuditEvent => AuditEvent::query()->where('event', 'class.domains_reassociated')->firstOrFail());
        $this->assertSame('Perfil de Francês adotado.', $event->properties['reason']);
        $this->assertSame($record->affected_enrollment_count, $event->properties['affected_enrollment_count']);
        $this->assertArrayHasKey('mapping', $event->properties);
    }

    #[Test]
    public function two_origins_onto_one_destination_are_fused_into_a_single_row_with_the_sum(): void
    {
        $pt = $this->domains('Português');
        $fr = $this->domains('Francês');

        // Uma pergunta partilhada 60/40 entre Leitura e Gramática: ambas vão para Compreensão.
        $itemId = (int) DB::table('item_domain_allocations')->where('domain_id', $pt['Leitura']->id)->value('instrument_item_id');
        DB::table('item_domain_allocations')->where('instrument_item_id', $itemId)->delete();
        DB::table('item_domain_allocations')->insert([
            ['instrument_item_id' => $itemId, 'domain_id' => $pt['Leitura']->id, 'allocation_percent' => '60.0000', 'created_at' => now(), 'updated_at' => now()],
            ['instrument_item_id' => $itemId, 'domain_id' => $pt['Gramática']->id, 'allocation_percent' => '40.0000', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->inTenant(fn () => $this->service()->apply($this->klass(), $this->mapping(), 'Fundir.', $this->teacher));

        $rows = DB::table('item_domain_allocations')->where('instrument_item_id', $itemId)->get();
        $this->assertCount(1, $rows);
        $this->assertSame($fr['Compreensão']->id, (int) $rows[0]->domain_id);
        $this->assertEqualsWithDelta(100.0, (float) $rows[0]->allocation_percent, 0.0001);
    }

    #[Test]
    public function a_question_already_allocated_to_the_destination_is_fused_not_duplicated(): void
    {
        $pt = $this->domains('Português');
        $fr = $this->domains('Francês');

        $itemId = (int) DB::table('item_domain_allocations')->where('domain_id', $pt['Leitura']->id)->value('instrument_item_id');
        DB::table('item_domain_allocations')->where('instrument_item_id', $itemId)->delete();
        DB::table('item_domain_allocations')->insert([
            ['instrument_item_id' => $itemId, 'domain_id' => $pt['Leitura']->id, 'allocation_percent' => '70.0000', 'created_at' => now(), 'updated_at' => now()],
            ['instrument_item_id' => $itemId, 'domain_id' => $fr['Compreensão']->id, 'allocation_percent' => '30.0000', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $record = $this->inTenant(fn () => $this->service()->apply($this->klass(), [$pt['Leitura']->id => $fr['Compreensão']->id], 'Fundir.', $this->teacher));

        $rows = DB::table('item_domain_allocations')->where('instrument_item_id', $itemId)->get();
        $this->assertCount(1, $rows);
        $this->assertEqualsWithDelta(100.0, (float) $rows[0]->allocation_percent, 0.0001);
        $this->assertCount(2, array_filter($record->allocations_before, fn (array $line): bool => $line['instrument_item_id'] === $itemId));
        $this->assertCount(1, array_filter($record->allocations_after, fn (array $line): bool => $line['instrument_item_id'] === $itemId));
    }

    #[Test]
    public function a_destination_outside_the_current_version_and_an_origin_inside_it_are_refused(): void
    {
        $pt = $this->domains('Português');
        $fr = $this->domains('Francês');
        $before = $this->allocationsOf();

        // Destino fora da versão atual (um domínio de Português).
        try {
            $this->inTenant(fn () => $this->service()->preview($this->klass(), [$pt['Leitura']->id => $pt['Escrita']->id]));
            $this->fail('Esperava-se uma recusa.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('mapping', $exception->errors());
        }

        // Origem dentro da versão atual.
        try {
            $this->inTenant(fn () => $this->service()->apply($this->klass(), [$fr['Escrita']->id => $fr['Compreensão']->id], 'Motivo.', $this->teacher));
            $this->fail('Esperava-se uma recusa.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('mapping', $exception->errors());
        }

        $this->assertSame($before, $this->allocationsOf());
        $this->assertSame(0, ClassDomainReassociation::withoutGlobalScopes()->count());
    }

    #[Test]
    public function an_origin_mapped_to_nothing_stays_exactly_as_it_was(): void
    {
        $pt = $this->domains('Português');
        $fr = $this->domains('Francês');
        $before = $this->allocationsOf();

        $this->inTenant(fn () => $this->service()->apply(
            $this->klass(),
            [$pt['Leitura']->id => $fr['Compreensão']->id, $pt['Oralidade']->id => null],
            'Só a leitura.',
            $this->teacher,
        ));

        $oralidade = array_values(array_filter($this->allocationsOf(), fn (array $row): bool => (int) $row['domain_id'] === $pt['Oralidade']->id));
        $beforeOralidade = array_values(array_filter($before, fn (array $row): bool => (int) $row['domain_id'] === $pt['Oralidade']->id));
        $this->assertSame($beforeOralidade, $oralidade);
        // A origem não mapeada não entra no registo: nada nela mudou.
        $this->assertSame(0, $this->inTenant(fn (): int => count(array_filter(ClassDomainReassociation::query()->firstOrFail()->allocations_before, fn (array $line): bool => $line['domain_id'] === $pt['Oralidade']->id))));
    }

    #[Test]
    public function an_all_null_mapping_cannot_be_applied(): void
    {
        $pt = $this->domains('Português');

        $this->expectException(ValidationException::class);

        $this->inTenant(fn () => $this->service()->apply($this->klass(), [$pt['Leitura']->id => null], 'Nada.', $this->teacher));
    }

    #[Test]
    public function consolidated_moments_and_saved_sheets_are_not_touched(): void
    {
        $this->inTenant(function (): void {
            $period = $this->class->academicYear->periods()->where('sequence', 1)->firstOrFail();
            $interim = InterimAssessment::create([
                'class_id' => $this->class->id, 'academic_period_id' => $period->id, 'created_by' => $this->teacher->id,
                'name' => 'Intercalar', 'reference_date' => '2026-12-01', 'snapshot' => ['domains' => ['Leitura' => '70']], 'snapshot_hash' => str_repeat('a', 64),
                'created_at' => now(),
            ]);
            AssessmentMoment::create([
                'class_id' => $this->class->id, 'academic_period_id' => $period->id, 'kind' => AssessmentMomentKind::Interim,
                'label' => 'Intercalar', 'reference_date' => '2026-12-01', 'interval_starts_on' => '2026-09-01',
                'interval_ends_on' => '2026-12-01', 'origin' => AssessmentMomentOrigin::InterimAssessment,
                'interim_assessment_id' => $interim->id, 'basis' => ['domains' => ['Leitura' => '70']], 'basis_hash' => str_repeat('b', 64),
                'confirmed_by' => $this->teacher->id, 'confirmed_at' => now(),
            ]);
        });
        $before = $this->untouched();
        $this->assertCount(1, $before['assessment_moments']);

        $this->inTenant(fn () => $this->service()->apply($this->klass(), $this->mapping(), 'Momentos intactos.', $this->teacher));

        $this->assertSame($before, $this->untouched());
    }

    #[Test]
    public function the_page_is_offered_to_who_can_apply_the_profile_and_posting_requires_a_reason(): void
    {
        $this->actingAs($this->teacher)->get("/classes/{$this->class->ulid}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('schoolClass.domains_outside_count', 4));

        $fr = $this->domains('Francês');
        $pt = $this->domains('Português');
        $map = [$pt['Escrita']->ulid => $fr['Escrita']->ulid, $pt['Leitura']->ulid => $fr['Compreensão']->ulid];

        $this->actingAs($this->teacher)->get("/classes/{$this->class->ulid}/domain-reassociation?".http_build_query(['map' => $map]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('classes/DomainReassociation')
                ->has('state.sources', 4)
                ->where('preview.mapped_count', 2)
                ->has('preview.rows'));

        $before = $this->allocationsOf();
        $this->actingAs($this->teacher)->post("/classes/{$this->class->ulid}/domain-reassociation", ['mapping' => $map, 'reason' => ''])
            ->assertSessionHasErrors('reason');
        $this->assertSame($before, $this->allocationsOf());

        $this->actingAs($this->teacher)->post("/classes/{$this->class->ulid}/domain-reassociation", ['mapping' => $map, 'reason' => 'Perfil de Francês.'])
            ->assertRedirect("/classes/{$this->class->ulid}");
        $this->assertSame(1, ClassDomainReassociation::withoutGlobalScopes()->count());
        $this->assertNotSame($before, $this->allocationsOf());

        // Já só falta Gramática e Oralidade.
        $this->actingAs($this->teacher)->get("/classes/{$this->class->ulid}")
            ->assertInertia(fn (Assert $page) => $page->where('schoolClass.domains_outside_count', 2));
    }

    #[Test]
    public function a_co_teacher_and_an_archived_class_are_refused_and_so_is_another_organization(): void
    {
        $coTeacher = User::factory()->create();
        $this->teacher->personalOrganization()->members()->attach($coTeacher, ['joined_at' => now()]);
        $this->inTenant(fn () => $this->class->teachers()->attach($coTeacher->id, ['role' => 'co_teacher']));
        $organizationId = $this->teacher->personalOrganization()->id;
        $fr = $this->domains('Francês');
        $pt = $this->domains('Português');
        $map = [$pt['Escrita']->ulid => $fr['Escrita']->ulid];

        $this->actingAs($coTeacher)->withSession(['organization_id' => $organizationId])->get("/classes/{$this->class->ulid}/domain-reassociation")->assertForbidden();
        $this->actingAs($coTeacher)->withSession(['organization_id' => $organizationId])->post("/classes/{$this->class->ulid}/domain-reassociation", ['mapping' => $map, 'reason' => 'Tentativa.'])->assertForbidden();

        $stranger = User::factory()->create();
        $this->actingAs($stranger)->get("/classes/{$this->class->ulid}/domain-reassociation")->assertNotFound();
        $this->assertGreaterThanOrEqual(2, Organization::query()->count());

        SchoolClass::withoutGlobalScopes()->whereKey($this->class->id)->update(['status' => 'archived', 'archived_at' => now()]);
        $this->actingAs($this->teacher)->post("/classes/{$this->class->ulid}/domain-reassociation", ['mapping' => $map, 'reason' => 'Arquivada.'])->assertForbidden();

        $this->assertSame(0, ClassDomainReassociation::withoutGlobalScopes()->count());
    }
}
