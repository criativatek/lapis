<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A marca discreta «acompanhado/a» na lista de alunos da turma (E13, D7): sem
 * conteúdo, só com a área, só acompanhamentos vigentes, e um número de consultas
 * constante.
 */
class ClassStudentListMarkerTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $professional;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();
        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professora Fictícia');
        $this->professional = $this->plainUser('Profissional Fictícia');
        $this->school = $this->institution($this->head, [$this->teacher, $this->professional]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->teacher->id => 'owner']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluno Acompanhado', number: 1);
        $this->enrolled($this->school, $this->class, 'Aluno Livre', number: 2);
    }

    /** @return array<string, bool|null> */
    private function marks(User $user): array
    {
        $rows = [];
        $this->actAs($user, $this->school)->get("/classes/{$this->class->ulid}")->assertOk()
            ->assertInertia(function ($page) use (&$rows): void {
                $rows = $page->toArray()['props']['students'];
            });

        return collect($rows)->mapWithKeys(fn ($row) => [$row['name'] => $row['accompanied'] ?? null])->all();
    }

    #[Test]
    public function only_current_accompaniments_are_marked_and_no_content_travels(): void
    {
        $this->accompany($this->school, $this->student, $this->professional, $this->head, ['purpose' => 'FINALIDADE-NA-LISTA', 'shared_note' => 'NOTA-NA-LISTA']);

        $this->assertSame(['Aluno Acompanhado' => true, 'Aluno Livre' => false], $this->marks($this->teacher));

        $json = $this->propsJson($this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}"));
        $this->assertStringNotContainsString('FINALIDADE-NA-LISTA', $json);
        $this->assertStringNotContainsString('NOTA-NA-LISTA', $json);
    }

    #[Test]
    public function an_ended_accompaniment_is_not_shown_to_the_class_teachers(): void
    {
        $this->accompany($this->school, $this->student, $this->professional, $this->head, ['ended_at' => now(), 'ends_on' => '2026-10-01']);

        $this->assertSame(['Aluno Acompanhado' => false, 'Aluno Livre' => false], $this->marks($this->teacher));
    }

    #[Test]
    public function without_the_module_the_page_carries_no_marker_at_all(): void
    {
        $this->accompany($this->school, $this->student, $this->professional, $this->head);
        OrganizationModuleOverride::withoutGlobalScope('organization')->where('organization_id', $this->school->id)->delete();
        app(Entitlements::class)->flush();

        $this->assertSame(['Aluno Acompanhado' => null, 'Aluno Livre' => null], $this->marks($this->teacher));
    }

    #[Test]
    public function the_query_count_does_not_grow_with_the_class(): void
    {
        $this->accompany($this->school, $this->student, $this->professional, $this->head);
        $this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}")->assertOk();

        $count = function (): int {
            $queries = 0;
            DB::listen(function () use (&$queries): void {
                $queries++;
            });
            $this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}")->assertOk();

            return $queries;
        };

        $one = $count();

        foreach (range(3, 14) as $number) {
            $extra = $this->enrolled($this->school, $this->class, "Aluno {$number}", number: $number);
            if ($number % 2 === 0) {
                $this->accompany($this->school, $extra, $this->professional, $this->head);
            }
        }

        $this->assertSame($one, $count());
    }
}
