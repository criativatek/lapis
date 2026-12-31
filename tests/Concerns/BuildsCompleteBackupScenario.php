<?php

namespace Tests\Concerns;

use App\Actions\DataExports\GenerateDataExport;
use App\Models\AcademicCalendarException;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\CalendarEvent;
use App\Models\ClassCharacterisation;
use App\Models\ClassificationScope;
use App\Models\DataImport;
use App\Models\Domain;
use App\Models\DomainAppreciationDecision;
use App\Models\Enrollment;
use App\Models\EnrollmentCharacterisation;
use App\Models\EnrollmentCharacterisationSourceMeasure;
use App\Models\ExternalSubjectResult;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\ItemDomainAllocation;
use App\Models\LessonSequence;
use App\Models\LessonSequenceItem;
use App\Models\Organization;
use App\Models\ProfileVersionPeriod;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentDistinction;
use App\Models\StudentIdentity;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\SubjectParticipation;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\BuildEvaluationSheet;
use App\Services\Assessment\BuildResultsProgression;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Um cenário escolar fictício com TODOS os domínios que a cópia pessoal leva — os de sempre e os do
 * esquema 62 (caracterizações, decisões por domínio, período sem frequência, resultado externo,
 * calendário, exceções do calendário, sequências de aulas, marca «são alunos diferentes», data de
 * nascimento) —, e os passos de exportar, restaurar e ler os resultados do motor.
 *
 * Também serviu para gerar as cópias de referência v60 e v61 em `tests/Fixtures/Backup/` com o
 * código dessas versões (as tabelas já existiam: só a cópia é que não as levava).
 *
 * Só dados fictícios.
 */
trait BuildsCompleteBackupScenario
{
    protected const string SCENARIO_TEACHER_EMAIL = 'professora.ficticia@exemplo.test';

    protected function scenarioTeacher(): User
    {
        return User::query()->where('email', self::SCENARIO_TEACHER_EMAIL)->first()
            ?? User::factory()->create(['name' => 'Professora Fictícia', 'email' => self::SCENARIO_TEACHER_EMAIL]);
    }

    protected function inOrganization(Organization $organization, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization, $callback);
    }

    /**
     * Três alunos, um elemento com dois itens (um por domínio), e:
     *  - Ana: caracterização completa (com uma medida de origem) e data de nascimento;
     *  - Bruno: decisão do professor no domínio «Conhecimento» (nível 5);
     *  - Carla: não frequenta a disciplina desde antes do elemento (PLNM) e tem um resultado externo.
     */
    protected function buildCompleteScenario(User $teacher): SchoolClass
    {
        $organization = $teacher->personalOrganization();

        return $this->inOrganization($organization, function () use ($teacher, $organization): SchoolClass {
            $year = AcademicYear::factory()->recycle($organization)->create(['label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31']);
            $period = AcademicPeriod::factory()->recycle($organization)->for($year)->create(['label' => '1.º Período', 'sequence' => 1, 'starts_on' => '2025-09-01', 'ends_on' => '2025-12-31']);
            $subject = Subject::factory()->recycle($organization)->create(['name' => 'Matemática']);
            $scale = Scale::where('name', 'Escala 1 a 5')->with('levels')->firstOrFail();
            $profile = AssessmentProfile::factory()->recycle($organization)->create(['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => 'Perfil de Matemática']);
            $version = AssessmentProfileVersion::factory()->recycle($organization)->create(['assessment_profile_id' => $profile->id, 'scale_id' => $scale->id, 'domain_weight_mode' => 'must_total_100']);
            $domains = collect([
                Domain::factory()->recycle($organization)->create(['subject_id' => $subject->id, 'name' => 'Conhecimento', 'code' => 'CON', 'sequence' => 1]),
                Domain::factory()->recycle($organization)->create(['subject_id' => $subject->id, 'name' => 'Raciocínio', 'code' => 'RAC', 'sequence' => 2]),
            ]);

            foreach ($domains as $index => $domain) {
                $version->domains()->create(['domain_id' => $domain->id, 'weight_percent' => 50, 'sequence' => $index + 1]);
            }

            $version->periods()->create(['academic_period_id' => $period->id, 'contributes_to_accumulated' => true]);
            $version = app(ActivateProfileVersion::class)->activate($version->refresh(), $teacher);

            $class = SchoolClass::factory()->recycle($organization)->create(['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '7.º A', 'assessment_profile_version_id' => $version->id]);
            $class->teachers()->attach($teacher, ['role' => 'owner']);

            $enrollments = collect(['Ana Fictícia', 'Bruno Fictício', 'Carla Fictícia'])->values()->map(function (string $name, int $index) use ($organization, $class): Enrollment {
                $student = Student::factory()->recycle($organization)->create();
                StudentIdentity::create(['student_id' => $student->id, 'organization_id' => $organization->id, 'display_name' => $name, 'birth_date' => $index === 0 ? '2013-03-14' : null]);

                return Enrollment::factory()->recycle($organization)->create(['class_id' => $class->id, 'student_id' => $student->id, 'class_number' => $index + 1, 'enrolled_on' => '2025-09-01']);
            });

            $instrument = Instrument::factory()->recycle($organization)->create([
                'class_id' => $class->id, 'academic_period_id' => $period->id, 'title' => 'Ficha de avaliação', 'applied_on' => '2025-10-15',
                'status' => 'completed', 'counts_toward_classification' => true, 'total_points' => 20,
            ]);
            $items = collect([
                InstrumentItem::factory()->recycle($organization)->create(['instrument_id' => $instrument->id, 'code' => 'Q1', 'sequence' => 1, 'points_possible' => 10]),
                InstrumentItem::factory()->recycle($organization)->create(['instrument_id' => $instrument->id, 'code' => 'Q2', 'sequence' => 2, 'points_possible' => 10]),
            ]);

            foreach ($items as $index => $item) {
                ItemDomainAllocation::create(['instrument_item_id' => $item->id, 'domain_id' => $domains[$index]->id, 'allocation_percent' => 100]);
            }

            foreach ([[8, 6], [5, 9], [3, 4]] as $studentIndex => $points) {
                foreach ($items as $itemIndex => $item) {
                    StudentItemScore::create([
                        'instrument_id' => $instrument->id, 'instrument_item_id' => $item->id, 'enrollment_id' => $enrollments[$studentIndex]->id,
                        'result_state' => ResultState::Assessed, 'points_earned' => $points[$itemIndex], 'assessed_at' => '2025-10-20 12:00:00', 'assessed_by' => $teacher->id,
                    ]);
                }
            }

            [$ana, $bruno, $carla] = [$enrollments[0], $enrollments[1], $enrollments[2]];

            // Ana — caracterização completa, com uma medida de origem.
            $characterisation = (new EnrollmentCharacterisation)->forceFill([
                'organization_id' => $organization->id, 'enrollment_id' => $ana->id,
                'summary' => 'Aluna atenta, gosta de desafios.', 'strengths' => 'Cálculo mental; persistência.', 'interests' => 'Xadrez e música.',
                'needs' => 'Mais tempo nas fichas longas.', 'barriers' => 'Ansiedade em testes.', 'participation' => 'Participa quando solicitada.',
                'updated_by' => $teacher->id, 'last_updated_at' => '2025-10-02 09:30:00',
            ]);
            $characterisation->save();
            (new EnrollmentCharacterisationSourceMeasure)->forceFill([
                'organization_id' => $organization->id, 'enrollment_characterisation_id' => $characterisation->id,
                'support_measure_level' => 'universal', 'support_measure_code' => 'pedagogical_differentiation',
                'raw_token' => 'DP', 'unresolved_annotations' => null, 'confirmed_by' => $teacher->id, 'confirmed_at' => '2025-10-02 09:31:00',
            ])->save();

            (new ClassCharacterisation)->forceFill([
                'organization_id' => $organization->id, 'class_id' => $class->id,
                'summary' => 'Turma participativa, com ritmos de trabalho diferentes.', 'updated_by' => $teacher->id, 'last_updated_at' => '2025-09-20 18:00:00',
            ])->save();

            // Bruno — o professor decide «Conhecimento» em 5 (a proposta seria outra).
            (new DomainAppreciationDecision)->forceFill([
                'organization_id' => $organization->id, 'enrollment_id' => $bruno->id, 'academic_period_id' => $period->id,
                'scope' => ClassificationScope::Period->value, 'domain_id' => $domains[0]->id,
                'scale_level_id' => $scale->levels->firstWhere('code', '5')->id, 'decided_by' => $teacher->id,
            ])->save();

            // Carla — não frequenta Matemática desde 01/10 (PLNM): o elemento de 15/10 não lhe conta.
            (new SubjectParticipation)->forceFill([
                'organization_id' => $organization->id, 'enrollment_id' => $carla->id, 'state' => 'not_attending', 'reason' => 'alternative_subject',
                'reason_detail' => 'PLNM', 'note' => 'Frequenta PLNM no mesmo horário.', 'effective_from' => '2025-10-01', 'effective_until' => null,
            ])->save();
            (new ExternalSubjectResult)->forceFill([
                'organization_id' => $organization->id, 'enrollment_id' => $carla->id,
                'period_id' => ProfileVersionPeriod::query()->where('assessment_profile_version_id', $version->id)->where('academic_period_id', $period->id)->value('id'),
                'origin' => 'PLNM', 'scale_level_id' => null, 'level_code' => 'B1', 'numeric_value' => '3.500', 'recorded_on' => '2025-12-15', 'note' => 'Informação da docente de PLNM.',
            ])->save();

            $event = (new CalendarEvent)->forceFill([
                'organization_id' => $organization->id, 'user_id' => $teacher->id, 'type' => 'field_trip', 'title' => 'Visita ao museu de ciência',
                'starts_on' => '2025-11-12', 'ends_on' => '2025-11-12', 'starts_at' => '09:00', 'ends_at' => '16:30', 'description' => 'Levar autorização assinada.',
            ]);
            $event->save();
            $event->schoolClasses()->sync([$class->id]);

            (new AcademicCalendarException)->forceFill([
                'organization_id' => $organization->id, 'academic_year_id' => $year->id, 'type' => 'holiday', 'title' => 'Imaculada Conceição',
                'starts_on' => '2025-12-08', 'ends_on' => '2025-12-08', 'note' => null, 'source' => 'manual',
            ])->save();
            (new AcademicCalendarException)->forceFill([
                'organization_id' => $organization->id, 'academic_year_id' => $year->id, 'type' => 'school_break', 'title' => 'Interrupção do Natal',
                'starts_on' => '2025-12-20', 'ends_on' => '2026-01-04', 'note' => 'Calendário escolar.', 'source' => 'manual',
            ])->save();

            $sequence = (new LessonSequence)->forceFill([
                'organization_id' => $organization->id, 'user_id' => $teacher->id, 'subject_id' => $subject->id, 'academic_year_id' => $year->id,
                'grade_level' => '7', 'name' => 'Números racionais',
            ]);
            $sequence->save();

            foreach ([['Frações equivalentes.', 'Rever o 6.º ano.'], ['Operações com frações.', null]] as $index => [$summary, $notes]) {
                (new LessonSequenceItem)->forceFill([
                    'organization_id' => $organization->id, 'lesson_sequence_id' => $sequence->id, 'position' => $index + 1,
                    'summary' => $summary, 'private_notes' => $notes, 'resources' => 'Manual, p. '.(40 + $index), 'homework' => null,
                ])->save();
            }

            [$low, $high] = StudentDistinction::orderedPair((int) $ana->student_id, (int) $bruno->student_id);
            (new StudentDistinction)->forceFill(['organization_id' => $organization->id, 'student_low_id' => $low, 'student_high_id' => $high, 'created_by' => $teacher->id])->save();

            return $class->fresh();
        });
    }

    /**
     * The ZIP an export writes, as an upload (the action itself, no HTTP: the result is the same file).
     */
    protected function exportZip(User $teacher, Organization $organization): UploadedFile
    {
        $export = $this->inOrganization($organization, fn () => app(GenerateDataExport::class)->generate($organization, $teacher));

        return new UploadedFile(Storage::disk('local')->path((string) $export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    /**
     * @return array<string, mixed>
     */
    protected function backupJson(UploadedFile $zip): array
    {
        $archive = new \ZipArchive;
        $archive->open($zip->getPathname());
        $json = json_decode((string) $archive->getFromName('backup-lapis.json'), true);
        $archive->close();

        return is_array($json) ? $json : [];
    }

    protected function uploadBackup(UploadedFile $file, Organization $destination, User $user): DataImport
    {
        if (! app(Entitlements::class)->allowsFor($destination, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($destination, 'pro');
        }

        $response = $this->actingAs($user)->withSession(['organization_id' => $destination->id])->post('/data-imports', ['file' => $file]);
        if (getenv('DEBUG_UPLOAD')) {
            fwrite(STDERR, $response->status().' '.$response->headers->get('Location').' '.json_encode(session()->all()).' '.json_encode(DataImport::withoutGlobalScope('organization')->get(['id', 'organization_id', 'status'])).PHP_EOL);
        }
        $response->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->latest('id')->firstOrFail();
    }

    protected function confirmRestore(DataImport $import, Organization $destination, User $user): void
    {
        $this->actingAs($user)->withSession(['organization_id' => $destination->id])
            ->post("/data-imports/{$import->ulid}/confirm")->assertRedirect()->assertSessionHasNoErrors();
    }

    /**
     * What the engine says about the class — the progression and the period's Pauta (with the decisions per
     * domain and who is in the cohort) — without database identity.
     *
     * @return array<string, mixed>
     */
    protected function engineReading(Organization $organization, string $classLabel): array
    {
        return $this->inOrganization($organization, function () use ($classLabel): array {
            $class = SchoolClass::query()->where('label', $classLabel)->firstOrFail();
            $period = AcademicPeriod::query()->where('academic_year_id', $class->academic_year_id)->orderBy('sequence')->firstOrFail();
            $sheet = app(BuildEvaluationSheet::class)->for($class, $period, ClassificationScope::Period, withProposalBasis: false);
            $progression = app(BuildResultsProgression::class)->for($class);

            return $this->withoutIdentity(['progression' => $this->sortedByName($progression), 'sheet' => $this->sortedByName($sheet)]);
        });
    }

    /**
     * The rows of the domains the file carries, by table, for one organization — without database identity
     * (ids, ulids and timestamps of creation): what a teacher would see, not where it is stored.
     *
     * @return array<string, mixed>
     */
    protected function tenantState(Organization $organization): array
    {
        return $this->inOrganization($organization, function () use ($organization): array {
            $enrollmentName = fn (int $enrollmentId): string => (string) Enrollment::query()->with('student.identity')->find($enrollmentId)?->student?->identity?->display_name;

            return [
                'counts' => collect(self::scenarioTables())->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->where('organization_id', $organization->id)->count()])->all(),
                'students' => StudentIdentity::query()->get()->map(fn (StudentIdentity $identity): array => [$identity->display_name, $identity->birth_date?->toDateString()])->sortBy(0)->values()->all(),
                'enrollment_characterisations' => EnrollmentCharacterisation::query()->with('sourceMeasures')->get()->map(fn (EnrollmentCharacterisation $row): array => [
                    $enrollmentName((int) $row->enrollment_id), $row->summary, $row->strengths, $row->interests, $row->needs, $row->barriers, $row->participation,
                    $row->last_updated_at?->toDateTimeString(), $row->sourceMeasures->map(fn ($measure): array => [$measure->support_measure_level?->value, $measure->support_measure_code?->value, $measure->raw_token])->all(),
                ])->sortBy(0)->values()->all(),
                'class_characterisations' => ClassCharacterisation::query()->get()->map(fn (ClassCharacterisation $row): array => [$row->summary, $row->last_updated_at?->toDateTimeString()])->all(),
                'domain_appreciation_decisions' => DomainAppreciationDecision::query()->with(['domain', 'scaleLevel'])->get()->map(fn (DomainAppreciationDecision $row): array => [$enrollmentName((int) $row->enrollment_id), $row->scope->value, $row->domain?->name, $row->scaleLevel?->code])->all(),
                'subject_participations' => SubjectParticipation::query()->get()->map(fn (SubjectParticipation $row): array => [$enrollmentName((int) $row->enrollment_id), $row->state->value, $row->reason->value, $row->reason_detail, $row->note, $row->effective_from->toDateString(), $row->effective_until?->toDateString()])->all(),
                'external_subject_results' => ExternalSubjectResult::query()->get()->map(fn (ExternalSubjectResult $row): array => [$enrollmentName((int) $row->enrollment_id), $row->period_id !== null, $row->origin, $row->level_code, (string) $row->numeric_value, $row->recorded_on->toDateString(), $row->note])->all(),
                'calendar_events' => CalendarEvent::query()->with('schoolClasses')->get()->map(fn (CalendarEvent $row): array => [$row->type->value, $row->title, $row->starts_on->toDateString(), $row->ends_on->toDateString(), substr((string) $row->starts_at, 0, 5), substr((string) $row->ends_at, 0, 5), $row->description, $row->schoolClasses->pluck('label')->all()])->all(),
                'academic_calendar_exceptions' => AcademicCalendarException::query()->orderBy('starts_on')->get()->map(fn (AcademicCalendarException $row): array => [$row->type->value, $row->title, $row->starts_on->toDateString(), $row->ends_on->toDateString(), $row->note, $row->source->value])->all(),
                'lesson_sequences' => LessonSequence::query()->with('items')->get()->map(fn (LessonSequence $row): array => [$row->name, $row->grade_level, $row->items->map(fn (LessonSequenceItem $item): array => [$item->position, $item->summary, $item->private_notes, $item->resources, $item->homework])->all()])->all(),
                'student_distinctions' => StudentDistinction::query()->count(),
            ];
        });
    }

    /**
     * @return list<string>
     */
    protected static function scenarioTables(): array
    {
        return [
            'academic_years', 'academic_periods', 'subjects', 'domains', 'assessment_profiles', 'assessment_profile_versions',
            'classes', 'students', 'student_identities', 'enrollments', 'instruments', 'instrument_items', 'student_item_scores',
            'enrollment_characterisations', 'enrollment_characterisation_source_measures', 'class_characterisations',
            'domain_appreciation_decisions', 'subject_participations', 'external_subject_results',
            'calendar_events', 'academic_calendar_exceptions', 'lesson_sequences', 'lesson_sequence_items', 'student_distinctions',
        ];
    }

    /**
     * @param  array<string, mixed>  $reading
     * @return array<string, mixed>
     */
    private function sortedByName(array $reading): array
    {
        if (isset($reading['students']) && is_array($reading['students'])) {
            usort($reading['students'], fn (array $left, array $right): int => (string) ($left['name'] ?? $left['display_name'] ?? '') <=> (string) ($right['name'] ?? $right['display_name'] ?? ''));
        }

        return $reading;
    }

    private function withoutIdentity(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $normalized = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && ($key === 'ulid' || $key === 'id' || str_ends_with($key, '_id') || str_ends_with($key, '_ulid') || str_ends_with($key, '_ids') || $key === 'enrollment')) {
                continue;
            }

            $normalized[$key] = $this->withoutIdentity($item);
        }

        return $normalized;
    }
}
