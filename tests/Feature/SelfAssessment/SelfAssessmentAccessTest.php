<?php

namespace Tests\Feature\SelfAssessment;

use App\Models\AuditEvent;
use App\Models\DataExport;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\SelfAssessment;
use App\Models\SelfAssessmentAccess;
use App\Models\SelfAssessmentFilledBy;
use App\Models\SelfAssessmentQuestionRole;
use App\Models\User;
use App\Services\Assessment\SelfAssessmentAccesses;
use App\Services\Assessment\SelfAssessmentTemplateProvider;
use App\Support\Assessment\SelfAssessmentAccessCode;
use App\Support\Assessment\SelfAssessmentCodeAttempts;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;
use ZipArchive;

/**
 * The students' access cards (§15): a personal code and QR, typed at a common address, that
 * opens ONE self-assessment for a short while and closes once it is handed in.
 */
class SelfAssessmentAccessTest extends TestCase
{
    use RefreshDatabase, SubscribesOrganizations;

    private User $teacher;

    private string $classUlid;

    private string $periodUlid;

    /** @var list<string> */
    private array $enrollments;

    /** @var array<string, mixed>|null the form page the «browser» is showing */
    private ?array $openForm = null;

    protected function setUp(): void
    {
        parent::setUp();

        // The clock is fixed before any data is made.
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->subscribeOrganizationTo($this->teacher->personalOrganization(), 'pro');

        [$this->classUlid, $this->periodUlid, $this->enrollments] = $this->asTenant(function (): array {
            $class = SchoolClass::where('label', '7.º A')->firstOrFail();

            return [
                $class->ulid,
                $class->academicYear->periods()->where('sequence', 1)->firstOrFail()->ulid,
                $class->activeEnrollments()->inClassOrder()->get()->pluck('ulid')->all(),
            ];
        });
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

    private function teacherUrl(string $suffix): string
    {
        return "/classes/{$this->classUlid}/self-assessments/{$this->periodUlid}{$suffix}";
    }

    private function issueCards(): void
    {
        $this->actingAs($this->teacher)->post($this->teacherUrl('/cards'))->assertRedirect()->assertSessionHasNoErrors();
        $this->asStudent();
    }

    /** Nobody signed in: what a school computer looks like to a student. */
    private function asStudent(): void
    {
        auth()->logout();
    }

    /**
     * @return array<string, mixed> the teacher's row of this student
     */
    private function row(string $enrollmentUlid): array
    {
        $rows = $this->actingAs($this->teacher)->get($this->teacherUrl('/links'))->assertOk()
            ->viewData('page')['props']['rows'];
        $this->asStudent();

        return collect($rows)->firstWhere('enrollment_ulid', $enrollmentUlid);
    }

    private function codeOf(string $enrollmentUlid): string
    {
        return $this->row($enrollmentUlid)['card']['code'];
    }

    private function enterCode(string $code): TestResponse
    {
        $this->openForm = null;

        return $this->from('/auto')->post('/auto', ['code' => $code]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formProps(): array
    {
        return $this->formPage()['props'];
    }

    /**
     * The form as the browser got it after entering the code. It is served once, so a test
     * that reads it again keeps the first copy, as a browser tab does.
     *
     * @return array<string, mixed>
     */
    private function formPage(): array
    {
        return $this->openForm ??= $this->get('/auto/responder')->assertOk()->viewData('page');
    }

    private function rationaleId(): int
    {
        return $this->asTenant(fn (): int => app(SelfAssessmentTemplateProvider::class)
            ->forClass(SchoolClass::where('ulid', $this->classUlid)->firstOrFail())
            ->questions->firstWhere('role', SelfAssessmentQuestionRole::Rationale)->id);
    }

    private function handIn(string $text): TestResponse
    {
        $props = $this->formProps();

        return $this->from('/auto/responder')->post('/auto/responder', [
            'ticket' => $props['ticket'],
            'template' => $props['template'],
            'revision' => $props['revision'],
            'answers' => [],
            'texts' => [$this->rationaleId() => $text],
        ]);
    }

    private function answerOf(string $enrollmentUlid): ?string
    {
        $rationale = $this->rationaleId();

        return $this->asTenant(function () use ($enrollmentUlid, $rationale): ?string {
            $enrollment = Enrollment::where('ulid', $enrollmentUlid)->firstOrFail();

            return SelfAssessment::where('enrollment_id', $enrollment->id)->first()
                ?->responses()->where('self_assessment_question_id', $rationale)->first()?->text_value;
        });
    }

    private function signedUrl(string $enrollmentUlid): string
    {
        return URL::temporarySignedRoute('self-assessments.public.edit', now()->addDays(7), [
            'classUlid' => $this->classUlid,
            'periodUlid' => $this->periodUlid,
            'enrollmentUlid' => $enrollmentUlid,
        ]);
    }

    private function studentName(string $enrollmentUlid): string
    {
        return $this->asTenant(fn (): string => Enrollment::where('ulid', $enrollmentUlid)->firstOrFail()->student->identity->display_name);
    }

    // ------------------------------------------------------------------ the cards

    #[Test]
    public function opening_the_cards_page_issues_nothing(): void
    {
        $row = $this->row($this->enrollments[0]);

        $this->assertSame('none', $row['access']);
        $this->assertNull($row['card']);
        $this->assertSame(0, $this->asTenant(fn () => SelfAssessmentAccess::count()));
    }

    #[Test]
    public function each_student_gets_a_short_personal_code_with_a_qr_of_the_same_access(): void
    {
        $this->issueCards();

        $codes = [];

        foreach ($this->enrollments as $enrollment) {
            $card = $this->row($enrollment)['card'];
            $codes[] = $card['code'];

            $this->assertMatchesRegularExpression('/^['.SelfAssessmentAccessCode::ALPHABET.']{4}-['.SelfAssessmentAccessCode::ALPHABET.']{4}$/', $card['code']);
            // The code is in the fragment: it is never part of a request line.
            $this->assertStringEndsWith('/auto#'.str_replace('-', '', $card['code']), $card['url']);
            $this->assertStringStartsWith('data:image/svg+xml;base64,', $card['qr']);
            $this->assertSame('22/12/2026, 10:00', $card['valid_until']);
        }

        $this->assertSame($codes, array_unique($codes));
    }

    #[Test]
    public function generating_again_keeps_the_cards_already_in_use(): void
    {
        $this->issueCards();
        $code = $this->codeOf($this->enrollments[0]);

        $this->issueCards();

        $this->assertSame($code, $this->codeOf($this->enrollments[0]));
        $this->assertSame(count($this->enrollments), $this->asTenant(fn () => SelfAssessmentAccess::count()));
    }

    #[Test]
    public function the_code_is_not_stored_readable(): void
    {
        $this->issueCards();
        $code = str_replace('-', '', $this->codeOf($this->enrollments[0]));

        $stored = json_encode(DB::table('self_assessment_accesses')->get());

        $this->assertStringNotContainsString($code, (string) $stored);
    }

    #[Test]
    public function an_observer_sees_the_states_and_never_a_code(): void
    {
        $this->issueCards();
        $observer = User::factory()->create();
        $organization = $this->teacher->personalOrganization();
        $organization->members()->attach($observer, ['joined_at' => now()]);
        $this->asTenant(fn () => SchoolClass::where('ulid', $this->classUlid)->firstOrFail()->teachers()->attach($observer, ['role' => 'observer']));
        $asObserver = fn () => $this->actingAs($observer)->withSession(['organization_id' => $organization->id]);

        $props = $asObserver()->get($this->teacherUrl('/links'))->assertOk()->viewData('page')['props'];

        $this->assertFalse($props['canManage']);
        $this->assertSame([null], collect($props['rows'])->pluck('card')->unique()->values()->all());
        $asObserver()->post($this->teacherUrl('/cards'))->assertForbidden();
        $asObserver()->post($this->teacherUrl("/cards/{$this->enrollments[0]}"))->assertForbidden();
        $asObserver()->delete($this->teacherUrl("/cards/{$this->enrollments[0]}"))->assertForbidden();
        $asObserver()->post($this->teacherUrl("/cards/{$this->enrollments[0]}/reopen"))->assertForbidden();
    }

    #[Test]
    public function a_card_cannot_be_made_for_a_student_of_another_class(): void
    {
        $other = $this->asTenant(function (): string {
            $class = SchoolClass::where('ulid', $this->classUlid)->firstOrFail();
            $elsewhere = $class->replicate(['ulid']);
            $elsewhere->label = '7.º Z';
            $elsewhere->save();

            return Enrollment::create([
                'class_id' => $elsewhere->id,
                'student_id' => $class->enrollments()->firstOrFail()->student_id,
                'class_number' => 1,
                'enrolled_on' => '2026-09-14',
                'status' => 'active',
            ])->ulid;
        });

        $this->actingAs($this->teacher)->post($this->teacherUrl("/cards/{$other}"))->assertNotFound();
        $this->assertSame(0, $this->asTenant(fn () => SelfAssessmentAccess::count()));
    }

    #[Test]
    public function the_base_plan_cannot_issue_cards(): void
    {
        $this->subscribeOrganizationTo($this->teacher->personalOrganization(), 'base');

        $this->actingAs($this->teacher)->post($this->teacherUrl('/cards'))->assertForbidden();
    }

    #[Test]
    public function the_audit_trail_holds_ids_and_counts_never_codes(): void
    {
        $this->issueCards();
        $code = $this->codeOf($this->enrollments[0]);
        $this->actingAs($this->teacher)->post($this->teacherUrl("/cards/{$this->enrollments[0]}"))->assertRedirect();
        $this->actingAs($this->teacher)->delete($this->teacherUrl("/cards/{$this->enrollments[0]}"))->assertRedirect();

        $events = $this->asTenant(fn () => AuditEvent::where('event', 'like', 'self_assessment.access_%')->get());

        $this->assertSame(
            ['self_assessment.access_issued', 'self_assessment.access_reissued', 'self_assessment.access_revoked'],
            $events->pluck('event')->all(),
        );
        $trail = (string) json_encode($events->map->only(['summary', 'properties']));
        $this->assertStringNotContainsString($code, $trail);
        $this->assertStringNotContainsString(str_replace('-', '', $code), $trail);
        $this->assertStringNotContainsString('auto#', $trail);
    }

    // ------------------------------------------------------------------ getting in

    #[Test]
    public function a_code_typed_any_way_opens_that_students_form_and_no_other(): void
    {
        $this->issueCards();
        $code = $this->codeOf($this->enrollments[0]);

        $this->enterCode(' '.strtolower(str_replace('-', ' ', $code)).' ')->assertRedirect('/auto/responder');

        $props = $this->formProps();
        $this->assertSame($this->studentName($this->enrollments[0]), $props['student']);
        $this->assertSame($this->enrollments[0], $props['enrollmentUlid']);
        $this->assertArrayNotHasKey('earlierRounds', $props);
    }

    #[Test]
    public function the_form_needs_a_grant(): void
    {
        $this->issueCards();

        $this->get('/auto/responder')->assertRedirect('/auto');
        $this->post('/auto/responder', ['ticket' => 'x', 'answers' => []])->assertRedirect('/auto');
        $this->assertSame(0, $this->asTenant(fn () => SelfAssessment::count()));
    }

    #[Test]
    public function the_public_pages_are_not_cached(): void
    {
        $this->get('/auto')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    }

    #[Test]
    public function the_entry_page_takes_the_code_off_the_address_bar_before_anything_else_loads(): void
    {
        $head = $this->get('/auto')->assertOk()->getContent();

        $this->assertStringContainsString('window.__selfAssessmentCode', $head);
        $this->assertLessThan(strpos($head, '/build/assets/'), strpos($head, 'window.__selfAssessmentCode'));

        // Only that page: no other page is handed a code from its address.
        $this->get('/')->assertOk()->assertDontSee('__selfAssessmentCode', false);
    }

    #[Test]
    public function every_code_that_does_not_work_is_refused_with_the_same_words(): void
    {
        $this->issueCards();
        $revoked = $this->codeOf($this->enrollments[0]);
        $replaced = $this->codeOf($this->enrollments[1]);
        $this->actingAs($this->teacher)->delete($this->teacherUrl("/cards/{$this->enrollments[0]}"))->assertRedirect();
        $this->actingAs($this->teacher)->post($this->teacherUrl("/cards/{$this->enrollments[1]}"))->assertRedirect();
        $this->asStudent();

        $messages = [];

        foreach (['2222-2222', 'não é um código', $revoked, $replaced] as $code) {
            $this->enterCode($code)->assertRedirect('/auto')->assertSessionHasErrors('code');
            $messages[] = session('errors')->first('code');
        }

        $valid = $this->codeOf($this->enrollments[2]);
        $this->travel(7)->days();
        $this->enterCode($valid)->assertSessionHasErrors('code');
        $messages[] = session('errors')->first('code');

        $this->assertCount(1, array_unique($messages));
        $this->assertNull(session('_old_input.code'));
    }

    #[Test]
    public function a_reissued_card_replaces_the_previous_one(): void
    {
        $this->issueCards();
        $old = $this->codeOf($this->enrollments[0]);
        $this->actingAs($this->teacher)->post($this->teacherUrl("/cards/{$this->enrollments[0]}"))->assertRedirect();
        $this->asStudent();
        $new = $this->codeOf($this->enrollments[0]);

        $this->assertNotSame($old, $new);
        $this->enterCode($old)->assertSessionHasErrors('code');
        $this->enterCode($new)->assertRedirect('/auto/responder');
    }

    #[Test]
    public function revoking_ends_a_grant_already_open(): void
    {
        $this->issueCards();
        $this->enterCode($this->codeOf($this->enrollments[0]))->assertRedirect('/auto/responder');
        $ticket = $this->formProps()['ticket'];

        $this->actingAs($this->teacher)->delete($this->teacherUrl("/cards/{$this->enrollments[0]}"))->assertRedirect();
        $this->asStudent();

        $this->post('/auto/responder', ['ticket' => $ticket, 'answers' => []])->assertRedirect('/auto');
        $this->assertSame(0, $this->asTenant(fn () => SelfAssessment::count()));
        $this->get('/auto/responder')->assertRedirect('/auto');
    }

    #[Test]
    public function the_grant_lasts_a_short_while(): void
    {
        $this->issueCards();
        $this->enterCode($this->codeOf($this->enrollments[0]))->assertRedirect('/auto/responder');

        $ticket = $this->formProps()['ticket'];

        $this->travel(46)->minutes();
        $this->post('/auto/responder', ['ticket' => $ticket, 'answers' => []])->assertRedirect('/auto');
        $this->assertSame(0, $this->asTenant(fn () => SelfAssessment::count()));
    }

    #[Test]
    public function the_form_is_served_only_once_after_the_code(): void
    {
        $this->issueCards();
        $this->enterCode($this->codeOf($this->enrollments[0]))->assertRedirect('/auto/responder');
        $ticket = $this->formProps()['ticket'];

        // A reload, the history, or the address typed by whoever sits down next.
        $this->get('/auto/responder')->assertRedirect('/auto');

        // And that ended the grant: the tab left behind saves nothing.
        $this->post('/auto/responder', ['ticket' => $ticket, 'answers' => []])->assertRedirect('/auto');
        $this->assertSame(0, $this->asTenant(fn () => SelfAssessment::count()));
    }

    #[Test]
    public function after_a_validation_error_the_form_is_served_once_more(): void
    {
        $this->issueCards();
        $this->enterCode($this->codeOf($this->enrollments[0]))->assertRedirect('/auto/responder');
        $ticket = $this->formProps()['ticket'];

        // Refused by the request rules, and refused by the recorder.
        foreach ([['texts' => 'não é uma lista'], ['texts' => [999999 => 'x']]] as $payload) {
            $this->from('/auto/responder')->post('/auto/responder', ['ticket' => $ticket, ...$payload])
                ->assertRedirect('/auto/responder')->assertSessionHasErrors();

            $this->get('/auto/responder')->assertOk();
        }

        $this->get('/auto/responder')->assertRedirect('/auto');
    }

    #[Test]
    public function the_pages_with_codes_or_answers_are_kept_encrypted_and_signing_out_drops_the_key(): void
    {
        $links = $this->actingAs($this->teacher)->get($this->teacherUrl('/links'))->assertOk()->viewData('page');
        $this->assertTrue($links['encryptHistory']);

        $this->post('/logout')->assertRedirect('/');
        $this->assertTrue($this->get('/')->assertOk()->viewData('page')['clearHistory']);
    }

    #[Test]
    public function on_a_shared_computer_the_next_student_never_inherits_the_previous_form(): void
    {
        $this->issueCards();
        $first = $this->codeOf($this->enrollments[0]);
        $second = $this->codeOf($this->enrollments[1]);

        $this->enterCode($first)->assertRedirect('/auto/responder');
        $staleTicket = $this->formProps()['ticket'];

        $this->enterCode($second)->assertRedirect('/auto/responder');
        $this->assertSame($this->studentName($this->enrollments[1]), $this->formProps()['student']);

        // The first student's form, still open in another tab: saved for nobody.
        $this->post('/auto/responder', ['ticket' => $staleTicket, 'answers' => [], 'texts' => [$this->rationaleId() => 'Meu texto.']])
            ->assertRedirect('/auto');
        $this->assertSame(0, $this->asTenant(fn () => SelfAssessment::count()));

        // Arriving at the common address closes whatever was open, and so does «Terminar».
        $this->enterCode($first)->assertRedirect('/auto/responder');
        $this->get('/auto')->assertOk();
        $this->get('/auto/responder')->assertRedirect('/auto');

        $this->enterCode($first);
        $this->post('/auto/terminar')->assertRedirect('/auto');
        $this->get('/auto/responder')->assertRedirect('/auto');
    }

    // ------------------------------------------------------------------ guessing

    #[Test]
    public function repeated_wrong_codes_from_one_address_are_stopped(): void
    {
        $this->issueCards();
        $code = $this->codeOf($this->enrollments[0]);

        for ($attempt = 0; $attempt < SelfAssessmentCodeAttempts::PER_ADDRESS; $attempt++) {
            $this->enterCode('2222-2222')->assertSessionHasErrors('code');
        }

        // Even the right code, from that address, waits.
        $this->enterCode($code)->assertSessionHasErrors('code');
        $this->get('/auto/responder')->assertRedirect('/auto');

        // Another address is not affected.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->enterCode($code)->assertRedirect('/auto/responder');
    }

    #[Test]
    public function two_classes_behind_one_school_address_are_never_throttled(): void
    {
        $this->issueCards();
        $codes = array_map(fn (string $enrollment): string => $this->codeOf($enrollment), array_slice($this->enrollments, 0, 4));

        // 56 students, each mistyping once, and every page of the way.
        for ($student = 0; $student < 56; $student++) {
            $this->get('/auto')->assertOk();
            $this->enterCode('2222-2222')->assertSessionHasErrors('code');
            $this->enterCode($codes[$student % 4])->assertRedirect('/auto/responder');
            $this->get('/auto/responder')->assertOk();
        }
    }

    #[Test]
    public function guessing_from_everywhere_never_stops_an_address_with_a_clean_record(): void
    {
        $this->issueCards();
        $code = $this->codeOf($this->enrollments[0]);
        Log::spy();

        // Wrong codes from all over, about a dozen from each of 250 addresses, and a few more after that.
        $attempts = app(SelfAssessmentCodeAttempts::class);

        for ($failure = 0; $failure < SelfAssessmentCodeAttempts::OVERALL + 100; $failure++) {
            $attempts->failed('198.51.100.'.($failure % 250));
        }

        // Said once, with a number and nothing else.
        Log::shouldHaveReceived('warning')->once()->with(
            'self_assessment.code_guessing_suspected',
            ['wrong_codes' => SelfAssessmentCodeAttempts::OVERALL, 'window_seconds' => SelfAssessmentCodeAttempts::WINDOW_SECONDS],
        );

        // A school that has just sat down gets in.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->enterCode($code)->assertRedirect('/auto/responder');

        // Under suspicion an address that already sent a lot of wrong codes is the one that waits.
        for ($failure = 0; $failure < SelfAssessmentCodeAttempts::UNDER_PRESSURE; $failure++) {
            $attempts->failed('192.0.2.77');
        }

        $this->assertTrue($attempts->exhausted('192.0.2.77'));
        $this->assertFalse($attempts->exhausted('192.0.2.78'));
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.77'])->enterCode($code)->assertSessionHasErrors('code');
    }

    #[Test]
    public function without_suspicion_a_few_wrong_codes_never_stop_an_address(): void
    {
        $attempts = app(SelfAssessmentCodeAttempts::class);

        for ($failure = 0; $failure < SelfAssessmentCodeAttempts::PER_ADDRESS - 1; $failure++) {
            $attempts->failed('192.0.2.50');
        }

        $this->assertFalse($attempts->exhausted('192.0.2.50'));

        $attempts->failed('192.0.2.50');
        $this->assertTrue($attempts->exhausted('192.0.2.50'));

        // Ten minutes later it is let back in.
        $this->travel(SelfAssessmentCodeAttempts::WINDOW_SECONDS + 1)->seconds();
        $this->assertFalse($attempts->exhausted('192.0.2.50'));
    }

    #[Test]
    public function an_ipv6_address_counts_as_its_64_and_changing_the_last_bits_buys_nothing(): void
    {
        $attempts = app(SelfAssessmentCodeAttempts::class);

        for ($failure = 0; $failure < SelfAssessmentCodeAttempts::PER_ADDRESS; $failure++) {
            $attempts->failed('2001:db8:1:2:'.dechex($failure + 1).'::1');
        }

        $this->assertTrue($attempts->exhausted('2001:db8:1:2:ffff:ffff:ffff:ffff'));
        $this->assertFalse($attempts->exhausted('2001:db8:1:3::1'));
    }

    // ------------------------------------------------------------------ expired codes

    #[Test]
    public function a_code_is_erased_a_day_after_it_expires_and_the_row_stays(): void
    {
        $this->issueCards();
        $code = $this->codeOf($this->enrollments[0]);
        $total = SelfAssessmentAccess::withoutGlobalScope('organization')->count();

        // Expired, but only just: still kept for the day.
        $this->travel(SelfAssessmentAccesses::LIFETIME_DAYS * 24 + 23)->hours();
        $this->artisan('self-assessment-codes:prune')->expectsOutputToContain('0 código(s)')->assertSuccessful();
        $this->assertSame($total, SelfAssessmentAccess::withoutGlobalScope('organization')->whereNotNull('code_hash')->whereNotNull('code_encrypted')->count());

        // A card issued now is in use, and stays so.
        $this->actingAs($this->teacher)->post($this->teacherUrl("/cards/{$this->enrollments[1]}"))->assertRedirect();
        $this->asStudent();
        $kept = $this->codeOf($this->enrollments[1]);

        $this->travel(2)->hours();
        $this->artisan('self-assessment-codes:prune')->expectsOutputToContain(($total - 1).' código(s)')->assertSuccessful();

        $rows = SelfAssessmentAccess::withoutGlobalScope('organization')->get();
        $this->assertCount($total, $rows);
        $this->assertCount(1, $rows->filter(fn (SelfAssessmentAccess $access): bool => $access->code_hash !== null));
        $this->assertTrue($rows->every(fn (SelfAssessmentAccess $access): bool => $access->code_hash !== null || ($access->code_encrypted === null && $access->expires_at !== null)));

        // An erased code refuses, with the same words as any other; the one in use still opens.
        $this->enterCode($code)->assertSessionHasErrors('code');
        $this->enterCode($kept)->assertRedirect('/auto/responder');

        // The old signed link stays dead, because the row stays.
        $this->get($this->signedUrl($this->enrollments[0]))->assertRedirect('/auto')->assertSessionHas('self_assessment_notice');

        // The teacher sees an expired card, and can issue another.
        $this->assertSame('expired', $this->row($this->enrollments[0])['access']);
        $this->actingAs($this->teacher)->post($this->teacherUrl("/cards/{$this->enrollments[0]}"))->assertRedirect();
        $this->asStudent();
        $this->assertSame('active', $this->row($this->enrollments[0])['access']);
    }

    #[Test]
    public function erasing_expired_codes_is_idempotent_and_audited_with_counts_only(): void
    {
        $this->issueCards();
        $code = $this->codeOf($this->enrollments[0]);
        $total = SelfAssessmentAccess::withoutGlobalScope('organization')->count();

        $this->travel(9)->days();
        $this->artisan('self-assessment-codes:prune')->assertSuccessful();
        $this->artisan('self-assessment-codes:prune')->expectsOutputToContain('0 código(s)')->assertSuccessful();

        $events = AuditEvent::withoutGlobalScopes()->where('event', 'self_assessment.expired_codes_erased')->get();
        $this->assertCount(1, $events);
        $this->assertSame($total, $events->first()->properties['cards']);
        $this->assertNull($events->first()->causer_id);

        $trail = (string) json_encode($events->map->only(['summary', 'properties']));
        $this->assertStringNotContainsString($code, $trail);
        $this->assertStringNotContainsString(str_replace('-', '', $code), $trail);
    }

    #[Test]
    public function a_revoked_card_and_a_card_with_no_code_are_left_as_they_are(): void
    {
        $this->issueCards();
        $this->actingAs($this->teacher)->delete($this->teacherUrl("/cards/{$this->enrollments[0]}"))->assertRedirect();
        $before = SelfAssessmentAccess::withoutGlobalScope('organization')->orderBy('id')->get(['id', 'revoked_at', 'expires_at', 'reopened_at'])->toArray();

        $this->travel(30)->days();
        $this->artisan('self-assessment-codes:prune')->assertSuccessful();

        $after = SelfAssessmentAccess::withoutGlobalScope('organization')->orderBy('id')->get(['id', 'revoked_at', 'expires_at', 'reopened_at'])->toArray();
        $this->assertSame($before, $after);
    }

    // ------------------------------------------------------------------ handed in

    #[Test]
    public function once_handed_in_the_public_side_only_says_so(): void
    {
        $this->issueCards();
        $code = $this->codeOf($this->enrollments[0]);
        $signed = $this->signedUrl($this->enrollments[0]);
        $this->enterCode($code);
        $ticket = $this->formProps()['ticket'];

        $this->handIn('Correu bem.')->assertRedirect('/auto/entregue');

        $done = $this->get('/auto/entregue')->assertOk()->viewData('page');
        $this->assertSame('self-assessments/PublicDone', $done['component']);
        $this->assertArrayNotHasKey('student', $done['props']);
        $this->assertArrayNotHasKey('questions', $done['props']);

        // The grant is gone, the code only confirms, and nothing can be changed.
        $this->get('/auto/responder')->assertRedirect('/auto');
        $this->enterCode($code)->assertRedirect('/auto/entregue');
        $this->get('/auto/responder')->assertRedirect('/auto');
        $this->post('/auto/responder', ['ticket' => $ticket, 'answers' => [], 'texts' => [$this->rationaleId() => 'Outra coisa.']]);
        $this->get($signed)->assertRedirect('/auto');
        $this->post($signed, ['answers' => [], 'texts' => [$this->rationaleId() => 'Outra coisa.']])->assertRedirect('/auto');

        $this->assertSame('Correu bem.', $this->answerOf($this->enrollments[0]));
        $this->assertSame('answered', $this->row($this->enrollments[0])['state']);
    }

    #[Test]
    public function what_the_teacher_recorded_is_never_shown_to_the_student(): void
    {
        $signed = $this->signedUrl($this->enrollments[0]);

        $this->actingAs($this->teacher)->post($this->teacherUrl("/{$this->enrollments[0]}"), [
            'answers' => [], 'texts' => [$this->rationaleId() => 'Dito na entrevista.'],
        ])->assertSessionHasNoErrors();
        $this->asStudent();

        // Old link, no card yet.
        $this->get($signed)->assertRedirect('/auto/entregue');
        $this->post($signed, ['answers' => [], 'texts' => [$this->rationaleId() => 'Reescrito.']])->assertRedirect('/auto');
        $this->assertSame('Dito na entrevista.', $this->answerOf($this->enrollments[0]));

        // And no card is generated for somebody who has answered.
        $this->issueCards();
        $this->assertSame('none', $this->row($this->enrollments[0])['access']);
    }

    #[Test]
    public function reopening_keeps_the_answers_and_the_next_hand_in_closes_it_again(): void
    {
        $this->issueCards();
        $old = $this->codeOf($this->enrollments[0]);
        $this->enterCode($old);
        $this->handIn('Primeira versão.')->assertRedirect('/auto/entregue');
        $before = $this->asTenant(fn () => SelfAssessment::with('responses')->firstOrFail()->toArray());

        $this->actingAs($this->teacher)->post($this->teacherUrl("/cards/{$this->enrollments[0]}/reopen"))->assertSessionHasNoErrors();
        $this->asStudent();

        // Reopening writes nothing on the self-assessment.
        $this->assertSame($before, $this->asTenant(fn () => SelfAssessment::with('responses')->firstOrFail()->toArray()));

        $row = $this->row($this->enrollments[0]);
        $this->assertSame('reopened', $row['state']);
        $this->assertNotSame($old, $row['card']['code']);
        $this->enterCode($old)->assertSessionHasErrors('code');

        $this->enterCode($row['card']['code'])->assertRedirect('/auto/responder');
        $texts = collect($this->formProps()['questions'])->pluck('answer_text', 'id');
        $this->assertSame('Primeira versão.', $texts[$this->rationaleId()]);

        $this->handIn('Segunda versão.')->assertRedirect('/auto/entregue');
        $this->assertSame('Segunda versão.', $this->answerOf($this->enrollments[0]));
        $this->assertSame('answered', $this->row($this->enrollments[0])['state']);
        $this->enterCode($row['card']['code'])->assertRedirect('/auto/entregue');
    }

    #[Test]
    public function a_save_by_the_teacher_closes_a_reopening(): void
    {
        $this->issueCards();
        $this->enterCode($this->codeOf($this->enrollments[0]));
        $this->handIn('Do aluno.');
        $this->actingAs($this->teacher)->post($this->teacherUrl("/cards/{$this->enrollments[0]}/reopen"))->assertSessionHasNoErrors();
        $this->actingAs($this->teacher)->post($this->teacherUrl("/{$this->enrollments[0]}"), ['answers' => []])->assertSessionHasNoErrors();
        $this->asStudent();

        $row = $this->row($this->enrollments[0]);
        $this->assertSame('answered', $row['state']);
        $this->enterCode($row['card']['code'])->assertRedirect('/auto/entregue');
    }

    #[Test]
    public function only_an_answered_self_assessment_can_be_reopened(): void
    {
        $this->actingAs($this->teacher)->post($this->teacherUrl("/cards/{$this->enrollments[0]}/reopen"))->assertSessionHasErrors('card');
    }

    #[Test]
    public function the_student_is_recorded_as_the_author_without_a_causer(): void
    {
        $this->issueCards();
        $code = $this->codeOf($this->enrollments[0]);
        $this->enterCode($code);
        $this->handIn('Texto pessoal do aluno.');

        $assessment = $this->asTenant(fn () => SelfAssessment::firstOrFail());
        $this->assertSame(SelfAssessmentFilledBy::Student, $assessment->filled_by);

        $event = $this->asTenant(fn () => AuditEvent::where('event', 'self_assessment.submitted_by_student')->sole());
        $this->assertNull($event->causer_id);
        $this->assertSame('student_access_code', $event->properties['origin']);
        $trail = (string) json_encode($event->only(['summary', 'properties']));
        $this->assertStringNotContainsString(str_replace('-', '', $code), $trail);
        $this->assertStringNotContainsString('Texto pessoal', $trail);
    }

    // ------------------------------------------------------------------ the old links

    #[Test]
    public function an_old_signed_link_works_only_until_a_card_exists(): void
    {
        $issued = $this->signedUrl($this->enrollments[0]);
        $revoked = $this->signedUrl($this->enrollments[1]);
        $this->get($issued)->assertRedirect('/auto/responder');

        $this->actingAs($this->teacher)->post($this->teacherUrl("/cards/{$this->enrollments[0]}"))->assertRedirect();
        // Revoking alone is enough, even if there never was a card.
        $this->actingAs($this->teacher)->delete($this->teacherUrl("/cards/{$this->enrollments[1]}"))->assertRedirect();
        $this->asStudent();

        foreach ([$issued, $revoked] as $url) {
            $this->get($url)->assertRedirect('/auto');
            $this->post($url, ['answers' => []])->assertRedirect('/auto');
        }

        $this->assertSame(0, $this->asTenant(fn () => SelfAssessment::count()));
    }

    #[Test]
    public function an_old_signed_link_opens_the_same_grant_and_the_form_is_served_once(): void
    {
        $signed = $this->signedUrl($this->enrollments[0]);

        // The link itself draws nothing: it leads to the form, as a code does.
        $this->get($signed)->assertRedirect('/auto/responder');
        $props = $this->formProps();
        $this->assertSame($this->studentName($this->enrollments[0]), $props['student']);
        $this->assertSame('/auto/responder', $props['submitUrl']);
        $this->assertSame(45 * 60, $props['expiresInSeconds']);
        $this->assertTrue($this->openForm['encryptHistory']);

        // Reload or history: not served again, and the tab left behind saves nothing.
        $this->get('/auto/responder')->assertRedirect('/auto');
        $this->post('/auto/responder', ['ticket' => $props['ticket'], 'answers' => []])->assertRedirect('/auto');
        $this->assertSame(0, $this->asTenant(fn () => SelfAssessment::count()));

        // The link, followed again while nothing was handed in, works again.
        $this->openForm = null;
        $this->get($signed)->assertRedirect('/auto/responder');
        $this->handIn('Pela ligação.')->assertRedirect('/auto/entregue');

        $this->assertSame('Pela ligação.', $this->answerOf($this->enrollments[0]));
        $event = $this->asTenant(fn () => AuditEvent::where('event', 'self_assessment.submitted_by_student')->sole());
        $this->assertSame('student_public_link', $event->properties['origin']);

        // Handed in: the link only says so, and the sent form cannot be sent again.
        $this->get($signed)->assertRedirect('/auto/entregue');
        $this->get('/auto/responder')->assertRedirect('/auto');
        $this->post('/auto/responder', ['ticket' => $props['ticket'], 'answers' => [], 'texts' => [$this->rationaleId() => 'Outra.']])
            ->assertRedirect('/auto');
        $this->assertSame('Pela ligação.', $this->answerOf($this->enrollments[0]));
    }

    #[Test]
    public function posting_straight_to_an_old_link_saves_nothing(): void
    {
        $this->post($this->signedUrl($this->enrollments[0]), ['answers' => [], 'texts' => [$this->rationaleId() => 'Direto.']])
            ->assertRedirect('/auto')
            ->assertSessionHas('self_assessment_notice');

        $this->assertSame(0, $this->asTenant(fn () => SelfAssessment::count()));
    }

    #[Test]
    public function the_grant_of_a_link_is_as_short_and_never_outlasts_the_link(): void
    {
        $this->get($this->signedUrl($this->enrollments[0]))->assertRedirect('/auto/responder');
        $ticket = $this->formProps()['ticket'];
        $this->travel(46)->minutes();
        $this->post('/auto/responder', ['ticket' => $ticket, 'answers' => []])->assertRedirect('/auto');

        $signed = $this->signedUrl($this->enrollments[0]);
        $this->travel(7 * 24 * 60 - 10)->minutes();
        $this->openForm = null;
        $this->get($signed)->assertRedirect('/auto/responder');
        $this->assertSame(10 * 60, $this->formProps()['expiresInSeconds']);
        $ticket = $this->formProps()['ticket'];
        $this->travel(11)->minutes();
        $this->post('/auto/responder', ['ticket' => $ticket, 'answers' => []])->assertRedirect('/auto');

        $this->assertSame(0, $this->asTenant(fn () => SelfAssessment::count()));
    }

    #[Test]
    public function a_card_made_while_the_form_of_a_link_is_open_closes_it(): void
    {
        $this->get($this->signedUrl($this->enrollments[0]))->assertRedirect('/auto/responder');
        $this->formProps();

        $this->actingAs($this->teacher)->post($this->teacherUrl("/cards/{$this->enrollments[0]}"))->assertRedirect();
        $this->asStudent();

        $this->handIn('Tarde demais.')->assertRedirect('/auto');
        $this->assertSame(0, $this->asTenant(fn () => SelfAssessment::count()));
    }

    // ------------------------------------------------- the teacher records while a form is open

    #[Test]
    public function what_the_teacher_records_while_the_form_is_open_is_neither_shown_nor_overwritten(): void
    {
        $this->issueCards();
        $signed = $this->signedUrl($this->enrollments[1]);
        $code = $this->codeOf($this->enrollments[0]);

        foreach ([
            0 => fn () => $this->enterCode($code),
            1 => function () use ($signed): void {
                $this->openForm = null;
                $this->actingAs($this->teacher)->delete($this->teacherUrl("/cards/{$this->enrollments[1]}"));
                $this->asTenant(fn () => SelfAssessmentAccess::query()
                    ->whereRelation('enrollment', 'ulid', $this->enrollments[1])->delete());
                $this->asStudent();
                $this->get($signed)->assertRedirect('/auto/responder');
            },
        ] as $index => $open) {
            $open();
            $ticket = $this->formProps()['ticket'];

            // A validation error first: the form has one more pass to be served.
            $this->from('/auto/responder')->post('/auto/responder', ['ticket' => $ticket, 'texts' => 'x'])->assertSessionHasErrors();

            $this->actingAs($this->teacher)->post($this->teacherUrl("/{$this->enrollments[$index]}"), [
                'answers' => [], 'texts' => [$this->rationaleId() => 'Dito na entrevista.'],
            ])->assertSessionHasNoErrors();
            $this->asStudent();

            // The pass does not show what the teacher wrote, nor does the open form replace it.
            $this->get('/auto/responder')->assertRedirect('/auto/entregue');
            $this->handIn('Por cima.')->assertRedirect('/auto');
            $this->assertSame('Dito na entrevista.', $this->answerOf($this->enrollments[$index]));
        }
    }

    #[Test]
    public function the_teachers_cards_page_is_not_kept_by_the_browser(): void
    {
        $this->actingAs($this->teacher)->get($this->teacherUrl('/links'))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    // ------------------------------------------------------------- who is let in

    #[Test]
    public function an_archived_class_lets_nobody_in(): void
    {
        $this->issueCards();
        $code = $this->codeOf($this->enrollments[0]);
        $this->enterCode($code);
        $ticket = $this->formProps()['ticket'];
        $signed = $this->signedUrl($this->enrollments[1]);

        $this->asTenant(fn () => SchoolClass::where('ulid', $this->classUlid)->firstOrFail()->forceFill(['archived_at' => now()])->save());

        $this->get('/auto/responder')->assertRedirect('/auto');
        $this->post('/auto/responder', ['ticket' => $ticket, 'answers' => []])->assertRedirect('/auto');
        $this->enterCode($code)->assertSessionHasErrors('code');
        $this->get($signed)->assertNotFound();
        $this->assertSame(0, $this->asTenant(fn () => SelfAssessment::count()));
    }

    #[Test]
    public function a_student_who_left_is_not_let_in(): void
    {
        $this->issueCards();
        $code = $this->codeOf($this->enrollments[0]);

        $this->asTenant(fn () => Enrollment::where('ulid', $this->enrollments[0])->firstOrFail()
            ->forceFill(['status' => 'left', 'left_on' => '2026-12-14'])->save());

        $this->enterCode($code)->assertSessionHasErrors('code');
    }

    #[Test]
    public function losing_the_module_closes_the_cards(): void
    {
        $this->issueCards();
        $code = $this->codeOf($this->enrollments[0]);

        $this->subscribeOrganizationTo($this->teacher->personalOrganization(), 'base');

        $this->enterCode($code)->assertSessionHasErrors('code');
    }

    // ------------------------------------------------------------------ retention

    #[Test]
    public function removing_a_student_from_the_class_removes_the_access(): void
    {
        $this->actingAs($this->teacher)->post("/classes/{$this->classUlid}/students", ['name' => 'Rita Enganada', 'enrolled_on' => '2026-12-01'])
            ->assertSessionHasNoErrors();
        $enrollment = $this->asTenant(fn () => Enrollment::query()->latest('id')->firstOrFail());
        $this->actingAs($this->teacher)->post($this->teacherUrl("/cards/{$enrollment->ulid}"))->assertSessionHasNoErrors();
        $this->assertSame(1, $this->asTenant(fn () => SelfAssessmentAccess::count()));

        $this->actingAs($this->teacher)->delete("/classes/{$this->classUlid}/students/{$enrollment->ulid}")->assertRedirect();

        $this->assertNull($this->asTenant(fn () => Enrollment::find($enrollment->id)));
        $this->assertSame(0, $this->asTenant(fn () => SelfAssessmentAccess::count()));
    }

    #[Test]
    public function the_personal_export_carries_no_codes(): void
    {
        Storage::fake('local');
        $this->issueCards();
        $code = $this->codeOf($this->enrollments[0]);
        $hashes = $this->asTenant(fn () => SelfAssessmentAccess::query()->pluck('code_hash')->all());

        $this->actingAs($this->teacher)->post('/data-exports')->assertRedirect()->assertSessionHasNoErrors();
        $export = DataExport::withoutGlobalScope('organization')->latest('id')->firstOrFail();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($export->disk_path)));
        $this->assertNotFalse($zip->getFromName('backup-lapis.json'));

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $contents = (string) $zip->getFromIndex($index);

            foreach ([$code, str_replace('-', '', $code), 'self_assessment_accesses', 'code_hash', 'code_encrypted', ...$hashes] as $needle) {
                $this->assertStringNotContainsString($needle, $contents, (string) $zip->getNameIndex($index));
            }
        }

        $zip->close();
    }
}
