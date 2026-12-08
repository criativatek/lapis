<?php

namespace Tests\Feature\Assessment\Moments;

use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentStatus;
use App\Models\AuditEvent;
use App\Models\EvaluationSheetExport;
use App\Models\InterimAssessment;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\Moments\AssessmentMomentBasis;
use App\Services\Assessment\Moments\PresentAssessmentMoment;
use App\Support\Hashing\CanonicalPayload;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Conclusão da E08 — quem retifica, anular em vez de eliminar, e o que mudou nos
 * critérios de uma retificação (issue #199, pontos 1, 2 e 6).
 *
 * O relógio fixa-se ANTES de qualquer dado.
 */
class AssessmentMomentAnnulmentTest extends TestCase
{
    use RefreshDatabase;

    protected User $teacher;

    protected User $colleague;

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio ANTES de qualquer dado: os dados nascem na data do teste,
        // seja qual for o dia em que a suite corre.
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test', 'name' => 'Ana Martins']);
        $this->colleague = User::factory()->create(['email' => 'rui.pinto@lapis.test', 'name' => 'Rui Pinto']);
        $this->seed(DemoDataSeeder::class);
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    /** @return array{SchoolClass, AcademicPeriod} */
    private function context(): array
    {
        return $this->asTenant(function (): array {
            $schoolClass = SchoolClass::where('label', '7.º A')->firstOrFail();

            return [$schoolClass, $schoolClass->academicYear->periods()->where('sequence', 1)->firstOrFail()];
        });
    }

    /** Um colega da organização: com a turma atribuída ou só membro dela. */
    private function colleagueIn(bool $teaches): void
    {
        $organization = $this->teacher->personalOrganization();
        $organization->members()->attach($this->colleague, ['joined_at' => now()]);

        if ($teaches) {
            [$class] = $this->context();
            $this->asTenant(fn () => $class->teachers()->attach($this->colleague, ['role' => 'co_teacher']));
        }
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession(['organization_id' => $this->teacher->personalOrganization()->id]);
    }

    private function saveSheet(): void
    {
        [$class, $period] = $this->context();

        $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/pauta-avaliacao/{$period->ulid}/guardar", [
            'moment_label' => app(CaptureEvaluationSheet::class)->suggestedLabel($period),
            'effective_at' => $period->starts_on->copy()->addDays(30)->toDateString(),
            'scope' => 'period',
        ])->assertRedirect();
    }

    private function saveInterim(): void
    {
        [$class, $period] = $this->context();

        $this->actingAs($this->teacher)->post("/classes/{$class->ulid}/avaliacoes-intercalares", [
            'academic_period_id' => $period->id,
            'reference_date' => '2026-11-15',
            'name' => 'Intercalar de novembro',
        ])->assertRedirect();
    }

    private function moment(): AssessmentMoment
    {
        return $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->orderByDesc('id')->firstOrFail());
    }

    private function correctAScore(int $points = 1): void
    {
        $this->asTenant(fn (): int => StudentItemScore::query()
            ->where('result_state', 'assessed')->orderBy('id')->firstOrFail()->update(['points_earned' => $points]));
    }

    private function rectify(AssessmentMoment $moment, ?User $as = null, string $reason = 'Corrigi uma nota lançada por engano.'): TestResponse
    {
        [$class] = $this->context();

        return $this->as($as ?? $this->teacher)->post("/classes/{$class->ulid}/momentos/{$moment->ulid}/retificar", ['reason' => $reason]);
    }

    private function annul(AssessmentMoment $moment, ?User $as = null, string $reason = 'Guardado por engano, não vale como momento.'): TestResponse
    {
        [$class] = $this->context();

        return $this->as($as ?? $this->teacher)->post("/classes/{$class->ulid}/momentos/{$moment->ulid}/anular", ['reason' => $reason]);
    }

    /** @return array<string, mixed> */
    private function historyProps(?User $as = null): array
    {
        [$class] = $this->context();
        $response = $this->as($as ?? $this->teacher)->get("/classes/{$class->ulid}/pauta-avaliacao/historico");
        $response->assertOk();

        return $response->viewData('page')['props'];
    }

    // ------------------------------------------------------- 1. quem retifica

    #[Test]
    public function a_second_teacher_of_the_class_rectifies_and_the_original_author_is_kept(): void
    {
        $this->colleagueIn(teaches: true);
        $this->saveSheet();
        $first = $this->moment();
        $this->correctAScore();

        $this->rectify($first, $this->colleague, 'Corrigi uma nota lançada pela colega.')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('inertia.flash_data', fn ($flash) => $flash['toast']['type'] === 'success'
                && str_contains($flash['toast']['message'], 'Momento retificado'))
            ->assertRedirect();

        $this->asTenant(function () use ($first): void {
            $one = AssessmentMoment::query()->findOrFail($first->id);
            $two = AssessmentMoment::query()->where('rectifies_id', $first->id)->firstOrFail();

            $this->assertSame($this->teacher->id, $one->confirmed_by);
            $this->assertSame(AssessmentMomentStatus::Superseded, $one->status);
            $this->assertSame($this->colleague->id, $two->confirmed_by);
            $this->assertSame('Corrigi uma nota lançada pela colega.', $two->rectification_reason);
        });

        $event = AuditEvent::query()->where('event', 'assessment_moment.rectified')->firstOrFail();
        $this->assertSame($this->colleague->id, (int) $event->causer_id);
        $this->assertStringNotContainsString('colega', json_encode([$event->properties, $event->summary], JSON_UNESCAPED_UNICODE));

        // A interface diz as duas coisas: o autor original e quem retificou.
        $versions = $this->historyProps($this->colleague)['moments'][0]['versions'];
        $this->assertSame(2, $versions[0]['version']);
        $this->assertSame('Ana Martins', $versions[0]['original_author']);
        $this->assertSame('Rui Pinto', $versions[0]['rectified_by']);
        $this->assertNotNull($versions[0]['rectified_at']);
        $this->assertSame('Ana Martins', $versions[1]['original_author']);
        $this->assertNull($versions[1]['rectified_by']);
        $this->assertNull($versions[1]['rectified_at']);
    }

    #[Test]
    public function a_member_who_does_not_teach_the_class_can_neither_rectify_nor_annul(): void
    {
        $this->colleagueIn(teaches: false);
        $this->saveSheet();
        $moment = $this->moment();
        $this->correctAScore();

        $this->rectify($moment, $this->colleague, 'Tentativa de quem não leciona.')->assertForbidden();
        $this->annul($moment, $this->colleague, 'Tentativa de quem não leciona.')->assertForbidden();

        $this->asTenant(function (): void {
            $this->assertSame(1, AssessmentMoment::query()->count());
            $this->assertSame(AssessmentMomentStatus::Valid, AssessmentMoment::query()->firstOrFail()->status);
        });
        $this->assertSame(0, AuditEvent::query()->whereIn('event', ['assessment_moment.rectified', 'assessment_moment.annulled'])->count());
    }

    #[Test]
    public function the_ability_is_the_single_door_and_it_excludes_observers(): void
    {
        $this->colleagueIn(teaches: true);
        [$class] = $this->context();

        $this->assertTrue($this->teacher->can('manageAssessmentMoments', $class));
        $this->assertTrue($this->colleague->can('manageAssessmentMoments', $class));
        $this->assertFalse(User::factory()->create()->can('manageAssessmentMoments', $class));

        // Um observador consulta e compara, mas não consolida, retifica nem
        // anula (0.214.1); a regra fina de «autorização de avaliação» é da E09.
        $observer = User::factory()->create();
        $this->asTenant(fn () => $class->teachers()->attach($observer, ['role' => 'observer']));
        $this->assertFalse($observer->can('manageAssessmentMoments', $class));
        // Consulta a turma, mas já não a altera (product-direction §9.1).
        $this->assertFalse($observer->can('update', $class));
        $this->assertTrue($observer->can('view', $class));
    }

    // ------------------------------------------------------------- 2. anular

    #[Test]
    public function annulling_marks_the_valid_version_and_deletes_nothing(): void
    {
        $this->saveSheet();
        $moment = $this->moment();
        $hashes = $this->asTenant(fn () => EvaluationSheetExport::query()->orderBy('id')->pluck('payload_hash', 'id')->all());

        $this->travelTo(Carbon::parse('2026-12-16 11:30:00'));
        $this->annul($moment)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('inertia.flash_data', fn ($flash) => $flash['toast']['type'] === 'success'
                && str_contains($flash['toast']['message'], 'Momento anulado'))
            ->assertRedirect();

        $this->asTenant(function () use ($moment, $hashes): void {
            $fresh = AssessmentMoment::query()->findOrFail($moment->id);

            $this->assertSame(AssessmentMomentStatus::Annulled, $fresh->status);
            $this->assertSame('annulled', $fresh->status->value);
            $this->assertSame($this->teacher->id, $fresh->annulled_by);
            $this->assertSame('2026-12-16 11:30:00', $fresh->annulled_at->format('Y-m-d H:i:s'));
            $this->assertSame('Guardado por engano, não vale como momento.', $fresh->annulment_reason);
            $this->assertNull($fresh->superseded_at);

            // Nada se apaga: o momento e o conteúdo congelado continuam lá, íntegros.
            $this->assertSame(1, AssessmentMoment::query()->count());
            $this->assertSame($hashes, EvaluationSheetExport::query()->orderBy('id')->pluck('payload_hash', 'id')->all());
            $this->assertTrue(EvaluationSheetExport::query()->get()->every(fn (EvaluationSheetExport $sheet): bool => $sheet->isIntact()));
        });
    }

    #[Test]
    public function annulling_audits_ids_and_never_the_reason(): void
    {
        $this->saveSheet();
        $moment = $this->moment();

        $this->annul($moment, reason: 'Motivo confidencial da anulação.')->assertSessionHasNoErrors();

        $event = AuditEvent::query()->where('event', 'assessment_moment.annulled')->firstOrFail();
        $this->assertSame($moment->id, (int) $event->subject_id);
        $this->assertSame(1, $event->properties['version']);
        $this->assertSame($this->teacher->id, (int) $event->causer_id);

        $dump = json_encode([$event->properties, $event->summary], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('confidencial', $dump);
    }

    #[Test]
    public function the_reason_is_required_and_between_ten_and_a_thousand_characters(): void
    {
        $this->saveSheet();
        $moment = $this->moment();

        $this->annul($moment, reason: '')->assertSessionHasErrors('reason');
        $this->annul($moment, reason: 'curto')->assertSessionHasErrors('reason');
        $this->annul($moment, reason: str_repeat('a', 1001))->assertSessionHasErrors('reason');

        $this->assertSame(AssessmentMomentStatus::Valid, $this->moment()->status);
        $this->assertSame(0, AuditEvent::query()->where('event', 'assessment_moment.annulled')->count());

        $this->annul($moment, reason: str_repeat('a', 1000))->assertSessionHasNoErrors();
        $this->assertSame(AssessmentMomentStatus::Annulled, $this->moment()->status);
    }

    #[Test]
    public function an_annulled_moment_cannot_be_rectified_or_annulled_again(): void
    {
        $this->saveSheet();
        $moment = $this->moment();
        $this->annul($moment)->assertSessionHasNoErrors();
        $this->correctAScore();

        $this->rectify($moment)->assertSessionHasErrors('reason');
        $this->assertStringContainsString('anulado', session('errors')->first('reason'));
        $this->annul($moment, reason: 'Anular de novo, sem efeito.')->assertSessionHasErrors('reason');

        $this->asTenant(function (): void {
            $this->assertSame(1, AssessmentMoment::query()->count());
            $this->assertSame(AssessmentMomentStatus::Annulled, AssessmentMoment::query()->firstOrFail()->status);
        });
        $this->assertSame(1, AuditEvent::query()->where('event', 'assessment_moment.annulled')->count());
    }

    #[Test]
    public function a_superseded_version_cannot_be_annulled_only_the_valid_one(): void
    {
        $this->saveSheet();
        $first = $this->moment();
        $this->correctAScore();
        $this->rectify($first)->assertSessionHasNoErrors();

        $this->annul($first)->assertSessionHasErrors('reason');

        $this->asTenant(function () use ($first): void {
            $this->assertSame(AssessmentMomentStatus::Superseded, AssessmentMoment::query()->findOrFail($first->id)->status);
            $this->assertSame(1, AssessmentMoment::query()->where('status', 'valid')->count());
        });

        // A válida anula-se, e a cadeia fica sem versão válida mas com as duas preservadas.
        $this->annul($this->moment())->assertSessionHasNoErrors();
        $this->asTenant(function (): void {
            $this->assertSame(0, AssessmentMoment::query()->where('status', 'valid')->count());
            $this->assertSame(1, AssessmentMoment::query()->where('status', 'annulled')->count());
            $this->assertSame(1, AssessmentMoment::query()->where('status', 'superseded')->count());
        });
    }

    #[Test]
    public function annulling_through_another_class_or_organization_is_refused(): void
    {
        $this->saveSheet();
        $moment = $this->moment();

        $otherClass = $this->asTenant(function (): SchoolClass {
            $original = SchoolClass::where('label', '7.º A')->firstOrFail();
            $class = SchoolClass::create([
                'academic_year_id' => $original->academic_year_id,
                'subject_id' => $original->subject_id,
                'grade_level' => $original->grade_level,
                'label' => '7.º B',
                'status' => 'preparation',
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            return $class;
        });

        $this->actingAs($this->teacher)
            ->post("/classes/{$otherClass->ulid}/momentos/{$moment->ulid}/anular", ['reason' => 'Pela turma errada, de propósito.'])
            ->assertNotFound();

        $this->annul($moment, User::factory()->create(), 'Tentativa de uma pessoa de fora.')->assertNotFound();

        $this->assertSame(AssessmentMomentStatus::Valid, $this->moment()->status);
    }

    #[Test]
    public function the_model_allows_valid_to_annulled_only_with_exactly_the_annulment_columns(): void
    {
        $this->saveSheet();
        $id = $this->moment()->id;
        $fresh = fn (): AssessmentMoment => $this->asTenant(fn (): AssessmentMoment => AssessmentMoment::query()->findOrFail($id));

        // Faltam colunas, ou há colunas a mais: recusa.
        foreach ([
            ['status' => AssessmentMomentStatus::Annulled],
            ['status' => AssessmentMomentStatus::Annulled, 'annulled_at' => now(), 'annulment_reason' => 'Sem quem anulou.'],
            ['status' => AssessmentMomentStatus::Annulled, 'annulled_at' => now(), 'annulled_by' => $this->teacher->id, 'annulment_reason' => 'Com data de substituição.', 'superseded_at' => now()],
        ] as $attempt) {
            try {
                $fresh()->forceFill($attempt)->save();
                $this->fail('Devia lançar.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        $fresh()->forceFill([
            'status' => AssessmentMomentStatus::Annulled,
            'annulled_at' => now(),
            'annulled_by' => $this->teacher->id,
            'annulment_reason' => 'Anulado como o serviço o faz.',
        ])->save();

        // Anulado é terminal; e o conteúdo continua imutável.
        foreach ([
            ['status' => AssessmentMomentStatus::Valid, 'annulled_at' => null, 'annulled_by' => null, 'annulment_reason' => null],
            ['status' => AssessmentMomentStatus::Superseded, 'superseded_at' => now()],
            ['label' => 'Outro título'],
        ] as $attempt) {
            try {
                $fresh()->forceFill($attempt)->save();
                $this->fail('Devia lançar.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function a_superseded_moment_cannot_become_annulled_in_the_model(): void
    {
        $this->saveSheet();
        $first = $this->moment();
        $this->correctAScore();
        $this->rectify($first)->assertSessionHasNoErrors();

        $this->expectException(LogicException::class);
        $this->asTenant(fn () => AssessmentMoment::query()->findOrFail($first->id)->forceFill([
            'status' => AssessmentMomentStatus::Annulled,
            'annulled_at' => now(),
            'annulled_by' => $this->teacher->id,
            'annulment_reason' => 'Substituído não se anula.',
        ])->save());
    }

    // ------------------------------------------------- o que deixa de contar

    #[Test]
    public function an_annulled_moment_no_longer_counts_as_consolidated_and_comes_back_to_be_consolidated(): void
    {
        $this->saveInterim();
        $moment = $this->moment();
        [, $period] = $this->context();

        $state = fn (): array => collect($this->historyProps()['formalMoments'])->firstWhere('key', 'interim:'.$period->ulid);

        $this->assertSame('consolidated', $state()['state']);
        $this->assertSame($moment->ulid, $state()['moment_ulid']);

        $this->annul($moment)->assertSessionHasNoErrors();

        $this->assertSame('to_consolidate', $state()['state']);
        $this->assertNull($state()['moment_ulid']);
        $this->assertNotNull($state()['href']);
    }

    #[Test]
    public function the_in_force_readings_leave_out_annulled_content_but_it_stays_openable(): void
    {
        $this->saveSheet();
        $sheet = $this->moment();
        $this->annul($sheet)->assertSessionHasNoErrors();

        $this->saveInterim();
        $interim = $this->moment();

        $this->asTenant(function () use ($sheet, $interim): void {
            $this->assertContains($interim->interim_assessment_id, InterimAssessment::query()->inForce()->pluck('id')->all());
            $this->assertNotContains($sheet->period_sheet_id, EvaluationSheetExport::query()->inForce()->pluck('id')->all());
            $this->assertNotContains($sheet->accumulated_sheet_id, EvaluationSheetExport::query()->inForce()->pluck('id')->all());
        });

        $this->annul($interim)->assertSessionHasNoErrors();

        $this->asTenant(function () use ($interim): void {
            $this->assertNotContains($interim->interim_assessment_id, InterimAssessment::query()->inForce()->pluck('id')->all());
        });

        // Continua consultável: a fotografia abre-se e diz que o momento foi anulado.
        [$class] = $this->context();
        $ulid = $this->asTenant(fn (): string => InterimAssessment::query()->findOrFail($interim->interim_assessment_id)->ulid);
        $page = $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/avaliacoes-intercalares/{$ulid}");
        $page->assertOk();
        $banner = $page->viewData('page')['props']['moment'];
        $this->assertSame('annulled', $banner['status']);
        $this->assertTrue($banner['is_annulled']);
        $this->assertFalse($banner['is_valid']);
        $this->assertSame('Guardado por engano, não vale como momento.', $banner['annulment_reason']);
        $this->assertSame('Ana Martins', $banner['annulled_by']);
        $this->assertNull($banner['valid_version']);

        // E a comparação, que é uma leitura analítica, já não a oferece.
        $this->actingAs($this->teacher)->get("/classes/{$class->ulid}/avaliacoes-intercalares/{$ulid}/comparar")->assertNotFound();
    }

    #[Test]
    public function the_history_keeps_an_annulled_chain_with_every_version_and_says_so(): void
    {
        $this->saveSheet();
        $first = $this->moment();
        $this->correctAScore();
        $this->rectify($first)->assertSessionHasNoErrors();
        $this->annul($this->moment())->assertSessionHasNoErrors();

        $props = $this->historyProps();

        $this->assertCount(1, $props['moments']);
        $versions = $props['moments'][0]['versions'];
        $this->assertSame([2, 1], array_column($versions, 'version'));
        $this->assertSame(['annulled', 'superseded'], array_column($versions, 'status'));
        $this->assertTrue($versions[0]['is_annulled']);
        $this->assertFalse($versions[0]['is_valid']);
        $this->assertSame('Ana Martins', $versions[0]['annulled_by']);
        $this->assertCount(2, $versions[0]['readings']);
        $this->assertCount(2, $versions[1]['readings']);

        // Nem as pautas das versões soltas aparecem como entradas: tudo dentro do momento.
        $this->assertSame([], $props['entries']);

        // A faixa de uma pauta da versão substituída diz que a cadeia foi anulada.
        $sheet = $this->asTenant(fn (): EvaluationSheetExport => AssessmentMoment::query()->findOrFail($first->id)->periodSheet);
        $banner = $this->asTenant(fn (): ?array => app(PresentAssessmentMoment::class)->bannerForSheet($sheet));
        $this->assertSame('superseded', $banner['status']);
        $this->assertNull($banner['valid_version']);
        $this->assertSame(2, $banner['chain_annulment']['version']);
    }

    // ---------------------------------------- eliminar a intercalar já não existe

    #[Test]
    public function an_interim_with_a_moment_is_refused_in_any_state_and_points_to_annul(): void
    {
        $this->saveInterim();
        $moment = $this->moment();
        [$class] = $this->context();
        $ulid = $this->asTenant(fn (): string => InterimAssessment::query()->findOrFail($moment->interim_assessment_id)->ulid);

        $attempt = fn (): TestResponse => $this->actingAs($this->teacher)->delete("/classes/{$class->ulid}/avaliacoes-intercalares/{$ulid}");

        $attempt()->assertSessionHasErrors('delete');
        $this->assertStringContainsString('anule', mb_strtolower(session('errors')->first('delete')));

        $this->annul($moment)->assertSessionHasNoErrors();
        $attempt()->assertSessionHasErrors('delete');

        $this->asTenant(function (): void {
            $this->assertSame(1, InterimAssessment::query()->count());
            $this->assertSame(1, AssessmentMoment::query()->count());
        });
        $this->assertSame(0, AuditEvent::query()->where('event', 'interim_assessment.deleted')->count());
    }

    // ------------------------------------------- 6. critérios de uma retificação

    #[Test]
    public function a_basis_v2_says_nothing_changed_in_the_criteria_of_a_plain_rectification(): void
    {
        $this->saveSheet();
        $first = $this->moment();
        $this->correctAScore();
        $this->rectify($first)->assertSessionHasNoErrors();
        $second = $this->moment();

        $this->assertSame(2, AssessmentMomentBasis::CURRENT_VERSION);
        $this->assertSame(2, $second->basis['version']);
        $this->assertArrayNotHasKey('rectification', $first->basis, 'A versão original não se toca.');
        $this->assertSame($first->basis_hash, $first->fresh()->basis_hash);
        $this->assertSame($first->basis_hash, $second->basis['rectification']['previous_basis_hash']);
        $this->assertSame([], $second->basis['rectification']['changed']);
        // O bloco entra no hash.
        $this->assertSame(CanonicalPayload::hash($second->basis), $second->basis_hash);

        $versions = $this->historyProps()['moments'][0]['versions'];
        $this->assertSame([], $versions[0]['criteria_changes']);
        $this->assertTrue($versions[0]['criteria_comparable']);
        $this->assertNull($versions[1]['criteria_comparable']);
    }

    #[Test]
    public function a_rectification_after_the_profile_changed_names_each_factor_and_is_not_comparable(): void
    {
        $this->saveSheet();
        $first = $this->moment();

        DB::table('assessment_profile_versions')->where('id', $first->assessment_profile_version_id)->update([
            'rounding_mode' => $first->basis['profile']['rounding_mode'] === 'half_even' ? 'half_up' : 'half_even',
            'absence_mode' => $first->basis['profile']['absence_mode'] === 'exclude_all' ? 'count_as_zero' : 'exclude_all',
        ]);
        $this->correctAScore();

        $this->rectify($first)->assertSessionHasNoErrors();
        $second = $this->moment();

        $changed = $second->basis['rectification']['changed'];
        $this->assertContains('rounding', $changed);
        $this->assertContains('absences', $changed);
        $this->assertNotContains('profile_version', $changed);
        $this->assertNotContains('previous_basis_unrecorded', $changed);

        $version = $this->historyProps()['moments'][0]['versions'][0];
        $this->assertFalse($version['criteria_comparable']);
        $labels = array_column($version['criteria_changes'], 'label');
        $this->assertContains('arredondamento', $labels);
        $this->assertContains('tratamento de ausências', $labels);
        $this->assertSame($changed, array_column($version['criteria_changes'], 'code'));
    }

    #[Test]
    public function a_changed_weight_or_domain_in_the_frozen_readings_is_named(): void
    {
        $this->saveSheet();
        $first = $this->moment();
        $this->correctAScore();

        $row = DB::table('profile_version_domains')->where('assessment_profile_version_id', $first->assessment_profile_version_id)->orderBy('id')->first();
        $this->assertNotNull($row);
        DB::table('profile_version_domains')->where('id', $row->id)->update(['weight_percent' => (float) $row->weight_percent + 5]);

        $this->rectify($first)->assertSessionHasNoErrors();
        $second = $this->moment();
        $this->assertContains('domain_weights', $second->basis['rectification']['changed']);
        $this->assertNotContains('domains', $second->basis['rectification']['changed']);

        // Um domínio a menos na leitura seguinte.
        DB::table('profile_version_domains')->where('id', $row->id)->delete();
        $this->correctAScore(2);
        $this->rectify($second)->assertSessionHasNoErrors();
        $this->assertContains('domains', $this->moment()->basis['rectification']['changed']);
    }

    #[Test]
    public function a_previous_basis_without_a_profile_is_reported_as_unrecorded_and_a_v1_basis_still_reads(): void
    {
        $this->saveSheet();
        $first = $this->moment();

        // Uma versão anterior sem perfil na base e sem bloco de retificação (forma v1).
        $basis = $first->basis;
        $basis['version'] = 1;
        $basis['profile'] = null;
        DB::table('assessment_moments')->where('id', $first->id)->update([
            'basis' => json_encode($basis),
            'basis_hash' => CanonicalPayload::hash($basis),
        ]);

        // Lê-se sem erro, sem inventar comparabilidade.
        $versions = $this->historyProps()['moments'][0]['versions'];
        $this->assertNull($versions[0]['criteria_comparable']);
        $this->assertSame([], $versions[0]['criteria_changes']);

        $this->correctAScore();
        $this->rectify($first->fresh())->assertSessionHasNoErrors();

        $this->assertSame(['previous_basis_unrecorded'], $this->moment()->basis['rectification']['changed']);
        $version = $this->historyProps()['moments'][0]['versions'][0];
        $this->assertFalse($version['criteria_comparable']);
        $this->assertSame('fundamentação anterior não registada', $version['criteria_changes'][0]['label']);
    }

    #[Test]
    public function an_interim_rectification_compares_only_what_the_photograph_records(): void
    {
        $this->saveInterim();
        $first = $this->moment();
        DB::table('assessment_profile_versions')->where('id', $first->assessment_profile_version_id)->update([
            'rounding_mode' => $first->basis['profile']['rounding_mode'] === 'half_even' ? 'half_up' : 'half_even',
        ]);
        $this->correctAScore();

        $this->rectify($first)->assertSessionHasNoErrors();
        $changed = $this->moment()->basis['rectification']['changed'];

        $this->assertContains('rounding', $changed);
        // A fotografia não traz pesos de domínios: nunca se inventa essa comparação.
        $this->assertNotContains('domain_weights', $changed);
    }
}
