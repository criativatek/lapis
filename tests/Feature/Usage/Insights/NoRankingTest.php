<?php

namespace Tests\Feature\Usage\Insights;

use App\Models\UsageUserState;
use App\Support\Usage\UsageFeature;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;

/**
 * O painel não tem ranking (decisão de 2026-12-03): nenhuma página, rota ou
 * prop ordena pessoas em posições nem as compara entre si. A lista ordena e
 * filtra por factos, e isso não é uma classificação.
 */
class NoRankingTest extends InsightsTestCase
{
    /** Chaves que, em qualquer ponto das props, dariam uma posição ou um rank. */
    private const POSITION_KEYS = ['position', 'rank', 'ranking', 'tied', 'percentile', 'score', 'total_ranked', 'unranked'];

    #[Test]
    public function the_ranking_page_no_longer_exists(): void
    {
        $this->actingAs($this->operator)->get('/admin/usage/ranking')->assertNotFound();
        $this->actingAs($this->operator)->get('/admin/usage/ranking?sort=actions&age=full')->assertNotFound();
        $this->assertFalse(Route::has('admin.usage.ranking'));
    }

    #[Test]
    public function the_list_does_not_accept_the_old_ranking_sort_criteria(): void
    {
        $this->actingAs($this->operator)->get(route('admin.usage.users.index', ['sort' => 'active_weeks']))->assertSessionHasErrors('sort');
        $this->actingAs($this->operator)->get(route('admin.usage.users.index', ['sort' => 'features']))->assertSessionHasErrors('sort');
    }

    #[Test]
    public function no_page_of_the_panel_returns_a_position_or_rank(): void
    {
        $first = $this->person('Ana Exemplo');
        $second = $this->person('Bruno Exemplo');
        foreach ([$first, $second] as $index => $person) {
            $this->state($person);
            $this->rollup($person, '2026-10-08', UsageFeature::Lessons, actions: 3 + $index);
        }
        $state = UsageUserState::query()->where('user_id', $first->id)->firstOrFail();

        $pages = [
            $this->props('admin.usage.overview'),
            $this->props('admin.usage.users.index'),
            $this->props('admin.usage.users.index', ['sort' => 'actions']),
            $this->props('admin.usage.users.show', [], ['usageUser' => $state]),
        ];

        foreach ($pages as $props) {
            $this->assertNoPositionKeys($props);
        }
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private function assertNoPositionKeys(array $value, string $path = 'props'): void
    {
        foreach ($value as $key => $child) {
            if (is_string($key)) {
                $this->assertNotContains($key, self::POSITION_KEYS, "O painel devolveu «{$key}» em {$path}.");
            }

            if (is_array($child)) {
                $this->assertNoPositionKeys($child, $path.'.'.$key);
            }
        }
    }
}
