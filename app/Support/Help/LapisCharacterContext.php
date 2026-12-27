<?php

namespace App\Support\Help;

use App\Services\Help\Ai\HelpAssistant;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Onde a personagem «Lápis» pode aparecer, e o que o seu painel recebe (EXPERIMENTAL).
 *
 * Com a chave ligada, TODAS as páginas com sessão têm «Ajuda» e «Reportar problema» na barra
 * de topo; o que muda por rota é a FIGURA.
 *
 * A LISTA DE AUSÊNCIA É FECHADA E VIVE AQUI, por nome de rota: grelhas e correção, resultados,
 * pautas, quadro síntese, classificações, avaliação individual, relatórios, impressões, PDF e
 * exportações, Sala de Aula (projeção) e demonstração. Nestas páginas não há figura em lado
 * nenhum, nem no painel. Uma rota sem nome também conta como ausência: na dúvida, o Lápis não
 * aparece.
 */
final class LapisCharacterContext
{
    /** @var list<string> padrões de `Str::is` */
    public const EXCLUDED_ROUTES = [
        // Grelhas, correção e instrumentos.
        'instruments.*',
        'assessments.*',
        'correction-imports.*',
        // Resultados, quadro síntese, análise, momentos e intercalares.
        'results.*',
        'interim-assessments.*',
        'assessment-moments.*',
        'assessment-analysis.*',
        // Pautas e classificações.
        'evaluation-sheets.*',
        'classifications.*',
        'higher-education.units.show',
        // Avaliação individual e autoavaliação.
        'student-progress.*',
        'self-assessments.*',
        // Relatórios, sínteses, impressões, PDF e exportações.
        'reports.*',
        'accompaniment.syntheses.*',
        'lessons.service-report',
        'exports.*',
        '*.export',
        '*.exports.*',
        '*.pdf',
        '*.docx',
        '*.print',
        // Sala de Aula (projeção) e demonstração.
        'classroom.*',
        'demo.*',
    ];

    public function __construct(
        private HelpCenter $helpCenter,
        private HelpAssistant $assistant,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('lapis.character.enabled', false);
    }

    public static function showsOn(?string $routeName): bool
    {
        return self::enabled() && $routeName !== null && ! Str::is(self::EXCLUDED_ROUTES, $routeName);
    }

    /**
     * @return array{figure: bool, articles: list<array{id: string, title: string, summary: string}>, newAccount: bool, extended: bool, base: string, assets: list<string>}
     */
    public function props(Request $request): array
    {
        $route = $request->route()?->getName();
        // O assistente por IA tem entrada própria (o Centro de Ajuda): ali não há figura.
        $figure = self::showsOn($route) && ! ($route === 'help.index' && $this->assistant->isAvailable());

        $articles = array_values($this->helpCenter->forContext((string) $route)
            ->take(3)
            ->map(fn (HelpArticle $article): array => ['id' => $article->id, 'title' => $article->title, 'summary' => $article->summary])
            ->all());

        $directory = trim((string) config('lapis.character.assets', 'lapis-local'), '/');
        $since = (string) config('lapis.character.new_accounts_since');
        $createdAt = $request->user()?->created_at;

        return [
            'figure' => $figure,
            'articles' => $articles,
            'newAccount' => $since !== '' && $createdAt !== null && $createdAt->greaterThanOrEqualTo(CarbonImmutable::parse($since)),
            'extended' => (bool) config('lapis.character.extended', false),
            'base' => '/'.$directory,
            // Os ficheiros que existem: o cliente não pede um recurso que falta.
            'assets' => $figure ? array_map('basename', glob(public_path($directory.'/lapis-*.webp')) ?: []) : [],
        ];
    }
}
