<?php

namespace Tests\Feature\DataImports;

use App\Models\DataImport;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\LearningLink;
use App\Models\LibraryEntryAlias;
use App\Models\Organization;
use App\Models\ReportLibraryEntry;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Import\Backup\BackupSchemaCompatibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsCompleteBackupScenario;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * AS APRENDIZAGENS COM IDENTIDADE na cópia pessoal e no restauro (esquema 63): viajam as do exportador
 * (com as outras designações) e as associações das questões dos elementos que a cópia leva, também as
 * desassociadas. Voltam pela identidade, nunca pelo nome, e só para a mesma conta; um segundo restauro não
 * duplica nada; uma cópia 62 restaura como antes. Exportação e importação REAIS. SÓ DADOS FICTÍCIOS.
 */
class LearningPortabilityTest extends TestCase
{
    use BuildsCompleteBackupScenario;
    use RefreshDatabase;
    use SubscribesOrganizations;

    private User $teacher;

    private Organization $source;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->teacher = $this->scenarioTeacher();
        $this->source = $this->teacher->personalOrganization();
        $this->buildCompleteScenario($this->teacher);

        $this->inOrganization($this->source, function (): void {
            $subject = Subject::query()->where('name', 'Matemática')->firstOrFail();
            $theme = $this->entry('learning_content', 'Números racionais', $subject->id, '7');
            $fractions = $this->entry('learning_content', 'Frações equivalentes', $subject->id, '7', ['frações']);
            $fractions->forceFill(['parent_id' => $theme->id, 'body' => 'Reconhece e produz frações equivalentes.'])->save();
            $this->entry('learning_competence', 'Comunicação matemática', null, null, [], archived: true);
            // A mesma designação, noutra aprendizagem: nunca se juntam.
            $this->entry('learning_content', 'Frações equivalentes', null, '6');

            [$q1, $q2] = InstrumentItem::query()->orderBy('sequence')->get()->all();
            $this->link($q1, $fractions);
            $this->link($q1, $theme);
            $this->link($q2, $theme, removed: true);
        });
    }

    /**
     * @param  list<string>  $aliases
     */
    private function entry(string $kind, string $label, ?int $subjectId, ?string $grade, array $aliases = [], bool $archived = false, ?User $owner = null): ReportLibraryEntry
    {
        $owner ??= $this->teacher;
        $entry = new ReportLibraryEntry;
        $entry->forceFill([
            'organization_id' => $this->source->id, 'user_id' => $owner->id, 'created_by' => $owner->id, 'kind' => $kind,
            'label' => $label, 'subject_id' => $subjectId, 'grade_level' => $grade, 'active' => true, 'archived_at' => $archived ? now() : null,
        ])->save();

        foreach ($aliases as $alias) {
            (new LibraryEntryAlias)->forceFill(['organization_id' => $this->source->id, 'entry_id' => $entry->id, 'text' => $alias, 'created_by' => $owner->id])->save();
        }

        return $entry;
    }

    private function link(InstrumentItem $item, ReportLibraryEntry $entry, bool $removed = false): LearningLink
    {
        $link = new LearningLink;
        $link->forceFill([
            'organization_id' => $this->source->id, 'instrument_id' => $item->instrument_id, 'instrument_item_id' => $item->id,
            'entry_id' => $entry->id, 'entry_label_snapshot' => $entry->label, 'entry_revision' => $entry->revision ?? 1,
            'origin' => 'teacher', 'created_by' => $this->teacher->id,
            'removed_at' => $removed ? now() : null, 'removed_by' => $removed ? $this->teacher->id : null,
        ])->save();

        return $link;
    }

    private function restore(Organization $destination, User $actor, UploadedFile $file): DataImport
    {
        $import = $this->uploadBackup($file, $destination, $actor);
        $this->confirmRestore($import, $destination, $actor);

        return $import->fresh() ?? $import;
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutate
     */
    private function rewritten(UploadedFile $file, callable $mutate): UploadedFile
    {
        $json = $mutate($this->backupJson($file));
        $path = tempnam(sys_get_temp_dir(), 'lapis-learnings-');
        file_put_contents($path, (string) json_encode($json, JSON_UNESCAPED_UNICODE));

        return new UploadedFile($path, 'backup.json', 'application/json', null, true);
    }

    /**
     * What the teacher would see, without database identity.
     *
     * @return array{entries: list<array<string, mixed>>, links: list<array<string, mixed>>}
     */
    private function learningState(Organization $organization, User $owner): array
    {
        return $this->inOrganization($organization, fn (): array => [
            'entries' => ReportLibraryEntry::query()->where('user_id', $owner->id)->whereIn('kind', ['learning_content', 'learning_competence', 'learning_essential'])
                ->with(['subject', 'aliases'])->get()
                ->map(fn (ReportLibraryEntry $entry): array => [
                    $entry->kind, $entry->label, $entry->body, $entry->subject?->name, $entry->grade_level, $entry->archived_at !== null,
                    $entry->shared_at !== null, $entry->parent_id === null ? null : ReportLibraryEntry::query()->find($entry->parent_id)?->label,
                    $entry->revision, $entry->aliases->pluck('text')->sort()->values()->all(),
                ])->sortBy(fn (array $row): string => json_encode($row, JSON_UNESCAPED_UNICODE) ?: '')->values()->all(),
            'links' => LearningLink::query()->with(['item', 'entry'])->get()
                ->map(fn (LearningLink $link): array => [
                    $link->item?->code, $link->entry?->label, $link->entry?->grade_level, $link->entry_label_snapshot, $link->entry_revision,
                    $link->removed_at !== null, $link->removed_by !== null, $link->role, $link->share_percent, $link->origin,
                    Instrument::query()->find($link->instrument_id)?->title,
                ])->sortBy(fn (array $row): string => json_encode($row, JSON_UNESCAPED_UNICODE) ?: '')->values()->all(),
        ]);
    }

    #[Test]
    public function the_export_is_schema_63_and_carries_the_exporters_learnings_and_every_association(): void
    {
        $colleague = User::factory()->create();
        $this->inOrganization($this->source, fn () => $this->entry('learning_content', 'DA-COLEGA-NUNCA-VIAJA', null, null, owner: $colleague));

        $json = $this->backupJson($this->exportZip($this->teacher, $this->source));

        $this->assertSame(63, BackupSchemaCompatibility::CURRENT);
        $this->assertSame(63, $json['schema_version']);
        $this->assertContains('learning_entries', $json['capabilities']);
        $this->assertContains('learning_links', $json['capabilities']);
        $this->assertCount(4, $json['learning_entries']);
        $this->assertCount(3, $json['learning_links']);
        $this->assertStringNotContainsString('DA-COLEGA-NUNCA-VIAJA', (string) json_encode($json, JSON_UNESCAPED_UNICODE));

        $fractions = collect($json['learning_entries'])->first(fn (array $row): bool => $row['label'] === 'Frações equivalentes' && $row['grade_level'] === '7');
        $this->assertSame(['frações'], $fractions['aliases']);
        $this->assertNotNull($fractions['parent_ulid']);
        $this->assertNotNull($fractions['subject_ulid']);

        foreach ([...$json['learning_entries'], ...$json['learning_links']] as $row) {
            $this->assertArrayNotHasKey('id', $row);
            $this->assertArrayNotHasKey('organization_id', $row);
            $this->assertArrayNotHasKey('user_id', $row);
            $this->assertArrayNotHasKey('curriculum_source_id', $row);
        }

        $this->assertSame([false, false, true], collect($json['learning_links'])->map(fn (array $row): bool => $row['removed_at'] !== null)->sort()->values()->all());
    }

    #[Test]
    public function the_owner_recovers_the_library_and_the_associations_in_a_new_organization_and_a_second_restore_duplicates_nothing(): void
    {
        $expected = $this->learningState($this->source, $this->teacher);
        $file = $this->exportZip($this->teacher, $this->source);
        $destination = Organization::factory()->withMember($this->teacher)->create(['owner_id' => $this->teacher->id, 'name' => 'Destino']);

        $import = $this->restore($destination, $this->teacher, $file);

        $this->assertSame(4, $import->summary['learning_entries_created'] ?? null);
        $this->assertSame(3, $import->summary['learning_links_created'] ?? null);
        $this->assertSame($expected, $this->learningState($destination, $this->teacher));

        // As duas «Frações equivalentes» continuam duas, cada associação na sua.
        $this->assertSame(2, $this->inOrganization($destination, fn () => ReportLibraryEntry::query()->where('label', 'Frações equivalentes')->count()));

        $again = $this->restore($destination, $this->teacher, $file);
        $this->assertSame(0, $again->summary['learning_entries_created'] ?? null);
        $this->assertSame(0, $again->summary['learning_links_created'] ?? null);
        $this->assertSame($expected, $this->learningState($destination, $this->teacher));
    }

    #[Test]
    public function a_learning_written_by_hand_in_the_destination_with_the_same_name_is_never_joined(): void
    {
        $file = $this->exportZip($this->teacher, $this->source);
        $destination = Organization::factory()->withMember($this->teacher)->create(['owner_id' => $this->teacher->id, 'name' => 'Destino']);
        $this->inOrganization($destination, function () use ($destination): void {
            (new ReportLibraryEntry)->forceFill([
                'organization_id' => $destination->id, 'user_id' => $this->teacher->id, 'created_by' => $this->teacher->id,
                'kind' => 'learning_content', 'label' => 'Frações equivalentes', 'grade_level' => '6', 'active' => true,
            ])->save();
        });

        $import = $this->restore($destination, $this->teacher, $file);

        $this->assertSame(4, $import->summary['learning_entries_created'] ?? null);
        $this->assertSame(3, $this->inOrganization($destination, fn () => ReportLibraryEntry::query()->where('label', 'Frações equivalentes')->count()));
    }

    #[Test]
    public function an_association_is_not_restored_into_a_class_the_person_may_not_write(): void
    {
        $file = $this->exportZip($this->teacher, $this->source);
        // As associações perderam-se no destino e a turma foi arquivada entretanto.
        $this->inOrganization($this->source, function (): void {
            LearningLink::query()->delete();
            SchoolClass::query()->where('label', '7.º A')->update(['archived_at' => now()]);
        });

        $import = $this->uploadBackup($file, $this->source, $this->teacher);
        $plan = $this->inOrganization($this->source, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $this->source, $this->teacher, []));

        $this->assertNotContains('new', array_column($plan['rows']['learning_links'], 'classification'));
    }

    #[Test]
    public function restoring_into_the_same_organization_finds_everything_by_identity(): void
    {
        $expected = $this->learningState($this->source, $this->teacher);
        $file = $this->exportZip($this->teacher, $this->source);

        $import = $this->uploadBackup($file, $this->source, $this->teacher);
        $plan = $this->inOrganization($this->source, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $this->source, $this->teacher, []));

        $this->assertSame(['existing'], array_values(array_unique(array_column($plan['rows']['learning_entries'], 'classification'))));
        $this->assertSame(['existing'], array_values(array_unique(array_column($plan['rows']['learning_links'], 'classification'))));

        $this->confirmRestore($import, $this->source, $this->teacher);
        $this->assertSame($expected, $this->learningState($this->source, $this->teacher));
    }

    #[Test]
    public function another_account_never_receives_someone_elses_learnings(): void
    {
        $file = $this->exportZip($this->teacher, $this->source);
        $stranger = User::factory()->create(['email' => 'outra-conta@exemplo.test']);
        $destination = $stranger->personalOrganization();

        $import = $this->uploadBackup($file, $destination, $stranger);
        $plan = $this->inOrganization($destination, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $destination, $stranger, []));

        $this->assertSame(['invalid'], array_values(array_unique(array_column($plan['rows']['learning_entries'], 'classification'))));

        $this->confirmRestore($import, $destination, $stranger);

        $this->assertSame(0, ReportLibraryEntry::query()->withoutGlobalScopes()->where('organization_id', $destination->id)->whereIn('kind', ['learning_content', 'learning_competence', 'learning_essential'])->count());
        // Uma associação que chegue com o elemento fica só com a designação do dia em que foi feita.
        $this->assertSame(0, LearningLink::query()->withoutGlobalScopes()->where('organization_id', $destination->id)->whereNotNull('entry_id')->count());
    }

    #[Test]
    public function an_association_whose_question_cannot_be_restored_is_left_out_without_failing_the_restore(): void
    {
        $file = $this->rewritten($this->exportZip($this->teacher, $this->source), function (array $json): array {
            $json['learning_links'][0]['item_ulid'] = '01JQ00000000000000000000ZZ';

            return $json;
        });
        $destination = Organization::factory()->withMember($this->teacher)->create(['owner_id' => $this->teacher->id, 'name' => 'Destino']);

        $import = $this->restore($destination, $this->teacher, $file);

        $this->assertSame(4, $import->summary['learning_entries_created'] ?? null);
        $this->assertSame(2, $import->summary['learning_links_created'] ?? null);
    }

    #[Test]
    public function an_association_pointing_at_a_question_of_another_element_is_refused(): void
    {
        $file = $this->rewritten($this->exportZip($this->teacher, $this->source), function (array $json): array {
            $json['learning_links'][0]['instrument_ulid'] = $json['instruments'][0]['ulid'] === $json['learning_links'][0]['instrument_ulid']
                ? '01JQ00000000000000000000ZY'
                : $json['instruments'][0]['ulid'];

            return $json;
        });
        $destination = Organization::factory()->withMember($this->teacher)->create(['owner_id' => $this->teacher->id, 'name' => 'Destino']);

        $import = $this->restore($destination, $this->teacher, $file);

        $this->assertSame(2, $import->summary['learning_links_created'] ?? null);
    }

    #[Test]
    public function a_schema_62_file_without_learnings_restores_as_before(): void
    {
        $file = $this->rewritten($this->exportZip($this->teacher, $this->source), function (array $json): array {
            $json['schema_version'] = 62;
            unset($json['learning_entries'], $json['learning_links']);
            $json['capabilities'] = array_values(array_diff($json['capabilities'], ['learning_entries', 'learning_links']));

            return $json;
        });
        $destination = Organization::factory()->withMember($this->teacher)->create(['owner_id' => $this->teacher->id, 'name' => 'Destino']);

        $import = $this->restore($destination, $this->teacher, $file);

        $this->assertSame(62, $import->source_schema_version);
        $this->assertSame(['entries' => [], 'links' => []], $this->learningState($destination, $this->teacher));
        $this->assertSame($this->engineReading($this->source, '7.º A'), $this->engineReading($destination, '7.º A'));
    }
}
