<?php

namespace Tests\Unit\Support\Changelog;

use App\Support\Changelog\ChangelogParser;
use PHPUnit\Framework\Attributes\DataProvider;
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
            '**Critérios de correção na «Análise do instrumento»**: a questão com critérios mostra o mesmo '
                .'indicador da grelha; o texto lê-se a pedido e não viaja com a página; o observador só lê.',
        ], $entries[0]->sections[0]['items']);
        $this->assertSame([
            'O bónus em branco deixa de mostrar dispensa, anulação e «não aplicável» como «Por classificar».',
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

    /**
     * @return array<string, array{string}>
     */
    public static function internalHeadings(): array
    {
        return [
            'Interno' => ['Interno'],
            'Testes' => ['Testes'],
            'Tests' => ['Tests'],
            'Técnico' => ['Técnico'],
            'Notas técnicas' => ['Notas técnicas'],
            'Dívida técnica' => ['Dívida técnica registada'],
            'Infraestrutura' => ['Infraestrutura (CI)'],
            'Guardas' => ['Guardas (`resources/js/lib/themeTokens.test.ts`)'],
            'Migrations' => ['Migrations (aditivas) e recuperação'],
            'Migrações' => ['Migrações'],
            'Migração' => ['Migração'],
            'Documentação' => ['Documentação'],
        ];
    }

    #[Test]
    #[DataProvider('internalHeadings')]
    public function each_internal_heading_stays_out(string $heading): void
    {
        $path = $this->writeFixture("## [0.3.0] — 2026-12-25\n\n### {$heading}\n- Só para a equipa.\n\n### Alterado\n- Uma mudança visível.\n");

        $entries = (new ChangelogParser)->parse($path);

        $this->assertSame(['Alterado'], array_column($entries[0]->sections, 'category'));
    }

    #[Test]
    public function a_prefix_only_hides_a_whole_word_and_teacher_headings_stay(): void
    {
        $path = $this->writeFixture(<<<'MD'
        ## [0.3.0] — 2026-12-25

        ### Técnicos de apoio
        - O prefixo «técnico» não apanha «Técnicos».

        ### Documentos legais
        - A política de privacidade muda de data.

        ### Privacidade
        - Os dados do aluno não saem da escola.

        ### Segurança e privacidade
        - A pesquisa fica nas turmas do professor.

        ### Dados e migrações
        - Os momentos anteriores não mudam.
        MD);

        $entries = (new ChangelogParser)->parse($path);

        $this->assertSame(
            ['Técnicos de apoio', 'Documentos legais', 'Privacidade', 'Segurança e privacidade', 'Dados e migrações'],
            array_column($entries[0]->sections, 'category'),
        );
    }

    #[Test]
    public function windows_line_endings_read_the_same(): void
    {
        $path = $this->writeFixture(str_replace("\n", "\r\n", <<<'MD'
        ## [0.3.0] — 2026-12-25

        ### Alterado
        - **Uma frase** que continua
          na linha seguinte.

        ### Interno
        - Só para a equipa.
        MD));

        $entries = (new ChangelogParser)->parse($path);

        $this->assertSame('2026-12-25', $entries[0]->date);
        $this->assertSame([
            ['category' => 'Alterado', 'items' => ['**Uma frase** que continua na linha seguinte.']],
        ], $entries[0]->sections);
    }

    #[Test]
    public function a_bullet_naming_a_server_setting_stays_out(): void
    {
        $path = $this->writeFixture(<<<'MD'
        ## [0.3.0] — 2026-12-25

        ### Adicionado
        - **Sala**, integrada mas desligada (`CLASSROOM_ENABLED`).
        - Turma atrás de `LAPIS_DEMO_CLASS_ENABLED=false`.
        - Lê `config('app.version')`.
        - A chave `numbering_enabled` passa a existir.
        - Uma mudança visível.
        MD);

        $entries = (new ChangelogParser)->parse($path);

        $this->assertSame(['Uma mudança visível.'], $entries[0]->sections[0]['items']);
    }

    #[Test]
    public function internal_references_are_not_shown_but_other_parentheses_stay(): void
    {
        $path = $this->writeFixture(<<<'MD'
        ## [0.3.0] — 2026-12-25

        ### Alterado
        - **«Faltou» completo (D-6)**: aparece na narrativa (#493, #498).
        - **«Faltou» dito à parte do resultado** (B2, DEC-RESP-20261224-G): nos Resultados.
        - **3.ª pessoa** na página da aula (DT-16, continuação da #460; ainda há mensagens por rever).
        - A margem e o piso aprovados (DEC-RESP-20261224-C e -D); a explicação diz o aplicado.
        - Cancelar uma importação descarta os dados; seguimento da #404.
        - O motor expõe só uma contagem nova, `accumulated_students_with_result`. Não muda fórmulas.
        - **A análise de uma cópia** (`data_imports.canonical_snapshot`) fica cifrada.
        - Os relatórios (`year_final`) leem o ano; o atalho «Registar» (`/registar`) mantém-se.
        - A pauta (ainda falta o 2.º período, ver #481) e as listas (DR-5) do lote (B2).
        - As aulas antigas (`lesson_number` continua 19) leem-se como antes.
        - Domínio (D1), valor (13.5), lista (B2 e B3), (72,35 lê-se 72,3), (§11.4), (#1 é o primeiro) e `n.º`.
        MD);

        $entries = (new ChangelogParser)->parse($path);

        $this->assertSame([
            '**«Faltou» completo**: aparece na narrativa.',
            '**«Faltou» dito à parte do resultado**: nos Resultados.',
            '**3.ª pessoa** na página da aula (ainda há mensagens por rever).',
            'A margem e o piso aprovados; a explicação diz o aplicado.',
            'Cancelar uma importação descarta os dados.',
            'O motor expõe só uma contagem nova. Não muda fórmulas.',
            '**A análise de uma cópia** fica cifrada.',
            'Os relatórios leem o ano; o atalho «Registar» (`/registar`) mantém-se.',
            'A pauta (ainda falta o 2.º período) e as listas do lote.',
            'As aulas antigas (`lesson_number` continua 19) leem-se como antes.',
            'Domínio (D1), valor (13.5), lista (B2 e B3), (72,35 lê-se 72,3), (§11.4), (#1 é o primeiro) e `n.º`.',
        ], $entries[0]->sections[0]['items']);
    }

    #[Test]
    public function the_words_pull_request_and_issue_leave_with_their_numbers(): void
    {
        $path = $this->writeFixture(<<<'MD'
        ## [0.3.0] — 2026-12-25

        ### Corrigido (#52, issue #13)
        - **A grelha já não perde notas** (PR #500, prioridade máxima).
        - O restauro repõe o aluno (issue #214).
        - Uma só publicação (PRs #121–#139 e #143).
        - Duas frentes (PR #1, #2), fechadas (issues #3 e #4, hoje).
        - Utilizados (E10, issue #190).
        - Consolidado (decisão do ponto 9 da issue #199 — última etapa).
        - O histórico volta; issue #189.
        - Cancelar descarta os dados, seguimento da PR #404.
        - Substitui a PR #170.
        - Fecham as issues #47 e #21, sem migrações.
        MD);

        $section = (new ChangelogParser)->parse($path)[0]->sections[0];

        $this->assertSame('Corrigido', $section['category']);
        $this->assertSame([
            '**A grelha já não perde notas** (prioridade máxima).',
            'O restauro repõe o aluno.',
            'Uma só publicação.',
            'Duas frentes, fechadas (hoje).',
            'Utilizados (E10).',
            'Consolidado.',
            'O histórico volta.',
            'Cancelar descarta os dados.',
            'Substitui a PR #170.',
            'Fecham as issues #47 e #21, sem migrações.',
        ], $section['items']);
    }

    #[Test]
    public function a_server_note_is_cut_without_hiding_what_the_teacher_reads(): void
    {
        $path = $this->writeFixture(<<<'MD'
        ## [0.3.0] — 2026-12-25

        ### Serviço letivo (atrás de `LAPIS_LESSON_NOT_HELD_ENABLED`, desligada)
        - Aparecia no horário atual (os dados de produção do registo #23 ficam por confirmar). Causa no código.
        - **Greve.** «Aderi à greve» só com a segunda chave (`LAPIS_STRIKE_ADHESION_RECORDING`, desligada). Nunca se infere.
        - A classificação do domínio (produção escrita) e a de (em produção oral) ficam.
        - Falta definir `LAPIS_AI_KEY` no servidor.
        - `lapis.legal.effective_from` (`LAPIS_LEGAL_DATE`, vazia por omissão).
        MD);

        $section = (new ChangelogParser)->parse($path)[0]->sections[0];

        $this->assertSame('Serviço letivo', $section['category']);
        $this->assertSame([
            'Aparecia no horário atual. Causa no código.',
            '**Greve.** «Aderi à greve» só com a segunda chave. Nunca se infere.',
            'A classificação do domínio (produção escrita) e a de (em produção oral) ficam.',
        ], $section['items']);
    }

    #[Test]
    public function a_sub_bullet_about_the_server_is_dropped_without_the_bullet_around_it(): void
    {
        $path = $this->writeFixture(<<<'MD'
        ## [0.3.0] — 2026-12-25

        ### Adicionado
        - **Importação**:
          - lê a folha `LAPIS_GRID` do Excel;
          - atrás de uma chave que se
            chama `LAPIS_IMPORT_ENABLED`;
          - vale a partir de `LAPIS_LEGAL_EFFECTIVE_DATE`;
          - usa a chave `LAPIS_AI_KEY`;
          - mostra o resumo.
        - O ficheiro traz o nome LAPIS_GRID e as colunas LAPIS_ITEM_.
        - Falta definir LAPIS_AI_KEY no servidor.
        MD);

        $entries = (new ChangelogParser)->parse($path);

        $this->assertSame([
            '**Importação**: lê a folha `LAPIS_GRID` do Excel; mostra o resumo.',
            'O ficheiro traz o nome LAPIS_GRID e as colunas LAPIS_ITEM_.',
        ], $entries[0]->sections[0]['items']);
    }

    #[Test]
    public function the_recent_releases_announce_nothing_that_is_switched_off(): void
    {
        $entries = (new ChangelogParser)->parse(base_path('CHANGELOG.md'), 30);

        // A turma de demonstração e os novos registos do professor passaram a estar ligados em produção na 0.335.2
        // (decisão do responsável de 27/12/2026): a turma de demonstração deixa de constar da lista do que está
        // desligado. Os nomes internos dos registos («Fase 1 dos registos», «esquema 57») continuam proibidos.
        foreach ($entries as $entry) {
            foreach ($entry->sections as $section) {
                foreach ($section['items'] as $item) {
                    $this->assertDoesNotMatchRegularExpression(
                        '/Sala de Aula|Fase 1 dos registos|esquema 57|LAPIS_(?!GRID|ITEM)|_ENABLED|#\d{2,}|\((?:PRs?|issues?)\)|(?:em|dados de) produção\)|DEC-RESP|DT-\d|`[a-z]+[._]\w/u',
                        $item,
                        $entry->version,
                    );
                }
            }
        }
    }

    #[Test]
    public function a_limit_keeps_the_most_recent_releases_that_have_something_to_show(): void
    {
        $path = $this->writeFixture(<<<'MD'
        ## [0.5.0] — 2026-12-25

        ### Alterado
        - Cinco.

        ## [0.4.0] — 2026-12-24

        ### Interno
        - Só CI.

        ## [0.3.0] — 2026-12-23

        ### Corrigido
        - Três.

        ## [0.2.0] — 2026-12-22

        ### Adicionado
        - Dois.
        MD);

        $parser = new ChangelogParser;

        $this->assertSame(['0.5.0', '0.3.0'], array_map(fn ($entry) => $entry->version, $parser->parse($path, 2)));
        $this->assertSame(['0.5.0', '0.3.0', '0.2.0'], array_map(fn ($entry) => $entry->version, $parser->parse($path)));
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
            '**Critérios de correção na «Análise do instrumento»**: a questão com critérios mostra o mesmo '
                .'indicador da grelha; o texto lê-se a pedido e não viaja com a página; o observador só lê.',
            $byVersion['0.334.8']->sections[0]['items'],
        );
        $this->assertNotContains('Interno', array_column($byVersion['0.334.8']->sections, 'category'));

        // Versões só de CI ou de documentação técnica não têm nada para o professor.
        foreach (['0.334.3', '0.333.1', '0.333.2', '0.333.8'] as $technicalOnly) {
            $this->assertArrayNotHasKey($technicalOnly, $byVersion);
        }

        // O que interessa ao professor e estava sob um título técnico passou a uma secção visível.
        $visible = fn (string $version): array => array_merge(...array_column($byVersion[$version]->sections, 'items'));
        $this->assertContains(
            'A inscrição de apoio entra com a data de hoje (limitada ao ano letivo), para que instrumentos e aulas '
                .'anteriores não passem a contar ao aluno (§11.4).',
            $visible('0.144.0'),
        );
        $this->assertContains(
            'Corrigido pelo caminho: a extensão do ficheiro exportado era lida do caminho do upload, que é sempre '
                .'`template.xls`, e por isso uma grelha `.xlsx` saía com nome `.xls` — o que o INOVAR recusa importar. '
                .'Passa a ser perguntada ao próprio ficheiro.',
            $visible('0.129.0'),
        );
        $this->assertNotContains('Documentação', array_column($byVersion['0.105.2']->sections ?? [], 'category'));
    }

    #[Test]
    public function it_returns_an_empty_list_for_a_missing_file(): void
    {
        $entries = (new ChangelogParser)->parse(sys_get_temp_dir().'/does-not-exist-'.uniqid().'.md');

        $this->assertSame([], $entries);
    }
}
