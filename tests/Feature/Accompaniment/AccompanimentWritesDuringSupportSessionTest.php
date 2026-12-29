<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Intervention;
use App\Models\Organization;
use App\Models\Report;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsSynthesisFixtures;
use Tests\TestCase;

/**
 * SESSÃO DE SUPORTE TÉCNICO: quem dá suporte vê o que a pessoa vê, mas não escreve por ela.
 * As sínteses de avaliação e as medidas ancoradas no aluno recusam todas as escritas com 403
 * enquanto a sessão tiver `impersonator_id`, e nada fica gravado nem eliminado. Fora dessa
 * sessão, a autora continua a escrever como sempre. SÓ DADOS FICTÍCIOS.
 */
class AccompanimentWritesDuringSupportSessionTest extends TestCase
{
    use BuildsSynthesisFixtures;
    use RefreshDatabase;

    private User $head;

    private User $author;

    private Organization $school;

    private Student $student;

    private Accompaniment $accompaniment;

    private Report $draft;

    private Report $finalized;

    private Intervention $measure;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->author = $this->plainUser('Autora Fictícia');
        $this->school = $this->institution($this->head, [$this->author]);
        $class = $this->makeClass($this->school, '7.º A', []);
        $this->student = $this->enrolled($this->school, $class, 'Aluno Fictício Suporte', number: 1);
        $this->accompaniment = $this->accompany($this->school, $this->student, $this->author, $this->head);

        $this->finalized = $this->synthesisBy($this->author, $this->school, $this->student);
        $this->actAs($this->author, $this->school)->post("/acompanhamento/sinteses/{$this->finalized->ulid}/finalizar")->assertRedirect();
        $this->draft = $this->synthesisBy($this->author, $this->school, $this->student);
        $this->measure = $this->anchoredMeasure($this->school, $this->accompaniment);
    }

    /**
     * @return list<array{string, string, array<string, mixed>}> [método, endereço, dados]
     */
    private function writeRoutes(): array
    {
        $draft = $this->draft->ulid;
        $section = $this->draft->sections->firstOrFail()->ulid;
        $measure = $this->measure->ulid;

        return [
            // AccompanimentSynthesisController
            ['post', "/acompanhamento/alunos/{$this->student->ulid}/sinteses", ['preset' => 'custom', 'starts_on' => '2026-09-14', 'ends_on' => '2026-10-15']],
            ['put', "/acompanhamento/sinteses/{$draft}/seccoes/{$section}", ['body' => 'Texto escrito em sessão de suporte']],
            ['post', "/acompanhamento/sinteses/{$draft}/gerar", []],
            ['post', "/acompanhamento/sinteses/{$draft}/seccoes/{$section}/restaurar", []],
            ['post', "/acompanhamento/sinteses/{$draft}/finalizar", []],
            ['post', "/acompanhamento/sinteses/{$this->finalized->ulid}/derivar", []],
            ['delete', "/acompanhamento/sinteses/{$draft}", []],
            // AccompanimentStudentMeasureController
            ['post', "/acompanhamento/alunos/{$this->student->ulid}/medidas", ['title' => 'Medida em sessão de suporte']],
            ['put', "/acompanhamento/medidas/{$measure}", ['title' => 'Medida alterada em sessão de suporte']],
            ['patch', "/acompanhamento/medidas/{$measure}", ['status' => 'concluded']],
            ['post', "/acompanhamento/medidas/{$measure}/revisoes", ['reviewed_on' => '2026-10-15', 'decision' => 'maintain']],
            ['post', "/acompanhamento/medidas/{$measure}/continuar", []],
            ['delete', "/acompanhamento/medidas/{$measure}", []],
        ];
    }

    /**
     * O que estas escritas poderiam mudar, linha a linha.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function snapshot(): array
    {
        $tables = ['reports', 'report_sections', 'interventions', 'intervention_reviews'];

        return collect($tables)->mapWithKeys(fn (string $table): array => [
            $table => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->values()->all(),
        ])->all();
    }

    #[Test]
    public function every_write_is_refused_during_a_support_session_and_nothing_changes(): void
    {
        $before = $this->snapshot();

        foreach ($this->writeRoutes() as [$method, $url, $data]) {
            $this->actAs($this->author, $this->school)
                ->withSession(['impersonator_id' => $this->head->id])
                ->{$method}($url, $data)
                ->assertForbidden();
        }

        $this->assertSame($before, $this->snapshot());
        $this->assertNotSoftDeleted('interventions', ['id' => $this->measure->id]);
        $this->assertDatabaseHas('reports', ['id' => $this->draft->id]);
    }

    #[Test]
    public function outside_a_support_session_the_author_still_writes(): void
    {
        $section = $this->draft->sections->firstOrFail();
        $this->actAs($this->author, $this->school)
            ->put("/acompanhamento/sinteses/{$this->draft->ulid}/seccoes/{$section->ulid}", ['body' => 'Texto revisto pela autora'])
            ->assertRedirect();
        $this->assertSame('Texto revisto pela autora', $this->inTenant($this->school, fn () => $section->refresh()->body));

        $this->actAs($this->author, $this->school)->delete("/acompanhamento/medidas/{$this->measure->ulid}")->assertRedirect();
        $this->assertSoftDeleted('interventions', ['id' => $this->measure->id]);

        $this->actAs($this->author, $this->school)->delete("/acompanhamento/sinteses/{$this->draft->ulid}")->assertRedirect();
        $this->assertDatabaseMissing('reports', ['id' => $this->draft->id]);
    }
}
