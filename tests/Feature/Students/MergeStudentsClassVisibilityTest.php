<?php

namespace Tests\Feature\Students;

use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Students\Concerns\BuildsStudentMergeFixtures;
use Tests\TestCase;

/**
 * Unir um aluno de Educação Especial (sem turma) com o mesmo aluno inscrito numa turma: o aluno que
 * fica tem de continuar inscrito na turma E acompanhado, e a turma tem de se ver onde se procura.
 * SÓ DADOS FICTÍCIOS.
 */
class MergeStudentsClassVisibilityTest extends TestCase
{
    use BuildsStudentMergeFixtures, RefreshDatabase;

    private User $head;

    private User $special;

    private Organization $school;

    private SchoolClass $class;

    private Student $ee;

    private Student $inClass;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();
        $this->head = $this->plainUser('Responsável Fictícia');
        $this->special = $this->plainUser('Docente de Apoio Fictícia');
        $this->school = $this->institution($this->head, [$this->special]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->special->id => 'owner']);
        $this->ee = $this->unenrolled($this->school, 'Marta Exemplo de Apoio');
        $this->inClass = $this->enrolled($this->school, $this->class, 'Marta Exemplo', number: 7);
        $this->accompany($this->school, $this->ee, $this->special, $this->head);
    }

    /** @return array<string, mixed> */
    private function props(User $user, string $url): array
    {
        $response = $this->actAs($user, $this->school)->get($url)->assertOk();

        return AssertableInertia::fromTestResponse($response)->toArray()['props'];
    }

    /** @return array<string, array{string}> */
    public static function directions(): array
    {
        return ['mantém o registo de EE' => ['ee'], 'mantém o registo da turma' => ['class']];
    }

    #[Test]
    #[DataProvider('directions')]
    public function the_kept_student_is_enrolled_in_the_class_and_accompanied_and_both_show(string $keep): void
    {
        [$kept, $absorbed] = $keep === 'ee' ? [$this->ee, $this->inClass] : [$this->inClass, $this->ee];

        $this->merge($this->head, $this->school, $kept, $absorbed);

        $enrollment = DB::table('enrollments')->where('class_id', $this->class->id)->get();
        $this->assertCount(1, $enrollment);
        $this->assertSame($kept->id, (int) $enrollment[0]->student_id);
        $this->assertSame('active', $enrollment[0]->status);
        $this->assertSame(1, DB::table('accompaniments')->where('student_id', $kept->id)->count());

        $index = $this->props($this->special, '/acompanhamento/alunos');
        $this->assertSame([$this->class->label.' · 2026/2027'], $index['accompaniments'][0]['classes'], 'A turma não aparece no índice do acompanhamento.');

        $ficha = $this->props($this->special, "/acompanhamento/alunos/{$kept->ulid}");
        $this->assertSame([$this->class->label], array_column($ficha['classes'], 'label'));
        $this->assertTrue($ficha['classes'][0]['current']);

        $roster = json_encode($this->props($this->special, "/classes/{$this->class->ulid}"), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Marta Exemplo', (string) $roster, 'O aluno não aparece na turma.');

        $directory = json_encode($this->props($this->special, '/students'), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('7.º A', (string) $directory, 'A turma não aparece no diretório.');
    }

    /** @return array<string, array{string, bool, bool}> */
    public static function personalCases(): array
    {
        return [
            'EE sem nome, mantém EE' => ['ee', false, true],
            'EE sem nome, mantém a turma' => ['class', false, true],
            'turma sem nome, mantém EE' => ['ee', true, false],
            'turma sem nome, mantém a turma' => ['class', true, false],
            'nenhum com nome, mantém EE' => ['ee', false, false],
        ];
    }

    #[Test]
    #[DataProvider('personalCases')]
    public function in_a_personal_account_the_class_shows_with_or_without_names(string $keep, bool $eeNamed, bool $classNamed): void
    {
        [$user, $organization] = $this->personalAccount();
        $class = $this->makeClass($organization, '8.º B', [$user->id => 'owner']);
        $ee = $this->unenrolled($organization, $eeNamed ? 'Rui Exemplo' : null);
        $inClass = $this->enrolled($organization, $class, $classNamed ? 'Rui Exemplo' : null, number: 3);
        $this->accompany($organization, $ee, $user, $user);
        [$kept, $absorbed] = $keep === 'ee' ? [$ee, $inClass] : [$inClass, $ee];

        $this->merge($user, $organization, $kept, $absorbed);

        $response = $this->actAs($user, $organization);
        $index = AssertableInertia::fromTestResponse($response->get('/acompanhamento/alunos')->assertOk())->toArray()['props'];
        $this->assertSame(['8.º B · 2026/2027'], $index['accompaniments'][0]['classes']);
        $ficha = AssertableInertia::fromTestResponse($response->get("/acompanhamento/alunos/{$kept->ulid}")->assertOk())->toArray()['props'];
        $this->assertSame(['8.º B'], array_column($ficha['classes'], 'label'));
        $directory = json_encode(AssertableInertia::fromTestResponse($response->get('/students')->assertOk())->toArray()['props'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('8.º B', (string) $directory);
        $roster = json_encode(AssertableInertia::fromTestResponse($response->get("/classes/{$class->ulid}")->assertOk())->toArray()['props'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString((string) DB::table('enrollments')->where('class_id', $class->id)->value('ulid'), (string) $roster);
    }
}
