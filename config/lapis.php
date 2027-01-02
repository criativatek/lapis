<?php

use App\Support\Classroom\ClassroomAccess;

return [

    /*
    |--------------------------------------------------------------------------
    | Default jurisdiction
    |--------------------------------------------------------------------------
    |
    | The jurisdiction used when an organization has none of its own — an
    | ISO 3166-1 alpha-2 code. It decides which legal framework the
    | Interventions module resolves, and nothing else.
    |
    | This is a COMPATIBILITY BRIDGE, not the definitive model. It exists so
    | that installations predating organizations.jurisdiction keep behaving
    | exactly as before. Once institutional onboarding lets an organization
    | state its own jurisdiction, that becomes the real source and this
    | fallback can be turned off in new installations by setting it to null.
    |
    | It applies ONLY to an organization that has never had a jurisdiction
    | set. An organization that explicitly names one nobody supports resolves
    | to no framework at all — never to this default. Silently applying one
    | country's law to another country's school would be worse than applying
    | none.
    |
    | Never derived from locale, timezone, domain or language: a school in
    | Portugal may work in English, and a school abroad may work in Portuguese.
    |
    */

    'default_jurisdiction' => env('LAPIS_DEFAULT_JURISDICTION', 'PT'),

    /*
    |--------------------------------------------------------------------------
    | Public site address
    |--------------------------------------------------------------------------
    |
    | The ONE address the public site declares as its own — the canonical, the
    | Open Graph url, the sitemap's <loc> and the Sitemap: line in robots.txt.
    |
    | IT EXISTS BECAUSE `url('/')` FOLLOWS THE REQUEST, NOT APP_URL. In an HTTP
    | request Laravel roots its urls at `$request->root()`; APP_URL only seeds
    | the generator when there is no request (console, queues, mail). This
    | installation is served on more than one domain, and it was proved live:
    | the same server answered `<link rel="canonical" href="https://lapispro.com">`
    | on one host and `…href="https://lapis.criativatek.com">` on the other.
    | Two domains each declaring themselves canonical is duplicate content with
    | the ranking signal split between them.
    |
    | NOT APP_URL, deliberately. APP_URL is where transactional mail sends
    | people — verification, password resets, invitations — and that is a
    | different question with different consequences. They may hold the same
    | value; they must not be the same setting.
    |
    | Unset falls back to the request, which is the right answer for a local
    | install and for anything served on exactly one domain.
    |
    */

    'public_url' => env('LAPIS_PUBLIC_URL'),

    /*
    |--------------------------------------------------------------------------
    | Responsável pelo tratamento (RGPD)
    |--------------------------------------------------------------------------
    |
    | Quem responde legalmente pelo tratamento de dados pessoais no Lapispro, e
    | para onde um titular escreve a exercer os seus direitos.
    |
    | SÃO DEFAULTS DO CONFIG, NÃO APENAS VARIÁVEIS DE AMBIENTE. Estiveram a
    | `null` enquanto ninguém os tinha confirmado, e a página mostrava «Por
    | definir» em vez de inventar um nome. Confirmados (2026-08-27), passam a
    | valores por omissão: são um facto sobre o produto, idêntico em todas as
    | instalações, e deixá-los só no `.env` significaria que produção mostraria
    | «Por definir» até alguém se lembrar de definir quatro variáveis — que é
    | exatamente a falha que isto existe para fechar. O `env()` mantém-se para
    | quem precise de os sobrepor.
    |
    | `LegalPagesTest` verifica que os valores em vigor são estes e não um
    | exemplo, e que a página nunca apresenta um placeholder como facto.
    |
    */

    'legal' => [

        'controller_name' => env('LAPIS_LEGAL_CONTROLLER_NAME', 'HORIZONLEVEL, LDA'),

        'controller_vat' => env('LAPIS_LEGAL_CONTROLLER_VAT', '513354166'),

        'controller_address' => env(
            'LAPIS_LEGAL_CONTROLLER_ADDRESS',
            'Rua do Verde Pinho, n.º 133, 2415-609 Leiria, Portugal',
        ),

        // Onde se exercem os direitos do titular. Distinto do contacto
        // comercial em `platform_settings.contact_email`, e distinto do
        // suporte: quem escreve sobre os seus dados não deve ter de passar
        // pela caixa de entrada geral.
        'privacy_email' => env('LAPIS_LEGAL_PRIVACY_EMAIL', 'privacidade@lapispro.com'),

        // Apoio à utilização do serviço.
        'support_email' => env('LAPIS_LEGAL_SUPPORT_EMAIL', 'suporte@lapispro.com'),

        // Conta e autenticação. Referido apenas onde há motivo real.
        'accounts_email' => env('LAPIS_LEGAL_ACCOUNTS_EMAIL', 'contas@lapispro.com'),

        // Datas de entrada em vigor de cada documento (YYYY-MM-DD). Escritas à
        // mão porque uma alteração ao texto legal é um ato deliberado, não algo
        // que deva mover-se sozinho a cada deploy.
        //
        // EM TODAS AS DATAS DESTE BLOCO: uma data futura não muda a versão em
        // vigor até chegar, mas a versão que ela cria fica pública desde o
        // momento em que é definida, legível por data (`?versao=AAAA-MM-DD`,
        // LegalVersions) — também antes do anúncio, quando o tem. Definir uma
        // data é publicar o texto. E uma data que já chegou não se retira: a
        // versão que criou deixava de se poder ler.
        //
        // As três seguintes são a base de cada documento. Não se sobem para
        // rever um texto em vigor: cada alteração tem a sua data própria, mais
        // abaixo (docs/legal.md, «Quando o texto mudar»).
        'terms_effective_from' => env('LAPIS_LEGAL_TERMS_DATE', '2026-09-03'),

        'privacy_effective_from' => env('LAPIS_LEGAL_PRIVACY_DATE', '2026-09-15'),

        // O Acordo de Tratamento de Dados — o professor como responsável, o
        // Lapispro como subcontratante dos dados dos alunos.
        'processing_effective_from' => env('LAPIS_LEGAL_PROCESSING_DATE', '2026-09-15'),

        // A VERSÃO QUE DESCREVE O SERVIÇO LETIVO (aulas não realizadas, greve, correções, histórico). Vazia por
        // defeito: enquanto não houver uma data, a Política e o Acordo mostram o texto anterior COM a data
        // anterior — o texto novo nunca aparece com uma data antiga. Definir esta data (YYYY-MM-DD) é o ato
        // deliberado de publicar a nova versão e depende da validação jurídica: a partir dela (e só dela) os dois
        // documentos mostram o texto novo, passam a ter esta data de entrada em vigor, e o aviso da Política volta
        // a aparecer a quem já o tinha fechado. Uma data futura não muda a versão em vigor até chegar (mas lê-se por data).
        'lesson_service_effective_from' => env('LAPIS_LEGAL_LESSON_SERVICE_DATE'),

        // A VERSÃO QUE IDENTIFICA O FORNECEDOR DE IA (Google, Gemini API) como subcontratante e descreve o que é
        // enviado e como é protegido. Vazia por defeito: sem data, a Política e o Acordo mostram o texto anterior
        // com a data anterior. Definir esta data (YYYY-MM-DD) é o ato deliberado de publicar a nova versão. A partir
        // dela os dois documentos mostram o texto novo com esta data, e o aviso da Política volta a aparecer a
        // quem já o tinha fechado. Uma data futura não muda a versão em vigor até chegar (mas lê-se por data).
        'ai_provider_effective_from' => env('LAPIS_LEGAL_AI_PROVIDER_DATE'),

        // A VERSÃO QUE ACRESCENTA O SEGUNDO PRESTADOR DE IA (Anthropic, API Claude): a lista de subcontratantes
        // passa a identificá-lo ao lado do primeiro, a Política e o Acordo passam a falar de prestadores, das
        // transferências que daí resultam. Vazia por defeito: sem data (ou com uma data inválida) os documentos ficam
        // exatamente como estavam. Só produz efeitos com a data anterior também em vigor. Definir esta data
        // (YYYY-MM-DD) é o ato deliberado de publicar a nova versão: nos 7 dias anteriores a faixa anuncia-a e as
        // páginas dão a ler a que vem (por isso deve ser definida com pelo menos 7 dias de antecedência), e o motor
        // desse prestador não deve ser ativado antes dela.
        'ai_second_provider_effective_from' => env('LAPIS_LEGAL_AI_SECOND_PROVIDER_DATE'),

        // A VERSÃO QUE DESCREVE OS REGISTOS DE UTILIZAÇÃO DA IA: o que se regista, quem os consulta por pessoa e com
        // que fundamento, o prazo de conservação e o limite mensal por utilizador. Independente de qualquer
        // prestador e das outras datas. Vazia por defeito: sem data (ou com uma data futura ou inválida) os
        // documentos ficam exatamente como estavam. Definir esta data (YYYY-MM-DD) é o ato deliberado de publicar.
        'ai_usage_records_effective_from' => env('LAPIS_LEGAL_AI_USAGE_RECORDS_DATE'),

        // A VERSÃO DAS CONDIÇÕES COMERCIAIS: os Termos passam a descrever a subscrição do plano Pro, o pagamento
        // por transferência bancária, a faturação, a livre resolução do consumidor e as reclamações; a Política
        // passa a indicar os dados de faturação. Vazia por defeito: sem data (ou com uma data futura ou inválida),
        // os documentos ficam exatamente como estavam, com as datas que tinham. Definir esta data (YYYY-MM-DD) é o
        // ato deliberado de publicar a nova versão: a partir dela os Termos
        // mostram o texto novo com esta data (e é essa a versão que uma conta nova regista ao aceitá-los), a
        // Política também, e o aviso da Política volta a aparecer a quem já o tinha fechado.
        'commercial_effective_from' => env('LAPIS_LEGAL_COMMERCIAL_DATE'),

        // A VERSÃO QUE DESCREVE A COLABORAÇÃO ENTRE CONTAS (docs/colaboracao-entre-contas-pessoais.md): os Termos, a
        // Política e o Acordo passam a descrever a troca de pedidos de colaboração entre contas pessoais, os dados de
        // alunos que um pedido pode conter, quem responde por eles, o termo da relação, o encerramento, os avisos por
        // email e a denúncia. Independente das outras datas. Vazia por defeito: sem data (ou com uma data futura ou
        // inválida) os documentos ficam exatamente como estavam. Definir esta data (YYYY-MM-DD) é o ato deliberado de
        // publicar a nova versão; vale no próprio dia, sem anúncio prévio (PrivacyVersion), e deve ser definida no
        // mesmo momento em que se liga `LAPIS_PERSONAL_COLLABORATION_ENABLED`, nunca depois.
        'personal_collaboration_effective_from' => env('LAPIS_LEGAL_PERSONAL_COLLABORATION_DATE'),

        // A VERSÃO QUE DESCREVE A PESQUISA DE COLEGAS PELO NOME (docs/colaboracao-entre-contas-pessoais.md, secção
        // 16): os Termos e a Política passam a dizer que, só se a pessoa o ligar, outros professores com conta a
        // podem encontrar pelo nome, e o que veem. Só vale com a versão da colaboração entre contas em vigor. Vazia
        // por defeito: sem data (ou com uma data futura ou inválida) os documentos ficam exatamente como estavam E A
        // PESQUISA E A PREFERÊNCIA NÃO EXISTEM — não há outra chave. Vale no próprio dia, sem anúncio prévio.
        'colleague_search_effective_from' => env('LAPIS_LEGAL_COLLEAGUE_SEARCH_DATE'),

        // A VERSÃO QUE DESCREVE A PARTILHA DE MATERIAIS PEDAGÓGICOS ENTRE CONTAS EXISTENTES: os Termos, a Política e o
        // Acordo passam a descrever a partilha da estrutura de um material com outro professor com conta, de qualquer
        // escola — o que é partilhado (sem os dados registados sobre os alunos), o tratamento do endereço de quem
        // recebe, a responsabilidade de quem partilha, a cópia independente e a revogação. Independente das outras
        // datas. Vazia por defeito: sem data (ou com uma data futura ou inválida) os documentos ficam exatamente como
        // estavam. Definir esta data (YYYY-MM-DD) é o ato deliberado de publicar a nova versão; vale no próprio dia,
        // sem anúncio prévio (PrivacyVersion), e deve ser definida no mesmo momento em que se liga a partilha de
        // materiais entre contas, nunca depois. Muda as versões dos documentos: quem usa o Ensino Superior volta a
        // aceitar as condições (docs/legal.md).
        'material_sharing_effective_from' => env('LAPIS_LEGAL_MATERIAL_SHARING_DATE'),

        // A VERSÃO QUE ACRESCENTA OS CONVITES DE PARTILHA A QUEM NÃO TEM CONTA: os Termos e a Política passam a
        // descrever o convite único, o seu conteúdo, o fundamento, a recusa e a oposição. Só vale com a data acima
        // também em vigor. Vazia por defeito; define-se no momento em que se ligam esses convites, nunca depois.
        'material_sharing_invitations_effective_from' => env('LAPIS_LEGAL_MATERIAL_SHARING_INVITATIONS_DATE'),

        // A VERSÃO QUE DESCREVE O ACESSO DO ALUNO À AUTOAVALIAÇÃO (0.285.0): os Termos, a Política e o Acordo passam a
        // dizer que um aluno, sem conta, pode preencher a sua autoavaliação com um código ou uma ligação, numa sessão
        // temporária, e que dados isso trata. Escrita aqui, com a data de publicação, porque a funcionalidade entra
        // com o próprio código: publicar não pede nada ao `.env`. Vale no próprio dia, sem anúncio prévio
        // (PrivacyVersion).
        'self_assessment_access_effective_from' => env('LAPIS_LEGAL_SELF_ASSESSMENT_ACCESS_DATE', '2026-12-17'),

        // A VERSÃO QUE DESCREVE O ENSINO SUPERIOR (estudantes, categorias de dados, fase experimental). Vazia por
        // defeito. Só produz efeitos quando há textos aprovados em `HigherEducationLegalTexts` (hoje não há): sem
        // eles a data é ignorada. Anuncia-se 7 dias antes (faixa e `?versao=proxima`), por isso deve ser definida com
        // pelo menos 7 dias de antecedência. É também condição da modalidade «dados reais» (lapis.higher_education).
        'higher_education_effective_from' => env('LAPIS_LEGAL_HIGHER_EDUCATION_DATE'),

        // AS CONDIÇÕES ESPECÍFICAS DO ENSINO SUPERIOR (`/condicoes-ensino-superior`): os mesmos textos, publicados
        // à parte para adesão expressa e individual, sem antecedência. Não mudam os Termos, a Política nem o
        // Acordo de quem não adere. Vazia por defeito; definir a data (YYYY-MM-DD) publica-as. É também o que
        // permite a modalidade «dados reais», além da organização autorizada, da aceitação e da 2FA.
        'higher_education_conditions_published_on' => env('LAPIS_LEGAL_HIGHER_EDUCATION_CONDITIONS_DATE'),

        // A VERSÃO QUE DESCREVE A ÁREA «EDUCAÇÃO ESPECIAL E INCLUSÃO» (módulo `accompaniment`): a Política ganha a
        // secção própria e corrige «Categorias especiais de dados» e «Dados dos alunos»; o Acordo nomeia as categorias
        // de dados e os titulares da área, a exclusão da IA e o acesso técnico só de leitura. Os Termos não mudam.
        // Independente das outras datas. Vazia por defeito: sem data (ou com uma data futura ou inválida) os documentos
        // em vigor ficam byte a byte como estavam (uma data futura válida já se lê por data). Definir esta data
        // (YYYY-MM-DD) é o ato deliberado de publicar a nova versão; vale no próprio dia, sem anúncio prévio
        // (PrivacyVersion), com a faixa uma vez. Muda as versões da Política e
        // do Acordo: quem usa o Ensino Superior volta a aceitar as condições (docs/legal.md).
        'special_education_effective_from' => env('LAPIS_LEGAL_SPECIAL_EDUCATION_DATE'),

        // A VERSÃO DOS TERMOS COM A «DECLARAÇÃO DE RESPONSABILIDADE DO UTILIZADOR» (modelo transversal de aceitação,
        // docs/legal.md): os Termos ganham a secção própria (`/termos#declaracao-de-responsabilidade`), o registo passa
        // a ter UMA caixa de aceitação, e quem já tem conta aceita uma vez, na primeira utilização depois da data. A
        // Política passa a descrever o registo da aceitação. Vazia por defeito: sem data (ou com uma data futura,
        // inválida ou anterior a `PrivacyVersion::TERMS_RESPONSIBILITY_FIRST_DATE`) os documentos em vigor ficam byte a
        // byte como estavam (uma data futura válida já se lê por data, antes do anúncio). Primeira data admissível:
        // 2027-01-01. Anuncia-se até 7 dias antes (faixa e `?versao=proxima`; prática interna), e define-se só com o
        // texto final.
        'terms_responsibility_effective_from' => env('LAPIS_LEGAL_TERMS_RESPONSIBILITY_DATE'),

        // A VERSÃO QUE ACERTA OS TEXTOS DA INTELIGÊNCIA ARTIFICIAL com o que o código faz desde a ativação por
        // funcionalidade: a Política descreve só as funcionalidades que podem ser ligadas, diz o que fica de fora e o
        // que sai exatamente (domínios, famílias genéricas das estratégias, medidas que nunca saem); o Acordo diz que as
        // funcionalidades se ativam uma a uma e como se pede que fiquem desligadas numa organização; os Termos dizem
        // que a IA tem limites de utilização; a lista de subcontratantes completa a entrada da Anthropic. Só com as
        // versões que identificam o fornecedor de IA e que descrevem o ensino superior em vigor. Vazia por defeito: sem data (ou com uma data futura,
        // inválida ou anterior a `PrivacyVersion::AI_TEXTS_FIRST_DATE`) os documentos em vigor ficam byte a byte como
        // estavam (uma data futura válida já se lê por data). Vale no próprio dia, sem anúncio prévio, com a faixa
        // uma vez; não pede nova aceitação. Define-se só depois de aprovado o texto (docs/legal.md).
        'ai_texts_effective_from' => env('LAPIS_LEGAL_AI_TEXTS_DATE'),

        // UMA NOVA ACEITAÇÃO, NA MESMA CAIXA, POR UMA ALTERAÇÃO FUTURA DOS TERMOS OU DO ACORDO (AAAA-MM-DD): quem aceitou
        // uma versão anterior a esta data volta a aceitar, uma vez, na primeira utilização. Só vale quando a versão em
        // vigor do documento já é igual ou posterior (uma data futura não pede nada antes de a versão existir). Vazias
        // por defeito: só a versão da declaração pede a aceitação. Definir com o anúncio que os Termos prometem.
        'terms_acceptance_required_from' => env('LAPIS_LEGAL_TERMS_ACCEPTANCE_REQUIRED_FROM'),
        'processing_acceptance_required_from' => env('LAPIS_LEGAL_PROCESSING_ACCEPTANCE_REQUIRED_FROM'),

    ],

    /*
    |--------------------------------------------------------------------------
    | Writing assistant
    |--------------------------------------------------------------------------
    |
    | The optional layer that REPHRASES text Lapispro already wrote. It is never a
    | source of fact: the deterministic composers produce the sentences, and
    | this can only make them read better. Everything about it is off until an
    | operator turns it on.
    |
    | NO VENDOR IS CHOSEN HERE, deliberately. Picking an AI provider is on the
    | «do not do without asking» list in CLAUDE.md §31, so there is no default
    | driver, no default endpoint and no default model — `driver` is null and
    | the feature reports itself as unavailable until somebody decides.
    |
    | `chat-completions` names a WIRE FORMAT, not a company: the
    | POST /chat/completions shape that most hosted and self-hosted engines
    | implement. Whoever sets LAPIS_AI_ENDPOINT decides where the text goes,
    | including to a model running inside the school.
    |
    | `gemini` DOES name a company, and it is the first one that does. The
    | operator asked for it explicitly, which is what CLAUDE.md §31 requires
    | before a vendor may be picked at all. It is still not a DEFAULT: `driver`
    | below is null until somebody chooses, and everything the driver needs —
    | model, timeout, ceiling, key — is configuration, so switching to another
    | engine is a settings change and not a rewrite.
    |
    | THE KEY HAS TWO POSSIBLE HOMES AND ONLY TWO. The environment (here), and
    | `platform_settings.ai_api_key`, encrypted at the model layer and written
    | over this config at boot by AppServiceProvider — the same arrangement the
    | platform's SMTP password has used since it existed. It is never in the
    | frontend, never in a log line, never in an exception message, and never in
    | an audit row (§47 of the Relatórios brief; §4 and §9 of the AI Core brief).
    |
    | A SECRET MANAGER IS BETTER THAN EITHER, and where one is available in
    | production it should hold the key with `LAPIS_AI_KEY` injected from it at
    | deploy time — see docs/ai-core-contract.md. The encrypted column exists
    | because this installation has no secret manager today, not because a
    | database is the right place for a credential.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Central de Suporte — configuração operacional
    |--------------------------------------------------------------------------
    |
    | Para onde a Central encaminha as respostas e os avisos à equipa. É o
    | `Reply-To` de cada email que sai e o destinatário do aviso «entrou um
    | pedido novo».
    |
    | DISTINTO DE `legal.support_email`, mesmo apontando hoje para o mesmo
    | endereço — e um teste afirma que apontam. Um é OPERACIONAL: para onde a
    | aplicação encaminha. O outro é o canal que os Termos declaram. Fundi-los
    | faria com que trocar de ferramenta de suporte obrigasse a reescrever um
    | documento legal, que é a única coisa neste produto que não se muda com um
    | deploy.
    |
    | `platform_settings.support_email` NÃO é fonte desta funcionalidade e não é
    | lida em lado nenhum da Central. Sem fallback automático: um fallback
    | silencioso entre duas fontes é como se descobre, um ano depois, que os
    | emails saíam com a marca errada.
    |
    */

    'support' => [

        'inbox' => env('LAPIS_SUPPORT_INBOX', 'suporte@lapispro.com'),

        /*
         * EXPORTAÇÃO DE UM REPORTE PARA UM RASTREADOR EXTERNO.
         *
         * DESLIGADA SEM CONFIGURAÇÃO, E ISSO NÃO É uma predefinição prudente — é
         * a condição para isto poder existir. Enquanto o `token` e o
         * `repository` estiverem vazios, `ExportIssueToGithub` recusa-se a
         * correr e o botão nem aparece.
         *
         * ANTES DE LIGAR, LER A ADR-0013. Exportar um reporte tira-o do relógio
         * de retenção que a Política de Privacidade promete, e o corpo de um
         * reporte pode conter uma captura do ecrã de um professor. Há trabalho
         * legal por fazer que a ADR enumera, e este bloco existe apagado até ele
         * estar feito.
         *
         * O REPOSITÓRIO TEM DE SER PRIVADO. Um issue com nomes de alunos num
         * repositório público não é uma transferência, é uma divulgação — e essa
         * é a única coisa aqui que nenhuma configuração consegue desfazer.
         */
        'github' => [
            'token' => env('LAPIS_SUPPORT_GITHUB_TOKEN'),
            // `dono/repositório`.
            'repository' => env('LAPIS_SUPPORT_GITHUB_REPOSITORY'),
            'api_url' => rtrim((string) env('LAPIS_SUPPORT_GITHUB_API', 'https://api.github.com'), '/'),
        ],

    ],

    // Exportação de dados — limites SÓ PARA TESTES. Ambos `null` em produção. Um valor só
    // pode DIMINUIR os limites do leitor do restauro (`ReadBackupUpload`), nunca os aumenta:
    // serve para provar a omissão por tamanho e os vários blocos sem gerar dezenas de MB.
    'backup' => [
        'max_uncompressed_bytes' => null,
        'sheet_block_bytes' => null,
        // O limite de carregamento do servidor web (ex.: `client_max_body_size` do nginx), em MB,
        // quando é MENOR do que o do PHP: o PHP não o consegue ler. Vazio = não limita. Entra no
        // limite efetivo das cópias (`App\Support\Backup\UploadLimit`).
        'web_server_max_upload_mb' => env('LAPIS_WEB_SERVER_MAX_UPLOAD_MB'),
    ],

    // Local e demonstração apenas: de quem é a conta que o `DemoDataSeeder`
    // enche. É um parâmetro porque a conta que precisa de dados para
    // experimentar nem sempre é a da professora fictícia — e vive aqui
    // porque `env()` fora de `config/` devolve null com a config em cache.
    'demo_teacher_email' => env('DEMO_TEACHER_EMAIL', 'ana.martins@lapis.test'),

    'ai' => [

        /*
         | OS FORNECEDORES APROVADOS. Falha fechada: um fornecedor que não esteja nesta
         | lista não recebe pedidos nem o catálogo de modelos, esteja o que estiver no
         | .env, no backoffice ou numa ligação futura. Sem variável de ambiente, de
         | propósito: acrescentar um é uma alteração revista (subcontratantes, textos
         | legais, AIPD). O motor simulado só conta fora de produção.
         */
        'approved_providers' => ['anthropic'],

        /*
         | LIGAÇÕES PESSOAIS (docs/adr/0024). O professor associa a SUA conta e
         | paga diretamente ao fornecedor: não há custo de inferência para a
         | plataforma, o orçamento global nunca é tocado e não há troca
         | automática de quem paga. Tudo DESLIGADO por omissão: a funcionalidade
         | e, à parte, cada fornecedor.
         */
        'personal' => [

            'enabled' => (bool) env('LAPIS_AI_PERSONAL_CONNECTIONS_ENABLED', false),

            // Lista positiva de fornecedores pessoais. Acrescentar um é uma
            // alteração revista, tal como em `approved_providers`.
            'providers' => [
                'openrouter' => [
                    'enabled' => (bool) env('LAPIS_AI_PERSONAL_OPENROUTER_ENABLED', false),
                    // Sugestões pré-preenchidas na página de autorização do
                    // fornecedor; o professor pode alterá-las lá.
                    'suggested_key_limit_usd' => 5,
                    'suggested_key_expiration' => '1-year',
                ],
            ],

            /*
             | CATÁLOGO APROVADO, curto e versionado. Só modelos com destino sem
             | retenção (ZDR) e sem treino: cada pedido leva `provider.only` com
             | a lista abaixo, `allow_fallbacks=false`, `data_collection=deny` e
             | `zdr=true`, pelo que um destino que não cumpra é recusado pelo
             | fornecedor e nada é reencaminhado. Os `max_price` são tetos
             | técnicos (USD por milhão de tokens) acima do preço de tabela. Mudar
             | destinos ou modelos obriga a mudar `version`.
             */
            'catalogue' => [
                'version' => '2026-12-28',
                'default' => 'anthropic/claude-haiku-5.5',
                'models' => [
                    'anthropic/claude-haiku-5.5' => [
                        'label' => 'Económico',
                        'providers' => ['anthropic'],
                        'max_price' => ['prompt' => 2, 'completion' => 10],
                    ],
                    'anthropic/claude-sonnet-5.6' => [
                        'label' => 'Avançado',
                        'providers' => ['anthropic'],
                        'max_price' => ['prompt' => 4, 'completion' => 20],
                    ],
                    'openai/gpt-5-mini' => [
                        'label' => 'Equilibrado',
                        'providers' => ['openai'],
                        'max_price' => ['prompt' => 1, 'completion' => 5],
                    ],
                ],
            ],
        ],

        // null | 'gemini' | 'anthropic' | 'chat-completions' | 'fake'. Null means the feature is off.
        // 'anthropic' needs a key and a model (e.g. claude-sonnet-5-5, no date suffix).
        'driver' => env('LAPIS_AI_DRIVER'),

        'endpoint' => env('LAPIS_AI_ENDPOINT'),

        'key' => env('LAPIS_AI_KEY'),

        // The credential of the separate administration workspace, used by the
        // exempt accounts and nobody else. One stored in the backoffice
        // (encrypted) wins over this. There is no fallback between the two.
        'admin_key' => env('LAPIS_AI_ADMIN_KEY'),

        'model' => env('LAPIS_AI_MODEL'),

        /*
         | Preço de tabela por modelo, em USD por milhão de tokens: `input` e
         | `output`, e opcionalmente `thinking` (raciocínio, por omissão o preço
         | de saída), `extra_thinking_tokens` (raciocínio cobrado para além do
         | limite de saída) e `per_request` (operações auxiliares, em USD).
         | Estima o custo no ecrã do operador e sustenta o orçamento global: um
         | modelo sem entrada aqui NÃO PODE SER USADO, e nunca conta como zero.
         */
        'prices' => [
            'claude-sonnet-5-5' => ['input' => 2.0, 'output' => 10.0],
            'claude-opus-5-5' => ['input' => 4.0, 'output' => 20.0],
            // Os modelos para onde o motor pode reencaminhar um pedido recusado.
            'claude-sonnet-5' => ['input' => 2.0, 'output' => 10.0],
            'claude-opus-5' => ['input' => 5.0, 'output' => 25.0],
            'claude-opus-4-8' => ['input' => 5.0, 'output' => 25.0],
        ],

        /*
         | THE GLOBAL MONTHLY BUDGET, for the whole platform and every provider.
         |
         | The budget is private: it comes from the server environment only and
         | has NO default. Without it no billable call is made. The other numbers
         | are technical safety margins and carry no commercial meaning.
         */
        'budget' => [
            // Euro cents per calendar month (Europe/Lisbon).
            'monthly_cents' => env('LAPIS_AI_MONTHLY_BUDGET_CENTS'),
            // Euros per US dollar. Keep it above the market rate.
            'usd_to_eur' => env('LAPIS_AI_BUDGET_USD_TO_EUR', '1.0'),
            // Taxes and other charges on top of the list price.
            'surcharge_percent' => env('LAPIS_AI_BUDGET_SURCHARGE_PERCENT', '30'),
            'input_overhead_tokens' => env('LAPIS_AI_BUDGET_INPUT_OVERHEAD_TOKENS', 1000),
            // The most one user may commit in a day, as % of what the month has left.
            'user_daily_share_percent' => env('LAPIS_AI_BUDGET_USER_DAILY_SHARE_PERCENT', 25),
            'pending_after_minutes' => env('LAPIS_AI_BUDGET_PENDING_MINUTES', 30),

            /*
             | EXEMPT ACCOUNTS: `users.id` values, comma separated, from the
             | server environment only. Empty (the default) exempts nobody. See
             | `AiExemptAccounts` for what the exemption lifts and what it does
             | not. The budget above is for everybody else.
             */
            'exempt_user_ids' => env('LAPIS_AI_BUDGET_EXEMPT_USER_IDS', ''),
            // Euro cents. Step of the monthly INFORMATIVE warnings about their
            // consumption; empty = none. It never refuses anything.
            'exempt_alert_cents' => env('LAPIS_AI_BUDGET_EXEMPT_ALERT_CENTS'),
        ],

        /*
         | PILOTO de um caso de uso ainda só de demonstração (`AiPilot`). Desligado
         | por omissão e só no servidor: identificadores internos (users.id e
         | organizations.id), nunca um email. Sem `real_data`, só turmas em que
         | todos os alunos são fictícios.
         */
        'pilot' => [
            'enabled' => filter_var(env('LAPIS_AI_PILOT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'user_ids' => env('LAPIS_AI_PILOT_USER_IDS', ''),
            'organization_ids' => env('LAPIS_AI_PILOT_ORGANIZATION_IDS', ''),
            'real_data' => filter_var(env('LAPIS_AI_PILOT_REAL_DATA', false), FILTER_VALIDATE_BOOLEAN),
        ],

        // Seconds. Short on purpose: a teacher waiting on a rephrase would
        // rather be told it failed than watch a spinner (§27).
        'timeout' => (int) env('LAPIS_AI_TIMEOUT', 20),

        // How much text may be sent in one request. A section far longer than
        // this is refused rather than truncated — half a section rephrased is
        // worse than none.
        'max_characters' => (int) env('LAPIS_AI_MAX_CHARACTERS', 6000),

        // Requests per minute, per user. Rate limiting is applied per user AND
        // per organization, whichever runs out first.
        'per_minute' => (int) env('LAPIS_AI_PER_MINUTE', 10),

        'organization_per_minute' => (int) env('LAPIS_AI_ORGANIZATION_PER_MINUTE', 40),

        /*
         | A HARD CEILING ON THE ANSWER, IN TOKENS.
         |
         | Distinct from `max_characters`, which limits what goes OUT. This
         | limits what may come back, and it is the only setting on this list
         | that is directly a bill: an engine with no output ceiling will
         | cheerfully answer a two-line question with two thousand lines.
         |
         | Expressed in tokens rather than characters because that is the unit
         | every engine's API actually accepts.
         |
         | THE ONLY OUTPUT CEILING THERE IS, and every real driver reads it —
         | `maxOutputTokens` for Gemini, `max_tokens` on the `/chat/completions`
         | wire. `AiTextRequest` deliberately carries no ceiling of its own: one
         | a caller could express is one a caller could raise.
         */
        'max_output_tokens' => (int) env('LAPIS_AI_MAX_OUTPUT_TOKENS', 2048),

        /*
         | THE HARD CEILING ABOVE THE CEILING.
         |
         | `max_output_tokens` is the DEFAULT budget; this is the absolute
         | maximum any single call may be given, whatever else asks for more.
         | It exists because `AiUseCase::minimumOutputTokens()` may raise the
         | budget for a use case whose answer does not fit in the default — and
         | a raise with nothing above it is not a ceiling, which is the same
         | objection this file has always made to a caller-supplied one.
         |
         | So the arithmetic `AiGateway` does is closed on both sides:
         | `min(ceiling, max(default, use-case floor))`. An installation that
         | lowers this below `max_output_tokens` gets this number, because the
         | hard ceiling is the one that wins — that is what makes it hard.
         |
         | AND WHEN THIS IS SET BELOW A DECLARED MINIMUM, THE CALL REFUSES.
         | A use-case minimum is not a preference — it is the application
         | stating that below that number the answer cannot be produced at all.
         | Clamping it down therefore does not buy a cheaper answer; it buys
         | `truncated_answer`, deterministically, while the meter blames the
         | model for a setting on this line. Since 0.101.5 the gateway raises
         | `AiRequestFailed::misconfiguredBudget()` before the request is made,
         | so the contradiction is named where it was created. Setting this
         | below 3072 therefore turns OFF the síntese de acompanhamento — which
         | is a legitimate thing to want, and now a visible one.
         */
        'max_output_tokens_ceiling' => (int) env('LAPIS_AI_MAX_OUTPUT_TOKENS_CEILING', 8192),

        /*
         | Where the Gemini driver posts.
         |
         | A BASE, NOT AN ENDPOINT: the model is part of the path
         | (`/models/{model}:generateContent`), so the URL cannot be a fixed
         | string the way `chat-completions` allows. Configurable so a regional
         | or proxied deployment can be pointed elsewhere without a code change.
         */
        'gemini' => [
            'base_url' => rtrim((string) env(
                'LAPIS_AI_GEMINI_BASE_URL',
                'https://generativelanguage.googleapis.com/v1beta',
            ), '/'),

            /*
             * Models to try, in order, when the configured one answers that it
             * cannot serve this request — 404 (retired), 429 (quota) or 503
             * (capacity). Comma-separated; empty means no fallback and the
             * failure is reported as it always was.
             *
             * WHY THIS EXISTS. On 2026-09-01 Google retired `gemini-2.5-flash`
             * mid-service and the whole `flash` tier then spent the evening on
             * 503. Every one of those answers came back in under a second and
             * said, in effect, «not me, not now» — which is a statement about
             * one model, not about the request. The application had one model
             * and no second thought, so a teacher pressing the button got
             * nothing for hours.
             *
             * WHY IT IS EMPTY BY DEFAULT, and not a helpful list. A default
             * here is a model name frozen into the repository, and the whole
             * lesson of that day is that model names rot without warning. An
             * installation states what it has verified; nothing is inherited
             * from whoever wrote this file.
             */
            'fallback_models' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('LAPIS_AI_GEMINI_FALLBACK_MODELS', '')),
            ), static fn (string $model): bool => $model !== '')),
        ],

        /*
        |----------------------------------------------------------------------
        | Technical spend ceilings, per capability
        |----------------------------------------------------------------------
        |
        | THESE ARE NOT THE COMMERCIAL QUOTA. They are the ceiling that stops a
        | loop, a stuck client or a bad afternoon from turning into an invoice —
        | the same job the rate limiter does per minute, done per day and per
        | month. How many AI requests a Base/Pro/Institucional subscription
        | INCLUDES is a commercial decision that belongs in `plans.limits`,
        | where it can change without a deploy; a number written here would be
        | a product rule frozen in a config file (CLAUDE.md §31 — «change the
        | commercial composition of the plans»).
        |
        | `AiQuota` therefore reads a per-plan override FIRST
        | (`plans.limits['ai_quota'][capability][window]`) and falls back to
        | these. The override is unset on every seeded plan today, which is the
        | honest expression of «the technical ceiling is all that applies so
        | far». See docs/ai-core-contract.md.
        |
        | A NON-NUMERIC VALUE MEANS NO CEILING OF THAT KIND — an empty
        | environment variable is how an installation says «do not cap this»,
        | which is why these are not written as `(int) env(...)` like everything
        | above: `(int) ''` is 0, and 0 is a real, opposite instruction. Zero
        | means the capability is ceilinged shut, which is a valid way to turn
        | one off without touching the plans.
        |
        | THE NUMBERS BELOW ARE ORDERS OF MAGNITUDE, NOT PRODUCT FIGURES. They
        | are set relative to how expensive and how repeatable each capability
        | is: the help assistant is cheap and asked often, an analysis is dearer
        | and asked once per class per period, a rewrite is per paragraph. Any
        | of them can be changed in the backoffice, in `.env`, or overridden by
        | a plan, and none of them should ever be quoted as what a plan includes.
        |
        */
        'quotas' => [

            'help_assistant' => [
                'user_daily' => is_numeric($helpDaily = env('LAPIS_AI_HELP_USER_DAILY', 60))
                    ? (int) $helpDaily
                    : null,
                'organization_monthly' => is_numeric($helpMonthly = env('LAPIS_AI_HELP_ORGANIZATION_MONTHLY', 3000))
                    ? (int) $helpMonthly
                    : null,
            ],

            'ai_pedagogical_analysis' => [
                'user_daily' => is_numeric($analysisDaily = env('LAPIS_AI_PEDAGOGICAL_USER_DAILY', 40))
                    ? (int) $analysisDaily
                    : null,
                'organization_monthly' => is_numeric($analysisMonthly = env('LAPIS_AI_PEDAGOGICAL_ORGANIZATION_MONTHLY', 1500))
                    ? (int) $analysisMonthly
                    : null,
            ],

            'ai_assessment' => [
                'user_daily' => is_numeric($assessmentDaily = env('LAPIS_AI_ASSESSMENT_USER_DAILY', 40))
                    ? (int) $assessmentDaily
                    : null,
                'organization_monthly' => is_numeric($assessmentMonthly = env('LAPIS_AI_ASSESSMENT_ORGANIZATION_MONTHLY', 1500))
                    ? (int) $assessmentMonthly
                    : null,
            ],

            'ai_followup' => [
                'user_daily' => is_numeric($followupDaily = env('LAPIS_AI_FOLLOWUP_USER_DAILY', 40))
                    ? (int) $followupDaily
                    : null,
                'organization_monthly' => is_numeric($followupMonthly = env('LAPIS_AI_FOLLOWUP_ORGANIZATION_MONTHLY', 1500))
                    ? (int) $followupMonthly
                    : null,
            ],

            'ai_strategies' => [
                'user_daily' => is_numeric($strategiesDaily = env('LAPIS_AI_STRATEGIES_USER_DAILY', 40))
                    ? (int) $strategiesDaily
                    : null,
                'organization_monthly' => is_numeric($strategiesMonthly = env('LAPIS_AI_STRATEGIES_ORGANIZATION_MONTHLY', 1500))
                    ? (int) $strategiesMonthly
                    : null,
            ],

            'ai_reports' => [
                'user_daily' => is_numeric($reportsDaily = env('LAPIS_AI_REPORTS_USER_DAILY', 60))
                    ? (int) $reportsDaily
                    : null,
                'organization_monthly' => is_numeric($reportsMonthly = env('LAPIS_AI_REPORTS_ORGANIZATION_MONTHLY', 2000))
                    ? (int) $reportsMonthly
                    : null,
            ],

        ],

        /*
        |----------------------------------------------------------------------
        | Ceilings per plan, below the platform default
        |----------------------------------------------------------------------
        |
        | A plan key listed here gets a LOWER ceiling than `quotas` above for
        | the capability and window it names. `AiQuota::limit()` resolves:
        |
        |   1. the contracted plan version's own `limits['ai_quota']`, if set
        |   2. otherwise the SMALLER of this ceiling and the platform default
        |   3. a plan that is not listed here gets the platform default
        |
        | The smaller of the two, so raising the platform number in the
        | backoffice never raises a listed plan above its own ceiling, while
        | lowering it below the ceiling (0 included) still applies to
        | everybody. It follows the plan KEY, so it reaches organizations
        | already contracted on any version of that plan.
        |
        | An empty environment variable removes the plan ceiling.
        |
        */
        'plan_ceilings' => [
            'base' => [
                'help_assistant' => [
                    'user_daily' => is_numeric($baseHelpDaily = env('LAPIS_AI_HELP_BASE_USER_DAILY', 10))
                        ? (int) $baseHelpDaily
                        : null,
                ],
            ],
        ],

        /*
        |----------------------------------------------------------------------
        | The monthly token allowance of one user
        |----------------------------------------------------------------------
        |
        | Input plus output tokens of everything one user asked for in the
        | current calendar month, across every capability and every
        | organization they belong to. Empty means no ceiling; 0 means shut.
        |
        | The backoffice may override it (`platform_settings.ai_quotas`, under
        | the reserved key `ai_user_tokens`), and so may a plan version
        | (`limits['ai_user_tokens']['monthly']`), which wins.
        |
        | CHECKED BEFORE THE CALL, against what is already recorded: the call
        | that crosses the line goes through, so a month can end slightly above
        | the figure.
        |
        */
        'user_monthly_tokens' => is_numeric($userMonthlyTokens = env('LAPIS_AI_USER_MONTHLY_TOKENS', 500000))
            ? (int) $userMonthlyTokens
            : null,

        /*
        |----------------------------------------------------------------------
        | The institutional pool
        |----------------------------------------------------------------------
        |
        | A SECOND, WIDER CEILING FOR ONE KIND OF CUSTOMER. Where `quotas` above
        | are per capability, this is the organization's TOTAL across all of
        | them, plus an optional per-member share of that total. It applies only
        | to an organization holding `ai_institutional_pool` — see
        | `AiQuota::poolApplies()`.
        |
        | BOTH DEFAULTS ARE NULL, AND THAT IS THE DECISION. An institutional
        | contract's plafond is a commercial figure that belongs in that plan's
        | `limits['ai_pool']`, negotiated per contract; a default here would
        | invent one and would silently apply it to every Institucional
        | organization. Null means the mechanism is built, tested and inert
        | until a contract sets a number — «preparado para», which is what §18
        | and §20 of the brief ask for, rather than «imposto».
        |
        | The shape a contract writes into `plans.limits` is:
        |
        |     {"ai_pool": {"organization_monthly": 10000, "user_monthly": 400}}
        |
        | `user_monthly` may be omitted, and usually should be: a pool with no
        | individual ceiling is the simpler instrument, and the individual one
        | exists for the school that has been asked for it.
        |
        */
        'pool' => [
            'organization_monthly' => is_numeric($poolMonthly = env('LAPIS_AI_POOL_ORGANIZATION_MONTHLY', ''))
                ? (int) $poolMonthly
                : null,
            'user_monthly' => is_numeric($poolUserMonthly = env('LAPIS_AI_POOL_USER_MONTHLY', ''))
                ? (int) $poolUserMonthly
                : null,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Autoavaliação — modo só de leitura
    |--------------------------------------------------------------------------
    |
    | Uma contenção para a recuperação, não uma funcionalidade: com
    | `LAPIS_SELF_ASSESSMENT_READ_ONLY=true` NADA se escreve na autoavaliação
    | (respostas, modelos, perguntas), nem pelo professor nem pela ligação do
    | aluno. As respostas guardadas continuam visíveis. Existe para podermos
    | parar de mexer na autoavaliação enquanto se corrige ou restaura um estado,
    | sem retirar o módulo da vista de ninguém.
    |
    | O restauro de cópias de segurança TAMBÉM fica suspenso: um backup traz
    | autoavaliações, modelos e respostas, e restaurá-lo escreveria exatamente
    | o que o modo existe para impedir. A confirmação é recusada antes de se
    | escrever o que quer que seja e a cópia carregada fica guardada para ser
    | confirmada depois (ExecuteDataImport, DataImportController::confirm).
    |
    */

    'self_assessment' => [

        'read_only' => (bool) env('LAPIS_SELF_ASSESSMENT_READ_ONLY', false),

    ],

    /*
    |--------------------------------------------------------------------------
    | Numeração das lições — congelada
    |--------------------------------------------------------------------------
    |
    | Uma contenção para a recuperação, não uma funcionalidade: com
    | `LAPIS_LESSON_NUMBERING_FROZEN=true` nenhum número de lição que já exista
    | muda — nem pelo professor, nem pela renumeração automática, nem pela
    | passagem do número numa ausência. As aulas novas (sem número) continuam a
    | receber a sugestão. Restauros de cópias de segurança continuam permitidos.
    |
    | Serve para o cenário em que há números indicados à mão e é preciso corrigir
    | para a frente (docs/lesson-numbering-recovery.md): nenhum código, novo ou
    | antigo, reescreve entretanto o que o professor fixou.
    |
    */

    'lesson_numbering_frozen' => (bool) env('LAPIS_LESSON_NUMBERING_FROZEN', false),

    /*
    |--------------------------------------------------------------------------
    | «Aula não realizada» (`outcome = not_held`) — registo pelo professor
    |--------------------------------------------------------------------------
    |
    | DESLIGADO POR DEFEITO. O domínio, o backup e o restauro já a conhecem, mas
    | o pedido HTTP só a aceita com esta chave ligada: oferecer causas — a greve
    | entre elas — e a situação individual do professor é tratar dados novos, e
    | isso exige antes a atualização da Política de Privacidade e a validação
    | jurídica. Quem a liga em produção assume que isso já foi feito.
    |
    */

    'lesson_not_held_enabled' => (bool) env('LAPIS_LESSON_NOT_HELD_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Registos — Fase 1 (esquema 57): oferecer os valores novos
    |--------------------------------------------------------------------------
    |
    | DESLIGADA POR DEFEITO (plano do esquema 57, §4.2 e §5: publicação em dois
    | passos). A migração e o código que LÊ e APRESENTA os valores novos — os três
    | tipos (observação comportamental, empenho, equipamento indisponível), o TPC
    | «não aplicável», as frases rápidas, os materiais, o motivo, a aula de origem,
    | a advertência (G2) associada aos factos e o seu rótulo novo — entram com a
    | chave desligada (passo A). Desligada, nada disto se oferece nem se aceita numa
    | escrita (também no servidor; a aula de origem ignora-se), por
    | isso nenhum registo novo fica com um valor que o código anterior não sabe
    | ler, e reverter o código para antes da Fase 1 continua seguro. O que já foi
    | gravado lê-se sempre e mantém-se ao corrigir outra coisa; retirar um facto de
    | uma advertência continua possível. Ligá-la é o passo B: decisão do
    | responsável. O restauro de cópias não depende desta chave.
    |
    */

    'records_phase_one_enabled' => (bool) env('LAPIS_RECORDS_PHASE_ONE_ENABLED', false),

    /*
    | «Greve do professor»: declaração VOLUNTÁRIA e INDIVIDUAL da adesão do próprio
    | numa aula não realizada por greve (`outcome_teacher_situation = adhered`).
    | Desligado por defeito até a Política de Privacidade e o Acordo o descreverem
    | e a validação jurídica estar concluída. Controla SÓ esta opção: sem a chave
    | não se oferece nem se aceita «Greve do professor», mas «Greve» (sem
    | especificação) e «Greve — escola encerrada» funcionam sempre que
    | `lesson_not_held_enabled` estiver ligada. Desligá-la depois de haver
    | registos não apaga nem esconde nenhum: o que já foi gravado lê-se sempre
    | (ao titular) e mantém-se ao corrigir outra coisa.
    */
    'strike_adhesion_recording' => (bool) env('LAPIS_STRIKE_ADHESION_RECORDING', false),

    /*
    |--------------------------------------------------------------------------
    | Colaboração direta entre contas pessoais
    |--------------------------------------------------------------------------
    |
    | DESLIGADA POR DEFEITO (docs/colaboracao-entre-contas-pessoais.md, secções 9
    | e 13). Desligada, as rotas respondem 404, nada aparece na navegação nem nos
    | dados partilhados e nenhum email sai; as tabelas existem e ficam vazias. As
    | condições de ativação estão cumpridas desde a 0.259.0: liga-se no ambiente,
    | em conjunto com a data dos textos legais
    | (`legal.personal_collaboration_effective_from`).
    |
    | Os limites dos convites são os da secção 8, revisíveis com o uso.
    |
    */

    'personal_collaboration_enabled' => (bool) env('LAPIS_PERSONAL_COLLABORATION_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Partilha de materiais pedagógicos entre contas
    |--------------------------------------------------------------------------
    |
    | DESLIGADA POR DEFEITO (docs/partilha-de-materiais-entre-contas.md). Partilhar
    | um elemento de avaliação com outro utilizador do Lapispro, de qualquer escola,
    | por email: a pessoa recebe uma fotografia da estrutura tirada no envio. Exige
    | também a colaboração entre contas pessoais ligada (reutiliza os bloqueios, as
    | preferências e os avisos por email). Desligada, as rotas respondem 404, nada
    | aparece na navegação, nas páginas nem nos dados partilhados e nenhum email
    | sai; `cross_account_shares` fica vazia. `instrument_origins` regista também a
    | origem das cópias feitas a partir da partilha entre colegas da mesma escola, por
    | isso pode ter linhas com a chave desligada (a sua reversão recusa-se com dados).
    | Quem já tem partilhas continua a poder recusá-las e retirá-las. Liga-se no
    | ambiente, no mesmo dia em que vigoram os textos legais que a descrevem.
    |
    */

    'material_sharing_enabled' => (bool) env('LAPIS_MATERIAL_SHARING_ENABLED', false),

    // A validade (14 dias), o intervalo antes de repetir e a eliminação (30 dias) são os de
    // `personal_collaboration` (invitation_days, repeat_after_days, purge_after_days): os textos legais
    // citam-nos a partir daí. Enviar exige também `legal.material_sharing_effective_from` em vigor.
    'material_sharing' => [
        // Partilhas enviadas por conta, por dia (desde a meia-noite, hora de Lisboa).
        'per_day' => 30,
        // Partilhas à espera de resposta por conta, em simultâneo.
        'pending' => 50,
        // Mensagem facultativa de quem partilha.
        'message_max' => 500,
        // CONVITES A QUEM NÃO TEM CONTA (só com `legal.material_sharing_invitations_effective_from` em
        // vigor): um único email transacional por partilha. Os limites nunca mudam a resposta a quem
        // envia (MaterialShareInvitations): quando um trava, o convite simplesmente não sai.
        'invitations' => [
            // Convites enviados por conta, por dia (desde a meia-noite, hora de Lisboa).
            'per_day' => 10,
            // Convites à espera de resposta por conta, em simultâneo.
            'pending' => 20,
            // Convites que um mesmo endereço recebe, de todas as contas, em `window_days`.
            'per_address' => 3,
            // Com `refusals` convites recusados, com pedido para não receber mais ou expirados sem
            // resposta em `window_days`, a conta deixa de convidar quem não tem conta enquanto lá
            // estiverem (continua a partilhar com contas existentes).
            'refusals' => 5,
            'window_days' => 30,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Turma de demonstração (`/demonstracao`)
    |--------------------------------------------------------------------------
    |
    | DESLIGADA POR DEFEITO (resources/demo/LEIA-ME.md, ADR 0020). Desligada, as
    | rotas `/demonstracao/*` respondem 404 (o recálculo livre e «Usar este perfil
    | como ponto de partida» incluídos), o Painel não mostra os percursos de
    | entrada nem a ligação à demonstração e a chave `demoClassEnabled` não existe nas
    | props partilhadas: o produto fica como se a demonstração não existisse.
    | O gerador (`lapis:demo:build`) não depende dela. Liga-se no ambiente, e só
    | depois da validação funcional.
    |
    */

    'demo_class_enabled' => (bool) env('LAPIS_DEMO_CLASS_ENABLED', false),

    /*
    | A conta de demonstração interna (docs/conta-demonstracao-interna.md): quanto dura, no máximo, uma
    | sessão de demonstração aberta no Backoffice (entre 5 e 240 minutos).
    */
    'internal_demo' => [
        'session_minutes' => (int) env('LAPIS_INTERNAL_DEMO_SESSION_MINUTES', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Ensino Superior disponibilizado pelo próprio professor
    |--------------------------------------------------------------------------
    |
    | Protege a preferência «Níveis em que leciono», o primeiro acesso, o
    | alternador e a ativação autónoma (DEC-RESP-20261226-P). DESLIGADA por
    | omissão: sem ela nada muda para ninguém. Ligar exige autorização de
    | publicação e ativação.
    |
    | Só produz efeito com a versão dos documentos que descreve o ensino
    | superior em vigor (`lapis.legal.higher_education_effective_from`
    | alcançada, com os textos presentes): antes dessa data, ou sem ela, tudo
    | se comporta como com a chave desligada (`SelfService::enabled()`). O
    | acesso concedido pela plataforma não depende desta chave nem da data.
    |
    */

    'higher_education' => [
        'self_service_enabled' => (bool) env('LAPIS_HIGHER_EDUCATION_SELF_SERVICE_ENABLED', false),

        // Fim do período oficial de experimentação (AAAA-MM-DD, incluído): a validade das
        // ativações autónomas, revista aqui. Sem data, ninguém se ativa sozinho.
        'experimental_until' => env('LAPIS_HIGHER_EDUCATION_EXPERIMENTAL_UNTIL'),

        // PERÍODO DE CONCLUSÃO: dias, depois do fim do acesso (concessão ou exceção com data), em que se pode
        // consultar, terminar o trabalho em curso e exportar, sem criar de novo. Depois, só consulta e
        // exportação. 0 (omissão) = desligado.
        'conclusion_days' => (int) env('LAPIS_HIGHER_EDUCATION_CONCLUSION_DAYS', 0),

        // Modalidade «dados reais» das condições (App\Support\HigherEducation\Conditions). DESLIGADA por omissão:
        // ligar é a autorização do responsável, para todas as contas (`real_data_enabled`) ou só para as
        // organizações listadas (ids separados por vírgulas — a Fase 1). Em ambos os casos só se aplica com os
        // textos legais do ensino superior em vigor, a acessos que NÃO venham da ativação autónoma (essa continua
        // com dados fictícios) e a quem tenha a autenticação em dois passos ativa.
        'real_data_enabled' => (bool) env('LAPIS_HIGHER_EDUCATION_REAL_DATA_ENABLED', false),
        'real_data_organizations' => array_values(array_filter(array_map(
            'intval',
            explode(',', (string) env('LAPIS_HIGHER_EDUCATION_REAL_DATA_ORGANIZATIONS', '')),
        ))),

        // Comentários do docente sobre um estudante numa grelha de correção.
        'grid_comments' => (bool) env('LAPIS_HIGHER_EDUCATION_GRID_COMMENTS', false),

        // Limite experimental próprio de estudantes do superior (0 = sem limite). A exclusão dos
        // 300 do plano vale sempre; este limite só na ativação autónoma. Uma variável vazia ou
        // ilegível vale 500, e não «sem limite».
        'experimental_student_limit' => is_numeric($higherStudentLimit = env('LAPIS_HIGHER_EDUCATION_EXPERIMENTAL_STUDENT_LIMIT', 500))
            ? (int) $higherStudentLimit
            : 500,
    ],

    /*
    |--------------------------------------------------------------------------
    | Áreas experimentais (App\Support\ExperimentalAreas)
    |--------------------------------------------------------------------------
    |
    | Uma área especializada que se experimenta por uma concessão temporária
    | com data comum de fim, sem plano novo e sem tocar no período experimental
    | do Pro. Tudo DESLIGADO por omissão: sem estas variáveis nada muda para
    | ninguém. Ligar exige autorização de publicação e ativação.
    |
    | `activation`: off (omissão) | request (pedido, decide a plataforma) |
    | self_service (o próprio professor ativa). Um valor desconhecido vale off.
    | `until`: último dia incluído (AAAA-MM-DD), lido no fuso da organização.
    | Sem data, ou com uma data passada ou ilegível, a área está fechada.
    | A área só abre também com a versão legal que a descreve em vigor
    | (`lapis.legal.special_education_effective_from` alcançada): sem ela está
    | fechada em todas as superfícies, mesmo em request ou self_service.
    | As condições específicas (`config/experimental_area_conditions.php`) e a
    | sua página pública só existem com a área aberta em request ou
    | self_service; os pedidos de acesso só com request, e a ativação pelo
    | próprio (aceitar e ativar num só passo) só com self_service.
    |
    */

    'experimental_areas' => [
        'accompaniment' => [
            'activation' => env('LAPIS_EXPERIMENTAL_ACCOMPANIMENT_ACTIVATION', 'off'),
            'until' => env('LAPIS_EXPERIMENTAL_ACCOMPANIMENT_UNTIL'),
            // Data (AAAA-MM-DD) desde a qual vigoram as condições específicas da área, mostrada na
            // página pública. Sem data, a página não mostra nenhuma (não se inventa uma vigência).
            'conditions_from' => env('LAPIS_EXPERIMENTAL_ACCOMPANIMENT_CONDITIONS_FROM'),
        ],
    ],

    'personal_collaboration' => [
        // Validade de um convite sem resposta.
        'invitation_days' => 14,
        // Convites enviados por conta, por dia (desde a meia-noite, hora de Lisboa).
        'invitations_per_day' => 10,
        // Convites pendentes por conta, em simultâneo.
        'pending_invitations' => 20,
        // Repetir um convite ao mesmo endereço só depois de o anterior expirar ou ser recusado há este número de dias.
        'repeat_after_days' => 30,
        // Eliminação de um convite que terminou sem relação (expirado, recusado ou revogado).
        'purge_after_days' => 30,
        // Linha de apresentação do convite.
        'introduction_max' => 140,
        // Tentativas de resgatar um código, por conta e por hora.
        'code_attempts_per_hour' => 10,
        // Procurar colegas pelo nome (secção 16). Existe só com `legal.colleague_search_effective_from` em vigor.
        'name_search' => [
            // Letras da palavra mais comprida procurada.
            'min_letters' => 3,
            // Pessoas mostradas por pesquisa; havendo mais, pede-se um nome mais completo.
            'results' => 10,
            // Pesquisas por conta, por minuto e por dia (hora de Lisboa).
            'per_minute' => 10,
            'per_day' => 60,
            // Validade da referência com que se convida alguém encontrado.
            'reference_minutes' => 15,
            // Informação profissional, opcional.
            'professional_info_max' => 80,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Sala de Aula (Fase 1, experimental)
    |--------------------------------------------------------------------------
    |
    | O ecrã projetado da aula: temporizador, leitura individual, ambientes,
    | frases, sinal sonoro e cortina. DESLIGADA por omissão: com a flag
    | desligada a rota responde 404 e nenhuma entrada a mostra. É o contrato
    | para a experimentação numa aula real antes de qualquer exposição pública
    | — liga-se por CLASSROOM_ENABLED=true num ambiente escolhido ou, só para
    | algumas contas, por LAPIS_CLASSROOM_PILOT_USER_IDS.
    |
    | Não toca em planos, módulos nem limites. As preferências e os textos do
    | próprio professor ficam na conta (`classroom_settings` e
    | `classroom_items`, docs/sala-de-aula.md). Nunca mostra dados de alunos,
    | não usa IA e não faz pedidos a serviços externos.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Aprendizagens com identidade (biblioteca e associação às questões)
    |--------------------------------------------------------------------------
    |
    | A biblioteca pessoal de aprendizagens (conteúdos, competências,
    | aprendizagens essenciais escritas pelo professor) e a associação de cada
    | questão da grelha a uma ou mais delas. DESLIGADA por omissão: com a flag
    | desligada as rotas respondem 404 e a grelha fica exatamente como era.
    | Liga-se por LAPIS_LEARNINGS_ENABLED=true num ambiente escolhido.
    |
    | Não toca em planos, módulos, limites nem no motor de cálculo. Nunca usa
    | IA nem faz pedidos a serviços externos; não tem dados de alunos.
    |
    */

    'learnings' => [
        'enabled' => filter_var(env('LAPIS_LEARNINGS_ENABLED', false), FILTER_VALIDATE_BOOL),
    ],

    'classroom' => [
        'enabled' => filter_var(env('CLASSROOM_ENABLED', false), FILTER_VALIDATE_BOOL),
        // Ensaio individual, com a flag desligada: ids de utilizador separados por
        // vírgulas (App\Support\Classroom\ClassroomAccess). Nunca escrever ids no repositório.
        'pilot_user_ids' => ClassroomAccess::parseUserIds(env('LAPIS_CLASSROOM_PILOT_USER_IDS')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Personagem «Lápis»
    |--------------------------------------------------------------------------
    |
    | Interruptor do servidor, DESLIGADO por omissão: sem ele, a aplicação não
    | muda. Ligado, há «Ajuda» e «Reportar problema» na barra de topo e cada
    | professor escolhe a presença da figura, que nasce «Desligada». Ver
    | docs/lapis-personagem.md.
    |
    */

    'character' => [
        'enabled' => (bool) env('LAPIS_CHARACTER_ENABLED', false),
        // Pasta, relativa a `public/`, dos recursos gráficos. São materiais privados e
        // NÃO estão no repositório: sem os ficheiros não há figura.
        'assets' => env('LAPIS_CHARACTER_ASSETS', 'lapis'),
        // Contas criadas a partir desta data (AAAA-MM-DD) são «novas» e veem o cartão de
        // acolhimento. Vazio: ninguém o vê.
        'new_accounts_since' => env('LAPIS_CHARACTER_NEW_ACCOUNTS_SINCE'),
    ],

];
