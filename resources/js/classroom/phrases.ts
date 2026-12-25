/**
 * Biblioteca local de frases da Sala de Aula (porta de `frases.js`, protótipo
 * validado a 23/12/2026).
 *
 * As marcadas com `origin: 'responsavel'` foram dadas pelo responsável pelo
 * produto como exemplo do estilo pretendido; as restantes são originais.
 * Nenhuma é citação nem é atribuída a um autor. Quando a mensagem se dirige à
 * turma, usa o plural; dois exemplos foram adaptados e o texto dele fica em
 * `original`.
 *
 * Uma frase com `durationMinutes` (L007, «Dez minutos de leitura…») só
 * aparece numa sessão com essa duração.
 */

export type PhraseCategory =
    | 'leitura'
    | 'encerramento'
    | 'estudo'
    | 'concentracao'
    | 'criatividade'
    | 'colaboracao'
    | 'experimentacao'
    | 'debate'
    | 'avaliacao';

export type Phrase = {
    id: string;
    category: PhraseCategory;
    text: string;
    origin: 'responsavel' | 'original' | 'professor';
    original?: string;
    durationMinutes?: number;
};

export const PHRASE_CATEGORIES: Record<PhraseCategory, string> = {
    leitura: 'Leitura',
    encerramento: 'Encerramento',
    estudo: 'Estudo',
    concentracao: 'Concentração',
    criatividade: 'Escrita e criatividade',
    colaboracao: 'Colaboração',
    experimentacao: 'Experimentação e problemas',
    debate: 'Debate e oralidade',
    avaliacao: 'Avaliação',
};

export const THANKS = {
    leitura: [
        'Obrigad{o} por este momento de leitura.',
        'Obrigad{o} por esta viagem entre palavras.',
        'Terminou o tempo de leitura.',
    ],
    geral: [
        'Tempo terminado.',
        'Obrigad{o} pelo vosso trabalho.',
        'Chegámos ao fim deste momento.',
    ],
} as const;

export const PHRASES: Phrase[] = [
    {
        id: 'L001',
        category: 'leitura',
        text: 'Ler é descobrir novos mundos.',
        origin: 'responsavel',
    },
    {
        id: 'L002',
        category: 'leitura',
        text: 'Há viagens que começam quando abrimos um livro.',
        origin: 'responsavel',
    },
    {
        id: 'L003',
        category: 'leitura',
        text: 'Os livros levam-nos a lugares onde os pés nunca chegarão.',
        origin: 'responsavel',
    },
    {
        id: 'L004',
        category: 'leitura',
        text: 'Cada página é uma porta que se abre.',
        origin: 'responsavel',
    },
    {
        id: 'L005',
        category: 'leitura',
        text: 'Há histórias que continuam dentro de nós depois de fecharmos o livro.',
        origin: 'responsavel',
    },
    {
        id: 'L006',
        category: 'leitura',
        text: 'O silêncio também pode estar cheio de aventuras.',
        origin: 'responsavel',
    },
    {
        id: 'L007',
        category: 'leitura',
        text: 'Dez minutos de leitura, mil possibilidades de descoberta.',
        origin: 'responsavel',
        durationMinutes: 10,
    },
    {
        id: 'L008',
        category: 'leitura',
        text: 'Hoje, deixem a imaginação escolher o destino.',
        origin: 'responsavel',
        original: 'Hoje, deixa a imaginação escolher o destino.',
    },
    {
        id: 'L009',
        category: 'leitura',
        text: 'Uma frase de cada vez, a história vai-se construindo.',
        origin: 'original',
    },
    {
        id: 'L010',
        category: 'leitura',
        text: 'Entre duas linhas cabe, às vezes, um mundo inteiro.',
        origin: 'original',
    },
    {
        id: 'L011',
        category: 'leitura',
        text: 'Cada leitor encontra no mesmo livro uma história diferente.',
        origin: 'original',
    },
    {
        id: 'L012',
        category: 'leitura',
        text: 'Ler devagar também é ler bem.',
        origin: 'original',
    },
    {
        id: 'L013',
        category: 'leitura',
        text: 'As palavras esperam por nós com toda a paciência.',
        origin: 'original',
    },
    {
        id: 'L014',
        category: 'leitura',
        text: 'Há personagens que se tornam companhia.',
        origin: 'original',
    },
    {
        id: 'L015',
        category: 'leitura',
        text: 'Um livro aberto é uma conversa em voz baixa.',
        origin: 'original',
    },
    {
        id: 'L016',
        category: 'leitura',
        text: 'Agora, o tempo é do livro e de quem o lê.',
        origin: 'original',
    },
    {
        id: 'L017',
        category: 'leitura',
        text: 'Quem lê empresta os olhos a outras vidas.',
        origin: 'original',
    },
    {
        id: 'L018',
        category: 'leitura',
        text: 'O mapa desta viagem está nas vossas mãos.',
        origin: 'original',
    },
    {
        id: 'L019',
        category: 'leitura',
        text: 'Às vezes, uma única frase muda o resto do dia.',
        origin: 'original',
    },
    {
        id: 'L020',
        category: 'leitura',
        text: 'Ler é escutar alguém que escreveu a pensar em nós.',
        origin: 'original',
    },
    {
        id: 'L021',
        category: 'leitura',
        text: 'Há lugares que só existem enquanto alguém os lê.',
        origin: 'original',
    },
    {
        id: 'L022',
        category: 'leitura',
        text: 'Nesta sala, cada livro abre uma janela diferente.',
        origin: 'original',
    },
    {
        id: 'L023',
        category: 'leitura',
        text: 'Não é preciso pressa para chegar ao fim de uma boa história.',
        origin: 'original',
    },
    {
        id: 'L024',
        category: 'leitura',
        text: 'As páginas viram-se; a curiosidade fica.',
        origin: 'original',
    },
    {
        id: 'L025',
        category: 'leitura',
        text: 'Um capítulo de cada vez, o caminho faz-se.',
        origin: 'original',
    },
    {
        id: 'L026',
        category: 'leitura',
        text: 'Há perguntas que só um livro sabe fazer.',
        origin: 'original',
    },
    {
        id: 'L027',
        category: 'leitura',
        text: 'Ler também é imaginar o que não está escrito.',
        origin: 'original',
    },
    {
        id: 'L028',
        category: 'leitura',
        text: 'Cada livro guarda uma voz à espera de ser ouvida.',
        origin: 'original',
    },
    {
        id: 'L029',
        category: 'leitura',
        text: 'Este é um bom momento para se perderem numa história.',
        origin: 'original',
    },
    {
        id: 'L030',
        category: 'leitura',
        text: 'A leitura é uma viagem sem bilhete nem bagagem.',
        origin: 'original',
    },
    {
        id: 'L031',
        category: 'leitura',
        text: 'Atrás de cada palavra pode esconder-se uma surpresa.',
        origin: 'original',
    },
    {
        id: 'L032',
        category: 'leitura',
        text: 'Ler é olhar o mundo com outros olhos.',
        origin: 'original',
    },
    {
        id: 'L033',
        category: 'leitura',
        text: 'Algumas histórias só se revelam a quem as lê com calma.',
        origin: 'original',
    },
    {
        id: 'L034',
        category: 'leitura',
        text: 'Há livros que nos ensinam a reparar nas pequenas coisas.',
        origin: 'original',
    },
    {
        id: 'L035',
        category: 'leitura',
        text: 'O livro que têm nas mãos já viajou muito para chegar até aqui.',
        origin: 'original',
    },
    {
        id: 'L036',
        category: 'leitura',
        text: 'Cada leitura deixa um rasto, mesmo quando não damos por isso.',
        origin: 'original',
    },
    {
        id: 'L037',
        category: 'leitura',
        text: 'Ler é dar tempo às palavras para crescerem.',
        origin: 'original',
    },
    {
        id: 'L038',
        category: 'leitura',
        text: 'Entre o início e o fim de uma página, tudo pode acontecer.',
        origin: 'original',
    },
    {
        id: 'L039',
        category: 'leitura',
        text: 'Uma história bem lida é uma história vivida duas vezes.',
        origin: 'original',
    },
    {
        id: 'L040',
        category: 'leitura',
        text: 'A imaginação trabalha melhor em silêncio.',
        origin: 'original',
    },
    {
        id: 'L041',
        category: 'leitura',
        text: 'Quem lê nunca está verdadeiramente sozinho.',
        origin: 'original',
    },
    {
        id: 'L042',
        category: 'leitura',
        text: 'Hoje, que personagem vos vai fazer companhia?',
        origin: 'original',
    },
    {
        id: 'L043',
        category: 'leitura',
        text: 'As melhores descobertas acontecem quando viramos a página.',
        origin: 'original',
    },
    {
        id: 'L044',
        category: 'leitura',
        text: 'Um livro é um lugar onde se pode sempre voltar.',
        origin: 'original',
    },
    {
        id: 'L045',
        category: 'leitura',
        text: 'Ler é aprender a ouvir com os olhos.',
        origin: 'original',
    },
    {
        id: 'L046',
        category: 'leitura',
        text: 'Cada livro tem o seu ritmo; encontrem o vosso.',
        origin: 'original',
    },
    {
        id: 'L047',
        category: 'leitura',
        text: 'Há mundos inteiros escondidos em poucas páginas.',
        origin: 'original',
    },
    {
        id: 'L048',
        category: 'leitura',
        text: 'A leitura começa nas palavras e continua no pensamento.',
        origin: 'original',
    },
    {
        id: 'L049',
        category: 'leitura',
        text: 'Há livros que se leem e livros que nos leem a nós.',
        origin: 'original',
    },
    {
        id: 'L050',
        category: 'leitura',
        text: 'Deixem que a história vos leve, sem pressa.',
        origin: 'original',
    },
    {
        id: 'L051',
        category: 'leitura',
        text: 'Os livros guardam tempos e lugares que não vimos.',
        origin: 'original',
    },
    {
        id: 'L052',
        category: 'leitura',
        text: 'Uma página lida é um pequeno passo para longe e para dentro.',
        origin: 'original',
    },
    {
        id: 'L053',
        category: 'leitura',
        text: 'Na leitura, cada um escolhe o seu caminho.',
        origin: 'original',
    },
    {
        id: 'L054',
        category: 'leitura',
        text: 'Ler é conversar com quem viveu antes de nós.',
        origin: 'original',
    },
    {
        id: 'L055',
        category: 'leitura',
        text: 'O que hoje lerem pode acompanhar-vos durante muito tempo.',
        origin: 'original',
    },
    {
        id: 'L056',
        category: 'leitura',
        text: 'Há palavras que pedem para ser lidas duas vezes.',
        origin: 'original',
    },
    {
        id: 'L057',
        category: 'leitura',
        text: 'Uma boa história começa sempre por uma primeira linha.',
        origin: 'original',
    },
    {
        id: 'L058',
        category: 'leitura',
        text: 'A curiosidade é o melhor marcador de livros.',
        origin: 'original',
    },
    {
        id: 'L059',
        category: 'leitura',
        text: 'Num livro, até o silêncio tem significado.',
        origin: 'original',
    },
    {
        id: 'L060',
        category: 'leitura',
        text: 'Ler é deixar entrar outras vozes na nossa cabeça.',
        origin: 'original',
    },
    {
        id: 'L061',
        category: 'leitura',
        text: 'Há livros que nos encontram no momento certo.',
        origin: 'original',
    },
    {
        id: 'L062',
        category: 'leitura',
        text: 'Por estes minutos, o mundo pode esperar.',
        origin: 'original',
    },
    {
        id: 'L063',
        category: 'leitura',
        text: 'A leitura é um passeio que se faz por dentro.',
        origin: 'original',
    },
    {
        id: 'L064',
        category: 'leitura',
        text: 'Os livros não têm pressa; nós também não.',
        origin: 'original',
    },
    {
        id: 'L065',
        category: 'leitura',
        text: 'Quem lê aprende a imaginar o que ainda não existe.',
        origin: 'original',
    },
    {
        id: 'L066',
        category: 'leitura',
        text: 'Toda a história tem um lugar à vossa espera.',
        origin: 'original',
    },
    {
        id: 'L067',
        category: 'leitura',
        text: 'Ler é guardar paisagens que ninguém fotografou.',
        origin: 'original',
    },
    {
        id: 'L068',
        category: 'leitura',
        text: 'Uma personagem pode ensinar-nos mais do que imaginamos.',
        origin: 'original',
    },
    {
        id: 'L069',
        category: 'leitura',
        text: 'O livro certo transforma um momento comum num momento especial.',
        origin: 'original',
    },
    {
        id: 'L070',
        category: 'leitura',
        text: 'Entre duas capas, cabem séculos.',
        origin: 'original',
    },
    {
        id: 'L071',
        category: 'leitura',
        text: 'Ler é dar forma às palavras com a imaginação.',
        origin: 'original',
    },
    {
        id: 'L072',
        category: 'leitura',
        text: 'Cada frase lida acende uma imagem nova.',
        origin: 'original',
    },
    {
        id: 'L073',
        category: 'leitura',
        text: 'As palavras de um livro tornam-se, por instantes, nossas.',
        origin: 'original',
    },
    {
        id: 'L074',
        category: 'leitura',
        text: 'Ler é também descansar o pensamento noutra história.',
        origin: 'original',
    },
    {
        id: 'L075',
        category: 'leitura',
        text: 'Há livros para rir, para pensar e para sonhar. Às vezes, o mesmo.',
        origin: 'original',
    },
    {
        id: 'L076',
        category: 'leitura',
        text: 'Agora é tempo de leitura, só de leitura.',
        origin: 'original',
    },
    {
        id: 'L077',
        category: 'leitura',
        text: 'Viajar no tempo é possível: basta abrir um livro antigo.',
        origin: 'original',
    },
    {
        id: 'L078',
        category: 'leitura',
        text: 'O narrador está pronto para contar. E vocês, para ouvir?',
        origin: 'original',
    },
    {
        id: 'L079',
        category: 'leitura',
        text: 'Cada leitor acrescenta algo à história que lê.',
        origin: 'original',
    },
    {
        id: 'L080',
        category: 'leitura',
        text: 'Ler é encontrar respostas para perguntas que ainda não fizemos.',
        origin: 'original',
    },
    {
        id: 'L081',
        category: 'leitura',
        text: 'Uma história pode caber num bolso e ocupar uma vida.',
        origin: 'original',
    },
    {
        id: 'L082',
        category: 'leitura',
        text: 'Os livros são casas com muitas janelas.',
        origin: 'original',
    },
    {
        id: 'L083',
        category: 'leitura',
        text: 'Ler é seguir um fio que alguém deixou para nós.',
        origin: 'original',
    },
    {
        id: 'L084',
        category: 'leitura',
        text: 'Quando lemos, o tempo passa de outra maneira.',
        origin: 'original',
    },
    {
        id: 'L085',
        category: 'leitura',
        text: 'Uma página de cada vez, sem saltar o melhor.',
        origin: 'original',
    },
    {
        id: 'L086',
        category: 'leitura',
        text: 'Há mares, florestas e cidades à distância de uma página.',
        origin: 'original',
    },
    {
        id: 'L087',
        category: 'leitura',
        text: 'Ler é descobrir que os outros também sentem o que sentimos.',
        origin: 'original',
    },
    {
        id: 'L088',
        category: 'leitura',
        text: 'Um livro pode ser o começo de uma grande conversa.',
        origin: 'original',
    },
    {
        id: 'L089',
        category: 'leitura',
        text: 'A leitura é o lugar onde as ideias se encontram.',
        origin: 'original',
    },
    {
        id: 'L090',
        category: 'leitura',
        text: 'Ler com atenção é ver o que os outros não viram.',
        origin: 'original',
    },
    {
        id: 'L091',
        category: 'leitura',
        text: 'Cada livro guarda um segredo para quem chegar ao fim.',
        origin: 'original',
    },
    {
        id: 'L092',
        category: 'leitura',
        text: 'A história continua exatamente onde a deixaram.',
        origin: 'original',
    },
    {
        id: 'L093',
        category: 'leitura',
        text: 'Ler é aprender o nome das coisas que sentimos.',
        origin: 'original',
    },
    {
        id: 'L094',
        category: 'leitura',
        text: 'As letras são pequenas; o que contam pode ser enorme.',
        origin: 'original',
    },
    {
        id: 'L095',
        category: 'leitura',
        text: 'Uma boa leitura começa com um pouco de silêncio.',
        origin: 'original',
    },
    {
        id: 'L096',
        category: 'leitura',
        text: 'Os livros lembram-nos de que há sempre mais para descobrir.',
        origin: 'original',
    },
    {
        id: 'L097',
        category: 'leitura',
        text: 'Ler é atravessar fronteiras sem sair da cadeira.',
        origin: 'original',
    },
    {
        id: 'L098',
        category: 'leitura',
        text: 'Cada história lida torna a próxima mais fácil de imaginar.',
        origin: 'original',
    },
    {
        id: 'L099',
        category: 'leitura',
        text: 'A leitura dá asas às perguntas.',
        origin: 'original',
    },
    {
        id: 'L100',
        category: 'leitura',
        text: 'Há sempre uma página nova à espera de ser descoberta.',
        origin: 'original',
    },
    {
        id: 'L101',
        category: 'leitura',
        text: 'Os livros abrem caminhos que ainda não têm nome.',
        origin: 'original',
    },
    {
        id: 'L102',
        category: 'leitura',
        text: 'Neste momento, há nesta sala tantas histórias como leitores.',
        origin: 'original',
    },
    {
        id: 'E001',
        category: 'encerramento',
        text: 'Fechar um livro não significa terminar a viagem.',
        origin: 'responsavel',
    },
    {
        id: 'E002',
        category: 'encerramento',
        text: 'Por hoje, fica o marcador. Amanhã, continua a aventura.',
        origin: 'responsavel',
    },
    {
        id: 'E003',
        category: 'encerramento',
        text: 'Os livros fecham-se. A imaginação continua.',
        origin: 'responsavel',
    },
    {
        id: 'E004',
        category: 'encerramento',
        text: 'Há histórias que continuam mesmo depois da última página.',
        origin: 'responsavel',
    },
    {
        id: 'E005',
        category: 'encerramento',
        text: 'Guardem convosco um pouco da história que acabaram de ler.',
        origin: 'responsavel',
        original: 'Guarda contigo um pouco da história que acabaste de ler.',
    },
    {
        id: 'E006',
        category: 'encerramento',
        text: 'Até à próxima viagem entre palavras.',
        origin: 'responsavel',
    },
    {
        id: 'E007',
        category: 'encerramento',
        text: 'O marcador guarda o lugar; a memória guarda o resto.',
        origin: 'original',
    },
    {
        id: 'E008',
        category: 'encerramento',
        text: 'A história espera por vós, exatamente onde a deixaram.',
        origin: 'original',
    },
    {
        id: 'E009',
        category: 'encerramento',
        text: 'Levem convosco uma imagem, uma frase, uma pergunta.',
        origin: 'original',
    },
    {
        id: 'E010',
        category: 'encerramento',
        text: 'O livro descansa; as ideias continuam a trabalhar.',
        origin: 'original',
    },
    {
        id: 'E011',
        category: 'encerramento',
        text: 'Há páginas que ainda vão ecoar ao longo do dia.',
        origin: 'original',
    },
    {
        id: 'E012',
        category: 'encerramento',
        text: 'Que personagem vai ficar convosco até à próxima leitura?',
        origin: 'original',
    },
    {
        id: 'E013',
        category: 'encerramento',
        text: 'A viagem faz uma pausa. O caminho continua lá.',
        origin: 'original',
    },
    {
        id: 'E014',
        category: 'encerramento',
        text: 'Fecha-se a capa, abre-se o pensamento.',
        origin: 'original',
    },
    {
        id: 'E015',
        category: 'encerramento',
        text: 'Amanhã há mais páginas e novas descobertas.',
        origin: 'original',
    },
    {
        id: 'E016',
        category: 'encerramento',
        text: 'O que leram hoje já faz parte de vós.',
        origin: 'original',
    },
    {
        id: 'E017',
        category: 'encerramento',
        text: 'Uma boa leitura deixa sempre vontade de voltar.',
        origin: 'original',
    },
    {
        id: 'E018',
        category: 'encerramento',
        text: 'Por agora, as palavras ficam a repousar.',
        origin: 'original',
    },
    {
        id: 'E019',
        category: 'encerramento',
        text: 'Ficou alguma frase convosco? Guardem-na.',
        origin: 'original',
    },
    {
        id: 'E020',
        category: 'encerramento',
        text: 'Este momento de leitura chegou ao fim. A história, não.',
        origin: 'original',
    },
    {
        id: 'E021',
        category: 'encerramento',
        text: 'Até breve, livro. Até breve, história.',
        origin: 'original',
    },
    {
        id: 'E022',
        category: 'encerramento',
        text: 'As páginas fecham-se devagar, como se ainda quisessem contar mais.',
        origin: 'original',
    },
    {
        id: 'E023',
        category: 'encerramento',
        text: 'Voltamos à sala, trazendo um pouco de outro lugar.',
        origin: 'original',
    },
    {
        id: 'E024',
        category: 'encerramento',
        text: 'Regressamos da viagem com os olhos cheios de histórias.',
        origin: 'original',
    },
    {
        id: 'E025',
        category: 'encerramento',
        text: 'A curiosidade fica acesa até à próxima vez.',
        origin: 'original',
    },
    {
        id: 'E026',
        category: 'encerramento',
        text: 'O livro fechado continua a contar, em silêncio.',
        origin: 'original',
    },
    {
        id: 'E027',
        category: 'encerramento',
        text: 'Hoje, cada um avançou mais um pouco na sua história.',
        origin: 'original',
    },
    {
        id: 'E028',
        category: 'encerramento',
        text: 'Guardem o marcador; a aventura não tem pressa.',
        origin: 'original',
    },
    {
        id: 'E029',
        category: 'encerramento',
        text: 'O que fica de uma leitura nem sempre se vê logo.',
        origin: 'original',
    },
    {
        id: 'E030',
        category: 'encerramento',
        text: 'Fica o silêncio bom de quem esteve noutro mundo.',
        origin: 'original',
    },
    {
        id: 'E031',
        category: 'encerramento',
        text: 'A última página de hoje é a primeira de amanhã.',
        origin: 'original',
    },
    {
        id: 'E032',
        category: 'encerramento',
        text: 'Que lugar visitaram hoje sem sair da sala?',
        origin: 'original',
    },
    {
        id: 'E033',
        category: 'encerramento',
        text: 'As histórias também precisam de intervalo.',
        origin: 'original',
    },
    {
        id: 'E034',
        category: 'encerramento',
        text: 'Regressar também faz parte da viagem.',
        origin: 'original',
    },
    {
        id: 'E035',
        category: 'encerramento',
        text: 'Cada leitura acrescenta um pouco ao que somos.',
        origin: 'original',
    },
    {
        id: 'E036',
        category: 'encerramento',
        text: 'Respirem fundo: a história fica guardada.',
        origin: 'original',
    },
    {
        id: 'E037',
        category: 'encerramento',
        text: 'Até à próxima página.',
        origin: 'original',
    },
    {
        id: 'E038',
        category: 'encerramento',
        text: 'Hoje, o livro emprestou-nos o seu mundo por uns minutos.',
        origin: 'original',
    },
    {
        id: 'E039',
        category: 'encerramento',
        text: 'Os minutos acabaram. As histórias, nunca.',
        origin: 'original',
    },
    {
        id: 'E040',
        category: 'encerramento',
        text: 'Fechar o livro é só mudar de capítulo.',
        origin: 'original',
    },
    {
        id: 'T001',
        category: 'estudo',
        text: 'Uma dúvida bem formulada já é meio caminho.',
        origin: 'original',
    },
    {
        id: 'T002',
        category: 'estudo',
        text: 'Estudar é dar tempo às ideias para assentarem.',
        origin: 'original',
    },
    {
        id: 'T003',
        category: 'estudo',
        text: 'Pouco a pouco, o difícil torna-se familiar.',
        origin: 'original',
    },
    {
        id: 'T004',
        category: 'estudo',
        text: 'Rever é ver outra vez, com olhos mais atentos.',
        origin: 'original',
    },
    {
        id: 'T005',
        category: 'estudo',
        text: 'Organizar o que se sabe ajuda a descobrir o que falta saber.',
        origin: 'original',
    },
    {
        id: 'T006',
        category: 'concentracao',
        text: 'Um passo de cada vez, com atenção.',
        origin: 'original',
    },
    {
        id: 'T007',
        category: 'concentracao',
        text: 'Agora, só esta tarefa.',
        origin: 'original',
    },
    {
        id: 'T008',
        category: 'concentracao',
        text: 'A atenção é o melhor instrumento de trabalho.',
        origin: 'original',
    },
    {
        id: 'T009',
        category: 'concentracao',
        text: 'O silêncio ajuda o pensamento a ganhar forma.',
        origin: 'original',
    },
    {
        id: 'T010',
        category: 'concentracao',
        text: 'Foco no essencial: o resto pode esperar.',
        origin: 'original',
    },
    {
        id: 'T011',
        category: 'criatividade',
        text: 'Uma página em branco é um convite.',
        origin: 'original',
    },
    {
        id: 'T012',
        category: 'criatividade',
        text: 'Escrever é pensar com as mãos.',
        origin: 'original',
    },
    {
        id: 'T013',
        category: 'criatividade',
        text: 'Experimentem: a primeira versão não precisa de ser a última.',
        origin: 'original',
    },
    {
        id: 'T014',
        category: 'criatividade',
        text: 'As boas ideias também nascem de rascunhos.',
        origin: 'original',
    },
    {
        id: 'T015',
        category: 'criatividade',
        text: 'Cada palavra escolhida é uma decisão vossa.',
        origin: 'original',
    },
    {
        id: 'T016',
        category: 'colaboracao',
        text: 'Ouvir bem também é trabalhar em grupo.',
        origin: 'original',
    },
    {
        id: 'T017',
        category: 'colaboracao',
        text: 'Em grupo, cada voz acrescenta um caminho.',
        origin: 'original',
    },
    {
        id: 'T018',
        category: 'colaboracao',
        text: 'Uma boa pergunta a um colega vale muito.',
        origin: 'original',
    },
    {
        id: 'T019',
        category: 'colaboracao',
        text: 'Partilhar ideias torna-as maiores.',
        origin: 'original',
    },
    {
        id: 'T020',
        category: 'colaboracao',
        text: 'Combinem papéis: todos contam.',
        origin: 'original',
    },
    {
        id: 'T021',
        category: 'experimentacao',
        text: 'Observar com atenção é o primeiro passo de qualquer descoberta.',
        origin: 'original',
    },
    {
        id: 'T022',
        category: 'experimentacao',
        text: 'Errar faz parte de experimentar.',
        origin: 'original',
    },
    {
        id: 'T023',
        category: 'experimentacao',
        text: 'Um problema bem lido já está meio resolvido.',
        origin: 'original',
    },
    {
        id: 'T024',
        category: 'experimentacao',
        text: 'Registar o que se observa é dar memória à experiência.',
        origin: 'original',
    },
    {
        id: 'T025',
        category: 'experimentacao',
        text: 'Há mais do que um caminho para chegar à solução.',
        origin: 'original',
    },
    {
        id: 'T026',
        category: 'debate',
        text: 'Argumentar é dar razões, não levantar a voz.',
        origin: 'original',
    },
    {
        id: 'T027',
        category: 'debate',
        text: 'Escutar o outro é a melhor preparação para responder.',
        origin: 'original',
    },
    {
        id: 'T028',
        category: 'debate',
        text: 'Falar devagar ajuda quem ouve.',
        origin: 'original',
    },
    {
        id: 'T029',
        category: 'debate',
        text: 'Uma ideia diferente é uma oportunidade de pensar melhor.',
        origin: 'original',
    },
    {
        id: 'T030',
        category: 'avaliacao',
        text: 'Leiam cada pergunta com calma antes de responder.',
        origin: 'original',
    },
    {
        id: 'T031',
        category: 'avaliacao',
        text: 'Respirem fundo: há tempo para pensar.',
        origin: 'original',
    },
];

export function isPhraseCategory(value: unknown): value is PhraseCategory {
    return (
        typeof value === 'string' &&
        Object.prototype.hasOwnProperty.call(PHRASE_CATEGORIES, value)
    );
}

export type PhraseMode =
    'sessao' | 'dia' | 'favoritas' | 'escolhida' | 'nenhuma';

export type PhraseLibraryState = {
    fav: string[];
    proprias: Phrase[];
    ocultas: string[];
    recentes: string[];
};

export type PhrasePickPreferences = {
    fraseModo: PhraseMode;
    fraseFixa: string | null;
};

export type PhraseRequest = {
    category: string | undefined | null;
    durationMinutes?: number | null;
};

export type PhrasePick = { phrase: Phrase | null; recentes: string[] };

/** Todas as frases (da biblioteca e próprias) de uma categoria, já filtradas. */
export function phrasePool(
    request: PhraseRequest,
    library: PhraseLibraryState,
): Phrase[] {
    const category = request.category;

    if (!category || category === 'nenhuma') {
        return [];
    }

    return [...PHRASES, ...library.proprias].filter(
        (phrase) =>
            phrase.category === category &&
            !library.ocultas.includes(phrase.id) &&
            // Frases que falam de uma duração só aparecem com essa duração.
            (!phrase.durationMinutes ||
                phrase.durationMinutes === request.durationMinutes),
    );
}

/**
 * Escolhe uma frase. No modo «sessao» evita as recentes (até 40, ou 60 % do
 * conjunto) e devolve a lista de recentes atualizada; nos outros modos não a
 * altera. `random` e `now` são injetados para os testes.
 */
export function pickPhrase(
    request: PhraseRequest,
    preferences: PhrasePickPreferences,
    library: PhraseLibraryState,
    now: number,
    random: () => number = Math.random,
): PhrasePick {
    const recentes = library.recentes;

    if (preferences.fraseModo === 'nenhuma') {
        return { phrase: null, recentes };
    }

    let pool = phrasePool(request, library);

    if (!pool.length) {
        return { phrase: null, recentes };
    }

    if (preferences.fraseModo === 'favoritas') {
        const favourites = pool.filter((phrase) =>
            library.fav.includes(phrase.id),
        );

        if (favourites.length) {
            pool = favourites;
        }
    }

    if (preferences.fraseModo === 'escolhida' && preferences.fraseFixa) {
        const fixed = pool.find(
            (phrase) => phrase.id === preferences.fraseFixa,
        );

        if (fixed) {
            return { phrase: fixed, recentes };
        }
    }

    if (preferences.fraseModo === 'dia') {
        const date = new Date(now);
        let hash =
            date.getFullYear() * 400 + date.getMonth() * 32 + date.getDate();

        for (const character of String(request.category)) {
            hash = (hash * 31 + character.charCodeAt(0)) >>> 0;
        }

        return { phrase: pool[hash % pool.length], recentes };
    }

    const free = pool.filter((phrase) => !recentes.includes(phrase.id));
    const candidates = free.length ? free : pool;
    const index = Math.min(
        candidates.length - 1,
        Math.floor(random() * candidates.length),
    );
    const chosen = candidates[index];
    const limit = Math.min(40, Math.floor(pool.length * 0.6));

    return {
        phrase: chosen,
        recentes: [
            chosen.id,
            ...recentes.filter((id) => id !== chosen.id),
        ].slice(0, Math.max(1, limit)),
    };
}

export type ClosingGender = 'o' | 'a' | 'neutro' | 'propria' | 'nenhuma';

export type ClosingPreferences = PhrasePickPreferences & {
    genero: ClosingGender;
    agradecimentoProprio: string;
    fraseFimFixa: string | null;
};

export type ClosingRequest = {
    category?: string | null;
    endTitle?: string | null;
    endMessage?: string | null;
};

/**
 * O encerramento: agradecimento (conforme a preferência de mensagem final) e,
 * na leitura, uma frase de fecho. Devolve também as recentes atualizadas.
 */
export function closingFor(
    request: ClosingRequest,
    preferences: ClosingPreferences,
    library: PhraseLibraryState,
    now: number,
    random: () => number = Math.random,
): { title: string; phrase: string; recentes: string[] } {
    const reading = request.category === 'leitura';
    const gender = preferences.genero === 'a' ? 'a' : 'o';
    let title: string =
        request.endTitle || THANKS[reading ? 'leitura' : 'geral'][0];

    if (
        !request.endTitle &&
        reading &&
        preferences.genero === 'propria' &&
        preferences.agradecimentoProprio.trim()
    ) {
        title = preferences.agradecimentoProprio.trim();
    } else if (preferences.genero === 'neutro') {
        title = /^Obrigad\{o\} por este momento de leitura/.test(title)
            ? 'Que bom partilharmos este momento de leitura!'
            : title.replace(
                  /^Obrigad\{o\} pelo vosso trabalho\./,
                  'Que bom trabalharmos juntos!',
              );
    }

    title = title.replace('{o}', gender);

    if (preferences.genero === 'nenhuma' && !request.endTitle) {
        title = '';
    }

    let recentes = library.recentes;
    let phrase = '';

    if (request.endMessage) {
        phrase = request.endMessage;
    } else if (reading && preferences.fraseModo !== 'nenhuma') {
        const fixed = preferences.fraseFimFixa
            ? [...PHRASES, ...library.proprias].find(
                  (candidate) => candidate.id === preferences.fraseFimFixa,
              )
            : undefined;

        if (fixed) {
            phrase = fixed.text;
        } else {
            const pick = pickPhrase(
                { category: 'encerramento' },
                { fraseModo: 'sessao', fraseFixa: null },
                library,
                now,
                random,
            );

            phrase = pick.phrase?.text ?? '';
            recentes = pick.recentes;
        }
    }

    return { title, phrase, recentes };
}

/** Uma frase entre aspas angulares, sem as duplicar. */
export function quoted(text: string): string {
    return `«${text.replace(/^«|»$/g, '')}»`;
}
