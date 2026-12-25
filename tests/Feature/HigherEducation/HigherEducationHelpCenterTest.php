<?php

namespace Tests\Feature\HigherEducation;

use App\Support\Help\HelpArticle;
use App\Support\Help\HelpCenter;
use App\Support\Navigation\HigherEducationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

/**
 * Centro de Ajuda no Ensino Superior: os artigos próprios só no contexto do superior, os da
 * escola só no da escola, e nada do superior para uma conta sem a capacidade.
 */
class HigherEducationHelpCenterTest extends TestCase
{
    use BuildsHigherEducationUnits;
    use RefreshDatabase;

    #[Test]
    public function in_the_higher_education_context_the_index_lists_only_its_own_and_the_shared_articles(): void
    {
        $this->higherUnit(0);

        $ids = $this->listedIds(HigherEducationContext::HIGHER);
        $this->assertContains('higher-education.getting-started', $ids);
        $this->assertContains('higher-education.results', $ids);
        $this->assertContains('data.export', $ids);
        $this->assertNotContains('getting-started', $ids);
        $this->assertNotContains('classes.create', $ids);
        $this->assertNotContains('ai.assistant', $ids);
        // Promete notas e classificações em «Minha atividade», o que no superior não acontece.
        $this->assertNotContains('account.activity', $ids);

        $school = $this->listedIds(HigherEducationContext::SCHOOL);
        $this->assertContains('getting-started', $school);
        $this->assertContains('data.export', $school);
        $this->assertContains('account.activity', $school);
        $this->assertNotContains('higher-education.getting-started', $school);
    }

    #[Test]
    public function search_and_related_links_stay_in_the_context(): void
    {
        $this->higherUnit(0);

        $this->heAct()->get('/help/search?q=pauta', ['X-Lapis-Context' => 'higher'])->assertOk()
            ->assertInertia(function (AssertableInertia $page): void {
                $ids = array_column($page->toArray()['props']['results'], 'id');
                $this->assertContains('higher-education.results', $ids);
                $this->assertNotContains('evaluation-sheets.grid-document', $ids);
            });

        $this->heAct()->get('/help/higher-education.results', ['X-Lapis-Context' => 'higher'])->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('article.id', 'higher-education.results')->has('related', 2));
    }

    #[Test]
    public function an_account_without_the_capability_never_sees_a_higher_education_article(): void
    {
        $this->withoutVite();
        [$teacher, $organization] = $this->personalAccount('Docente Fictícia Só Escola');
        $this->actAs($teacher, $organization);

        $this->get('/help/higher-education.getting-started', ['X-Lapis-Context' => 'higher'])->assertNotFound();
        $this->get('/help/search?q=unidade+curricular', ['X-Lapis-Context' => 'higher'])->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $this->assertSame([], array_filter(
                array_column($page->toArray()['props']['results'], 'id'),
                fn (string $id): bool => str_starts_with($id, 'higher-education.'),
            )));
    }

    #[Test]
    public function the_default_search_used_by_the_assistant_never_returns_higher_education_articles(): void
    {
        $results = app(HelpCenter::class)->search('unidade curricular pauta estudantes');

        $this->assertSame([], $results->filter(fn (HelpArticle $article): bool => $article->audience === HelpArticle::HIGHER_EDUCATION)->all());
    }

    #[Test]
    public function every_related_id_of_a_higher_education_article_exists_in_its_context(): void
    {
        $center = app(HelpCenter::class);
        $articles = $center->all()->filter(fn (HelpArticle $article): bool => $article->audience === HelpArticle::HIGHER_EDUCATION);

        $this->assertCount(5, $articles);

        foreach ($articles as $article) {
            foreach ($article->related as $id) {
                $this->assertTrue($center->find($id)?->isFor(true) ?? false, "{$article->id} → {$id}");
            }
        }
    }

    /**
     * @return list<string>
     */
    private function listedIds(string $context): array
    {
        $ids = [];
        $this->heAct()->get('/help', ['X-Lapis-Context' => $context])->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$ids): void {
                foreach ($page->toArray()['props']['categories'] as $category) {
                    array_push($ids, ...array_column($category['articles'], 'id'));
                }
            });

        return $ids;
    }
}
