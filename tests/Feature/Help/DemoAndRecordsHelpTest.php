<?php

namespace Tests\Feature\Help;

use App\Models\User;
use App\Support\Help\HelpCenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Os artigos de ajuda que dependem de uma chave: a demonstração e os registos da Fase 1. */
class DemoAndRecordsHelpTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function with_the_demo_key_off_the_article_does_not_exist_anywhere(): void
    {
        config(['lapis.demo_class_enabled' => false]);
        $center = new HelpCenter;

        $this->assertNull($center->find('demo.class'));
        $this->assertFalse($center->search('demonstração')->contains('id', 'demo.class'));

        $user = User::factory()->create();
        $this->actingAs($user)->get('/help/demo.class')->assertNotFound();
        $this->actingAs($user)->get('/help/getting-started')->assertOk()
            ->assertInertia(fn ($page) => $page->where('related.0.id', 'classes.create'));
    }

    #[Test]
    public function with_the_demo_key_on_the_article_offers_to_open_the_demo(): void
    {
        config(['lapis.demo_class_enabled' => true]);
        $center = new HelpCenter;

        $this->assertSame('demo.class', $center->search('turma de demonstração')->first()?->id);
        $this->assertSame('classes.create', $center->search('turma')->first()?->id);

        foreach ($center->find('demo.class')?->related ?? [] as $related) {
            $this->assertNotNull($center->find($related), "«{$related}» não existe");
        }

        $this->actingAs(User::factory()->create())->get('/help/demo.class')->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('help/Show')
                ->where('article.title', 'Explorar a turma de demonstração')
                ->where('article.demo_entry', true));
    }

    #[Test]
    public function the_records_article_describes_phase_one_only_with_its_key_on(): void
    {
        $news = ['«Empenho»', '«Observação comportamental»', '«Equipamento indisponível»', 'Frases rápidas', '«Não aplicável»', '«Aplicar advertência (G2)»', 'que materiais faltaram'];

        config(['lapis.records_phase_one_enabled' => false]);
        $off = implode(' ', (new HelpCenter)->find('records.followup')->content ?? []);

        config(['lapis.records_phase_one_enabled' => true]);
        $on = implode(' ', (new HelpCenter)->find('records.followup')->content ?? []);

        $this->assertStringContainsString('1, 2 e 3 escolhem', $off);
        $this->assertStringContainsString('1, 2, 3 e 4 escolhem', $on);
        // O assistente só lê o início do artigo: o TPC vem antes do que é novo.
        $this->assertLessThan(strpos($on, '«Empenho»'), strpos($on, 'A grelha mostra quem pertencia'));

        foreach ($news as $term) {
            $this->assertStringNotContainsString($term, $off);
            $this->assertStringContainsString($term, $on);
        }
    }
}
