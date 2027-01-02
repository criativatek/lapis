<?php

namespace Tests\Feature\Learnings;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AuditEvent;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\InstrumentStatus;
use App\Models\InstrumentType;
use App\Models\LearningLink;
use App\Models\Organization;
use App\Models\ReportLibraryEntry;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Assessment\InstrumentBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * AS APRENDIZAGENS DE CADA QUESTÃO: a linha da grelha só existe com a flag ligada; associar escolhe
 * entradas visíveis pelo ulid (nunca pelo texto); desassociar nunca apaga; várias aprendizagens numa
 * questão não repartem nada; o cálculo não muda; quem observa, um elemento anulado, uma questão de outro
 * elemento e uma sessão de suporte não escrevem; as associações de um colega da turma ficam como estão.
 * SÓ DADOS FICTÍCIOS.
 */
class ItemLearningLinksTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $owner;

    private User $colleague;

    private User $observer;

    private Organization $school;

    private SchoolClass $class;

    private Instrument $instrument;

    protected function setUp(): void
    {
        parent::setUp();

        config(['lapis.learnings.enabled' => true]);

        $head = $this->plainUser('Responsável Fictícia');
        $this->owner = $this->plainUser('Professora Titular');
        $this->colleague = $this->plainUser('Professora Coadjuvante');
        $this->observer = $this->plainUser('Observadora Fictícia');
        $this->school = $this->institution($head, [$this->owner, $this->colleague, $this->observer]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->owner->id => 'owner', $this->colleague->id => 'co_teacher', $this->observer->id => 'observer']);
        $this->instrument = $this->instrumentIn($this->class);
    }

    private function instrumentIn(SchoolClass $class): Instrument
    {
        return $this->inTenant($this->school, function () use ($class): Instrument {
            $year = AcademicYear::query()->findOrFail($class->academic_year_id);
            $period = AcademicPeriod::query()->where('academic_year_id', $year->id)->first()
                ?? AcademicPeriod::factory()->recycle($this->school)->for($year)->create();

            return app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $period->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => 'Teste de frações',
                'applied_on' => '2026-10-15',
                'status' => 'prepared',
                'counts_toward_classification' => true,
                'purpose' => 'summative',
                'total_points' => 100,
            ], [
                ['code' => 'Q1', 'points_possible' => 50, 'label' => 'Frações'],
                ['code' => 'Q2', 'points_possible' => 50],
            ]);
        });
    }

    private function learning(User $user, string $label, ?Organization $organization = null): ReportLibraryEntry
    {
        $organization ??= $this->school;

        return $this->inTenant($organization, function () use ($user, $label, $organization): ReportLibraryEntry {
            $entry = new ReportLibraryEntry;
            $entry->forceFill([
                'organization_id' => $organization->id, 'user_id' => $user->id, 'created_by' => $user->id,
                'kind' => 'learning_content', 'label' => $label, 'active' => true,
            ])->save();

            return $entry;
        });
    }

    private function item(string $code): InstrumentItem
    {
        return $this->inTenant($this->school, fn () => InstrumentItem::query()->where('instrument_id', $this->instrument->id)->where('code', $code)->firstOrFail());
    }

    /**
     * `$seen`: as associações que a pessoa tinha no ecrã; por omissão, todas as ativas da questão.
     *
     * @param  list<string>  $entries
     * @param  list<string>  $removeLinks
     * @param  list<string>|null  $seen
     */
    private function sync(User $user, InstrumentItem $item, array $entries, array $removeLinks = [], ?array $seen = null): TestResponse
    {
        $seen ??= $this->inTenant($this->school, fn (): array => LearningLink::query()->where('instrument_item_id', $item->id)->whereNull('removed_at')->pluck('ulid')->all());

        return $this->actAs($user, $this->school)->putJson(
            "/instruments/{$this->instrument->ulid}/items/{$item->ulid}/aprendizagens",
            ['entries' => $entries, 'seen_links' => $seen, 'remove_links' => $removeLinks],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function linksOf(InstrumentItem $item): array
    {
        return $this->inTenant($this->school, fn () => LearningLink::query()->where('instrument_item_id', $item->id)->orderBy('id')->get()
            ->map(fn (LearningLink $link): array => ['entry_id' => $link->entry_id, 'active' => $link->removed_at === null, 'snapshot' => $link->entry_label_snapshot, 'role' => $link->role, 'share' => $link->share_percent, 'origin' => $link->origin])
            ->all());
    }

    #[Test]
    public function with_the_flag_off_the_grid_is_as_it_was_and_the_route_answers_404(): void
    {
        $entry = $this->learning($this->owner, 'Frações equivalentes');
        config(['lapis.learnings.enabled' => false]);

        $this->actAs($this->owner, $this->school)->get("/instruments/{$this->instrument->ulid}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('instruments/Grid')->missing('learnings'));
        $this->sync($this->owner, $this->item('Q1'), [$entry->ulid])->assertNotFound();

        $this->assertSame([], $this->linksOf($this->item('Q1')));
    }

    #[Test]
    public function a_question_takes_several_learnings_by_identity_without_sharing_the_points(): void
    {
        $first = $this->learning($this->owner, 'Frações equivalentes');
        $second = $this->learning($this->owner, 'Comparação de frações');
        $q1 = $this->item('Q1');

        $before = $this->inTenant($this->school, fn () => [
            DB::table('instrument_items')->where('instrument_id', $this->instrument->id)->orderBy('id')->get(['id', 'code', 'label', 'points_possible', 'is_bonus'])->all(),
            DB::table('item_domain_allocations')->orderBy('id')->get()->all(),
            DB::table('student_item_scores')->count(),
        ]);

        $response = $this->sync($this->owner, $q1, [$first->ulid, $second->ulid])->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame(['Frações equivalentes', 'Comparação de frações'], array_column($response->json('links'), 'label'));
        $this->assertSame([
            ['entry_id' => $first->id, 'active' => true, 'snapshot' => 'Frações equivalentes', 'role' => null, 'share' => null, 'origin' => 'teacher'],
            ['entry_id' => $second->id, 'active' => true, 'snapshot' => 'Comparação de frações', 'role' => null, 'share' => null, 'origin' => 'teacher'],
        ], $this->linksOf($q1));

        // O «Conteúdo», a cotação, os domínios e os resultados ficam exatamente como estavam.
        $this->assertEquals($before, $this->inTenant($this->school, fn () => [
            DB::table('instrument_items')->where('instrument_id', $this->instrument->id)->orderBy('id')->get(['id', 'code', 'label', 'points_possible', 'is_bonus'])->all(),
            DB::table('item_domain_allocations')->orderBy('id')->get()->all(),
            DB::table('student_item_scores')->count(),
        ]));
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'instrument.item_learnings_updated')->count());

        $this->actAs($this->owner, $this->school)->get("/instruments/{$this->instrument->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where("learnings.links.{$q1->ulid}.0.label", 'Frações equivalentes')
                ->where("learnings.links.{$q1->ulid}.1.label", 'Comparação de frações')
                ->where('learnings.grade_level', $this->class->grade_level));
    }

    #[Test]
    public function the_content_label_of_a_question_never_becomes_an_association(): void
    {
        $this->learning($this->owner, 'Frações');

        $this->actAs($this->owner, $this->school)->get("/instruments/{$this->instrument->ulid}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('learnings.links', []));
        $this->assertSame(0, $this->inTenant($this->school, fn () => LearningLink::query()->count()));
    }

    #[Test]
    public function taking_a_learning_out_keeps_the_history_and_linking_it_again_is_a_new_association(): void
    {
        $entry = $this->learning($this->owner, 'Frações equivalentes');
        $q1 = $this->item('Q1');

        $this->sync($this->owner, $q1, [$entry->ulid])->assertOk();
        $this->sync($this->owner, $q1, [])->assertOk()->assertJsonPath('links', []);

        $removed = $this->inTenant($this->school, fn () => LearningLink::query()->where('instrument_item_id', $q1->id)->sole());
        $this->assertNotNull($removed->removed_at);
        $this->assertSame($this->owner->id, $removed->removed_by);

        $this->sync($this->owner, $q1, [$entry->ulid])->assertOk();
        $this->assertSame([false, true], array_column($this->linksOf($q1), 'active'));

        // Gravar a mesma escolha outra vez não cria nada.
        $this->sync($this->owner, $q1, [$entry->ulid])->assertOk();
        $this->assertCount(2, $this->linksOf($q1));
    }

    #[Test]
    public function what_another_tab_added_after_the_grid_was_opened_stays(): void
    {
        $first = $this->learning($this->owner, 'Frações equivalentes');
        $second = $this->learning($this->owner, 'Comparação de frações');
        $q1 = $this->item('Q1');

        // Um separador abre a questão sem nada; noutro, entretanto, associa-se a segunda.
        $this->sync($this->owner, $q1, [$second->ulid])->assertOk();
        $this->sync($this->owner, $q1, [$first->ulid], seen: [])->assertOk();

        $this->assertSame([$second->id, $first->id], array_column(array_filter($this->linksOf($q1), fn (array $link): bool => $link['active']), 'entry_id'));
    }

    #[Test]
    public function the_association_keeps_the_name_and_revision_it_saw(): void
    {
        $entry = $this->learning($this->owner, 'Frações');
        $q1 = $this->item('Q1');
        $this->sync($this->owner, $q1, [$entry->ulid])->assertOk();

        $this->actAs($this->owner, $this->school)->put("/aprendizagens/{$entry->ulid}", ['kind' => 'learning_content', 'label' => 'Frações e decimais'])->assertSessionHasNoErrors();

        $link = $this->inTenant($this->school, fn () => LearningLink::query()->where('instrument_item_id', $q1->id)->sole());
        $this->assertSame('Frações', $link->entry_label_snapshot);
        $this->assertSame(1, $link->entry_revision);
        $this->assertSame(2, $entry->fresh()?->revision);
    }

    #[Test]
    public function only_learnings_the_person_sees_can_be_chosen(): void
    {
        $colleagues = $this->learning($this->colleague, 'Privada da colega');
        [$stranger, $strangerOrganization] = $this->personalAccount('Outra Professora');
        $foreign = $this->learning($stranger, 'De outra organização', $strangerOrganization);
        $q1 = $this->item('Q1');

        $this->sync($this->owner, $q1, [$colleagues->ulid])->assertUnprocessable()->assertJsonValidationErrors('entries');
        $this->sync($this->owner, $q1, [$foreign->ulid])->assertUnprocessable()->assertJsonValidationErrors('entries');
        $this->sync($this->owner, $q1, ['not-a-ulid'])->assertUnprocessable();

        $this->assertSame([], $this->linksOf($q1));
    }

    #[Test]
    public function an_archived_learning_stays_where_it_was_but_is_never_linked_again(): void
    {
        $kept = $this->learning($this->owner, 'Já associada');
        $other = $this->learning($this->owner, 'Nunca associada');
        $q1 = $this->item('Q1');
        $this->sync($this->owner, $q1, [$kept->ulid])->assertOk();

        $this->inTenant($this->school, fn () => ReportLibraryEntry::query()->whereIn('id', [$kept->id, $other->id])->update(['archived_at' => now()]));

        $this->sync($this->owner, $q1, [$kept->ulid])->assertOk();
        $this->sync($this->owner, $q1, [$kept->ulid, $other->ulid])->assertUnprocessable();
        $this->assertSame([true], array_column($this->linksOf($q1), 'active'));
    }

    #[Test]
    public function a_colleagues_associations_stay_unless_taken_out_on_purpose(): void
    {
        $mine = $this->learning($this->owner, 'Da titular');
        $theirs = $this->learning($this->colleague, 'Da coadjuvante');
        $q1 = $this->item('Q1');

        $this->sync($this->colleague, $q1, [$theirs->ulid])->assertOk();
        $response = $this->sync($this->owner, $q1, [$mine->ulid])->assertOk();

        // A da colega continua, mostrada pela designação, sem a identidade de uma entrada que a titular não vê.
        $colleagueLink = collect($response->json('links'))->firstWhere('mine', false);
        $this->assertSame('Da coadjuvante', $colleagueLink['label']);
        $this->assertNull($colleagueLink['entry_ulid']);
        $this->assertSame([true, true], array_column($this->linksOf($q1), 'active'));

        $this->sync($this->owner, $q1, [$mine->ulid], [$colleagueLink['ulid']])->assertOk();
        $this->assertSame([false, true], array_column($this->linksOf($q1), 'active'));
    }

    #[Test]
    public function no_more_than_ten_learnings_in_one_question(): void
    {
        $ulids = [];

        foreach (range(1, 11) as $index) {
            $ulids[] = $this->learning($this->owner, "Aprendizagem {$index}")->ulid;
        }

        $this->sync($this->owner, $this->item('Q1'), $ulids)->assertUnprocessable()->assertJsonValidationErrors('entries');
        $this->sync($this->owner, $this->item('Q1'), array_slice($ulids, 0, 10))->assertOk();
    }

    #[Test]
    public function an_observer_a_cancelled_element_another_elements_question_and_a_support_session_do_not_write(): void
    {
        $entry = $this->learning($this->owner, 'Frações equivalentes');
        $observerEntry = $this->learning($this->observer, 'Da observadora');
        $q1 = $this->item('Q1');

        $this->sync($this->observer, $q1, [$observerEntry->ulid])->assertForbidden();

        $this->actingAs($this->owner)->withSession(['organization_id' => $this->school->id, 'impersonator_id' => $this->colleague->id])
            ->putJson("/instruments/{$this->instrument->ulid}/items/{$q1->ulid}/aprendizagens", ['entries' => [$entry->ulid]])
            ->assertForbidden();
        $this->flushSession();

        $other = $this->instrumentIn($this->class);
        $foreignItem = $this->inTenant($this->school, fn () => InstrumentItem::query()->where('instrument_id', $other->id)->firstOrFail());
        $this->actAs($this->owner, $this->school)
            ->putJson("/instruments/{$this->instrument->ulid}/items/{$foreignItem->ulid}/aprendizagens", ['entries' => [$entry->ulid]])
            ->assertNotFound();

        $this->inTenant($this->school, fn () => $this->instrument->forceFill(['status' => InstrumentStatus::Cancelled, 'status_before_cancellation' => 'prepared', 'cancelled_at' => now(), 'cancellation_reason' => 'Engano'])->save());
        $this->sync($this->owner, $q1, [$entry->ulid])->assertForbidden();

        $this->assertSame(0, $this->inTenant($this->school, fn () => LearningLink::query()->count()));
    }

    #[Test]
    public function an_archived_class_refuses_the_association(): void
    {
        $entry = $this->learning($this->owner, 'Frações equivalentes');
        $this->inTenant($this->school, fn () => SchoolClass::query()->whereKey($this->class->id)->update(['archived_at' => now()]));

        $this->sync($this->owner, $this->item('Q1'), [$entry->ulid])->assertForbidden();
        $this->assertSame([], $this->linksOf($this->item('Q1')));
    }

    #[Test]
    public function another_organizations_element_is_not_found(): void
    {
        [$stranger, $strangerOrganization] = $this->personalAccount('Outra Professora');
        $entry = $this->learning($this->owner, 'Frações equivalentes');
        $q1 = $this->item('Q1');

        $this->actAs($stranger, $strangerOrganization)
            ->putJson("/instruments/{$this->instrument->ulid}/items/{$q1->ulid}/aprendizagens", ['entries' => [$entry->ulid]])
            ->assertNotFound();

        $this->assertSame([], $this->linksOf($q1));
    }

    #[Test]
    public function removing_a_question_from_the_element_takes_its_associations_with_it(): void
    {
        $entry = $this->learning($this->owner, 'Frações equivalentes');
        $q2 = $this->item('Q2');
        $this->sync($this->owner, $q2, [$entry->ulid])->assertOk();

        $this->inTenant($this->school, fn () => $q2->delete());

        $this->assertSame(0, $this->inTenant($this->school, fn () => LearningLink::query()->count()));
        $this->assertNotNull($entry->fresh(), 'A aprendizagem fica na biblioteca.');
    }
}
