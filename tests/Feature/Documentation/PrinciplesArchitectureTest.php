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
        'Qualquer incompatibilidade entre instruções do projeto deve ser identificada e comunicada antes de uma intervenção que dependa da sua resolução',
    ];

    private const array SECTIONS = [
        '## 1. Identidade, missão e visão',
        '## 2. Princípios pedagógicos',
        '## 3. Autonomia e responsabilidade do professor',
        '## 4. Simplicidade de utilização',
        '## 5. Critérios de aceitação de funcionalidades',
        '## 6. Rigor e transparência da avaliação',
        '## 7. Integridade e preservação dos dados',
        '## 8. Segurança e privacidade',
        '## 9. Acessibilidade e inclusão',
        '## 10. Arquitetura funcional e regimes de ensino',
        '## 11. Utilização responsável da inteligência artificial',
        '## 12. Sustentabilidade económica e eficiência de recursos',
        '## 13. Qualidade técnica e prevenção de regressões',
        '## 14. Colaboração e independência crítica entre agentes',
        '## 15. Governação e alteração dos princípios',
    ];

    /** Os doze princípios de conceção, tal como aparecem na lista numerada da secção 4. */
    private const array DESIGN_PRINCIPLES = [
        'Simplicidade por omissão',
        'Descoberta progressiva',
        'Configurações inteligentes',
        'Economia de ações',
        'Consistência',
        'Contextualização',
        'Reversibilidade',
        'Transparência',
        'Acessibilidade',
        'Preservação do trabalho',
        'Inteligência funcional',
        'Contenção funcional',
    ];

    private const string GUIDING_PRINCIPLE = 'A simplicidade de utilização é um requisito de qualidade e um critério formal de aceitação de cada funcionalidade do Lapispro. Cada evolução deve aumentar as capacidades da plataforma sem aumentar desnecessariamente a dificuldade de a utilizar. Cabe ao sistema absorver a complexidade técnica sempre que isso seja compatível com o rigor pedagógico, a transparência, a segurança e a autonomia do professor.';

    private const string AMBITION = 'O Lapispro deve ser suficientemente simples para conquistar um professor nos primeiros minutos e suficientemente completo para continuar a responder às suas necessidades ao fim de vários anos de utilização.';

    #[Test]
    public function the_common_principles_document_exists_and_carries_the_guiding_principle(): void
    {
        $this->assertFileExists(base_path(self::PRINCIPLES));

        $text = (string) file_get_contents(base_path(self::PRINCIPLES));

        $this->assertStringContainsString(self::GUIDING_PRINCIPLE, $text);
        $this->assertStringContainsString(self::AMBITION, $text);
        $this->assertStringContainsString('fonte única dos princípios transversais', $text);

        foreach (self::SECTIONS as $section) {
            $this->assertMatchesRegularExpression('/^'.preg_quote($section, '/').'\r?$/mu', $text, "Falta a secção «{$section}».");
        }

        foreach (self::DESIGN_PRINCIPLES as $index => $name) {
            $number = $index + 1;

            $this->assertStringContainsString("{$number}. **{$name}.**", $text, "Falta o princípio de conceção «{$name}».");
        }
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
        foreach (['reviewer', 'implementer', 'architect', 'explorer'] as $agent) {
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

            // Caminhos citados entre acentos graves: `docs/…`, `tests/…`, `resources/…`, `.claude/…`, com extensão.
            preg_match_all('/`((?:docs|tests|resources|\.claude|\.github)\/[A-Za-z0-9_.\/-]+\.[a-z]{2,4})`/u', $text, $paths);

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
