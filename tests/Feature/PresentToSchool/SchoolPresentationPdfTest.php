<?php

namespace Tests\Feature\PresentToSchool;

use App\Services\Documents\SchoolPresentation\SchoolPresentationPdf;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

/**
 * A apresentação institucional: uma folha A4 vertical, com texto pesquisável, as ligações certas,
 * sem preços nem promessas — e o ficheiro publicado igual ao que a fonte produz hoje.
 */
class SchoolPresentationPdfTest extends TestCase
{
    /** O que a folha tem de dizer, por esta ordem. */
    private const REQUIRED = [
        'Apresentação institucional',
        'Tecnologia ao serviço da qualidade da educação',
        'Organização, avaliação e acompanhamento pedagógico numa plataforma desenvolvida para professores.',
        'Avaliação mais fundamentada',
        'Acompanhamento individualizado',
        'Inclusão e diferenciação pedagógica',
        'Mais tempo para ensinar',
        'Segurança e privacidade desde a conceção',
        'Cifragem.',
        'Pseudonimização.',
        'Controlo de acessos.',
        'Separação dos dados.',
        'Autenticação de dois fatores.',
        'Rastreabilidade.',
        'IA responsável',
        'A responsabilidade pelas decisões pedagógicas e pela atribuição das classificações permanece sempre no professor.',
        'Sem encargos para a escola',
        'ainda não está disponível para adesão',
        'Segurança e proteção de dados',
        'Política de Privacidade',
        'Acordo de Tratamento de Dados',
        'A tecnologia apoia. O professor transforma.',
        'HORIZONLEVEL, LDA.',
        'www.lapispro.com',
        'geral@lapispro.com',
        'Atualizado a 31 de dezembro de 2026',
    ];

    /** Nada de preços, campanhas, condições comerciais ou garantias absolutas. */
    private const FORBIDDEN = ['€', 'Fundador', 'preço', 'desconto', 'campanha', 'certificad', 'homologad', 'garant', 'totalmente seguro', '100%', 'conformidade total',
        // Formulações mais amplas do que o código sustenta (revisão independente de 31/12/2026).
        'resto da aplicação', 'fora da tabela de identificação', 'os nomes não seguem', 'nenhum nome'];

    #[Test]
    public function the_generated_document_is_one_complete_a4_portrait_page(): void
    {
        Http::preventStrayRequests();

        $bytes = app(SchoolPresentationPdf::class)->render();
        $document = (new Parser)->parseContent($bytes);
        $pages = $document->getPages();

        $this->assertCount(1, $pages, 'Uma única página.');

        // A4 vertical: 595,28 × 841,89 pt.
        $mediaBox = $pages[0]->getDetails()['MediaBox'] ?? null;
        $this->assertIsArray($mediaBox);
        $this->assertEqualsWithDelta(595.28, (float) $mediaBox[2], 0.5);
        $this->assertEqualsWithDelta(841.89, (float) $mediaBox[3], 0.5);

        $text = $this->normalise($document->getText());
        $position = -1;

        foreach (self::REQUIRED as $expected) {
            $found = mb_strpos($text, $this->normalise($expected));
            $this->assertNotFalse($found, "A folha diz «{$expected}».");
            $this->assertGreaterThan($position, $found, "«{$expected}» aparece pela ordem prevista.");
            $position = $found;
        }

        foreach (self::FORBIDDEN as $forbidden) {
            $this->assertStringNotContainsStringIgnoringCase($forbidden, $text);
        }

        // Leve: bem abaixo de 200 KB.
        $this->assertLessThan(200 * 1024, strlen($bytes));
    }

    #[Test]
    public function the_links_are_clickable_and_point_to_the_public_site(): void
    {
        $bytes = app(SchoolPresentationPdf::class)->render();

        preg_match_all('~/URI \(([^)]*)\)~', $bytes, $matches);

        $this->assertSame([
            'https://lapispro.com/seguranca',
            'https://lapispro.com/privacidade',
            'https://lapispro.com/tratamento-de-dados',
            'https://lapispro.com/seguranca',
            'https://lapispro.com',
            'mailto:geral@lapispro.com',
        ], $matches[1]);
    }

    #[Test]
    public function the_published_file_carries_the_same_links(): void
    {
        preg_match_all('~/URI \(([^)]*)\)~', app(SchoolPresentationPdf::class)->render(), $generated);
        preg_match_all('~/URI \(([^)]*)\)~', (string) file_get_contents(SchoolPresentationPdf::publicFile()), $published);

        $this->assertSame($generated[1], $published[1]);
    }

    #[Test]
    public function the_page_carries_no_page_number(): void
    {
        $text = (new Parser)->parseContent(app(SchoolPresentationPdf::class)->render())->getText();

        $this->assertStringNotContainsString('Página 1', $text);
    }

    /**
     * O ficheiro publicado (public/documentos) diz o mesmo que a fonte. Se este teste falhar, o
     * texto da vista mudou sem o PDF ter sido gerado de novo: `php artisan lapis:school-presentation-pdf`.
     */
    #[Test]
    public function the_published_file_matches_the_source(): void
    {
        $published = (string) file_get_contents(SchoolPresentationPdf::publicFile());
        $parser = new Parser;

        $this->assertCount(1, $parser->parseContent($published)->getPages());
        $this->assertSame(
            $this->normalise($parser->parseContent(app(SchoolPresentationPdf::class)->render())->getText()),
            $this->normalise($parser->parseContent($published)->getText()),
        );
    }

    #[Test]
    public function the_command_writes_the_document_where_it_is_asked_to(): void
    {
        $output = storage_path('framework/testing/apresentacao-'.uniqid().'.pdf');

        $this->assertSame(0, Artisan::call('lapis:school-presentation-pdf', ['--output' => $output]));

        $this->assertFileExists($output);
        $this->assertCount(1, (new Parser)->parseFile($output)->getPages());

        @unlink($output);
    }

    /**
     * O texto extraído junta e parte linhas à sua maneira, e o sobretítulo sai em maiúsculas (é
     * `text-transform`): compara-se sem espaços repetidos e em minúsculas.
     */
    private function normalise(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $text))));
    }
}
