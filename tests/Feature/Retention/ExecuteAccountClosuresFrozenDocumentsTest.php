<?php

namespace Tests\Feature\Retention;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\AcademicPeriod;
use App\Models\AssessmentProfileVersion;
use App\Models\AuditEvent;
use App\Models\ClassificationScope;
use App\Models\Enrollment;
use App\Models\EvaluationSheetExport;
use App\Models\InterimAssessment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Support\Hashing\CanonicalPayload;
use App\Support\Retention\RetentionPolicy;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Cache\ArrayStore;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O encerramento de uma conta pessoal passa a reduzir também os documentos congelados que
 * copiam o nome dos alunos: as pautas guardadas (e o ficheiro de cada exportação), as
 * avaliações intercalares, as leituras dos momentos de consolidação e as pré-visualizações de
 * impacto das mudanças de perfil e das reassociações de domínios.
 *
 * Os documentos semeados seguem a forma que os escritores reais produzem (CaptureEvaluationSheet,
 * BuildStatisticsSnapshot, CaptureYearSynthesis, ProposalImpactPreview), com uma marca ASCII por
 * organização — o JSON guardado escapa os acentos, e uma marca acentuada podia esconder-se.
 */
class ExecuteAccountClosuresFrozenDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private const SHEET_FILE_BYTES = 'grelha-inovar';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    /** O pedido foi feito há a janela inteira mais `$daysOverdue` dias: está devida há tantos dias. */
    private function closedDaysAgo(User $user, int $daysOverdue): User
    {
        $days = app(RetentionPolicy::class)->personalAccountClosureDays();

        $user->forceFill([
            'closure_requested_at' => now()->subDays($days + $daysOverdue)->subMinute(),
            'scheduled_deletion_at' => now()->subDays($daysOverdue),
        ])->save();

        return $user->refresh();
    }

    private function closedLongAgo(User $user): User
    {
        $days = app(RetentionPolicy::class)->personalAccountClosureDays();

        $user->forceFill([
            'closure_requested_at' => now()->subDays($days + 1),
            'scheduled_deletion_at' => now()->subDay(),
        ])->save();

        return $user->refresh();
    }

    #[Test]
    public function the_frozen_documents_of_the_personal_account_keep_the_rows_and_lose_the_names(): void
    {
        $user = User::factory()->create();
        $personal = $user->personalOrganization();
        $seeded = $this->seedFrozenDocuments($personal, $user, 'PESSOAL');
        $basisBefore = DB::table('assessment_moments')->where('id', $seeded['moment'])->value('basis');

        $this->closedLongAgo($user);
        $removed = app(AnonymiseClosedAccount::class)->execute($user);

        $this->assertStringNotContainsString('PESSOAL-', $this->storedDocuments($personal));

        $this->assertSame(1, $removed['evaluation_sheet_files']);
        $this->assertSame(2, $removed['evaluation_sheet_payloads']);
        $this->assertSame(1, $removed['interim_assessment_snapshots']);
        $this->assertSame(1, $removed['assessment_moment_documents']);
        $this->assertSame(1, $removed['profile_migration_previews']);
        $this->assertSame(1, $removed['domain_reassociation_previews']);
        $this->assertSame(1, $removed['assessment_moment_reasons']);
        $this->assertSame(1, $removed['profile_migration_reasons']);
        $this->assertSame(1, $removed['domain_reassociation_reasons']);

        // OS MOTIVOS passam ao marcador onde havia texto; onde não havia, ficam nulos.
        $rectification = DB::table('assessment_moments')->where('id', $seeded['rectification'])->first();
        $this->assertNotNull($rectification);
        $this->assertSame(AnonymiseClosedAccount::ERASED_TEXT, $rectification->rectification_reason);
        $this->assertSame(AnonymiseClosedAccount::ERASED_TEXT, $rectification->annulment_reason);
        $this->assertSame('annulled', $rectification->status);
        $this->assertNull(DB::table('assessment_moments')->where('id', $seeded['moment'])->value('rectification_reason'));
        $this->assertNull(DB::table('assessment_moments')->where('id', $seeded['moment'])->value('annulment_reason'));
        $this->assertSame(AnonymiseClosedAccount::ERASED_TEXT, DB::table('class_profile_migrations')->where('organization_id', $personal->getKey())->value('reason'));
        $this->assertSame(AnonymiseClosedAccount::ERASED_TEXT, DB::table('class_domain_reassociations')->where('organization_id', $personal->getKey())->value('reason'));

        // A PAUTA EXPORTADA: o ficheiro saiu, o caminho também; a linha e o que não é de
        // ninguém ficam, e o documento reduzido continua íntegro.
        Storage::disk('local')->assertMissing($seeded['sheet_file']);
        $sheet = DB::table('evaluation_sheet_exports')->where('id', $seeded['inovar_sheet'])->first();
        $this->assertNotNull($sheet);
        $this->assertNull($sheet->file_path);
        $this->assertNull($sheet->file_checksum);
        $this->assertNull($sheet->original_extension);
        $this->assertSame(2, (int) $sheet->warning_count);
        $payload = $this->decoded($sheet->payload);
        $this->assertTrue($payload['erased']);
        $this->assertSame([], $payload['students']);
        $this->assertSame([], $payload['warnings']);
        $this->assertSame('Conta encerrada', $payload['author']['name']);
        $this->assertSame('7.º A', $payload['class']['label']);
        $this->assertSame('1.º Semestre', $payload['period']['label']);
        $this->assertSame('Leitura', $payload['domains'][0]['name']);
        $this->assertArrayNotHasKey('reading', $payload);
        $this->assertSame(CanonicalPayload::hash($payload), $sheet->payload_hash);

        $exported = app(CurrentOrganization::class)->runFor($personal, fn () => EvaluationSheetExport::query()->findOrFail($seeded['inovar_sheet']));
        $this->assertTrue($exported->isIntact());
        $this->assertTrue($exported->inovarFileUnavailable());

        // A INTERCALAR: ficam os números da turma, saem os alunos e a nota.
        $interim = DB::table('interim_assessments')->where('id', $seeded['interim'])->first();
        $this->assertNotNull($interim);
        $this->assertNull($interim->note);
        $this->assertSame('Avaliação intercalar — 1.º Semestre', $interim->name);
        $snapshot = $this->decoded($interim->snapshot);
        $this->assertTrue($snapshot['erased']);
        $this->assertSame([], $snapshot['students']);
        $this->assertSame(['students_total' => 1], $snapshot['summary']);
        $this->assertSame(CanonicalPayload::hash($snapshot), $interim->snapshot_hash);
        $this->assertTrue(app(CurrentOrganization::class)->runFor($personal, fn () => InterimAssessment::query()->findOrFail($seeded['interim']))->isIntact());

        // O MOMENTO: a leitura e a síntese reduzidas, com o hash recalculado; a fundamentação fica.
        $moment = DB::table('assessment_moments')->where('id', $seeded['moment'])->first();
        $this->assertNotNull($moment);
        $statistics = $this->decoded($moment->statistics);
        $synthesis = $this->decoded($moment->synthesis);
        $this->assertSame([], $statistics['students']);
        $this->assertSame([], $synthesis['students']);
        $this->assertSame([['label' => '1.º Semestre', 'weight_percent' => '100']], $synthesis['units']);
        $this->assertSame(CanonicalPayload::hash($statistics), $moment->statistics_hash);
        $this->assertSame(CanonicalPayload::hash($synthesis), $moment->synthesis_hash);
        $this->assertSame($basisBefore, $moment->basis);

        // AS PRÉ-VISUALIZAÇÕES: o nome passa ao marcador, os valores ficam.
        foreach (['class_profile_migrations', 'class_domain_reassociations'] as $table) {
            $preview = $this->decoded(DB::table($table)->where('organization_id', $personal->getKey())->value('impact_preview'));
            $this->assertSame(AnonymiseClosedAccount::ERASED_STUDENT_NAME, $preview['rows'][0]['name'], $table);
            $this->assertSame(12, $preview['rows'][0]['class_number'], $table);
            $this->assertSame('60', $preview['rows'][0]['cells'][0]['after'], $table);
            $this->assertSame(1, $preview['affected_enrollment_count'], $table);
        }
    }

    #[Test]
    public function another_personal_account_and_an_institution_keep_their_documents_and_files(): void
    {
        $user = User::factory()->create();
        $this->seedFrozenDocuments($user->personalOrganization(), $user, 'PESSOAL');

        $stranger = User::factory()->create();
        $strangerSeeded = $this->seedFrozenDocuments($stranger->personalOrganization(), $stranger, 'OUTRA');

        $institution = Organization::factory()->institutional()->withMember($user)->create();
        $schoolSeeded = $this->seedFrozenDocuments($institution, $user, 'ESCOLA');

        $this->closedLongAgo($user);
        $this->artisan('retention:execute')->assertSuccessful();

        $this->assertNotNull($user->refresh()->anonymized_at);

        foreach (['OUTRA' => [$stranger->personalOrganization(), $strangerSeeded], 'ESCOLA' => [$institution, $schoolSeeded]] as $marker => [$organization, $seeded]) {
            $documents = $this->storedDocuments($organization);

            foreach (['ALUNO', 'AUTOR', 'NOTA-INTERCALAR', 'MOTIVO-RETIFICACAO', 'MOTIVO-ANULACAO', 'MOTIVO-PERFIL', 'MOTIVO-DOMINIOS'] as $text) {
                $this->assertStringContainsString("{$marker}-{$text}", $documents, "{$marker}: {$text} não podia ter sido tocado.");
            }

            Storage::disk('local')->assertExists($seeded['sheet_file']);
            $this->assertSame($seeded['sheet_file'], DB::table('evaluation_sheet_exports')->where('id', $seeded['inovar_sheet'])->value('file_path'));
        }
    }

    #[Test]
    public function running_the_closure_again_rewrites_nothing_and_counts_nothing(): void
    {
        $user = User::factory()->create();
        $personal = $user->personalOrganization();
        $this->seedFrozenDocuments($personal, $user, 'PESSOAL');
        $this->closedLongAgo($user);

        app(AnonymiseClosedAccount::class)->execute($user);
        $first = $this->storedDocuments($personal);

        $again = app(AnonymiseClosedAccount::class)->execute($user->refresh());

        foreach (['evaluation_sheet_files', 'evaluation_sheet_payloads', 'interim_assessment_snapshots', 'assessment_moment_documents', 'profile_migration_previews', 'domain_reassociation_previews', 'assessment_moment_reasons', 'profile_migration_reasons', 'domain_reassociation_reasons'] as $key) {
            $this->assertSame(0, $again[$key], $key);
        }

        $this->assertSame($first, $this->storedDocuments($personal));
    }

    #[Test]
    public function a_sheet_file_that_refuses_to_go_keeps_the_account_due_and_the_next_run_finishes_it(): void
    {
        $user = User::factory()->create();
        $personal = $user->personalOrganization();
        $seeded = $this->seedFrozenDocuments($personal, $user, 'PESSOAL');
        $this->closedLongAgo($user);

        // Outra conta do mesmo lote, sem problema nenhum.
        $other = User::factory()->create();
        $otherSeeded = $this->seedFrozenDocuments($other->personalOrganization(), $other, 'OUTRA');
        $this->closedLongAgo($other);

        $before = $this->storedDocuments($personal);
        $working = $this->refuseToDelete([$seeded['sheet_file']]);
        Log::spy();

        $this->artisan('retention:execute')
            ->expectsOutputToContain('evaluation_sheet_files_failed=1')
            ->assertFailed();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'pauta exportada')
                && ($context['evaluation_sheet_export_id'] ?? null) === $seeded['inovar_sheet']
                // A classe da exceção, para o diagnóstico; nunca a mensagem nem o caminho.
                && ($context['error'] ?? null) === \RuntimeException::class
                && ! in_array($seeded['sheet_file'], $context, true))
            ->once();

        // A conta não foi anonimizada e continua devida: nada na base de dados mudou.
        $this->assertNull($user->refresh()->anonymized_at);
        $this->assertTrue(app(AnonymiseClosedAccount::class)->isDue($user));
        Storage::disk('local')->assertExists($seeded['sheet_file']);
        $this->assertSame($before, $this->storedDocuments($personal));
        $this->assertSame(1, DB::table('student_identities')->where('organization_id', $personal->getKey())->count());

        // A outra conta do lote foi encerrada na mesma passagem.
        $this->assertNotNull($other->refresh()->anonymized_at);
        Storage::disk('local')->assertMissing($otherSeeded['sheet_file']);
        $this->assertStringNotContainsString('OUTRA-', $this->storedDocuments($other->personalOrganization()));

        // O disco volta a aceitar: a passagem seguinte conclui.
        Storage::set('local', $working);
        $this->artisan('retention:execute')
            ->expectsOutputToContain('evaluation_sheet_files_failed=0')
            ->assertSuccessful();

        $this->assertNotNull($user->refresh()->anonymized_at);
        Storage::disk('local')->assertMissing($seeded['sheet_file']);
        $this->assertNull(DB::table('evaluation_sheet_exports')->where('id', $seeded['inovar_sheet'])->value('file_path'));
        $this->assertStringNotContainsString('PESSOAL-', $this->storedDocuments($personal));
        $this->assertSame(0, DB::table('student_identities')->where('organization_id', $personal->getKey())->count());
    }

    #[Test]
    public function a_student_photo_that_refuses_to_go_keeps_the_account_due_and_the_next_run_finishes_it(): void
    {
        $user = User::factory()->create();
        $personal = $user->personalOrganization();
        $this->seedFrozenDocuments($personal, $user, 'PESSOAL');
        $photo = 'student-photos/'.Str::ulid().'.jpg';
        Storage::disk('local')->put($photo, 'fotografia');
        DB::table('student_identities')->where('organization_id', $personal->getKey())->update(['photo_path' => $photo]);
        $this->closedLongAgo($user);

        $working = $this->refuseToDelete([$photo]);

        $this->artisan('retention:execute')
            ->expectsOutputToContain('student_photos_failed=1')
            ->assertFailed();

        // O caminho da fotografia vive na identidade: a identidade ficou, e a fotografia também.
        $this->assertNull($user->refresh()->anonymized_at);
        $this->assertTrue(app(AnonymiseClosedAccount::class)->isDue($user));
        Storage::disk('local')->assertExists($photo);
        $this->assertSame($photo, DB::table('student_identities')->where('organization_id', $personal->getKey())->value('photo_path'));

        Storage::set('local', $working);
        $this->artisan('retention:execute')->assertSuccessful();

        $this->assertNotNull($user->refresh()->anonymized_at);
        Storage::disk('local')->assertMissing($photo);
        $this->assertSame(0, DB::table('student_identities')->where('organization_id', $personal->getKey())->count());
    }

    #[Test]
    public function a_deferred_closure_does_not_hold_the_queue_even_with_a_limit_of_one(): void
    {
        // A mais antiga tem um ficheiro que não sai; a mais recente não tem problema nenhum.
        $stuck = User::factory()->create();
        $stuckSeeded = $this->seedFrozenDocuments($stuck->personalOrganization(), $stuck, 'PESSOAL');
        $this->closedDaysAgo($stuck, 10);

        $recent = User::factory()->create();
        $this->seedFrozenDocuments($recent->personalOrganization(), $recent, 'OUTRA');
        $this->closedDaysAgo($recent, 0);

        $this->refuseToDelete([$stuckSeeded['sheet_file']]);

        // Primeira passagem: a mais antiga vem primeiro e é adiada.
        $this->artisan('retention:execute', ['--limit' => 1])->assertFailed();
        $this->assertNull($stuck->refresh()->anonymized_at);
        $this->assertNull($recent->refresh()->anonymized_at);

        // Segunda passagem, na passagem diária do dia seguinte (mais de 24 horas depois): a
        // adiada continua no fim da fila e a recente é encerrada.
        $this->travel(25)->hours();
        $this->assertTrue(app(AnonymiseClosedAccount::class)->isDue($recent->refresh()));
        $this->artisan('retention:execute', ['--limit' => 1])->assertSuccessful();
        $this->assertNotNull($recent->refresh()->anonymized_at);
        $this->assertNull($stuck->refresh()->anonymized_at);

        // Sem mais nenhuma à frente, a adiada volta a ser tentada (e volta a falhar).
        $this->artisan('retention:execute', ['--limit' => 1])->assertFailed();
    }

    #[Test]
    public function a_failing_cache_never_stops_the_batch(): void
    {
        $first = $this->closedLongAgo(User::factory()->create());
        $second = $this->closedLongAgo(User::factory()->create());

        // Uma cache que rebenta precisamente nas marcas de falha (ler, gravar e apagar).
        $store = new class extends ArrayStore
        {
            public function get($key): mixed
            {
                return $this->refuse($key) ?? parent::get($key);
            }

            public function put($key, $value, $seconds): bool
            {
                return $this->refuse($key) ?? parent::put($key, $value, $seconds);
            }

            public function forget($key): bool
            {
                return $this->refuse($key) ?? parent::forget($key);
            }

            private function refuse(string $key): null
            {
                if (str_starts_with($key, 'retention:execute:failed:')) {
                    throw new \RuntimeException('cache indisponível');
                }

                return null;
            }
        };
        Cache::extend('failing', fn () => Cache::repository($store));
        config(['cache.stores.failing' => ['driver' => 'failing']]);
        Cache::setDefaultDriver('failing');

        $this->artisan('retention:execute')
            ->expectsOutputToContain('Encerramentos executados: 2. Falhas: 0.')
            ->assertSuccessful();

        $this->assertNotNull($first->refresh()->anonymized_at);
        $this->assertNotNull($second->refresh()->anonymized_at);
    }

    #[Test]
    public function retention_status_lists_the_overdue_closures_by_id_and_date(): void
    {
        $overdue = User::factory()->create();
        $overdueSeeded = $this->seedFrozenDocuments($overdue->personalOrganization(), $overdue, 'PESSOAL');
        $this->closedDaysAgo($overdue, 3);

        // Devida agora mesmo: ainda não está em atraso.
        $justDue = $this->closedDaysAgo(User::factory()->create(), 0);

        $this->refuseToDelete([$overdueSeeded['sheet_file']]);
        $this->artisan('retention:execute')->assertFailed();

        $this->assertSame(0, Artisan::call('retention:status', ['--json' => true]));
        $json = json_decode(Artisan::output(), true);
        $this->assertIsArray($json);
        $this->assertSame([(int) $overdue->getKey()], array_column($json['overdue_personal_closures'], 'user_id'));
        $this->assertNotContains((int) $justDue->getKey(), array_column($json['overdue_personal_closures'], 'user_id'));

        $this->artisan('retention:status')
            ->expectsOutputToContain('Encerramentos em atraso')
            ->expectsOutputToContain("utilizador #{$overdue->getKey()}")
            ->assertSuccessful();
    }

    #[Test]
    public function an_empty_photo_path_is_not_sent_to_the_disk(): void
    {
        $user = User::factory()->create();
        $personal = $user->personalOrganization();
        $this->seedFrozenDocuments($personal, $user, 'PESSOAL');
        DB::table('student_identities')->where('organization_id', $personal->getKey())->update(['photo_path' => '']);
        $this->closedLongAgo($user);

        // Um disco que rebentaria com um caminho vazio: não pode ser chamado com ele.
        $this->refuseToDelete(['']);

        $this->artisan('retention:execute')->assertSuccessful();

        $this->assertNotNull($user->refresh()->anonymized_at);
    }

    #[Test]
    public function a_file_already_gone_is_not_a_failure(): void
    {
        $user = User::factory()->create();
        $personal = $user->personalOrganization();
        $seeded = $this->seedFrozenDocuments($personal, $user, 'PESSOAL');
        Storage::disk('local')->delete($seeded['sheet_file']);
        $this->closedLongAgo($user);
        Log::spy();

        $removed = app(AnonymiseClosedAccount::class)->execute($user);

        Log::shouldNotHaveReceived('warning');
        $this->assertSame(1, $removed['evaluation_sheet_files']);
        $this->assertNull(DB::table('evaluation_sheet_exports')->where('id', $seeded['inovar_sheet'])->value('file_path'));
    }

    #[Test]
    public function the_closure_audit_carries_the_new_counts_and_no_name(): void
    {
        $user = User::factory()->create();
        $this->seedFrozenDocuments($user->personalOrganization(), $user, 'PESSOAL');
        $this->closedLongAgo($user);

        app(AnonymiseClosedAccount::class)->execute($user);

        $event = AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_executed')->sole();
        $properties = (array) $event->properties;

        foreach (['evaluation_sheet_files', 'evaluation_sheet_payloads', 'interim_assessment_snapshots', 'assessment_moment_documents', 'profile_migration_previews', 'domain_reassociation_previews', 'assessment_moment_reasons', 'profile_migration_reasons', 'domain_reassociation_reasons'] as $key) {
            $this->assertArrayHasKey($key, $properties);
            $this->assertGreaterThan(0, $properties[$key], $key);
        }

        $this->assertStringNotContainsString('PESSOAL-', (string) json_encode($event->getAttributes()));
    }

    #[Test]
    public function the_texts_backfill_does_not_touch_the_frozen_documents(): void
    {
        $user = User::factory()->create();
        $personal = $user->personalOrganization();
        $seeded = $this->seedFrozenDocuments($personal, $user, 'PESSOAL');

        // Uma conta anonimizada com os documentos por reduzir (o comando só olha para contas anonimizadas).
        $user->forceFill(['anonymized_at' => now()->subDay(), 'closure_requested_at' => now()->subYear()])->save();
        $before = $this->storedDocuments($personal);

        $this->artisan('lapis:closure-texts-backfill', ['--apply' => true])->assertSuccessful();

        // O comando cobre apenas os textos de eraseIndividualTexts.
        $this->assertSame($before, $this->storedDocuments($personal));
        Storage::disk('local')->assertExists($seeded['sheet_file']);
    }

    // ---- fixtures ---------------------------------------------------------

    /**
     * Põe no lugar do disco `local` um que recusa apagar os caminhos dados (e apaga os outros).
     * Devolve o disco original, para o repor.
     *
     * @param  list<string>  $paths
     */
    private function refuseToDelete(array $paths): FilesystemAdapter
    {
        /** @var FilesystemAdapter $working */
        $working = Storage::disk('local');
        $refusing = Mockery::mock($working);
        $refusing->shouldReceive('delete')->andReturnUsing(function (mixed $path) use ($working, $paths): bool {
            if (in_array($path, $paths, true)) {
                throw new \RuntimeException('disco indisponível');
            }

            return $working->delete($path);
        });
        Storage::set('local', $refusing);

        return $working;
    }

    /** Tudo o que estes documentos guardam, como está na base de dados. */
    private function storedDocuments(Organization $organization): string
    {
        $id = $organization->getKey();

        return implode("\n", [
            ...DB::table('evaluation_sheet_exports')->where('organization_id', $id)->orderBy('id')->get(['payload', 'payload_hash', 'file_path'])->map(fn ($row) => json_encode($row))->all(),
            ...DB::table('interim_assessments')->where('organization_id', $id)->orderBy('id')->get(['snapshot', 'snapshot_hash', 'note'])->map(fn ($row) => json_encode($row))->all(),
            ...DB::table('assessment_moments')->where('organization_id', $id)->orderBy('id')->get(['statistics', 'synthesis', 'statistics_hash', 'synthesis_hash', 'rectification_reason', 'annulment_reason'])->map(fn ($row) => json_encode($row))->all(),
            ...DB::table('class_profile_migrations')->where('organization_id', $id)->orderBy('id')->get(['impact_preview', 'reason'])->map(fn ($row) => json_encode($row))->all(),
            ...DB::table('class_domain_reassociations')->where('organization_id', $id)->orderBy('id')->get(['impact_preview', 'reason'])->map(fn ($row) => json_encode($row))->all(),
        ]);
    }

    /** @return array<string, mixed> */
    private function decoded(mixed $stored): array
    {
        $decoded = json_decode((string) $stored, true);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    /**
     * Uma pauta exportada para o Inovar (com ficheiro), a sua companheira acumulada, uma
     * intercalar com nota, um momento com leitura e síntese, e as duas pré-visualizações.
     *
     * @return array{inovar_sheet: int, interim: int, moment: int, rectification: int, sheet_file: string}
     */
    private function seedFrozenDocuments(Organization $organization, User $author, string $marker): array
    {
        return app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $author, $marker): array {
            $class = SchoolClass::factory()->recycle($organization)->create();
            $student = Student::factory()->recycle($organization)->create();
            StudentIdentity::create([
                'student_id' => $student->getKey(),
                'organization_id' => $organization->getKey(),
                'display_name' => "{$marker}-ALUNO",
            ]);
            $enrollment = Enrollment::factory()->recycle($organization)->create(['class_id' => $class->id, 'student_id' => $student->id]);
            $period = AcademicPeriod::factory()->recycle($organization)->create(['academic_year_id' => $class->academic_year_id]);
            $version = AssessmentProfileVersion::factory()->recycle($organization)->create();

            $studentStatistics = [
                'enrollment_id' => $enrollment->id, 'name_snapshot' => "{$marker}-ALUNO", 'class_number' => 12,
                'weighted_average' => '61.50', 'accumulated_average' => null, 'coverage_warning' => false, 'evolution' => null,
                'band' => null, 'domains' => [], 'self_assessment' => null, 'classification' => null,
            ];
            $statistics = [
                'version' => InterimAssessment::CURRENT_VERSION,
                'reference_date' => '2026-11-15',
                'captured_at' => '2026-11-15T10:00:00+00:00',
                'class' => ['id' => $class->id, 'label_snapshot' => '7.º A', 'subject_label_snapshot' => 'Português'],
                'period' => ['id' => $period->id, 'label_snapshot' => '1.º Semestre', 'sequence' => 1],
                'scale' => null,
                'domains' => [['domain_id' => 1, 'label_snapshot' => 'Leitura']],
                'summary' => ['students_total' => 1],
                'evolution' => [],
                'assigned_distribution' => [],
                'distribution' => [],
                'domain_statistics' => [],
                'students' => [$studentStatistics],
            ];

            $interim = InterimAssessment::create([
                'class_id' => $class->id, 'academic_period_id' => $period->id, 'created_by' => $author->id,
                'name' => 'Avaliação intercalar — 1.º Semestre', 'reference_date' => '2026-11-15',
                'note' => "{$marker}-NOTA-INTERCALAR", 'snapshot_version' => InterimAssessment::CURRENT_VERSION,
                'snapshot' => $statistics, 'snapshot_hash' => InterimAssessment::hashFor($statistics), 'created_at' => now(),
            ]);

            $sheetPayload = fn (string $scope): array => [
                'reading' => ['kind' => 'period', 'students' => [['enrollment_id' => $enrollment->id, 'band' => '3']]],
                'version' => 3,
                'scope' => $scope,
                'class' => ['label' => '7.º A', 'subject' => 'Português', 'academic_year' => '2026/2027'],
                'period' => ['label' => '1.º Semestre', 'kind_label' => 'Semestre'],
                'moment' => ['label' => '1.º Semestre', 'effective_at' => '2027-01-29', 'kind' => 'final'],
                'author' => ['name' => "{$marker}-AUTOR"],
                'domains' => [['domain_id' => 1, 'name' => 'Leitura', 'color' => '#2563eb']],
                'students' => [[
                    'enrollment_id' => $enrollment->id, 'class_number' => 12, 'name' => "{$marker}-ALUNO",
                    'overall' => ['normalized_value' => '61.50'], 'domains' => [],
                    'classification' => ['status' => 'confirmed', 'final_value' => '3', 'override_reason' => "{$marker}-FUNDAMENTO"],
                    'coverage' => ['absences' => [], 'no_elements' => false, 'excluded_domain_ids' => []],
                    'self_assessment' => null,
                ]],
                'scale' => null,
                'warnings' => ["{$marker}-ALUNO: classificação ainda não decidida pelo professor.", "{$marker}-ALUNO: sem elementos avaliados."],
            ];

            $file = 'evaluation-sheet-exports/'.Str::ulid().'/pauta.xlsx';
            Storage::disk('local')->put($file, self::SHEET_FILE_BYTES);

            $inovar = EvaluationSheetExport::create([
                'class_id' => $class->id, 'academic_period_id' => $period->id, 'scope' => ClassificationScope::Period,
                'interim_assessment_id' => $interim->id, 'adapter' => 'inovar', 'moment_label' => '1.º Semestre',
                'effective_at' => '2027-01-29', 'payload' => $sheetPayload('period'),
                'payload_hash' => CanonicalPayload::hash($sheetPayload('period')), 'file_disk' => 'local',
                'file_path' => $file, 'file_checksum' => hash('sha256', self::SHEET_FILE_BYTES), 'original_extension' => 'xlsx',
                'exported_with_warnings' => true, 'warning_count' => 2, 'exported_by' => $author->id, 'exported_at' => now(),
            ]);
            $companion = EvaluationSheetExport::create([
                'class_id' => $class->id, 'academic_period_id' => $period->id, 'scope' => ClassificationScope::Accumulated,
                'adapter' => 'snapshot', 'moment_label' => '1.º Semestre', 'effective_at' => '2027-01-29',
                'payload' => $sheetPayload('accumulated'), 'payload_hash' => CanonicalPayload::hash($sheetPayload('accumulated')),
                'file_disk' => 'local', 'exported_with_warnings' => true, 'warning_count' => 2,
                'exported_by' => $author->id, 'exported_at' => now(),
            ]);

            $synthesis = [
                'version' => 1,
                'weights_declared' => true,
                'units' => [['label' => '1.º Semestre', 'weight_percent' => '100']],
                'domains' => [['name' => 'Leitura']],
                'students' => [['enrollment_id' => $enrollment->id, 'class_number' => 12, 'name' => "{$marker}-ALUNO", 'value' => '61.50', 'domains' => []]],
            ];
            $basis = ['version' => 1, 'content' => ['period_sheet' => ['ulid' => $inovar->ulid, 'payload_hash' => $inovar->payload_hash]]];
            $moment = DB::table('assessment_moments')->insertGetId([
                'ulid' => (string) Str::ulid(), 'organization_id' => $organization->getKey(), 'class_id' => $class->id,
                'academic_period_id' => $period->id, 'kind' => 'year_final', 'label' => '1.º Semestre',
                'reference_date' => '2027-01-29', 'interval_starts_on' => '2026-09-14', 'interval_ends_on' => '2027-01-29',
                'origin' => 'inovar_export', 'period_sheet_id' => $inovar->id, 'accumulated_sheet_id' => $companion->id,
                'basis' => json_encode($basis), 'basis_hash' => CanonicalPayload::hash($basis),
                'synthesis' => json_encode($synthesis), 'synthesis_hash' => CanonicalPayload::hash($synthesis),
                'statistics' => json_encode($statistics), 'statistics_hash' => CanonicalPayload::hash($statistics),
                'version' => 1, 'status' => 'superseded', 'superseded_at' => now(), 'confirmed_by' => $author->id, 'confirmed_at' => now(),
            ]);
            // A retificação do momento, depois anulada: os dois motivos são texto do professor.
            $rectification = DB::table('assessment_moments')->insertGetId([
                'ulid' => (string) Str::ulid(), 'organization_id' => $organization->getKey(), 'class_id' => $class->id,
                'academic_period_id' => $period->id, 'kind' => 'year_final', 'label' => '1.º Semestre',
                'reference_date' => '2027-01-29', 'interval_starts_on' => '2026-09-14', 'interval_ends_on' => '2027-01-29',
                'origin' => 'inovar_export', 'period_sheet_id' => $inovar->id, 'accumulated_sheet_id' => $companion->id,
                'basis' => json_encode($basis), 'basis_hash' => CanonicalPayload::hash($basis),
                'version' => 2, 'root_id' => $moment, 'rectifies_id' => $moment,
                'rectification_reason' => "{$marker}-MOTIVO-RETIFICACAO",
                'status' => 'annulled', 'annulled_at' => now(), 'annulled_by' => $author->id,
                'annulment_reason' => "{$marker}-MOTIVO-ANULACAO",
                'confirmed_by' => $author->id, 'confirmed_at' => now(),
            ]);

            $preview = json_encode([
                'periods' => ['1.º Semestre'],
                'unit_count' => 1,
                'rows' => [[
                    'name' => "{$marker}-ALUNO", 'class_number' => 12, 'attending' => true, 'changed' => true,
                    'cells' => [['period_label' => '1.º Semestre', 'state' => 'refreshed', 'before' => '55', 'after' => '60', 'before_text' => '3', 'after_text' => '3', 'changed' => true]],
                ]],
                'affected_enrollment_count' => 1,
                'recalculated_result_count' => 1,
                'kept_result_count' => 0,
            ]);
            DB::table('class_profile_migrations')->insert([
                'ulid' => (string) Str::ulid(), 'organization_id' => $organization->getKey(), 'class_id' => $class->id,
                'to_version_id' => $version->id, 'impact_preview' => $preview, 'affected_enrollment_count' => 1,
                'recalculated_result_count' => 1, 'confirmed_by' => $author->id, 'confirmed_at' => now(),
                'reason' => "{$marker}-MOTIVO-PERFIL", 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('class_domain_reassociations')->insert([
                'ulid' => (string) Str::ulid(), 'organization_id' => $organization->getKey(), 'class_id' => $class->id,
                'profile_version_id' => $version->id, 'mapping' => '{}', 'allocations_before' => '[]', 'allocations_after' => '[]',
                'impact_preview' => $preview, 'affected_enrollment_count' => 1, 'recalculated_result_count' => 1,
                'reason' => "{$marker}-MOTIVO-DOMINIOS", 'confirmed_by' => $author->id, 'confirmed_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return ['inovar_sheet' => (int) $inovar->id, 'interim' => (int) $interim->id, 'moment' => (int) $moment, 'rectification' => (int) $rectification, 'sheet_file' => $file];
        });
    }
}
