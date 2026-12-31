{{--
    A apresentação institucional do LÁPISPRO (uma folha A4 vertical), impressa pelo dompdf.
    Fonte do ficheiro estático em public/documentos — ver SchoolPresentationPdf. Depois de editar:
    `php artisan lapis:school-presentation-pdf` e rever a folha.

    CSS 2.1 e tabelas, que é o que o dompdf compõe; sem flexbox nem grelha. Cores com contraste
    suficiente para se ler também numa impressão a preto e branco: o texto é sempre escuro, as
    cores ficam nos ícones, nos filetes e nos fundos claros.
--}}
<!DOCTYPE html>
<html lang="pt-PT">
<head>
    <meta charset="utf-8">
    <title>LÁPISPRO — Tecnologia ao serviço da qualidade da educação</title>
    <meta name="author" content="HORIZONLEVEL, LDA.">
    <meta name="subject" content="Apresentação institucional do LÁPISPRO">
    <style>
        @page { margin: 12mm 14mm 11mm 14mm; }
        * { box-sizing: border-box; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1f2937; font-size: 8.1pt; line-height: 1.3; margin: 0; }
        a { color: {{ $colors['blue'] }}; text-decoration: none; }
        table { border-collapse: collapse; width: 100%; }
        td { vertical-align: top; padding: 0; }
        p { margin: 0; }
        .eyebrow { font-size: 7pt; letter-spacing: 0.9pt; text-transform: uppercase; color: #4b5563; font-weight: bold; }
        .rule { height: 1.1mm; width: 22mm; background: {{ $colors['amber'] }}; }
        h1 { font-size: 17.6pt; line-height: 1.15; color: {{ $colors['navy'] }}; margin: 0; font-weight: bold; letter-spacing: -0.2pt; }
        .subtitle { font-size: 9.7pt; line-height: 1.3; color: #334155; margin-top: 1.8mm; }
        .lead { font-size: 8.9pt; line-height: 1.4; color: #1f2937; }
        h2 { font-size: 10.6pt; color: {{ $colors['navy'] }}; margin: 0; font-weight: bold; }
        h3 { font-size: 9.2pt; color: {{ $colors['navy'] }}; margin: 0 0 0.8mm 0; font-weight: bold; }
        .disc { width: 9mm; height: 9mm; border-radius: 4.5mm; background: #e8efff; text-align: center; }
        .disc img { width: 4.8mm; height: 4.8mm; margin-top: 2.1mm; }
        .benefit { padding: 0 0 3.4mm 0; }
        .benefit-text { padding-left: 3mm; }
        .security { background: #edf6f1; border-radius: 3mm; padding: 3.6mm 5mm 1.2mm 5mm; }
        .security h2 { color: #0b4f3e; }
        .measure { padding: 0 0 2.2mm 0; }
        .measure img { width: 4.2mm; height: 4.2mm; }
        .measure-text { padding-left: 2.4mm; }
        .measure strong { color: #0b3d30; }
        .panel { border: 0.3mm solid #dbe2ea; border-radius: 3mm; padding: 3.2mm 4mm; }
        .muted { color: #475569; }
        .links td { padding: 0 0 0.9mm 0; }
        .footer { border-top: 0.3mm solid #dbe2ea; padding-top: 2.6mm; font-size: 7.4pt; color: #475569; }
        .slogan { color: {{ $colors['navy'] }}; font-weight: bold; }
    </style>
</head>
<body>

    {{-- Cabeçalho: o logótipo oficial e a natureza do documento. --}}
    <table>
        <tr>
            <td style="width: 60%;"><img src="{{ $logo }}" alt="LÁPISPRO" style="height: 8.2mm;"></td>
            <td style="text-align: right; padding-top: 2.2mm;"><span class="eyebrow">Apresentação institucional</span></td>
        </tr>
    </table>

    <div style="margin-top: 6mm;">
        <div class="rule"></div>
        <h1 style="margin-top: 3mm;">Tecnologia ao serviço da qualidade da educação</h1>
        <p class="subtitle">Organização, avaliação e acompanhamento pedagógico numa plataforma desenvolvida para professores.</p>
    </div>

    <p class="lead" style="margin-top: 4mm;">
        O LÁPISPRO é uma plataforma portuguesa que reúne, num único lugar, o trabalho do professor com cada
        turma e com cada aluno. Apoia-o com informação clara e rigorosa; as decisões pedagógicas pertencem-lhe
        sempre.
    </p>

    {{-- Os quatro benefícios, em duas colunas. --}}
    <table style="margin-top: 5mm;">
        @foreach ([
            [
                ['clipboard-check', 'Avaliação mais fundamentada', 'Domínios, ponderações e instrumentos segundo os critérios de avaliação da escola. A plataforma calcula e propõe; o professor atribui a classificação.'],
                ['user-round-check', 'Acompanhamento individualizado', 'A evolução de cada aluno, os registos pedagógicos e as estratégias de intervenção reunidos, para identificar atempadamente as dificuldades.'],
            ],
            [
                ['hand-heart', 'Inclusão e diferenciação pedagógica', 'Medidas de suporte à aprendizagem e à inclusão por aluno, com o respetivo nível, e acompanhamento das estratégias diferenciadas.'],
                ['clock', 'Mais tempo para ensinar', 'Cálculos, pautas e relatórios preparados a partir do que já foi registado, sem refazer contas à mão.'],
            ],
        ] as $row)
            <tr>
                @foreach ($row as $index => [$iconName, $title, $body])
                    <td style="width: 50%; {{ $index === 0 ? 'padding-right: 4mm;' : 'padding-left: 4mm;' }}">
                        <table class="benefit">
                            <tr>
                                <td style="width: 9mm;"><div class="disc"><img src="{{ $icon($iconName) }}" alt=""></div></td>
                                <td class="benefit-text">
                                    <h3>{{ $title }}</h3>
                                    <p>{{ $body }}</p>
                                </td>
                            </tr>
                        </table>
                    </td>
                @endforeach
            </tr>
        @endforeach
    </table>

    {{-- Segurança: só o que a Política de Privacidade («Segurança») e o código sustentam. --}}
    <div class="security" style="margin-top: 1.6mm;">
        <table>
            <tr>
                <td style="width: 6.5mm; padding-top: 0.6mm;"><img src="{{ $icon('shield-check', $colors['emerald']) }}" alt="" style="width: 5.2mm; height: 5.2mm;"></td>
                <td style="padding-left: 1.6mm; padding-top: 1.2mm;"><h2>Segurança e privacidade desde a conceção</h2></td>
            </tr>
        </table>
        <p style="margin: 1.4mm 0 2.4mm 0;" class="muted">Os dados dos alunos, em grande parte menores, são protegidos pela própria arquitetura da plataforma.</p>
        <table>
            @foreach ([
                [
                    ['lock', 'Cifragem', 'A ficha de identificação do aluno guarda o nome e o número de processo cifrados, numa tabela separada; o acesso usa HTTPS.'],
                    ['eye-off', 'Pseudonimização', 'Antes de um pedido de IA, os nomes de alunos que a aplicação reconhece são substituídos; no texto escrito à mão, a deteção não é infalível.'],
                ],
                [
                    ['key-round', 'Controlo de acessos', 'As autorizações são verificadas no servidor, não apenas na interface.'],
                    ['layers', 'Separação dos dados', 'Cada organização só acede aos seus próprios dados; a separação é imposta no servidor.'],
                ],
                [
                    ['shield-check', 'Autenticação de dois fatores', 'Disponível em todas as contas, tal como as chaves de acesso (passkeys).'],
                    ['scroll-text', 'Rastreabilidade', 'As operações relevantes ficam registadas, com indicação do autor e da data, incluindo o acesso técnico da nossa equipa.'],
                ],
            ] as $row)
                <tr>
                    @foreach ($row as $index => [$iconName, $title, $body])
                        <td style="width: 50%; {{ $index === 0 ? 'padding-right: 4mm;' : 'padding-left: 4mm;' }}">
                            <table class="measure">
                                <tr>
                                    <td style="width: 4.4mm; padding-top: 0.3mm;"><img src="{{ $icon($iconName, $colors['emerald']) }}" alt=""></td>
                                    <td class="measure-text"><strong>{{ $title }}.</strong> {{ $body }}</td>
                                </tr>
                            </table>
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </table>
    </div>

    {{-- IA responsável e utilização, lado a lado; células de uma só linha de tabela, com a mesma altura. --}}
    <table style="margin-top: 1.4mm; border-collapse: separate; border-spacing: 0 2.2mm;">
        <tr>
            <td class="panel" style="width: 48.6%;">
                <h3><img src="{{ $icon('scale', $colors['navy']) }}" alt="" style="width: 3.8mm; height: 3.8mm; vertical-align: -0.6mm;"> &nbsp;IA responsável</h3>
                <p>As funcionalidades de inteligência artificial, quando disponíveis, destinam-se a apoiar o trabalho do professor, respeitando mecanismos de proteção e minimização dos dados. A responsabilidade pelas decisões pedagógicas e pela atribuição das classificações permanece sempre no professor.</p>
            </td>
            <td style="width: 2.8%;"></td>
            <td class="panel" style="width: 48.6%;">
                <h3><img src="{{ $icon('circle-check-big', $colors['navy']) }}" alt="" style="width: 3.8mm; height: 3.8mm; vertical-align: -0.6mm;"> &nbsp;Sem encargos para a escola</h3>
                <p>Cada professor utiliza a plataforma por iniciativa própria. O plano Base é gratuito; o plano Pro, opcional, é subscrito pelo próprio professor. Uma modalidade institucional para escolas e agrupamentos está em preparação e ainda não está disponível para adesão.</p>
            </td>
        </tr>
    </table>

    {{-- Saber mais: ligações clicáveis e o QR para a página de segurança. --}}
    <table style="margin-top: 2.6mm;">
        <tr>
            <td style="padding-right: 6mm;">
                <h3>Para saber mais</h3>
                <table class="links" style="margin-top: 1.2mm;">
                    @foreach ([
                        ['Segurança e proteção de dados', '/seguranca'],
                        ['Política de Privacidade', '/privacidade'],
                        ['Acordo de Tratamento de Dados', '/tratamento-de-dados'],
                    ] as [$label, $path])
                        <tr>
                            <td style="width: 4.4mm; padding-top: 0.7mm;"><img src="{{ $icon('link') }}" alt="" style="width: 3.2mm; height: 3.2mm;"></td>
                            <td><a href="{{ $site.$path }}">{{ $label }}</a> <span class="muted">— {{ preg_replace('~^https?://~', '', $site.$path) }}</span></td>
                        </tr>
                    @endforeach
                </table>
            </td>
            <td style="width: 34mm; text-align: center;">
                <a href="{{ $site }}/seguranca"><img src="{{ $qr }}" alt="Código QR para {{ $site }}/seguranca" style="width: 18.5mm; height: 18.5mm;"></a>
                <p style="font-size: 7pt; line-height: 1.25; margin-top: 0.6mm;" class="muted">Segurança e<br>proteção de dados</p>
            </td>
        </tr>
    </table>

    {{-- Rodapé. --}}
    <div class="footer" style="margin-top: 3.6mm;">
        <table>
            <tr>
                <td>
                    <span class="slogan">LÁPISPRO</span> — A tecnologia apoia. O professor transforma.<br>
                    HORIZONLEVEL, LDA. · <a href="{{ $site }}">{{ $siteLabel }}</a> · <a href="mailto:{{ $contactEmail }}">{{ $contactEmail }}</a>
                </td>
                <td style="text-align: right; width: 38%; vertical-align: bottom;">Atualizado a {{ $updatedOn }}</td>
            </tr>
        </table>
    </div>

</body>
</html>
