<?php

namespace Tests\Unit\Support\Changelog;

use App\Support\Changelog\ChangelogParser;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ChangelogParserTest extends TestCase
{
    protected string $tempPath;

    protected function tearDown(): void
    {
        if (isset($this->tempPath) && file_exists($this->tempPath)) {
            unlink($this->tempPath);
        }
        parent::tearDown();
    }

    protected function writeFixture(string $contents): string
    {
        $this->tempPath = tempnam(sys_get_temp_dir(), 'changelog').'.md';
        file_put_contents($this->tempPath, $contents);

        return $this->tempPath;
    }

    #[Test]
    public function it_parses_versions_dates_categories_and_items_in_order(): void
    {
        $path = $this->writeFixture(<<<'MD'
        # Changelog — Lapispro

        Formato: Keep a Changelog.

        ## [0.2.0] — 2026-08-01

        ### Adicionado

        - **Primeira funcionalidade.** Descrição da funcionalidade.
        - **Segunda funcionalidade.** Outra descrição.

        ### Corrigido

        - **Um erro.** Explicação do erro.

        ## [0.1.0] — 2026-07-30

        ### Adicionado

        - **Lançamento inicial.** Primeira versão.
        MD);

        $entries = (new ChangelogParser)->parse($path);

        $this->assertCount(2, $entries);

        $this->assertSame('0.2.0', $entries[0]->version);
        $this->assertSame('2026-08-01', $entries[0]->date);
        $this->assertCount(2, $entries[0]->sections);
        $this->assertSame('Adicionado', $entries[0]->sections[0]['category']);
        $this->assertSame([
            '**Primeira funcionalidade.** Descrição da funcionalidade.',
            '**Segunda funcionalidade.** Outra descrição.',
        ], $entries[0]->sections[0]['items']);
        $this->assertSame('Corrigido', $entries[0]->sections[1]['category']);
        $this->assertSame(['**Um erro.** Explicação do erro.'], $entries[0]->sections[1]['items']);

        $this->assertSame('0.1.0', $entries[1]->version);
        $this->assertSame('2026-07-30', $entries[1]->date);
        $this->assertSame(['**Lançamento inicial.** Primeira versão.'], $entries[1]->sections[0]['items']);
    }

    #[Test]
    public function it_joins_a_bullet_wrapped_over_several_lines(): void
    {
        // Verbatim from CHANGELOG.md, 0.334.8 › Adicionado (#477).
        $path = $this->writeFixture(<<<'MD'
        ## [0.334.8] — 2026-12-25

        > **Lote: «Faltou» à parte do resultado (#477).** Sem migrações.

        ### Adicionado
        - **Critérios de correção na «Análise do instrumento»** (DR-5): a questão com critérios mostra o mesmo indicador da
          grelha; o texto lê-se a pedido e não viaja com a página; o observador só lê (#477).

        ### Corrigido
        - O bónus em branco deixa de mostrar dispensa, anulação e «não aplicável» como «Por classificar» (#478).
        MD);

        $entries = (new ChangelogParser)->parse($path);

        $this->assertSame([
            '**Critérios de correção na «Análise do instrumento»** (DR-5): a questão com critérios mostra o mesmo '
                .'indicador da grelha; o texto lê-se a pedido e não viaja com a página; o observador só lê (#477).',
        ], $entries[0]->sections[0]['items']);
        $this->assertSame([
            'O bónus em branco deixa de mostrar dispensa, anulação e «não aplicável» como «Por classificar» (#478).',
        ], $entries[0]->sections[1]['items']);
    }

    #[Test]
    public function it_folds_nested_bullets_and_indented_paragraphs_into_their_bullet(): void
    {
        // Verbatim from CHANGELOG.md, 0.331.0 › Acrescentado, plus a loose
        // paragraph as older entries write them.
        $path = $this->writeFixture(<<<'MD'
        ## [0.331.0] — 2026-12-23

        ### Acrescentado
        - **Relatório de fim de ano** (turma e aluno), sobre o momento de encerramento do ano letivo:
          - a avaliação contínua anual tal como ficou congelada;
          - um indicador anual da turma;
        - **Quadro nominal:** «Classificação no encerramento».

          Está desligado por omissão.

        > Uma nota que não pertence a nenhum item.
        MD);

        $entries = (new ChangelogParser)->parse($path);

        $this->assertSame([
            '**Relatório de fim de ano** (turma e aluno), sobre o momento de encerramento do ano letivo: a avaliação '
                .'contínua anual tal como ficou congelada; um indicador anual da turma;',
            '**Quadro nominal:** «Classificação no encerramento». Está desligado por omissão.',
        ], $entries[0]->sections[0]['items']);
    }

    #[Test]
    public function it_keeps_internal_sections_and_items_away_from_the_teacher(): void
    {
        $path = $this->writeFixture(<<<'MD'
        ## [0.3.0] — 2026-12-25

        ### Corrigido
        - Uma questão sem cotação deixa de fazer falhar a grelha impressa.
        - Interno: os data providers da suite entregam listas de argumentos (#420).
        - **Testes:** `TestCase::currentSchema()` limita o `Schema::getTables()`.

        ### Interno
        - Ações do GitHub atualizadas (setup-php 2.41.0) (#462).

        ### Dados e migrações
        - Os momentos anteriores não mudam.

        ## [0.2.1] — 2026-12-24

        ### Infraestrutura (CI)
        - **PHPUnit em 4 processos (paratest).**

        ### Notas técnicas
        - Nada para o professor.

        ## [0.2.0] — 2026-12-23

        ### Alterado
        - Uma mudança visível.
        MD);

        $entries = (new ChangelogParser)->parse($path);

        $this->assertSame(['0.3.0', '0.2.0'], array_map(fn ($entry) => $entry->version, $entries));
        $this->assertSame(
            ['Corrigido', 'Dados e migrações'],
            array_column($entries[0]->sections, 'category'),
        );
        $this->assertSame(
            ['Uma questão sem cotação deixa de fazer falhar a grelha impressa.'],
            $entries[0]->sections[0]['items'],
        );
    }

    #[Test]
    public function the_real_changelog_shows_whole_sentences_and_no_internal_section(): void
    {
        $entries = (new ChangelogParser)->parse(base_path('CHANGELOG.md'));

        $this->assertNotEmpty($entries);

        $byVersion = [];
        foreach ($entries as $entry) {
            $byVersion[$entry->version] ??= $entry;

            foreach ($entry->sections as $section) {
                $this->assertDoesNotMatchRegularExpression('/^interno\b/iu', $section['category'], $entry->version);

                foreach ($section['items'] as $item) {
                    $this->assertDoesNotMatchRegularExpression('/^\s|\s$|\n/u', $item, $entry->version);
                }
            }
        }

        $this->assertArrayHasKey('0.334.8', $byVersion);
        $this->assertContains(
            '**Critérios de correção na «Análise do instrumento»** (DR-5): a questão com critérios mostra o mesmo '
                .'indicador da grelha; o texto lê-se a pedido e não viaja com a página; o observador só lê (#477).',
            $byVersion['0.334.8']->sections[0]['items'],
        );
        $this->assertNotContains('Interno', array_column($byVersion['0.334.8']->sections, 'category'));
    }

    #[Test]
    public function it_returns_an_empty_list_for_a_missing_file(): void
    {
        $entries = (new ChangelogParser)->parse(sys_get_temp_dir().'/does-not-exist-'.uniqid().'.md');

        $this->assertSame([], $entries);
    }
}
