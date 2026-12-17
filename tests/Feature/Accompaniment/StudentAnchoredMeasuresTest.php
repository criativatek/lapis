<?php

namespace Tests\Feature\Accompaniment;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\EvaluationAdaptationCode;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionReview;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SupportMeasureCode;
use App\Models\User;
use App\Services\Accompaniment\AccompanimentOverview;
use App\Services\Interventions\AnchoredMeasuresForClass;
use App\Services\Interventions\AssessmentAdaptations;
use App\Support\Accompaniment\StudentReadingTable;
use App\Support\Interventions\ActiveSupportMeasures;
use App\Support\Interventions\LegalFrameworkResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * Medidas independentes da turma (E13, incremento F): a medida ancorada no aluno,
 * num acompanhamento — quem a escreve, quem a lê (StudentReadingTable), a turma
 * que a lê só para leitura, o aviso das adaptações, a história e a continuação, o
 * enquadramento legal pela data de início, a auditoria sem texto e o encerramento.
 */
class StudentAnchoredMeasuresTest extends TestCase
{
    use BuildsAccompanimentFixtures, RefreshDatabase;

    private const MOTIVE = 'MOTIVO-DA-MEDIDA-DO-ACOMPANHAMENTO';

    private const DESCRIPTION = 'DESCRICAO-DA-MEDIDA-DO-ACOMPANHAMENTO';

    private const OBJECTIVE = 'OBJETIVO-DA-MEDIDA-DO-ACOMPANHAMENTO';

    private const GUIDANCE = 'ENUNCIADOS-CURTOS-UM-DE-CADA-VEZ';

    private const NOTE = 'NOTA-DA-REVISAO-DO-ACOMPANHAMENTO';

    private User $head;

    private User $special;

    private User $teacher;

    private User $observer;

    private User $member;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Accompaniment $accompaniment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->special = $this->plainUser('Docente de Apoio Fictícia');
        $this->teacher = $this->plainUser('Professor da Turma Fictício');
        $this->observer = $this->plainUser('Observadora Fictícia');
        $this->member = $this->plainUser('Colega Sem Relação');
        $this->school = $this->institution($this->head, [$this->special, $this->teacher, $this->observer, $this->member]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->teacher->id => 'owner', $this->observer->id => 'observer']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluna Fictícia', number: 3);
        $this->accompaniment = $this->accompany($this->school, $this->student, $this->special, $this->head);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function anchored(array $attributes = [], ?Accompaniment $anchor = null, ?User $author = null): Intervention
    {
        $anchor ??= $this->accompaniment;

        return $this->inTenant($this->school, function () use ($attributes, $anchor, $author): Intervention {
            $intervention = new Intervention;
            $intervention->forceFill($attributes + [
                'class_id' => null,
                'student_id' => $anchor->student_id,
                'accompaniment_id' => $anchor->id,
                'target_type' => InterventionTargetType::Student,
                'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => InterventionType::Other,
                'title' => 'Medida',
                'motive_label' => self::MOTIVE,
                'description' => self::DESCRIPTION,
                'objective' => self::OBJECTIVE,
                'class_guidance' => self::GUIDANCE,
                'strategy_label' => 'Leitura orientada',
                'application_context' => 'Em todas as disciplinas',
                'description_source' => InterventionDescriptionSource::Manual,
                'status' => InterventionStatus::InProgress,
                'started_on' => '2026-09-20',
                'available_for_reports' => false,
                'include_in_report' => false,
                'created_by' => ($author ?? $this->special)->id,
            ])->save();

            return $intervention;
        });
    }

    private function adaptation(): Intervention
    {
        return $this->anchored(['intervention_type' => InterventionType::ExtraTime, 'evaluation_adaptation_code' => EvaluationAdaptationCode::ExtraTime]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'intervention_types' => [InterventionType::Other->value],
            'description' => self::DESCRIPTION,
            'motive_label' => self::MOTIVE,
            'objective' => self::OBJECTIVE,
            'class_guidance' => self::GUIDANCE,
            'application_context' => 'Recreio',
            'started_on' => '2026-10-15',
            'review_on' => '2026-11-30',
            'expected_end_on' => '2027-06-30',
        ];
    }

    // ------------------------------------------------------------- escrever

    #[Test]
    public function the_accompanying_professional_creates_a_measure_anchored_on_the_student_and_never_on_a_class(): void
    {
        $this->actAs($this->special, $this->school)
            ->post("/acompanhamento/alunos/{$this->student->ulid}/medidas", $this->payload())
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->inTenant($this->school, function (): void {
            $measure = Intervention::query()->sole();

            $this->assertNull($measure->class_id);
            $this->assertSame($this->student->id, (int) $measure->student_id);
            $this->assertSame($this->accompaniment->id, (int) $measure->accompaniment_id);
            $this->assertNull($measure->enrollment_id);
            $this->assertSame(InterventionTargetType::Student, $measure->target_type);
            $this->assertFalse($measure->available_for_reports);
            $this->assertSame(self::GUIDANCE, $measure->class_guidance);
            $this->assertSame('2026-11-30', $measure->review_on?->toDateString());
            $this->assertSame(0, $measure->participants()->count());
            // Cifrado em repouso.
            $this->assertStringNotContainsString(self::GUIDANCE, (string) DB::table('interventions')->value('class_guidance'));
        });
    }

    #[Test]
    public function a_measure_chosen_by_name_in_the_accompaniment_is_recorded_like_any_other_and_stays_on_the_student(): void
    {
        // Contributo 3: uma medida que a lei nomeia sem tipo próprio, escolhida pelo nome.
        $this->actAs($this->special, $this->school)
            ->post("/acompanhamento/alunos/{$this->student->ulid}/medidas", $this->payload([
                'intervention_types' => ['measure:significant_curricular_adaptation', 'adaptation:answer_transcription'],
                'description' => null,
                'expected_end_on' => null,
            ]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->inTenant($this->school, function (): void {
            $rows = Intervention::query()->with('supportMeasures')->orderBy('id')->get();

            $this->assertCount(2, $rows);
            $this->assertSame(InterventionType::Other, $rows[0]->intervention_type);
            $this->assertSame('Adaptações curriculares significativas', $rows[0]->intervention_type_label);
            $this->assertSame(SupportMeasureCode::SignificantCurricularAdaptation, $rows[0]->support_measure_code);
            $this->assertSame('additional', $rows[0]->support_measure_level?->value);
            $this->assertSame('answer_transcription', $rows[1]->evaluation_adaptation_code?->value);
            $this->assertTrue($rows->every(fn (Intervention $row): bool => $row->class_id === null && (int) $row->student_id === $this->student->id));
        });
    }

    #[Test]
    public function the_legal_framing_of_a_student_anchored_measure_follows_its_start_date(): void
    {
        $send = fn (string $date, string $code) => $this->actAs($this->special, $this->school)
            ->post("/acompanhamento/alunos/{$this->student->ulid}/medidas", $this->payload([
                'started_on' => $date, 'expected_end_on' => null,
                'legal_framing' => 'manual', 'support_measures' => [['code' => $code]],
            ]));

        // A medida só existe na redação de 2027: em 2026 recusa-se, em 2027 aceita-se.
        $send('2026-12-20', SupportMeasureCode::PsychopedagogicalTutoring->value)->assertSessionHasErrors('support_measures.0.code');
        $send('2027-01-05', SupportMeasureCode::PsychopedagogicalTutoring->value)->assertSessionHasNoErrors();
        $send('2026-12-20', SupportMeasureCode::TutorialSupport->value)->assertSessionHasNoErrors();

        $this->inTenant($this->school, function (): void {
            $resolver = app(LegalFrameworkResolver::class);
            $measures = Intervention::query()->with('supportMeasures')->get()->keyBy(fn (Intervention $m): string => $m->started_on->toDateString());

            $this->assertCount(2, $measures);
            $this->assertSame($resolver->for($this->school, Carbon::parse('2026-12-20'))->code(), $measures['2026-12-20']->legal_framework_code);
            $this->assertSame($resolver->for($this->school, Carbon::parse('2027-01-05'))->code(), $measures['2027-01-05']->legal_framework_code);
            $this->assertNotSame($measures['2026-12-20']->legal_framework_code, $measures['2027-01-05']->legal_framework_code);
        });
    }

    #[Test]
    public function every_route_answers_as_if_nothing_existed_to_anyone_without_a_current_accompaniment(): void
    {
        $measure = $this->anchored();
        [$stranger, $elsewhere] = $this->personalAccount('Professora De Outra Organização');

        $routes = [
            ['get', "/acompanhamento/alunos/{$this->student->ulid}/medidas"],
            ['post', "/acompanhamento/alunos/{$this->student->ulid}/medidas"],
            ['put', "/acompanhamento/medidas/{$measure->ulid}"],
            ['patch', "/acompanhamento/medidas/{$measure->ulid}"],
            ['post', "/acompanhamento/medidas/{$measure->ulid}/revisoes"],
            ['post', "/acompanhamento/medidas/{$measure->ulid}/continuar"],
            ['delete', "/acompanhamento/medidas/{$measure->ulid}"],
        ];

        foreach ([[$this->head, $this->school], [$this->teacher, $this->school], [$this->observer, $this->school], [$this->member, $this->school], [$stranger, $elsewhere]] as [$user, $organization]) {
            foreach ($routes as [$method, $uri]) {
                $this->actAs($user, $organization)->{$method}($uri, $this->payload(['status' => 'concluded', 'reviewed_on' => '2026-10-15']))
                    ->assertNotFound();
            }
        }

        // Um ulid forjado é igual a um que não existe.
        $this->actAs($this->special, $this->school)->put('/acompanhamento/medidas/01JAAAAAAAAAAAAAAAAAAAAAAA', $this->payload())->assertNotFound();
        $this->actAs($this->special, $this->school)->get('/acompanhamento/alunos/01JAAAAAAAAAAAAAAAAAAAAAAA/medidas')->assertNotFound();

        $this->inTenant($this->school, fn () => $this->assertSame(InterventionStatus::InProgress, $measure->fresh()->status));
    }

    #[Test]
    public function the_class_routes_never_reach_a_student_anchored_measure(): void
    {
        $measure = $this->anchored();

        $classPayload = ['intervention_type' => 'other', 'description' => 'x', 'target_type' => 'student', 'enrollment_ids' => [], 'domain_relation' => 'none', 'started_on' => '2026-10-15'];
        $this->actAs($this->teacher, $this->school)->put("/interventions/{$measure->ulid}", $classPayload)->assertNotFound();
        $this->actAs($this->teacher, $this->school)->patch("/interventions/{$measure->ulid}", ['status' => 'concluded'])->assertNotFound();
        $this->actAs($this->teacher, $this->school)->post("/interventions/{$measure->ulid}/reviews", ['reviewed_on' => '2026-10-15'])->assertNotFound();
        $this->actAs($this->teacher, $this->school)->delete("/interventions/{$measure->ulid}")->assertNotFound();
        $this->actAs($this->special, $this->school)->delete("/interventions/{$measure->ulid}")->assertNotFound();

        $this->inTenant($this->school, fn () => $this->assertNotNull($measure->fresh()));
    }

    #[Test]
    public function the_accompaniment_routes_never_reach_a_class_measure(): void
    {
        $classMeasure = $this->measureFor($this->school, $this->class, $this->student, $this->teacher);

        foreach ([$this->special, $this->teacher] as $user) {
            $this->actAs($user, $this->school)->patch("/acompanhamento/medidas/{$classMeasure->ulid}", ['status' => 'concluded'])->assertNotFound();
            $this->actAs($user, $this->school)->post("/acompanhamento/medidas/{$classMeasure->ulid}/continuar")->assertNotFound();
            $this->actAs($user, $this->school)->delete("/acompanhamento/medidas/{$classMeasure->ulid}")->assertNotFound();
        }

        $this->inTenant($this->school, fn () => $this->assertSame(InterventionStatus::InProgress, $classMeasure->fresh()->status));
    }

    #[Test]
    public function reviews_decisions_and_status_use_the_same_rules_as_a_class_measure(): void
    {
        $measure = $this->anchored();

        $this->actAs($this->special, $this->school)->post("/acompanhamento/medidas/{$measure->ulid}/revisoes", [
            'reviewed_on' => '2026-10-15', 'decision' => 'cease',
        ])->assertSessionHasErrors('notes');

        $this->actAs($this->special, $this->school)->post("/acompanhamento/medidas/{$measure->ulid}/revisoes", [
            'reviewed_on' => '2026-10-15', 'implementation' => 'as_planned', 'adequacy' => 'adequate', 'decision' => 'cease', 'notes' => self::NOTE,
            'review_on' => '2027-01-15',
        ])->assertSessionHasNoErrors();

        $this->actAs($this->special, $this->school)->patch("/acompanhamento/medidas/{$measure->ulid}", ['status' => 'suspended'])->assertSessionHasNoErrors();

        $this->inTenant($this->school, function () use ($measure): void {
            $fresh = $measure->fresh();
            // A decisão «cessar» não muda o estado sozinha; foi o gesto próprio que suspendeu.
            $this->assertSame(InterventionStatus::Suspended, $fresh->status);
            $this->assertSame(1, InterventionReview::query()->count());
            $this->assertSame('cease', InterventionReview::query()->sole()->decision?->value);
        });

        // A auditoria leva ids e decisões, nunca texto.
        $events = (string) json_encode(AuditEvent::query()->withoutGlobalScopes()->where('subject_type', 'Intervention')->get(['summary', 'properties'])->toArray());
        foreach ([self::NOTE, self::MOTIVE, self::DESCRIPTION, self::GUIDANCE, 'Aluna Fictícia', 'Em todas as disciplinas'] as $secret) {
            $this->assertStringNotContainsString($secret, $events);
        }
        $this->assertStringContainsString('cease', $events);
    }

    #[Test]
    public function responsibles_are_only_professionals_who_accompany_or_teach_the_student(): void
    {
        $this->actAs($this->special, $this->school)
            ->post("/acompanhamento/alunos/{$this->student->ulid}/medidas", $this->payload(['responsible_ids' => [$this->member->id]]))
            ->assertSessionHasErrors('responsible_ids');

        $this->actAs($this->special, $this->school)
            ->post("/acompanhamento/alunos/{$this->student->ulid}/medidas", $this->payload(['responsible_ids' => [$this->teacher->id]]))
            ->assertSessionHasNoErrors();

        $this->inTenant($this->school, fn () => $this->assertSame([$this->teacher->id], Intervention::query()->sole()->responsibles()->pluck('users.id')->map(fn ($id): int => (int) $id)->all()));
    }

    // ------------------------------------------------------------- ler (tabela de leitura)

    #[Test]
    public function the_reading_table_declares_who_reads_each_new_type(): void
    {
        $this->assertTrue(StudentReadingTable::accompanyingMayRead(StudentReadingTable::ANCHORED_MEASURES));
        $this->assertTrue(StudentReadingTable::classTeacherMayRead(StudentReadingTable::ANCHORED_MEASURES));
        $this->assertTrue(StudentReadingTable::accompanyingMayRead(StudentReadingTable::ANCHORED_MEASURE_DETAIL));
        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::ANCHORED_MEASURE_DETAIL));
        $this->assertTrue(StudentReadingTable::accompanyingMayRead(StudentReadingTable::ANCHORED_MEASURE_HISTORY));
        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::ANCHORED_MEASURE_HISTORY));
        $this->assertFalse(StudentReadingTable::classTeacherMayRead(StudentReadingTable::ANCHORED_MEASURE_WRITE));
    }

    #[Test]
    public function the_accompanying_professional_reads_the_detail(): void
    {
        $measure = $this->anchored();

        $this->actAs($this->special, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}/medidas")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('interventions/Show')
                ->where('schoolClass', null)
                ->where('anchor.kind', 'accompaniment')
                ->where('interventions.0.ulid', $measure->ulid)
                ->where('interventions.0.motive', self::MOTIVE)
                ->where('interventions.0.class_guidance', self::GUIDANCE)
                ->where('interventions.0.can_write', true));

        $this->actAs($this->special, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('measures', fn ($rows): bool => collect($rows)->contains(fn ($row): bool => $row['ulid'] === $measure->ulid
                    && $row['anchor'] === 'accompaniment' && $row['detail']['motive'] === self::MOTIVE && $row['class_guidance'] === self::GUIDANCE)));
    }

    #[Test]
    public function class_teachers_and_observers_read_only_what_serves_the_class(): void
    {
        $measure = $this->anchored();

        foreach ([$this->teacher, $this->observer] as $reader) {
            $response = $this->actAs($reader, $this->school)->get("/classes/{$this->class->ulid}/interventions")->assertOk();
            $response->assertInertia(fn (AssertableInertia $page) => $page
                ->where('interventions', [])
                ->where('accompanimentMeasures.0.ulid', $measure->ulid)
                ->where('accompanimentMeasures.0.class_guidance', self::GUIDANCE)
                ->where('accompanimentMeasures.0.student_name', 'Aluna Fictícia')
                ->where('accompanimentMeasures.0.strategy', 'Leitura orientada'));

            $payload = (string) json_encode($response->viewData('page')['props']['accompanimentMeasures']);
            foreach ([self::MOTIVE, self::DESCRIPTION, self::OBJECTIVE] as $secret) {
                $this->assertStringNotContainsString($secret, $payload);
            }
        }
    }

    #[Test]
    public function a_measure_for_other_subjects_reaches_the_class_only_when_the_teacher_is_named_responsible(): void
    {
        $other = $this->inTenant($this->school, fn (): Subject => Subject::factory()->recycle($this->school)->create());
        $measure = $this->anchored();
        $this->inTenant($this->school, fn () => $measure->subjects()->sync([$other->id]));

        $this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}/interventions")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('accompanimentMeasures', []));

        $this->inTenant($this->school, fn () => $measure->responsibles()->sync([$this->teacher->id]));

        $this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}/interventions")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('accompanimentMeasures.0.ulid', $measure->ulid)
                ->where('accompanimentMeasures.0.viewer_is_responsible', true));
        // A observadora não é responsável: não a vê.
        $this->actAs($this->observer, $this->school)->get("/classes/{$this->class->ulid}/interventions")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('accompanimentMeasures', []));
    }

    #[Test]
    public function a_student_anchored_adaptation_feeds_the_class_assessment_notice_but_never_the_printed_document(): void
    {
        $this->adaptation();

        $this->inTenant($this->school, function (): void {
            $notice = app(AssessmentAdaptations::class)->forClass($this->class);
            $this->assertSame(1, $notice['count']);
            $this->assertSame('Aluna Fictícia', $notice['students'][0]['name']);
            $this->assertSame(['Tempo suplementar para realização da prova · art. 28.º, n.º 2, al. e)'], $notice['students'][0]['adaptations']);

            $this->assertSame(0, app(AssessmentAdaptations::class)->forClass($this->class, respectReportFlag: true)['count']);
            $this->assertSame(['Tempo suplementar para realização da prova · art. 28.º, n.º 2, al. e)'], app(AssessmentAdaptations::class)->forEnrollment($this->class, $this->student->enrollments()->sole()));

            $map = app(AssessmentAdaptations::class)->forStudent($this->student);
            $this->assertSame('accompaniment', $map[0]['anchor']);
            $this->assertStringContainsString('Em todas as disciplinas', $map[0]['scope']);
        });
    }

    #[Test]
    public function one_record_many_readers_and_no_duplicate_in_the_class(): void
    {
        $measure = $this->anchored(['support_measure_code' => SupportMeasureCode::TutorialSupport, 'support_measure_level' => 'selective']);

        $this->inTenant($this->school, function (): void {
            $this->assertSame(1, Intervention::query()->count());
            $this->assertSame(0, $this->class->interventions()->count());
            // O caminho da caracterização não cria uma segunda na turma.
            $this->assertTrue(ActiveSupportMeasures::exists($this->student->enrollments()->sole(), SupportMeasureCode::TutorialSupport));
        });

        // A docente de apoio e o professor da turma leem o MESMO registo.
        $this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}/interventions")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('accompanimentMeasures.0.ulid', $measure->ulid));
        $this->actAs($this->special, $this->school)->get('/acompanhamento/medidas')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('groups.0.measures', fn ($rows): bool => collect($rows)->where('ulid', $measure->ulid)->count() === 1));
    }

    #[Test]
    public function the_quick_view_of_the_student_progress_shows_guidance_and_adaptations(): void
    {
        $this->anchored();
        $this->adaptation();
        $enrollment = $this->inTenant($this->school, fn () => $this->student->enrollments()->sole());

        $this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('accompanimentQuickView.assessment_adaptations', ['Tempo suplementar para realização da prova · art. 28.º, n.º 2, al. e)'])
                ->where('accompanimentQuickView.measures.0.class_guidance', self::GUIDANCE));
    }

    #[Test]
    public function the_class_side_reads_a_constant_number_of_queries(): void
    {
        $count = function (): int {
            $class = $this->inTenant($this->school, fn (): SchoolClass => SchoolClass::query()->findOrFail($this->class->id));
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->inTenant($this->school, fn () => app(AnchoredMeasuresForClass::class)->rows($class, $this->teacher));
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $this->anchored();
        $one = $count();

        foreach (['Aluno Dois', 'Aluno Três', 'Aluno Quatro'] as $name) {
            $student = $this->enrolled($this->school, $this->class, $name);
            $this->anchored([], $this->accompany($this->school, $student, $this->special, $this->head));
        }

        $this->assertSame($one, $count());
    }

    // ------------------------------------------------------------- história e continuação

    #[Test]
    public function ending_the_accompaniment_keeps_the_measure_as_history_and_only_an_explicit_gesture_continues_it(): void
    {
        $measure = $this->anchored();
        $this->inTenant($this->school, fn () => $this->accompaniment->forceFill(['ended_at' => now(), 'ends_on' => '2026-10-14', 'ended_by' => $this->head->id])->save());

        // A autora deixou de acompanhar: nada.
        $this->actAs($this->special, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}/medidas")->assertNotFound();
        // A turma deixa de a ler.
        $this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}/interventions")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('accompanimentMeasures', []));

        // Um acompanhamento posterior lê-a como história, sem a poder escrever.
        $next = $this->accompany($this->school, $this->student, $this->member, $this->head, ['starts_on' => '2026-10-15']);
        $this->actAs($this->member, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}/medidas")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('interventions.0.ulid', $measure->ulid)
                ->where('interventions.0.is_live', false)
                ->where('interventions.0.can_write', false)
                ->where('interventions.0.can_continue', true)
                ->where('interventions.0.motive', self::MOTIVE));
        $update = ['intervention_type' => 'other', 'description' => 'x', 'started_on' => '2026-09-20'];
        $this->actAs($this->member, $this->school)->put("/acompanhamento/medidas/{$measure->ulid}", $update)->assertNotFound();

        $this->inTenant($this->school, fn () => $this->assertSame($this->accompaniment->id, (int) $measure->fresh()->accompaniment_id), 'Nada se renova sozinho.');

        $this->actAs($this->member, $this->school)->post("/acompanhamento/medidas/{$measure->ulid}/continuar")->assertRedirect();

        $this->inTenant($this->school, function () use ($measure, $next): void {
            $fresh = $measure->fresh();
            $this->assertSame($next->id, (int) $fresh->accompaniment_id);
            $this->assertSame($this->special->id, (int) $fresh->created_by, 'A autoria fica.');
            $this->assertSame(1, Intervention::query()->count(), 'Nada se copia.');
        });
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'intervention.continued')->count());

        $this->actAs($this->member, $this->school)->patch("/acompanhamento/medidas/{$measure->ulid}", ['status' => 'concluded'])->assertSessionHasNoErrors();
        // Uma medida viva não se «continua».
        $this->actAs($this->member, $this->school)->post("/acompanhamento/medidas/{$measure->ulid}/continuar")->assertNotFound();
    }

    #[Test]
    public function measures_to_review_reach_the_accompanying_professional_with_a_direct_link(): void
    {
        $measure = $this->anchored(['review_on' => '2026-10-10']);

        $overview = $this->inTenant($this->school, function () {
            $this->actingAs($this->special);

            return app(AccompanimentOverview::class)->for($this->special, $this->school, now()->toImmutable());
        });

        $row = collect($overview['measuresToReview'] ?? [])->firstWhere('ulid', $measure->ulid.'-'.$this->student->ulid);
        $this->assertNotNull($row);
        $this->assertTrue($row['actionable']);
        $this->assertStringEndsWith("/acompanhamento/alunos/{$this->student->ulid}/medidas#medida-{$measure->ulid}", (string) $row['href']);
    }

    // ------------------------------------------------------------- encerramento

    #[Test]
    public function closing_a_personal_account_erases_the_texts_of_its_measures(): void
    {
        [$owner, $personal] = $this->personalAccount('Professora Que Encerra');
        $student = $this->unenrolled($personal, 'X. Y.');
        $accompaniment = $this->accompany($personal, $student, $owner, $owner);

        $measure = $this->inTenant($personal, function () use ($accompaniment, $owner): Intervention {
            $measure = new Intervention;
            $measure->forceFill([
                'class_id' => null, 'student_id' => $accompaniment->student_id, 'accompaniment_id' => $accompaniment->id,
                'target_type' => InterventionTargetType::Student, 'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => InterventionType::Other, 'intervention_type_label' => 'Outro', 'title' => 'Leitura orientada',
                'motive_label' => self::MOTIVE, 'description' => self::DESCRIPTION, 'objective' => self::OBJECTIVE,
                'class_guidance' => self::GUIDANCE, 'application_context' => 'Recreio', 'strategy_label' => 'Leitura orientada',
                'description_source' => InterventionDescriptionSource::Manual, 'status' => InterventionStatus::InProgress,
                'started_on' => '2026-09-20', 'available_for_reports' => false, 'created_by' => $owner->id,
            ])->save();
            $measure->reviews()->create(['reviewed_on' => '2026-10-01', 'notes' => self::NOTE, 'decision' => 'maintain', 'reviewed_by' => $owner->id]);

            return $measure;
        });

        $removed = app(AnonymiseClosedAccount::class)->execute($owner);
        $this->assertSame(1, $removed['accompaniment_measure_texts']);

        $row = DB::table('interventions')->where('id', $measure->id)->first();
        foreach (['motive_label', 'description', 'objective', 'class_guidance', 'application_context', 'strategy_label'] as $column) {
            $this->assertNull($row->{$column}, $column);
        }
        // O título fica com o nome do tipo, e escreve-se cifrado como a coluna.
        $this->assertSame('Outro', Crypt::decryptString($row->title));
        $this->assertNull(DB::table('intervention_reviews')->where('intervention_id', $measure->id)->value('notes'));
        $this->assertSame('maintain', DB::table('intervention_reviews')->where('intervention_id', $measure->id)->value('decision'));
    }
}
