<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\User;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * «O QUE FAZER NA AULA COM ESTE ALUNO» (0.289.0): o nome que passa a ter o texto que quem
 * acompanha escreve para os professores das turmas (`accompaniments.shared_note`). Não é um
 * campo novo: escreve-o quem já podia, lê-o quem já o lia, e fica cifrado e fora da auditoria.
 * A exclusão da IA prova-se em AccompanimentAiExclusionTest.
 */
class AccompanimentClassGuidanceTest extends TestCase
{
    use BuildsAccompanimentFixtures, RefreshDatabase;

    private const GUIDANCE = 'Dar as instruções uma de cada vez e confirmar antes de avançar.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeToday();
        $this->seed(EntitlementsSeeder::class);
    }

    #[Test]
    public function who_accompanies_writes_it_and_the_class_teachers_read_it_where_they_work(): void
    {
        $head = User::factory()->create();
        $teacher = $this->plainUser('Docente Disciplinar');
        $support = $this->plainUser('Docente de Educação Especial');
        $outsider = $this->plainUser('Docente Sem Relação');
        $organization = $this->institution($head, [$teacher, $support, $outsider]);
        $class = $this->makeClass($organization, '7.º A', [$teacher->id => 'owner']);
        $student = $this->enrolled($organization, $class, 'Aluna Fictícia', number: 1);
        $accompaniment = $this->accompany($organization, $student, $support, $head);
        $enrollment = $this->inTenant($organization, fn () => $class->enrollments()->firstOrFail());
        $url = "/classes/{$class->ulid}/evolucao/{$enrollment->ulid}";

        // Quem já não podia escrever continua a não poder: nem quem atribuiu, nem quem leciona.
        foreach ([$head, $teacher, $outsider] as $other) {
            $this->actAs($other, $organization)
                ->put("/acompanhamento/{$accompaniment->ulid}", ['shared_note' => 'TEXTO-DE-OUTRA-PESSOA'])
                ->assertNotFound();
        }

        $this->actAs($support, $organization)
            ->put("/acompanhamento/{$accompaniment->ulid}", ['shared_note' => self::GUIDANCE])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        // Cifrado em repouso.
        $raw = (string) DB::table('accompaniments')->where('id', $accompaniment->id)->value('shared_note');
        $this->assertNotSame('', $raw);
        $this->assertStringNotContainsString('instruções', $raw);
        $this->assertSame(self::GUIDANCE, $this->inTenant($organization, fn () => Accompaniment::query()->findOrFail($accompaniment->id)->shared_note));

        // A auditoria diz que campo mudou, nunca o que lá está.
        $events = $this->inTenant($organization, fn () => AuditEvent::query()->get());
        $this->assertNotEmpty($events->where('event', 'accompaniment.updated'));
        $this->assertStringNotContainsString('instruções', (string) json_encode($events->toArray(), JSON_UNESCAPED_UNICODE));

        $read = $this->actAs($teacher, $organization)->get($url)->assertOk();
        $this->assertStringContainsString(self::GUIDANCE, $this->propsJson($read));

        // Sem relação com a turma, não há página onde o ler.
        $denied = $this->actAs($outsider, $organization)->get($url);
        $this->assertContains($denied->getStatusCode(), [403, 404]);
    }
}
