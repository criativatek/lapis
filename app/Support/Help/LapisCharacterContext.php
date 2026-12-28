<?php

namespace App\Support\Help;

use App\Enums\LapisPresence;
use App\Services\Help\Ai\HelpAssistant;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Onde a personagem «Lápis» pode aparecer, e o que o seu painel recebe.
 *
 * Sem escolha a presença é «Discreta» (DEC-RESP-20261228-AH, 0.335.10): quem nunca escolheu vê a
 * nova disposição — «Ajuda» e «Reportar problema» na barra de topo, figura só dentro do painel.
 * As escolhas expressas guardam-se e prevalecem: «Completa» e «Desligada» (e desligada a
 * interface é a de sempre, `active` falso). A ausência de escolha é `lapis_presence` NULL e não
 * se confunde com «desligado», que só existe quando o professor o escolheu. Sem os recursos
 * gráficos no servidor nada disto se ativa. Por rota muda apenas a FIGURA.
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
        // Grelhas de correção do Ensino Superior (questões, correção e conferência).
        'higher-education.grids.*',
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
     * Os recursos da primeira fase. Falta um e não há figura: nunca se mostra uma imagem
     * partida nem um substituto. Os ficheiros são privados (ver docs/lapis-personagem.md).
     *
     * @var list<string>
     */
    public const REQUIRED_ASSETS = [
        'lapis-01-sereno-c-mais.webp',
        'lapis-02-boas-vindas-c-mais.webp',
        'lapis-03-a-escuta-c-mais.webp',
        'lapis-05-disponivel-c-mais.webp',
        'lapis-11-discreto-direita-c-mais.webp',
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
     * @return array{available: bool, active: bool, figure: bool, presence: string, articles: list<array{id: string, title: string, summary: string}>, newAccount: bool, base: string}
     */
    public function props(Request $request): array
    {
        $route = $request->route()?->getName();
        $user = $request->user();
        $directory = trim((string) config('lapis.character.assets', 'lapis'), '/');
        $available = $directory !== '' && collect(self::REQUIRED_ASSETS)
            ->every(fn (string $file): bool => is_file(public_path($directory.'/'.$file)));
        // O assistente por IA tem entrada própria (o Centro de Ajuda): ali não há figura.
        $figure = $available && self::showsOn($route) && ! ($route === 'help.index' && $this->assistant->isAvailable());

        // NULL (ou um valor ilegível) é «sem escolha»: Discreta. Só «desligado» guardado desliga.
        $presence = LapisPresence::tryFrom((string) $user?->lapis_presence) ?? LapisPresence::Discreet;

        $articles = array_values($this->helpCenter->forContext((string) $route)
            ->take(3)
            ->map(fn (HelpArticle $article): array => ['id' => $article->id, 'title' => $article->title, 'summary' => $article->summary])
            ->all());

        $since = $this->newAccountsSince();
        $createdAt = $user?->created_at;

        return [
            'available' => $available,
            'active' => $available && $presence !== LapisPresence::Off,
            'figure' => $figure,
            'presence' => $presence->value,
            'articles' => $articles,
            'newAccount' => $since !== null && $createdAt !== null && $createdAt->greaterThanOrEqualTo($since),
            'base' => '/'.$directory,
        ];
    }

    /** Um valor mal escrito no `.env` não pode rebentar as páginas: é como não haver data. */
    private function newAccountsSince(): ?CarbonImmutable
    {
        $since = trim((string) config('lapis.character.new_accounts_since'));

        if ($since === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($since);
        } catch (InvalidFormatException) {
            Log::warning('LAPIS_CHARACTER_NEW_ACCOUNTS_SINCE não é uma data; nenhuma conta é tratada como nova.', ['value' => $since]);

            return null;
        }
    }
}
