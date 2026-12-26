<?php

namespace Tests\Feature\HigherEducation;

use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\HigherEducationExamAttempt;
use App\Models\HigherEducationImprovement;
use App\Models\HigherEducationRegime;
use App\Models\HigherEducationScoreEvent;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Services\HigherEducation\HigherEducationUnitView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\Feature\HigherEducation\Concerns\RestoresHigherEducationBackups;
use Tests\TestCase;

/**
 * Esquema 56 (E5) — o histórico das classificações, a identidade do ano (nível, instituição, designação),
 * a revisão do regime e a cifra, numa ida e volta REAL (exportação e restauro como em produção), com
 * ficheiros 54, 55 e 56. Só dados fictícios.
 */
class HigherEducationBackup56Test extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;
    use RestoresHigherEducationBackups;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /**
     * Quatro estudantes pelo caminho da docente: notas, uma melhoria corrigida, o fecho coletivo a zero,
     * duas tentativas aprovadas com notas diferentes e, se pedido, a decisão sobre a que conta.
     */
    private function scenario(bool $withDecision): void
    {
        $this->higherUnit(4);
        $this->grade('12.00', '14.00', ['value' => '0.50', 'justification' => 'Justificação fictícia A.'], 0)->assertSessionHasNoErrors();
        $this->grade('12.00', '14.00', ['value' => '0.30', 'justification' => 'Justificação fictícia A corrigida.'], 0)->assertSessionHasNoErrors();
        $this->grade('12.00', '14.00', null, 1)->assertSessionHasNoErrors();
        $this->grade('6.00', '7.00', null, 2)->assertSessionHasNoErrors();
        $this->grade('10.00', null, null, 3, 'absent')->assertSessionHasNoErrors();
        $this->grade('11.00', '13.00', null, 3)->assertSessionHasNoErrors();

        $closing = $this->unitProps()['improvementClosing'];
        $this->assertNotEmpty($closing['pending'], 'sem melhorias por decidir: '.json_encode([$closing['counts'], $this->unitProps()['results']]));
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/melhorias/concluir", [
            'operation' => (string) Str::ulid(), 'pending' => $closing['pending'], 'fingerprint' => $closing['fingerprint'],
        ])->assertSessionHasNoErrors();
        $this->assertSame(count($closing['pending']), DB::table('higher_education_score_events')->where('action', HigherEducationScoreEvent::ACTION_IMPROVEMENT_BULK_ZERO)->count(), 'O fecho coletivo registou um zero por estudante pendente.');

        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames", ['enrollment' => $this->heEnrollments[2]->ulid, 'season' => 'normal', 'taken_on' => '2027-01-20', 'score' => '12.00', 'status' => 'recorded'])->assertSessionHasNoErrors();
        $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames", ['enrollment' => $this->heEnrollments[2]->ulid, 'season' => 'appeal', 'taken_on' => '2027-02-05', 'score' => '15.00', 'status' => 'recorded'])->assertSessionHasNoErrors();

        if ($withDecision) {
            $attempt = $this->inTenant($this->heOrganization, fn () => HigherEducationExamAttempt::query()->where('score', '15.00')->sole());
            $this->assertSame('teacher_decision', $this->resultFor(2)['exam_state']);
            $this->heAct()->post("/superior/unidades/{$this->heClass->ulid}/exames/decisao", [
                'enrollment' => $this->heEnrollments[2]->ulid, 'attempt' => $attempt->ulid, 'reason' => 'Motivo fictício da decisão.',
            ])->assertSessionHasNoErrors();
        }
    }

    /**
     * Tudo o que a unidade guarda e mostra, por ordem e por posição, nunca por id.
     *
     * @return array<string, mixed>
     */
    private function snapshot(Organization $organization): array
    {
        return $this->inTenant($organization, function (): array {
            $class = SchoolClass::query()->where('label', 'Turma Fictícia')->with('academicYear')->firstOrFail();
            $regime = HigherEducationRegime::query()->where('class_id', $class->id)->with('components')->firstOrFail();
            $positions = $regime->components->pluck('label', 'id');
            $numbers = Enrollment::query()->where('class_id', $class->id)->with('student.identity')->get()
                ->mapWithKeys(fn (Enrollment $enrollment): array => [$enrollment->id => $enrollment->student->identity?->display_name]);
            $attempts = HigherEducationExamAttempt::query()->where('class_id', $class->id)->get()
                ->mapWithKeys(fn (HigherEducationExamAttempt $attempt): array => [$attempt->id => "{$attempt->season}|{$attempt->taken_on?->toDateString()}"]);

            $strip = function (mixed $value) use (&$strip): mixed {
                if (! is_array($value)) {
                    return $value;
                }
                unset($value['ulid'], $value['enrollment'], $value['number'], $value['by'], $value['revision'], $value['attempt'], $value['considered_attempt']);

                return array_map($strip, $value);
            };
            $results = $strip(app(HigherEducationUnitView::class)->propsFor($class)['results']);
            usort($results, fn (array $left, array $right): int => strcmp((string) json_encode($left), (string) json_encode($right)));

            $events = HigherEducationScoreEvent::query()->where('class_id', $class->id)->orderBy('id')->get()->map(fn (HigherEducationScoreEvent $event): array => [
                $numbers->get($event->enrollment_id), $event->subject, $positions->get($event->component_id), $attempts->get($event->exam_attempt_id), $event->action,
                $event->previous_status, $event->previous_value, $event->previous_portfolio_points, $event->new_status, $event->new_value, $event->new_portfolio_points,
                $event->max_score, $event->justification, $event->reason, $event->created_at->toDateTimeString(),
            ])->all();

            return [
                'year' => [$class->academicYear->education_level->value, $class->academicYear->institution_name, $class->academicYear->institution_key, $class->academicYear->label],
                'revision' => $regime->revision,
                'improvements' => HigherEducationImprovement::query()->where('class_id', $class->id)->get()
                    ->map(fn (HigherEducationImprovement $improvement): array => [$numbers->get($improvement->enrollment_id), $improvement->value, $improvement->justification])->sortBy(0)->values()->all(),
                'attempts' => HigherEducationExamAttempt::query()->where('class_id', $class->id)->orderBy('id')->get()
                    ->map(fn (HigherEducationExamAttempt $attempt): array => [$numbers->get($attempt->enrollment_id), $attempt->season, $attempt->score, $attempt->status])->all(),
                'results' => $results,
                'events' => $events,
            ];
        });
    }

    #[Test]
    public function every_known_history_action_fits_the_action_column(): void
    {
        // A coluna tem 24 caracteres (migração 000400). Todas as ações conhecidas — incluindo `imported`, que o
        // restauro de cópias ≤55 escreve — têm de caber, em MySQL estrito sobretudo.
        foreach (HigherEducationScoreEvent::ACTIONS as $action) {
            $this->assertLessThanOrEqual(24, strlen($action), $action);
        }
        if (DB::getDriverName() === 'mysql') {
            $column = collect(Schema::getColumns('higher_education_score_events'))->firstWhere('name', 'action');
            $this->assertSame('varchar(24)', $column['type']);
        }
    }

    #[Test]
    public function the_export_is_schema_57_with_stable_year_references_the_key_the_history_and_the_revision_in_clear(): void
    {
        $this->scenario(true);
        $backup = $this->backupJson($this->backupUpload($this->heTeacher, $this->heOrganization));

        $this->assertSame(58, $backup['schema_version']);
        $this->assertContains('higher_education_score_events', $backup['capabilities']);
        $year = $backup['academic_years'][0];
        $this->assertSame('instituicao ficticia', $year['institution_key']);
        $this->assertSame($year['ulid'], $backup['classes'][0]['academic_year_ulid']);
        $this->assertSame($year['label'], $backup['classes'][0]['academic_year']);
        $this->assertGreaterThanOrEqual(1, $backup['higher_education_regimes'][0]['revision']);

        $events = collect($backup['higher_education_score_events']);
        $this->assertSame(DB::table('higher_education_score_events')->count(), $events->count());
        $this->assertContains('exam_decision', $events->pluck('subject')->all());
        $this->assertContains(HigherEducationScoreEvent::ACTION_IMPROVEMENT_BULK_ZERO, $events->pluck('action')->all());
        // Em claro no ficheiro (como as restantes colunas cifradas), cifrado na base de dados.
        $this->assertContains('Justificação fictícia A corrigida.', $events->pluck('justification')->all());
        $this->assertContains('Motivo fictício da decisão.', $events->pluck('reason')->all());
        $this->assertStringNotContainsString('eyJpdiI', (string) json_encode($backup['higher_education_improvements']));
        $this->assertSame('0.30', $events->firstWhere('action', 'improvement_corrected')['new_value']);
    }

    #[Test]
    public function a_56_round_trip_restores_values_results_history_and_decisions_identically_and_a_second_restore_adds_nothing(): void
    {
        $this->scenario(true);
        $before = $this->snapshot($this->heOrganization);
        $this->assertNotEmpty($before['events']);
        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);

        [$actor, $destination] = $this->cleanDestination('Docente Fictício Destino');
        $import = $this->uploadBackup($file, $actor, $destination);
        $this->confirmImport($import, $actor, $destination);

        $after = $this->snapshot($destination);
        $this->assertSame($before, $after);
        $this->assertSame(
            DB::table('higher_education_score_events')->where('organization_id', $this->heOrganization->id)->count(),
            DB::table('higher_education_score_events')->where('organization_id', $destination->id)->count(),
        );
        // A decisão restaurada continua a valer.
        $decision = collect($after['results'])->first(fn (array $result): bool => ($result['exam_decision']['in_force'] ?? false) === true);
        $this->assertNotNull($decision);
        // A justificação está cifrada na base de dados do destino.
        $raw = (string) DB::table('higher_education_improvements')->where('organization_id', $destination->id)->orderBy('id')->value('justification');
        $this->assertSame('Justificação fictícia A corrigida.', Crypt::decryptString($raw));

        // A mesma cópia outra vez: nada de novo, nada reescrito, nada duplicado.
        $eventsBefore = DB::table('higher_education_score_events')->where('organization_id', $destination->id)->count();
        $again = $this->uploadBackup($file, $actor, $destination);
        $plan = $this->planOf($again, $actor, $destination);
        $this->assertFalse($plan['can_confirm']);
        $this->assertSame(0, $plan['counts']['higher_education_score_events']['new']);
        $this->assertSame($eventsBefore, $plan['counts']['higher_education_score_events']['existing']);
        $this->assertSame($before, $this->snapshot($destination));
        $this->assertSame($eventsBefore, DB::table('higher_education_score_events')->where('organization_id', $destination->id)->count());
    }

    /**
     * Esquema 57 (Fase 1 dos registos): um ficheiro 56, como o que a produção do Ensino Superior
     * escreve hoje, restaura no código 57 exatamente como restaurava no 56 — valores, resultados,
     * histórico e decisões — e não ganha nada da Fase 1.
     */
    #[Test]
    public function a_56_file_from_the_higher_education_restores_identically_in_schema_57_code(): void
    {
        $this->scenario(true);
        $before = $this->snapshot($this->heOrganization);
        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);
        $this->assertSame(58, $this->backupJson($file)['schema_version']);

        [$actor, $destination] = $this->cleanDestination('Docente Fictício 56 em 57');
        $import = $this->uploadBackup($file, $actor, $destination, fn (array $json): array => $this->downgradeBackup($json, 56));
        $this->assertSame(56, $import->source_schema_version);
        $this->confirmImport($import, $actor, $destination);

        $this->assertSame($before, $this->snapshot($destination));
        $this->assertSame(
            DB::table('higher_education_score_events')->where('organization_id', $this->heOrganization->id)->count(),
            DB::table('higher_education_score_events')->where('organization_id', $destination->id)->count(),
        );
        $this->assertSame(0, DB::table('record_material_preferences')->where('organization_id', $destination->id)->count());
        $this->assertSame(0, DB::table('evidence_record_consequences')->where('organization_id', $destination->id)->count());
    }

    #[Test]
    public function a_third_organization_is_never_touched_and_a_restore_into_the_same_account_is_all_existing(): void
    {
        $this->scenario(true);
        [$bystander] = $this->cleanDestination('Docente Fictício Vizinho');
        $bystanderOrganization = $bystander->personalOrganization();
        $this->inTenant($bystanderOrganization, fn () => AcademicYear::factory()->recycle($bystanderOrganization)->create(['label' => '2026/2027']));
        $digest = fn (): string => md5((string) json_encode([
            DB::table('academic_years')->where('organization_id', $bystanderOrganization->id)->get(),
            DB::table('higher_education_score_events')->where('organization_id', $bystanderOrganization->id)->count(),
        ]));
        $bystanderBefore = $digest();
        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);

        [$actor, $destination] = $this->cleanDestination('Docente Fictício Destino');
        $this->confirmImport($this->uploadBackup($file, $actor, $destination), $actor, $destination);
        $this->assertSame($bystanderBefore, $digest());

        $sourceBefore = $this->snapshot($this->heOrganization);
        $plan = $this->planOf($this->uploadBackup($file, $this->heTeacher, $this->heOrganization), $this->heTeacher, $this->heOrganization);
        $this->assertFalse($plan['can_confirm']);
        $this->assertSame(0, $plan['counts']['higher_education_score_events']['new']);
        $this->assertSame($sourceBefore, $this->snapshot($this->heOrganization));
    }

    #[Test]
    public function a_55_file_restores_the_same_values_with_one_origin_line_per_cell_and_no_changed_value(): void
    {
        $this->scenario(false);
        $before = $this->snapshot($this->heOrganization);
        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);

        [$actor, $destination] = $this->cleanDestination('Docente Fictício Antigo 55');
        $import = $this->uploadBackup($file, $actor, $destination, fn (array $json): array => $this->downgradeBackup($json, 55));
        $this->assertSame(55, $import->source_schema_version);
        $this->confirmImport($import, $actor, $destination);

        $after = $this->snapshot($destination);
        // Valores, resultados e melhorias idênticos; o regime volta à revisão 1; a chave deriva do nome.
        $this->assertSame($before['results'], $after['results']);
        $this->assertSame($before['improvements'], $after['improvements']);
        $this->assertSame($before['attempts'], $after['attempts']);
        $this->assertSame(1, $after['revision']);
        $this->assertSame('instituicao ficticia', $after['year'][2]);

        // Uma linha «Importado de cópia (esquema 55)» por célula, e mais nenhuma.
        $cells = DB::table('higher_education_component_scores')->where('organization_id', $destination->id)->count()
            + DB::table('higher_education_improvements')->where('organization_id', $destination->id)->count()
            + DB::table('higher_education_exam_attempts')->where('organization_id', $destination->id)->count();
        $events = $this->inTenant($destination, fn () => HigherEducationScoreEvent::query()->orderBy('id')->get());
        $this->assertCount($cells, $events);
        $this->assertSame(['imported'], $events->pluck('action')->unique()->values()->all());
        $this->assertSame(['Importado de cópia (esquema 55)'], $events->pluck('reason')->unique()->values()->all());
        $this->assertNull($events->first(fn (HigherEducationScoreEvent $event): bool => $event->previous_value !== null || $event->previous_status !== null));

        // Cada linha diz exatamente o valor que a célula tem.
        $score = DB::table('higher_education_component_scores')->where('organization_id', $destination->id)->orderBy('id')->first();
        $line = $events->first(fn (HigherEducationScoreEvent $event): bool => $event->subject === 'score' && $event->component_id === $score->component_id && $event->enrollment_id === $score->enrollment_id);
        $this->assertEqualsWithDelta((float) $score->score, (float) $line->new_value, 0.001);

        // Segunda restauração: nada de novo (as linhas de origem não se repetem).
        $again = $this->uploadBackup($file, $actor, $destination, fn (array $json): array => $this->downgradeBackup($json, 55));
        $this->assertFalse($this->planOf($again, $actor, $destination)['can_confirm']);
        $this->assertSame($cells, DB::table('higher_education_score_events')->where('organization_id', $destination->id)->count());
    }

    #[Test]
    public function a_54_file_restores_the_year_as_school_without_the_module_and_without_history(): void
    {
        $this->scenario(false);
        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);

        [$actor, $destination] = $this->cleanDestination('Docente Fictício Antigo 54');
        $import = $this->uploadBackup($file, $actor, $destination, fn (array $json): array => $this->downgradeBackup($json, 54));
        $this->assertSame(54, $import->source_schema_version);
        $this->confirmImport($import, $actor, $destination);

        $year = $this->inTenant($destination, fn (): AcademicYear => AcademicYear::query()->sole());
        $this->assertSame([EducationLevel::School, null, ''], [$year->education_level, $year->institution_name, $year->institution_key]);
        $this->assertSame(0, DB::table('higher_education_score_events')->where('organization_id', $destination->id)->count());
    }

    #[Test]
    public function two_years_with_the_same_designation_never_get_mixed_up_in_a_round_trip_nor_in_a_55_style_restore(): void
    {
        $this->higherUnit(1);
        $teacher = $this->heTeacher;
        $organization = $this->heOrganization;
        $year = $this->heClass->academicYear;
        // O mesmo ano noutra instituição, e o da escola, na MESMA conta.
        $this->heAct()->post('/superior/anos', ['label' => $year->label, 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'institution_name' => 'Outra Instituição Fictícia'])->assertSessionHasNoErrors();
        $schoolYear = $this->inTenant($organization, fn () => AcademicYear::factory()->recycle($organization)->create(['label' => $year->label]));
        $other = $this->inTenant($organization, fn (): AcademicYear => AcademicYear::query()->forHigherEducation()->where('institution_name', 'Outra Instituição Fictícia')->sole());
        $this->heAct()->post('/superior/unidades', ['academic_year' => $other->ulid, 'name' => 'Segunda Unidade Fictícia', 'code' => 'UF02', 'label' => 'Turma Segunda'])->assertSessionHasNoErrors();
        $this->inTenant($organization, function () use ($organization, $teacher, $schoolYear): void {
            $class = SchoolClass::factory()->recycle($organization)->create(['academic_year_id' => $schoolYear->id, 'label' => 'Turma Escolar Fictícia']);
            $class->teachers()->attach($teacher->id, ['role' => 'owner']);
        });

        $file = $this->backupUpload($teacher, $organization);
        $backup = $this->backupJson($file);
        $this->assertCount(3, $backup['academic_years']);
        $this->assertCount(3, collect($backup['academic_years'])->where('label', $year->label));

        [$actor, $destination] = $this->cleanDestination('Docente Fictício Destino');
        $this->confirmImport($this->uploadBackup($file, $actor, $destination), $actor, $destination);

        $placement = fn (Organization $target): array => $this->inTenant($target, fn (): array => SchoolClass::query()->with('academicYear')->orderBy('label')->get()
            ->mapWithKeys(fn (SchoolClass $class): array => [$class->label => [$class->academicYear->education_level->value, $class->academicYear->institution_key, $class->academicYear->label]])->all());
        $this->assertSame($placement($organization), $placement($destination));
        $this->assertSame('instituicao ficticia', $placement($destination)['Turma Fictícia'][1]);
        $this->assertSame('outra instituicao ficticia', $placement($destination)['Turma Segunda'][1]);
        $this->assertSame(['school', '', $year->label], $placement($destination)['Turma Escolar Fictícia']);

        // Um destino que já tem o mesmo ano do superior de OUTRA instituição: um ficheiro 55 (só pela designação,
        // dentro do nível) com a turma escolar traz o seu ano escolar e nunca escolhe o do superior.
        [$legacyActor, $legacy] = $this->cleanDestination('Docente Fictício Com Superior');
        $this->inTenant($legacy, fn () => AcademicYear::query()->create([
            'label' => $year->label, 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'status' => 'draft', 'country_code' => 'PT',
            'education_level' => EducationLevel::Higher, 'institution_name' => 'Instituição Do Destino',
        ]));
        $schoolOnly = $this->downgradeBackup($backup, 55);
        $schoolOnly['academic_years'] = array_values(array_filter($schoolOnly['academic_years'], fn (array $row): bool => $row['education_level'] === 'school'));
        $schoolOnly['classes'] = array_values(array_filter($schoolOnly['classes'], fn (array $row): bool => $row['label'] === 'Turma Escolar Fictícia'));
        $keep = $schoolOnly['classes'][0]['ulid'];
        $schoolOnly['enrollments'] = array_values(array_filter($schoolOnly['enrollments'], fn (array $row): bool => $row['class_ulid'] === $keep));
        $schoolOnly['academic_periods'] = [];
        foreach (['higher_education_regimes', 'higher_education_components', 'higher_education_component_scores', 'higher_education_improvements', 'higher_education_exam_attempts'] as $collection) {
            $schoolOnly[$collection] = [];
        }
        $import = $this->uploadBackup($file, $legacyActor, $legacy, fn (array $json): array => $schoolOnly);
        $this->confirmImport($import, $legacyActor, $legacy);

        $this->assertSame(2, $this->inTenant($legacy, fn (): int => AcademicYear::query()->count()));
        $classYear = $this->inTenant($legacy, fn () => SchoolClass::query()->where('label', 'Turma Escolar Fictícia')->with('academicYear')->sole()->academicYear);
        $this->assertSame(EducationLevel::School, $classYear->education_level);
        $this->assertSame(1, $this->inTenant($legacy, fn (): int => AcademicYear::query()->forHigherEducation()->where('institution_name', 'Instituição Do Destino')->count()));
    }

    #[Test]
    public function an_adulterated_56_file_is_refused_row_by_row_with_fixed_sentences(): void
    {
        $this->scenario(true);
        $file = $this->backupUpload($this->heTeacher, $this->heOrganization);
        $json = $this->backupJson($file);
        $score = collect($json['higher_education_score_events'])->firstWhere('subject', 'score');

        $cases = [
            'academic_years' => ['a key that does not match the name', function (array $json): array {
                $json['academic_years'][0]['institution_key'] = 'outra';

                return $json;
            }],
            'classes' => ['a stable year reference that points at another designation', function (array $json): array {
                $json['classes'][0]['academic_year'] = 'Designação adulterada';

                return $json;
            }],
            'higher_education_score_events' => ['an action that does not exist', fn (array $json): array => $this->mutateEvent($json, $score['ulid'], ['action' => 'rewritten'])],
        ];

        foreach ($cases as $domain => [$name, $mutate]) {
            [$actor, $destination] = $this->cleanDestination('Docente Fictício '.md5($name));
            $issues = collect($this->uploadBackup($file, $actor, $destination, $mutate)->canonical_snapshot['validation_issues'] ?? []);
            $this->assertContains($domain, $issues->pluck('domain')->all(), "Refused: {$name}.");
            $this->assertStringNotContainsString('adulterada', (string) json_encode($issues->all()), $name);
        }

        $eventCases = [
            'three decimal places' => fn (array $json): array => $this->mutateEvent($json, $score['ulid'], ['new_value' => '9.495']),
            'a float' => fn (array $json): array => $this->mutateEvent($json, $score['ulid'], ['new_value' => 9.5]),
            'a test that is not of the unit' => fn (array $json): array => $this->mutateEvent($json, $score['ulid'], ['component_ulid' => (string) Str::ulid()]),
            'an enrolment that is not of the unit' => fn (array $json): array => $this->mutateEvent($json, $score['ulid'], ['enrollment_ulid' => (string) Str::ulid()]),
            'an unknown subject' => fn (array $json): array => $this->mutateEvent($json, $score['ulid'], ['subject' => 'other']),
            'an action of another subject' => fn (array $json): array => $this->mutateEvent($json, $score['ulid'], ['action' => 'exam_considered']),
            'a repeated line' => function (array $json): array {
                $json['higher_education_score_events'][] = $json['higher_education_score_events'][0];

                return $json;
            },
        ];

        foreach ($eventCases as $name => $mutate) {
            [$actor, $destination] = $this->cleanDestination('Docente Fictício '.md5($name));
            $issues = collect($this->uploadBackup($file, $actor, $destination, $mutate)->canonical_snapshot['validation_issues'] ?? []);
            $this->assertContains('higher_education_score_events', $issues->pluck('domain')->all(), "Refused: {$name}.");
        }

        // Uma linha recusada cai sozinha: o resto restaura-se.
        [$actor, $destination] = $this->cleanDestination('Docente Fictício Parcial');
        $import = $this->uploadBackup($file, $actor, $destination, fn (array $json): array => $this->mutateEvent($json, $score['ulid'], ['action' => 'rewritten']));
        $this->confirmImport($import, $actor, $destination);
        $this->assertSame(count($json['higher_education_score_events']) - 1, DB::table('higher_education_score_events')->where('organization_id', $destination->id)->count());
    }

    /**
     * @param  array<string, mixed>  $json
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function mutateEvent(array $json, string $ulid, array $changes): array
    {
        foreach ($json['higher_education_score_events'] as $index => $event) {
            if ($event['ulid'] === $ulid) {
                $json['higher_education_score_events'][$index] = [...$event, ...$changes];
            }
        }

        return $json;
    }
}
