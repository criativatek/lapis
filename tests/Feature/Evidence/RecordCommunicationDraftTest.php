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

        // Nome fixo: o professor assina cada rascunho, e o faker pt_PT sorteia
        // nomes como «Rui» ou «Mariana», que os testes afirmam não estarem lá.
        $this->teacher->forceFill(['name' => 'Professor Exemplo'])->save();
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
            "Caro(a) Encarregado(a) de Educação,\n\nInformo que, no dia 12 de outubro, o seu educando chegou atrasado à aula de {$subject}.\n\nAgradeço a sua colaboração na sensibilização para a importância da pontualidade.\n\nCom os melhores cumprimentos,\n{$teacher}",
            $texts['guardian'],
        );
        $this->assertSame(
            "Olá!\n\nPara teu conhecimento, registei um atraso de Ana Costa na aula de {$subject} de 12 de outubro.\n\nCumprimentos,\n{$teacher}",
            $texts['class_director'],
        );
        $this->assertSame(
            "Bom dia,\n\nInformo que registei um atraso de Ana Costa na aula de {$subject} de 12 de outubro.\n\nFico ao dispor para qualquer esclarecimento.\n\nCom os melhores cumprimentos,\n{$teacher}",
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
        $this->assertStringContainsString('o seu educando não trouxe o material necessário para a aula de', $material['guardian']);
        $this->assertStringContainsString('Agradeço a sua colaboração na sensibilização para a importância de trazer o material necessário.', $material['guardian']);
        $this->assertStringContainsString('registei uma falta de material de Ana Costa na aula de', $material['class_director']);

        $homework = $this->texts($this->draft($this->makeRecord($ana, EvidenceKind::Homework, ['homework_status' => HomeworkStatus::NotDone->value])));
        $this->assertStringContainsString('o seu educando não apresentou o trabalho de casa na aula de', $homework['guardian']);
        $this->assertStringContainsString('para a importância da realização do trabalho de casa.', $homework['guardian']);

        $partial = $this->texts($this->draft($this->makeRecord($ana, EvidenceKind::Homework, ['homework_status' => HomeworkStatus::PartiallyDone->value])));
        $this->assertStringContainsString('apresentou o trabalho de casa incompleto', $partial['guardian']);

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

        $this->assertStringContainsString('um comportamento que merece ser valorizado.', $texts['guardian']);
        $this->assertStringContainsString('Partilho esta informação por considerar importante valorizar o percurso do seu educando.', $texts['guardian']);
        $this->assertStringNotContainsString('Agradeço a sua colaboração', $texts['guardian']);
        $this->assertStringContainsString('Partilho por ser um aspeto positivo a valorizar.', $texts['class_director']);
    }

    #[Test]
    public function an_incident_says_disciplinary_with_its_severity(): void
    {
        $ana = $this->enroll('Ana Costa');

        $texts = $this->texts($this->draft($this->makeRecord($ana, EvidenceKind::Incident, ['disciplinary_severity' => DisciplinarySeverity::Grade3->value])));

        $this->assertStringContainsString('uma ocorrência disciplinar que envolveu o seu educando («Perturbação ligeira da aula (G3)»).', $texts['guardian']);
        $this->assertStringContainsString('para a importância de um comportamento adequado na sala de aula.', $texts['guardian']);
        $this->assertStringContainsString('registei uma ocorrência disciplinar envolvendo Ana Costa', $texts['class_director']);
    }

    #[Test]
    public function a_note_without_its_description_only_says_there_is_an_observation(): void
    {
        $ana = $this->enroll('Ana Costa');
        $record = $this->makeRecord($ana, EvidenceKind::Note, ['description' => "Esteve mais atento.\n\nÉ de manter."]);

        $response = $this->draft($record)->assertOk()->assertJsonPath('needs_description', true);
        $this->assertStringContainsString('registei uma observação sobre o seu educando na aula de ', $this->texts($response)['guardian']);
        $this->assertStringNotContainsString('a seguinte observação', $this->texts($response)['guardian']);

        $included = $this->draft($record, includeDescription: true)->assertOk()->assertJsonPath('needs_description', false);
        $guardian = $this->texts($included)['guardian'];
        $this->assertStringContainsString("a seguinte observação sobre o seu educando:\n\nEsteve mais atento.\n\nÉ de manter.\n\n", $guardian);
    }

    #[Test]
    public function the_description_enters_verbatim_only_when_asked_and_another_name_stays_out_by_default(): void
    {
        // «Brás Quaresma» não existe nas listas do faker: com «Rui», o nome
        // sorteado do professor, que assina o rascunho, fazia o teste falhar ao acaso.
        $ana = $this->enroll('Ana Costa');
        $this->enroll('Brás Quaresma');
        $record = $this->makeRecord($ana, EvidenceKind::Lateness, ['description' => 'Entrou com o Brás Quaresma, às 8h40 — «atraso».']);

        foreach ($this->texts($this->draft($record)) as $text) {
            $this->assertStringNotContainsString('Brás', $text);
            $this->assertStringNotContainsString('Quaresma', $text);
        }

        $texts = $this->texts($this->draft($record, includeDescription: true));
        $this->assertStringContainsString('o seu educando chegou atrasado à aula de', $texts['guardian']);
        $this->assertStringContainsString('Entrou com o Brás Quaresma, às 8h40 — «atraso».', $texts['class_director']);
    }

    #[Test]
    public function a_whole_class_record_has_no_draft_for_families(): void
    {
        $record = $this->makeRecord(null, EvidenceKind::MissingMaterial, ['description' => 'Muitos sem manual.']);

        $response = $this->draft($record)->assertOk()->assertJsonPath('individual', false);
        $texts = $this->texts($response);

        $this->assertSame(['class_director', 'other'], array_keys($texts));
        $this->assertStringContainsString('registei uma falta de material da turma', $texts['class_director']);
    }

    #[Test]
    public function a_record_about_the_whole_class_contracts_the_article(): void
    {
        foreach ([
            [EvidenceKind::Lateness, 'registei um atraso da turma na aula'],
            [EvidenceKind::Support, 'registei um apoio à turma no âmbito'],
            [EvidenceKind::Contact, 'registei um contacto relativo à turma no âmbito'],
            [EvidenceKind::Activity, 'registei uma atividade da turma no âmbito'],
            [EvidenceKind::Note, 'registei uma observação sobre a turma na aula'],
        ] as [$kind, $expected]) {
            foreach ($this->texts($this->draft($this->makeRecord(null, $kind))) as $text) {
                $this->assertStringContainsString($expected, $text);
                $this->assertDoesNotMatchRegularExpression('/\b(de|a) (a|o) (turma|aluno)\b/u', $text);
            }
        }
    }

    #[Test]
    public function without_the_description_no_draft_announces_one(): void
    {
        $ana = $this->enroll('Ana Costa');

        foreach ([EvidenceKind::Note, EvidenceKind::Support, EvidenceKind::Contact, EvidenceKind::Activity] as $kind) {
            $record = $this->makeRecord($ana, $kind, ['description' => 'Texto reservado.']);

            foreach ($this->texts($this->draft($record)) as $text) {
                $this->assertStringNotContainsString('seguinte', $text);
                $this->assertStringNotContainsString(":\n", $text);
                $this->assertStringNotContainsString('Texto reservado.', $text);
            }

            foreach ($this->texts($this->draft($record, includeDescription: true)) as $text) {
                $this->assertStringContainsString(":\n\nTexto reservado.", $text);
            }
        }
    }

    #[Test]
    public function a_contact_and_a_support_are_not_told_as_something_recorded_in_class(): void
    {
        $ana = $this->enroll('Ana Costa');
        $subject = $this->subjectName();

        foreach ([
            [EvidenceKind::Support, 'um apoio'],
            [EvidenceKind::Contact, 'um contacto relativo'],
        ] as [$kind, $what]) {
            $record = $this->makeRecord($ana, $kind, ['description' => 'Conversa breve.']);

            foreach ([false, true] as $included) {
                foreach ($this->texts($this->draft($record, $included)) as $text) {
                    $this->assertStringContainsString("registei {$what}", $text);
                    $this->assertStringContainsString("no âmbito da disciplina de {$subject}", $text);
                    $this->assertStringNotContainsString('na aula', $text);
                }
            }
        }
    }

    #[Test]
    public function a_homework_sentence_that_opens_with_the_lesson_is_set_off_by_commas(): void
    {
        $ana = $this->enroll('Ana Costa');
        $subject = $this->subjectName();

        foreach ([
            [HomeworkStatus::Done, 'apresentou o trabalho de casa'],
            [HomeworkStatus::PartiallyDone, 'apresentou o trabalho de casa incompleto'],
            [HomeworkStatus::NotDone, 'não apresentou o trabalho de casa'],
        ] as [$status, $fact]) {
            $texts = $this->texts($this->draft($this->makeRecord($ana, EvidenceKind::Homework, ['homework_status' => $status->value])));
            $sentence = "na aula de {$subject} de 12 de outubro, Ana Costa {$fact}.";

            $this->assertStringContainsString("Informo que, {$sentence}", $texts['other']);
            $this->assertStringContainsString("Para teu conhecimento, {$sentence}", $texts['class_director']);
        }
    }

    #[Test]
    public function the_author_of_the_record_reads_it_in_the_first_person(): void
    {
        $record = $this->makeRecord($this->enroll('Ana Costa'), EvidenceKind::Lateness);

        $texts = $this->texts($this->draft($record));

        $this->assertStringContainsString('registei um atraso de Ana Costa', $texts['class_director']);
        $this->assertStringContainsString('registei um atraso de Ana Costa', $texts['other']);
    }

    #[Test]
    public function another_teacher_of_the_class_never_claims_to_have_recorded_it(): void
    {
        $this->assertImpersonalFor($this->colleagueTeaching($this->schoolClass));
    }

    #[Test]
    public function an_observer_never_claims_to_have_recorded_it(): void
    {
        $observer = $this->colleagueTeaching();
        $this->inTenant($this->organization, fn () => $this->schoolClass->teachers()->attach($observer, ['role' => 'observer']));

        $this->assertImpersonalFor($observer);
    }

    private function assertImpersonalFor(User $viewer): void
    {
        $ana = $this->enroll('Ana Costa');

        foreach ([
            [EvidenceKind::Lateness, 'foi registado um atraso de Ana Costa'],
            [EvidenceKind::MissingMaterial, 'foi registada uma falta de material de Ana Costa'],
            [EvidenceKind::Difficulty, 'foram registadas dificuldades de Ana Costa'],
            [EvidenceKind::Progress, 'foram registados progressos de Ana Costa'],
            [EvidenceKind::Note, 'foi registada uma observação sobre Ana Costa'],
        ] as [$kind, $expected]) {
            $record = $this->makeRecord($ana, $kind);

            $texts = $this->texts($this->actingAs($viewer)
                ->withSession(['organization_id' => $this->organization->id])
                ->getJson('/records/'.$record->ulid.'/comunicacao')
                ->assertOk());

            $this->assertStringContainsString($expected, $texts['class_director']);
            $this->assertStringContainsString($expected, $texts['other']);

            foreach ($texts as $text) {
                $this->assertStringNotContainsString('registei', $text);
                $this->assertStringEndsWith($viewer->name, $text);
            }
        }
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
