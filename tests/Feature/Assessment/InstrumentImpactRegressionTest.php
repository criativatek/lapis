<?php

namespace Tests\Feature\Assessment;

use App\Models\AssessmentMomentOrigin;
use App\Models\AuditEvent;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\ItemDomainAllocation;
use App\Models\SchoolClass;
use App\Models\SheetMomentKind;
use App\Models\User;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\ConfirmClassification;
use App\Services\Assessment\Moments\ConsolidateAssessmentMoment;
use App\Services\Assessment\ProposeClassifications;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Support\SessionKey;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * R7 — as sondas da revisão independente da #476 (e3acd560), agora como
 * testes de regressão: «Associar domínios» e a troca de domínios entre duas
 * questões também mostram o impacto e pedem confirmação, por domínio, e a
 * impressão digital cobre os momentos consolidados.
 */
class InstrumentImpactRegressionTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));
        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
    }

    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    private function instrument(): Instrument
    {
        return $this->asTenant(function (): Instrument {
            $instrument = SchoolClass::where('label', '7.º A')->firstOrFail()->instruments()
                ->whereHas('items.domainAllocations')
                ->whereHas('academicPeriod', fn ($period) => $period->whereDate('starts_on', '<=', now()->toDateString()))
                ->whereDate('applied_on', '<=', now()->toDateString())
                ->orderBy('applied_on')
                ->firstOrFail();
            $instrument->update(['status' => InstrumentStatus::InCorrection]);

            return $instrument;
        });
    }

    private function payload(Instrument $instrument): array
    {
        $data = $this->actingAs($this->teacher)->get("/instruments/{$instrument->ulid}/edit")->viewData('page')['props']['instrument'];

        return [
            ...collect($data)->only(['title', 'academic_period_id', 'instrument_type_id', 'applied_on', 'purpose', 'counts_toward_classification', 'total_points', 'allow_bonus', 'groups'])->all(),
            'items' => collect($data['items'])->map(fn (array $item): array => collect($item)->except('has_scores')->all())->all(),
            'submission_intent' => 'prepare',
        ];
    }

    /** O resultado global e por domínio de cada aluno, no período do elemento. */
    private function readings(Instrument $instrument): array
    {
        return $this->asTenant(function () use ($instrument): array {
            $fresh = $instrument->fresh();
            $out = [];

            foreach (app(ClassResultsCalculator::class)->forPeriod($fresh->schoolClass, $fresh->academicPeriod) as $row) {
                $domains = [];

                foreach ($row['outcome']->domains as $domain) {
                    $domains[$domain->domainId] = $domain->normalizedValue === null ? null : number_format((float) $domain->normalizedValue, 1);
                }

                $out[$row['enrollment']->id] = [
                    'overall' => $row['outcome']->normalizedValue === null ? null : number_format((float) $row['outcome']->normalizedValue, 1),
                    'domains' => $domains,
                ];
            }

            return $out;
        });
    }

    /** @return array{overall_changed: int, domain_changed: int} */
    private function diff(array $a, array $b): array
    {
        $overall = 0;
        $domain = 0;

        foreach ($a as $id => $row) {
            $overall += $row['overall'] !== ($b[$id]['overall'] ?? null) ? 1 : 0;
            $domain += $row['domains'] !== ($b[$id]['domains'] ?? null) ? 1 : 0;
        }

        return ['overall_changed' => $overall, 'domain_changed' => $domain];
    }

    private function impactFromSession(): array
    {
        $impact = session(SessionKey::FLASH_DATA)['structureImpact'] ?? null;
        $this->assertIsArray($impact);

        return $impact;
    }

    private function lastAudit(string $event, Instrument $instrument): AuditEvent
    {
        return $this->asTenant(fn () => AuditEvent::query()->where('event', $event)->where('subject_id', $instrument->id)->latest('id')->firstOrFail());
    }

    #[Test]
    public function assigning_domains_on_an_element_in_correction_shows_the_impact_and_applies_only_once_confirmed(): void
    {
        $instrument = $this->instrument();
        $domainId = $this->asTenant(function () use ($instrument): int {
            $domainId = (int) ItemDomainAllocation::query()->whereIn('instrument_item_id', $instrument->items()->pluck('id'))->value('domain_id');
            ItemDomainAllocation::query()->whereIn('instrument_item_id', $instrument->items()->pluck('id'))->delete();

            return $domainId;
        });
        $before = $this->readings($instrument);
        $groups = $this->asTenant(fn () => $instrument->groups()->pluck('ulid')->all());
        $assignment = ['assignments' => array_map(fn ($ulid) => ['group' => $ulid, 'domain_id' => $domainId], $groups)];

        // Sem confirmação: nada é escrito, e o impacto vem para o ecrã.
        $this->actingAs($this->teacher)->from("/instruments/{$instrument->ulid}")
            ->post("/instruments/{$instrument->ulid}/domains", $assignment)
            ->assertSessionHasErrors('impact');
        $impact = $this->impactFromSession();
        $this->assertGreaterThan(0, $impact['affected_enrollment_count']);
        $this->assertSame(['overall_changed' => 0, 'domain_changed' => 0], $this->diff($before, $this->readings($instrument)));
        $this->assertSame(0, $this->asTenant(fn () => ItemDomainAllocation::query()->whereIn('instrument_item_id', $instrument->items()->pluck('id'))->count()));

        // Confirmado: aplica-se, e a auditoria guarda o antes, o depois e os alunos.
        $this->actingAs($this->teacher)->from("/instruments/{$instrument->ulid}")
            ->post("/instruments/{$instrument->ulid}/domains", [...$assignment, 'impact_fingerprint' => $impact['fingerprint']])
            ->assertSessionHasNoErrors();
        $this->assertGreaterThan(0, $this->diff($before, $this->readings($instrument))['overall_changed']);

        $event = $this->lastAudit('instrument.domains_assigned', $instrument);
        $this->assertTrue($event->properties['structure_changed']);
        $this->assertSame($impact['affected_enrollment_count'], $event->properties['affected_enrollment_count']);
        $this->assertNotSame($event->properties['structure_before']['items'], $event->properties['structure_after']['items']);
    }

    #[Test]
    public function swapping_domains_between_two_equal_weight_questions_is_previewed_per_domain(): void
    {
        $instrument = $this->instrument();
        [$a, $b] = $this->asTenant(function () use ($instrument): array {
            $class = $instrument->schoolClass;
            // Só este elemento conta, e os domínios pesam o mesmo.
            $class->instruments()->whereKeyNot($instrument->id)->get()->each->update(['counts_toward_classification' => false]);
            $version = $class->profileVersion;
            $ids = $version->domains()->pluck('domain_id')->all();
            DB::table($version->domains()->getRelated()->getTable())
                ->where('assessment_profile_version_id', $version->id)->update(['weight_percent' => 100 / count($ids)]);
            [$a, $b] = [(int) $ids[0], (int) $ids[1]];
            $items = $instrument->items()->get();
            ItemDomainAllocation::query()->whereIn('instrument_item_id', $items->pluck('id'))->delete();
            $instrument->update(['total_points' => 20, 'allow_bonus' => true]);

            foreach ($items as $index => $item) {
                $item->domainAllocations()->create(['domain_id' => $index % 2 === 0 ? $a : $b, 'allocation_percent' => 100]);
            }

            $keep = $items->take(2);

            foreach ($items->slice(2) as $extra) {
                $extra->scores()->delete();
                $extra->domainAllocations()->delete();
                $extra->delete();
            }

            foreach ($keep as $item) {
                DB::table('student_item_scores')->where('instrument_item_id', $item->id)->whereNotNull('points_earned')->where('points_earned', '>', 10)->update(['points_earned' => 10]);
                $item->update(['points_possible' => 10]);
            }

            DB::table('student_item_scores')->where('instrument_item_id', $keep->values()[0]->id)->whereNotNull('points_earned')->update(['points_earned' => 9]);
            DB::table('student_item_scores')->where('instrument_item_id', $keep->values()[1]->id)->whereNotNull('points_earned')->update(['points_earned' => 4]);

            return [$a, $b];
        });

        $before = $this->readings($instrument);
        $payload = $this->payload($instrument);
        $this->assertCount(2, $payload['items']);
        $payload['items'][0]['domains'] = [['domain_id' => $b, 'allocation_percent' => 100]];
        $payload['items'][1]['domains'] = [['domain_id' => $a, 'allocation_percent' => 100]];

        $this->actingAs($this->teacher)->from("/instruments/{$instrument->ulid}/edit")
            ->put("/instruments/{$instrument->ulid}", $payload)
            ->assertSessionHasErrors('impact');
        $impact = $this->impactFromSession();
        $this->assertSame(['overall_changed' => 0, 'domain_changed' => 0], $this->diff($before, $this->readings($instrument)));

        // O global não muda; mudam os domínios — e é isso que se mostra.
        $domainCells = collect($impact['rows'])->flatMap(fn (array $row): array => $row['cells'])->filter(fn (array $cell): bool => $cell['domain'] !== null);
        $this->assertNotEmpty($domainCells);
        $this->assertGreaterThan(0, $impact['affected_enrollment_count']);

        $this->actingAs($this->teacher)->from("/instruments/{$instrument->ulid}/edit")
            ->put("/instruments/{$instrument->ulid}", [...$payload, 'impact_fingerprint' => $impact['fingerprint']])
            ->assertSessionHasNoErrors();
        $after = $this->diff($before, $this->readings($instrument));
        $this->assertSame(0, $after['overall_changed']);
        $this->assertGreaterThan(0, $after['domain_changed']);
        $this->assertSame($impact['affected_enrollment_count'], $this->lastAudit('instrument.updated', $instrument)->properties['affected_enrollment_count']);
    }

    #[Test]
    public function a_moment_consolidated_between_the_preview_and_the_save_forces_a_new_preview(): void
    {
        $instrument = $this->instrument();
        $payload = $this->payload($instrument);
        $payload['items'][0]['points_possible'] += 1;
        $payload['items'][1]['points_possible'] -= 1;

        $this->actingAs($this->teacher)->from("/instruments/{$instrument->ulid}/edit")
            ->put("/instruments/{$instrument->ulid}", $payload)->assertSessionHasErrors('impact');
        $shown = $this->impactFromSession();
        $this->assertSame([], $shown['moments']);

        $this->asTenant(fn () => app(ConsolidateAssessmentMoment::class)->captureAndConsolidate(
            $instrument->schoolClass,
            $instrument->academicPeriod,
            ClassificationScope::Period,
            'Intercalar',
            Carbon::parse('2026-12-15'),
            $this->teacher,
            SheetMomentKind::Interim,
            AssessmentMomentOrigin::EvaluationSheet,
        ));

        $this->actingAs($this->teacher)->from("/instruments/{$instrument->ulid}/edit")
            ->put("/instruments/{$instrument->ulid}", [...$payload, 'impact_fingerprint' => $shown['fingerprint']])
            ->assertSessionHasErrors('impact');
        $renewed = $this->impactFromSession();
        $this->assertTrue($renewed['changed_since_shown']);
        $this->assertStringContainsString('mudaram desde', $renewed['notice']);
        $this->assertNotEmpty($renewed['moments']);
        $this->assertNotSame($shown['fingerprint'], $renewed['fingerprint']);
    }

    #[Test]
    public function one_preview_stays_within_a_bounded_number_of_queries(): void
    {
        $instrument = $this->instrument();
        $payload = $this->payload($instrument);
        $payload['items'][0]['points_possible'] += 1;
        $payload['items'][1]['points_possible'] -= 1;

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->teacher)->from("/instruments/{$instrument->ulid}/edit")
            ->put("/instruments/{$instrument->ulid}", $payload)->assertSessionHasErrors('impact');
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $impact = $this->impactFromSession();
        $this->assertGreaterThan(0, $impact['changed_result_count']);
        // Constante pela turma (não por aluno): a sonda mediu à volta de 200.
        $this->assertLessThan(600, $queries);
    }

    /** Uma vez, na primeira leitura do elemento no próximo pedido: outro separador muda-lhe o estado. */
    private function changeStatusRightAfterBinding(Instrument $instrument, InstrumentStatus $status): void
    {
        $done = false;

        Instrument::retrieved(function (Instrument $retrieved) use ($instrument, $status, &$done): void {
            if ($done || $retrieved->getKey() !== $instrument->getKey()) {
                return;
            }

            $done = true;
            DB::table('instruments')->where('id', $instrument->id)->update(['status' => $status->value]);
        });
    }

    #[Test]
    public function a_correction_completed_between_binding_and_lock_is_not_undone_by_a_title_edit(): void
    {
        $instrument = $this->instrument();
        $payload = $this->payload($instrument);
        $payload['title'] = 'Só o título muda';

        // N1: o pedido leu «em correção»; «Concluir» entra antes do bloqueio.
        $this->changeStatusRightAfterBinding($instrument, InstrumentStatus::Completed);

        $this->actingAs($this->teacher)->from("/instruments/{$instrument->ulid}/edit")
            ->put("/instruments/{$instrument->ulid}", $payload)->assertSessionHasNoErrors();

        $fresh = $this->asTenant(fn () => $instrument->fresh());
        $this->assertSame('Só o título muda', $fresh->title);
        $this->assertSame(InstrumentStatus::Completed, $fresh->status, 'Uma conclusão feita entretanto não se desfaz.');
    }

    #[Test]
    public function an_element_cancelled_between_binding_and_lock_refuses_the_edit_and_the_assignment(): void
    {
        $instrument = $this->instrument();
        $payload = $this->payload($instrument);
        $payload['title'] = 'Não deve ficar';

        $this->changeStatusRightAfterBinding($instrument, InstrumentStatus::Cancelled);
        $this->actingAs($this->teacher)->from("/instruments/{$instrument->ulid}/edit")
            ->put("/instruments/{$instrument->ulid}", $payload)->assertSessionHasErrors('items');
        $this->assertStringContainsString('anulado', session('errors')->first('items'));
        $this->assertNotSame('Não deve ficar', $this->asTenant(fn () => $instrument->fresh()->title));

        // O mesmo em «Associar domínios»: relido sob o bloqueio.
        $this->asTenant(function () use ($instrument): void {
            DB::table('instruments')->where('id', $instrument->id)->update(['status' => InstrumentStatus::InCorrection->value]);
            ItemDomainAllocation::query()->whereIn('instrument_item_id', $instrument->items()->pluck('id'))->delete();
        });
        [$groups, $domainId] = $this->asTenant(fn (): array => [
            $instrument->groups()->pluck('ulid')->all(),
            (int) $instrument->schoolClass->profileVersion->domains()->value('domain_id'),
        ]);
        $this->changeStatusRightAfterBinding($instrument, InstrumentStatus::Cancelled);
        $this->actingAs($this->teacher)->from("/instruments/{$instrument->ulid}")
            ->post("/instruments/{$instrument->ulid}/domains", ['assignments' => array_map(fn ($ulid) => ['group' => $ulid, 'domain_id' => $domainId], $groups)])
            ->assertSessionHasErrors('assignments');
        $this->assertStringContainsString('anulado', session('errors')->first('assignments'));
        $this->assertSame(0, $this->asTenant(fn () => ItemDomainAllocation::query()->whereIn('instrument_item_id', $instrument->items()->pluck('id'))->count()));
    }

    #[Test]
    public function a_decision_confirmed_between_the_preview_and_the_save_forces_a_new_preview(): void
    {
        $instrument = $this->instrument();
        $payload = $this->payload($instrument);
        $payload['items'][0]['points_possible'] += 1;
        $payload['items'][1]['points_possible'] -= 1;

        $this->actingAs($this->teacher)->from("/instruments/{$instrument->ulid}/edit")
            ->put("/instruments/{$instrument->ulid}", $payload)->assertSessionHasErrors('impact');
        $shown = $this->impactFromSession();

        $this->asTenant(function () use ($instrument): void {
            $fresh = $instrument->fresh();
            app(ProposeClassifications::class)->forPeriod($fresh->schoolClass, $fresh->academicPeriod);
            $classification = Classification::query()
                ->whereIn('enrollment_id', $fresh->schoolClass->enrollments()->select('id'))
                ->where('academic_period_id', $fresh->academic_period_id)
                ->where('scope', ClassificationScope::Period)
                ->whereNotNull('proposed_value')
                ->firstOrFail();
            app(ConfirmClassification::class)->confirm($classification, $this->teacher, $classification->proposed_scale_level_id, $classification->proposed_value);
        });

        $this->actingAs($this->teacher)->from("/instruments/{$instrument->ulid}/edit")
            ->put("/instruments/{$instrument->ulid}", [...$payload, 'impact_fingerprint' => $shown['fingerprint']])
            ->assertSessionHasErrors('impact');
        $renewed = $this->impactFromSession();
        $this->assertTrue($renewed['changed_since_shown']);
        $this->assertNotSame($shown['fingerprint'], $renewed['fingerprint']);
    }
}
