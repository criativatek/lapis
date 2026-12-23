/**
 * Ambientes visuais do palco — ilustrações SVG originais, desenhadas em código
 * (porta de `ambientes.js`). Sem imagens externas nem fontes remotas, e tudo
 * estático: nenhum elemento se move durante a contagem.
 *
 * O SVG é gerado aqui, a partir de constantes, e nunca leva texto do
 * utilizador — por isso pode ser posto com `v-html`.
 */

export type AmbientId =
    | 'minimal'
    | 'biblioteca'
    | 'natureza'
    | 'classico'
    | 'marcador'
    | 'imaginacao'
    | 'noite';

export type Ambient = {
    id: AmbientId;
    name: string;
    description: string;
    tone: 'claro' | 'escuro';
    background: () => string;
};

/** Gerador pseudoaleatório determinístico: o mesmo ambiente desenha-se sempre igual. */
const seeded = (initial: number) => {
    let seed = initial;

    return () => {
        seed |= 0;
        seed = (seed + 0x6d2b79f5) | 0;
        let value = Math.imul(seed ^ (seed >>> 15), 1 | seed);

        value = (value + Math.imul(value ^ (value >>> 7), 61 | value)) ^ value;

        return ((value ^ (value >>> 14)) >>> 0) / 4294967296;
    };
};

const svg = (body: string, defs = '') =>
    `<svg class="bg-svg" viewBox="0 0 1600 900" preserveAspectRatio="xMidYMid slice" aria-hidden="true" focusable="false"><defs>${defs}</defs>${body}</svg>`;

/** Biblioteca: parede quente, luz de candeeiro e uma estante baixa de madeira. */
function biblioteca(): string {
    const random = seeded(7);
    const colours = [
        '#A9604A',
        '#7C8B5A',
        '#34496E',
        '#C99A45',
        '#6E4A63',
        '#3F7A78',
        '#8C6F4E',
        '#B98A6A',
        '#55657F',
    ];
    let books = '';
    const shelf = (base: number, height: number) => {
        let x = 40;

        while (x < 1560) {
            const width = 22 + random() * 26;
            const bookHeight = height * (0.7 + random() * 0.3);
            const colour = colours[Math.floor(random() * colours.length)];

            if (random() < 0.06) {
                books += `<rect x="${x + 4}" y="${base - bookHeight * 0.92}" width="${bookHeight * 0.92}" height="${width}" fill="${colour}" opacity=".92" transform="rotate(-8 ${x} ${base})"/>`;
                x += bookHeight * 0.5;
                continue;
            }

            books += `<rect x="${x}" y="${base - bookHeight}" width="${width}" height="${bookHeight}" rx="2" fill="${colour}"/>`;

            if (random() < 0.55) {
                books += `<rect x="${x + 3}" y="${base - bookHeight * 0.78}" width="${width - 6}" height="3" fill="#F3E6CF" opacity=".55"/><rect x="${x + 3}" y="${base - bookHeight * 0.72}" width="${width - 6}" height="2" fill="#F3E6CF" opacity=".4"/>`;
            }

            x += width + 2 + (random() < 0.12 ? 18 : 0);
        }
    };

    shelf(836, 128);

    const defs = `<linearGradient id="bw" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#F7EDDB"/><stop offset="1" stop-color="#EEDDBF"/></linearGradient>
      <radialGradient id="bl" cx=".5" cy=".38" r=".6"><stop offset="0" stop-color="#FFF8E8" stop-opacity=".9"/><stop offset="1" stop-color="#FFF8E8" stop-opacity="0"/></radialGradient>
      <linearGradient id="bs" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#5E4128"/><stop offset="1" stop-color="#6E4D30"/></linearGradient>`;
    const body = `<rect width="1600" height="900" fill="url(#bw)"/><rect width="1600" height="900" fill="url(#bl)"/>
      <rect x="0" y="688" width="1600" height="160" fill="url(#bs)"/>
      <g opacity=".86">${books}</g>
      <rect x="0" y="680" width="1600" height="10" fill="#8A5E3A"/>
      <rect x="0" y="836" width="1600" height="64" fill="#7A5434"/><rect x="0" y="836" width="1600" height="5" fill="#94683F"/>`;

    return svg(body, defs);
}

/** Natureza: amanhecer suave, colinas em camadas, árvores e um banco com um livro. */
function natureza(): string {
    const random = seeded(21);
    let trees = '';

    (
        [
            [1180, 640, 1.2],
            [1300, 660, 0.9],
            [1395, 632, 1.4],
            [1500, 668, 1],
            [140, 690, 0.8],
            [230, 676, 1.05],
        ] as const
    ).forEach(([x, y, scale]) => {
        trees += `<g transform="translate(${x} ${y}) scale(${scale})"><rect x="-5" y="-10" width="10" height="70" fill="#4E6B57"/><ellipse cx="0" cy="-60" rx="56" ry="70" fill="#5E8569"/><ellipse cx="-22" cy="-40" rx="34" ry="40" fill="#557A60"/></g>`;
    });

    let grass = '';

    for (let index = 0; index < 60; index++) {
        const x = random() * 1600;

        grass += `<path d="M${x} 900q4 -${18 + random() * 20} ${8 + random() * 6} -${28 + random() * 22}" stroke="#5B8569" stroke-width="2" fill="none" opacity=".5"/>`;
    }

    const defs = `<linearGradient id="ns" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#E4EEF0"/><stop offset=".62" stop-color="#F6EEDC"/><stop offset="1" stop-color="#F3E4C4"/></linearGradient>`;
    const body = `<rect width="1600" height="900" fill="url(#ns)"/>
      <circle cx="1210" cy="520" r="96" fill="#FBE7BC" opacity=".8"/>
      <path d="M0 610 C 260 540 470 590 700 560 S 1180 520 1600 575 V900H0Z" fill="#C7D8CC"/>
      <path d="M0 660 C 300 610 520 670 820 636 S 1300 610 1600 650 V900H0Z" fill="#A6C3B1"/>
      ${trees}
      <path d="M0 735 C 380 700 760 742 1100 716 S 1450 706 1600 724 V900H0Z" fill="#82A68E"/>
      <path d="M0 800 C 400 780 900 812 1600 790 V900H0Z" fill="#6E9A7E"/>
      ${grass}
      <g transform="translate(320 752)" opacity=".85"><rect x="0" y="0" width="150" height="9" rx="3" fill="#6B4A2E"/><rect x="10" y="9" width="7" height="34" fill="#5A3E26"/><rect x="133" y="9" width="7" height="34" fill="#5A3E26"/>
        <path d="M52 -2 q20 -12 23 0 q3 -12 23 0 v4 h-46z" fill="#FFFDF6" stroke="#B8A98A" stroke-width="1.2"/></g>`;

    return svg(body, defs);
}

/** Imaginação: noite azul, estrelas fixas e um caminho de luz a nascer de um livro. */
function imaginacao(): string {
    const random = seeded(99);
    let stars = '';

    for (let index = 0; index < 170; index++) {
        const x = random() * 1600;
        const y = random() * 640;
        const size = random() < 0.08 ? 2.4 : 0.6 + random() * 1.2;

        stars += `<circle cx="${x.toFixed(1)}" cy="${y.toFixed(1)}" r="${size.toFixed(2)}" fill="#F3EFE4" opacity="${(0.25 + random() * 0.6).toFixed(2)}"/>`;
    }

    let path = '';

    // O caminho de luz sai do livro para a direita e sobe até à lua, longe do texto.
    for (let index = 0; index < 30; index++) {
        const t = index / 29;
        const u = 1 - t;
        const x = u * u * 900 + 2 * u * t * 1540 + t * t * 1395;
        const y = u * u * 792 + 2 * u * t * 770 + t * t * 285;

        path += `<circle cx="${x.toFixed(1)}" cy="${y.toFixed(1)}" r="${(3.6 - t * 2.2).toFixed(2)}" fill="#F4BB57" opacity="${(0.85 - t * 0.5).toFixed(2)}"/>`;
    }

    const constellation = [
        [150, 210],
        [220, 168],
        [290, 196],
        [352, 150],
    ]
        .map(([x, y]) => `<circle cx="${x}" cy="${y}" r="2.6"/>`)
        .join('');
    const defs = `<linearGradient id="is" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#0E1730"/><stop offset="1" stop-color="#1D2C52"/></linearGradient>
      <radialGradient id="ig" cx=".5" cy=".9" r=".5"><stop offset="0" stop-color="#F4BB57" stop-opacity=".22"/><stop offset="1" stop-color="#F4BB57" stop-opacity="0"/></radialGradient>`;
    const body = `<rect width="1600" height="900" fill="url(#is)"/>${stars}<rect width="1600" height="900" fill="url(#ig)"/>
      <path d="M1340 150a62 62 0 1 0 50 96a50 50 0 1 1 -50 -96z" fill="#F3EFE4" opacity=".85"/>
      <g opacity=".4" stroke="#F3EFE4" stroke-width="1" fill="none"><path d="M150 210 L220 168 L290 196 L352 150"/></g><g fill="#F3EFE4">${constellation}</g>
      ${path}
      <g transform="translate(800 812)"><path d="M0 -6 C -120 -46 -260 -40 -360 -6 L-360 40 C -260 8 -120 4 0 40Z" fill="#E9E3D2"/><path d="M0 -6 C 120 -46 260 -40 360 -6 L360 40 C 260 8 120 4 0 40Z" fill="#F3EFE4"/>
        <path d="M0 -6 V40" stroke="#B9B09A" stroke-width="2"/>
        <g stroke="#C7BFA9" stroke-width="2" opacity=".7"><path d="M-300 6 C-220 -14 -120 -16 -40 6"/><path d="M-300 20 C-220 0 -120 -2 -40 20"/><path d="M40 6 C120 -16 220 -14 300 6"/><path d="M40 20 C120 -2 220 0 300 20"/></g></g>`;

    return svg(body, defs);
}

/** Minimalista: papel liso. Só tipografia. */
const minimal = () => svg('<rect width="1600" height="900" fill="#FAF8F2"/>');

/** Minimalista escuro, para sala escurecida. */
const noite = () => svg('<rect width="1600" height="900" fill="#0F1626"/>');

/** Clássico literário: papel envelhecido, margens filetadas. */
function classico(): string {
    const random = seeded(5);
    let fibres = '';

    for (let index = 0; index < 140; index++) {
        const x = random() * 1600;
        const y = random() * 900;
        const length = 8 + random() * 24;

        fibres += `<path d="M${x.toFixed(0)} ${y.toFixed(0)}l${length.toFixed(0)} ${(random() * 4 - 2).toFixed(1)}" stroke="#B7A27C" stroke-width=".8" opacity="${(0.1 + random() * 0.18).toFixed(2)}"/>`;
    }

    const defs = `<radialGradient id="cp" cx=".5" cy=".45" r=".75"><stop offset="0" stop-color="#F7F0DF"/><stop offset="1" stop-color="#E8DCBF"/></radialGradient>`;
    const body = `<rect width="1600" height="900" fill="url(#cp)"/>${fibres}
      <rect x="70" y="56" width="1460" height="788" fill="none" stroke="#7A6A4F" stroke-width="1.5" opacity=".55"/>
      <rect x="82" y="68" width="1436" height="764" fill="none" stroke="#7A6A4F" stroke-width=".8" opacity=".45"/>`;

    return svg(body, defs);
}

/**
 * Marcador: um livro aberto em página dupla; a fita âmbar (exceção aprovada)
 * desce sobre a lombada e encurta devagar com o tempo.
 */
function marcador(): string {
    const defs = `<linearGradient id="mg" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#000" stop-opacity="0"/><stop offset=".47" stop-color="#000" stop-opacity="0"/><stop offset=".5" stop-color="#000" stop-opacity=".09"/><stop offset=".53" stop-color="#000" stop-opacity="0"/></linearGradient>`;
    const body = `<rect width="1600" height="900" fill="#E7ECF3"/>
      <g><path d="M90 92 Q 440 66 800 104 V 852 Q 440 812 90 836Z" fill="#FFFDF8"/><path d="M1510 92 Q 1160 66 800 104 V 852 Q 1160 812 1510 836Z" fill="#FFFEFA"/>
      <rect x="90" y="66" width="1420" height="790" fill="url(#mg)"/>
      <path d="M90 836 Q 440 812 800 852 Q 1160 812 1510 836 L1510 846 Q 1160 824 800 864 Q 440 824 90 846Z" fill="#D4DBE6"/></g>`;

    return svg(body, defs);
}

export const AMBIENTS: Ambient[] = [
    {
        id: 'minimal',
        name: 'Minimalista',
        description:
            'Papel liso e tipografia. A máxima legibilidade, em sala iluminada.',
        tone: 'claro',
        background: minimal,
    },
    {
        id: 'biblioteca',
        name: 'Biblioteca',
        description:
            'Parede quente, luz de candeeiro e uma estante de madeira.',
        tone: 'claro',
        background: biblioteca,
    },
    {
        id: 'natureza',
        name: 'Natureza',
        description:
            'Amanhecer sereno, colinas, árvores e um banco com um livro.',
        tone: 'claro',
        background: natureza,
    },
    {
        id: 'classico',
        name: 'Clássico literário',
        description: 'Papel antigo, filetes e tipografia editorial com serifa.',
        tone: 'claro',
        background: classico,
    },
    {
        id: 'marcador',
        name: 'Marcador',
        description:
            'Página dupla; uma fita de marcador mostra o tempo que falta.',
        tone: 'claro',
        background: marcador,
    },
    {
        id: 'imaginacao',
        name: 'Imaginação',
        description:
            'Noite azul, estrelas fixas e um caminho de luz a nascer de um livro. Para sala escurecida.',
        tone: 'escuro',
        background: imaginacao,
    },
    {
        id: 'noite',
        name: 'Minimalista escuro',
        description: 'A versão escura do minimalista, para sala escurecida.',
        tone: 'escuro',
        background: noite,
    },
];

/** Os quatro em destaque; os restantes ficam atrás de «Mais ambientes». */
export const FEATURED_AMBIENTS: AmbientId[] = [
    'biblioteca',
    'marcador',
    'imaginacao',
    'minimal',
];

export const MORE_AMBIENTS: AmbientId[] = ['natureza', 'classico', 'noite'];

export function isAmbientId(value: unknown): value is AmbientId {
    return AMBIENTS.some((ambient) => ambient.id === value);
}

export function findAmbient(id: string | null | undefined): Ambient {
    return AMBIENTS.find((ambient) => ambient.id === id) ?? AMBIENTS[0];
}

const cache = new Map<AmbientId, string>();

/**
 * O SVG de fundo de um ambiente (desenhado uma vez por ambiente). Os ids dos
 * gradientes levam o prefixo da instância (`instance`), para que a miniatura
 * das Preferências e o palco nunca partilhem um `id` no mesmo documento.
 */
export function ambientBackground(
    id: string | null | undefined,
    instance = 'amb',
): string {
    const ambient = findAmbient(id);
    let markup = cache.get(ambient.id);

    if (!markup) {
        markup = ambient.background();
        cache.set(ambient.id, markup);
    }

    const prefix = `${instance.replace(/[^A-Za-z0-9_-]/g, '')}-${ambient.id}-`;

    return markup
        .replace(/\bid="([^"]+)"/g, `id="${prefix}$1"`)
        .replace(/url\(#([^)]+)\)/g, `url(#${prefix}$1)`);
}
