<?php

namespace Tests\Feature\HigherEducation;

use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\HigherEducationComponent;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationRegime;
use App\Models\HigherEducationScoreEvent;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Services\HigherEducation\HigherEducationUnitView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\Feature\HigherEducation\Concerns\RestoresHigherEducationBackups;
use Tests\TestCase;

/**
 * ENSAIO COMPLETO de cópia e restauro (E5): uma conta com os DOIS regimes, anos com a mesma designação
 * («2026/2027» na escola e no superior, em duas instituições), estudantes com nomes e números coincidentes,
 * classificações com histórico, faltas e reposição, melhorias justificadas e o fecho coletivo, tentativas de
 * exame com decisões (uma desatualizada), correções com autoria e valores cifrados. Compara os dados
 * FUNCIONAIS antes e depois do restauro e testa as recusas controladas. Só dados fictícios.
 */
class HigherEducationFullRehearsalTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;
    use RestoresHigherEducationBackups;

    private SchoolClass $unitB;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** A conta de origem: escola + duas instituições, todas com «2026/2027». */
    private function sourceAccount(): void
    {
        // Instituição A: unidade com 4 estudantes («Estudante Fictício 1..4», números F01..F04).
        $this->higherUnit(4);
        $label = $this->heClass->academicYear->label;
        $organization = $this->heOrganization;
        $teacher = $this->heTeacher;

        // Percursos da unidade A.
        $this->grade('12.00', '14.00', ['value' => '0.50', 'justification' => 'Justificação fictícia — trabalho adicional.'], 0)->assertSessionHasNoErrors();
        $this->grade('12.00', '14.00', ['value' => '0.30', 'justification' => 'Justificação fictícia corrigida.'], 0)->assertSessionHasNoErrors(); // correção
        $this->grade('12.00', '14.00', null, 1)->assertSessionHasNoErrors();
        $this->grade('6.00', '7.00', null, 2)->assertSessionHasNoErrors();
        $this->grade('10.00', '12.00', null, 3)->assertSessionHasNoErrors();
        $this->grade('10.00', null, null, 3, 'absent')->assertSessionHasNoErrors(); // falta
        $this->grade('11.00', '13.00', null, 3)->assertSessionHasNoErrors(); // reposição da nota

        $closing = $this->unitProps()['improvementClosing'];
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/melhorias/concluir", [
            'operation' => (string) Str::ulid(), 'pending' => $closing['pending'], 'fingerprint' => $closing['fingerprint'],
        ])->assertSessionHasNoErrors();

        foreach ([['normal', '2027-01-20', '12.00'], ['appeal', '2027-02-05', '15.00']] as [$season, $date, $score]) {
            $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames", ['enrollment' => $this->heEnrollments[2]->ulid, 'season' => $season, 'taken_on' => $date, 'score' => $score, 'status' => 'recorded'])->assertSessionHasNoErrors();
        }

        [$normal, $appeal] = $this->inTenant($organization, fn () => HigherEducationExamAttempt::query()->orderBy('id')->get()->all());
        $decision = fn (HigherEducationExamAttempt $attempt, string $reason) => $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames/decisao", [
            'enrollment' => $this->heEnrollments[2]->ulid, 'attempt' => $attempt->ulid, 'reason' => $reason,
            'revision' => DB::table('higher_education_score_events')->where('subject', 'exam_decision')->where('enrollment_id', $this->heEnrollments[2]->id)->max('id'),
        ])->assertSessionHasNoErrors();
        $decision($normal, 'Primeira decisão fictícia (desatualizada).');
        $decision($appeal, 'Segunda decisão fictícia (em vigor).');

        // Instituição B, MESMA designação, com a sua unidade — e estudantes com o mesmo nome e número da A.
        $this->heAct()->post('/superior/anos', ['label' => $label, 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'institution_name' => 'Instituição Fictícia B'])->assertSessionHasNoErrors();
        $yearB = $this->inTenant($organization, fn (): AcademicYear => AcademicYear::query()->forHigherEducation()->where('institution_name', 'Instituição Fictícia B')->sole());
        $this->heAct()->post('/superior/unidades', ['academic_year' => $yearB->ulid, 'name' => 'Unidade B Fictícia', 'code' => 'UB01', 'label' => 'Turma B'])->assertSessionHasNoErrors();
        $this->unitB = $this->inTenant($organization, fn (): SchoolClass => SchoolClass::query()->where('academic_year_id', $yearB->id)->sole());
        $this->heAct()->post("/superior/unidades/{$this->unitB->ulid}/regime/modelo")->assertSessionHasNoErrors();
        foreach ([['Estudante Fictício 1', 'F01'], ['Estudante Fictício 2', '00456']] as [$name, $number]) {
            $this->heAct()->post("/superior/unidades/{$this->unitB->ulid}/estudantes", ['name' => $name, 'number' => $number])->assertSessionHasNoErrors();
        }
        $components = $this->inTenant($organization, fn () => HigherEducationRegime::query()->where('class_id', $this->unitB->id)->sole()->components()->orderBy('position')->get());
        $enrollment = $this->inTenant($organization, fn () => Enrollment::query()->where('class_id', $this->unitB->id)->orderBy('id')->first());
        $this->heAct()->put("/superior/unidades/{$this->unitB->ulid}/classificacoes", ['scores' => $components->map(fn (HigherEducationComponent $component, int $index): array => [
            'enrollment' => $enrollment->ulid, 'component' => $component->ulid, 'score' => $index === 0 ? '9.00' : '11.00', 'status' => 'recorded', 'portfolio_points' => null, 'revision' => null,
        ])->all(), 'improvements' => []])->assertSessionHasNoErrors();

        // A escola: mesmo ano «2026/2027», uma turma e um estudante com o MESMO nome e um número igual ao do superior.
        $school = $this->inTenant($organization, fn () => AcademicYear::factory()->recycle($organization)->create(['label' => $label]));
        $this->inTenant($organization, function () use ($organization, $teacher, $school): void {
            $class = SchoolClass::factory()->recycle($organization)->create(['academic_year_id' => $school->id, 'label' => 'Turma Escolar Fictícia']);
            $class->teachers()->attach($teacher->id, ['role' => 'owner']);
            $student = Student::factory()->recycle($organization)->create();
            StudentIdentity::create(['student_id' => $student->id, 'organization_id' => $organization->id, 'display_name' => 'Estudante Fictício 1', 'school_number' => 'F01']);
            Enrollment::factory()->recycle($organization)->create(['class_id' => $class->id, 'student_id' => $student->id, 'class_number' => 1]);
        });
    }

    /**
     * Tudo o que é funcional, por turma, sem identidade de base de dados: estudantes e números, regime, valores, resultados,
     * estados, histórico ação a ação (com autoria e datas), decisões.
     *
     * @return array<string, mixed>
     */
    private function functional(Organization $organization): array
    {
        return $this->inTenant($organization, function (): array {
            $emails = User::query()->withoutGlobalScopes()->pluck('email', 'id');
            $state = [];

            foreach (SchoolClass::query()->with(['academicYear', 'enrollments.student.identity'])->orderBy('label')->get() as $class) {
                $names = $class->enrollments->mapWithKeys(fn (Enrollment $enrollment): array => [$enrollment->id => $enrollment->student->identity?->display_name]);
                $entry = [
                    'year' => [$class->academicYear->education_level->value, $class->academicYear->institution_name, $class->academicYear->institution_key, $class->academicYear->label],
                    'students' => $class->enrollments->map(fn (Enrollment $enrollment): array => [$names[$enrollment->id], $class->academicYear->education_level === EducationLevel::Higher ? $enrollment->student->identity?->school_number : null, $enrollment->class_number])->sortBy(0)->values()->all(),
                ];

                if ($class->academicYear->education_level === EducationLevel::Higher) {
                    $regime = HigherEducationRegime::query()->where('class_id', $class->id)->with('components.scores')->firstOrFail();
                    $labels = $regime->components->pluck('label', 'id');
                    $attempts = HigherEducationExamAttempt::query()->where('class_id', $class->id)->get();
                    $attemptNames = $attempts->mapWithKeys(fn (HigherEducationExamAttempt $attempt): array => [$attempt->id => "{$attempt->season}|{$attempt->taken_on?->toDateString()}"]);
                    $strip = function (mixed $value) use (&$strip): mixed {
                        if (! is_array($value)) {
                            return $value;
                        }
                        unset($value['ulid'], $value['enrollment'], $value['number'], $value['revision'], $value['attempt'], $value['considered_attempt']);

                        return array_map($strip, $value);
                    };
                    $results = $strip(app(HigherEducationUnitView::class)->propsFor($class)['results']);
                    usort($results, fn (array $left, array $right): int => strcmp((string) json_encode($left), (string) json_encode($right)));

                    $entry += [
                        'regime' => [$regime->global_minimum, $regime->improvement_max, $regime->exam_minimum, $regime->exam_max_score, $regime->portfolio_cap, $regime->criteria, $regime->revision],
                        'components' => $regime->components->map(fn (HigherEducationComponent $component): array => [$component->label, $component->position, $component->weight, $component->max_score])->all(),
                        'scores' => $regime->components->flatMap(fn (HigherEducationComponent $component) => $component->scores->map(fn ($score): array => [
                            $names[$score->enrollment_id], $component->label, $score->score, $score->status, $score->portfolio_points, $emails[$score->recorded_by] ?? null,
                        ]))->sortBy(fn (array $row): string => $row[0].$row[1])->values()->all(),
                        'improvements' => DB::table('higher_education_improvements')->where('class_id', $class->id)->get()->map(fn (object $row): array => [
                            $names[$row->enrollment_id], $row->value, Crypt::decryptString($row->justification), $emails[$row->recorded_by] ?? null,
                        ])->sortBy(0)->values()->all(),
                        'attempts' => $attempts->map(fn (HigherEducationExamAttempt $attempt): array => [$names[$attempt->enrollment_id], $attempt->season, $attempt->taken_on?->toDateString(), $attempt->score, $attempt->status, $emails[$attempt->recorded_by] ?? null])->all(),
                        'results' => $results,
                        'history' => HigherEducationScoreEvent::query()->where('class_id', $class->id)->orderBy('id')->get()->map(fn (HigherEducationScoreEvent $event): array => [
                            $names[$event->enrollment_id], $event->subject, $labels[$event->component_id] ?? null, $attemptNames[$event->exam_attempt_id] ?? null, $event->action,
                            $event->previous_status, $event->previous_value, $event->previous_portfolio_points, $event->new_status, $event->new_value, $event->new_portfolio_points,
                            $event->max_score, $event->justification, $event->reason, $event->operation_ulid !== null, $emails[$event->recorded_by] ?? null, $event->created_at->toDateTimeString(),
                        ])->all(),
                    ];
                }

                $state[$class->label] = $entry;
            }

            return $state;
        });
    }

    /** @return list<string> os valores em claro que ficam cifrados em repouso */
    private function sealedPlainValues(Organization $organization): array
    {
        $plain = [];

        foreach (['higher_education_improvements' => ['justification'], 'higher_education_score_events' => ['justification', 'reason'], 'student_identities' => ['display_name', 'school_number']] as $table => $columns) {
            foreach ($columns as $column) {
                foreach (DB::table($table)->where('organization_id', $organization->id)->whereNotNull($column)->pluck($column) as $raw) {
                    $this->assertStringStartsWith('eyJ', (string) $raw, "{$table}.{$column} tem de estar cifrado em repouso.");
                    $plain[] = Crypt::decryptString((string) $raw);
                }
            }
        }

        sort($plain);

        return $plain;
    }

    #[Test]
    public function the_complete_rehearsal_restores_every_functional_datum_identically_in_a_clean_account_of_the_same_teacher(): void
    {
        $this->sourceAccount();
        $before = $this->functional($this->heOrganization);
        $sealedBefore = $this->sealedPlainValues($this->heOrganization);

        // O que o ensaio cobre de facto.
        $this->assertCount(3, $before);
        $this->assertSame(['school', null, '', '2026/2027 Fictício'], $before['Turma Escolar Fictícia']['year']);
        $this->assertSame('instituicao ficticia', $before['Turma Fictícia']['year'][2]);
        $this->assertSame('instituicao ficticia b', $before['Turma B']['year'][2]);
        $actions = collect($before['Turma Fictícia']['history'])->pluck(4)->unique()->all();
        foreach (['recorded', 'corrected', 'marked_absent', 'absence_cancelled', 'improvement_recorded', 'improvement_corrected', HigherEducationScoreEvent::ACTION_IMPROVEMENT_BULK_ZERO, 'exam_recorded', 'exam_considered'] as $action) {
            $this->assertContains($action, $actions, "O ensaio tem de ter a ação «{$action}».");
        }
        $this->assertSame(2, collect($before['Turma Fictícia']['history'])->where(4, 'exam_considered')->count(), 'Duas decisões: uma desatualizada e uma em vigor.');
        // Números coincidentes entre regimes: o estudante da escola tem o «F01» do da unidade A e o da B.
        $this->assertSame(3, $this->inTenant($this->heOrganization, fn (): int => StudentIdentity::query()->get()->filter(fn (StudentIdentity $identity): bool => $identity->school_number === 'F01')->count()));
        $this->assertContains('F01', array_column($before['Turma B']['students'], 1));
        $this->assertContains($this->heTeacher->email, collect($before['Turma Fictícia']['history'])->pluck(15)->all());

        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);
        // A cópia escolar fica igual: o número do estudante só da escola NÃO viaja (só o do superior).
        $schoolStudent = collect($this->backupJson($file)['students'])->first(fn (array $row): bool => ! isset($row['school_number']) && $row['display_name'] === 'Estudante Fictício 1');
        $this->assertNotNull($schoolStudent);
        // Mesma docente, outra conta limpa: a autoria (por email) reconhece-se.
        $destination = Organization::factory()->withMember($this->heTeacher)->create(['owner_id' => $this->heTeacher->id, 'name' => 'Destino do ensaio']);
        $import = $this->uploadBackup($file, $this->heTeacher, $destination);
        $this->assertSame([], $import->canonical_snapshot['validation_issues'] ?? [], 'A cópia genuína não tem linhas recusadas.');
        $this->confirmImport($import, $this->heTeacher, $destination);

        $after = $this->functional($destination);
        $this->assertSame($before, $after, 'Os dados funcionais mudaram no restauro.');
        // O número do estudante só da escola não viaja (a cópia escolar fica igual): um «F01» a menos no destino.
        unset($sealedBefore[array_search('F01', $sealedBefore, true)]);
        $this->assertSame(array_values($sealedBefore), $this->sealedPlainValues($destination), 'Os valores cifrados do destino não decifram para os da origem.');

        // A escola ficou intacta, no ano da escola; o superior, nos seus anos.
        $this->assertSame(['school', 'higher', 'higher'], collect($after)->sortBy(fn (array $entry, string $label): string => $entry['year'][0] === 'school' ? "0{$label}" : "1{$label}")->map(fn (array $entry): string => $entry['year'][0])->values()->all());

        // Segunda restauração: nada de novo e nada reescrito.
        $again = $this->uploadBackup($file, $this->heTeacher, $destination);
        $this->assertFalse($this->planOf($again, $this->heTeacher, $destination)['can_confirm']);
        $this->assertSame($before, $this->functional($destination));
    }

    #[Test]
    public function controlled_refusals_name_the_row_and_the_reason_and_never_associate_silently_or_lose_history_quietly(): void
    {
        $this->sourceAccount();
        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);
        $json = $this->backupJson($file);
        $schoolYear = collect($json['academic_years'])->firstWhere('education_level', 'school');
        $classA = collect($json['classes'])->firstWhere('label', 'Turma Fictícia');
        $score = collect($json['higher_education_score_events'])->firstWhere('action', 'recorded');

        $cases = [
            'um ulid de ano ausente num ficheiro 56' => ['classes', function (array $json) use ($classA): array {
                foreach ($json['classes'] as $index => $class) {
                    if ($class['ulid'] === $classA['ulid']) {
                        $json['classes'][$index]['academic_year_ulid'] = (string) Str::ulid();
                    }
                }

                return $json;
            }, 'não existe, ou não corresponde'],
            'uma ação desconhecida' => ['higher_education_score_events', fn (array $json): array => $this->changeEvent($json, $score['ulid'], ['action' => 'reescrita']), 'reescrita'],
            'um evento que aponta para uma prova que não existe' => ['higher_education_score_events', fn (array $json): array => $this->changeEvent($json, $score['ulid'], ['component_ulid' => (string) Str::ulid()]), 'prova ou a tentativa'],
            'um evento de um estudante que não é da unidade' => ['higher_education_score_events', fn (array $json): array => $this->changeEvent($json, $score['ulid'], ['enrollment_ulid' => (string) Str::ulid()]), 'estudante'],
            'um evento repetido' => ['higher_education_score_events', function (array $json): array {
                $json['higher_education_score_events'][] = $json['higher_education_score_events'][0];

                return $json;
            }, 'repetida'],
        ];

        foreach ($cases as $name => [$domain, $mutate, $mention]) {
            [$actor, $destination] = $this->cleanDestination('Docente '.md5($name));
            $import = $this->uploadBackup($file, $actor, $destination, $mutate);
            $issue = collect($import->canonical_snapshot['validation_issues'] ?? [])->firstWhere('domain', $domain);
            $this->assertNotNull($issue, "Recusa em falta: {$name}.");
            $this->assertStringContainsString($mention, (string) $issue['reason'], "A razão não diz porquê: {$name}.");
            $this->assertNotNull($issue['ulid'], "A recusa não diz qual é a linha: {$name}.");
        }

        // Uma turma do superior num ano da ESCOLA (mesma designação, coerente no ficheiro): recusada, sem tocar no resto.
        [$actor, $destination] = $this->cleanDestination('Docente Turma Noutro Nível');
        $import = $this->uploadBackup($file, $actor, $destination, function (array $json) use ($classA, $schoolYear): array {
            foreach ($json['classes'] as $index => $class) {
                if ($class['ulid'] === $classA['ulid']) {
                    $json['classes'][$index]['academic_year'] = $schoolYear['label'];
                    $json['classes'][$index]['academic_year_ulid'] = $schoolYear['ulid'];
                }
            }

            return $json;
        });
        $plan = $this->planOf($import, $actor, $destination);
        $row = collect($plan['rows']['classes'])->firstWhere('ulid', $classA['ulid']);
        $this->assertSame('invalid', $row['classification']);
        $this->assertStringContainsString('Ensino Superior', (string) $row['reason']);
        // Nada do que pende dela (regime, notas, histórico) fica restaurável: tudo `invalid`, com razão.
        foreach (['higher_education_regimes', 'higher_education_component_scores', 'higher_education_score_events'] as $domain) {
            $dependent = collect($plan['rows'][$domain])->where('classification', 'invalid');
            $this->assertGreaterThan(0, $dependent->count(), "{$domain} devia ficar recusado.");
            $this->assertNotEmpty($dependent->first()['reason']);
        }
        $this->confirmImport($import, $actor, $destination);
        $this->assertSame(0, DB::table('higher_education_score_events')->where('organization_id', $destination->id)->where('class_id', DB::table('classes')->where('ulid', $classA['ulid'])->value('id') ?? 0)->count());
        $placed = $this->inTenant($destination, fn (): array => SchoolClass::query()->with('academicYear')->get()->mapWithKeys(fn (SchoolClass $class): array => [$class->label => $class->academicYear->education_level->value])->all());
        $this->assertArrayNotHasKey('Turma Fictícia', $placed, 'A turma do superior não pode ficar num ano da escola.');
        $this->assertSame('higher', $placed['Turma B']);
        $this->assertSame('school', $placed['Turma Escolar Fictícia']);

        // Um ficheiro ≤55 com a designação repetida (escola e superior): ambíguo, nada se associa por designação.
        [$actor, $other] = $this->cleanDestination('Docente Ambíguo');
        $import = $this->uploadBackup($file, $actor, $other, fn (array $json): array => $this->downgradeBackup($json, 55));
        $plan = $this->planOf($import, $actor, $other);
        $years = collect($plan['rows']['academic_years'])->where('classification', 'invalid');
        $this->assertGreaterThanOrEqual(3, $years->count());
        $this->assertStringContainsString('repete-se', (string) $years->first()['reason']);
        $this->assertSame(0, collect($plan['rows']['classes'])->where('classification', 'new')->count());
    }

    /**
     * @param  array<string, mixed>  $json
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function changeEvent(array $json, string $ulid, array $changes): array
    {
        foreach ($json['higher_education_score_events'] as $index => $event) {
            if ($event['ulid'] === $ulid) {
                $json['higher_education_score_events'][$index] = [...$event, ...$changes];
            }
        }

        return $json;
    }
}
