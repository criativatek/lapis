<?php

namespace Tests\Feature\Assessment;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AuditEvent;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentStudentComment;
use App\Models\InstrumentType;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\EnrollmentHistory;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The teacher's private comment on ONE student in an element of assessment
 * (`instrument_student_comments`): the endpoint, the grid and Comments props,
 * the student's own page, and the rule that removing the student asks first.
 */
class InstrumentStudentCommentsTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->organization = $this->user->personalOrganization();
    }

    protected function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    /**
     * @return array{instrument: Instrument, class: SchoolClass, enrollments: list<Enrollment>}
     */
    protected function scenario(string $status = 'prepared', string $label = '7.º A'): array
    {
        $org = $this->organization;
        $year = AcademicYear::factory()->recycle($org)->create();
        $period = AcademicPeriod::factory()->recycle($org)->for($year)->create();
        $subject = Subject::factory()->recycle($org)->create();
        $class = SchoolClass::factory()->recycle($org)->create([
            'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => $label,
        ]);
        $class->teachers()->attach($this->user, ['role' => 'owner']);

        $enrollments = [];

        foreach ([1 => 'Aluno Um', 2 => 'Aluno Dois'] as $number => $name) {
            $student = Student::factory()->recycle($org)->create();
            StudentIdentity::create(['student_id' => $student->id, 'organization_id' => $org->id, 'display_name' => $name]);
            $enrollments[] = Enrollment::factory()->recycle($org)->create([
                'class_id' => $class->id, 'student_id' => $student->id, 'enrolled_on' => '2026-01-10', 'class_number' => $number,
            ]);
        }

        $instrument = app(InstrumentBuilder::class)->create($class, [
            'academic_period_id' => $period->id,
            'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
            'title' => 'Apresentação oral',
            'applied_on' => '2026-10-15',
            'status' => $status,
            'counts_toward_classification' => true,
            'purpose' => 'summative',
            'total_points' => 100,
        ], [
            ['code' => 'Q1', 'points_possible' => 50],
            ['code' => 'Q2', 'points_possible' => 50],
        ]);

        return ['instrument' => $instrument, 'class' => $class, 'enrollments' => $enrollments];
    }

    protected function url(Instrument $instrument, Enrollment $enrollment): string
    {
        return "/instruments/{$instrument->ulid}/students/{$enrollment->ulid}/comment";
    }

    protected function saveComment(Instrument $instrument, Enrollment $enrollment, ?string $body, int $lockVersion = 0)
    {
        return $this->actingAs($this->user)->put($this->url($instrument, $enrollment), ['body' => $body, 'lock_version' => $lockVersion]);
    }

    #[Test]
    public function the_owner_creates_updates_and_deletes_the_comment_with_an_empty_body(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();

            $this->saveComment($instrument, $one, '  Apanhado a copiar na Q2  ')->assertRedirect();
            $comment = InstrumentStudentComment::firstOrFail();
            $this->assertSame('Apanhado a copiar na Q2', $comment->body);
            $this->assertSame(1, $comment->lock_version);
            $this->assertSame($this->user->id, $comment->created_by);

            $this->saveComment($instrument, $one, 'Não teve tempo para a Q6', 1)->assertRedirect();
            $comment->refresh();
            $this->assertSame('Não teve tempo para a Q6', $comment->body);
            // A atualização é uma gravação condicional por SQL: o texto também fica cifrado.
            $this->assertStringNotContainsString('Q6', (string) DB::table('instrument_student_comments')->where('id', $comment->id)->value('body'));
            $this->assertSame(2, $comment->lock_version);
            $this->assertSame(1, InstrumentStudentComment::count());

            $this->saveComment($instrument, $one, '   ', 2)->assertRedirect();
            $this->assertSame(0, InstrumentStudentComment::count());

            $this->assertSame(
                ['instrument.student_comment_created', 'instrument.student_comment_updated', 'instrument.student_comment_deleted'],
                AuditEvent::where('event', 'like', 'instrument.student_comment_%')->orderBy('id')->pluck('event')->all(),
            );
        });
    }

    /**
     * Sessão de suporte técnico: quem dá suporte não grava, substitui nem apaga o texto que o
     * professor escreveu no elemento — comentário por aluno, observações dos resultados e notas
     * das questões. Fora da sessão, o professor continua a escrever.
     */
    #[Test]
    public function a_support_session_neither_replaces_nor_deletes_the_teachers_comments(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one, $two]] = $this->scenario();
            $this->saveComment($instrument, $one, 'Apanhado a copiar na Q2')->assertRedirect();
            $item = $instrument->items()->orderBy('id')->firstOrFail();

            $snapshot = fn (): array => collect(['instrument_student_comments', 'results_analysis_notes', 'instrument_items'])
                ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all()])
                ->all();
            $before = $snapshot();

            $attempts = [
                [$this->url($instrument, $one), ['body' => '', 'lock_version' => 1]],
                [$this->url($instrument, $one), ['body' => 'Substituído em sessão de suporte', 'lock_version' => 1]],
                [$this->url($instrument, $two), ['body' => 'Novo em sessão de suporte', 'lock_version' => 0]],
                ["/instruments/{$instrument->ulid}/resultados/observacoes", ['body' => 'Observação em sessão de suporte', 'lock_version' => 0]],
                ["/instruments/{$instrument->ulid}/items/notes", ['notes' => [$item->id => 'Nota em sessão de suporte']]],
            ];

            foreach ($attempts as [$url, $data]) {
                $this->actingAs($this->user)
                    ->withSession(['impersonator_id' => $this->user->id + 1000])
                    ->put($url, $data)
                    ->assertForbidden();
            }

            $this->assertSame($before, $snapshot());
            $this->assertSame('Apanhado a copiar na Q2', InstrumentStudentComment::firstOrFail()->body);

            $this->flushSession();
            $this->saveComment($instrument, $one, 'Revisto pelo professor', 1)->assertRedirect();
            $this->assertSame('Revisto pelo professor', InstrumentStudentComment::firstOrFail()->body);
        });
    }

    #[Test]
    public function an_empty_body_for_a_missing_comment_writes_nothing_and_audits_nothing(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();

            $this->saveComment($instrument, $one, '')->assertRedirect();

            $this->assertSame(0, InstrumentStudentComment::count());
            $this->assertSame(0, AuditEvent::where('event', 'like', 'instrument.student_comment_%')->count());
        });
    }

    #[Test]
    public function the_audit_trail_never_carries_the_text(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();

            $this->saveComment($instrument, $one, 'Segredo fictício sobre a criança')->assertRedirect();

            $events = AuditEvent::where('event', 'like', 'instrument.student_comment_%')->get();
            $this->assertCount(1, $events);
            $this->assertStringNotContainsString('Segredo fictício', json_encode($events->first()->toArray(), JSON_UNESCAPED_UNICODE));
            $this->assertSame($one->id, $events->first()->properties['enrollment_id']);
        });
    }

    #[Test]
    public function a_stale_lock_version_is_a_conflict_and_changes_nothing(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();

            $this->saveComment($instrument, $one, 'Primeira')->assertRedirect();

            $this->saveComment($instrument, $one, 'Outra janela', 0)
                ->assertSessionHasErrors(['body' => 'O comentário foi alterado noutra janela. Recarregue a página para ver a versão mais recente.']);
            $this->saveComment($instrument, $one, '', 0)->assertSessionHasErrors('body');

            $this->assertSame('Primeira', InstrumentStudentComment::firstOrFail()->body);
            $this->assertSame(1, InstrumentStudentComment::firstOrFail()->lock_version);
        });
    }

    #[Test]
    public function an_overlong_comment_is_a_validation_error(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();

            $this->saveComment($instrument, $one, str_repeat('a', 10001))->assertSessionHasErrors('body');
            $this->saveComment($instrument, $one, str_repeat('a', 10000))->assertSessionHasNoErrors();
        });
    }

    #[Test]
    public function a_colleague_who_does_not_teach_the_class_is_forbidden(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();
            $colleague = User::factory()->create();
            $this->organization->members()->attach($colleague, ['joined_at' => now()]);

            $this->withSession(['organization_id' => $this->organization->id])
                ->actingAs($colleague)
                ->put($this->url($instrument, $one), ['body' => 'Intruso', 'lock_version' => 0])
                ->assertForbidden();

            $this->assertSame(0, InstrumentStudentComment::count());
        });
    }

    #[Test]
    public function a_cancelled_instrument_refuses_it(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();
            $this->actingAs($this->user)->post("/instruments/{$instrument->ulid}/cancel", ['reason' => 'Anulado.']);
            $this->assertSame('cancelled', $instrument->fresh()->status->value);

            $this->saveComment($instrument, $one, 'Tarde demais')->assertForbidden();
            $this->assertSame(0, InstrumentStudentComment::count());
        });
    }

    #[Test]
    public function it_works_on_a_completed_correction(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();
            $instrument->forceFill(['status' => 'completed'])->save();

            $this->saveComment($instrument, $one, 'Depois de concluir')->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame(1, InstrumentStudentComment::count());
        });
    }

    #[Test]
    public function an_enrollment_of_another_class_is_a_404(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument] = $this->scenario();
            ['enrollments' => [$foreign]] = $this->scenario('prepared', '7.º B');

            $this->saveComment($instrument, $foreign, 'Outra turma')->assertNotFound();
            // Mesmo com um corpo inválido: a turma decide-se antes da validação (404, nunca 422).
            $this->saveComment($instrument, $foreign, str_repeat('a', InstrumentStudentComment::BODY_MAX_LENGTH + 1))->assertNotFound();
            $this->assertSame(0, InstrumentStudentComment::count());
        });
    }

    #[Test]
    public function a_comment_asks_for_confirmation_before_removing_the_student_from_the_class(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'class' => $class, 'enrollments' => [$one, $two]] = $this->scenario();
            $this->saveComment($instrument, $one, 'Escrito sobre a criança')->assertRedirect();

            $history = app(EnrollmentHistory::class);
            $this->assertSame([], $history->blocking($one));
            $this->assertSame(['observações nos elementos de avaliação'], $history->needsConfirmation($one));
            $this->assertSame([], $history->needsConfirmation($two));

            $this->actingAs($this->user)->delete("/classes/{$class->ulid}/students/{$one->ulid}");
            $this->assertNotNull($one->fresh());
            $this->assertSame(1, InstrumentStudentComment::count());
        });
    }

    #[Test]
    public function the_grid_carries_each_students_comment_and_ulid(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();
            $this->saveComment($instrument, $one, 'Apanhado a copiar na Q2')->assertRedirect();

            $this->actingAs($this->user)->get("/instruments/{$instrument->ulid}")
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('students.0.enrollment_ulid', $one->ulid)
                    ->where('students.0.comment', ['exists' => true, 'lock_version' => 1])
                    ->where('students.1.comment', null));
        });
    }

    #[Test]
    public function the_grid_payload_never_carries_the_comment_text(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();
            $this->saveComment($instrument, $one, 'Apanhado a copiar na Q2')->assertRedirect();

            $response = $this->actingAs($this->user)->get("/instruments/{$instrument->ulid}")->assertOk();

            $this->assertStringNotContainsString('copiar', $response->getContent());
            $response->assertInertia(fn (AssertableInertia $page) => $page->missing('students.0.comment.body'));
        });
    }

    #[Test]
    public function the_teacher_reads_the_text_and_version_on_demand(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one, $two]] = $this->scenario();
            $this->saveComment($instrument, $one, 'Apanhado a copiar na Q2')->assertRedirect();

            $response = $this->actingAs($this->user)->getJson($this->url($instrument, $one))->assertOk();
            $response->assertExactJson(['body' => 'Apanhado a copiar na Q2', 'lock_version' => 1]);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));

            $this->actingAs($this->user)->getJson($this->url($instrument, $two))
                ->assertOk()->assertExactJson(['body' => null, 'lock_version' => 0]);
            $this->assertSame(0, AuditEvent::where('event', 'like', '%comment%viewed%')->count());
        });
    }

    #[Test]
    public function reading_a_cancelled_instruments_comment_still_works(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();
            $this->saveComment($instrument, $one, 'Antes de anular')->assertRedirect();
            $instrument->forceFill(['status' => 'cancelled'])->save();

            $this->actingAs($this->user)->getJson($this->url($instrument, $one))
                ->assertOk()->assertJsonPath('body', 'Antes de anular');
        });
    }

    #[Test]
    public function reading_an_enrollment_of_another_class_is_a_404(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument] = $this->scenario();
            ['enrollments' => [$foreign]] = $this->scenario('prepared', '7.º B');

            $this->actingAs($this->user)->getJson($this->url($instrument, $foreign))->assertNotFound();
        });
    }

    #[Test]
    public function a_user_without_access_to_the_class_cannot_read_the_comment(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();
            $this->saveComment($instrument, $one, 'Privado')->assertRedirect();

            $stranger = User::factory()->create();
            $this->organization->members()->attach($stranger, ['joined_at' => now()]);

            $this->actingAs($stranger)->getJson($this->url($instrument, $one))->assertForbidden();
        });
    }

    #[Test]
    public function an_observer_of_the_class_reads_the_comment_like_the_grid_page_allows(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'class' => $class, 'enrollments' => [$one]] = $this->scenario();
            $this->saveComment($instrument, $one, 'Visível ao observador')->assertRedirect();

            $observer = User::factory()->create();
            $this->organization->members()->attach($observer, ['joined_at' => now()]);
            $class->teachers()->syncWithoutDetaching([$observer->getKey() => ['role' => 'observer']]);

            $this->actingAs($observer)->get("/instruments/{$instrument->ulid}")->assertOk();
            $this->actingAs($observer)->getJson($this->url($instrument, $one))
                ->assertOk()->assertJsonPath('body', 'Visível ao observador');
        });
    }

    #[Test]
    public function another_organizations_comment_is_a_404(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();
            $this->saveComment($instrument, $one, 'Da organização A')->assertRedirect();
            $urlOfA = $this->url($instrument, $one);

            $outsider = User::factory()->create();

            $this->actingAs($outsider)->getJson($urlOfA)->assertNotFound();
        });
    }

    #[Test]
    public function the_comments_page_lists_every_student_with_their_comment_or_null(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one, $two]] = $this->scenario();
            $this->saveComment($instrument, $two, 'Não teve tempo para a Q6')->assertRedirect();

            $this->actingAs($this->user)->get("/instruments/{$instrument->ulid}/comentarios")
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->component('instruments/Comments')
                    ->has('students', 2)
                    ->where('students.0.enrollment_ulid', $one->ulid)
                    ->where('students.0.name', 'Aluno Um')
                    ->where('students.0.class_number', 1)
                    ->where('students.0.comment', null)
                    ->where('students.1.enrollment_ulid', $two->ulid)
                    ->where('students.1.comment', ['body' => 'Não teve tempo para a Q6', 'lock_version' => 1]));
        });
    }

    #[Test]
    public function the_student_page_shows_the_comments_of_this_class_newest_first_and_not_another_classes(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $older, 'class' => $class, 'enrollments' => [$one]] = $this->scenario();
            $newer = app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $older->academic_period_id,
                'instrument_type_id' => $older->instrument_type_id,
                'title' => 'Teste final',
                'applied_on' => '2026-11-20',
                'status' => 'prepared',
                'counts_toward_classification' => true,
                'purpose' => 'summative',
                'total_points' => 100,
            ], [['code' => 'Q1', 'points_possible' => 100]]);

            $this->saveComment($older, $one, 'Primeiro comentário')->assertRedirect();
            $this->saveComment($newer, $one, 'Segundo comentário')->assertRedirect();

            // Another class, another student: never on this student's page.
            ['instrument' => $foreign, 'enrollments' => [$other]] = $this->scenario('prepared', '7.º B');
            $this->saveComment($foreign, $other, 'Comentário de outra turma')->assertRedirect();

            $this->actingAs($this->user)->get("/classes/{$class->ulid}/evolucao/{$one->ulid}")
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->component('student-progress/Show')
                    ->has('instrumentComments', 2)
                    ->where('instrumentComments.0.instrument_title', 'Teste final')
                    ->where('instrumentComments.0.body', 'Segundo comentário')
                    ->where('instrumentComments.0.applied_on', '2026-11-20')
                    ->where('instrumentComments.0.url', route('instruments.comments', $newer->ulid))
                    ->where('instrumentComments.1.body', 'Primeiro comentário'));
        });
    }

    #[Test]
    public function the_student_page_has_no_comments_key_when_there_are_none(): void
    {
        $this->inTenant(function (): void {
            ['class' => $class, 'enrollments' => [$one]] = $this->scenario();

            $this->actingAs($this->user)->get("/classes/{$class->ulid}/evolucao/{$one->ulid}")
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->missing('instrumentComments'));
        });
    }

    /**
     * @return array<string, string>
     */
    /** @return array<string, array{0: string}> */
    public static function preservedTexts(): array
    {
        return [
            'paragraphs' => ["Primeiro parágrafo.\n\n\nSegundo, depois de duas linhas em branco.\n\nTerceiro."],
            'lists' => ["1. Rever a Q2\n2. Falar com o encarregado de educação\n\n- Sublinhou os erros\n• Marcador unicode\n* Asterisco"],
            'accents' => ['Ação, coração, à, ü, ñ, ç, ê, Õ, ão, ÃO'],
            'typography' => ['«citação» “aspas” ‘simples’ – travessão — longo … º ª €'],
            'nbsp_and_tabs' => ["Valor\u{00A0}12\u{00A0}%\tcoluna\tdois\t\u{00A0}fim"],
            'pasted_mix' => ["1.\u{00A0}«Copiou» na Q2 – “duas vezes”:\n\n\t• 1.ª vez: 12 min\n\t• 2.ª vez: ação à vista\n\nCombinado — falar com o EE."],
        ];
    }

    private function readComment(): InstrumentStudentComment
    {
        return InstrumentStudentComment::query()->firstOrFail();
    }

    /**
     * The largest number of 4-byte characters whose SEALED text still fits the TEXT column.
     */
    private function largestFourByteLength(): int
    {
        $low = 1;
        $high = InstrumentStudentComment::BODY_MAX_LENGTH;

        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);

            if (strlen(InstrumentStudentComment::sealBody(str_repeat('😀', $middle))) <= InstrumentStudentComment::BODY_MAX_BYTES) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return $low;
    }

    #[Test]
    #[DataProvider('preservedTexts')]
    public function special_texts_are_kept_exactly_and_read_back_through_show(string $text): void
    {
        $this->inTenant(function () use ($text): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();

            $this->saveComment($instrument, $one, $text)->assertSessionHasNoErrors();

            $this->assertSame($text, $this->readComment()->body);
            $this->actingAs($this->user)->getJson($this->url($instrument, $one))
                ->assertOk()
                ->assertJsonPath('body', $text);
        });
    }

    #[Test]
    public function windows_and_old_mac_line_breaks_are_stored_as_one_line_feed_and_count_once(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();

            $this->saveComment($instrument, $one, "Linha 1\r\nLinha 2\rLinha 3\r\n\r\nFim")->assertSessionHasNoErrors();
            $this->assertSame("Linha 1\nLinha 2\nLinha 3\n\nFim", $this->readComment()->body);

            // 14 998 caracteres em bruto, mas 9 999 depois de normalizados: cabe.
            $this->saveComment($instrument, $one, str_repeat("a\r\n", 4999).'a', 1)->assertSessionHasNoErrors();
            $this->assertSame(str_repeat("a\n", 4999).'a', $this->readComment()->body);
        });
    }

    #[Test]
    public function ten_thousand_plain_portuguese_characters_save_and_read_back_equal(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();

            $prose = '';
            for ($index = 1; mb_strlen($prose) < 10000; $index++) {
                $prose .= "Parágrafo {$index}: o aluno revelou dificuldade na interpretação da questão, mas «corrigiu» o raciocínio – com ajuda – e concluiu a tarefa à segunda tentativa.\n\n";
            }
            $prose = mb_substr($prose, 0, 9999).'x'; // termina em letra: o servidor não apara nada

            $this->assertSame(10000, mb_strlen($prose));
            $this->saveComment($instrument, $one, $prose)->assertSessionHasNoErrors();
            $this->assertSame($prose, $this->readComment()->body);

            $this->saveComment($instrument, $one, $prose.'a', 1)->assertSessionHasErrors('body');
        });
    }

    #[Test]
    public function a_nine_and_a_half_thousand_character_text_survives_an_update_under_lock_version(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();

            $first = mb_substr(str_repeat("Texto de prosa em português, com acentuação: ação, coração.\n", 200), 0, 9500);
            $second = mb_substr(str_repeat("Outra versão extensa «longa» – com mais conteúdo.\n", 300), 0, 9500);

            $this->saveComment($instrument, $one, $first)->assertSessionHasNoErrors();
            $this->saveComment($instrument, $one, $second, 1)->assertSessionHasNoErrors();
            $this->assertSame(rtrim($second), $this->readComment()->body);
            $this->assertSame(2, $this->readComment()->lock_version);

            // Uma segunda janela, ainda na versão 1, não pode passar por cima.
            $this->saveComment($instrument, $one, $first, 1)->assertSessionHasErrors('body');
            $this->assertSame(rtrim($second), $this->readComment()->body);
        });
    }

    #[Test]
    public function ten_thousand_four_byte_characters_are_refused_with_a_clear_message_and_nothing_is_saved(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();

            $response = $this->saveComment($instrument, $one, str_repeat('😀', 10000));

            $response->assertSessionHasErrors(['body' => 'O comentário é demasiado longo para ser guardado com segurança. Encurte-o (emojis e alguns símbolos ocupam mais espaço).']);
            $this->assertSame(0, InstrumentStudentComment::count());
        });
    }

    #[Test]
    public function the_longest_four_byte_text_that_fits_is_saved_and_read_back_and_one_more_is_refused(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();

            $longest = $this->largestFourByteLength();
            $this->assertGreaterThan(8000, $longest);
            $this->assertLessThan(10000, $longest);

            $this->saveComment($instrument, $one, str_repeat('😀', $longest))->assertSessionHasNoErrors();
            $this->assertSame(str_repeat('😀', $longest), $this->readComment()->body);

            // A gravação condicional por SQL (sealBody) também cabe na coluna.
            $this->saveComment($instrument, $one, str_repeat('😀', $longest - 1).'a', 1)->assertSessionHasNoErrors();
            $this->assertSame(str_repeat('😀', $longest - 1).'a', $this->readComment()->body);

            $this->saveComment($instrument, $one, str_repeat('😀', $longest + 1), 2)->assertSessionHasErrors('body');
            $this->assertSame(str_repeat('😀', $longest - 1).'a', $this->readComment()->body);
        });
    }

    #[Test]
    public function the_body_limit_violation_check_agrees_with_the_endpoint(): void
    {
        $longest = $this->largestFourByteLength();

        $this->assertNull(InstrumentStudentComment::bodyLimitViolation(str_repeat('😀', $longest)));
        $this->assertSame('bytes', InstrumentStudentComment::bodyLimitViolation(str_repeat('😀', $longest + 1)));
        $this->assertSame('characters', InstrumentStudentComment::bodyLimitViolation(str_repeat('a', 10001)));
        $this->assertNull(InstrumentStudentComment::bodyLimitViolation(str_repeat('a', 10000)));
    }

    #[Test]
    public function the_text_is_never_rendered_as_html_by_the_readers_of_the_comment(): void
    {
        $this->inTenant(function (): void {
            ['instrument' => $instrument, 'enrollments' => [$one]] = $this->scenario();

            $this->saveComment($instrument, $one, '<script>alert(1)</script> <b>negrito</b>')->assertSessionHasNoErrors();

            // O GET devolve JSON com o texto literal; quem o mostra usa interpolação ({{ }}) e não v-html.
            $this->actingAs($this->user)->getJson($this->url($instrument, $one))
                ->assertJsonPath('body', '<script>alert(1)</script> <b>negrito</b>');
        });
    }
}
