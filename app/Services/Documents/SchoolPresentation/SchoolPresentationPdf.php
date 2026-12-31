<?php

namespace App\Services\Documents\SchoolPresentation;

use App\Services\Documents\Pdf\DompdfPrinter;
use App\Support\Seo\LandingSeo;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\View;

/**
 * A apresentação institucional do Lapispro — a folha A4 de «Apresentar o Lapispro à minha escola».
 *
 * UM FICHEIRO ESTÁTICO, GERADO DAQUI. O PDF que o site serve está versionado em
 * `public/documentos/` e é produzido por `php artisan lapis:school-presentation-pdf` a partir da
 * vista `documents/school-presentation.blade.php` e deste ficheiro. Estático de propósito: abre-se
 * e descarrega-se sem sessão, sem base de dados, sem IA e sem SMTP, e nenhum pedido de quem o
 * descarrega chega à aplicação. Para o atualizar: editar a vista (o texto) ou as constantes abaixo,
 * correr o comando e rever a folha — `SchoolPresentationPdfTest` falha se o ficheiro publicado não
 * disser o mesmo que a fonte.
 *
 * O MESMO MOTOR DOS OUTROS DOCUMENTOS (DompdfPrinter): sem acesso à rede nem a ficheiros. O
 * logótipo, os ícones e o código QR entram como SVG em data URI, desenhados aqui.
 *
 * TUDO O QUE A FOLHA AFIRMA TEM DE SER VERDADE NO CÓDIGO. As medidas de segurança repetem a secção
 * «Segurança» da Política de Privacidade (LegalDocuments) e não acrescentam nada que lá não esteja.
 */
class SchoolPresentationPdf
{
    /** Onde o site serve o ficheiro (relativo a `public/`). */
    public const PUBLIC_PATH = 'documentos/apresentacao-institucional-lapispro.pdf';

    /** A data impressa na folha. Muda-se à mão, quando o conteúdo muda — nunca a cada geração. */
    public const UPDATED_ON = '2026-12-31';

    /**
     * O endereço do site, escrito por extenso: a folha é distribuída fora da aplicação, por isso
     * aponta sempre para o site público de produção, nunca para o endereço de quem a gera.
     */
    public const SITE = 'https://lapispro.com';

    /** O contacto geral que o site público já publica (`platform_settings.contact_email` em produção). */
    public const CONTACT_EMAIL = 'geral@lapispro.com';

    /** Cores da identidade em produção: o navy do logótipo, o âmbar do lápis e o azul de agir. */
    private const NAVY = '#11223d';

    private const AMBER = '#f9b04e';

    private const BLUE = '#1d4ed8';

    private const EMERALD = '#0e6b53';

    /**
     * Ícones Lucide (o conjunto da aplicação), copiados de `@lucide/vue` para não depender do Node
     * ao gerar. Traço de 2 numa grelha de 24, como no ecrã.
     *
     * @var array<string, string>
     */
    private const ICONS = [
        'clipboard-check' => '<rect width="8" height="4" x="8" y="2" rx="1" ry="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="m9 14 2 2 4-4"/>',
        'user-round-check' => '<path d="M2 21a8 8 0 0 1 13.292-6"/><circle cx="10" cy="8" r="5"/><path d="m16 19 2 2 4-4"/>',
        'hand-heart' => '<path d="M11 14h2a2 2 0 0 0 0-4h-3c-.6 0-1.1.2-1.4.6L3 16"/><path d="m14.45 13.39 5.05-4.694C20.196 8 21 6.85 21 5.75a2.75 2.75 0 0 0-4.797-1.837.276.276 0 0 1-.406 0A2.75 2.75 0 0 0 11 5.75c0 1.2.802 2.248 1.5 2.946L16 11.95"/><path d="m2 15 6 6"/><path d="m7 20 1.6-1.4c.3-.4.8-.6 1.4-.6h4c1.1 0 2.1-.4 2.8-1.2l4.6-4.4a1 1 0 0 0-2.75-2.91"/>',
        'clock' => '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
        'lock' => '<rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
        'eye-off' => '<path d="M10.733 5.076a10.744 10.744 0 0 1 11.205 6.575 1 1 0 0 1 0 .696 10.747 10.747 0 0 1-1.444 2.49"/><path d="M14.084 14.158a3 3 0 0 1-4.242-4.242"/><path d="M17.479 17.499a10.75 10.75 0 0 1-15.417-5.151 1 1 0 0 1 0-.696 10.75 10.75 0 0 1 4.446-5.143"/><path d="m2 2 20 20"/>',
        'key-round' => '<path d="M2.586 17.414A2 2 0 0 0 2 18.828V21a1 1 0 0 0 1 1h3a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h1a1 1 0 0 0 1-1v-1a1 1 0 0 1 1-1h.172a2 2 0 0 0 1.414-.586l.814-.814a6.5 6.5 0 1 0-4-4z"/><circle cx="16.5" cy="7.5" r=".5" fill="currentColor"/>',
        'layers' => '<path d="M12.83 2.18a2 2 0 0 0-1.66 0L2.6 6.08a1 1 0 0 0 0 1.83l8.58 3.91a2 2 0 0 0 1.66 0l8.58-3.9a1 1 0 0 0 0-1.83z"/><path d="M2 12a1 1 0 0 0 .58.91l8.6 3.91a2 2 0 0 0 1.65 0l8.58-3.9A1 1 0 0 0 22 12"/><path d="M2 17a1 1 0 0 0 .58.91l8.6 3.91a2 2 0 0 0 1.65 0l8.58-3.9A1 1 0 0 0 22 17"/>',
        'shield-check' => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/>',
        'scroll-text' => '<path d="M15 12h-5"/><path d="M15 8h-5"/><path d="M19 17V5a2 2 0 0 0-2-2H4"/><path d="M8 21h12a2 2 0 0 0 2-2v-1a1 1 0 0 0-1-1H11a1 1 0 0 0-1 1v1a2 2 0 1 1-4 0V5a2 2 0 1 0-4 0v2a1 1 0 0 0 1 1h3"/>',
        'link' => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
        'circle-check-big' => '<path d="M21.801 10A10 10 0 1 1 17 3.335"/><path d="m9 11 3 3L22 4"/>',
        'scale' => '<path d="M12 3v18"/><path d="m19 8 3 8a5 5 0 0 1-6 0zV7"/><path d="M3 7h1a17 17 0 0 0 8-2 17 17 0 0 0 8 2h1"/><path d="m5 8 3 8a5 5 0 0 1-6 0zV7"/><path d="M7 21h10"/>',
    ];

    public function __construct(protected DompdfPrinter $printer) {}

    /** Os bytes do PDF. */
    public function render(): string
    {
        return $this->printer->print($this->html(), numberPages: false);
    }

    public function html(): string
    {
        return View::make('documents.school-presentation', [
            'logo' => $this->logo(),
            'icon' => fn (string $name, string $color = self::BLUE): string => $this->icon($name, $color),
            'qr' => $this->qr(self::SITE.'/seguranca'),
            'site' => self::SITE,
            'siteLabel' => (string) preg_replace('~^https?://~', 'www.', self::SITE),
            'contactEmail' => self::CONTACT_EMAIL,
            'updatedOn' => self::updatedOnLabel(),
            'colors' => ['navy' => self::NAVY, 'amber' => self::AMBER, 'blue' => self::BLUE, 'emerald' => self::EMERALD],
        ])->render();
    }

    /** «31 de dezembro de 2026». */
    public static function updatedOnLabel(): string
    {
        $months = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
        [$year, $month, $day] = array_map('intval', explode('-', self::UPDATED_ON));

        return $day.' de '.$months[$month - 1].' de '.$year;
    }

    /** O endereço do ficheiro, com a data da versão para não ficar preso em caches. */
    public static function publicUrl(): string
    {
        return '/'.self::PUBLIC_PATH.'?v='.self::UPDATED_ON;
    }

    public static function publicFile(): string
    {
        return public_path(self::PUBLIC_PATH);
    }

    /**
     * O que as duas páginas do recurso (a pública e a das Configurações) precisam: o endereço do
     * site para as ligações da mensagem, o do PDF e o seu tamanho. Não lê nada sobre quem pede.
     *
     * @return array{siteUrl: string, pdfUrl: string, pdfSize: string|null}
     */
    public static function pageProps(): array
    {
        $file = self::publicFile();
        $bytes = is_file($file) ? filesize($file) : false;

        return [
            'siteUrl' => LandingSeo::canonical(),
            // A data na query: a Cloudflare guarda PDF em cache, e uma folha corrigida tem de chegar logo.
            'pdfUrl' => self::publicUrl(),
            'pdfSize' => $bytes === false ? null : max(1, (int) ceil($bytes / 1024)).' KB',
        ];
    }

    private function icon(string $name, string $color): string
    {
        $inner = str_replace('currentColor', $color, self::ICONS[$name]);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="'.$color.'" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'.$inner.'</svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /** O logótipo por extenso de `AppLogoWordmark.vue`, com o texto no navy da marca. */
    private function logo(): string
    {
        $wordmark = (string) file_get_contents(resource_path('js/components/AppLogoWordmark.vue'));
        preg_match('~<svg[\s\S]*?</svg>~', $wordmark, $match);

        $svg = (string) preg_replace(
            ['~\s:class="[^"]*"~', '~\sv-bind="[^"]*"~', '~\srole="img"~', '~\saria-label="[^"]*"~', '~currentColor~'],
            ['', '', '', '', self::NAVY],
            $match[0] ?? '',
        );

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /** Desenhado aqui, como o QR das autoavaliações (`QrSvg`): nenhum serviço externo. */
    private function qr(string $content): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(240, 2), new SvgImageBackEnd));

        return 'data:image/svg+xml;base64,'.base64_encode(
            $writer->writeString($content, Encoder::DEFAULT_BYTE_MODE_ENCODING, ErrorCorrectionLevel::M()),
        );
    }
}
