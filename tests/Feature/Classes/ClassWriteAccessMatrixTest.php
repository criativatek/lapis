<?php

namespace Tests\Feature\Classes;

use App\Models\AcademicPeriod;
use App\Models\ClassGroup;
use App\Models\CorrectionImport;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\EvidenceRecord;
use App\Models\Instrument;
use App\Models\InterimAssessment;
use App\Models\Intervention;
use App\Models\Lesson;
use App\Models\RecurringLessonSlot;
use App\Models\SchoolClass;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * QUEM ESCREVE NUMA TURMA (product-direction §9.1 e §9.2) — a matriz.
 *
 * Um observador consulta; o titular e os coprofessores escrevem; uma turma
 * arquivada só se consulta. Este ficheiro percorre CADA rota de escrita de uma
 * turma e prova, para o observador, um 403 sem nenhuma linha alterada, e, para
 * o coprofessor, que a autorização passa (qualquer resposta que não seja 403).
 * A mesma matriz, com o titular numa turma arquivada, recusa as inscrições e as
 * avaliações com a razão legível.
 *
 * O TESTE-GUARDA (ClassWriteRoutesAreClassifiedTest) compara as rotas
 * registadas com este inventário: uma rota de escrita nova com `{class}` (ou
 * elemento, aula, medida, registo…) que não esteja classificada faz-no falhar.
 */
class ClassWriteAccessMatrixTest extends ClassAccessTestCase
{
    /** @return array<string, array{0: list<mixed>, 1: array<string, mixed>, 2: string}> */
    protected function plan(): array
    {
        $this->seedThroughTheApplication();

        return $this->asTenant(fn (): array => $this->entries($this->world()));
    }

    /**
     * nome da rota => [parâmetros, payload, tipo]
     *
     * @param  array<string, mixed>  $w
     * @return array<string, array{0: list<mixed>, 1: array<string, mixed>, 2: string}>
     */
    protected function entries(array $w): array
    {
        /** @var SchoolClass $class */
        $class = $w['class'];
        /** @var AcademicPeriod $period */
        $period = $w['period'];
        /** @var Enrollment $e1 */
        $e1 = $w['enrollments'][0];
        /** @var Instrument $instrument */
        $instrument = $w['instrument'];
        /** @var Lesson $lesson */
        $lesson = $w['lesson'];
        /** @var RecurringLessonSlot $slot */
        $slot = $w['slot'];
        /** @var ClassGroup $group */
        $group = $w['group'];
        $domain = Domain::query()->orderBy('id')->firstOrFail();
        $intervention = Intervention::query()->orderBy('id')->firstOrFail();
        $record = EvidenceRecord::query()->orderBy('id')->firstOrFail();
        $interim = InterimAssessment::query()->orderBy('id')->firstOrFail();
        $import = CorrectionImport::query()->orderBy('id')->firstOrFail();
        $token = '00000000-0000-4000-8000-000000000000';
        $today = now()->toDateString();

        return [
            // A turma
            'classes.update' => [[$class], ['label' => '7.º A (alterada)'], self::SHARED],
            'classes.activate' => [[$class], [], self::ARCHIVED],
            'classes.archive' => [[$class], [], self::SHARED],
            'classes.restore' => [[$class], [], self::SHARED],
            'classes.destroy' => [[$class], [], self::OWNER],
            // Inscrições, listas, fotografias
            'classes.students.store' => [[$class], ['name' => 'Aluno Novo', 'enrolled_on' => $today], self::ARCHIVED],
            'classes.students.update' => [[$class, $e1], ['class_number' => 9], self::ARCHIVED],
            'classes.students.destroy' => [[$class, $e1], [], self::ARCHIVED],
            'classes.process-numbers.update' => [[$class], ['process_numbers' => [$e1->ulid => '123']], self::ARCHIVED],
            'classes.existing-students.store' => [[$class], ['student_ids' => []], self::ARCHIVED],
            'classes.students.photo.update' => [[$class, $e1], [], self::ARCHIVED],
            'classes.students.photo.destroy' => [[$class, $e1], [], self::ARCHIVED],
            'classes.photos.store' => [[$class], [], self::ARCHIVED],
            'classes.roster-imports.store' => [[$class], [], self::ARCHIVED],
            'classes.roster-imports.attach-photos' => [[$class, $token], [], self::ARCHIVED],
            'classes.roster-imports.confirm' => [[$class, $token], [], self::ARCHIVED],
            'classes.roster-imports.discard' => [[$class, $token], [], self::SHARED],
            // Caracterização
            'classes.characterisation.update' => [[$class], [], self::SHARED],
            'classes.characterisation.student.update' => [[$class, $e1], [], self::SHARED],
            'classes.characterisation.measures.store' => [[$class, $e1], [], self::SHARED],
            'classes.characterisation-imports.preview' => [[$class], [], self::SHARED],
            'classes.characterisation-imports.store' => [[$class], [], self::SHARED],
            // Grupos
            'classes.groups.store' => [[$class], ['label' => 'T2'], self::SHARED],
            'classes.groups.update' => [[$class, $group], ['label' => 'T1b'], self::SHARED],
            'classes.groups.destroy' => [[$class, $group], [], self::SHARED],
            'classes.groups.archive' => [[$class, $group], [], self::SHARED],
            'classes.groups.restore' => [[$class, $group], [], self::SHARED],
            'classes.groups.reorder' => [[$class], ['order' => [$group->id]], self::SHARED],
            'classes.groups.assign' => [[$class], ['assignments' => []], self::SHARED],
            'classes.groups.move' => [[$class], [], self::SHARED],
            'classes.groups.swap' => [[$class], [], self::SHARED],
            // Aulas, horário
            'lessons.summary.update' => [[$lesson], ['content' => 'Sumário.', 'summary_version' => 0], self::SHARED],
            'lessons.summary.content.update' => [[$lesson], ['content' => 'Sumário.', 'summary_version' => 0], self::SHARED],
            'lessons.summary.clear' => [[$lesson], ['summary_version' => 0], self::SHARED],
            'lessons.destroy' => [[$lesson], [], self::SHARED],
            'lessons.mark-taught' => [[$lesson], [], self::SHARED],
            'lessons.number.preview' => [[$lesson], ['lesson_number' => 3], self::SHARED],
            'lessons.attendance.draft' => [[$lesson], ['absent' => []], self::SHARED],
            'lessons.attendance.record' => [[$lesson], ['absent' => []], self::SHARED],
            'lessons.attendance.correct' => [[$lesson, $e1->student], [], self::SHARED],
            'lessons.materialize' => [[$class], ['from' => '2026-12-14', 'to' => '2026-12-20'], self::SHARED],
            'lesson-slots.update' => [[$slot], ['class_id' => $class->id, 'day_of_week' => 3, 'starts_at' => '10:30', 'ends_at' => '11:20'], self::SHARED],
            'lesson-slots.destroy' => [[$slot], [], self::SHARED],
            // Elementos de avaliação
            'instruments.store' => [[$class], ['title' => 'Novo', 'academic_period_id' => $period->id], self::ARCHIVED],
            'instruments.update' => [[$instrument], ['title' => 'Alterado'], self::ARCHIVED],
            'instruments.cancel' => [[$instrument], [], self::ARCHIVED],
            'instruments.revert-cancellation' => [[$instrument], [], self::ARCHIVED],
            'instruments.scores.save' => [[$instrument], ['cells' => []], self::ARCHIVED],
            'instruments.items.labels' => [[$instrument], ['labels' => []], self::ARCHIVED],
            'instruments.items.notes' => [[$instrument], ['notes' => []], self::ARCHIVED],
            'instruments.students.comment' => [[$instrument, $e1], ['comment' => 'Boa evolução.'], self::ARCHIVED],
            'instruments.results.note' => [[$instrument], ['note' => 'Nota.'], self::ARCHIVED],
            'instruments.domains.assign' => [[$instrument], ['domains' => []], self::ARCHIVED],
            'instruments.complete' => [[$instrument], [], self::ARCHIVED],
            'instruments.reopen' => [[$instrument], [], self::ARCHIVED],
            'instruments.destroy' => [[$instrument], [], self::ARCHIVED],
            // Classificações, domínios
            'classifications.propose' => [[$class, $period->ulid], [], self::ARCHIVED],
            'classifications.publish' => [[$class, $period->ulid], [], self::ARCHIVED],
            'classifications.decide' => [[$class, $period->ulid, $e1], [], self::ARCHIVED],
            'evaluation-sheets.domain-decision' => [[$class, $period->ulid, $e1, $domain], [], self::ARCHIVED],
            'results.final-domain-decision' => [[$class, $e1, $domain], [], self::ARCHIVED],
            // Autoavaliação
            'self-assessments.renew' => [[$class], [], self::ARCHIVED],
            'self-assessments.questions.update' => [[$class], ['prompts' => []], self::ARCHIVED],
            'self-assessments.store' => [[$class, $period->ulid, $e1], [], self::ARCHIVED],
            // Medidas, registos
            'interventions.store' => [[$class], $this->interventionPayload(), self::SHARED],
            'interventions.bulk-status' => [[$class], ['status' => 'in_progress'], self::SHARED],
            'records.store' => [[$class], ['kind' => 'homework', 'enrollment_ids' => [], 'description' => 'x'], self::ARCHIVED],
            'records.incident.rewrite' => [[$class], ['kind' => 'incident', 'description' => 'Incidente na aula.'], self::ARCHIVED],
            'records.homework-batch.update' => [[$class], [], self::ARCHIVED],
            'records.homework-batch.destroy' => [[$class], [], self::ARCHIVED],
            'interventions.update' => [[$intervention], $this->interventionPayload(['description' => 'Alterada']), self::SHARED],
            'interventions.status.update' => [[$intervention], ['status' => 'in_progress'], self::SHARED],
            'interventions.reviews.store' => [[$intervention], ['notes' => 'Revisão.'], self::SHARED],
            'interventions.destroy' => [[$intervention], [], self::SHARED],
            'interventions.batch.destroy' => [[$intervention], [], self::SHARED],
            'records.update' => [[$record], ['kind' => 'participation', 'participation_level' => 'positive', 'description' => 'Alterado.', 'occurred_at' => '2026-12-10', 'enrollment_id' => $e1->id], self::ARCHIVED],
            'records.destroy' => [[$record], [], self::ARCHIVED],
            // Avaliações intercalares (editar o nome, apagar)
            'interim-assessments.update' => [[$class, $interim], ['name' => 'Outro nome'], self::ARCHIVED],
            'interim-assessments.destroy' => [[$class, $interim], [], self::ARCHIVED],
            // Importação de correções
            'correction-imports.update' => [[$import], ['mode' => 'create'], self::ARCHIVED],
            'correction-imports.confirm' => [[$import], [], self::STATEFUL],
            'correction-imports.destroy' => [[$import], [], self::SHARED],
            // Frequência, exceções de inscrição, perfil, momentos
            'classes.participations.store' => [[$class], [], self::ARCHIVED],
            'classes.participations.reactivate' => [[$class], [], self::ARCHIVED],
            'classes.external-results.store' => [[$class], [], self::ARCHIVED],
            'classes.students.late-assessment.store' => [[$class, $e1], [], self::ARCHIVED],
            'classes.students.late-assessment.destroy' => [[$class, $e1], [], self::ARCHIVED],
            'classes.students.reactivation.store' => [[$class, $e1], [], self::ARCHIVED],
            'classes.students.exit-date.update' => [[$class, $e1], [], self::ARCHIVED],
            'classes.profile.update' => [[$class], ['assessment_profile_version_id' => 1], self::STATEFUL],
            'classes.profile-migration.store' => [[$class], [], self::STATEFUL],
            'interim-assessments.store' => [[$class], ['academic_period_id' => $period->id, 'reference_date' => '2026-12-14', 'name' => 'Outra'], self::ARCHIVED],
            'evaluation-sheets.store' => [[$class, $period->ulid], ['moment_label' => 'Momento', 'effective_at' => '2026-12-15', 'scope' => 'period'], self::ARCHIVED],
            'correction-imports.store' => [[], ['class_id' => $class->id, 'source' => 'generic', 'file' => UploadedFile::fake()->createWithContent('respostas.csv', 'Aluno;P1
Ana;1
')], self::ARCHIVED],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function writeRoutes(): array
    {
        $names = [
            'classes.update', 'classes.activate', 'classes.archive', 'classes.restore', 'classes.destroy',
            'classes.students.store', 'classes.students.update', 'classes.students.destroy', 'classes.process-numbers.update',
            'classes.existing-students.store', 'classes.students.photo.update', 'classes.students.photo.destroy',
            'classes.photos.store', 'classes.roster-imports.store', 'classes.roster-imports.attach-photos',
            'classes.roster-imports.confirm', 'classes.roster-imports.discard',
            'classes.characterisation.update', 'classes.characterisation.student.update', 'classes.characterisation.measures.store',
            'classes.characterisation-imports.preview', 'classes.characterisation-imports.store',
            'classes.groups.store', 'classes.groups.update', 'classes.groups.destroy', 'classes.groups.archive',
            'classes.groups.restore', 'classes.groups.reorder', 'classes.groups.assign', 'classes.groups.move', 'classes.groups.swap',
            'lessons.summary.update', 'lessons.summary.content.update', 'lessons.summary.clear', 'lessons.destroy',
            'lessons.mark-taught', 'lessons.number.preview', 'lessons.attendance.draft', 'lessons.attendance.record',
            'lessons.attendance.correct', 'lessons.materialize', 'lesson-slots.update', 'lesson-slots.destroy',
            'instruments.store', 'instruments.update', 'instruments.cancel', 'instruments.revert-cancellation',
            'instruments.scores.save', 'instruments.items.labels', 'instruments.items.notes', 'instruments.students.comment',
            'instruments.results.note', 'instruments.domains.assign', 'instruments.complete', 'instruments.reopen', 'instruments.destroy',
            'classifications.propose', 'classifications.publish', 'classifications.decide',
            'evaluation-sheets.domain-decision', 'results.final-domain-decision',
            'self-assessments.renew', 'self-assessments.questions.update', 'self-assessments.store',
            'interventions.store', 'interventions.bulk-status',
            'records.store', 'records.incident.rewrite', 'records.homework-batch.update', 'records.homework-batch.destroy',
            'interventions.update', 'interventions.status.update', 'interventions.reviews.store', 'interventions.destroy',
            'interventions.batch.destroy', 'records.update', 'records.destroy',
            'interim-assessments.update', 'interim-assessments.destroy',
            'correction-imports.update', 'correction-imports.confirm', 'correction-imports.destroy',
            'classes.participations.store', 'classes.participations.reactivate', 'classes.external-results.store',
            'classes.students.late-assessment.store', 'classes.students.late-assessment.destroy',
            'classes.students.reactivation.store', 'classes.students.exit-date.update',
            'classes.profile.update', 'classes.profile-migration.store',
            'interim-assessments.store', 'evaluation-sheets.store',
            'correction-imports.store',
        ];

        return array_combine($names, array_map(fn (string $name): array => [$name], $names));
    }

    #[Test]
    #[DataProvider('writeRoutes')]
    public function an_observer_is_refused_on_every_write_route_and_nothing_changes(string $name): void
    {
        $entry = $this->plan()[$name];
        $before = $this->snapshot();

        $response = $this->request($this->observer, $name, $entry[0], $entry[1]);

        $this->assertSame(403, $response->getStatusCode(), "«{$name}» devia recusar o observador, devolveu {$response->getStatusCode()}.");
        $this->assertSame($before, $this->snapshot(), "«{$name}» recusou mas alterou a base de dados.");
    }

    #[Test]
    #[DataProvider('writeRoutes')]
    public function a_co_teacher_passes_authorisation_on_every_write_route(string $name): void
    {
        $entry = $this->plan()[$name];

        $status = $this->request($this->coTeacher, $name, $entry[0], $entry[1])->getStatusCode();

        if ($entry[2] === self::OWNER) {
            $this->assertSame(403, $status, "«{$name}» é só do titular.");

            return;
        }

        if ($entry[2] === self::STATEFUL) {
            // A política depende também do estado do objeto: o coprofessor não prova nada por aqui.
            $this->assertLessThan(500, $status);

            return;
        }

        $this->assertNotContains($status, [401, 403], "«{$name}» recusou o coprofessor ({$status}).");
        $this->assertLessThan(500, $status, "«{$name}» falhou com {$status} para o coprofessor.");
    }

    #[Test]
    #[DataProvider('writeRoutes')]
    public function an_archived_class_refuses_enrolments_and_assessments_even_to_the_titular(string $name): void
    {
        $entry = $this->plan()[$name];

        if (! in_array($entry[2], [self::ARCHIVED, self::STATEFUL], true)) {
            $this->markTestSkipped('Escrita que o arquivo não bloqueia (ver o relatório da decisão).');
        }

        $this->archive();
        $before = $this->snapshot();

        $response = $this->request($this->teacher, $name, $entry[0], $entry[1]);

        $this->assertSame(403, $response->getStatusCode(), "«{$name}» devia recusar numa turma arquivada, devolveu {$response->getStatusCode()}.");
        $this->assertStringContainsString('arquivada', (string) $response->getContent(), "«{$name}» recusa sem dizer porquê.");
        $this->assertSame($before, $this->snapshot(), "«{$name}» recusou mas alterou a base de dados.");
    }

    #[Test]
    public function the_refusal_on_an_archived_class_says_why(): void
    {
        $this->archive();

        $response = $this->request($this->teacher, 'classes.students.store', [$this->class], ['name' => 'Aluno Novo', 'enrolled_on' => now()->toDateString()]);

        $response->assertForbidden();
        $this->assertStringContainsString('arquivada', (string) $response->getContent());
    }
}
