<?php

namespace Tests\Feature\AcademicYears;

use App\Actions\ConfigSharing\PrepareYearClasses;
use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\LessonSequence;
use App\Models\LessonSummary;
use App\Models\ProfileVersionStatus;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\Feature\Audit\Concerns\ReadsAuditTrail;
use Tests\TestCase;

/**
 * «Preparar o ano letivo»: os blocos das sequências de aulas e das turmas em
 * preparação (9.4, 9.9). Cada bloco é facultativo, pessoal ou com a sua própria
 * permissão; nada de alunos nem de dados pedagógicos viaja.
 */
class PrepareYearSequencesAndClassesTest extends TestCase
{
    use ReadsAuditTrail, RefreshDatabase, SubscribesOrganizations;

    private User $teacher;

    private AcademicYear $target;

    private SchoolClass $sourceClass;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        // O relógio ANTES de qualquer dado.
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        // As sequências são do módulo das aulas (Pro).
        $this->subscribeOrganizationTo($this->teacher->personalOrganization(), 'pro');

        $this->target = $this->inTenant(fn (): AcademicYear => AcademicYear::factory()
            ->recycle($this->teacher->personalOrganization())
            ->create(['label' => '2027/2028', 'starts_on' => '2027-09-01', 'ends_on' => '2028-08-31']));

        $this->sourceClass = $this->inTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function inTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    private function asTeacher(): static
    {
        return $this->actingAs($this->teacher)->withSession(['organization_id' => $this->teacher->personalOrganization()->id]);
    }

    private function url(): string
    {
        return "/academic-years/{$this->target->ulid}/prepare";
    }

    private function sequence(string $name = 'Domínio 1', ?User $author = null, ?AcademicYear $year = null): LessonSequence
    {
        return $this->inTenant(function () use ($name, $author, $year): LessonSequence {
            $sequence = LessonSequence::create([
                'user_id' => ($author ?? $this->teacher)->id,
                'subject_id' => $this->sourceClass->subject_id,
                'academic_year_id' => ($year ?? $this->sourceClass->academicYear)->id,
                'grade_level' => '7.º',
                'name' => $name,
            ]);
            $sequence->items()->create(['position' => 1, 'summary' => 'Apresentação', 'private_notes' => 'Nota minha', 'resources' => 'Manual p. 10', 'homework' => 'Ficha 1']);
            $sequence->items()->create(['position' => 2, 'summary' => 'Consolidação']);

            return $sequence;
        });
    }

    /** @return array<string, int> */
    private function pedagogicalCounts(): array
    {
        return collect([
            'students', 'enrollments', 'student_item_scores', 'classifications', 'instruments', 'assessment_moments',
            'interventions', 'student_records', 'lessons', 'lesson_summaries',
        ])->filter(fn (string $table): bool => DB::getSchemaBuilder()->hasTable($table))
            ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])
            ->all();
    }

    #[Test]
    public function the_next_grade_level_is_suggested_only_for_a_numeric_one(): void
    {
        $this->assertSame('8.º', PrepareYearClasses::suggestGradeLevel('7.º'));
        $this->assertSame('8.º', PrepareYearClasses::suggestGradeLevel('7'));
        $this->assertSame('12.º', PrepareYearClasses::suggestGradeLevel('11.º'));
        $this->assertNull(PrepareYearClasses::suggestGradeLevel('12.º'));
        $this->assertNull(PrepareYearClasses::suggestGradeLevel('Pré-escolar'));
        $this->assertNull(PrepareYearClasses::suggestGradeLevel('EFA'));
        $this->assertNull(PrepareYearClasses::suggestGradeLevel(''));
        $this->assertNull(PrepareYearClasses::suggestGradeLevel(null));
    }

    #[Test]
    public function the_page_offers_each_block_with_its_candidates(): void
    {
        $sequence = $this->sequence();

        $this->asTeacher()->get($this->url())->assertOk()->assertInertia(
            fn (Assert $page) => $page
                ->where('can.profiles', true)->where('can.sequences', true)->where('can.classes', true)
                ->where('sequenceGroups.0.sequences.0.ulid', $sequence->ulid)
                ->where('sequenceGroups.0.sequences.0.items_count', 2)
                ->where('sequenceGroups.0.sequences.0.exists', false)
                ->where('classGroups.0.classes.0.ulid', $this->sourceClass->ulid)
                ->where('classGroups.0.classes.0.suggested_grade_level', '8.º')
                ->where('classGroups.0.classes.0.exists', false),
        );
    }

    #[Test]
    public function copying_a_sequence_preserves_the_original_and_carries_only_the_reusable_model(): void
    {
        $original = $this->sequence();
        $before = $this->pedagogicalCounts();

        $this->asTeacher()->post($this->url(), ['sequences' => [$original->ulid]])
            ->assertRedirect(route('lessons.sequences.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame($before, $this->pedagogicalCounts());

        $this->inTenant(function () use ($original): void {
            $this->assertSame(2, LessonSequence::count());

            $original->refresh();
            $this->assertSame($this->sourceClass->academic_year_id, $original->academic_year_id);
            $this->assertSame(2, $original->items()->count());

            $copy = LessonSequence::where('academic_year_id', $this->target->id)->firstOrFail();
            $this->assertNotSame($original->id, $copy->id);
            $this->assertSame($this->teacher->id, $copy->user_id);
            $this->assertSame('Domínio 1', $copy->name);
            $this->assertSame($original->subject_id, $copy->subject_id);
            $this->assertSame('7.º', $copy->grade_level);
            $this->assertSame(
                [['Apresentação', 'Nota minha', 'Manual p. 10', 'Ficha 1'], ['Consolidação', null, null, null]],
                $copy->items->map(fn ($item): array => [$item->summary, $item->private_notes, $item->resources, $item->homework])->all(),
            );
            // Nenhum sumário aponta para a cópia: sem aulas, sem estado de aplicação.
            $this->assertSame(0, LessonSummary::where('lesson_sequence_id', $copy->id)->count());
        });

        $event = $this->auditEvent('lesson_sequence.copied_to_year');
        $this->assertSame($this->teacher->id, $event->causer_id);
        $this->assertSame('2027/2028', $event->properties['target_academic_year']);
        $this->assertStringNotContainsString('Apresentação', json_encode($event->properties, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function a_sequence_with_the_same_identity_in_the_target_year_is_refused_and_flagged(): void
    {
        $original = $this->sequence();
        $this->asTeacher()->post($this->url(), ['sequences' => [$original->ulid]]);

        $this->asTeacher()->get($this->url())->assertInertia(
            fn (Assert $page) => $page->where('sequenceGroups.0.sequences.0.exists', true),
        );

        $this->asTeacher()->post($this->url(), ['sequences' => [$original->ulid]])->assertSessionHasErrors('sequences');

        $this->assertSame(2, $this->inTenant(fn () => LessonSequence::count()));
    }

    #[Test]
    public function only_the_authors_own_sequences_can_be_copied(): void
    {
        $colleague = User::factory()->create();
        $this->teacher->personalOrganization()->members()->attach($colleague, ['joined_at' => now()]);
        $theirs = $this->sequence('Da colega', $colleague);

        $this->asTeacher()->post($this->url(), ['sequences' => [$theirs->ulid]])->assertNotFound();
        $this->asTeacher()->get($this->url())->assertInertia(fn (Assert $page) => $page->where('sequenceGroups', []));

        // Uma sequência que já é do ano de destino não é candidata.
        $inTarget = $this->sequence('Já do destino', null, $this->target);
        $this->asTeacher()->post($this->url(), ['sequences' => [$inTarget->ulid]])->assertNotFound();
    }

    #[Test]
    public function a_class_is_created_in_preparation_from_another_years_class_without_any_student_data(): void
    {
        $before = $this->pedagogicalCounts();
        $this->assertGreaterThan(0, $before['enrollments']);

        $this->asTeacher()->post($this->url(), ['classes' => [
            ['source' => $this->sourceClass->ulid, 'label' => '8.º A', 'grade_level' => '8.º'],
        ]])->assertRedirect(route('classes.index'))->assertSessionHasNoErrors();

        $this->assertSame($before, $this->pedagogicalCounts());

        $this->inTenant(function (): void {
            $class = SchoolClass::where('academic_year_id', $this->target->id)->firstOrFail();
            $this->assertSame('preparation', $class->status->value);
            $this->assertSame('8.º A', $class->label);
            $this->assertSame('8.º', $class->grade_level);
            $this->assertSame($this->sourceClass->subject_id, $class->subject_id);
            $this->assertNull($class->assessment_profile_version_id);
            $this->assertSame(0, $class->enrollments()->count());
            $this->assertSame([$this->teacher->id], $class->teachers()->pluck('users.id')->all());
            $this->assertSame('owner', $class->teachers()->first()->pivot->role);

            // A origem ficou como estava.
            $this->sourceClass->refresh();
            $this->assertSame('7.º', $this->sourceClass->grade_level);
        });

        $event = $this->auditEvent('class.created');
        $this->assertTrue($event->properties['prepared_year']);
    }

    #[Test]
    public function a_class_with_a_label_already_in_the_target_year_or_chosen_twice_refuses_the_whole_set(): void
    {
        $this->asTeacher()->post($this->url(), ['classes' => [['source' => $this->sourceClass->ulid, 'label' => '8.º A', 'grade_level' => '8.º']]]);

        $this->asTeacher()->get($this->url())->assertInertia(fn (Assert $page) => $page->where('classGroups.0.classes.0.exists', false));

        // Repetir a identidade (ano, disciplina, designação) recusa.
        $this->asTeacher()->post($this->url(), ['classes' => [['source' => $this->sourceClass->ulid, 'label' => '8.º A']]])
            ->assertSessionHasErrors('classes');

        // Duas escolhas iguais no mesmo pedido também.
        $this->asTeacher()->post($this->url(), ['classes' => [
            ['source' => $this->sourceClass->ulid, 'label' => '8.º B'],
            ['source' => $this->sourceClass->ulid, 'label' => '8.º B'],
        ]])->assertSessionHasErrors('classes');

        $this->assertSame(1, $this->inTenant(fn () => SchoolClass::where('academic_year_id', $this->target->id)->count()));
    }

    #[Test]
    public function a_class_with_the_same_label_already_there_is_flagged_on_the_page(): void
    {
        $this->inTenant(fn () => SchoolClass::factory()->recycle($this->teacher->personalOrganization())->create([
            'academic_year_id' => $this->target->id, 'subject_id' => $this->sourceClass->subject_id, 'label' => '7.º A',
        ]));

        $this->asTeacher()->get($this->url())->assertInertia(fn (Assert $page) => $page->where('classGroups.0.classes.0.exists', true));
    }

    #[Test]
    public function the_confirmation_is_atomic_across_blocks(): void
    {
        $sequence = $this->sequence();
        $profile = $this->inTenant(fn () => AssessmentProfile::where('name', 'Português – 7.º Ano')->firstOrFail());
        $counts = fn (): array => $this->inTenant(fn (): array => [
            AssessmentProfile::where('academic_year_id', $this->target->id)->count(),
            LessonSequence::where('academic_year_id', $this->target->id)->count(),
            SchoolClass::where('academic_year_id', $this->target->id)->count(),
        ]);

        // A turma repetida deita abaixo o perfil e a sequência que a precedem.
        $this->asTeacher()->post($this->url(), [
            'profiles' => [$profile->ulid],
            'sequences' => [$sequence->ulid],
            'classes' => [
                ['source' => $this->sourceClass->ulid, 'label' => '8.º A'],
                ['source' => $this->sourceClass->ulid, 'label' => '8.º A'],
            ],
        ])->assertSessionHasErrors('classes');
        $this->assertSame([0, 0, 0], $counts());

        $this->asTeacher()->post($this->url(), [
            'profiles' => [$profile->ulid],
            'sequences' => [$sequence->ulid],
            'classes' => [['source' => $this->sourceClass->ulid, 'label' => '8.º A']],
        ])->assertSessionHasNoErrors();
        $this->assertSame([1, 1, 1], $counts());
    }

    #[Test]
    public function a_class_is_attached_only_to_an_unambiguous_profile_of_the_new_year(): void
    {
        $profile = $this->inTenant(fn () => AssessmentProfile::where('name', 'Português – 7.º Ano')->firstOrFail());
        $previousVersionId = $profile->current_version_id;

        $this->asTeacher()->post($this->url(), ['profiles' => [$profile->ulid]]);

        // Torna a cópia (do ano novo) um perfil disponível do 8.º ano.
        $copy = $this->inTenant(function () {
            $copy = AssessmentProfile::where('academic_year_id', $this->target->id)->firstOrFail();
            $version = $copy->versions()->firstOrFail();
            $version->forceFill(['status' => ProfileVersionStatus::Active])->save();
            $copy->forceFill(['current_version_id' => $version->id])->save();
            $copy->gradeLevels()->delete();
            $copy->gradeLevels()->create(['grade_level' => '8.º']);

            return $copy;
        });

        $post = fn (string $label, string $grade) => $this->asTeacher()->post($this->url(), ['classes' => [
            ['source' => $this->sourceClass->ulid, 'label' => $label, 'grade_level' => $grade],
        ]])->assertSessionHasNoErrors();
        $versionOf = fn (string $label) => $this->inTenant(fn () => SchoolClass::where('academic_year_id', $this->target->id)->where('label', $label)->firstOrFail()->assessment_profile_version_id);

        // Um só perfil do ano novo, da disciplina e do ano de escolaridade: associa.
        $post('8.º A', '8.º');
        $this->assertSame($copy->current_version_id, $versionOf('8.º A'));

        // Outro ano de escolaridade: não associa, e nunca ao perfil do ano anterior.
        $post('9.º A', '9.º');
        $this->assertNull($versionOf('9.º A'));
        $this->assertNotSame($previousVersionId, $versionOf('9.º A'));

        // Sem ano de escolaridade: não associa.
        $post('Sem nível', '');
        $this->assertNull($versionOf('Sem nível'));

        // Dois perfis possíveis: ambíguo, não associa.
        $this->inTenant(function () use ($copy): void {
            $twin = $copy->replicate(['ulid']);
            $twin->name = 'Outro perfil';
            $twin->save();
            $twin->gradeLevels()->create(['grade_level' => '8.º']);
        });
        $post('8.º B', '8.º');
        $this->assertNull($versionOf('8.º B'));
    }

    #[Test]
    public function each_block_needs_its_own_permission_and_a_member_sees_only_what_is_theirs(): void
    {
        $colleague = User::factory()->create();
        $this->teacher->personalOrganization()->members()->attach($colleague, ['joined_at' => now()]);
        $profile = $this->inTenant(fn () => AssessmentProfile::where('name', 'Português – 7.º Ano')->firstOrFail());
        $own = $this->sequence('Da colega', $colleague);
        $asColleague = fn () => $this->actingAs($colleague)->withSession(['organization_id' => $this->teacher->personalOrganization()->id]);

        // Quem não gere os perfis não vê o bloco dos perfis, mas vê o que é seu.
        $asColleague()->get($this->url())->assertOk()->assertInertia(
            fn (Assert $page) => $page
                ->where('can.profiles', false)->where('can.sequences', true)
                ->where('groups', [])
                ->where('sequenceGroups.0.sequences.0.ulid', $own->ulid)
                ->where('classGroups', []),
        );
        $asColleague()->post($this->url(), ['profiles' => [$profile->ulid]])->assertForbidden();
        $asColleague()->post($this->url(), ['profiles' => [$profile->ulid], 'sequences' => [$own->ulid]])->assertForbidden();
        $asColleague()->post($this->url(), ['sequences' => [$own->ulid]])->assertRedirect(route('lessons.sequences.index'));

        $this->inTenant(function () use ($colleague): void {
            $this->assertSame(0, AssessmentProfile::where('academic_year_id', $this->target->id)->count());
            $this->assertSame(1, LessonSequence::where('academic_year_id', $this->target->id)->where('user_id', $colleague->id)->count());
        });
    }

    #[Test]
    public function a_request_with_only_the_profiles_key_behaves_as_before(): void
    {
        $profile = $this->inTenant(fn () => AssessmentProfile::where('name', 'Português – 7.º Ano')->firstOrFail());

        $this->asTeacher()->post($this->url(), ['profiles' => [$profile->ulid]])->assertRedirect('/assessment-profiles');
        $this->asTeacher()->post($this->url(), [])->assertSessionHasErrors('profiles');
        $this->asTeacher()->post($this->url(), ['sequences' => []])->assertSessionHasErrors('profiles');
    }

    #[Test]
    public function the_page_is_refused_when_no_block_is_available_to_the_person(): void
    {
        $outsider = User::factory()->create();

        $this->actingAs($outsider)->get($this->url())->assertNotFound();
    }
}
