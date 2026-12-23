<?php

namespace Tests\Feature\Evidence;

use App\Models\DisciplinarySeverity;
use App\Models\Enrollment;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\HomeworkStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Evidence\Concerns\BuildsFollowupFixtures;
use Tests\TestCase;

/**
 * «PREPARAR COMUNICAÇÃO» — um rascunho determinístico, para copiar, nunca
 * guardado nem enviado. O relógio da fixture está em 12/10/2026 (Lisboa).
 */
class RecordCommunicationDraftTest extends TestCase
{
    use BuildsFollowupFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFollowupFixtures();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeRecord(?Enrollment $enrollment, EvidenceKind $kind, array $attributes = []): EvidenceRecord
    {
        return $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::create(array_merge([
            'class_id' => $this->schoolClass->id,
            'enrollment_id' => $enrollment?->id,
            'occurred_at' => '2026-10-12',
            'kind' => $kind->value,
            'description' => '',
            'created_by' => $this->teacher->id,
        ], $attributes)));
    }

    private function draft(EvidenceRecord $record, bool $includeDescription = false): TestResponse
    {
        return $this->asTeacher()->getJson('/records/'.$record->ulid.'/comunicacao'.($includeDescription ? '?include_description=1' : ''));
    }

    /**
     * @return array<string, string>
     */
    private function texts(TestResponse $response): array
    {
        $texts = [];

        foreach ($response->json('recipients') as $recipient) {
            $texts[$recipient['key']] = $recipient['text'];
        }

        return $texts;
    }

    private function subjectName(): string
    {
        return $this->inTenant($this->organization, fn (): string => $this->schoolClass->subject->name);
    }

    #[Test]
    public function a_lateness_record_gets_three_drafts_and_the_family_never_reads_the_name(): void
    {
        $ana = $this->enroll('Ana Costa');
        $record = $this->makeRecord($ana, EvidenceKind::Lateness, ['description' => 'Chegou depois do toque.']);
        $subject = $this->subjectName();

        $response = $this->draft($record)->assertOk()
            ->assertJsonPath('individual', true)
            ->assertJsonPath('has_description', true)
            ->assertJsonPath('description', 'Chegou depois do toque.')
            ->assertJsonPath('needs_description', false);

        $texts = $this->texts($response);
        $this->assertSame(['guardian', 'class_director', 'other'], array_keys($texts));
        $teacher = $this->teacher->name;

        $this->assertSame(
            "Exmo.(a) Sr.(a) Encarregado(a) de Educação,\n\nInformo que, na aula de {$subject} do dia 12 de outubro, registei um atraso do seu educando.\n\nSolicito a sua colaboração no sentido de sensibilizar o seu educando para a importância da pontualidade.\n\nCom os melhores cumprimentos,\n{$teacher}",
            $texts['guardian'],
        );
        $this->assertSame(
            "Olá, colega!\n\nPara teu conhecimento, na aula de {$subject} do dia 12 de outubro, registei um atraso do(a) aluno(a) Ana Costa.\n\nAgradeço que tenhas esta informação em consideração no acompanhamento do(a) aluno(a).\n\n{$teacher}",
            $texts['class_director'],
        );
        $this->assertSame(
            "Bom dia,\n\nInformo que, na aula de {$subject} do dia 12 de outubro, registei um atraso do(a) aluno(a) Ana Costa.\n\nFico ao dispor para qualquer esclarecimento.\n\nCom os melhores cumprimentos,\n{$teacher}",
            $texts['other'],
        );

        $this->assertStringNotContainsString('Ana', $texts['guardian']);
        // A descrição só entra a pedido.
        foreach ($texts as $text) {
            $this->assertStringNotContainsString('Chegou depois do toque.', $text);
        }
    }

    #[Test]
    public function missing_material_and_homework_read_as_what_was_recorded(): void
    {
        $ana = $this->enroll('Ana Costa');

        $material = $this->texts($this->draft($this->makeRecord($ana, EvidenceKind::MissingMaterial, ['description' => 'Sem manual.'])));
        $this->assertStringContainsString('registei que o seu educando não trouxe o material necessário.', $material['guardian']);
        $this->assertStringContainsString('para a importância de trazer o material necessário.', $material['guardian']);
        $this->assertStringContainsString('registei que o(a) aluno(a) Ana Costa não trouxe o material necessário.', $material['class_director']);

        $homework = $this->texts($this->draft($this->makeRecord($ana, EvidenceKind::Homework, ['homework_status' => HomeworkStatus::NotDone->value])));
        $this->assertStringContainsString('registei que o seu educando não apresentou o trabalho de casa.', $homework['guardian']);
        $this->assertStringContainsString('para a importância da realização do trabalho de casa.', $homework['guardian']);

        $partial = $this->texts($this->draft($this->makeRecord($ana, EvidenceKind::Homework, ['homework_status' => HomeworkStatus::PartiallyDone->value])));
        $this->assertStringContainsString('apresentou o trabalho de casa parcialmente realizado.', $partial['guardian']);

        foreach ([$material, $homework, $partial] as $texts) {
            foreach ($texts as $text) {
                $this->assertStringNotContainsString('disciplinar', $text);
            }
        }
    }

    #[Test]
    public function a_positive_record_closes_by_valuing_not_by_asking(): void
    {
        $ana = $this->enroll('Ana Costa');

        $texts = $this->texts($this->draft($this->makeRecord($ana, EvidenceKind::PositiveBehaviour, ['description' => 'Ajudou um colega.'])));

        $this->assertStringContainsString('registei um comportamento meritório do seu educando.', $texts['guardian']);
        $this->assertStringContainsString('Partilho esta informação por considerar importante valorizar o percurso do seu educando.', $texts['guardian']);
        $this->assertStringNotContainsString('Solicito', $texts['guardian']);
        $this->assertStringContainsString('Partilho por ser um aspeto positivo a valorizar.', $texts['class_director']);
    }

    #[Test]
    public function an_incident_says_disciplinary_with_its_severity(): void
    {
        $ana = $this->enroll('Ana Costa');

        $texts = $this->texts($this->draft($this->makeRecord($ana, EvidenceKind::Incident, ['disciplinary_severity' => DisciplinarySeverity::Grade3->value])));

        $this->assertStringContainsString('registei uma ocorrência disciplinar envolvendo o seu educando, classificada como «Perturbação ligeira da aula (G3)».', $texts['guardian']);
        $this->assertStringContainsString('para a importância de um comportamento adequado em sala de aula.', $texts['guardian']);
        $this->assertStringContainsString('envolvendo o(a) aluno(a) Ana Costa', $texts['class_director']);
    }

    #[Test]
    public function a_note_without_its_description_only_says_there_is_an_observation(): void
    {
        $ana = $this->enroll('Ana Costa');
        $record = $this->makeRecord($ana, EvidenceKind::Note, ['description' => "Esteve mais atento.\n\nÉ de manter."]);

        $response = $this->draft($record)->assertOk()->assertJsonPath('needs_description', true);
        $this->assertStringContainsString('registei uma observação sobre o seu educando.', $this->texts($response)['guardian']);

        $included = $this->draft($record, includeDescription: true)->assertOk()->assertJsonPath('needs_description', false);
        $guardian = $this->texts($included)['guardian'];
        $this->assertStringContainsString("registei a seguinte observação sobre o seu educando:\n\nEsteve mais atento.\n\nÉ de manter.\n\n", $guardian);
    }

    #[Test]
    public function the_description_enters_verbatim_only_when_asked_and_another_name_stays_out_by_default(): void
    {
        $ana = $this->enroll('Ana Costa');
        $this->enroll('Rui Sousa');
        $record = $this->makeRecord($ana, EvidenceKind::Lateness, ['description' => 'Entrou com o Rui Sousa, às 8h40 — «atraso».']);

        foreach ($this->texts($this->draft($record)) as $text) {
            $this->assertStringNotContainsString('Rui', $text);
        }

        $texts = $this->texts($this->draft($record, includeDescription: true));
        $this->assertStringContainsString("registei um atraso do seu educando.\n\nEntrou com o Rui Sousa, às 8h40 — «atraso».\n\nSolicito", $texts['guardian']);
        $this->assertStringContainsString('Entrou com o Rui Sousa, às 8h40 — «atraso».', $texts['class_director']);
    }

    #[Test]
    public function a_whole_class_record_has_no_draft_for_families(): void
    {
        $record = $this->makeRecord(null, EvidenceKind::MissingMaterial, ['description' => 'Muitos sem manual.']);

        $response = $this->draft($record)->assertOk()->assertJsonPath('individual', false);
        $texts = $this->texts($response);

        $this->assertSame(['class_director', 'other'], array_keys($texts));
        $this->assertStringContainsString('registei que a turma não trouxe o material necessário.', $texts['class_director']);
    }

    #[Test]
    public function another_organizations_record_is_not_found(): void
    {
        $record = $this->makeRecord($this->enroll('Ana Costa'), EvidenceKind::Lateness);
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->getJson('/records/'.$record->ulid.'/comunicacao')->assertNotFound();
    }

    #[Test]
    public function a_member_who_does_not_teach_the_class_cannot_prepare_it(): void
    {
        $record = $this->makeRecord($this->enroll('Ana Costa'), EvidenceKind::Lateness);
        $colleague = $this->colleagueTeaching();

        $status = $this->actingAs($colleague)
            ->withSession(['organization_id' => $this->organization->id])
            ->getJson('/records/'.$record->ulid.'/comunicacao')
            ->status();

        $this->assertContains($status, [403, 404]);
    }

    #[Test]
    public function saving_one_student_offers_the_draft_and_several_do_not(): void
    {
        $ana = $this->enroll('Ana Costa');
        $rui = $this->enroll('Rui Sousa');

        $this->postRecord(['enrollment_ids' => [$ana->id]])->assertRedirect();
        $flash = session('inertia.flash_data');
        $created = $this->inTenant($this->organization, fn (): EvidenceRecord => EvidenceRecord::query()->latest('id')->firstOrFail());
        $this->assertSame(['ulid' => $created->ulid, 'individual' => true], $flash['record_created']);
        $this->assertSame('Registo guardado.', $flash['toast']['message']);

        $this->postRecord(['enrollment_ids' => [$ana->id, $rui->id], 'submission_key' => 'outra-chave'])->assertRedirect();
        $flash = session('inertia.flash_data');
        $this->assertFalse($flash['record_created']['individual']);
        $this->assertCount(2, $flash['record_created']['ulids']);
        $this->assertArrayNotHasKey('ulid', $flash['record_created']);

        $this->postRecord(['enrollment_ids' => [], 'submission_key' => 'chave-turma'])->assertRedirect();
        $this->assertFalse(session('inertia.flash_data')['record_created']['individual']);
    }
}
