<?php

namespace Tests\Feature\Documentation;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A arquitetura documental dos princípios do projeto não se perde sem aviso.
 *
 * `docs/PRINCIPIOS-DO-LAPISPRO.md` é a fonte única dos princípios transversais (decisão do responsável,
 * 25/12/2026). O `CLAUDE.md` (Claude Code) e o `AGENTS.md` (Codex) têm de manter a declaração obrigatória
 * que remete para ele, e as definições dos agentes também. Este teste apanha a eliminação inadvertida do
 * documento ou da declaração, e as referências a ficheiros que deixaram de existir.
 */
class PrinciplesArchitectureTest extends TestCase
{
    private const string PRINCIPLES = 'docs/PRINCIPIOS-DO-LAPISPRO.md';

    /** O núcleo da declaração obrigatória, que tem de estar no CLAUDE.md e no AGENTS.md. */
    private const array DECLARATION = [
        'constitui a referência normativa comum e obrigatória do projeto',
        'Todas as sessões, agentes e subagentes devem consultá-lo e respeitá-lo antes de iniciar qualquer intervenção',
        'A simplicidade de utilização constitui um critério formal de aceitação de cada funcionalidade',
        'Qualquer incompatibilidade entre instruções do projeto deve ser identificada e comunicada',
    ];

    #[Test]
    public function the_common_principles_document_exists_and_carries_the_guiding_principle(): void
    {
        $this->assertFileExists(base_path(self::PRINCIPLES));

        $text = (string) file_get_contents(base_path(self::PRINCIPLES));

        $this->assertStringContainsString('A simplicidade de utilização é um requisito de qualidade e um critério formal de aceitação', $text);
        $this->assertStringContainsString('fonte única dos princípios transversais', $text);
    }

    #[Test]
    public function claude_and_agents_files_keep_the_mandatory_declaration(): void
    {
        foreach (['CLAUDE.md', 'AGENTS.md'] as $file) {
            $text = (string) file_get_contents(base_path($file));

            $this->assertStringContainsString(self::PRINCIPLES, $text, "{$file} já não remete para o documento comum.");

            foreach (self::DECLARATION as $phrase) {
                $this->assertStringContainsString($phrase, $text, "{$file} perdeu parte da declaração obrigatória: «{$phrase}».");
            }
        }
    }

    #[Test]
    public function claude_md_imports_the_principles_so_every_session_loads_them(): void
    {
        $this->assertMatchesRegularExpression(
            '/^@docs\/PRINCIPIOS-DO-LAPISPRO\.md\s*$/m',
            (string) file_get_contents(base_path('CLAUDE.md')),
            'O CLAUDE.md deixou de importar o documento comum (linha «@docs/PRINCIPIOS-DO-LAPISPRO.md»).',
        );
    }

    #[Test]
    public function the_agent_definitions_point_to_the_principles(): void
    {
        foreach (['reviewer', 'implementer', 'architect'] as $agent) {
            $path = base_path(".claude/agents/{$agent}.md");

            $this->assertFileExists($path);
            $this->assertStringContainsString(self::PRINCIPLES, (string) file_get_contents($path), "O agente {$agent} já não remete para o documento comum.");
        }
    }

    #[Test]
    public function every_file_the_principle_documents_reference_exists(): void
    {
        $missing = [];

        foreach ([self::PRINCIPLES, 'docs/usabilidade.md', 'CLAUDE.md', 'AGENTS.md'] as $document) {
            $text = (string) file_get_contents(base_path($document));
            $directory = dirname($document);

            // Ligações Markdown relativas: [texto](caminho)
            preg_match_all('/\]\((?!https?:|#|mailto:)([^)#\s]+)(?:#[^)]*)?\)/u', $text, $links);

            foreach ($links[1] as $link) {
                $resolved = $this->normalise($directory === '.' ? $link : "{$directory}/{$link}");

                if (! file_exists(base_path($resolved))) {
                    $missing[] = "{$document} → {$link}";
                }
            }

            // Caminhos citados entre acentos graves: `docs/…`, `tests/…`, `.claude/…`, com extensão.
            preg_match_all('/`((?:docs|tests|\.claude|\.github)\/[A-Za-z0-9_.\/-]+\.[a-z]{2,4})`/u', $text, $paths);

            foreach ($paths[1] as $path) {
                if (! file_exists(base_path($path))) {
                    $missing[] = "{$document} → {$path}";
                }
            }
        }

        $this->assertSame([], array_values(array_unique($missing)), "Referências a ficheiros que não existem:\n".implode("\n", array_unique($missing)));
    }

    private function normalise(string $path): string
    {
        $parts = [];

        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                array_pop($parts);

                continue;
            }

            $parts[] = $segment;
        }

        return implode('/', $parts);
    }
}
