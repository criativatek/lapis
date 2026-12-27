<?php

namespace App\Support\Help;

use App\Services\Help\Ai\HelpAssistant;
use App\Support\Navigation\HigherEducationContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Onde a personagem «Lápis» pode aparecer, e o que o seu painel recebe (EXPERIMENTAL).
 *
 * A LISTA DE AUSÊNCIA É FECHADA E VIVE AQUI, por nome de rota: grelhas e correção, resultados,
 * pautas, quadro síntese, classificações, avaliação individual, relatórios, impressões, PDF e
 * exportações, Sala de Aula (projeção) e demonstração. Nestas páginas não há personagem nem
 * acesso flutuante, e o «Reportar problema» fica como está hoje. Uma rota sem nome também
 * conta como ausência: na dúvida, o Lápis não aparece.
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

    /**
     * Listas (sem avaliação) onde só o ESTADO VAZIO pode ter a figura: continuam excluídas do
     * acesso flutuante e do painel. Ex.: ainda não há elementos de avaliação.
     *
     * @var list<string>
     */
    public const EMPTY_STATE_ONLY_ROUTES = ['instruments.index'];

    public function __construct(
        private HelpCenter $helpCenter,
        private HelpAssistant $assistant,
        private HigherEducationContext $higherEducation,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('lapis.character.enabled', false);
    }

    public static function showsOn(?string $routeName): bool
    {
        return self::enabled() && $routeName !== null && ! Str::is(self::EXCLUDED_ROUTES, $routeName);
    }

    /** A página recebe a prop: ou a personagem pode existir nela, ou só no estado vazio. */
    public static function sharesOn(?string $routeName): bool
    {
        return self::showsOn($routeName) || (self::enabled() && in_array($routeName, self::EMPTY_STATE_ONLY_ROUTES, true));
    }

    /**
     * @return array{articles: list<array{id: string, title: string, summary: string}>, assistant: bool, corner: bool, base: string, assets: list<string>}
     */
    public function props(Request $request): array
    {
        $articles = array_values($this->helpCenter->forContext((string) $request->route()?->getName())
            ->take(3)
            ->map(fn (HelpArticle $article): array => ['id' => $article->id, 'title' => $article->title, 'summary' => $article->summary])
            ->all());

        $directory = trim((string) config('lapis.character.assets', 'lapis-local'), '/');

        return [
            'articles' => $articles,
            // Falso nas listas em que só o estado vazio mostra a figura.
            'corner' => self::showsOn($request->route()?->getName()),
            'base' => '/'.$directory,
            // Entrada separada e identificada, só quando a capacidade está mesmo disponível.
            'assistant' => ! $this->higherEducation->isHigherEducationRequest($request) && $this->assistant->isAvailable(),
            // Os ficheiros que existem: o cliente não pede um recurso que falta.
            'assets' => array_map('basename', glob(public_path($directory.'/lapis-*.webp')) ?: []),
        ];
    }
}
