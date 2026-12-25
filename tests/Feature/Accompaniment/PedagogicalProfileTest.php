<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentExternalActivity;
use App\Models\StudentPedagogicalProfile;
use App\Models\Subject;
use App\Models\User;
use App\Support\Accompaniment\StudentReadingTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * O PERFIL PEDAGÓGICO DO ALUNO (E13, contributo 1, decisão 5; docs/domain-model.md §10.20):
 * interesses, potencialidades e atividades extraescolares, de quem trabalha HOJE com o aluno.
 *
 * Quem lê é quem escreve: quem acompanha hoje o aluno e quem leciona uma turma ativa dele (não
 * como observador). O texto guarda-se cifrado, a auditoria não leva texto, a versão protege de
 * gravações cruzadas, e só se registam atividades extraescolares — nunca terapias nem
 * intervenções técnicas. As atividades com dia e hora entram no horário do aluno.
 *
 * O relógio fixa-se ANTES dos dados (quinta-feira, 2026-10-15). Só dados fictícios.
 */
class PedagogicalProfileTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $observer;

    private User $professional;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Accompaniment $accompaniment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professora da Turma Fictícia');
        $this->observer = $this->plainUser('Observadora Fictícia');
        $this->professional = $this->plainUser('Profissional de Apoio Fictícia');

        $this->school = $this->institution($this->head, [$this->teacher, $this->observer, $this->professional]);
        $this->class = $this->makeClass($this->school, '7.º A', [
            $this->teacher->id => 'owner',
            $this->observer->id => 'observer',
        ]);
        $this->inTenant($this->school, fn () => Subject::query()->whereKey($this->class->subject_id)->update(['name' => 'Matemática']));
        $this->student = $this->enrolled($this->school, $this->class, 'Aluno Fictício Perfil', number: 4);
        $this->accompaniment = $this->accompany($this->school, $this->student, $this->professional, $this->head);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @param  array<string, mixed>  $data
     */
    private function save(User $actor, array $data): TestResponse
    {
        return $this->actAs($actor, $this->school)->put("/acompanhamento/alunos/{$this->student->ulid}/perfil", $data + ['lock_version' => $this->lockVersion()]);
    }

    private function lockVersion(): int
    {
        return (int) ($this->inTenant($this->school, fn () => StudentPedagogicalProfile::query()->where('student_id', $this->student->id)->value('lock_version')) ?? 0);
    }

    private function profile(): ?StudentPedagogicalProfile
    {
        return $this->inTenant($this->school, fn () => StudentPedagogicalProfile::query()->where('student_id', $this->student->id)->with('activities')->first());
    }

    /** @return array<string, mixed> */
    private function props(TestResponse $response): array
    {
        return AssertableInertia::fromTestResponse($response->assertOk())->toArray()['props'];
    }

    private function enrollment(): Enrollment
    {
        return $this->inTenant($this->school, fn () => Enrollment::query()->where('student_id', $this->student->id)->where('class_id', $this->class->id)->firstOrFail());
    }

    /** @return list<AuditEvent> */
    private function audits(): array
    {
        return $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'student_profile.updated')->orderBy('id')->get()->all());
    }

    // ------------------------------------------------------------- reading table

    #[Test]
    public function the_reading_table_declares_the_profile_and_the_activities_for_who_works_with_the_student_today(): void
    {
        foreach ([StudentReadingTable::PEDAGOGICAL_PROFILE, StudentReadingTable::EXTERNAL_ACTIVITIES] as $key) {
            $row = StudentReadingTable::TABLE[$key];
            $this->assertTrue($row['accompanying'], $key);
            $this->assertTrue($row['class_teacher'], $key);
        }

        $this->assertTrue(StudentReadingTable::TABLE[StudentReadingTable::CLASS_TIMETABLE]['accompanying']);
    }

    // ----------------------------------------------------------- write and read

    #[Test]
    public function who_accompanies_fills_the_profile_and_reads_it_on_the_student_page(): void
    {
        $this->save($this->professional, [
            'interests' => 'INTERESSES-DO-ALUNO',
            'strengths' => 'POTENCIALIDADES-DO-ALUNO',
            'activities' => [
                ['label' => 'Futebol no clube', 'weekday' => 3, 'starts_at' => '17:30', 'ends_at' => '19:00', 'note' => 'NOTA-DA-ATIVIDADE'],
                ['label' => 'Escuteiros'],
            ],
        ])->assertSessionHasNoErrors()->assertRedirect("/acompanhamento/alunos/{$this->student->ulid}");

        $profile = $this->profile();
        $this->assertNotNull($profile);
        $this->assertSame('INTERESSES-DO-ALUNO', $profile->interests);
        $this->assertSame(1, $profile->lock_version);
        $this->assertSame((int) $this->professional->id, (int) $profile->interests_updated_by);
        $this->assertSame(['Futebol no clube', 'Escuteiros'], $profile->activities->pluck('label')->all());
        $this->assertSame('extracurricular', $profile->activities->first()->kind->value);

        $card = $this->props($this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}"))['pedagogicalProfile'];
        $this->assertSame('INTERESSES-DO-ALUNO', $card['interests']);
        $this->assertSame('POTENCIALIDADES-DO-ALUNO', $card['strengths']);
        $this->assertSame($this->professional->name, $card['changes']['interests']['by']);
        $this->assertSame('2026-10-15', $card['changes']['activities']['on']);
        $this->assertSame(['Quarta-feira', null], array_column($card['activities'], 'weekday_label'));
        $this->assertSame('17:30', $card['activities'][0]['starts_at']);
    }

    #[Test]
    public function the_class_teacher_reads_and_edits_it_from_the_student_progress_page(): void
    {
        $this->save($this->professional, ['interests' => 'INTERESSES-DO-ALUNO'])->assertSessionHasNoErrors();

        $evolution = "/classes/{$this->class->ulid}/evolucao/{$this->enrollment()->ulid}";
        $props = $this->props($this->actAs($this->teacher, $this->school)->get($evolution));
        $this->assertSame('INTERESSES-DO-ALUNO', $props['pedagogicalProfile']['interests']);
        $this->assertSame('Profissional de Apoio Fictícia', $props['pedagogicalProfile']['changes']['interests']['by']);

        // Edita só as potencialidades: os interesses continuam de quem os escreveu.
        $this->actAs($this->teacher, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}/perfil")->assertOk()
            ->assertInertia(fn ($page) => $page->component('accompaniment/PedagogicalProfile')->where('backHref', $evolution));
        $this->save($this->teacher, ['interests' => 'INTERESSES-DO-ALUNO', 'strengths' => 'POTENCIALIDADES-DA-TURMA'])
            ->assertSessionHasNoErrors()->assertRedirect($evolution);

        $profile = $this->profile();
        $this->assertSame((int) $this->professional->id, (int) $profile->interests_updated_by);
        $this->assertSame((int) $this->teacher->id, (int) $profile->strengths_updated_by);
        $this->assertSame(2, $profile->lock_version);

        // Quem acompanha vê quem mudou o quê.
        $card = $this->props($this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}"))['pedagogicalProfile'];
        $this->assertSame($this->professional->name, $card['changes']['interests']['by']);
        $this->assertSame('Professora da Turma Fictícia', $card['changes']['strengths']['by']);
    }

    #[Test]
    public function an_observer_of_the_class_never_reads_the_profile(): void
    {
        $this->save($this->professional, ['interests' => 'INTERESSES-DO-ALUNO'])->assertSessionHasNoErrors();

        $response = $this->actAs($this->observer, $this->school)->get("/classes/{$this->class->ulid}/evolucao/{$this->enrollment()->ulid}");

        if ($response->getStatusCode() === 200) {
            $this->assertArrayNotHasKey('pedagogicalProfile', $this->props($response));
            $this->assertStringNotContainsString('INTERESSES-DO-ALUNO', $this->propsJson($response));
        } else {
            $this->assertContains($response->getStatusCode(), [403, 404]);
        }
    }

    #[Test]
    public function after_the_accompaniment_ends_the_profile_is_no_longer_readable_nor_writable(): void
    {
        $this->save($this->professional, ['interests' => 'INTERESSES-DO-ALUNO'])->assertSessionHasNoErrors();
        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->accompaniment->ulid}/terminar")->assertRedirect();

        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}/perfil")->assertNotFound();
        $this->save($this->professional, ['interests' => 'TEXTO-NOVO'])->assertNotFound();
        $this->assertSame('INTERESSES-DO-ALUNO', $this->profile()->interests);
    }

    #[Test]
    public function the_text_is_encrypted_at_rest_and_the_audit_carries_no_text(): void
    {
        $this->save($this->professional, [
            'interests' => 'INTERESSES-DO-ALUNO',
            'strengths' => 'POTENCIALIDADES-DO-ALUNO',
            'activities' => [['label' => 'ROTULO-DA-ATIVIDADE', 'note' => 'NOTA-DA-ATIVIDADE']],
        ])->assertSessionHasNoErrors();

        $raw = (string) json_encode([
            DB::table('student_pedagogical_profiles')->get()->all(),
            DB::table('student_external_activities')->get()->all(),
        ], JSON_UNESCAPED_UNICODE);

        foreach (['INTERESSES-DO-ALUNO', 'POTENCIALIDADES-DO-ALUNO', 'ROTULO-DA-ATIVIDADE', 'NOTA-DA-ATIVIDADE'] as $marker) {
            $this->assertStringNotContainsString($marker, $raw, $marker);
        }

        $audits = $this->audits();
        $this->assertCount(1, $audits);
        $this->assertSame(['interests', 'strengths', 'activities'], $audits[0]->properties['parts']);
        $this->assertSame(1, $audits[0]->properties['activities_added']);

        $all = (string) json_encode(DB::table('audit_events')->get()->all(), JSON_UNESCAPED_UNICODE);
        foreach (['INTERESSES-DO-ALUNO', 'POTENCIALIDADES-DO-ALUNO', 'ROTULO-DA-ATIVIDADE', 'NOTA-DA-ATIVIDADE', 'Aluno Fictício Perfil'] as $marker) {
            $this->assertStringNotContainsString($marker, $all, $marker);
        }
    }

    #[Test]
    public function saving_without_changes_writes_nothing_and_never_creates_an_empty_profile(): void
    {
        $this->save($this->professional, ['interests' => null, 'strengths' => '', 'activities' => []])->assertSessionHasNoErrors();
        $this->assertNull($this->profile());

        $this->save($this->professional, ['interests' => 'INTERESSES-DO-ALUNO'])->assertSessionHasNoErrors();
        $this->save($this->professional, ['interests' => 'INTERESSES-DO-ALUNO'])->assertSessionHasNoErrors();

        $this->assertSame(1, $this->profile()->lock_version);
        $this->assertCount(1, $this->audits());
    }

    #[Test]
    public function a_stale_version_is_refused_and_nothing_is_overwritten(): void
    {
        $this->save($this->professional, ['interests' => 'PRIMEIRA-VERSAO'])->assertSessionHasNoErrors();

        // A professora abriu o formulário antes desta gravação: leva a versão 0.
        $this->actAs($this->teacher, $this->school)
            ->put("/acompanhamento/alunos/{$this->student->ulid}/perfil", ['interests' => 'POR-CIMA', 'lock_version' => 0])
            ->assertSessionHasErrors('lock_version');

        $this->assertSame('PRIMEIRA-VERSAO', $this->profile()->interests);
        $this->assertSame(1, $this->profile()->lock_version);
    }

    #[Test]
    public function only_extracurricular_activities_are_accepted(): void
    {
        $this->save($this->professional, ['activities' => [['kind' => 'technical_intervention', 'label' => 'Terapia']]])
            ->assertSessionHasErrors('activities.0.kind');
        $this->save($this->professional, ['activities' => [['kind' => 'qualquer', 'label' => 'Outra']]])
            ->assertSessionHasErrors('activities.0.kind');

        $this->assertNull($this->profile());
    }

    #[Test]
    public function the_times_of_an_activity_are_validated(): void
    {
        $cases = [
            'só o início' => [['label' => 'A', 'weekday' => 2, 'starts_at' => '17:00']],
            'horas sem dia' => [['label' => 'A', 'starts_at' => '17:00', 'ends_at' => '18:00']],
            'fim antes do início' => [['label' => 'A', 'weekday' => 2, 'starts_at' => '18:00', 'ends_at' => '17:00']],
            'dia fora da semana' => [['label' => 'A', 'weekday' => 8]],
            'sem rótulo' => [['label' => '', 'weekday' => 2]],
        ];

        foreach ($cases as $label => $activities) {
            $this->save($this->professional, ['activities' => $activities])->assertRedirect()->assertSessionHasErrors();
            $this->assertNull($this->profile(), $label);
        }

        $this->assertNull($this->profile());

        // Só o dia, sem horas, é válido: não entra no horário.
        $this->save($this->professional, ['activities' => [['label' => 'Natação', 'weekday' => 6]]])->assertSessionHasNoErrors();
        $this->assertSame(6, $this->profile()->activities->first()->weekday);
    }

    #[Test]
    public function activities_keep_their_identity_are_reordered_and_removed(): void
    {
        $this->save($this->professional, ['activities' => [['label' => 'Futebol'], ['label' => 'Piano'], ['label' => 'Xadrez']]])->assertSessionHasNoErrors();
        [$football, $piano] = $this->profile()->activities->all();

        $this->save($this->professional, ['activities' => [
            ['ulid' => $piano->ulid, 'label' => 'Piano'],
            ['ulid' => $football->ulid, 'label' => 'Futebol de praia'],
        ]])->assertSessionHasNoErrors();

        $activities = $this->profile()->activities;
        $this->assertSame([$piano->ulid, $football->ulid], $activities->pluck('ulid')->all());
        $this->assertSame('Futebol de praia', $activities->last()->label);
        $this->assertSame(2, $this->inTenant($this->school, fn () => StudentExternalActivity::query()->count()));

        $audit = $this->audits()[1];
        $this->assertSame(['activities'], $audit->properties['parts']);
        $this->assertSame(1, $audit->properties['activities_changed']);
        $this->assertSame(1, $audit->properties['activities_removed']);
    }

    #[Test]
    public function an_activity_of_another_student_cannot_be_hijacked(): void
    {
        $other = $this->enrolled($this->school, $this->class, 'Outro Aluno Fictício', number: 5);
        $this->actAs($this->teacher, $this->school)
            ->put("/acompanhamento/alunos/{$other->ulid}/perfil", ['activities' => [['label' => 'Ténis']], 'lock_version' => 0])
            ->assertSessionHasNoErrors();
        $foreign = $this->inTenant($this->school, fn () => StudentExternalActivity::query()->sole());

        $this->save($this->professional, ['activities' => [['ulid' => $foreign->ulid, 'label' => 'Roubada']]])
            ->assertSessionHasErrors('activities');

        $this->assertSame('Ténis', $this->inTenant($this->school, fn () => StudentExternalActivity::query()->sole()->label));
    }

    // ----------------------------------------------------------------- schedule

    #[Test]
    public function a_scheduled_activity_appears_in_the_week_and_warns_when_it_overlaps(): void
    {
        $this->inTenant($this->school, fn () => RecurringLessonSlot::create([
            'class_id' => $this->class->id, 'day_of_week' => 3, 'starts_at' => '17:00', 'ends_at' => '18:00',
        ]));
        $this->save($this->professional, ['activities' => [
            ['label' => 'Futebol no clube', 'weekday' => 3, 'starts_at' => '17:30', 'ends_at' => '19:00', 'note' => 'NOTA-DA-ATIVIDADE'],
            ['label' => 'Piano', 'weekday' => 5],
        ]])->assertSessionHasNoErrors();

        $response = $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}/horario")->assertOk();
        $schedule = $this->props($response)['schedule'];

        $wednesday = collect($schedule['days'])->firstWhere('date', '2026-10-14')['items'];
        $this->assertSame(['lesson', 'external'], array_column($wednesday, 'type'));
        $this->assertSame('Atividade externa', $wednesday[1]['label']);
        $this->assertSame('Futebol no clube', $wednesday[1]['detail']);
        $this->assertSame(1, $schedule['counts']['external']);
        $this->assertSame(1, $schedule['counts']['conflicts']);
        $this->assertSame('lesson', $schedule['conflicts'][0]['kind']);

        // A atividade sem horas não entra; a nota nunca vai para o horário.
        $this->assertStringNotContainsString('Piano', $this->propsJson($response));
        $this->assertStringNotContainsString('NOTA-DA-ATIVIDADE', $this->propsJson($response));
    }

    // --------------------------------------------------------------- queries

    #[Test]
    public function reading_the_profile_costs_the_same_with_one_or_many_activities(): void
    {
        $this->save($this->professional, ['interests' => 'A', 'activities' => [['label' => 'Um']]])->assertSessionHasNoErrors();
        $few = $this->countQueries();

        $this->save($this->professional, ['activities' => array_map(fn (int $n): array => ['label' => "Atividade {$n}", 'weekday' => 1 + $n % 5, 'starts_at' => '18:00', 'ends_at' => '19:00'], range(1, 10))])
            ->assertSessionHasNoErrors();

        $this->assertSame($few, $this->countQueries());
    }

    private function countQueries(): int
    {
        $this->actAs($this->professional, $this->school);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get("/acompanhamento/alunos/{$this->student->ulid}/perfil")->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
