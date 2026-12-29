<?php

namespace Tests\Feature\Retention;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\AcademicPeriod;
use App\Models\AssessmentProfileVersion;
use App\Models\AuditEvent;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\Enrollment;
use App\Models\EnrollmentCharacterisation;
use App\Models\EnrollmentCharacterisationSourceMeasure;
use App\Models\EvidenceRecord;
use App\Models\ExternalSubjectResult;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\InstrumentStudentComment;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionReview;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\Organization;
use App\Models\RectificationReason;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\ReportStatus;
use App\Models\ReportType;
use App\Models\SchoolClass;
use App\Models\SelfAssessment;
use App\Models\SelfAssessmentQuestion;
use App\Models\SelfAssessmentResponse;
use App\Models\SelfAssessmentTemplate;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\StudentItemScore;
use App\Models\SubjectParticipation;
use App\Models\User;
use App\Services\Assessment\InstrumentCompleteness;
use App\Services\Characterisation\RecordCharacterisation;
use App\Support\Reporting\SealedReportContent;
use App\Support\Retention\RetentionPolicy;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O encerramento de uma conta pessoal apaga a identidade dos alunos — e, com ela, tem de
 * levar o texto livre que o professor escreveu sobre cada um: depois de a identidade sair,
 * uma observação interna, a descrição de um registo ou o título de um relatório de aluno
 * continuariam a poder nomeá-lo numa conta que já ninguém lê.
 *
 * Cada texto semeado leva uma marca própria por organização; as verificações leem os
 * valores em claro (decifrados), porque numa coluna cifrada a marca nunca aparece em bruto
 * e uma verificação sobre a forma guardada passaria sempre.
 */
class ExecuteAccountClosuresFreeTextsTest extends TestCase
{
    use RefreshDatabase;

    /** As marcas de cada texto semeado, prefixadas pela marca da organização. */
    private const TEXTS = [
        'COMENTARIO', 'MOTIVO-ESTADO', 'APLICABILIDADE', 'FUNDAMENTO', 'RETIFICACAO',
        'ENTRADA-TARDIA', 'IMPORTACAO', 'AVALIACAO-TARDIA', 'NAO-FREQUENTA', 'RESULTADO-EXTERNO',
        'REGISTO', 'REGISTO-ELIMINADO', 'REFLEXAO', 'RESPOSTA', 'CARACT-ANTES', 'CARACT-AGORA',
        'FORCAS', 'MEDIDA-TITULO', 'MEDIDA-DESCRICAO', 'RELATORIO-NOME', 'RELATORIO-SECCAO',
        'RELATORIO-INPUT', 'RELATORIO-DOC', 'LAPIS-MOTIVO', 'MATERIAL-PROPRIO', 'MEDIDA-ORIGEM', 'ANOTACAO',
        'MEDIDA-GRUPO', 'REVISAO-MEDIDA',
    ];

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
    public function every_free_text_about_a_student_leaves_the_personal_account_and_the_rows_stay(): void
    {
        $user = User::factory()->create();
        $personal = $user->personalOrganization();
        $seeded = $this->seedFreeTexts($personal, $user, 'PESSOAL');
        $classifications = DB::table('classifications')->where('organization_id', $personal->getKey())->count();

        $this->closedLongAgo($user);
        $removed = app(AnonymiseClosedAccount::class)->execute($user);

        $left = $this->plainTexts($personal);
        foreach (self::TEXTS as $text) {
            $this->assertStringNotContainsString("PESSOAL-{$text}", $left, "Ficou o texto {$text} na conta encerrada.");
        }

        $this->assertSame(1, $removed['instrument_student_comments']);
        $this->assertSame(2, $removed['item_score_reasons']);
        $this->assertSame(1, $removed['applicability_reasons']);
        $this->assertSame(2, $removed['classification_notes']);
        $this->assertSame(1, $removed['enrollment_notes']);
        $this->assertSame(1, $removed['subject_participation_notes']);
        $this->assertSame(1, $removed['external_subject_result_notes']);
        $this->assertSame(2, $removed['evidence_record_texts']);
        $this->assertSame(1, $removed['self_assessment_reflections']);
        $this->assertSame(1, $removed['self_assessment_text_answers']);
        $this->assertSame(1, $removed['enrollment_characterisation_texts']);
        // A primeira revisão já guardava a secção sem valor (estava vazia): não há nada a retirar.
        $this->assertSame(1, $removed['characterisation_revision_texts']);
        $this->assertSame(2, $removed['class_measure_texts']);
        $this->assertSame(1, $removed['evidence_material_labels']);
        $this->assertSame(1, $removed['characterisation_source_measure_texts']);
        $this->assertSame(2, $removed['report_texts']);

        // AS LINHAS FICAM, e as colunas obrigatórias ficam com o marcador — cifrado onde a coluna
        // se lê cifrada, nunca texto em claro numa coluna cifrada.
        $comment = (string) DB::table('instrument_student_comments')->where('id', $seeded['comment'])->value('body');
        $this->assertNotSame(AnonymiseClosedAccount::ERASED_TEXT, $comment);
        $this->assertSame(AnonymiseClosedAccount::ERASED_TEXT, Crypt::decryptString($comment));
        $this->assertSame(
            [AnonymiseClosedAccount::ERASED_TEXT, AnonymiseClosedAccount::ERASED_TEXT],
            DB::table('evidence_records')->where('organization_id', $personal->getKey())->whereNotNull('enrollment_id')->orderBy('id')->pluck('description')
                ->map(fn ($value) => Crypt::decryptString((string) $value))->all(),
        );
        // Uma nota da turma (sem aluno) fica, como os sumários e o caderno da turma.
        $this->assertSame('PESSOAL-NOTA-TURMA', Crypt::decryptString((string) DB::table('evidence_records')->where('id', $seeded['class_note'])->value('description')));
        $this->assertSame(AnonymiseClosedAccount::ERASED_TEXT, DB::table('enrollment_instrument_applicability')->where('organization_id', $personal->getKey())->value('reason'));
        $this->assertSame('exclude', DB::table('enrollment_instrument_applicability')->where('organization_id', $personal->getKey())->value('decision'));
        $this->assertSame($classifications, DB::table('classifications')->where('organization_id', $personal->getKey())->count());
        $this->assertNotNull(DB::table('evidence_records')->where('id', $seeded['deleted_record'])->value('deleted_at'), 'O registo eliminado continua eliminado.');

        // O código da aplicação num motivo de estado fica: o motor lê-o.
        $this->assertSame(1, DB::table('student_item_scores')->where('organization_id', $personal->getKey())->where('state_reason', InstrumentCompleteness::BONUS_NOT_AWARDED)->count());
        $this->assertSame('absent', DB::table('student_item_scores')->where('id', $seeded['absent_score'])->value('result_state'));

        // O material do catálogo é texto da aplicação: fica. O acrescentado passa ao marcador.
        $labels = DB::table('evidence_record_materials')->where('organization_id', $personal->getKey())->orderBy('id')->pluck('label', 'material_key')
            ->map(fn ($value) => Crypt::decryptString((string) $value))->all();
        $this->assertSame(['custom:01JZZZZZZZZZZZZZZZZZZZZZZZ' => AnonymiseClosedAccount::ERASED_TEXT, 'notebook' => 'Caderno'], $labels);

        // A medida de origem fica com o nível; o texto de origem passa ao marcador e as anotações saem.
        $source = DB::table('enrollment_characterisation_source_measures')->where('organization_id', $personal->getKey())->sole();
        $this->assertSame([AnonymiseClosedAccount::ERASED_TEXT, null, 'universal'], [$source->raw_token, $source->unresolved_annotations, $source->support_measure_level]);

        // A cadeia de retificação fica intacta: só saem os textos.
        $chain = DB::table('classifications')->where('organization_id', $personal->getKey())->orderBy('id')->get();
        $this->assertSame('superseded', $chain[0]->status);
        $this->assertEquals($chain[1]->id, $chain[0]->superseded_by_id);
        $this->assertEquals($chain[0]->id, $chain[1]->rectifies_id);
        $this->assertSame('entry_error', $chain[1]->rectification_reason);
        $this->assertSame([null, null, null, null], [$chain[0]->override_reason, $chain[0]->rectification_note, $chain[1]->override_reason, $chain[1]->rectification_note]);

        // As notas da revisão da medida saem; a revisão fica.
        $this->assertSame(1, DB::table('intervention_reviews')->where('organization_id', $personal->getKey())->whereNull('notes')->count());

        // Uma segunda passagem pelos mesmos passos não encontra nada: nem reescreve, nem conta.
        $again = DB::transaction(fn () => app(AnonymiseClosedAccount::class)->eraseIndividualTexts($personal));
        $this->assertSame(0, array_sum($again), (string) json_encode(array_filter($again)));

        // As revisões guardam as secções que mudaram, já sem valor.
        $this->assertSame(['summary' => null], json_decode(Crypt::decryptString((string) DB::table('characterisation_revisions')->where('organization_id', $personal->getKey())->orderBy('id')->value('previous_values')), true));

        // A medida dirigida à turma inteira não é sobre um aluno: fica.
        $this->assertSame('PESSOAL-MEDIDA-TURMA', Intervention::withoutGlobalScope('organization')->findOrFail($seeded['class_measure'])->title);
        $this->assertSame(InterventionType::LearningReinforcement->label(), Intervention::withoutGlobalScope('organization')->findOrFail($seeded['student_measure'])->title);

        // Os relatórios ficam com o esqueleto, e o finalizado continua íntegro.
        $draft = Report::withoutGlobalScope('organization')->findOrFail($seeded['draft_report']);
        $this->assertSame(ReportType::Student->label(), $draft->title);
        $this->assertNull($draft->teacher_input);
        $finalized = Report::withoutGlobalScope('organization')->findOrFail($seeded['finalized_report']);
        $this->assertTrue($finalized->isFinalized());
        $this->assertTrue($finalized->isIntact());
        $this->assertTrue((bool) data_get($finalized->document, 'erased'));
        $this->assertSame('student_summary', data_get($finalized->document, 'sections.0.key'));
        $this->assertNull(data_get($finalized->document, 'context'));
        $this->assertTrue(SealedReportContent::isSealedJson(DB::table('reports')->where('id', $finalized->id)->value('document')));
    }

    #[Test]
    public function another_personal_account_and_an_institution_keep_every_text(): void
    {
        $user = User::factory()->create();
        $this->seedFreeTexts($user->personalOrganization(), $user, 'PESSOAL');

        $stranger = User::factory()->create();
        $this->seedFreeTexts($stranger->personalOrganization(), $stranger, 'OUTRA');

        // A mesma pessoa a trabalhar numa escola: o que lá escreveu é história da escola.
        $institution = Organization::factory()->institutional()->withMember($user)->create();
        $this->seedFreeTexts($institution, $user, 'ESCOLA');

        $this->closedLongAgo($user);
        $this->artisan('retention:execute')->assertSuccessful();

        $this->assertNotNull($user->refresh()->anonymized_at);

        foreach (['OUTRA' => $stranger->personalOrganization(), 'ESCOLA' => $institution] as $marker => $organization) {
            $texts = $this->plainTexts($organization);

            foreach (self::TEXTS as $text) {
                $this->assertStringContainsString("{$marker}-{$text}", $texts, "{$marker}: o texto {$text} não podia ter sido tocado.");
            }
        }
    }

    #[Test]
    public function running_the_closure_again_does_not_fail_and_brings_nothing_back(): void
    {
        $user = User::factory()->create();
        $personal = $user->personalOrganization();
        $this->seedFreeTexts($personal, $user, 'PESSOAL');
        $this->closedLongAgo($user);

        app(AnonymiseClosedAccount::class)->execute($user);
        $first = $this->plainTexts($personal);

        // Diretamente (a ação) e pelo comando, que já salta a conta anonimizada.
        app(AnonymiseClosedAccount::class)->execute($user->refresh());
        $this->artisan('retention:execute')->assertSuccessful();

        $this->assertSame($first, $this->plainTexts($personal));
    }

    #[Test]
    public function the_closure_audit_carries_the_counts_and_no_text(): void
    {
        $user = User::factory()->create();
        $personal = $user->personalOrganization();
        $this->seedFreeTexts($personal, $user, 'PESSOAL');
        $this->closedLongAgo($user);

        app(AnonymiseClosedAccount::class)->execute($user);

        $event = AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_executed')->sole();
        $properties = (array) $event->properties;

        foreach (['instrument_student_comments', 'evidence_record_texts', 'report_texts', 'enrollment_characterisation_texts', 'class_measure_texts'] as $key) {
            $this->assertArrayHasKey($key, $properties);
            $this->assertGreaterThan(0, $properties[$key], $key);
        }

        $this->assertStringNotContainsString('PESSOAL-', (string) json_encode($event->getAttributes(), JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function a_personal_account_without_these_texts_closes_with_zero_counts(): void
    {
        $user = $this->closedLongAgo(User::factory()->create());

        $removed = app(AnonymiseClosedAccount::class)->execute($user);

        foreach (['instrument_student_comments', 'item_score_reasons', 'applicability_reasons', 'classification_notes', 'enrollment_notes',
            'subject_participation_notes', 'external_subject_result_notes', 'evidence_record_texts', 'self_assessment_reflections',
            'self_assessment_text_answers', 'enrollment_characterisation_texts', 'characterisation_revision_texts', 'class_measure_texts', 'report_texts',
            'evidence_material_labels', 'characterisation_source_measure_texts'] as $key) {
            $this->assertSame(0, $removed[$key], $key);
        }
    }

    // ---- contas encerradas antes desta versão: lapis:closure-texts-backfill ----

    /** Uma conta que o encerramento já anonimizou antes destes passos existirem. */
    private function closedBeforeThisVersion(User $user): User
    {
        $user->forceFill([
            'closure_requested_at' => now()->subDays(100),
            'anonymized_at' => now()->subDays(10),
            'deactivated_at' => now()->subDays(10),
        ])->save();

        return $user->refresh();
    }

    #[Test]
    public function the_backfill_simulates_by_default_and_writes_nothing(): void
    {
        $user = User::factory()->create();
        $personal = $user->personalOrganization();
        $this->seedFreeTexts($personal, $user, 'PESSOAL');
        $this->closedBeforeThisVersion($user);
        $before = $this->plainTexts($personal);

        $this->artisan('lapis:closure-texts-backfill')
            ->expectsOutputToContain('Simulação')
            ->expectsOutputToContain('instrument_student_comments=1')
            ->doesntExpectOutputToContain('PESSOAL')
            ->assertSuccessful();

        $this->assertSame($before, $this->plainTexts($personal));
        $this->assertSame(0, AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_texts_backfilled')->count());
    }

    #[Test]
    public function the_backfill_applies_only_when_asked_and_a_second_run_finds_nothing(): void
    {
        $user = User::factory()->create();
        $personal = $user->personalOrganization();
        $this->seedFreeTexts($personal, $user, 'PESSOAL');
        $this->closedBeforeThisVersion($user);

        $this->artisan('lapis:closure-texts-backfill', ['--apply' => true])->assertSuccessful();

        $left = $this->plainTexts($personal);
        foreach (self::TEXTS as $text) {
            $this->assertStringNotContainsString("PESSOAL-{$text}", $left, "Ficou o texto {$text}.");
        }

        $event = AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_texts_backfilled')->sole();
        $this->assertSame(1, ((array) $event->properties)['instrument_student_comments']);
        $this->assertStringNotContainsString('PESSOAL-', (string) json_encode($event->getAttributes(), JSON_UNESCAPED_UNICODE));

        $this->artisan('lapis:closure-texts-backfill', ['--apply' => true])
            ->expectsOutputToContain('nada a retirar')
            ->assertSuccessful();

        $this->assertSame($left, $this->plainTexts($personal));
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_texts_backfilled')->count());
    }

    #[Test]
    public function the_backfill_leaves_accounts_not_anonymised_and_institutions_untouched(): void
    {
        $user = User::factory()->create();
        $this->seedFreeTexts($user->personalOrganization(), $user, 'PESSOAL');
        $institution = Organization::factory()->institutional()->withMember($user)->create();
        $this->seedFreeTexts($institution, $user, 'ESCOLA');
        $this->closedBeforeThisVersion($user);

        // Uma conta ativa e outra com o encerramento pedido, ainda na janela: não estão anonimizadas.
        $active = User::factory()->create();
        $this->seedFreeTexts($active->personalOrganization(), $active, 'ATIVA');
        $waiting = User::factory()->create(['closure_requested_at' => now()->subDay()]);
        $this->seedFreeTexts($waiting->personalOrganization(), $waiting, 'JANELA');

        $this->artisan('lapis:closure-texts-backfill', ['--apply' => true])->assertSuccessful();

        foreach (['ESCOLA' => $institution, 'ATIVA' => $active->personalOrganization(), 'JANELA' => $waiting->personalOrganization()] as $marker => $organization) {
            $texts = $this->plainTexts($organization);

            foreach (self::TEXTS as $text) {
                $this->assertStringContainsString("{$marker}-{$text}", $texts, "{$marker}: o texto {$text} não podia ter sido tocado.");
            }
        }
    }

    #[Test]
    public function a_measure_whose_only_text_is_a_review_note_is_counted_simulated_and_audited(): void
    {
        $user = User::factory()->create();
        $personal = $user->personalOrganization();

        app(CurrentOrganization::class)->runFor($personal, function () use ($personal, $user): void {
            $class = SchoolClass::factory()->recycle($personal)->create();
            $student = Student::factory()->recycle($personal)->create();
            $enrollment = Enrollment::factory()->recycle($personal)->create(['class_id' => $class->id, 'student_id' => $student->id]);
            // A medida já só tem o título do catálogo e nenhum outro texto: o único texto é a nota da revisão.
            $measure = Intervention::create([
                'class_id' => $class->id, 'enrollment_id' => $enrollment->id, 'target_type' => InterventionTargetType::Student,
                'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => InterventionType::LearningReinforcement, 'intervention_type_label' => InterventionType::LearningReinforcement->label(),
                'title' => InterventionType::LearningReinforcement->label(),
                'description_source' => InterventionDescriptionSource::Manual, 'status' => InterventionStatus::InProgress,
                'started_on' => '2026-09-20', 'created_by' => $user->id,
            ]);
            InterventionReview::create(['intervention_id' => $measure->id, 'reviewed_on' => '2026-10-20', 'notes' => 'SO-A-NOTA-DA-REVISAO', 'reviewed_by' => $user->id]);
        });
        $this->closedBeforeThisVersion($user);

        $this->artisan('lapis:closure-texts-backfill')
            ->expectsOutputToContain('class_measure_texts=1')
            ->assertSuccessful();
        $this->assertSame(1, DB::table('intervention_reviews')->whereNotNull('notes')->count(), 'A simulação não escreve.');

        $this->artisan('lapis:closure-texts-backfill', ['--apply' => true])
            ->expectsOutputToContain('class_measure_texts=1')
            ->assertSuccessful();

        $this->assertSame(0, DB::table('intervention_reviews')->whereNotNull('notes')->count());
        $this->assertSame(1, DB::table('intervention_reviews')->count(), 'A revisão fica; sai só a nota.');
        $event = AuditEvent::query()->withoutGlobalScopes()->where('event', 'account.closure_texts_backfilled')->sole();
        $this->assertSame(1, ((array) $event->properties)['class_measure_texts']);
        $this->assertArrayHasKey('accompaniment_synthesis_texts', (array) $event->properties);
    }

    #[Test]
    public function the_backfill_refuses_apply_and_dry_run_together(): void
    {
        $this->artisan('lapis:closure-texts-backfill', ['--apply' => true, '--dry-run' => true])->assertFailed();
    }

    // ---- fixtures ---------------------------------------------------------

    /**
     * Um aluno com um texto de cada tipo, todos escritos por `$author`, marcados com `$marker`.
     *
     * @return array<string, int>
     */
    private function seedFreeTexts(Organization $organization, User $author, string $marker): array
    {
        return app(CurrentOrganization::class)->runFor($organization, function () use ($organization, $author, $marker): array {
            $class = SchoolClass::factory()->recycle($organization)->create();
            $student = Student::factory()->recycle($organization)->create();
            StudentIdentity::create([
                'student_id' => $student->getKey(),
                'organization_id' => $organization->getKey(),
                'display_name' => "{$marker} Aluno Fictício",
            ]);
            $enrollment = Enrollment::factory()->recycle($organization)->create(['class_id' => $class->id, 'student_id' => $student->id]);
            DB::table('enrollments')->where('id', $enrollment->id)->update([
                'late_entry_note' => "{$marker}-ENTRADA-TARDIA",
                'import_note' => "{$marker}-IMPORTACAO",
                'late_assessment_reason' => "{$marker}-AVALIACAO-TARDIA",
            ]);
            $period = AcademicPeriod::factory()->recycle($organization)->create(['academic_year_id' => $class->academic_year_id]);

            // Avaliação: comentário interno, motivos dos estados, exceção de aplicabilidade.
            $instrument = Instrument::factory()->recycle($organization)->create(['class_id' => $class->id, 'academic_period_id' => $period->id]);
            $comment = InstrumentStudentComment::create([
                'instrument_id' => $instrument->id, 'enrollment_id' => $enrollment->id,
                'body' => "{$marker}-COMENTARIO", 'created_by' => $author->id,
            ]);
            $absentItem = InstrumentItem::factory()->recycle($organization)->create(['instrument_id' => $instrument->id]);
            $bonusItem = InstrumentItem::factory()->recycle($organization)->create(['instrument_id' => $instrument->id, 'sequence' => 2]);
            $absent = StudentItemScore::factory()->recycle($organization)->create([
                'instrument_id' => $instrument->id, 'instrument_item_id' => $absentItem->id, 'enrollment_id' => $enrollment->id,
                'result_state' => 'absent', 'points_earned' => null, 'state_reason' => "{$marker}-MOTIVO-ESTADO",
            ]);
            // Parece um código, mas é texto do professor: numa colação que ignora acentos e
            // maiúsculas, um padrão «lapis:%» apanhá-lo-ia como código.
            $textItem = InstrumentItem::factory()->recycle($organization)->create(['instrument_id' => $instrument->id, 'sequence' => 3]);
            StudentItemScore::factory()->recycle($organization)->create([
                'instrument_id' => $instrument->id, 'instrument_item_id' => $textItem->id, 'enrollment_id' => $enrollment->id,
                'result_state' => 'absent', 'points_earned' => null, 'state_reason' => "Lápis: não trouxe {$marker}-LAPIS-MOTIVO",
            ]);
            StudentItemScore::factory()->recycle($organization)->create([
                'instrument_id' => $instrument->id, 'instrument_item_id' => $bonusItem->id, 'enrollment_id' => $enrollment->id,
                'result_state' => 'assessed', 'points_earned' => 0, 'state_reason' => InstrumentCompleteness::BONUS_NOT_AWARDED,
            ]);
            DB::table('enrollment_instrument_applicability')->insert([
                'organization_id' => $organization->getKey(), 'enrollment_id' => $enrollment->id, 'instrument_id' => $instrument->id,
                'decision' => 'exclude', 'reason' => "{$marker}-APLICABILIDADE", 'decided_by' => $author->id,
                'decided_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);

            // Classificação: a fundamentação e a nota de retificação.
            $version = AssessmentProfileVersion::factory()->recycle($organization)->create();
            $classification = Classification::create([
                'enrollment_id' => $enrollment->id, 'academic_period_id' => $period->id, 'scope' => ClassificationScope::Period,
                'assessment_profile_version_id' => $version->id, 'status' => ClassificationStatus::Proposed,
            ]);
            // Retificada: a linha nova aponta a antiga, que fica substituída por ela (noutro âmbito
            // só para não colidir com a regra de uma classificação viva por âmbito).
            $rectifying = Classification::create([
                'enrollment_id' => $enrollment->id, 'academic_period_id' => $period->id, 'scope' => ClassificationScope::Accumulated,
                'assessment_profile_version_id' => $version->id, 'status' => ClassificationStatus::Proposed,
                'rectifies_id' => $classification->id, 'rectification_reason' => RectificationReason::EntryError,
                'rectification_note' => "{$marker}-RETIFICACAO", 'rectified_by' => $author->id, 'rectified_at' => now(),
            ]);
            DB::table('classifications')->where('id', $classification->id)->update([
                'status' => ClassificationStatus::Superseded->value, 'superseded_by_id' => $rectifying->id,
                'override_reason' => "{$marker}-FUNDAMENTO",
            ]);

            SubjectParticipation::factory()->recycle($organization)->create(['enrollment_id' => $enrollment->id, 'note' => "{$marker}-NAO-FREQUENTA"]);
            ExternalSubjectResult::factory()->recycle($organization)->create(['enrollment_id' => $enrollment->id, 'note' => "{$marker}-RESULTADO-EXTERNO"]);

            // Registos, um deles eliminado (continua a guardar o texto).
            EvidenceRecord::create([
                'class_id' => $class->id, 'enrollment_id' => $enrollment->id, 'occurred_at' => now(),
                'kind' => 'note', 'description' => "{$marker}-REGISTO", 'created_by' => $author->id,
            ]);
            $deleted = EvidenceRecord::create([
                'class_id' => $class->id, 'enrollment_id' => $enrollment->id, 'occurred_at' => now(),
                'kind' => 'note', 'description' => "{$marker}-REGISTO-ELIMINADO", 'created_by' => $author->id,
            ]);
            // Um material acrescentado pelo professor (texto dele) e um do catálogo, no registo do aluno.
            DB::table('evidence_record_materials')->insert([
                ['organization_id' => $organization->getKey(), 'evidence_record_id' => $deleted->id, 'material_key' => 'custom:01JZZZZZZZZZZZZZZZZZZZZZZZ',
                    'label' => Crypt::encryptString("{$marker}-MATERIAL-PROPRIO"), 'created_at' => now(), 'updated_at' => now()],
                ['organization_id' => $organization->getKey(), 'evidence_record_id' => $deleted->id, 'material_key' => 'notebook',
                    'label' => Crypt::encryptString('Caderno'), 'created_at' => now(), 'updated_at' => now()],
            ]);
            $deleted->delete();
            $classNote = EvidenceRecord::create([
                'class_id' => $class->id, 'enrollment_id' => null, 'occurred_at' => now(),
                'kind' => 'note', 'description' => "{$marker}-NOTA-TURMA", 'created_by' => $author->id,
            ]);

            // Autoavaliação: a reflexão e uma resposta aberta.
            $template = SelfAssessmentTemplate::create(['class_id' => $class->id, 'name' => 'Modelo de teste', 'is_active' => true]);
            $question = SelfAssessmentQuestion::create(['self_assessment_template_id' => $template->id, 'prompt' => 'O que correu bem?', 'answer_kind' => 'text', 'sequence' => 1]);
            $selfAssessment = SelfAssessment::create([
                'enrollment_id' => $enrollment->id, 'academic_period_id' => $period->id, 'self_assessment_template_id' => $template->id,
                'status' => 'submitted', 'filled_by' => 'student', 'reflection' => "{$marker}-REFLEXAO",
            ]);
            SelfAssessmentResponse::create(['self_assessment_id' => $selfAssessment->id, 'self_assessment_question_id' => $question->id, 'text_value' => "{$marker}-RESPOSTA"]);

            // Caracterização do aluno, com duas revisões (a segunda guarda o valor anterior).
            $characterisation = EnrollmentCharacterisation::create(['enrollment_id' => $enrollment->id]);
            app(RecordCharacterisation::class)->apply($characterisation, ['summary' => "{$marker}-CARACT-ANTES"], $author);
            app(RecordCharacterisation::class)->apply($characterisation->refresh(), ['summary' => "{$marker}-CARACT-AGORA", 'strengths' => "{$marker}-FORCAS"], $author);
            EnrollmentCharacterisationSourceMeasure::create([
                'enrollment_characterisation_id' => $characterisation->id, 'support_measure_level' => 'universal',
                'raw_token' => "{$marker}-MEDIDA-ORIGEM", 'unresolved_annotations' => ["{$marker}-ANOTACAO"],
            ]);

            // Medidas de turma: uma dirigida ao aluno, outra à turma inteira.
            $measure = [
                'class_id' => $class->id, 'domain_relation' => InterventionDomainRelation::None,
                'intervention_type' => InterventionType::LearningReinforcement, 'intervention_type_label' => InterventionType::LearningReinforcement->label(),
                'description_source' => InterventionDescriptionSource::Manual, 'status' => InterventionStatus::InProgress,
                'started_on' => '2026-09-20', 'created_by' => $author->id,
            ];
            $studentMeasure = Intervention::create($measure + [
                'enrollment_id' => $enrollment->id, 'target_type' => InterventionTargetType::Student,
                'title' => "{$marker}-MEDIDA-TITULO", 'description' => "{$marker}-MEDIDA-DESCRICAO",
            ]);
            Intervention::create($measure + [
                'target_type' => InterventionTargetType::Group, 'title' => "{$marker}-MEDIDA-GRUPO",
            ]);
            InterventionReview::create([
                'intervention_id' => $studentMeasure->id, 'reviewed_on' => '2026-10-20',
                'notes' => "{$marker}-REVISAO-MEDIDA", 'reviewed_by' => $author->id,
            ]);
            $classMeasure = Intervention::create($measure + [
                'target_type' => InterventionTargetType::SchoolClass, 'title' => "{$marker}-MEDIDA-TURMA",
            ]);

            // Relatórios de aluno: um rascunho e um finalizado, com o nome no título e no documento.
            $draft = Report::factory()->recycle($organization)->create([
                'type' => ReportType::Student, 'class_id' => $class->id, 'enrollment_id' => $enrollment->id,
                'title' => "Relatório · {$marker}-RELATORIO-NOME · 1.º", 'created_by' => $author->id,
                'teacher_input' => ['note' => "{$marker}-RELATORIO-INPUT"],
            ]);
            ReportSection::create(['report_id' => $draft->id, 'key' => 'student_summary', 'heading' => 'Síntese', 'position' => 1, 'body' => "{$marker}-RELATORIO-SECCAO"]);

            $finalized = Report::factory()->recycle($organization)->create([
                'type' => ReportType::Student, 'class_id' => $class->id, 'enrollment_id' => $enrollment->id,
                'title' => "Relatório · {$marker}-RELATORIO-NOME · 2.º", 'created_by' => $author->id,
            ]);
            ReportSection::create(['report_id' => $finalized->id, 'key' => 'student_summary', 'heading' => 'Síntese', 'position' => 1, 'body' => "{$marker}-RELATORIO-SECCAO"]);
            $document = [
                'version' => Report::CURRENT_DOCUMENT_VERSION,
                'finalized_at' => now()->toIso8601String(),
                'finalized_by' => $author->name,
                'report' => ['ulid' => $finalized->ulid, 'type' => 'student', 'title' => $finalized->title, 'author' => $author->name],
                'context' => ['student' => ['name' => "{$marker}-RELATORIO-DOC"]],
                'sections' => [['key' => 'student_summary', 'heading' => 'Síntese', 'position' => 1, 'body' => "{$marker}-RELATORIO-DOC"]],
            ];
            DB::table('reports')->where('id', $finalized->id)->update([
                'status' => ReportStatus::Finalized->value, 'finalized_at' => now(), 'finalized_by' => $author->id,
                'document' => SealedReportContent::sealJson($document), 'document_hash' => Report::hashFor($document),
            ]);

            return [
                'comment' => $comment->id,
                'absent_score' => $absent->id,
                'deleted_record' => $deleted->id,
                'class_note' => $classNote->id,
                'student_measure' => $studentMeasure->id,
                'class_measure' => $classMeasure->id,
                'draft_report' => $draft->id,
                'finalized_report' => $finalized->id,
            ];
        });
    }

    /**
     * Todo o texto das colunas tratadas, em claro, de uma organização.
     */
    private function plainTexts(Organization $organization): string
    {
        $id = $organization->getKey();
        $values = [];

        $collect = function (string $table, array $columns, bool $encrypted) use ($id, &$values): void {
            foreach (DB::table($table)->where('organization_id', $id)->orderBy('id')->get($columns) as $row) {
                foreach ($columns as $column) {
                    $values[] = $encrypted ? $this->open($row->{$column}) : (string) $row->{$column};
                }
            }
        };

        $collect('instrument_student_comments', ['body'], true);
        $collect('student_item_scores', ['state_reason'], false);
        $collect('enrollment_instrument_applicability', ['reason'], false);
        $collect('classifications', ['override_reason', 'rectification_note'], false);
        $collect('enrollments', ['late_entry_note', 'import_note', 'late_assessment_reason'], false);
        $collect('subject_participations', ['note'], true);
        $collect('external_subject_results', ['note'], true);
        $collect('evidence_records', ['description'], true);
        $collect('self_assessments', ['reflection'], true);
        $collect('enrollment_characterisations', ['summary', 'strengths', 'interests', 'needs', 'barriers', 'participation'], true);
        $collect('evidence_record_materials', ['label'], true);
        $collect('enrollment_characterisation_source_measures', ['raw_token', 'unresolved_annotations'], false);
        $collect('intervention_reviews', ['notes'], true);
        $collect('characterisation_revisions', ['previous_values'], true);
        $collect('interventions', ['title', 'description'], true);
        $collect('reports', ['title'], false);

        foreach (DB::table('self_assessment_responses')->whereIn('self_assessment_id', DB::table('self_assessments')->where('organization_id', $id)->select('id'))->orderBy('id')->pluck('text_value') as $value) {
            $values[] = $this->open($value);
        }

        foreach (DB::table('reports')->where('organization_id', $id)->orderBy('id')->get(['teacher_input', 'document']) as $row) {
            $values[] = (string) SealedReportContent::openJsonText($row->teacher_input);
            $values[] = (string) SealedReportContent::openJsonText($row->document);
        }

        foreach (DB::table('report_sections')->whereIn('report_id', DB::table('reports')->where('organization_id', $id)->select('id'))->orderBy('id')->pluck('body') as $value) {
            $values[] = is_string($value) ? SealedReportContent::openText($value) : '';
        }

        return implode("\n", $values);
    }

    private function open(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            return '';
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return $value;
        }
    }
}
