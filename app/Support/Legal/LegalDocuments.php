<?php

namespace App\Support\Legal;

use App\Support\Collaboration\PersonalCollaboration;
use App\Support\Commercial\CommercialOffer;
use App\Support\Retention\RetentionPolicy;
use App\Support\Sharing\MaterialSharing;

/**
 * ⚠️ TEXTO TÉCNICO/FACTUAL — REQUER REVISÃO JURÍDICA ANTES DA DIVULGAÇÃO A
 * UTILIZADORES REAIS.
 *
 * Cada frase aqui foi escrita a partir do que o código faz, verificado no
 * código, e não a partir de um modelo de termos genérico. Ver `docs/legal.md`
 * para a auditoria que sustenta cada afirmação e para a lista dos pontos que
 * dependem de validação jurídica.
 *
 * TRÊS DOCUMENTOS, E A RAZÃO DE SEREM TRÊS:
 *
 * - `terms()` regula a relação comercial e de utilização.
 * - `privacy()` descreve os tratamentos em que a HORIZONLEVEL é RESPONSÁVEL:
 *   a conta do professor, a segurança, o suporte, a relação comercial.
 * - `processing()` é o acordo de tratamento para os dados dos ALUNOS, em que
 *   a HORIZONLEVEL é SUBCONTRATANTE do professor. É um documento distinto
 *   porque é uma figura jurídica distinta, e misturá-lo com a Política de
 *   Privacidade é o erro que faz uma plataforma parecer estar a decidir
 *   finalidades pedagógicas que não decide.
 *
 * A REPARTIÇÃO É A ESPINHA DE TUDO O QUE SE SEGUE, E NÃO PODE PRESSUPOR QUEM
 * É O RESPONSÁVEL. Um professor pode exercer a atividade a título próprio e
 * determinar ele mesmo as finalidades — e ser o responsável. Outro atua sob a
 * autoridade de uma escola ou agrupamento, e nesse caso o responsável é a
 * instituição. Os documentos não escolhem por ele: dizem que quem introduz
 * dados de alunos deve fazê-lo enquanto responsável ou devidamente autorizado
 * pelo responsável competente, e comportam as duas situações.
 *
 * O que é constante é o outro lado: quando a HORIZONLEVEL trata esses dados
 * apenas para prestar o serviço, atua como subcontratante. Não determina as
 * finalidades pedagógicas nem define a base jurídica aplicável — e é isso, e
 * não uma afirmação sobre quem é o responsável, que os textos declaram.
 *
 * ESTÁ EM PHP E NÃO NOS COMPONENTES VUE por uma razão prática: o SSR do
 * Inertia está desligado, pelo que texto escrito dentro de um `.vue` não
 * chega à resposta e nenhum teste de servidor lhe pode tocar. Daqui, o
 * conteúdo viaja no payload do Inertia — que está no HTML — e
 * `LegalPagesTest` consegue afirmar que a secção de menores existe, que
 * nenhum placeholder é apresentado como facto, e que a descrição da IA não
 * promete o que o produto não faz.
 *
 * O QUE NUNCA DEVE ENTRAR AQUI: um fornecedor que não esteja verificado, uma
 * base legal que ninguém validou, uma classificação de risco ao abrigo do
 * Regulamento da IA, um foro exclusivo, uma certificação, um DPO, ou uma
 * promessa de segurança absoluta.
 */
class LegalDocuments
{
    /**
     * A versão dos Termos, para efeitos de registo de aceitação.
     *
     * É A PRÓPRIA DATA DE ENTRADA EM VIGOR, e não um número à parte. Dois
     * valores que têm de concordar são duas oportunidades para deixarem de
     * concordar, e o que fica errado é invisível: nada rebenta, a conta só
     * passa a dizer que aceitou uma versão que nunca existiu.
     */
    public static function termsVersion(): string
    {
        return self::termsEffectiveFrom();
    }

    /**
     * A data de entrada em vigor dos Termos: a escrita à mão (`terms_effective_from`) ou, se for posterior, a da
     * versão das condições comerciais (0.216.0), a da colaboração entre contas (0.259.0), a da pesquisa de colegas pelo nome (0.271.0) ou a do acesso do aluno à autoavaliação (0.285.0) ou as da partilha de materiais pedagógicos e dos seus convites, ou a da Declaração de Responsabilidade do Utilizador, ou a dos textos da inteligência artificial, quando já estão em vigor. O texto novo nunca aparece com a data
     * antiga, e uma conta criada depois da data regista a versão nova (`CreateNewUser`, `IssueConsent`).
     */
    public static function termsEffectiveFrom(): string
    {
        return max(
            (string) config('lapis.legal.terms_effective_from'),
            PrivacyVersion::commercialTermsAt()?->toDateString() ?? '',
            PrivacyVersion::personalCollaborationAt()?->toDateString() ?? '',
            PrivacyVersion::colleagueSearchAt()?->toDateString() ?? '',
            PrivacyVersion::selfAssessmentAccessAt()?->toDateString() ?? '',
            PrivacyVersion::founderRenewalAt()?->toDateString() ?? '',
            PrivacyVersion::higherEducationAt()?->toDateString() ?? '',
            PrivacyVersion::materialSharingAt()?->toDateString() ?? '',
            PrivacyVersion::materialSharingInvitationsAt()?->toDateString() ?? '',
            PrivacyVersion::termsResponsibilityAt()?->toDateString() ?? '',
            PrivacyVersion::aiTextsAt()?->toDateString() ?? '',
        );
    }

    /**
     * A renovação dos Membros Fundadores, nos dois regimes (ADR-0023). Os valores e a data que os separa vêm de
     * `config/billing.php`, de onde o checkout os tira.
     *
     * @return list<string>
     */
    private static function founderRenewalParagraphs(): array
    {
        $until = PrivacyVersion::founderRenewalAt();

        if ($until === null) {
            return [];
        }

        $instant = $until->format('H:i').' de '.CommercialOffer::legacyUntilLabel().' (hora de Lisboa)';
        $legacyPrice = CommercialOffer::money((int) config('billing.founder.legacy_renewal_price_cents'));
        $firstPrice = CommercialOffer::money((int) config('billing.founder.price_cents'));
        $discount = (int) config('billing.founder.renewal_discount_percent');

        return [
            'Membro Fundador é uma condição de adesão ao plano Pro, e não um plano diferente. O benefício na renovação depende do momento em que o lugar de Membro Fundador foi adquirido, isto é, reservado no pedido de subscrição.',
            'Lugares adquiridos antes das '.$instant.': a renovação anual mantém o valor de '.$legacyPrice.', desde que as renovações sejam consecutivas.',
            'Lugares adquiridos a partir desse momento: '.$firstPrice.' nos primeiros 12 meses; em cada renovação anual consecutiva, '.$discount.' % de desconto sobre o preço regular em vigor no momento do pedido de renovação.',
            'Em nenhum dos casos a renovação é automática: é pedida por si e paga como a subscrição. É consecutiva quando o pedido é feito até ao último dia do período já pago, inclusive, e o pagamento é feito dentro do prazo indicado no pedido.',
            'Se o período pago terminar sem uma renovação pedida e paga nesses prazos, ou se de outra forma houver uma interrupção, o benefício de renovação perde-se, e uma subscrição posterior é feita ao preço regular em vigor.',
            'O reembolso do primeiro pagamento, incluindo o que resulte do exercício do direito de resolução, faz cessar a condição de Membro Fundador e liberta o lugar; uma subscrição posterior é feita às condições então em vigor.',
        ];
    }

    /**
     * A versão em vigor do Acordo: a data escrita à mão ou, se for posterior, a da versão mais recente que o
     * altera (quando em vigor). O texto novo nunca aparece com a data antiga.
     */
    public static function processingEffectiveFrom(): string
    {
        return max(
            (string) config('lapis.legal.processing_effective_from'),
            PrivacyVersion::lessonServiceAt()?->toDateString() ?? '',
            PrivacyVersion::aiProviderAt()?->toDateString() ?? '',
            PrivacyVersion::aiSecondProviderAt()?->toDateString() ?? '',
            PrivacyVersion::personalCollaborationAt()?->toDateString() ?? '',
            PrivacyVersion::selfAssessmentAccessAt()?->toDateString() ?? '',
            PrivacyVersion::higherEducationAt()?->toDateString() ?? '',
            PrivacyVersion::materialSharingAt()?->toDateString() ?? '',
            PrivacyVersion::specialEducationAt()?->toDateString() ?? '',
            PrivacyVersion::aiTextsAt()?->toDateString() ?? '',
        );
    }

    /**
     * As versões dos três documentos em vigor agora — o que uma aceitação regista que se aceitou.
     *
     * @return array{terms_version: string, processing_version: string, privacy_version: string}
     */
    public static function documentVersions(): array
    {
        return [
            'terms_version' => self::termsEffectiveFrom(),
            'processing_version' => self::processingEffectiveFrom(),
            'privacy_version' => PrivacyVersion::effectiveDate(),
        ];
    }

    /**
     * As versões dos documentos que uma aceitação já feita pode ter para continuar a valer: as em vigor e, com a
     * Declaração de Responsabilidade do Utilizador em vigor, as que vigorariam sem ela. A versão com a declaração muda
     * as datas dos Termos e da Política, mas não pede outra vez o que as condições do Ensino Superior já pediram: a
     * declaração aceita-se uma vez, na aceitação transversal (`LegalAcceptance`), e uma condição específica não a repete.
     *
     * @return list<array{terms_version: string, processing_version: string, privacy_version: string}>
     */
    public static function acceptableDocumentVersions(): array
    {
        $current = self::documentVersions();

        if (! PrivacyVersion::describesTermsResponsibility()) {
            return [$current];
        }

        $before = PrivacyVersion::withoutTermsResponsibility(fn (): array => self::documentVersions());

        return $before === $current ? [$current] : [$current, $before];
    }

    /** A âncora permanente da Declaração de Responsabilidade do Utilizador nos Termos (`/termos#…`). */
    public const DECLARATION_ANCHOR = 'declaracao-de-responsabilidade';

    /**
     * A versão da Declaração de Responsabilidade do Utilizador em vigor, ou nulo sem ela. É a data em que o seu texto
     * entrou em vigor e só muda quando esse texto muda — não com cada versão dos Termos.
     */
    public static function declarationVersion(): ?string
    {
        return PrivacyVersion::termsResponsibilityAt()?->toDateString();
    }

    /** A declaração está nos Termos em vigor (ou na versão lida por data, `PrivacyVersion::asOf`). */
    private static function describesTermsResponsibility(): bool
    {
        return PrivacyVersion::describesTermsResponsibility();
    }

    /**
     * A secção «Declaração de Responsabilidade do Utilizador» dos Termos. Serve quem trabalha por conta própria e quem
     * trabalha numa escola, agrupamento, instituição de ensino superior ou entidade formadora, pública ou privada. Não
     * exclui responsabilidades da HORIZONLEVEL, não substitui o fundamento do tratamento, e não pede a ninguém que
     * declare poderes de representação que não tem: o Acordo em representação só o aceita quem tem esses poderes.
     *
     * @return list<string>
     */
    private static function responsibilityDeclarationParagraphs(): array
    {
        return [
            'Ao utilizar o Lapispro através da sua conta, o utilizador declara que o faz no exercício da sua atividade profissional — por conta própria ou ao serviço de uma escola, agrupamento, instituição de ensino superior, entidade formadora ou outra entidade — e que dispõe da legitimidade e das autorizações necessárias para utilizar a plataforma e para tratar os dados pessoais que nela introduzir ou a que tenha acesso, enquanto responsável pelo tratamento ou com a autorização do responsável pelo tratamento competente.',
            'Quando aceita o Acordo de Tratamento de Dados em representação da entidade responsável pelo tratamento, declara dispor dos poderes necessários para o fazer. Não lhe é pedido que declare poderes que não tem: se atuar sob a autoridade de uma escola, agrupamento, instituição ou outra entidade sem poderes para a representar, a sua aceitação do Acordo não vincula essa entidade, que o pode aceitar diretamente ou celebrar connosco um acordo próprio. Um acordo já celebrado com a entidade prevalece e não é substituído nem duplicado pela aceitação individual.',
            'O utilizador compromete-se a cumprir a legislação aplicável em matéria de proteção de dados pessoais, as orientações e normas da instituição em que exerce funções, quando aplicáveis, e os deveres de confidencialidade inerentes à sua atividade profissional.',
            'Compromete-se a introduzir apenas os dados adequados, pertinentes e limitados ao que é necessário para as finalidades pedagógicas e profissionais a que se destinam, respeitando os direitos dos respetivos titulares.',
            'Compromete-se ainda a assegurar que a informação que introduz, consulta, importa, exporta ou partilha através da plataforma é utilizada no âmbito das suas competências e das autorizações de que dispõe.',
            'O utilizador é responsável pela utilização que faz da plataforma e pelo cumprimento das obrigações legais, profissionais e institucionais que lhe sejam aplicáveis, sem prejuízo das responsabilidades próprias da '.self::entity().', titular do Lapispro, que esta declaração não exclui nem transfere — designadamente as que lhe cabem enquanto responsável pelo tratamento dos dados da conta e enquanto subcontratante, nos termos do Acordo de Tratamento de Dados.',
            'Esta declaração não substitui o fundamento jurídico do tratamento, que cabe ao responsável pelo tratamento, nem equivale ao consentimento dos titulares dos dados. Aplica-se a todas as funcionalidades, áreas e planos do Lapispro, incluindo os que venham a existir, e não volta a ser pedida em cada ação nem em cada área: as condições específicas de uma área remetem para ela.',
        ];
    }

    /**
     * A identidade do responsável, e o que falta dela.
     *
     * @return array{name: ?string, vat: ?string, address: ?string, privacy_email: ?string, complete: bool}
     */
    public static function controller(): array
    {
        $values = [
            'name' => self::setting('controller_name'),
            'vat' => self::setting('controller_vat'),
            'address' => self::setting('controller_address'),
            'privacy_email' => self::setting('privacy_email'),
        ];

        return [...$values, 'complete' => ! in_array(null, $values, true)];
    }

    private static function setting(string $key): ?string
    {
        $value = config("lapis.legal.{$key}");

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * Um contacto oficial, ou uma formulação que não promete um endereço que
     * não existe.
     *
     * Os três estão configurados; este fallback existe para que uma instalação
     * que os limpe não passe a mostrar a palavra «null» a meio de uma frase.
     */
    private static function contact(string $key): string
    {
        return self::setting($key) ?? 'o contacto indicado nesta página';
    }

    /** A entidade, por extenso, ou uma perífrase que não inventa um nome. */
    private static function entity(): string
    {
        return self::setting('controller_name') ?? 'entidade responsável indicada no fim desta página';
    }

    /**
     * Os prazos que a aplicação cumpre mesmo, lidos de onde são cumpridos.
     *
     * NÃO SE ESCREVE UM PRAZO À MÃO NUM DOCUMENTO LEGAL quando o número vive
     * numa configuração que uma tarefa agendada lê todas as noites. Um texto
     * que diz «60 dias» enquanto o comando apaga aos 90 é pior do que um texto
     * que não diz prazo nenhum.
     */
    private static function closureDays(): int
    {
        return (int) config('retention.personal_account_closure_days');
    }

    private static function exportHours(): int
    {
        return (int) config('retention.data_export_availability_hours');
    }

    /*
     * Os prazos que `usage:prune` aplica de hora a hora às métricas de
     * utilização, lidos de onde são cumpridos. O dos eventos nunca é maior do
     * que o dos agregados — a mesma regra que RetentionPolicy::usageEventsDays()
     * aplica à rotina.
     */
    private static function usageEventsDays(): int
    {
        return app(RetentionPolicy::class)->usageEventsDays();
    }

    private static function usageRollupsDays(): int
    {
        return app(RetentionPolicy::class)->usageRollupsDays();
    }

    /**
     * A Política só descreve as métricas de utilização depois de a recolha ter
     * sido ativada (PrivacyVersion). Antes disso não há tratamento a descrever,
     * e descrevê-lo seria afirmar o que não acontece.
     */
    private static function describesUsageMetrics(): bool
    {
        return PrivacyVersion::describesUsageMetrics();
    }

    /**
     * O texto do serviço letivo (aulas não realizadas, greve, correções) só aparece quando a versão que o descreve
     * está EM VIGOR (PrivacyVersion::lessonServiceAt): com a data dessa versão e nunca com a anterior. A
     * pré-visualização da versão anunciada (`?versao=proxima`) e as versões por data constroem-se no instante em que
     * vigoram (`PrivacyVersion::asOf`), e por isso também passam por aqui.
     */
    private static function describesLessonService(): bool
    {
        return PrivacyVersion::describesLessonService();
    }

    /**
     * A VERSÃO QUE IDENTIFICA O FORNECEDOR DE IA (0.215.0). Só aparece quando a sua data está definida e já
     * chegou (`PrivacyVersion::aiProviderAt`): definir a data é o ato deliberado de publicar o texto, depois de
     * confirmados os elementos contratuais da conta do fornecedor e feita a validação jurídica. Até lá os três
     * documentos mostram o texto anterior, com a data anterior.
     */
    private static function describesAiProvider(): bool
    {
        return PrivacyVersion::describesAiProvider();
    }

    /**
     * A VERSÃO QUE ACRESCENTA O SEGUNDO PRESTADOR DE IA (0.250.0). Só com a sua data alcançada
     * (`PrivacyVersion::aiSecondProviderAt`), ou na pré-visualização anunciada. Os dois prestadores ficam
     * disponíveis: o texto acrescenta, não substitui. Até lá os documentos ficam palavra por palavra como estavam.
     */
    private static function describesAiSecondProvider(): bool
    {
        return PrivacyVersion::describesAiSecondProvider();
    }

    /**
     * A VERSÃO QUE DESCREVE OS REGISTOS DE UTILIZAÇÃO DA IA (0.250.0): o que se regista, quem consulta por pessoa
     * e com que fundamento, o prazo e o limite mensal. Tem data própria e não depende de nenhum prestador.
     */
    private static function describesAiUsageRecords(): bool
    {
        return PrivacyVersion::describesAiUsageRecords();
    }

    /**
     * A VERSÃO DAS CONDIÇÕES COMERCIAIS (0.216.0): os Termos descrevem a subscrição, o pagamento, a faturação, a
     * livre resolução e as reclamações, e a Política indica os dados de faturação. Só aparece quando a sua data
     * está definida e já chegou (`PrivacyVersion::commercialTermsAt`); até lá os documentos mostram o texto anterior,
     * com a data anterior.
     */
    private static function describesCommercialTerms(): bool
    {
        return PrivacyVersion::describesCommercialTerms();
    }

    /**
     * A VERSÃO QUE DESCREVE A COLABORAÇÃO ENTRE CONTAS (0.259.0): os Termos, a Política e o Acordo descrevem a
     * troca de pedidos de colaboração entre contas pessoais. Só com a sua data alcançada
     * (`PrivacyVersion::personalCollaborationAt`); até lá os documentos ficam palavra por palavra como estavam.
     */
    private static function describesPersonalCollaboration(): bool
    {
        return PrivacyVersion::describesPersonalCollaboration();
    }

    /**
     * A VERSÃO QUE DESCREVE O ACESSO DO ALUNO À AUTOAVALIAÇÃO (0.285.0): o aluno não tem conta, mas pode preencher a
     * sua autoavaliação numa sessão temporária (`PublicSelfAssessmentController`, `SelfAssessmentGrant`). Só com a
     * sua data alcançada (`PrivacyVersion::selfAssessmentAccessAt`).
     */
    private static function describesSelfAssessmentAccess(): bool
    {
        return PrivacyVersion::describesSelfAssessmentAccess();
    }

    /**
     * A VERSÃO QUE DESCREVE A PARTILHA DE MATERIAIS PEDAGÓGICOS ENTRE UTILIZADORES: os Termos, a Política e o Acordo
     * descrevem a partilha da estrutura de um material com outro professor. Só com a sua data alcançada
     * (`PrivacyVersion::materialSharingAt`); até lá os documentos ficam palavra por palavra como estavam.
     */
    private static function describesMaterialSharing(): bool
    {
        return PrivacyVersion::describesMaterialSharing();
    }

    /**
     * A VERSÃO QUE ACRESCENTA OS CONVITES DE PARTILHA A QUEM NÃO TEM CONTA: só com a sua data e com a da partilha
     * alcançadas (`PrivacyVersion::materialSharingInvitationsAt`). Até lá o texto descreve só a partilha entre contas
     * existentes.
     */
    private static function describesMaterialSharingInvitations(): bool
    {
        return PrivacyVersion::describesMaterialSharingInvitations();
    }

    /**
     * A VERSÃO QUE DESCREVE A ÁREA «EDUCAÇÃO ESPECIAL E INCLUSÃO» (módulo `accompaniment`): a Política ganha a secção
     * própria e corrige «Categorias especiais de dados» e «Dados dos alunos»; o Acordo nomeia as categorias e os
     * titulares. Só com a sua data alcançada (`PrivacyVersion::specialEducationAt`); até lá os documentos ficam palavra
     * por palavra como estavam. Cada afirmação tem a sua origem no código em docs/legal.md, «Educação Especial e
     * Inclusão».
     */
    private static function describesSpecialEducation(): bool
    {
        return PrivacyVersion::describesSpecialEducation();
    }

    /**
     * A VERSÃO QUE ACERTA OS TEXTOS DA INTELIGÊNCIA ARTIFICIAL com a ativação por funcionalidade
     * (`PrivacyVersion::aiTextsAt`). Só com a sua data alcançada; até lá os documentos ficam palavra por palavra como
     * estavam. Cada afirmação tem a sua origem no código em docs/legal.md, «Textos da inteligência artificial».
     */
    private static function describesAiTexts(): bool
    {
        return PrivacyVersion::describesAiTexts();
    }

    /**
     * A secção «Educação Especial e Inclusão» da Política. O que se diz guardar é o que os modelos da área guardam; o
     * que se diz cifrado são os casts `encrypted` desses modelos; quem lê é `StudentAccess` com `StudentReadingTable`;
     * a exclusão da IA é `AccompanimentAiExclusionTest` e `AiSensitiveInformationArchitectureTest`; a sessão de suporte
     * sem leitura nem alterações é `EnforceSupportSessionReservedAreas` (e `RefusesDuringImpersonation` nos controladores). Os papéis são os que os documentos já
     * dizem: o fundamento para categorias especiais é do responsável pelo tratamento, e o texto não o inventa.
     *
     * @return list<string>
     */
    private static function specialEducationParagraphs(): array
    {
        return [
            'A área «Educação Especial e Inclusão» só está disponível nas organizações em que foi ativada. Permite a um profissional acompanhar individualmente um aluno — mesmo que não seja aluno de uma turma sua — e registar o trabalho desse acompanhamento. Os dados desta área são dados dos alunos: as finalidades são determinadas pelo responsável pelo tratamento, e o regime aplicável é o do Acordo de Tratamento de Dados.',
            'O que a área regista: o acompanhamento (quem acompanha, o aluno, o tipo de responsabilidade, as datas, a finalidade e a informação partilhada); os objetivos individuais, organizados por áreas — por exemplo, comunicação, leitura, escrita, autonomia ou competências sociais —, com a situação inicial, o resultado esperado, as estratégias, os critérios de monitorização, as observações e as revisões; os apoios do horário e o diário de intervenção, com as sessões, a presença de cada aluno, o sumário, os próximos passos, as observações individuais e a apreciação de cada sessão; o perfil pedagógico (interesses, potencialidades e atividades fora da escola); a caderneta pedagógica; as sínteses de avaliação; e as medidas de suporte ancoradas no aluno — incluindo as seletivas e adicionais —, com as suas revisões e, quando existe, o conteúdo da adaptação curricular. Na turma — em todas as organizações, e não só nas que têm esta área —, os professores que a lecionam podem ainda registar a caracterização pedagógica de cada aluno, que inclui potencialidades, interesses, necessidades, barreiras à aprendizagem e participação.',
            'Os campos estruturados desta área não pedem diagnósticos, relatórios clínicos nem dados de saúde, e a área não tem campos para anexar documentos sobre o aluno. Mas a natureza do acompanhamento — o facto de um aluno ter um acompanhamento individual, objetivos individuais, apoios ou medidas seletivas ou adicionais — pode permitir inferir que tem necessidades educativas específicas, ou revelar informação relacionada com deficiência ou saúde. É por isso que estes dados têm as proteções descritas a seguir.',
            'Minimização: registe apenas o que é necessário à finalidade pedagógica — o funcionamento do aluno, as suas necessidades de aprendizagem e as estratégias —, e não diagnósticos nem informação clínica. Um aluno acompanhado que não está numa turma de quem o acompanha pode ser identificado por um pseudónimo, pelas iniciais ou pelo nome, à escolha de quem o regista: o nome nunca é obrigatório.',
            'Quem acede: na aplicação, apenas os profissionais autorizados. Lê e regista o acompanhamento quem o tem em vigor; quando o acompanhamento termina, ou chega o seu fim, o acesso cessa no pedido seguinte, mas quem escreveu continua a poder ler as suas próprias sessões do diário e os seus registos da caderneta enquanto pertencer à organização. Pertencer à mesma organização, ou administrá-la, não dá acesso ao conteúdo: quem atribui os acompanhamentos vê a lista das atribuições que gere, e não o que nelas se escreve. Quem acompanha um aluno lê a identificação necessária, as turmas, as medidas ativas e as adaptações à avaliação, mas não as classificações, os registos, a caracterização nem o resto do que os professores das turmas escreveram sobre ele, salvo o perfil pedagógico e os registos da caderneta que partilhem com os professores do aluno.',
            'Os professores das turmas do aluno sabem que ele é acompanhado, por quem e com que responsabilidade, e veem os apoios planeados (quando e em que modalidade), as medidas que se aplicam à turma, as adaptações que lhes compete aplicar e o que quem acompanha marcar, item a item, para partilhar com eles. O perfil pedagógico é um registo comum a quem trabalha hoje com o aluno, na turma ou no acompanhamento. Os professores das turmas não veem o diário nem as observações individuais e os próximos passos que não tenham sido marcados para partilha. As anotações privadas nunca são partilhadas. Numa escola ou agrupamento, a história do acompanhamento pertence à instituição: mantém a autoria original depois da saída do profissional, e quem passar a acompanhar o aluno lê dela o que lhe for permitido, nunca as anotações privadas.',
            'Cifra: os textos livres que o professor escreve sobre o aluno nesta área e na caracterização pedagógica são guardados cifrados na base de dados, tal como a identificação do aluno. A designação e o local dos apoios, as etiquetas do diário e os dados estruturados — por exemplo, a designação e o nível de uma medida, a área de um objetivo, as datas ou a presença numa sessão — não são cifrados: estão protegidos pelas autorizações verificadas no servidor e pelo isolamento entre organizações descritos em «Segurança».',
            'Inteligência artificial: nenhuma funcionalidade de inteligência artificial recebe os dados desta área — nem os acompanhamentos, os objetivos, os apoios e o diário, o perfil pedagógico, a caderneta, as sínteses ou a caracterização pedagógica, nem as medidas seletivas e adicionais, das quais não é comunicada sequer a existência. A exclusão está na própria arquitetura da aplicação e é verificada por testes automáticos: não depende de quem faz o pedido se lembrar de a aplicar. O texto que o professor decida escrever num pedido a uma funcionalidade de inteligência artificial, noutra parte da aplicação, segue o descrito na secção «Inteligência artificial».',
            'Acesso técnico: quando a nossa equipa acede a uma conta, nos termos da secção «Acesso técnico da nossa equipa», não vê o conteúdo desta área nem o pode alterar. Durante uma sessão de suporte técnico, a aplicação não mostra, não exporta, não imprime nem descarrega o que a área regista — também noutras páginas, como o Painel, o horário, a ficha do aluno e as páginas e os documentos de medidas da turma —, e recusa criar, alterar ou eliminar acompanhamentos, objetivos, apoios, sessões do diário, medidas, perfis pedagógicos, registos da caderneta e sínteses.',
            'Conservação, exportação e apagamento: aplicam-se as regras descritas em «Durante quanto tempo» e em «Os seus direitos», com estas particularidades. Um acompanhamento não se apaga: termina e fica na história, com a autoria. A exportação dos seus dados inclui os acompanhamentos de que o próprio profissional é titular, com as medidas neles ancoradas e todas as revisões dessas medidas, e, do resto da área, apenas o que ele próprio registou. No encerramento de uma conta pessoal, decorrido o período de recuperação, os textos desta área e a identificação dos alunos acompanhados sem turma são eliminados com os restantes dados identificativos. Numa escola ou agrupamento, a saída do profissional termina os seus acompanhamentos, e a história fica na instituição.',
            'Quem responde pelo quê: nesta área, como no resto da aplicação, o responsável pelo tratamento dos dados dos alunos é o professor que exerça a atividade a título próprio, ou a escola ou agrupamento sob cuja autoridade atue, e a '.self::entity().' trata-os como subcontratante, por conta dele. Cabe ao responsável pelo tratamento assegurar que existe fundamento para tratar dados que possam revelar necessidades educativas específicas ou informação relacionada com deficiência ou saúde — incluindo, quando se trate de categorias especiais de dados, uma das condições do artigo 9.º, n.º 2, do Regulamento, no quadro do enquadramento legal da educação inclusiva aplicável à escola — e informar os titulares e quem os representa. O Lapispro não define esse fundamento nem o presume.',
            'Os direitos dos titulares sobre estes dados exercem-se perante o responsável pelo tratamento. O Lapispro presta a assistência necessária para lhes dar resposta, nos termos do Acordo de Tratamento de Dados.',
        ];
    }

    /**
     * A secção «Categorias especiais de dados» da Política. Sem a data da Educação Especial, exatamente a de sempre;
     * com ela, as frases que deixariam de ser verdadeiras com a área ativa são corrigidas: a aplicação não PEDE estas
     * categorias, mas o que regista pode revelá-las.
     *
     * @return list<string>
     */
    private static function specialCategoriesParagraphs(): array
    {
        $aiCheck = self::describesAiProvider() ? ['Quando pede a uma funcionalidade de inteligência artificial que trabalhe um texto escrito por si, a aplicação procura primeiro termos que indiquem este tipo de informação e, se os encontrar, não envia o pedido. A secção «Inteligência artificial» descreve esta verificação e os seus limites.'] : [];
        $freeText = 'Os campos de texto livre — registos de acompanhamento, observações, secções de relatório — aceitam o que o professor lá escrever. Pedimos que não escreva neles informação de saúde ou de outra categoria especial sem ter fundamento para a tratar, e que registe apenas o que é necessário à finalidade pedagógica.';

        if (! self::describesSpecialEducation()) {
            return [
                'O Lapispro não foi concebido para tratar categorias especiais de dados — saúde, origem racial ou étnica, convicções, e as restantes categorias que o Regulamento protege de forma reforçada.',
                'Não existe na aplicação qualquer campo que peça esse tipo de informação. O modelo de dados do aluno não tem campos de saúde nem de necessidades educativas especiais, e isso é uma decisão deliberada, não uma omissão.',
                $freeText,
                ...$aiCheck,
                'As medidas de suporte à aprendizagem que o Lapispro permite registar descrevem a ação do professor e o seu enquadramento pedagógico. Não afirmam nem inferem o estatuto formal do aluno: essa é uma determinação que compete à escola, e a aplicação não a faz por si.',
            ];
        }

        return [
            'O Lapispro não pede categorias especiais de dados — saúde, origem racial ou étnica, convicções, e as restantes categorias que o Regulamento protege de forma reforçada. Nenhum campo da aplicação pede um diagnóstico, um relatório clínico ou outra informação de saúde, e isso é uma decisão deliberada, não uma omissão.',
            'Isso não quer dizer que nada do que se regista possa revelar essa informação. Em todas as organizações, a caracterização pedagógica do aluno, feita na turma, inclui as suas necessidades e as barreiras à aprendizagem, e as medidas seletivas e adicionais de suporte à aprendizagem e à inclusão registam as medidas de que o aluno beneficia; a área «Educação Especial e Inclusão», quando está disponível na organização, regista ainda o acompanhamento individual. A natureza desses registos pode permitir inferir que um aluno tem necessidades educativas específicas, ou revelar informação relacionada com deficiência ou saúde. Estes dados podem, por isso, constituir categorias especiais de dados, e são tratados com as proteções descritas na secção «Educação Especial e Inclusão», nos termos e com os limites aí indicados.',
            $freeText,
            ...$aiCheck,
            'As medidas de suporte à aprendizagem que o Lapispro permite registar descrevem a ação do professor e o seu enquadramento pedagógico. A aplicação não determina o estatuto formal do aluno nem o deduz por si: essa é uma determinação que compete à escola. Ainda assim, o registo de uma medida seletiva ou adicional pode, por si só, revelar que o aluno dela beneficia.',
        ];
    }

    /** O texto do ensino superior: só em vigor (HigherEducationLegalTexts), também numa versão lida por data. */
    private static function describesHigherEducation(): bool
    {
        return PrivacyVersion::describesHigherEducation();
    }

    /**
     * Os parágrafos do ensino superior para um ponto de um documento, ou nenhum.
     *
     * @param  'privacySection'|'privacyRetention'|'processingCategories'|'processingSupport'|'termsSection'  $place
     * @return list<string>
     */
    private static function higherEducationParagraphs(string $place): array
    {
        if (! self::describesHigherEducation()) {
            return [];
        }

        $texts = app(HigherEducationLegalTexts::class);

        return match ($place) {
            'privacySection' => $texts->privacySection(),
            'privacyRetention' => $texts->privacyRetention(),
            'processingCategories' => $texts->processingCategories(),
            'processingSupport' => $texts->processingSupport(),
            'termsSection' => $texts->termsSection(),
        };
    }

    /**
     * As condições específicas do Ensino Superior: os mesmos textos, num documento próprio que qualquer pessoa
     * pode ler e que só se aplica a quem o aceitar. Nulo enquanto não estiver publicado.
     *
     * @return array{title: string, effective_from: string, intro: string, sections: list<array{heading: string, body: list<string>}>, related: list<array{label: string, href: string}>, upcoming: null, preview: bool}|null
     */
    public static function higherEducationConditions(): ?array
    {
        $publishedOn = PrivacyVersion::higherEducationConditionsDate();

        if ($publishedOn === null) {
            return null;
        }

        $texts = app(HigherEducationLegalTexts::class);

        return [
            'title' => 'Condições específicas do Ensino Superior',
            'effective_from' => $publishedOn->toDateString(),
            'intro' => 'Estas condições são da '.self::entity().' e aplicam-se a quem adere, por aceitação expressa, à área do Ensino Superior do Lapispro. Complementam os Termos de Utilização, a Política de Privacidade e o Acordo de Tratamento de Dados, dos quais passam a fazer parte para quem as aceita: completam, para o ensino superior, o que neles se diz sobre escolas e alunos.',
            'related' => [
                ['label' => 'Termos de Utilização', 'href' => '/termos'],
                ['label' => 'Política de Privacidade', 'href' => '/privacidade'],
                ['label' => 'Acordo de Tratamento de Dados', 'href' => '/tratamento-de-dados'],
                ['label' => 'Lista de subcontratantes', 'href' => '/subcontratantes'],
            ],
            'sections' => [
                [
                    'heading' => 'Como se aplicam',
                    'body' => [
                        'Aplicam-se a si a partir do momento em que as aceita, no ecrã de condições do ensino superior; ficam registadas a versão e a data. Não há aceitação automática, pré-selecionada nem retroativa, e pode lê-las, com os restantes documentos, antes de decidir.',
                        'Quem não adere não é abrangido. Em tudo o que aqui não se diz, valem os Termos, a Política de Privacidade e o Acordo de Tratamento de Dados em vigor, incluindo a segurança, os subcontratantes, as violações de dados e os direitos dos titulares.',
                    ],
                ],
                ['heading' => 'Ensino superior em fase experimental', 'body' => $texts->termsSection()],
                ['heading' => 'O que lhe cabe a si e o que nos cabe a nós', 'body' => self::userDutiesParagraphs('estas Condições')],
                ['heading' => 'Estudantes do ensino superior', 'body' => $texts->privacySection()],
                ['heading' => 'Durante quanto tempo', 'body' => $texts->privacyRetention()],
                ['heading' => 'Tratamento por conta do responsável: titulares e categorias', 'body' => $texts->processingCategories()],
                ['heading' => 'Apoio ao responsável pelo tratamento, devolução e eliminação', 'body' => $texts->processingSupport()],
            ],
            'upcoming' => null,
            'preview' => false,
        ];
    }

    /**
     * Os deveres de quem usa, em linguagem simples, sem repetir «A sua conta» nem «Utilização aceitável», e o que
     * nos cabe a nós. Não é uma declaração nem uma segunda caixa.
     *
     * @return list<string>
     */
    private static function userDutiesParagraphs(string $accepted = 'estes Termos', bool $declarationAbove = false): array
    {
        if ($declarationAbove) {
            // Nos Termos com a Declaração de Responsabilidade do Utilizador, o que ela já diz não se repete aqui.
            return [
                'O que lhe cabe a si, além do que declara na Declaração de Responsabilidade do Utilizador (secção seguinte), em poucas palavras:',
                '— evitar, em campos de texto, informação desnecessária ou desadequada, como motivos de saúde ou situações familiares;',
                '— informar os alunos ou estudantes, ou quem os represente, quando essa informação lhe competir;',
                '— proteger as suas credenciais e os ficheiros que exporta ou descarrega;',
                '— confirmar os resultados antes de os usar oficialmente: as propostas e os cálculos do Lapispro não substituem a sua decisão nem os registos oficiais.',
                'O que nos cabe a nós: a segurança e a confidencialidade dos dados, a transparência sobre o que fazemos com eles e com quem, a assistência ao responsável pelo tratamento no exercício dos direitos dos titulares e em caso de incidente, e o cumprimento do Acordo de Tratamento de Dados. Estas obrigações são nossas e não passam para si por aceitar '.$accepted.'.',
            ];
        }

        return [
            'O que lhe cabe a si, em poucas palavras:',
            '— usar o Lapispro no âmbito das suas funções e competências, e de acordo com as regras e orientações aplicáveis à sua atividade e, quando for o caso, as da sua escola ou instituição;',
            '— introduzir apenas dados que possa legitimamente tratar, e só os necessários: evite informação desnecessária ou desadequada, como motivos de saúde ou situações familiares, em campos de texto;',
            '— informar os alunos ou estudantes, ou quem os represente, quando essa informação lhe competir;',
            '— proteger as suas credenciais e os ficheiros que exporta ou descarrega;',
            '— confirmar os resultados antes de os usar oficialmente: as propostas e os cálculos do Lapispro não substituem a sua decisão nem os registos oficiais.',
            'O que nos cabe a nós: a segurança e a confidencialidade dos dados, a transparência sobre o que fazemos com eles e com quem, a assistência ao responsável pelo tratamento no exercício dos direitos dos titulares e em caso de incidente, e o cumprimento do Acordo de Tratamento de Dados. Estas obrigações são nossas e não passam para si por aceitar '.$accepted.'.',
            'Aceitar '.$accepted.' não equivale ao consentimento dos alunos ou estudantes, nem substitui o fundamento legal do tratamento, que é do responsável pelo tratamento.',
        ];
    }

    /** Uma frase que só muda quando os documentos gerais passam a descrever o ensino superior. */
    private static function withHigherEducation(string $school, string $both): string
    {
        return self::describesHigherEducation() ? $both : $school;
    }

    /** A Google sai da lista ativa na versão geral do ensino superior, com ou sem a data do segundo prestador. */
    private static function retiresGoogle(): bool
    {
        return self::describesHigherEducation() && self::describesAiProvider();
    }

    /**
     * O que a versão geral do ensino superior muda na lista de subcontratantes, para a faixa o dizer: a Google
     * passa a prestadores anteriores e, se a Anthropic só passar a constar nessa versão, a lista passa a indicá-la.
     *
     * @return array{google_retired: bool, adds_anthropic: bool}
     */
    public static function higherEducationSubprocessorChange(): array
    {
        $retires = self::describesAiProvider();
        $second = PrivacyVersion::aiSecondProviderDate();
        $from = PrivacyVersion::higherEducationDate();

        return [
            'google_retired' => $retires,
            'adds_anthropic' => $retires && ($second === null || ($from !== null && $second->greaterThanOrEqualTo($from))),
        ];
    }

    /** Há, neste texto, dois prestadores de IA em simultâneo. */
    private static function describesTwoAiProviders(): bool
    {
        return self::describesAiSecondProvider() && ! self::retiresGoogle();
    }

    /**
     * Uma secção própria do ensino superior, só quando há texto para ela.
     *
     * @param  'privacySection'|'termsSection'  $place
     * @return list<array{heading: string, body: list<string>}>
     */
    private static function higherEducationSections(string $place, string $heading): array
    {
        $body = self::higherEducationParagraphs($place);

        return $body === [] ? [] : [['heading' => $heading, 'body' => $body]];
    }

    /**
     * A secção «Colaboração entre contas» da Política (0.259.0). Os prazos dos convites leem-se de onde a rotina
     * os cumpre (`lapis.personal_collaboration`), como todos os outros prazos destes documentos.
     *
     * @return list<string>
     */
    private static function personalCollaborationParagraphs(): array
    {
        $limits = PersonalCollaboration::limits();

        return [
            'Um utilizador pode convidar outro utilizador do Lapispro a colaborar e, se o convite for aceite, os dois podem trocar pedidos de colaboração — pedidos, respostas e compromissos —, cada um a partir da sua conta pessoal. A relação existe só por iniciativa de ambos: de quem convida e de quem aceita. Nenhum dos dois passa a ter acesso às turmas, aos alunos, aos registos ou a qualquer outro conteúdo da conta do outro.',
            'Convites: para convidar, indica o endereço de email da outra pessoa e, se quiser, uma linha curta de apresentação, ou cria um código que entrega por uma via sua. O endereço é guardado cifrado enquanto o convite aguarda resposta e apagado quando deixa de ser necessário; para fazer cumprir o intervalo antes de se repetir um convite ao mesmo endereço, fica apenas uma representação irreversível dele. A aplicação não diz a quem convida se o endereço corresponde a uma conta.',
            ...(PrivacyVersion::describesColleagueSearch() ? [
                'Pesquisa pelo nome: pode permitir que outros professores com conta no Lapispro o encontrem pelo nome, para o convidarem a colaborar. Está desligada, a não ser que a ligue. Enquanto estiver ligada, um utilizador que possa enviar convites e procure pelo seu nome vê o nome da sua conta e, se a escrever, uma informação profissional curta, para o distinguir de quem tenha um nome igual — nunca o seu endereço de email, contactos, nem qualquer dado das suas turmas ou dos seus alunos. Pode desligá-la quando quiser, e deixa de aparecer de imediato; quem tiver bloqueado também não o encontra. Um convite feito a partir da pesquisa depende da sua aceitação, como qualquer outro, e não mostra o seu endereço a quem convida.',
                'O que se guarda da pesquisa pelo nome: a sua preferência e a informação profissional que escrever, até a alterar, a apagar ou encerrar a conta; e, num convite feito a partir da pesquisa, a conta a que se dirige, pelos prazos dos restantes convites. Não guardamos os nomes procurados nem quem foi encontrado: contamos apenas quantas pesquisas faz cada conta, para as limitar, e registamos quando o limite diário é atingido e quando liga ou desliga a preferência.',
            ] : []),
            'Dados de alunos num pedido: um pedido não tem de ser sobre um aluno. Quando é, pode conter uma identificação mínima do aluno, opcional, escrita por quem pede — a aplicação propõe as iniciais e a turma, que quem pede pode alterar, reduzir ou retirar —, e o texto do pedido: a finalidade, as observações e as estratégias já tentadas. É quem pede que escolhe o que escreve e o que envia, e quem responde que escolhe o que escreve na resposta. Nenhuma ficha, turma, classificação, registo ou ficheiro de qualquer das contas é transmitido.',
            'Quem responde pelos dados comunicados: cada profissional é responsável pelos dados que comunica num pedido ou numa resposta e pela legitimidade dessa comunicação, nos termos das regras e instruções da organização escolar no âmbito da qual intervém, que, enquanto responsável pelo tratamento dos dados dos alunos, define as condições em que podem ser comunicados. Deve comunicar apenas os dados necessários, e apenas a profissionais autorizados a intervir no percurso educativo do aluno.',
            'O nosso papel: a '.self::entity().' guarda o pedido e transmite-o entre as duas contas, por conta de quem o utiliza, aplicando minimização, isolamento e cifra: o texto dos pedidos e das respostas é guardado cifrado, fora da organização de cada um, e a aplicação só o mostra às duas partes. Quem recebe lê apenas o que lhe foi enviado. A aplicação não o mostra a mais ninguém — nem à administração de uma escola, nem à nossa equipa durante um acesso técnico a uma conta — e este conteúdo não é usado em funcionalidades de inteligência artificial, em pesquisas nem em emails.',
            'Termo e bloqueio: qualquer das duas pessoas pode terminar a relação a qualquer momento, sem indicar motivo. Deixam de poder trocar pedidos novos, e os que existem ficam como história para as duas. Pode também bloquear outra pessoa — os convites dela deixam de lhe aparecer, sem aviso a quem convida — e desligar a receção de convites.',
            'Avisos por email: pode receber um aviso por email quando tiver um convite, um pedido ou uma resposta à espera. O aviso diz apenas isso: não inclui o conteúdo do pedido, dados de alunos nem qualquer conteúdo pedagógico, e pode ser desligado. Só é enviado a contas existentes, com o endereço verificado.',
            'Encerramento de uma conta: as relações dessa conta terminam, os convites que enviou ou aceitou e os bloqueios que fez ou de que foi alvo são eliminados, e nos pedidos é eliminado o texto que essa pessoa escreveu. Fica a sequência dos pedidos — tipo, datas e estados —, e a outra parte conserva o que ela própria escreveu, com a indicação «Conta encerrada» no lugar do nome.',
            'Exportação: a exportação dos seus dados inclui os pedidos em que é parte — o que escreveu, o que lhe foi dirigido e a história dos eventos —, sem endereços de email. Restaurar essa exportação noutra conta não recria relações nem pedidos.',
            'Conservação: um convite sem resposta expira ao fim de '.$limits['invitation_days'].' dias, e os convites que terminaram sem relação — expirados, recusados ou revogados — são eliminados por uma rotina diária '.$limits['purge_after_days'].' dias depois do fim da sua validade. O texto de um pedido conserva-se enquanto existir a conta de quem o escreveu.',
            'Denúncia: se receber um convite ou um pedido que considere abusivo, pode denunciá-lo a partir da própria página. A denúncia chega ao nosso suporte como um pedido de suporte com o tipo e uma referência do convite ou do pedido — nunca o seu conteúdo — e com o que decidir escrever. O suporte não passa, por isso, a poder ler o convite ou o pedido.',
        ];
    }

    /**
     * A secção «Partilha de materiais pedagógicos» da Política. A validade e a eliminação das partilhas pendentes são
     * as dos convites da colaboração entre contas (`lapis.personal_collaboration`, que
     * `collaboration:sweep-invitations` cumpre): o texto lê-as de lá, como todos os outros prazos destes documentos, e
     * a rotina da partilha tem de aplicar os mesmos. Onde não há prazo aplicado por uma rotina, o texto não afirma um.
     *
     * @return list<string>
     */
    private static function materialSharingParagraphs(): array
    {
        $limits = PersonalCollaboration::limits();
        $invitations = self::describesMaterialSharingInvitations();

        return [
            'Um utilizador pode partilhar com outro professor, indicando o endereço de email dessa pessoa, um material pedagógico que preparou — um elemento de avaliação —, para que o possa reutilizar. '.($invitations
                ? 'Quem recebe pode trabalhar noutra escola e não precisa de ter conta no Lapispro: os convites a quem não tem conta estão descritos na secção «Convites de partilha a quem não tem conta».'
                : 'Quem recebe pode trabalhar noutra escola, e tem de ter conta no Lapispro com o email confirmado.').' A partilha acontece só por iniciativa de quem partilha e só produz efeitos se quem a recebe a aceitar.',
            'O que é partilhado: a estrutura do material, tal como estava no momento do envio — o título, a disciplina, as questões, as cotações, os domínios e as notas de correção — e, se quem partilha a escrever, uma mensagem curta. A aplicação não inclui na partilha os dados registados sobre os alunos (nomes, turmas, classificações, resultados, comentários, adaptações). O texto que escreve — título, questões, notas e mensagem — segue tal como está: confirme que não refere ninguém.',
            'Quem recebe vê o nome da conta de quem partilha e o material; a aplicação não indica a escola de quem partilha, e a partilha não dá acesso à sua conta, às suas turmas, aos seus alunos ou a qualquer outro conteúdo. Quem partilha vê que a partilha foi aceite e por que conta.',
            'Quem partilha responde pelo conteúdo que envia, nos termos descritos nos Termos de Utilização, na secção «Partilha de materiais pedagógicos».',
            'O endereço de email de quem recebe: é indicado por quem partilha e tratado apenas para fazer chegar a partilha a essa pessoa. É guardado cifrado enquanto a partilha aguarda resposta e apagado quando deixa de ser necessário — quando a partilha é aceite ou revogada e, nos restantes casos, no fim da sua validade; para impedir que a mesma partilha se repita, fica apenas uma representação irreversível dele. A aplicação não diz a quem partilha se o endereço corresponde a uma conta, nem se a partilha foi recusada.',
            'Quem recebe: se o endereço corresponder a uma conta do Lapispro com o email confirmado e essa pessoa aceitar convites (a preferência «Receber convites de colaboração e partilhas de materiais»), a partilha aparece nessa conta, que pode receber um aviso por email. O aviso diz apenas que há um material partilhado à espera: não inclui o conteúdo do material nem a mensagem. Quem recebe pode pré-visualizar a partilha, aceitá-la ou recusá-la, e bloquear quem a enviou.'.($invitations ? '' : ' Se o endereço não corresponder a uma conta, nada é enviado para esse endereço. Se não for criada e confirmada uma conta com esse endereço dentro da validade, a partilha expira.'),
            'Fundamento: o tratamento do endereço de quem recebe assenta no interesse legítimo de quem partilha em fazer chegar o material a um colega e no nosso interesse legítimo em entregá-lo (artigo 6.º, n.º 1, alínea f) do Regulamento). Ponderámos esses interesses contra os direitos de quem recebe e limitámos o tratamento ao necessário: o endereço é guardado cifrado e apagado quando deixa de ser preciso.',
            'Revogação e cópias: quem partilha pode revogar a partilha a qualquer momento. Uma partilha pendente deixa de estar disponível e o seu conteúdo é apagado no momento da revogação; uma partilha aceite sai da lista de quem a recebeu e o conteúdo enviado é apagado. O conteúdo de uma partilha recusada é apagado no fim da sua validade, com o endereço. As cópias que quem recebeu já tiver feito pertencem a quem as fez (ou à organização em que as fez), são independentes do original e não são afetadas pela revogação.',
            'Saída de uma instituição: quando quem partilhou deixa de ser membro de uma escola ou agrupamento, as partilhas ainda pendentes de materiais dessa instituição terminam. As cópias já feitas por quem as aceitou não são afetadas.',
            'Encerramento de uma conta: terminado o período de recuperação, as partilhas que essa conta enviou são revogadas e deixam de estar disponíveis para quem as recebeu, e as que recebeu e aceitou deixam de estar disponíveis nela. Em ambos os casos são apagados o conteúdo, a mensagem e o endereço de email a que a partilha foi dirigida, incluindo o código que guardávamos a partir desse endereço para evitar envios repetidos (não permite voltar a lê-lo). Durante o período de recuperação, as partilhas que essa conta enviou deixam de aparecer às pessoas a quem se destinam; se o encerramento for cancelado, voltam a aparecer, exceto as que entretanto tenham expirado ou sido retiradas. As partilhas dirigidas a essa conta que ainda aguardavam resposta, ou que recusou, não são alteradas no encerramento: seguem a validade e os prazos de eliminação indicados nesta secção, para não revelar a quem as enviou se o endereço correspondia a uma conta. As cópias que outros utilizadores já tiverem feito são independentes do original, continuam a pertencer a quem as fez (ou à organização em que as fez) e seguem as regras de conservação dessa organização.',
            'Exportação: as partilhas não fazem parte da exportação dos seus dados; as cópias que fez fazem, como os restantes materiais.',
            'Conservação: uma partilha sem resposta expira ao fim de '.$limits['invitation_days'].' dias; ao expirar, o conteúdo e o endereço são apagados. As partilhas que terminaram sem aceitação — expiradas, recusadas ou revogadas antes de serem aceites — são eliminadas por uma rotina diária '.$limits['purge_after_days'].' dias depois do fim da sua validade. O conteúdo de uma partilha aceite conserva-se até ser revogada ou até ao encerramento da conta de quem a enviou ou de quem a recebeu. O registo de uma partilha aceite — quem partilhou, a conta que a aceitou, as datas e o estado —, incluindo o de uma partilha revogada depois de aceite, já sem o conteúdo, conserva-se enquanto existirem as contas envolvidas.',
            'Os seus direitos sobre estes dados: quem partilha e quem recebe têm os direitos de acesso, retificação, apagamento, limitação do tratamento e oposição, que podem exercer escrevendo para '.self::contact('privacy_email').'. Têm também o direito de apresentar reclamação à Comissão Nacional de Proteção de Dados (CNPD).',
            'Denúncia: se receber uma partilha que considere abusiva, pode denunciá-la a partir da sua conta. A denúncia chega ao nosso suporte com uma referência da partilha — nunca o seu conteúdo — e com o que decidir escrever.',
        ];
    }

    /**
     * O que a frase sobre os fundamentos ganha com a partilha de materiais: o endereço de quem recebe tem fundamento
     * próprio, indicado na secção da partilha (e, sem conta, na dos convites). Vazio sem a data: a frase fica igual.
     */
    private static function materialSharingBasisSentence(): string
    {
        if (! self::describesMaterialSharing()) {
            return '';
        }

        return self::describesMaterialSharingInvitations()
            ? ' O endereço de email de quem recebe uma partilha de materiais pedagógicos tem fundamento próprio, indicado na secção «Partilha de materiais pedagógicos» e, quando não tem conta, na secção «Convites de partilha a quem não tem conta».'
            : ' O endereço de email de quem recebe uma partilha de materiais pedagógicos tem fundamento próprio, indicado na secção «Partilha de materiais pedagógicos».';
    }

    /**
     * A secção «Convites de partilha a quem não tem conta» da Política: só com a data dos convites
     * (`PrivacyVersion::materialSharingInvitationsAt`). Os prazos leem-se como os da partilha.
     *
     * @return list<string>
     */
    private static function materialSharingInvitationParagraphs(): array
    {
        $limits = PersonalCollaboration::limits();
        $privacyContact = self::contact('privacy_email');

        return [
            'Se o endereço indicado por quem partilha um material pedagógico não corresponder a uma conta do Lapispro, podemos enviar a essa pessoa um único email de convite por partilha, com a única finalidade de lhe entregar a partilha. O convite não inclui a mensagem de quem partilha, o título do material nem qualquer conteúdo comercial.',
            'O que o convite diz: o nome da conta de quem partilha ou, quando esse nome contém um contacto, um endereço de sítio ou outros carateres além de letras, espaços, apóstrofos, hífenes e pontos de abreviatura, ou tem mais de 80 carateres, a indicação genérica «Um utilizador do Lapispro»; que a '.self::entity().' é a responsável por este tratamento; por que razão a pessoa recebe a mensagem; que o seu endereço foi indicado por quem partilha; e como recusar o convite. Num parágrafo próprio, diz que a pessoa se pode opor a este tratamento e pedir para não voltar a receber convites de partilha de materiais, e indica o contacto '.$privacyContact.'. Tem uma ligação para esta Política.',
            'Não criamos conta a ninguém: o convite só pode ser aceite depois de a pessoa criar conta, por iniciativa própria, e confirmar esse mesmo endereço.',
            'Fundamento: o envio do convite assenta no interesse legítimo de quem partilha em fazer chegar o material a um colega e no nosso interesse legítimo em entregá-lo (artigo 6.º, n.º 1, alínea f) do Regulamento). Ponderámos esses interesses contra os direitos de quem recebe e limitámos o tratamento ao necessário: um único convite por partilha, sem conteúdo comercial, com o endereço guardado cifrado e apagado quando deixa de ser preciso.',
            'Recusar e opor-se: quem recebe um convite pode recusá-lo a partir do próprio email, sem criar conta, e pedir para não voltar a receber convites de partilha de materiais. Nesse caso guardamos apenas uma representação irreversível do endereço, para não lhe voltarmos a enviar convites de partilha, enquanto não nos pedir que a retiremos; não está definido um prazo automático de eliminação, e por isso não indicamos um. Pode também opor-se a este tratamento a qualquer momento, escrevendo para '.$privacyContact.'.',
            'Conservação: um convite sem resposta expira ao fim de '.$limits['invitation_days'].' dias. O endereço é apagado quando o convite é aceite ou revogado e, nos restantes casos, no fim da validade; os convites que terminaram sem aceitação são eliminados por uma rotina diária '.$limits['purge_after_days'].' dias depois do fim da sua validade. Para evitar envios repetidos ou em excesso, guardamos durante '.max(MaterialSharing::invitationLimits()['window_days'], MaterialSharing::limits()['repeat_after_days']).' dias um código do endereço para onde o convite saiu, que não permite voltar a lê-lo.',
            'Direitos de quem recebe um convite: tem os direitos de acesso, retificação, apagamento, limitação do tratamento e oposição, que exerce escrevendo para '.$privacyContact.', e o direito de apresentar reclamação à Comissão Nacional de Proteção de Dados (CNPD). Se considerar um convite abusivo, pode comunicá-lo pelo mesmo contacto.',
        ];
    }

    /**
     * A Política de Privacidade em vigor — ou, com `$upcoming` e uma versão ANUNCIADA (serviço letivo ou segundo
     * prestador de IA), a versão que entra em vigor na data anunciada, marcada como pré-visualização. Fora do
     * anúncio, `$upcoming` é ignorado.
     *
     * @return array{title: string, effective_from: string, intro: string, sections: list<array{heading: string, body: list<string>}>, related: list<array{label: string, href: string}>, upcoming: array{effective_from: string, href: string}|null, preview: bool}
     */
    public static function privacy(bool $upcoming = false): array
    {
        return self::versioned(fn (): array => self::privacyDocument(), $upcoming, '/privacidade', termsResponsibility: true);
    }

    /**
     * O Acordo de Tratamento de Dados em vigor — ou a versão anunciada, como em privacy().
     *
     * @return array{title: string, effective_from: string, intro: string, sections: list<array{heading: string, body: list<string>}>, related: list<array{label: string, href: string}>, upcoming: array{effective_from: string, href: string}|null, preview: bool}
     */
    public static function processing(bool $upcoming = false): array
    {
        return self::versioned(fn (): array => self::processingDocument(), $upcoming, '/tratamento-de-dados');
    }

    /**
     * @param  \Closure(): array{title: string, effective_from: string, intro: string, sections: list<array{heading: string, body: list<string>}>, related: list<array{label: string, href: string}>}  $build
     * @return array{title: string, effective_from: string, intro: string, sections: list<array{heading: string, body: list<string>}>, related: list<array{label: string, href: string}>, upcoming: array{effective_from: string, href: string}|null, preview: bool}
     */
    private static function versioned(\Closure $build, bool $upcoming, string $path, bool $lessonService = true, bool $higherEducation = true, bool $termsResponsibility = false): array
    {
        // Havendo dois anúncios em curso, o que se anuncia e se pré-visualiza é o que entra primeiro.
        $dates = array_filter([
            $lessonService && PrivacyVersion::announcesLessonService() ? PrivacyVersion::lessonServiceDate()?->toDateString() : null,
            PrivacyVersion::announcesAiSecondProvider() ? PrivacyVersion::aiSecondProviderDate()?->toDateString() : null,
            // A lista de subcontratantes só muda com o ensino superior se a Google sair nessa versão.
            $higherEducation && PrivacyVersion::announcesHigherEducation() ? PrivacyVersion::higherEducationDate()?->toDateString() : null,
            // A versão com a Declaração de Responsabilidade do Utilizador muda os Termos e uma frase da Política.
            $termsResponsibility && PrivacyVersion::announcesTermsResponsibility() ? PrivacyVersion::termsResponsibilityDate()?->toDateString() : null,
        ]);
        $announced = $dates === [] ? null : min($dates);
        $preview = $upcoming && $announced !== null;

        // A versão que vem é a que vigora na data anunciada, com tudo o que até lá entra em vigor — também as versões
        // sem anúncio prévio, que a data anunciada já inclui.
        $document = $preview ? self::buildAsOf($announced, $build) : $build();

        if ($preview) {
            // A versão que vem, com a SUA data — nunca a anterior.
            $document['effective_from'] = $announced;
        }

        return [
            ...$document,
            // Enquanto a versão nova está anunciada, a página em vigor diz-o e dá a ler a que vem.
            'upcoming' => $announced !== null && ! $preview
                ? ['effective_from' => $announced, 'href' => $path.'?versao=proxima']
                : null,
            'preview' => $preview,
        ];
    }

    /**
     * Um documento tal como vigora no início do dia `$date` (AAAA-MM-DD).
     *
     * @template TDocument
     *
     * @param  \Closure(): TDocument  $build
     * @return TDocument
     */
    private static function buildAsOf(string $date, \Closure $build): mixed
    {
        $at = PrivacyVersion::dayStart($date);

        return $at === null ? $build() : PrivacyVersion::asOf($at, $build);
    }

    /*
     * Os prazos da Central de Suporte, lidos de `config/retention.php` como
     * todos os outros. O documento não pode afirmar um número que a rotina não
     * cumpra: mudar o prazo na configuração muda o texto, e nunca ao contrário.
     */

    private static function supportReminderDays(): int
    {
        return (int) config('retention.support_waiting_reminder_days');
    }

    private static function supportAutoResolveDays(): int
    {
        return (int) config('retention.support_waiting_auto_resolve_days');
    }

    private static function supportRetainedMonths(): int
    {
        return (int) config('retention.support_resolved_months_retained');
    }

    /**
     * @return array{title: string, effective_from: string, intro: string, sections: list<array{heading: string, body: list<string>}>, related: list<array{label: string, href: string}>}
     */
    public static function terms(bool $upcoming = false): array
    {
        // Sem a versão da Declaração de Responsabilidade do Utilizador anunciada ou em vigor, os Termos ficam byte a byte
        // como eram — também sem as chaves do anúncio, que nunca tiveram.
        if (PrivacyVersion::termsResponsibilityNoticeAt() === null) {
            return self::termsDocument();
        }

        $announced = PrivacyVersion::announcesTermsResponsibility() ? PrivacyVersion::termsResponsibilityDate()?->toDateString() : null;
        $preview = $upcoming && $announced !== null;

        $document = $preview ? self::buildAsOf($announced, fn (): array => self::termsDocument()) : self::termsDocument();

        return [
            ...$document,
            'upcoming' => $announced !== null && ! $preview ? ['effective_from' => $announced, 'href' => '/termos?versao=proxima'] : null,
            'preview' => $preview,
        ];
    }

    /**
     * @return array{title: string, effective_from: string, intro: string, sections: list<array{heading: string, body: list<string>, id?: string}>, related: list<array{label: string, href: string}>}
     */
    private static function termsDocument(): array
    {
        $declaration = self::describesTermsResponsibility();

        return [
            'title' => 'Termos de Utilização',
            'effective_from' => self::termsEffectiveFrom(),
            'intro' => 'Estes Termos regulam a utilização do Lapispro. Ao criar uma conta, está a aceitar o que aqui se descreve. Foram escritos para serem lidos: onde uma regra tem uma consequência prática, ela está dita por extenso.',
            'related' => [
                ['label' => 'Política de Privacidade', 'href' => '/privacidade'],
                ['label' => 'Acordo de Tratamento de Dados', 'href' => '/tratamento-de-dados'],
            ],
            'sections' => [
                [
                    'heading' => 'O que é o Lapispro',
                    'body' => [
                        'O Lapispro é um serviço disponibilizado pela '.self::entity().'.',
                        'O Lapispro é uma plataforma para professores que reúne a gestão de turmas e alunos, os critérios e instrumentos de avaliação, o cálculo e a decisão de classificações, o acompanhamento pedagógico, as aulas e sumários, e os relatórios.',
                        self::describesSelfAssessmentAccess()
                            ? 'Destina-se a professores. Não é uma plataforma para alunos nem para encarregados de educação: não existe registo de conta nem acesso geral para estes. Quando o professor o decide, um aluno pode preencher a sua autoavaliação através de uma ligação ou de um código que o professor lhe entrega, numa sessão temporária limitada a essa autoavaliação.'
                            : 'Destina-se a professores. Não é uma plataforma para alunos nem para encarregados de educação: não existe registo, sessão ou acesso próprio para estes.',
                        ...(self::describesHigherEducation() ? ['O Lapispro pode também ser usado por docentes do ensino superior, através de uma conta individual, para a avaliação das unidades curriculares que lecionam.'] : []),
                        'A utilização por escolas e agrupamentos, com vários professores sob uma administração comum, está prevista mas ainda não se encontra disponível para adesão. Enquanto não estiver, estes Termos regulam a utilização por professores a título individual.',
                    ],
                ],
                [
                    'heading' => 'A sua conta',
                    'body' => [
                        'A conta é pessoal. Ao criá-la, é gerada a sua organização pessoal — o espaço onde o seu trabalho fica isolado do de qualquer outra pessoa.',
                        'É responsável por manter as suas credenciais em segurança e por tudo o que for feito através da sua conta. O Lapispro disponibiliza autenticação em dois passos e chaves de acesso (passkeys); recomendamos que use pelo menos uma delas.',
                        'Os dados que indica ao criar a conta devem ser verdadeiros e atuais.',
                        'Se detetar uma utilização indevida da sua conta, ou precisar de ajuda com o acesso, contacte '.self::contact('accounts_email').'.',
                    ],
                ],
                [
                    'heading' => 'Aceitação e versões destes Termos',
                    'body' => $declaration ? [
                        'Ao criar conta, aceita estes Termos, incluindo a Declaração de Responsabilidade do Utilizador e, quando aplicável, o Acordo de Tratamento de Dados, numa única caixa de aceitação, e toma conhecimento da Política de Privacidade. Não precisa de abrir cada documento para aceitar: estão disponíveis através das ligações, para os consultar, guardar e imprimir antes e depois de aceitar.',
                        'Cada aceitação fica registada na sua conta: a data e a hora, as versões dos Termos, do Acordo de Tratamento de Dados, da Política de Privacidade e da Declaração de Responsabilidade do Utilizador que lhe foram apresentadas, a organização em que estava e a sua qualidade nela, e uma impressão digital (hash) do texto apresentado, que permite demonstrar mais tarde que texto foi esse. Não guardamos o endereço IP nem o identificador do navegador. Pode consultar este registo em Configurações › Perfil, «Condições aceites».',
                        'A versão de cada documento é a sua data de entrada em vigor, indicada no início da página. A Declaração de Responsabilidade do Utilizador tem versão própria, que só muda quando o seu texto muda.',
                        'Se estes Termos forem alterados de forma que exija uma nova aceitação, avisamos através da aplicação antes de a nova versão produzir efeitos e pedimos a aceitação uma única vez, na primeira utilização depois dessa data, com a mesma caixa.',
                        'Enquanto não aceitar uma versão que o exija, ficam suspensas a criação e a alteração de informação, incluindo a exportação das pautas para o INOVAR, que as confirma. Consultar, exportar e apagar os seus dados, retirar acessos e partilhas, recusar pedidos e convites, as opções de privacidade, a segurança da conta, o suporte e o pedido de encerramento da conta continuam disponíveis. Nada é apagado por esse motivo, e a subscrição, os códigos e os acessos que tenha mantêm-se.',
                    ] : [
                        'Ao criar conta aceita a versão destes Termos em vigor nesse momento. Fica registado, na sua conta, qual a versão aceite e a data em que o foi — e nada mais: não guardamos o endereço IP nem o identificador do navegador com que o fez.',
                        'A versão de cada documento é a sua data de entrada em vigor, indicada no início da página. É essa data que fica registada na sua conta.',
                        'Se estes Termos forem materialmente alterados, procuraremos avisá-lo através da aplicação ou por email antes de a nova versão produzir efeitos, e voltar a registar a aceitação quando isso for necessário.',
                    ],
                ],
                [
                    'heading' => 'Utilização aceitável',
                    'body' => [
                        'Compromete-se a utilizar o Lapispro apenas para fins legítimos relacionados com o seu trabalho pedagógico.',
                        'Não deve tentar aceder a dados de outra organização, contornar os controlos de acesso, sobrecarregar deliberadamente o serviço, nem introduzir dados pessoais de terceiros sem fundamento legítimo para o fazer.',
                    ],
                ],
                [
                    'heading' => 'Dados pedagógicos e decisões',
                    'body' => [
                        'O Lapispro calcula, organiza e propõe. Não decide.',
                        'A classificação final é sempre uma decisão do professor. O sistema apresenta uma proposta a partir do perfil de avaliação e do que está registado; a confirmação é sua, e se decidir de forma diferente da proposta, a diferença e a razão ficam registadas.',
                        'Quando as funcionalidades de inteligência artificial estão disponíveis, sugerem — nunca decidem, nunca atribuem ou alteram uma classificação, e nunca aplicam sozinhas uma estratégia. Cada sugestão é aceite, adaptada ou descartada por si.',
                        ...(self::describesAiTexts() ? ['As funcionalidades de inteligência artificial incluídas no seu plano estão sujeitas a limites de utilização e à disponibilidade do serviço: não são ilimitadas. Quando um limite é atingido, a funcionalidade fica temporariamente indisponível e o resto do Lapispro continua a funcionar normalmente.'] : []),
                        'A responsabilidade pedagógica pelo que regista e pelo que decide continua a ser sua.',
                    ],
                ],
                [
                    'heading' => 'Proteção de dados: quem responde pelo quê',
                    'body' => [
                        'São duas relações diferentes, e vale a pena distingui-las porque as consequências são diferentes.',
                        'Quanto aos dados da sua conta — nome, email, autenticação, plano, segurança e suporte — a '.self::entity().' é a responsável pelo tratamento. Está descrito na Política de Privacidade.',
                        self::withHigherEducation('Quanto aos dados dos alunos, quem os introduz no Lapispro deve fazê-lo enquanto responsável pelo tratamento ou devidamente autorizado pelo responsável pelo tratamento competente. Isso abrange tanto o professor que exerce a atividade a título próprio e determina ele mesmo as finalidades, como o professor que atua sob a autoridade de uma escola ou agrupamento — caso em que a responsável é a instituição.', 'Quanto aos dados dos alunos, quem os introduz no Lapispro deve fazê-lo enquanto responsável pelo tratamento ou devidamente autorizado pelo responsável pelo tratamento competente. Isso abrange tanto o professor que exerce a atividade a título próprio e determina ele mesmo as finalidades, como o professor que atua sob a autoridade de uma escola, agrupamento ou instituição de ensino superior — caso em que a responsável é a instituição.'),
                        'Quando a HORIZONLEVEL, LDA trata esses dados apenas para prestar o serviço, atua como subcontratante. As condições dessa relação estão no Acordo de Tratamento de Dados, que faz parte integrante destes Termos.',
                        ...(self::describesHigherEducation() ? self::userDutiesParagraphs(declarationAbove: $declaration) : []),
                        'No âmbito da relação descrita no parágrafo anterior, a '.self::entity().' pode realizar acessos técnicos às contas quando necessário para prestar assistência, diagnosticar anomalias, fazer manutenção, proteger a segurança do serviço ou investigar incidentes — nos termos descritos na Política de Privacidade e no Acordo de Tratamento de Dados.',
                    ],
                ],
                // A declaração é uma secção dos Termos, com âncora permanente (`/termos#declaracao-de-responsabilidade`),
                // e não um documento à parte.
                ...($declaration ? [[
                    'id' => self::DECLARATION_ANCHOR,
                    'heading' => 'Declaração de Responsabilidade do Utilizador',
                    'body' => self::responsibilityDeclarationParagraphs(),
                ]] : []),
                ...(self::describesPersonalCollaboration() ? [[
                    'heading' => 'Colaboração entre contas',
                    'body' => [
                        'O Lapispro permite que dois utilizadores, cada um a partir da sua conta pessoal, troquem pedidos de colaboração depois de um convite aceite. Destina-se à articulação entre profissionais legitimados a intervir no percurso educativo dos alunos, e não exige a adesão da escola ao Lapispro. O que cada conta pode fazer — convidar, iniciar, receber e responder — depende do plano da sua conta pessoal.',
                        'Ao utilizá-la, é responsável pelos dados que comunica e pela legitimidade dessa comunicação, nos termos das regras e instruções da organização escolar no âmbito da qual intervém. Comunique apenas os dados necessários, e apenas a profissionais autorizados a intervir no percurso do aluno.',
                        'Não deve usar esta funcionalidade para enviar convites ou pedidos não solicitados, repetidos ou alheios à atividade profissional, nem para obter dados a que não tenha direito.',
                        ...(PrivacyVersion::describesColleagueSearch() ? ['Outros professores com conta só o podem encontrar pelo nome se o permitir, nas preferências da colaboração; pode deixar de o permitir quando quiser. A pesquisa serve apenas para convidar colegas com quem pretende colaborar: não deve ser usada para reunir, copiar ou divulgar nomes ou informação profissional de outras pessoas.'] : []),
                        'Pode terminar uma relação ou bloquear outra pessoa a qualquer momento, e denunciar uma utilização abusiva a partir da página do convite ou do pedido. Uma utilização contrária a estes Termos pode levar-nos a limitar o acesso da conta responsável a esta funcionalidade ou ao serviço.',
                        'O que é guardado, quem o lê, o que acontece no encerramento de uma conta e os prazos de conservação estão descritos na secção «Colaboração entre contas» da Política de Privacidade.',
                    ],
                ]] : []),
                ...(self::describesMaterialSharing() ? [[
                    'heading' => 'Partilha de materiais pedagógicos',
                    'body' => [
                        self::describesMaterialSharingInvitations()
                            ? 'O Lapispro permite partilhar com outro professor, de qualquer escola e com ou sem conta no Lapispro, a estrutura de um material pedagógico que preparou — um elemento de avaliação. Partilhar depende do plano da organização em que o material está; receber, aceitar e copiar uma partilha está disponível em todos os planos.'
                            : 'O Lapispro permite partilhar com outro professor com conta no Lapispro, de qualquer escola, a estrutura de um material pedagógico que preparou — um elemento de avaliação. Partilhar depende do plano da organização em que o material está; receber, aceitar e copiar uma partilha está disponível em todos os planos.',
                        'Quem partilha responde pelo conteúdo que partilha. A aplicação não inclui na partilha os dados registados sobre os alunos, mas o texto que escreve — o título, as questões, os critérios, as notas de correção e a mensagem — segue tal como está: antes de partilhar, confirme que não contém dados pessoais de alunos nem de terceiros e que tem o direito de partilhar esse conteúdo, incluindo excertos de obras de outros autores.',
                        'Quem aceita uma partilha pode copiar o material para as suas turmas. As cópias pertencem a quem as fez (ou à organização em que as fez) e são independentes do original: as alterações que quem partilhou fizer depois não as alteram automaticamente, e as de quem as fez não chegam ao original.',
                        'Partilhar não dá a quem recebe acesso à conta, à organização, às turmas, aos alunos ou a qualquer outro conteúdo de quem partilha. Receber uma partilha não dá direitos do plano de quem a enviou.',
                        'Quem partilha pode revogar a partilha a qualquer momento: deixa de estar disponível para quem a recebeu, mas as cópias já feitas não são apagadas. Quem recebe pode recusar uma partilha e bloquear quem a enviou.',
                        self::describesMaterialSharingInvitations()
                            ? 'Não deve usar esta funcionalidade para enviar partilhas ou convites não solicitados, repetidos ou alheios à atividade profissional. Uma utilização contrária a estes Termos pode levar-nos a limitar o acesso da conta responsável a esta funcionalidade ou ao serviço.'
                            : 'Não deve usar esta funcionalidade para enviar partilhas não solicitadas, repetidas ou alheias à atividade profissional. Uma utilização contrária a estes Termos pode levar-nos a limitar o acesso da conta responsável a esta funcionalidade ou ao serviço.',
                        self::describesMaterialSharingInvitations()
                            ? 'O que é guardado, o tratamento do endereço de quem recebe e os prazos de conservação estão descritos na secção «Partilha de materiais pedagógicos» da Política de Privacidade e, para os convites a quem não tem conta, na secção «Convites de partilha a quem não tem conta».'
                            : 'O que é guardado, o tratamento do endereço de quem recebe e os prazos de conservação estão descritos na secção «Partilha de materiais pedagógicos» da Política de Privacidade.',
                    ],
                ]] : []),
                [
                    'heading' => 'Disponibilidade e evolução',
                    'body' => [
                        'O Lapispro é um serviço em evolução. Funcionalidades podem ser acrescentadas, alteradas ou substituídas, e o serviço pode ser interrompido para manutenção.',
                        'Procuramos manter o serviço disponível e avisar de interrupções planeadas, mas não garantimos disponibilidade ininterrupta.',
                        'Pode a qualquer momento exportar os seus dados a partir da aplicação.',
                    ],
                ],
                [
                    'heading' => 'Planos e condições comerciais',
                    'body' => [
                        'Existem os planos Base e Pro, disponíveis para professores a título individual. O que os distingue são as funcionalidades e, no caso do Base, alguns limites quantitativos.',
                        'Existe também um plano Institucional, destinado a escolas e agrupamentos, que ainda não está disponível para adesão.',
                        self::describesCommercialTerms()
                            ? 'Criar conta dá acesso ao plano Base. Pode estar disponível um período experimental do plano Pro, por tempo limitado e sem obrigação de pagamento; não é renovado automaticamente e, no final, a conta regressa ao plano Base.'
                            : 'Criar conta dá acesso ao plano Base. Pode estar disponível um período experimental do plano Pro, por tempo limitado e sem obrigação de pagamento.',
                        'Podem ser atribuídos códigos que dão acesso a condições especiais. As condições comerciais em vigor, incluindo preços e eventuais campanhas de lançamento, são as apresentadas na página pública no momento da adesão.',
                        ...(self::describesCommercialTerms() ? [
                            'Os planos pagos são contratados com a '.self::entity().', que recebe os pagamentos e emite as faturas.',
                            'O plano Pro é uma subscrição anual. O valor a pagar é o que lhe é apresentado no pedido de subscrição, antes de o confirmar, e é esse o valor total a transferir.',
                            'O pagamento é feito por transferência bancária, com os dados e a referência que lhe indicamos no pedido de subscrição e por email. Esses dados têm um prazo de validade, indicado no pedido. O plano é ativado depois de confirmarmos a entrada do pagamento; até lá, a conta mantém o plano que tinha.',
                            'A fatura é emitida pela '.self::entity().' com os dados de faturação que indicar no pedido de subscrição e é enviada para o email de faturação indicado.',
                            'A subscrição não é renovada automaticamente e não há cobranças recorrentes.',
                        ] : []),
                        ...self::founderRenewalParagraphs(),
                        'Terminar um plano superior não elimina dados: as funcionalidades correspondentes deixam de estar disponíveis e a informação já registada continua a existir, nos termos da Política de Privacidade.',
                        ...(self::describesCommercialTerms() ? [
                            'Pode deixar de utilizar o serviço e pedir o encerramento da conta em qualquer momento, nos termos da secção «Encerramento da conta».',
                            'Se contratar como consumidor — isto é, fora do âmbito da sua atividade profissional —, pode resolver o contrato de subscrição no prazo de 14 dias a contar da sua celebração, sem indicar o motivo, nos termos da legislação sobre contratos celebrados à distância. Basta comunicá-lo por escrito para '.self::contact('support_email').'. O reembolso é feito no prazo e nas condições que essa legislação estabelece.',
                            'Se contratar no exercício da sua atividade profissional, os direitos que a lei reserva aos consumidores não se aplicam, sem prejuízo dos que resultem destes Termos e da lei geral.',
                        ] : []),
                    ],
                ],
                ...self::higherEducationSections('termsSection', 'Ensino superior em fase experimental'),
                [
                    'heading' => 'Encerramento da conta',
                    'body' => [
                        'Pode pedir o encerramento da sua conta a partir das definições.',
                        'O pedido inicia um período de recuperação de '.self::closureDays().' dias, durante o qual pode cancelá-lo e a conta volta ao normal. Durante esse período, a conta fica limitada a leitura e à exportação dos seus dados.',
                        'Terminado esse período, o encerramento é executado: os dados que o identificam a si são removidos, as credenciais deixam de permitir autenticação, e os dados identificativos dos alunos da sua organização pessoal são eliminados.',
                        'Não prometemos eliminação instantânea. Alguma informação é conservada quando é necessária à integridade dos registos ou ao registo de atividade — nesses casos deixa de estar associada a uma pessoa identificável. A Política de Privacidade descreve isto em detalhe.',
                        'Se vier a pertencer a uma organização institucional, o encerramento da sua conta não elimina dados de uma organização institucional de que seja apenas membro: esses pertencem à instituição.',
                    ],
                ],
                [
                    'heading' => 'Propriedade intelectual',
                    'body' => [
                        'O software, a marca e a apresentação do Lapispro pertencem ao seu titular. Estes Termos não transferem qualquer direito sobre eles.',
                        'O conteúdo que introduz — critérios, registos, textos, relatórios — continua a ser seu. O Lapispro trata-o apenas para lhe prestar o serviço.',
                    ],
                ],
                [
                    'heading' => 'Limitação de responsabilidade',
                    'body' => [
                        'O Lapispro é uma ferramenta de apoio. Não substitui o julgamento profissional do professor nem as obrigações da instituição de ensino.',
                        'Na medida permitida pela lei aplicável, não respondemos por decisões pedagógicas tomadas com apoio da ferramenta, nem por perdas resultantes de utilização contrária a estes Termos.',
                        'Nada nestes Termos exclui ou limita responsabilidades que a lei não permita excluir ou limitar. Quando lhe seja aplicável a legislação de proteção dos consumidores, mantém integralmente os direitos que dela resultem.',
                    ],
                ],
                [
                    'heading' => 'Alterações a estes Termos',
                    'body' => [
                        'Estes Termos podem ser atualizados. A data de entrada em vigor da versão atual está indicada no início desta página, e é essa data que serve de versão.',
                        ...($declaration ? [
                            'Quando uma alteração exigir uma nova aceitação, avisamos através da aplicação com uma antecedência adequada e razoável, respeitando os prazos legalmente aplicáveis, e damos a ler a nova versão antes de produzir efeitos; a aceitação segue o descrito em «Aceitação e versões destes Termos». Nas restantes alterações materiais, procuraremos avisar através da aplicação ou por email antes de produzirem efeitos.',
                        ] : [
                            'Quando a alteração for material, procuraremos avisar através da aplicação ou por email antes de produzir efeitos.',
                        ]),
                    ],
                ],
                [
                    'heading' => 'Lei aplicável e resolução de litígios',
                    'body' => [
                        'A estes Termos aplica-se a lei portuguesa.',
                        'Para a resolução de qualquer litígio emergente destes Termos são competentes os tribunais territorialmente competentes nos termos da lei.',
                        'Quando lhe seja aplicável a legislação de proteção dos consumidores, mantém integralmente os direitos que dela resultem, incluindo o recurso aos meios de resolução alternativa de litígios de consumo legalmente previstos.',
                        ...(self::describesCommercialTerms() ? [
                            'Pode apresentar-nos uma reclamação por escrito para '.self::contact('support_email').'. Pode também utilizar o Livro de Reclamações Eletrónico, em www.livroreclamacoes.pt.',
                            'Em caso de litígio de consumo, o consumidor pode recorrer a uma entidade de resolução alternativa de litígios de consumo. A lista das entidades está disponível em www.consumidor.gov.pt; o Centro Nacional de Informação e Arbitragem de Conflitos de Consumo (www.cniacc.pt) tem âmbito nacional.',
                        ] : []),
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array{title: string, effective_from: string, intro: string, sections: list<array{heading: string, body: list<string>}>, related: list<array{label: string, href: string}>}
     */
    private static function privacyDocument(): array
    {
        return [
            'title' => 'Política de Privacidade',
            'effective_from' => PrivacyVersion::effectiveDate(),
            'intro' => 'Esta página descreve os tratamentos de dados pessoais pelos quais o Lapispro responde como responsável: a sua conta de professor, a segurança, o suporte e a relação comercial. Os dados dos seus alunos seguem um regime diferente, descrito no Acordo de Tratamento de Dados.',
            'related' => [
                ['label' => 'Termos de Utilização', 'href' => '/termos'],
                ['label' => 'Acordo de Tratamento de Dados', 'href' => '/tratamento-de-dados'],
                ...(self::describesAiProvider() ? [['label' => 'Lista de subcontratantes', 'href' => '/subcontratantes']] : []),
            ],
            'sections' => [
                [
                    'heading' => 'Quem responde pelo quê',
                    'body' => [
                        'O Lapispro é um serviço disponibilizado pela '.self::entity().'. Os elementos completos de identificação — NIF e morada — estão no fim desta página.',
                        'Sobre os dados da sua conta, essa entidade é a responsável pelo tratamento: é ela que decide para que servem e como são tratados. É deste conjunto que esta página trata.',
                        self::withHigherEducation('Sobre os dados dos alunos, não. Quem os introduz no Lapispro deve fazê-lo enquanto responsável pelo tratamento ou devidamente autorizado pelo responsável pelo tratamento competente — o que abrange tanto o professor que exerce a atividade a título próprio como aquele que atua sob a autoridade de uma escola ou agrupamento.', 'Sobre os dados dos alunos, não. Quem os introduz no Lapispro deve fazê-lo enquanto responsável pelo tratamento ou devidamente autorizado pelo responsável pelo tratamento competente — o que abrange tanto o professor que exerce a atividade a título próprio como aquele que atua sob a autoridade de uma escola, agrupamento ou instituição de ensino superior.'),
                        'Quando a HORIZONLEVEL, LDA trata esses dados apenas para prestar o serviço, atua como subcontratante: guarda, calcula e devolve segundo as instruções recebidas, e não os usa para finalidades próprias. As condições dessa relação estão no Acordo de Tratamento de Dados.',
                        'Relativamente aos dados pedagógicos dos alunos tratados por conta do responsável pelo tratamento, a HORIZONLEVEL não determina as respetivas finalidades pedagógicas nem define a base jurídica aplicável.',
                        'Para exercer os seus direitos ou colocar qualquer questão sobre privacidade, escreva para '.self::contact('privacy_email').'.',
                    ],
                ],
                [
                    'heading' => 'Dados do professor',
                    'body' => [
                        'Nome e endereço de email, indicados por si ao criar a conta.',
                        'Dados de autenticação. A palavra-passe nunca é guardada, nem em texto legível nem cifrada: o que fica é uma representação criptográfica irreversível (hash), a partir da qual a palavra-passe não pode ser reconstituída. Se as ativar, ficam também os segredos de autenticação em dois passos e as suas chaves de acesso (passkeys).',
                        'A organização pessoal a que pertence, as suas configurações de avaliação e as suas preferências de interface.',
                        'O estado da sua conta e do seu plano, incluindo pedidos de encerramento e períodos experimentais.',
                        ...(self::describesCommercialTerms() ? ['Se subscrever um plano pago: os dados de faturação que indicar no pedido de subscrição — nome ou designação, NIF, morada e email de faturação — e o registo dos pedidos de subscrição e dos pagamentos recebidos. Não tratamos dados de cartões nem credenciais bancárias: o pagamento é feito por transferência bancária, fora da aplicação.'] : []),
                        self::describesTermsResponsibility()
                            ? 'O registo das aceitações das condições de utilização: a versão dos Termos que aceitou ao criar a conta e a data em que o fez e, desde a versão dos Termos com a Declaração de Responsabilidade do Utilizador, cada aceitação feita na caixa única de aceitação — a data e a hora, as versões dos Termos, do Acordo de Tratamento de Dados, da Política de Privacidade e da Declaração que lhe foram apresentadas, a organização em que estava e a sua qualidade nela, e uma impressão digital (hash) do texto apresentado. Não guardamos o endereço IP nem o identificador do navegador. Este registo conserva-se enquanto existir a conta, para demonstrar o que foi aceite; encerrada a conta, deixa de estar associado a uma pessoa identificável.'
                            : 'A versão dos Termos que aceitou e a data em que o fez.',
                        self::describesLessonService()
                            ? 'Informação operacional relativa à atividade letiva que regista: o resultado de cada aula (dada, não dada por ausência do professor, turma em outra atividade letiva, ou prevista e não realizada) e, quando aplicável, a categoria de ausência que indicar. Essa categoria é escolhida entre opções operacionais fechadas (formação, serviço oficial, outro); não é pedido nem guardado texto livre sobre o motivo pessoal da ausência.'
                            : 'Informação operacional relativa à atividade letiva que regista: o resultado de cada aula (dada, não dada por ausência do professor, ou turma em outra atividade letiva) e, quando aplicável, a categoria de ausência que indicar. Essa categoria é escolhida entre opções operacionais fechadas (formação, serviço oficial, outro); não é pedido nem guardado texto livre sobre o motivo pessoal da ausência.',
                        ...(self::describesLessonService() ? [
                            'Aulas não realizadas: quando regista que uma aula prevista não se realizou, escolhe a causa entre opções fechadas — greve, escola sem condições de funcionamento, encerramento por mau tempo, problema nas instalações, razão organizacional da escola ou outra causa, esta com uma descrição curta da própria causa (não da pessoa). Numa aula não realizada por greve, escolhe entre «Greve» (sem mais especificação, a opção por defeito), «Greve — escola encerrada» (a escola estava encerrada por causa da greve) e, quando esta opção estiver disponível, «Greve do professor», uma indicação facultativa de que o próprio aderiu. A aplicação nunca presume nem deduz essa indicação, nem a atribui a outro professor.',
                            'Quem vê o quê: a causa de uma aula não realizada (incluindo «Greve» e «Greve — escola encerrada») é visível para os professores com acesso à turma e aparece, agregada, nos relatórios da turma. A indicação «Greve do professor» e a descrição de «outra causa» são visíveis apenas para o professor que registou o resultado e não aparecem no registo de atividade, em pesquisas, em painéis nem em funcionalidades de inteligência artificial.',
                            'Correções: o professor que registou um resultado pode corrigi-lo. Cada correção guarda quem a fez, a data, os valores anteriores e novos e um motivo curto escrito pelo professor (que deve evitar dados pessoais). Esse histórico é visível apenas para o professor que registou o resultado. Se esse professor deixar de pertencer à turma, a direção da instituição pode corrigir apenas a causa da aula, com motivo, sem aceder à indicação do professor, à descrição nem ao histórico.',
                        ] : []),
                    ],
                ],
                [
                    'heading' => 'Dados dos alunos',
                    'body' => [
                        'Descrevem-se aqui por transparência — para que saiba o que a plataforma guarda —, mas o regime aplicável é o do Acordo de Tratamento de Dados, e as finalidades são determinadas pelo responsável pelo tratamento, não por nós.',
                        self::withHigherEducation('Os dados de identificação do aluno — nome e, quando indicado, número de processo — são guardados numa tabela separada e cifrados. O resto da aplicação trabalha com um pseudónimo, não com o nome.', 'Os dados de identificação do aluno ou estudante — nome e, quando indicado, número de processo ou número de estudante — são guardados numa tabela separada e cifrados. O resto da aplicação trabalha com um pseudónimo, não com o nome.'),
                        'Isto é pseudonimização, não anonimização: o professor continua a poder ver quem é cada aluno, porque precisa disso para trabalhar. O que se reduz é a exposição da identidade em tudo o resto. A anonimização — a remoção efetiva da relação com a pessoa — acontece no encerramento da conta, descrito mais abaixo.',
                        'Não é necessário anonimizar os alunos antes de os introduzir: a proteção é aplicada pelo Lapispro.',
                        'Podem ainda existir data de nascimento e fotografia, quando são introduzidas.',
                        'Dados pedagógicos: turmas e inscrições, classificações e resultados por domínio, instrumentos de avaliação, registos de acompanhamento, autoavaliações, estratégias e medidas, aulas e sumários, o resultado de cada aula (incluindo a indicação de que a turma esteve em outra atividade letiva e uma descrição curta opcional dessa atividade'.(self::describesLessonService() ? ', e a indicação de que uma aula prevista não se realizou, com a causa' : '').'), assiduidade por aula (presente/falta), e relatórios.',
                        ...(self::describesSelfAssessmentAccess() ? [
                            'O aluno não tem conta no Lapispro. Se o professor disponibilizar a autoavaliação, o aluno preenche-a através de um código ou de uma ligação, numa sessão temporária de 45 minutos no máximo, que só dá acesso a essa autoavaliação e termina quando a entrega, sai ou o acesso deixa de valer.',
                            'Os dados do aluno são introduzidos e geridos através da conta do professor; na autoavaliação disponibilizada ao aluno, as respostas são escritas por ele.',
                        ] : [
                            'O aluno não tem conta, sessão nem acesso próprio ao Lapispro. Os seus dados são introduzidos e geridos através da conta do professor.',
                        ]),
                        ...(self::describesSpecialEducation() ? ['Quando a área «Educação Especial e Inclusão» está disponível na organização, são ainda tratados os dados do acompanhamento individual dos alunos, descritos na secção com esse nome.'] : []),
                    ],
                ],
                [
                    'heading' => 'Dados técnicos',
                    'body' => [
                        'Sessões: para manter a sua autenticação, é guardado um registo de sessão que inclui o endereço IP e o identificador do navegador.',
                        ...(self::describesSelfAssessmentAccess() ? [
                            'Autoavaliação preenchida pelo aluno: é guardado um registo de sessão temporário, sem conta associada, com o endereço IP, o identificador do navegador, o endereço da última página visitada, o necessário para manter o acesso aberto e proteger o formulário, e mensagens temporárias — se a entrega for recusada por um erro, estas incluem por instantes as respostas escritas. O registo expira por inatividade e é depois eliminado automaticamente. Para impedir que se adivinhem códigos, as tentativas falhadas são contadas, associadas a uma representação do endereço IP, durante 10 minutos.',
                        ] : []),
                        'Registo de atividade (auditoria): que ação foi feita, por quem, sobre o quê e quando. Não inclui endereço IP nem identificador de navegador.',
                        ...(self::describesUsageMetrics() ? ['Métricas de utilização do serviço: que funcionalidades usa e que tipo de ações conclui, por dia, sem o conteúdo do que escreve ou consulta — descritas na secção com esse nome.'] : []),
                        'Registos técnicos do servidor, para diagnóstico de erros e segurança.',
                    ],
                ],
                [
                    'heading' => 'Ficheiros',
                    'body' => [
                        'Ficheiros que carrega — pautas, fotografias, grelhas de correção, cópias de segurança para importação — e ficheiros que o Lapispro gera, como relatórios e exportações dos seus dados.',
                        'Os ficheiros temporários de importações que não chegam a ser confirmadas são eliminados automaticamente, sem intervenção sua.',
                    ],
                ],
                [
                    'heading' => 'Para que usamos os dados',
                    'body' => [
                        'Prestar o serviço: autenticar a sua conta, disponibilizar as funcionalidades do seu plano, e manter a sua organização e as suas configurações.',
                        'Segurança e auditoria: proteger as contas, detetar utilização indevida e manter um registo de quem fez o quê.',
                        'Cópias de segurança, para permitir a recuperação em caso de incidente.',
                        'Suporte, quando nos contacta através de '.self::contact('support_email').' ou do formulário de contacto do nosso site. A secção «Contactos e suporte» descreve este tratamento em detalhe.',
                        ...(self::describesUsageMetrics() ? ['Melhorar o serviço e oferecer apoio: perceber, através das métricas de utilização, que funcionalidades são usadas, onde a aplicação falha e quando pode ser útil oferecer ajuda. A secção «Métricas de utilização do serviço» descreve este tratamento em detalhe.'] : []),
                        ...(self::describesAiProvider() ? ['Apoio por inteligência artificial, quando o professor o pede: interpretar resultados já calculados, sugerir estratégias e aperfeiçoar a redação de textos. A secção «Inteligência artificial» descreve que informação é enviada, como é protegida e quem a trata.'] : []),
                        ...(self::describesPersonalCollaboration() ? ['Colaboração entre contas, quando a utiliza: guardar e transmitir convites e pedidos de colaboração entre as contas envolvidas. A secção «Colaboração entre contas» descreve este tratamento.'] : []),
                        ...(self::describesMaterialSharing() ? ['Partilha de materiais pedagógicos entre utilizadores, por iniciativa de quem partilha e com aceitação de quem recebe: guardar e entregar à conta indicada a estrutura de um material, sem os dados registados sobre os alunos. A secção «Partilha de materiais pedagógicos» descreve este tratamento.'] : []),
                        ...(self::describesMaterialSharingInvitations() ? ['Convites de partilha a quem não tem conta: enviar um único convite por partilha ao endereço indicado por quem partilha um material. A secção «Convites de partilha a quem não tem conta» descreve este tratamento.'] : []),
                        'Gestão do plano e da relação comercial, incluindo faturação quando aplicável.',
                        'Responder a pedidos de exportação ou de eliminação de dados, e a pedidos de autoridades quando a lei o imponha.',
                        'Não usamos os dados para publicidade, para criar perfis comerciais, nem para os vender ou ceder a terceiros. Não usamos dados de alunos para desenvolver ou treinar modelos.',
                    ],
                ],
                [
                    'heading' => 'Com que fundamento tratamos os dados da sua conta',
                    'body' => [
                        'Execução do contrato: criar e manter a conta, disponibilizar as funcionalidades do plano, prestar suporte e gerir o encerramento. Sem estes tratamentos não há serviço.',
                        'Cumprimento de obrigações legais: conservar o que a lei obrigue a conservar, dar resposta a pedidos legítimos de autoridades, e cumprir as obrigações fiscais e contabilísticas associadas a um plano pago.',
                        'Interesse legítimo: manter a segurança da plataforma e das contas, prevenir e detetar utilização abusiva, manter o registo de atividade e as cópias de segurança, '.(self::describesUsageMetrics() ? 'assegurar a integridade e a continuidade do serviço, e medir a utilização do serviço para o melhorar e para prestar apoio a quem o usa' : 'e assegurar a integridade e a continuidade do serviço').'. Ponderámos este interesse contra os seus direitos e restringimos os dados ao mínimo que estas finalidades exigem — o registo de atividade, por exemplo, não guarda endereço IP nem identificador de navegador.',
                        ...(self::describesAiUsageRecords() ? ['Interesse legítimo, também: o nosso interesse legítimo, enquanto operador da plataforma, em gerir o custo e a capacidade do serviço, consultando por pessoa os registos de utilização da inteligência artificial, que não incluem o conteúdo dos pedidos (artigo 6.º, n.º 1, alínea f) do Regulamento). Pode opor-se a este tratamento a qualquer momento, nos termos descritos em «Os seus direitos».'] : []),
                        'Estes fundamentos aplicam-se aos dados da sua conta. Não são invocados para os dados pedagógicos dos alunos: esses são tratados por conta do responsável pelo tratamento, nos termos do Acordo de Tratamento de Dados. Os contactos de quem ainda não tem conta têm fundamento próprio, indicado na secção «Contactos e suporte».'.self::materialSharingBasisSentence(),
                        'Quando um tratamento assentar no seu consentimento, será pedido de forma separada e pode ser retirado a qualquer momento, sem afetar o que foi feito antes.',
                    ],
                ],
                [
                    /*
                     * A SECÇÃO QUE FALTAVA QUANDO O SUPORTE PASSOU A TER
                     * FORMULÁRIO. Até à Central de Suporte, o suporte era um
                     * endereço de email e a Política descrevia-o assim; o
                     * fundamento estava enunciado para «os dados da sua conta»,
                     * e quem escreve do formulário público pode não ter conta
                     * nenhuma — é precisamente o caso de «não consigo entrar».
                     *
                     * Cada frase aqui corresponde a um comportamento verificado
                     * no código: os campos são os do formulário, os prazos são
                     * os de `config/retention.php` que `support:retention`
                     * executa, e o que se diz não ser guardado não é mesmo
                     * escrito em lado nenhum.
                     */
                    'heading' => 'Contactos e suporte',
                    'body' => [
                        'Pode contactar-nos por email para '.self::contact('support_email').' ou pelo formulário de contacto do nosso site, com ou sem conta criada. Se já tiver conta e conseguir entrar, pode também abrir um pedido dentro do Lapispro e acompanhar as respostas.',
                        'Do formulário do site — o público, que pode usar sem conta — recolhemos o nome e o endereço de email que nos indicar, o assunto que escolher de uma lista, e o resumo e a descrição que escrever, e mais nada. Não guardamos o seu endereço IP nem informação sobre o seu navegador: o endereço é usado apenas no momento do envio, para limitar submissões automáticas, e não é registado. Esse formulário não aceita ficheiros anexos.',
                        'Quando abre um pedido de dentro do Lapispro, com a conta iniciada, recolhemos além disso informação técnica sobre o ecrã onde estava: o nome desse ecrã, o endereço da página com os identificadores substituídos, a família e a versão principal do seu navegador, o sistema e o tamanho da janela. Não guardamos a identificação completa do navegador nem o seu endereço IP.',
                        'Recolhemos também, desse mesmo ecrã, as mensagens técnicas que o navegador tenha registado, os pedidos ao servidor que tenham falhado e os erros que tenham ocorrido nos minutos anteriores. Servem para reproduzir o problema sem lho ter de perguntar. Nada disto sai do seu navegador até carregar em enviar, e o formulário mostra-lhe, antes disso, quantas mensagens e quantos pedidos vão seguir.',
                        'Pode juntar uma imagem do seu ecrã e outras imagens à sua escolha. Nenhuma imagem é recolhida sem a pedir, e nenhuma segue sem a rever: mostramo-la em tamanho real e só a enviamos depois de confirmar que a viu e que não mostra dados que não queira partilhar. Guardamos essa confirmação com a data e com o aviso que lhe foi apresentado. Se não a confirmar, o pedido segue à mesma, sem a imagem. As imagens ficam em armazenamento privado, só acessíveis a si e às pessoas da nossa equipa responsáveis por responder, e são eliminadas com o pedido nos prazos indicados em «Durante quanto tempo».',
                        'Chamamos-lhe a atenção para que uma imagem de um ecrã do Lapispro pode mostrar nomes de alunos e classificações. A aplicação não consegue reconhecer nomes dentro de uma imagem, e por isso a decisão de a enviar é sua, com a imagem à vista.',
                        'Pode ditar a descrição em vez de a escrever. Quem transcreve é o seu próprio navegador, e não o Lapispro: consoante o navegador e o sistema, a transcrição é feita no seu dispositivo ou o áudio é enviado pelo navegador ao serviço de reconhecimento de voz do fornecedor dele — hoje, no Chrome e no Edge, é este segundo caso, e o fornecedor é a Google. O formulário diz-lhe qual dos dois se aplica antes de começar a ouvir. Em nenhum dos casos o som passa por nós nem é gravado: o que chega ao Lapispro é apenas o texto, que fica no ecrã para corrigir antes de enviar. Pelo mesmo motivo por que lhe pedimos que não escreva nomes de alunos, pedimos-lhe que também não os dite.',
                        'A nossa equipa pode, caso a caso, exportar um reporte de problema para o nosso sistema interno de acompanhamento, alojado no GitHub (GitHub, Inc.). O que segue é uma composição técnica: a referência do pedido, o assunto, a versão da aplicação, o nome do ecrã e o endereço com os identificadores substituídos, a família e a versão do navegador, o sistema, o tamanho da janela, as mensagens técnicas e os pedidos falhados. Não seguem o texto que escreveu, o seu nome, o seu email, nem as imagens.',
                        'Usamos estes dados para receber, analisar e responder ao seu pedido, e para manter o histórico da conversa enquanto ela for útil a ambos.',
                        'Fundamento, consoante o motivo do contacto: quando pede informações, uma demonstração ou uma proposta, ou quando o contacto se destina a preparar uma eventual contratação, o tratamento assenta em diligências pré-contratuais (artigo 6.º, n.º 1, alínea b) do Regulamento). Quando já é nosso utilizador — incluindo quando nos escreve por não conseguir entrar na conta —, assenta na execução do contrato (mesma alínea b)). Quando o contacto é de outra natureza, assenta no nosso interesse legítimo em receber, organizar e responder às comunicações que nos são dirigidas (alínea f)). Prevenir e detetar abuso, fraude e incidentes de segurança no canal de suporte assenta também em interesse legítimo (alínea f)); e conservamos o que a lei nos obrigue a conservar, quando exista obrigação concreta aplicável (alínea c)).',
                        'Não lhe pedimos consentimento para o simples facto de nos contactar, e contactar o suporte não nos autoriza a enviar-lhe comunicações comerciais.',
                        'Quando o fundamento for o interesse legítimo, pode opor-se ao tratamento a qualquer momento, nos termos descritos em «Os seus direitos».',
                        'Acedem ao seu pedido as pessoas da nossa equipa responsáveis por responder. Um pedido é da pessoa que o escreveu: não é visível para outros utilizadores, nem para colegas da mesma escola ou agrupamento, nem para quem administre a organização a que pertença.',
                        'Enviamos-lhe email para confirmar a receção e sempre que houver resposta. Esses emails identificam o pedido por uma referência e não reproduzem o que escreveu. Se responder a um desses emails, a sua mensagem chega à nossa caixa de suporte, mas não fica automaticamente guardada no histórico do pedido — para ficar, escreva-a no Lapispro.',
                        'A referência de um pedido serve para o identificarmos, e não é uma credencial: não dá acesso ao pedido nem substitui a autenticação.',
                        'Pedimos-lhe que não inclua no pedido nomes de alunos, dados de saúde ou outros dados pessoais desnecessários. Se os incluir, tratamo-los apenas para lhe responder, e eliminamo-los com o pedido nos prazos indicados em «Durante quanto tempo».',
                    ],
                ],
                ...(self::describesUsageMetrics() ? [[
                    /*
                     * Cada frase corresponde ao que `App\Support\Usage\UsageRecorder`
                     * grava e ao que o painel `/admin/usage` mostra — ver
                     * docs/usage-insights.md. A lista do que NÃO é recolhido é
                     * garantida pelo esquema: `usage_events` não tem coluna de
                     * texto livre nem JSON, e um teste afirma-o. Só existe depois
                     * de a recolha ter sido ativada (PrivacyVersion).
                     */
                    'heading' => 'Métricas de utilização do serviço',
                    'body' => [
                        'Para percebermos como o Lapispro é usado, onde falha e quando pode ser útil oferecer ajuda, registamos de forma mínima a utilização das funcionalidades: que funcionalidade foi aberta ou que tipo de ação foi concluída (por exemplo, «sumário guardado» ou «relatório exportado»), em que dia, por que conta e em que organização, se a operação terminou com um erro técnico — identificado por um código de uma lista fechada — e, numa operação em lote, quantos elementos foram criados, alterados ou ficaram iguais.',
                        'Não registamos o conteúdo do que escreve ou consulta: nem o texto de sumários, registos, intervenções ou do caderno da turma, nem nomes ou identificadores de alunos, classificações, anexos, termos de pesquisa, endereços de páginas ou mensagens de erro. Não medimos o tempo que passa na aplicação e não registamos cliques, teclas, capturas de ecrã nem gravações da sessão, nem o seu endereço IP ou o seu navegador. Não usamos ferramentas de análise de terceiros nem cookies para este fim: estes registos ficam no nosso servidor.',
                        'Cada consulta conta no máximo uma vez por funcionalidade e por dia, e cada ação uma vez por registo e por dia — criar um registo e editá-lo no mesmo dia conta uma vez —, só quando alguma coisa mudou: são contagens, não um registo de tudo o que faz. O acesso técnico da nossa equipa à sua conta não é contado como utilização sua.',
                        'Com estes registos produzimos indicadores internos — por exemplo, quantas pessoas usaram cada funcionalidade numa semana, se uma conta nova chegou a criar a primeira turma, ou se houve erros técnicos repetidos —, sinais que sugerem à nossa equipa uma verificação (uma conta sem turma, uma turma sem nenhum registo, uma pausa longa depois de um período de utilização, falhas técnicas repetidas) e uma ordenação interna das contas pela regularidade de utilização: dias com atividade, ações concluídas, semanas com atividade e funcionalidades usadas, cada um à parte.',
                        'Nem os sinais nem essa ordenação são diagnósticos ou avaliações: não medem a qualidade do seu trabalho, não produzem qualquer efeito na sua conta e não desencadeiam mensagens automáticas. Não há decisões automatizadas.',
                        'Acedem a estes indicadores apenas as pessoas da nossa equipa expressamente autorizadas para o efeito. Não são mostrados a colegas, à escola ou agrupamento, nem a quem administre a organização a que pertence.',
                        'Para operar o serviço, essas mesmas pessoas podem ver, no momento, que contas têm uma sessão iniciada e há quanto tempo foi a última atividade de cada uma. Esta vista lê o registo de sessão já descrito em «Dados técnicos», não cria nenhum registo novo e não guarda histórico: deixa de mostrar a sessão quando ela expira.',
                        'Fundamento: o nosso interesse legítimo em manter e melhorar o serviço e em prestar apoio a quem o usa (artigo 6.º, n.º 1, alínea f) do Regulamento). Ponderámos este interesse contra os seus direitos e reduzimos os dados ao mínimo descrito acima.',
                        /*
                         * O aviso de oposição. Texto PROPOSTO, por validar
                         * juridicamente (docs/usage-insights-decisions.md).
                         */
                        'Pode opor-se à recolha de métricas de utilização nas definições da sua conta. Ao fazê-lo, a recolha é interrompida e as métricas associadas à sua conta são eliminadas, sem afetar o acesso às funcionalidades do Lapispro. Se mais tarde voltar a permitir a recolha, ela recomeça a partir desse momento, sem recuperar o que foi eliminado. Também pode exercer este direito escrevendo para '.self::contact('privacy_email').'.',
                        'Os registos detalhados são eliminados automaticamente ao fim de '.self::usageEventsDays().' dias, e as contagens diárias associadas à sua conta ao fim de '.self::usageRollupsDays().' dias. Quando pede o encerramento da conta, deixamos de registar a sua utilização e eliminamos de imediato as métricas associadas à sua conta; se cancelar o pedido, não são recuperadas.',
                    ],
                ]] : []),
                [
                    'heading' => 'Categorias especiais de dados',
                    'body' => self::specialCategoriesParagraphs(),
                ],
                [
                    'heading' => 'Dados de menores',
                    'body' => [
                        self::withHigherEducation('A maioria dos alunos cujos dados são tratados no Lapispro são menores de idade, e o tratamento é feito com esse pressuposto em todas as decisões técnicas do produto.', 'No ensino básico e secundário, a maioria dos alunos cujos dados são tratados no Lapispro são menores de idade, e o tratamento é feito com esse pressuposto em todas as decisões técnicas do produto.'),
                        self::describesSelfAssessmentAccess()
                            ? 'O Lapispro não é oferecido a menores nem a encarregados de educação. Os alunos não criam conta nem têm acesso geral à aplicação; os seus dados são introduzidos e geridos através da conta do professor. A exceção é a autoavaliação que o professor decida disponibilizar: o próprio aluno preenche-a, numa sessão temporária limitada a essa autoavaliação. Em qualquer caso, não recolhemos nem verificamos consentimento parental: não é sobre um consentimento dado ao Lapispro que este tratamento assenta.'
                            : 'O Lapispro não é oferecido a menores nem a encarregados de educação. Os alunos não criam conta, não iniciam sessão e não acedem à aplicação; os seus dados são introduzidos e geridos através da conta do professor. Por isso não recolhemos nem verificamos consentimento parental: não é sobre um consentimento dado ao Lapispro que este tratamento assenta.',
                        self::withHigherEducation('Cabe ao responsável pelo tratamento — o professor que exerça a atividade a título próprio, ou a escola ou agrupamento sob cuja autoridade ele atue — assegurar que existe fundamento legítimo para tratar os dados dos alunos no exercício da atividade educativa, e que apenas são introduzidos os dados necessários.', 'Cabe ao responsável pelo tratamento — o professor que exerça a atividade a título próprio, ou a escola, agrupamento ou instituição de ensino superior sob cuja autoridade ele atue — assegurar que existe fundamento legítimo para tratar os dados dos alunos no exercício da atividade educativa, e que apenas são introduzidos os dados necessários.'),
                        'Do lado do Lapispro, aplicamos minimização — a aplicação trabalha com um pseudónimo e não com o nome —, cifragem da identidade, isolamento entre organizações e controlo de acesso verificado no servidor.',
                        self::withHigherEducation('Pedidos relativos aos dados de um aluno devem ser dirigidos ao responsável pelo tratamento — o professor ou a escola, consoante o caso. Se nos chegar um pedido desses, encaminhamo-lo e prestamos a assistência que nos for pedida.', 'Pedidos relativos aos dados de um aluno devem ser dirigidos ao responsável pelo tratamento — o professor, a escola ou a instituição, consoante o caso. Se nos chegar um pedido desses, encaminhamo-lo e prestamos a assistência que nos for pedida.'),
                    ],
                ],
                ...(self::describesSpecialEducation() ? [[
                    'heading' => 'Educação Especial e Inclusão',
                    'body' => self::specialEducationParagraphs(),
                ]] : []),
                ...self::higherEducationSections('privacySection', 'Estudantes do ensino superior'),
                ...(self::describesPersonalCollaboration() ? [[
                    'heading' => 'Colaboração entre contas',
                    'body' => self::personalCollaborationParagraphs(),
                ]] : []),
                ...(self::describesMaterialSharing() ? [[
                    'heading' => 'Partilha de materiais pedagógicos',
                    'body' => self::materialSharingParagraphs(),
                ]] : []),
                ...(self::describesMaterialSharingInvitations() ? [[
                    'heading' => 'Convites de partilha a quem não tem conta',
                    'body' => self::materialSharingInvitationParagraphs(),
                ]] : []),
                [
                    'heading' => 'Inteligência artificial',
                    'body' => self::describesAiProvider() ? self::aiSectionWithProvider() : self::aiSectionBeforeProvider(),
                ],
                [
                    'heading' => 'Durante quanto tempo',
                    'body' => [
                        'Indicam-se abaixo os prazos que a aplicação cumpre efetivamente, de forma automática. Onde ainda não existe um prazo aplicado por uma rotina, esta página não afirma um.',
                        'Conta ativa: os dados da conta são conservados enquanto a conta existir.',
                        'Pedido de encerramento de conta: existe um período de recuperação de '.self::closureDays().' dias, durante o qual pode cancelar o pedido. Terminado esse período, uma rotina diária remove os dados que o identificam a si, e com eles os dados identificativos dos alunos da sua organização pessoal — é aqui, e só aqui, que há anonimização no sentido próprio: a relação com a pessoa deixa de existir e não pode ser reposta. Os dados de uma organização institucional de que seja apenas membro não são afetados: pertencem à instituição.',
                        ...self::higherEducationParagraphs('privacyRetention'),
                        'Exportações dos seus dados: ficam disponíveis '.self::exportHours().' horas e são depois eliminadas automaticamente, por uma rotina que corre de hora a hora.',
                        'Ficheiros temporários de importações e exportações não confirmadas: eliminados automaticamente algumas horas depois do último toque, também de hora a hora.',
                        'Pedidos de suporte à espera de resposta sua: enviamos um lembrete ao fim de '.self::supportReminderDays().' dias e, se não houver resposta, o pedido é encerrado automaticamente ao fim de '.self::supportAutoResolveDays().' dias. Um pedido que esteja do nosso lado, à espera que lhe respondamos, não é encerrado por inatividade.',
                        'Pedidos de suporte encerrados: o conteúdo completo — o que escreveu, as respostas e o seu nome e endereço de email — é conservado durante '.self::supportRetainedMonths().' meses a contar do encerramento. Findo esse prazo, uma rotina diária elimina as mensagens e coloca a nulo o nome, o endereço de email e o conteúdo do pedido; permanece apenas informação que não permite identificá-lo — a referência, o assunto escolhido da lista, o estado e as datas —, para sabermos quantos pedidos de cada tipo existiram. Se responder a um pedido já encerrado, ele reabre e a contagem só recomeça quando voltar a ser encerrado.',
                        ...(self::describesUsageMetrics() ? ['Métricas de utilização do serviço: os registos detalhados são eliminados por uma rotina que corre de hora a hora, ao fim de '.self::usageEventsDays().' dias, e as contagens diárias associadas a cada conta ao fim de '.self::usageRollupsDays().' dias. As de uma conta cujo encerramento é pedido são eliminadas no momento do pedido, e não voltam se o pedido for cancelado. A data em que a conta deu cada primeiro passo — primeira turma, primeiros alunos, primeiro registo — conserva-se durante '.self::usageRollupsDays().' dias; depois fica apenas a indicação de que o passo foi dado, sem data, enquanto a conta existir. Uma e outra são eliminadas com a oposição à recolha, com o pedido de encerramento ou com a conta.'] : []),
                        ...(self::describesAiUsageRecords() ? ['Registos de utilização da inteligência artificial (quem pediu, funcionalidade, modelo, tokens, momento e resultado, nunca o conteúdo): conservados durante '.self::aiUsageMonths().' meses de calendário, contando o mês em curso, e depois eliminados por uma rotina diária.'] : []),
                        ...(self::describesPersonalCollaboration() ? ['Convites e pedidos da colaboração entre contas: os prazos estão na secção «Colaboração entre contas».'] : []),
                        ...(self::describesMaterialSharing() ? ['Partilhas de materiais pedagógicos: os prazos estão na secção «Partilha de materiais pedagógicos».'] : []),
                        ...(self::describesMaterialSharingInvitations() ? ['Convites de partilha a quem não tem conta e pedidos para não voltar a receber esses convites: os prazos estão na secção «Convites de partilha a quem não tem conta».'] : []),
                        ...(self::describesSpecialEducation() ? ['Educação Especial e Inclusão: os acompanhamentos não são eliminados pela aplicação — terminam e ficam na história —, e os restantes dados da área seguem as regras dos dados pedagógicos indicadas nesta secção, com as particularidades descritas na secção «Educação Especial e Inclusão».'] : []),
                        'Registos técnicos do servidor: rotação automática de 14 dias.',
                        'Cópias de segurança da base de dados: rotação de 30 cópias diárias e 12 mensais. Um dado eliminado da aplicação pode subsistir numa cópia de segurança até essa cópia ser substituída pela rotação.',
                        ...(self::describesLessonService() ? [
                            'Histórico de correções do resultado de uma aula: conservado enquanto a aula existir. Não está definido um prazo automático de eliminação, e por isso não indicamos um.',
                            'Exportação pessoal e cópias de segurança operacionais: a exportação que descarrega contém o que o próprio registou — incluindo o histórico das suas correções — e a causa das aulas da turma; as indicações e correções reservadas de outros professores não fazem parte dela. As cópias de segurança operacionais da base de dados, acessíveis apenas à nossa equipa técnica, contêm todos os dados, incluindo os reservados, pelos prazos de rotação indicados acima.',
                        ] : []),
                        ...(self::describesCommercialTerms() ? ['Dados de faturação e registo de pedidos de subscrição e de pagamentos: conservados enquanto forem necessários ao cumprimento das obrigações fiscais e contabilísticas. Não está definido um prazo automático de eliminação, e por isso não indicamos um.'] : []),
                        'Registo de atividade: conservado enquanto for necessário como registo de segurança de quem fez o quê. Não está definido um prazo automático de eliminação, e por isso não indicamos um.',
                        'Dados pedagógicos de anos letivos anteriores: não existe hoje eliminação automática por antiguidade. Quando existir, o prazo será indicado aqui antes de ser aplicado.',
                        'Reportes exportados para o nosso sistema de acompanhamento: quando o pedido é eliminado ou o conteúdo expurgado, o issue correspondente no GitHub é reescrito — fica sem conteúdo e fechado. A plataforma conserva um histórico de edições acessível à nossa equipa: reduzimos o que lá está ao mínimo que ela permite, e é por isso que a exportação é uma decisão caso a caso da nossa equipa, e não um passo automático.',
                        'Suspensão excecional de um prazo: a eliminação de um pedido de suporte pode ser suspensa quando a conservação seja necessária ao cumprimento de uma obrigação legal, à investigação de fraude, abuso ou incidente de segurança, ou à declaração, ao exercício ou à defesa de direitos. A suspensão é decidida por um administrador da plataforma, o motivo é registado, e o acesso continua limitado a quem já o tinha. Cessado o fundamento, a suspensão é levantada e o pedido é eliminado ou anonimizado no ciclo seguinte, contado a partir do encerramento e não da data em que a suspensão terminou.',
                    ],
                ],
                [
                    'heading' => 'Os seus direitos',
                    'body' => [
                        'Sobre os dados da sua conta, os direitos exercem-se perante a '.self::entity().', escrevendo para '.self::contact('privacy_email').'.',
                        self::describesLessonService()
                            ? 'Acesso e retificação: pode consultar e corrigir os seus dados diretamente na aplicação — por exemplo, o resultado e a causa de uma aula que registou, ficando a correção no histórico da aula — e pedir-nos o que não conseguir fazer por si.'
                            : 'Acesso e retificação: pode consultar e corrigir os seus dados diretamente na aplicação, e pedir-nos o que não conseguir fazer por si.',
                        'Apagamento: pode pedir o encerramento da conta a partir das definições, com o efeito e o prazo descritos acima.',
                        'Limitação, oposição e portabilidade: '.(self::describesUsageMetrics() ? 'com exceção da oposição às métricas de utilização, que se exerce nas definições da conta, ' : '').'não existe um mecanismo automático na aplicação; exercem-se pelo mesmo endereço. Quando a portabilidade se aplique, entregamos os dados abrangidos em formato estruturado e de uso corrente.',
                        'A exportação disponível dentro da aplicação é uma funcionalidade do produto, pensada para lhe devolver o seu trabalho e permitir reimportá-lo. É útil para exercer estes direitos, mas não se confunde com eles nem esgota o direito de portabilidade, cujo âmbito é definido pela lei e não por nós.',
                        'Sobre os dados dos alunos, os direitos dos titulares exercem-se perante o responsável pelo tratamento — o professor ou a escola, consoante o caso. O Lapispro presta a assistência necessária para lhes dar resposta, nos termos do Acordo de Tratamento de Dados.',
                        'Tem o direito de apresentar reclamação junto da autoridade de controlo. Em Portugal, é a Comissão Nacional de Proteção de Dados (CNPD).',
                    ],
                ],
                [
                    'heading' => 'Segurança',
                    'body' => [
                        'Todo o acesso é feito por ligação cifrada (HTTPS).',
                        'Os dados de identificação dos alunos são cifrados na base de dados; o resto da aplicação usa um pseudónimo.',
                        'Cada organização só acede aos seus próprios dados, e essa separação é imposta no servidor, não apenas escondida na interface.',
                        'Todas as autorizações são verificadas no servidor. Esconder um botão nunca é o controlo de acesso.',
                        'As palavras-passe não são guardadas: fica apenas uma representação criptográfica irreversível. Estão disponíveis autenticação em dois passos e chaves de acesso.',
                        'Existem cópias de segurança regulares da base de dados e um registo de atividade.',
                        'Nenhum sistema é totalmente seguro, e não prometemos segurança absoluta. Procuramos reduzir o risco e responder com rapidez a qualquer incidente.',
                    ],
                ],
                [
                    'heading' => 'Acesso técnico da nossa equipa',
                    'body' => [
                        'Pessoal técnico especificamente autorizado da '.self::entity().' pode aceder à sua conta e aos dados nela tratados quando isso for necessário para prestar assistência, diagnosticar uma anomalia, fazer manutenção, proteger a segurança do serviço, investigar um incidente ou verificar o correto funcionamento.',
                        'Esse acesso pode ocorrer sem ter existido um pedido seu, quando a verificação técnica o justifique — não depende de ter aberto previamente um pedido de suporte.',
                        'É limitado a quem foi especificamente autorizado para o efeito, essas pessoas estão vinculadas a um dever de confidencialidade, e o acesso nunca é usado para publicidade, para criar perfis, nem para qualquer finalidade que não seja prestar, manter ou proteger o serviço.',
                        'Fica sempre registado no registo de atividade, identificado como acesso técnico.',
                        'Quanto aos dados dos seus alunos, este acesso segue o regime e os limites descritos no Acordo de Tratamento de Dados.',
                        'O fundamento deste tratamento é o mesmo indicado em «Com que fundamento tratamos os dados da sua conta» para a segurança e a integridade do serviço: interesse legítimo, exceto quando a lei nos obrigue a agir de outra forma.',
                    ],
                ],
                [
                    'heading' => 'Cookies e armazenamento no navegador',
                    'body' => [
                        'A auditoria técnica ao produto encontrou apenas cookies estritamente necessários e de funcionamento. Não há cookies de publicidade, de marketing ou de análise de tráfego, e não é carregado qualquer serviço de terceiros no seu navegador — os tipos de letra são servidos do nosso próprio domínio.',
                        'Cookie de sessão: mantém a sua autenticação entre páginas.',
                        'Cookie de proteção contra falsificação de pedidos (CSRF): protege os formulários.',
                        ...(self::describesSelfAssessmentAccess() ? [
                            'Autoavaliação preenchida pelo aluno: usa estes dois cookies, o de sessão para manter aberto o acesso a essa autoavaliação e o de proteção dos formulários. Nas páginas que mostram códigos ou respostas de autoavaliação, o navegador guarda ainda, no armazenamento de sessão, as chaves que cifram o histórico dessas páginas.',
                        ] : []),
                        'Preferências de interface: o tema claro/escuro e o estado do menu lateral.',
                        'Além de cookies, o Lapispro guarda no armazenamento local do seu navegador a preferência de tema e rascunhos de grelhas de correção ainda por submeter. Os rascunhos ficam apenas no seu equipamento, nunca são enviados por si só, e são removidos quando a grelha é guardada.',
                        'Não é apresentado pedido de consentimento porque não identificámos nenhuma finalidade que o exija. Esta é a descrição do que a auditoria encontrou; a qualificação jurídica de cada um destes elementos está sujeita a validação, e se dela resultar que algum exige consentimento, passará a ser pedido.',
                    ],
                ],
                [
                    'heading' => 'Subcontratantes',
                    'body' => self::describesAiProvider() ? [
                        'Recorremos a terceiros para prestar o serviço: alojamento, entrega de rede, envio de email, funcionalidades de inteligência artificial e acompanhamento interno de problemas.',
                        'A identificação de cada um, o seu papel, o país onde está constituído e as condições relevantes constam da lista de subcontratantes, publicada em página própria. É a lista em vigor, e só inclui aqueles cuja utilização podemos confirmar.',
                        'Não vendemos nem cedemos dados pessoais a terceiros.',
                    ] : [
                        'Recorremos a terceiros para prestar o serviço. Indicamos abaixo apenas aqueles cuja utilização podemos confirmar; nenhum outro é nomeado por suposição.',
                        'Contabo GmbH — alojamento do servidor onde a aplicação, a base de dados, os ficheiros e as cópias de segurança residem. É uma sociedade constituída na Alemanha.',
                        'Cloudflare, Inc. — sistema de nomes de domínio, entrega de rede e terminação de tráfego cifrado à frente do domínio. É uma sociedade constituída nos Estados Unidos da América e opera uma rede distribuída por vários países.',
                        'Envio de email transacional (verificação de conta, recuperação de palavra-passe): feito através de um servidor de correio configurado pelo operador da plataforma. Não nomeamos aqui o fornecedor por não o podermos confirmar nesta data; será indicado quando estiver verificado.',
                        'Não está configurado qualquer fornecedor de inteligência artificial, pelo que nenhum dado é enviado para um.',
                        'GitHub, Inc. — alojamento do nosso sistema interno de acompanhamento de problemas, para onde a nossa equipa pode exportar, caso a caso, a parte técnica de um reporte, nos termos descritos em «Contactos e suporte». É uma sociedade constituída nos Estados Unidos da América, subsidiária da Microsoft Corporation.',
                        'Não vendemos nem cedemos dados pessoais a terceiros.',
                    ],
                ],
                [
                    'heading' => 'Transferências internacionais',
                    'body' => [
                        'A aplicação, a base de dados, os ficheiros e as cópias de segurança residem num único servidor, alojado por uma sociedade constituída na Alemanha.',
                        // A avaliação das transferências concluída (27/12/2026) entra com a versão geral do ensino
                        // superior, já anunciada: antes dessa data, o texto e a versão ficam exatamente como estavam.
                        self::withHigherEducation('O tráfego passa pela rede da Cloudflare, uma sociedade constituída nos Estados Unidos da América, que opera pontos de presença em vários países. Não podemos, nesta data, afirmar que todo o tratamento por essa via ocorre exclusivamente no Espaço Económico Europeu.', 'O tráfego passa pela rede da Cloudflare, uma sociedade constituída nos Estados Unidos da América, que opera pontos de presença em vários países, pelo que esse tratamento pode ocorrer fora do Espaço Económico Europeu. A Cloudflare está certificada no quadro de privacidade de dados UE-EUA (Data Privacy Framework), que a Comissão Europeia reconheceu como garantindo um nível de proteção adequado.'),
                        self::withHigherEducation('A parte técnica de um reporte de problema exportado pela nossa equipa reside no GitHub, uma sociedade constituída nos Estados Unidos da América. Não podemos afirmar que esse tratamento ocorre exclusivamente no Espaço Económico Europeu.', 'A parte técnica de um reporte de problema exportado pela nossa equipa reside no GitHub, uma sociedade constituída nos Estados Unidos da América, certificada no mesmo quadro.'),
                        ...(self::describesAiProvider() ? [self::describesTwoAiProviders()
                            ? 'Os pedidos de inteligência artificial são tratados por prestadores externos, identificados na lista de subcontratantes, cujas condições permitem o tratamento fora do Espaço Económico Europeu. Um pedido pode ser processado em qualquer região onde o prestador que o trata opere e, conforme o prestador, os dados que este conserva podem ficar armazenados nos Estados Unidos da América, sem opção de tratamento exclusivamente na União Europeia. Não afirmamos, por isso, que esse tratamento ocorre exclusivamente no Espaço Económico Europeu. As transferências que daí resultem regem-se pelas disposições sobre transferências de dados do acordo de tratamento de dados celebrado com cada prestador.'
                            : 'Os pedidos de inteligência artificial são tratados por um prestador externo cujas condições lhe permitem tratar os dados em qualquer país onde mantenha instalações, pelo que não podemos afirmar que esse tratamento ocorre exclusivamente no Espaço Económico Europeu. As transferências que daí resultem regem-se pelas disposições sobre transferências de dados do acordo de tratamento de dados celebrado com esse prestador, que está identificado na lista de subcontratantes.'] : []),
                        // Na versão do ensino superior a Google já saiu da lista (retiresGoogle): o único prestador de
                        // IA é a Anthropic, que NÃO está no Data Privacy Framework — o mecanismo são as cláusulas.
                        ...(! self::describesHigherEducation() ? [
                            'A avaliação formal destas transferências, e a identificação dos mecanismos jurídicos que as enquadram, está em curso e será refletida nesta página. Enquanto não estiver concluída, preferimos dizê-lo a afirmar uma localização que não podemos comprovar.',
                        ] : (self::describesAiProvider() ? [
                            'No caso da inteligência artificial, o mecanismo são as cláusulas contratuais-tipo do acordo de tratamento de dados da Anthropic, completadas pela nossa avaliação do impacto da transferência: os dados enviados são pseudonimizados (os nomes que a aplicação reconhece são substituídos e os números identificativos e os contactos que deteta são retirados, o que reduz mas não elimina a possibilidade de identificação), os dados que a Anthropic conserva ficam armazenados nos Estados Unidos da América, e aplicam-se as garantias que os Estados Unidos da América adotaram para o acesso das suas autoridades a dados vindos da União Europeia. Revemos esta avaliação pelo menos uma vez por ano e sempre que as condições do prestador mudem.',
                        ] : [])),
                    ],
                ],
                [
                    'heading' => 'Alterações a esta Política',
                    'body' => [
                        'Esta Política pode ser atualizada. A data de entrada em vigor da versão atual está indicada no início desta página.',
                        'Quando a alteração for material, procuraremos avisar através da aplicação ou por email antes de produzir efeitos.',
                    ],
                ],
            ],
        ];
    }

    /**
     * O acordo de tratamento — o professor como responsável, o Lapispro como
     * subcontratante dos dados dos alunos.
     *
     * DELIBERADAMENTE LEVE. Não é um contrato negociado com um cliente
     * empresarial: é o enquadramento de um professor que criou conta sozinho e
     * vai lá pôr os alunos da sua turma. Um documento de vinte páginas com
     * cláusulas de auditoria presencial não seria mais protetor — seria apenas
     * menos lido, e o que ninguém lê não protege ninguém.
     *
     * @return array{title: string, effective_from: string, intro: string, sections: list<array{heading: string, body: list<string>}>, related: list<array{label: string, href: string}>}
     */
    private static function processingDocument(): array
    {
        return [
            'title' => 'Acordo de Tratamento de Dados',
            'effective_from' => self::processingEffectiveFrom(),
            'intro' => 'Quando são registados alunos no Lapispro, as finalidades desses dados são determinadas pelo responsável pelo tratamento, e o Lapispro trata-os por conta dele. Este documento descreve as condições dessa relação. É deliberadamente curto, porque um acordo que ninguém lê não protege ninguém.',
            'related' => [
                ['label' => 'Termos de Utilização', 'href' => '/termos'],
                ['label' => 'Política de Privacidade', 'href' => '/privacidade'],
                ...(self::describesAiProvider() ? [['label' => 'Lista de subcontratantes', 'href' => '/subcontratantes']] : []),
            ],
            'sections' => [
                [
                    'heading' => 'Para que serve este documento',
                    'body' => [
                        'O Regulamento Geral sobre a Proteção de Dados exige que, quando alguém trata dados pessoais por conta de outra pessoa, exista um acordo escrito a fixar o que pode e não pode fazer com eles. É isso que este documento é.',
                        'Faz parte integrante dos Termos de Utilização e aplica-se a partir do momento em que introduz no Lapispro dados relativos a um aluno.',
                        'Não precisa de assinar nem devolver nada: aceitá-lo faz parte de aceitar os Termos.',
                    ],
                ],
                [
                    'heading' => 'Quem é quem',
                    'body' => [
                        'Quem introduz dados de alunos no Lapispro deve fazê-lo enquanto responsável pelo tratamento ou devidamente autorizado pelo responsável pelo tratamento competente.',
                        self::withHigherEducation('Isto abrange duas situações, e este acordo aplica-se às duas. O professor que exerce a atividade a título próprio e determina ele mesmo as finalidades do tratamento é o responsável. O professor que atua sob a autoridade de uma escola ou agrupamento trata os dados no âmbito dessa autoridade, e o responsável é a instituição.', 'Isto abrange duas situações, e este acordo aplica-se às duas. O professor que exerce a atividade a título próprio e determina ele mesmo as finalidades do tratamento é o responsável. O professor que atua sob a autoridade de uma escola, agrupamento ou instituição de ensino superior trata os dados no âmbito dessa autoridade, e o responsável é a instituição.'),
                        'A '.self::entity().' é a subcontratante em qualquer das situações: quando trata esses dados apenas para prestar o serviço, atua por conta do responsável pelo tratamento e não para finalidades próprias. Não determina as finalidades pedagógicas nem define a base jurídica aplicável.',
                        self::withHigherEducation('A utilização do Lapispro por escolas e agrupamentos, com vários professores sob uma administração comum, ainda não está disponível para adesão, e será enquadrada em documento próprio quando estiver. Até lá, este acordo é o enquadramento do acesso feito através de uma conta individual.', 'A utilização do Lapispro por escolas e agrupamentos, com vários professores sob uma administração comum, ainda não está disponível para adesão, e será enquadrada em documento próprio quando estiver. Até lá, este acordo é o enquadramento do acesso feito através de uma conta individual, incluindo a de um docente do ensino superior.'),
                    ],
                ],
                [
                    'heading' => 'Objeto, duração e natureza do tratamento',
                    'body' => [
                        self::withHigherEducation('Objeto: a prestação do Lapispro enquanto plataforma de gestão de turmas, avaliação e acompanhamento pedagógico.', 'Objeto: a prestação do Lapispro enquanto plataforma de gestão de turmas e de unidades curriculares, avaliação e acompanhamento pedagógico.'),
                        'Natureza e finalidade: recolher, guardar, organizar, calcular, consultar e devolver os dados registados através da conta, exclusivamente para prestar o serviço contratado.',
                        'Quando as funcionalidades assistidas por inteligência artificial estiverem ativas e forem utilizadas, isso inclui ainda transmitir a um subcontratante de IA um subconjunto pseudonimizado e minimizado desses dados, apenas o necessário ao pedido feito e apenas no momento em que o professor o faz. O que pode e não pode integrar esse subconjunto está descrito na secção «Inteligência artificial» da Política de Privacidade, que faz parte deste enquadramento. '.match (true) {
                            self::describesTwoAiProviders() => 'Os subcontratantes de IA estão identificados na lista de subcontratantes, e cada pedido é enviado a um só deles.',
                            self::describesAiProvider() => 'O subcontratante de IA em utilização está identificado na lista de subcontratantes.',
                            default => 'Nesta data não está configurado qualquer fornecedor de IA e nenhum dado é transmitido por essa via.',
                        },
                        ...(self::describesAiTexts() ? ['As funcionalidades de inteligência artificial são ativadas uma a uma pelo operador da plataforma e estão desligadas por omissão. Não tratam dados do ensino superior nem de turmas de apoio.'] : []),
                        ...(self::describesPersonalCollaboration() ? ['Quando a colaboração entre contas é utilizada, isso inclui ainda guardar e transmitir à conta de outro utilizador, por instrução de quem envia, o texto de um pedido de colaboração ou de uma resposta e, se quem pede a escrever, uma identificação mínima do aluno. É transmitido apenas o que quem envia escreveu; nenhum outro dado da conta é transmitido, e só as duas partes o leem. Cada profissional responde pela legitimidade dessa comunicação, nos termos das regras e instruções do responsável pelo tratamento. A secção «Colaboração entre contas» da Política de Privacidade descreve este tratamento e faz parte deste enquadramento.'] : []),
                        ...(self::describesSpecialEducation() ? ['Quando a área «Educação Especial e Inclusão» está disponível na organização, isso inclui ainda guardar e organizar os dados do acompanhamento individual dos alunos e mostrá-los apenas aos profissionais que a eles têm acesso, nos termos descritos na secção «Educação Especial e Inclusão» da Política de Privacidade, que faz parte deste enquadramento. Nenhum desses dados é transmitido a um subcontratante de inteligência artificial.'] : []),
                        'Duração: enquanto a conta existir, e depois durante o período de recuperação previsto nos Termos.',
                        self::withHigherEducation('Titulares dos dados: os alunos cujos dados sejam registados através da conta.', 'Titulares dos dados: os alunos e os estudantes do ensino superior cujos dados sejam registados através da conta.'),
                        self::withHigherEducation('Categorias de dados: identificação do aluno (nome e, quando indicado, número de processo)', 'Categorias de dados: identificação do aluno ou estudante (nome e, quando indicado, número de processo ou número de estudante)').', eventualmente data de nascimento e fotografia, e dados pedagógicos — turmas e inscrições, classificações e resultados, instrumentos de avaliação, registos de acompanhamento, autoavaliações, estratégias e medidas, aulas e sumários, o resultado da ocorrência de cada aula, a indicação e descrição curta opcional de atividade letiva da turma fora da aula, assiduidade por aula (presente/falta), e relatórios.',
                        ...self::higherEducationParagraphs('processingCategories'),
                        ...(self::describesSpecialEducation() ? [
                            'Em todas as organizações, a caracterização pedagógica do aluno feita na turma (potencialidades, interesses, necessidades, barreiras à aprendizagem e participação) e as medidas de suporte registadas na turma, incluindo as seletivas e adicionais, podem revelar necessidades educativas específicas ou informação relacionada com deficiência ou saúde, e constituir por isso categorias especiais de dados (artigo 9.º do Regulamento).',
                            'Na área «Educação Especial e Inclusão», quando disponível — titulares dos dados: os alunos acompanhados, na sua maioria menores, incluindo os que não estão inscritos numa turma de quem os acompanha. Categorias de dados: a identificação do aluno acompanhado (pseudónimo, iniciais ou nome); os acompanhamentos (tipo de responsabilidade, datas, finalidade e informação partilhada); os objetivos individuais, com as suas áreas, observações e revisões; os apoios e o diário de intervenção (sessões, presença, sumário, próximos passos, observações individuais e apreciação); o perfil pedagógico; a caderneta pedagógica; as sínteses de avaliação; e as medidas de suporte ancoradas no aluno, incluindo as seletivas e adicionais, com as suas revisões e o conteúdo das adaptações curriculares.',
                            'A aplicação não pede, em nenhum destes dados, diagnósticos nem relatórios clínicos, mas os da área podem igualmente revelar necessidades educativas específicas ou informação relacionada com deficiência ou saúde, e constituir por isso categorias especiais de dados (artigo 9.º do Regulamento). O fundamento para tratar uns e outros é assegurado pelo responsável pelo tratamento.',
                        ] : []),
                        ...(self::describesSelfAssessmentAccess() ? [
                            'Quando o professor disponibiliza a autoavaliação ao aluno: o código de acesso de cada aluno (guardado cifrado, com o período a que respeita e a sua validade) e os dados técnicos da sessão temporária do aluno — endereço IP, identificador do navegador e endereço da última página visitada. O código — o valor cifrado e a respetiva impressão digital — é apagado um dia depois de expirar; fica apenas o registo de que o cartão existiu, com a sua validade. Fora do controlo do Lapispro, o histórico global do navegador do aluno pode guardar o endereço da página de entrada tal como foi aberto, incluindo o código quando o aluno entra por QR ou por ligação pessoal.',
                        ] : []),
                        'Associada aos registos de aula pode existir ainda a categoria operacional de ausência do professor (formação, serviço oficial, outro), quando registada. É escolhida entre opções fechadas, sem texto livre sobre o motivo, e não constitui categoria especial de dados.',
                        ...(self::describesLessonService() ? [
                            'Associada ao resultado de uma aula prevista e não realizada pode existir ainda a causa operacional, escolhida entre opções fechadas (incluindo a greve e a escola encerrada por causa da greve), com uma descrição curta quando a causa é «outra», e, a título facultativo e reservado ao próprio professor, a indicação da sua própria situação perante uma greve. Cada correção a um resultado de aula guarda o seu autor, a data, os valores anteriores e novos e um motivo curto. Estes registos dizem respeito à atividade do professor e não identificam alunos.',
                        ] : []),
                    ],
                ],
                [
                    'heading' => 'As suas instruções',
                    'body' => [
                        'Os dados dos alunos são tratados apenas de acordo com as instruções recebidas através da conta, dadas em nome do responsável pelo tratamento. Essas instruções são, na prática, aquilo que é feito na aplicação e o que estes documentos preveem.',
                        'Não usamos os dados dos alunos para finalidades próprias, não os cruzamos com dados de outra organização, não os usamos para publicidade nem para criar perfis comerciais, e não os usamos para desenvolver ou treinar modelos de inteligência artificial.',
                        ...(self::describesPersonalCollaboration() ? [self::describesMaterialSharing()
                            ? 'Enviar um pedido de colaboração ou uma resposta a outra conta é uma instrução para o transmitir a essa conta, e só a ela.'
                            : 'Enviar um pedido de colaboração ou uma resposta a outra conta é uma instrução para o transmitir a essa conta, e só a ela. Fora disso, não cruzamos os dados de uma conta com os de outra.'] : []),
                        ...(self::describesMaterialSharing() ? ['Partilhar com outro utilizador a estrutura de um material é uma instrução do professor para partilhar essa estrutura, sem dados pessoais; a aplicação não inclui os dados registados sobre os alunos.'.(self::describesPersonalCollaboration() ? ' Fora destes dois casos, não cruzamos os dados de uma conta com os de outra.' : '')] : []),
                        ...(self::describesSpecialEducation() ? ['Os dados da área «Educação Especial e Inclusão» nunca são transmitidos a um subcontratante de inteligência artificial.'] : []),
                        'Se alguma vez formos obrigados por lei a tratar esses dados de outra forma, informamo-lo antes de o fazer, salvo se a própria lei o proibir.',
                        ...(self::describesHigherEducation() ? ['Os deveres de quem utiliza o Lapispro estão resumidos nos Termos, em «Proteção de dados: quem responde pelo quê». As nossas obrigações como subcontratante são as deste acordo e não dependem de qualquer declaração sua.'] : []),
                    ],
                ],
                [
                    'heading' => 'Confidencialidade',
                    'body' => [
                        'O acesso aos dados está limitado a quem precisa dele para operar e manter o serviço, e essas pessoas estão vinculadas a um dever de confidencialidade.',
                        'A aplicação permite que pessoal técnico especificamente autorizado aceda a uma conta para prestar assistência, diagnosticar uma anomalia, fazer manutenção, proteger a segurança do serviço, investigar um incidente ou verificar o correto funcionamento. Esse acesso não depende de ter existido um pedido seu: pode ser iniciado pela nossa própria verificação técnica quando isso se justifique. Fica limitado ao necessário para essas finalidades e é feito apenas por quem foi especificamente autorizado para o efeito.',
                        'Esse acesso fica sempre registado no registo de atividade, identificado como acesso técnico e não como uma ação sua — e não altera a repartição de responsabilidades descrita neste acordo: continuamos subcontratantes quanto aos dados dos alunos, mesmo quando o acesso técnico implica vê-los para reproduzir ou verificar um problema.',
                        ...(self::describesSpecialEducation() ? ['Na área «Educação Especial e Inclusão», o acesso técnico não inclui o conteúdo da área: durante uma sessão de suporte técnico, a aplicação não o mostra, não o exporta nem o descarrega, e recusa criar, alterar ou eliminar acompanhamentos, objetivos, apoios, sessões do diário, medidas, perfis pedagógicos, registos da caderneta e sínteses.'] : []),
                    ],
                ],
                [
                    'heading' => 'Segurança',
                    'body' => [
                        'Aplicamos as medidas descritas na secção «Segurança» da Política de Privacidade: ligação cifrada, cifragem da identidade do aluno na base de dados, pseudonimização no resto da aplicação, isolamento entre organizações imposto no servidor, autorizações verificadas no servidor, palavras-passe guardadas apenas como representação irreversível, autenticação em dois passos e chaves de acesso disponíveis, cópias de segurança regulares e registo de atividade.',
                        'Estas medidas podem evoluir. Qualquer alteração manterá um nível de proteção equivalente ou superior.',
                    ],
                ],
                [
                    'heading' => 'Outros subcontratantes',
                    'body' => [
                        match (true) {
                            self::describesTwoAiProviders() => 'Recorremos a outros prestadores para alojamento, entrega de rede, envio de email e funcionalidades de inteligência artificial. Estão identificados na lista de subcontratantes, publicada em página própria, que é a lista em vigor. Os prestadores das funcionalidades de inteligência artificial são subcontratantes da mesma natureza, sujeitos às mesmas regras, e só tratam dados quando uma dessas funcionalidades é pedida.',
                            self::describesAiProvider() => 'Recorremos a outros prestadores para alojamento, entrega de rede, envio de email e funcionalidades de inteligência artificial. Estão identificados na lista de subcontratantes, publicada em página própria, que é a lista em vigor. O prestador das funcionalidades de inteligência artificial é um subcontratante da mesma natureza, sujeito às mesmas regras, e só trata dados quando uma dessas funcionalidades é pedida.',
                            default => 'Recorremos a outros prestadores para alojamento, entrega de rede e envio de email. Estão identificados na secção «Subcontratantes» da Política de Privacidade, que é a lista em vigor. Um fornecedor de inteligência artificial seria um subcontratante da mesma natureza, sujeito às mesmas regras; nesta data não existe nenhum configurado, e a sua identificação nessa lista precederá qualquer tratamento real por essa via.',
                        },
                        self::describesAiProvider()
                            ? 'Ao aceitar este acordo autoriza-nos, de forma geral, a recorrer a esses prestadores e a substituí-los. Quando um for acrescentado ou substituído, a lista é atualizada e informamo-lo através da aplicação ou por email; pode opor-se, cessando a utilização do serviço se a alteração não lhe convier.'
                            : 'Ao aceitar este acordo autoriza-nos, de forma geral, a recorrer a esses prestadores e a substituí-los. Quando um for acrescentado ou substituído, a lista é atualizada nessa página e pode opor-se, cessando a utilização do serviço se a alteração não lhe convier.',
                        ...(self::describesAiTexts() ? ['Se se opuser a um prestador de inteligência artificial, pode também pedir-nos, escrevendo para '.self::contact('privacy_email').', que as funcionalidades de inteligência artificial fiquem desligadas na sua organização, sem deixar de usar o resto do serviço.'] : []),
                        'Cada prestador fica vinculado a obrigações de proteção de dados não menos exigentes do que as deste acordo, e continuamos responsáveis perante si pelo que fizerem.',
                    ],
                ],
                [
                    'heading' => 'Apoio ao responsável pelo tratamento',
                    'body' => [
                        self::withHigherEducation('Se um aluno, ou quem o representa,', 'Se um aluno ou estudante, ou quem o represente,').' exercer um direito perante o responsável pelo tratamento — acesso, retificação, apagamento, limitação, oposição ou portabilidade — prestamos a assistência razoável para lhe dar resposta. Boa parte pode ser feita diretamente na aplicação: consultar, corrigir e exportar.',
                        ...self::higherEducationParagraphs('processingSupport'),
                        'Se recebermos um pedido desses dirigido a nós, encaminhamo-lo para o titular da conta e não respondemos em lugar do responsável pelo tratamento.',
                        'Prestamos também a assistência razoável no que respeite à segurança do tratamento, à notificação de violações de dados e a eventuais avaliações de impacto, na medida da informação de que dispomos.',
                        ...(self::describesSpecialEducation() ? ['Para a área «Educação Especial e Inclusão», disponibilizamos ao responsável pelo tratamento, mediante pedido, a informação de que dispomos sobre o tratamento e as medidas de proteção aplicadas, para a avaliação de impacto que lhe caiba fazer.'] : []),
                    ],
                ],
                [
                    'heading' => 'Violações de dados pessoais',
                    'body' => [
                        'Se tomarmos conhecimento de uma violação de dados pessoais que afete dados de alunos registados através da sua conta, informamo-lo sem demora injustificada, com a informação de que dispusermos: o que aconteceu, que dados foram afetados, que consequências prováveis identificámos e que medidas tomámos.',
                        'A notificação à autoridade de controlo e, quando for o caso, aos titulares, compete ao responsável pelo tratamento. Damos a informação necessária para o poder fazer.',
                    ],
                ],
                [
                    'heading' => 'Devolução e eliminação',
                    'body' => [
                        'Pode exportar os dados a partir da aplicação a qualquer momento, em qualquer plano.',
                        'Quando encerra a conta, decorrido o período de recuperação de '.self::closureDays().' dias previsto nos Termos, '.self::withHigherEducation('os dados identificativos dos alunos da sua organização pessoal são eliminados', 'os dados identificativos dos alunos e estudantes da sua organização pessoal, bem como o texto das justificações e dos motivos e os valores anteriores das retificações registados no ensino superior, são eliminados').' por uma rotina automática.',
                        'Um dado eliminado da aplicação pode subsistir numa cópia de segurança até essa cópia ser substituída pela rotação descrita na Política de Privacidade. Durante esse intervalo continua sujeito às mesmas medidas de segurança.',
                    ],
                ],
                [
                    'heading' => 'Informação e verificação',
                    'body' => [
                        'Disponibilizamos a informação necessária para demonstrar o cumprimento das obrigações deste acordo, mediante pedido razoável dirigido a '.self::contact('privacy_email').'.',
                        'Não estão previstas auditorias presenciais à infraestrutura por titulares de contas individuais: a infraestrutura é partilhada por todas as contas, e um acesso desses exporia os dados das outras.',
                    ],
                ],
                [
                    'heading' => 'Transferências',
                    'body' => [
                        'Aplica-se o descrito na secção «Transferências internacionais» da Política de Privacidade, incluindo o que aí se diz sobre o que ainda não podemos afirmar.',
                    ],
                ],
                [
                    'heading' => 'Alterações a este acordo',
                    'body' => [
                        'Este acordo pode ser atualizado. A data de entrada em vigor da versão atual está indicada no início desta página.',
                        'Quando a alteração for material, procuraremos avisar através da aplicação ou por email antes de produzir efeitos.',
                    ],
                ],
            ],
        ];
    }

    /**
     * A LISTA DE SUBCONTRATANTES, numa página própria.
     *
     * É O ÚNICO SÍTIO ONDE UM FORNECEDOR É IDENTIFICADO PELO NOME na versão que identifica o fornecedor de IA: a
     * Política, o Acordo e a página de Segurança dizem que existe um prestador e em que qualidade atua, e remetem
     * para aqui. A razão é prática — trocar de fornecedor passa a mudar uma lista, e não três documentos jurídicos
     * — e é também o que o Acordo promete: «a lista em vigor».
     *
     * SÓ OS QUE SE CONSEGUEM COMPROVAR, como sempre (`docs/legal.md`, «Subcontratantes — a auditoria factual»). O
     * que se diz sobre as condições do prestador de IA vem das condições oficiais do serviço, com as fontes
     * registadas no mesmo documento, e não de factos da conta por confirmar.
     *
     * ANTES DA DATA dessa versão a página diz o mesmo que a secção «Subcontratantes» da Política sempre disse.
     *
     * Com o segundo prestador anunciado, `$upcoming` dá a ler a lista que vem, como em privacy().
     *
     * @return array{title: string, effective_from: string, intro: string, sections: list<array{heading: string, body: list<string>}>, related: list<array{label: string, href: string}>, upcoming: array{effective_from: string, href: string}|null, preview: bool}
     */
    public static function subprocessors(bool $upcoming = false): array
    {
        return self::versioned(fn (): array => self::subprocessorsDocument(), $upcoming, '/subcontratantes', lessonService: false, higherEducation: self::describesAiProvider());
    }

    /**
     * @return array{title: string, effective_from: string, intro: string, sections: list<array{heading: string, body: list<string>}>, related: list<array{label: string, href: string}>}
     */
    private static function subprocessorsDocument(): array
    {
        return [
            'title' => 'Lista de subcontratantes',
            'effective_from' => PrivacyVersion::effectiveDate(),
            'intro' => 'Os prestadores a que o Lapispro recorre para prestar o serviço e que tratam dados pessoais por nossa conta. Indicamos apenas aqueles cuja utilização podemos confirmar; nenhum outro é nomeado por suposição.',
            'related' => [
                ['label' => 'Termos de Utilização', 'href' => '/termos'],
                ['label' => 'Política de Privacidade', 'href' => '/privacidade'],
                ['label' => 'Acordo de Tratamento de Dados', 'href' => '/tratamento-de-dados'],
            ],
            'sections' => [
                [
                    'heading' => 'Alojamento',
                    'body' => [
                        'Contabo GmbH — alojamento do servidor onde a aplicação, a base de dados, os ficheiros e as cópias de segurança residem. É uma sociedade constituída na Alemanha.',
                    ],
                ],
                [
                    'heading' => 'Rede e entrega de tráfego',
                    'body' => [
                        'Cloudflare, Inc. — sistema de nomes de domínio, entrega de rede e terminação de tráfego cifrado à frente do domínio. É uma sociedade constituída nos Estados Unidos da América e opera uma rede distribuída por vários países.',
                    ],
                ],
                [
                    'heading' => 'Envio de email',
                    'body' => [
                        'Envio de email transacional (verificação de conta, recuperação de palavra-passe): feito através de um servidor de correio configurado pelo operador da plataforma. Não nomeamos aqui o fornecedor por não o podermos confirmar nesta data; será indicado quando estiver verificado.',
                    ],
                ],
                [
                    'heading' => 'Inteligência artificial',
                    'body' => self::describesAiProvider() ? [
                        ...(self::retiresGoogle() ? self::secondAiProviderEntry() : [
                            ...(self::describesAiSecondProvider() ? ['Há dois prestadores de inteligência artificial disponíveis. Cada pedido é enviado a um só deles: o que estiver configurado na plataforma no momento do pedido.'] : []),
                            'Google, através do serviço Gemini API — funcionalidades de inteligência artificial, utilizadas apenas quando um professor pede uma delas e apenas com a informação descrita na secção «Inteligência artificial» da Política de Privacidade.',
                            'A entidade contratante é a que as condições do serviço determinam em função da modalidade do serviço e da morada de faturação da conta: na modalidade paga, com morada de faturação em Portugal, é a Google Cloud EMEA Limited, sociedade constituída na Irlanda.',
                            'Segundo as condições do serviço aplicáveis a quem está estabelecido no Espaço Económico Europeu, na versão em vigor à data desta lista: os pedidos e as respostas não são utilizados para melhorar os produtos da Google; são conservados por um período limitado — cinquenta e cinco dias, segundo a política de utilização do serviço — apenas para detetar e prevenir utilizações abusivas; e são tratados nos termos do acordo de tratamento de dados da Google para os produtos em que atua como subcontratante.',
                            'As mesmas condições permitem à Google tratar os dados em qualquer país onde ela ou os seus subcontratantes mantenham instalações.',
                            ...(self::describesAiSecondProvider() ? self::secondAiProviderEntry() : []),
                        ]),
                    ] : [
                        'Não está configurado qualquer fornecedor de inteligência artificial, pelo que nenhum dado é enviado para um.',
                    ],
                ],
                [
                    'heading' => 'Acompanhamento interno de problemas',
                    'body' => [
                        'GitHub, Inc. — alojamento do nosso sistema interno de acompanhamento de problemas, para onde a nossa equipa pode exportar, caso a caso, a parte técnica de um reporte, nos termos descritos em «Contactos e suporte». É uma sociedade constituída nos Estados Unidos da América, subsidiária da Microsoft Corporation.',
                    ],
                ],
                ...(self::retiresGoogle() ? [[
                    'heading' => 'Prestadores anteriores',
                    'body' => [
                        'Google, através do serviço Gemini API (Google Cloud EMEA Limited, Irlanda): prestador de inteligência artificial até 7 de dezembro de 2026. Já não recebe pedidos. Segundo as condições do serviço então em vigor, os pedidos enviados até essa data podem ser conservados pela Google até 55 dias, apenas para detetar e prevenir utilizações abusivas, e não são usados para melhorar os produtos da Google.',
                    ],
                ]] : []),
                [
                    'heading' => 'Alterações a esta lista',
                    'body' => self::describesAiProvider() ? [
                        'Quando um prestador é acrescentado ou substituído, esta lista é atualizada e a alteração é comunicada através da aplicação ou por email. O Acordo de Tratamento de Dados descreve a autorização que nos dá para recorrer a estes prestadores e como se pode opor a uma alteração.',
                    ] : [
                        'Quando um prestador é acrescentado ou substituído, esta lista é atualizada. O Acordo de Tratamento de Dados descreve a autorização que nos dá para recorrer a estes prestadores e como se pode opor a uma alteração.',
                    ],
                ],
            ],
        ];
    }

    /**
     * A entrada do segundo prestador de IA na lista de subcontratantes. Cada frase vem das páginas oficiais da
     * Anthropic registadas em `docs/legal.md`, «Segundo prestador de IA»; o que lá não está não se afirma.
     *
     * @return list<string>
     */
    private static function secondAiProviderEntry(): array
    {
        return [
            'Anthropic, através da API Claude — funcionalidades de inteligência artificial, utilizadas apenas quando um professor pede uma delas e apenas com a informação descrita na secção «Inteligência artificial» da Política de Privacidade.',
            'A entidade contratante é a que os termos comerciais da Anthropic determinam em função da residência do cliente: para um cliente residente no Espaço Económico Europeu, é a Anthropic Ireland, Limited, com sede em Dublin, na Irlanda.',
            self::describesAiTexts()
                ? 'Segundo os termos comerciais e o acordo de tratamento de dados da Anthropic, na versão em vigor à data desta lista: a Anthropic atua como subcontratante; não pode treinar modelos com os pedidos nem com as respostas; e o acordo incorpora, para as transferências para países terceiros, as cláusulas contratuais-tipo aprovadas pela Comissão Europeia. A Anthropic não está certificada no quadro de privacidade de dados UE-EUA (Data Privacy Framework); a transferência assenta nessas cláusulas, completadas por uma avaliação feita por nós, que tem em conta a pseudonimização dos dados enviados e as garantias aplicáveis nos Estados Unidos da América.'
                : 'Segundo os termos comerciais e o acordo de tratamento de dados da Anthropic, na versão em vigor à data desta lista: a Anthropic atua como subcontratante; não pode treinar modelos com os pedidos nem com as respostas; e o acordo incorpora, para as transferências para países terceiros e na medida em que a legislação de proteção de dados o exija, as cláusulas contratuais-tipo aprovadas pela Comissão Europeia.',
            'Segundo a política de conservação da Anthropic para a sua API, os pedidos e as respostas são eliminados dos seus sistemas no prazo de 30 dias após a receção ou a geração, salvo quando seja necessário conservá-los por mais tempo para fazer cumprir a política de utilização ou por obrigação legal. Se os sistemas automáticos de segurança da Anthropic assinalarem um pedido como violação dessa política, os pedidos e as respostas podem ser conservados até 2 anos, e as pontuações dessa classificação até 7 anos.',
            'A API da Anthropic não oferece uma opção de tratamento exclusivamente na União Europeia: o processamento dos pedidos pode ocorrer em qualquer região onde o serviço opere, e a única localização de armazenamento que a Anthropic disponibiliza é a dos Estados Unidos da América.',
            self::describesAiTexts()
                ? 'A lista dos subcontratantes da própria Anthropic é publicada por ela em trust.anthropic.com/subprocessors.'
                : 'A lista dos subcontratantes da própria Anthropic é publicada por ela em anthropic.com/subprocessors.',
        ];
    }

    /**
     * Os meses de conservação dos registos de utilização da IA: o mesmo número que `ai-usage:prune` cumpre.
     */
    private static function aiUsageMonths(): int
    {
        return app(RetentionPolicy::class)->aiUsageMonths();
    }

    /**
     * O que a versão dos registos de utilização acrescenta à secção «Inteligência artificial»: o que se regista,
     * quem os consulta por pessoa (ADR-0019) e o limite mensal por utilizador.
     *
     * @return list<string>
     */
    private static function aiUsageRecordsParagraphs(): array
    {
        return [
            'QUEM PODE CONSULTAR OS REGISTOS DE UTILIZAÇÃO DA IA. Cada registo identifica quem fez o pedido e em que conta, a funcionalidade, o modelo, os tokens consumidos, o momento, a duração e o resultado — nunca o conteúdo. O operador da plataforma, através das pessoas da nossa equipa expressamente autorizadas, pode consultá-los por pessoa, para gerir a capacidade, o custo e os limites; essas consultas ficam registadas. As organizações não recebem valores por pessoa. Os registos são conservados durante '.self::aiUsageMonths().' meses de calendário, contando o mês em curso.',
            ...(self::describesUsageMetrics() ? ['A opção «Não registar a minha utilização» refere-se às métricas de utilização do serviço e não abrange estes registos.'] : []),
            'LIMITE DE UTILIZAÇÃO. Cada utilizador tem um limite mensal de utilização de inteligência artificial, comum a todas as funcionalidades e a todas as contas a que tenha acesso. Quando é atingido, os pedidos deixam de ser aceites até ao início do mês seguinte. Podem aplicar-se também limites próprios a cada funcionalidade.',
        ];
    }

    /**
     * A secção «Inteligência artificial» como era ANTES de a versão que identifica o fornecedor entrar em vigor
     * (`PrivacyVersion::aiProviderAt`). Fica aqui, palavra por palavra, pela mesma razão que o texto do serviço
     * letivo: o texto novo nunca aparece com uma data antiga, e a data é um ato deliberado.
     *
     * @return list<string>
     */
    private static function aiSectionBeforeProvider(): array
    {
        return [
            'A IA do Lapispro sugere. O professor decide. Nenhuma classificação é atribuída, alterada ou decidida por um modelo, nenhuma estratégia é aplicada automaticamente, nenhuma decisão pedagógica é gravada por uma sugestão, e o que a IA devolve é sempre revisto por quem o pediu antes de ter qualquer efeito.',
            'Quando disponível, a IA é usada para apoiar seis coisas: responder a perguntas sobre a utilização da aplicação a partir dos artigos do Centro de Ajuda; interpretar em palavras a estatística de uma turma; interpretar os resultados de um período; organizar o percurso de um aluno numa síntese de acompanhamento; propor estratégias pedagógicas; e aperfeiçoar a redação de uma secção de relatório já composta.',
            'HÁ DUAS SITUAÇÕES DIFERENTES, e o Lapispro pode prometer coisas diferentes sobre cada uma. A primeira é o contexto que a aplicação monta sozinha a partir dos seus dados. A segunda é o texto que o professor escreve à mão num campo destinado à IA. O que se segue distingue-as, porque o grau de garantia não é o mesmo.',
            'A) NO CONTEXTO QUE O LAPISPRO MONTA, informação pedagógica pode ser enviada ao fornecedor de IA. Conforme a funcionalidade, isso pode incluir resultados já calculados pelo Lapispro, classificações e outros resultados estruturados quando são o objeto da análise, os nomes dos domínios e critérios de avaliação, indicadores de evolução e de tendência, a autoavaliação registada por um aluno em forma estruturada, e informação estruturada sobre estratégias e intervenções. Sem esses dados, estas funcionalidades não teriam objeto.',
            'Nesse contexto NÃO SÃO INCLUÍDOS nomes reais de alunos, endereços de correio eletrónico, números de aluno e números de processo, contactos telefónicos, moradas, dados de encarregados de educação, nem identificadores internos da aplicação como ULID ou UUID. A identidade da escola e o nome do professor também não são incluídos quando não são necessários ao caso de uso — e não são necessários em nenhum deles.',
            'TAMBÉM NÃO É INCLUÍDO, NESTA VERSÃO, o texto livre que o professor escreve sobre um aluno: a descrição de um registo de acompanhamento, o objetivo e a descrição de uma intervenção, e observações equivalentes. É nesses campos que, na prática, pode aparecer informação sensível — saúde, acompanhamento clínico, necessidades específicas, contexto familiar ou social — e por isso a síntese de acompanhamento recebe em vez disso categorias, estados e contagens. É uma limitação deliberada da funcionalidade.',
            'COMO É PREPARADO ESSE CONTEXTO. Cada funcionalidade declara, campo a campo, o que envia: nada é incluído por ser o conteúdo de um registo, apenas por ter sido nomeado. Os nomes de alunos que o Lapispro conhece são substituídos por designações genéricas — «Aluno A», «Aluno B» — no momento em que cada valor entra, e essa correspondência não é estável entre pedidos. Sobre o texto já montado corre depois uma limpeza que retira endereços de correio eletrónico, telefones, códigos postais, endereços de internet, números escritos na forma «n.º 12», identificadores internos e séries longas de algarismos. Só então o pedido é feito.',
            'Isto é pseudonimização e minimização, não anonimização: o professor, que tem a pauta à frente, reconhece a que aluno corresponde cada linha; quem recebe os dados do lado do fornecedor não o consegue.',
            'B) NO TEXTO QUE O PROFESSOR ESCREVE À MÃO — a pergunta ao assistente, o objetivo de uma sugestão de estratégia, o corpo de uma secção de relatório — o Lapispro não pode garantir o mesmo, porque não controla o que lá é escrito. Nesses campos mostramos um aviso a pedir que não sejam introduzidos nomes, contactos nem outros dados pessoais dos alunos.',
            'Antes de enviar, o Lapispro procura nesse texto padrões objetivamente identificáveis — endereços de correio eletrónico, contactos telefónicos, códigos postais, números escritos na forma «n.º 12», identificadores internos e séries longas de algarismos. Quando encontra algum, o pedido não segue: é apresentada uma confirmação, o texto não é alterado, e continuar passa a ser uma escolha explícita de quem escreveu. Essa verificação é feita no seu navegador e não recorre a nenhum serviço externo.',
            'ESSA DETEÇÃO REDUZ O RISCO E NÃO O ELIMINA. Reconhece formatos, não pessoas. Um nome próprio escrito por extenso não tem um formato que o distinga de qualquer outra palavra, e por isso não é detetado — nem prometemos que seja. Nas páginas onde a aplicação já tem o nome do aluno à frente por outra razão, esse nome concreto é procurado também; fora dessas, e no Centro de Ajuda, não é procurado nome nenhum, porque ir buscar dados de alunos para verificar um texto seria pior do que o problema que resolve.',
            'O aperfeiçoamento da redação de um relatório tem, além do descrito acima, uma proteção própria e mais restritiva, porque aí a IA não precisa de saber número nenhum: o que sai é o texto de uma única secção, com os números e as datas dessa secção substituídos por marcadores, e sem os restantes dados do relatório. O que volta é comparado com o que saiu e é recusado se algum valor tiver sido alterado. Esta proteção é dessa funcionalidade e não descreve as restantes.',
            'O assistente do Centro de Ajuda não recebe dados pedagógicos de espécie alguma: o que sai é a pergunta escrita e os artigos de documentação relevantes.',
            'Não existem decisões automatizadas com efeitos jurídicos ou significativos sobre uma pessoa: nenhum resultado de um modelo produz por si só um efeito na avaliação de um aluno.',
            'O QUE O LAPISPRO GUARDA SOBRE UM PEDIDO DE IA: que houve um pedido, de que funcionalidade, que motor respondeu, quanto custou em tokens, quanto tempo demorou e como terminou. Não guarda o texto da pergunta nem o da resposta — não existe sequer coluna onde isso coubesse. Não há memória entre pedidos nem histórico de conversa, e nenhum resultado de IA é gravado automaticamente como decisão pedagógica.',
            ...(self::describesAiUsageRecords() ? self::aiUsageRecordsParagraphs() : []),
            'O que um fornecedor de IA faça com o conteúdo do seu lado — se o conserva, por quanto tempo, e para quê — depende do fornecedor e do contrato, e não é algo que possamos afirmar antes de existir um. Será descrito nesta página quando um for escolhido, antes de qualquer tratamento real.',
            'Os dados não são usados pelo Lapispro para treinar modelos.',
            'As funcionalidades de IA podem estar desativadas. Quando não existe um motor configurado, a aplicação funciona na mesma e as opções de IA não ficam disponíveis.',
            'Não está atualmente identificado um fornecedor de IA, e nesta data nenhum dado é enviado para um. Quando existir, será identificado nesta página como subcontratante antes de qualquer tratamento real, e a sua localização será indicada.',
        ];
    }

    /**
     * A secção «Inteligência artificial» da versão que identifica o fornecedor.
     *
     * SEM NÚMERO FIXO DE FUNCIONALIDADES. A versão anterior dizia «seis coisas» e ficou errada no dia em que
     * entrou a sétima. Esta descreve os TIPOS de apoio; uma funcionalidade nova que caiba num deles não obriga
     * a rever o texto, e uma que não caiba obriga — que é quando deve obrigar.
     *
     * TECNOLOGICAMENTE NEUTRA. A secção não nomeia o fornecedor nem o serviço: diz que existe um prestador
     * externo, em que qualidade atua, e remete para a lista de subcontratantes (`subprocessors()`), que é o único
     * sítio onde ele é identificado. Trocar de fornecedor muda a lista e não este texto.
     *
     * @return list<string>
     */
    private static function aiSectionWithProvider(): array
    {
        // A versão dos textos da IA (`describesAiTexts`) acerta cinco parágrafos com a ativação por funcionalidade e
        // acrescenta o da análise da estatística da turma;
        // sem a sua data, a secção fica palavra por palavra como estava.
        $texts = self::describesAiTexts();

        return [
            'A IA do Lapispro sugere. O professor decide. Nenhuma classificação é atribuída, alterada ou decidida por um modelo, nenhuma estratégia é aplicada automaticamente, nenhuma decisão pedagógica é gravada por uma sugestão, e o que a IA devolve é sempre revisto por quem o pediu antes de ter qualquer efeito.',
            ...($texts ? [
                'Quando disponível, a IA é usada, sempre a pedido do professor, para: responder a perguntas sobre a utilização da aplicação a partir dos artigos do Centro de Ajuda; interpretar em palavras resultados que o Lapispro já calculou, como a estatística de uma turma ou os resultados de um período; propor estratégias pedagógicas; e aperfeiçoar a redação de uma secção de relatório já composta. As funcionalidades concretas são as que a aplicação apresenta em cada momento, e o que cada uma devolve é apresentado como sugestão.',
                'Cada funcionalidade é ativada separadamente e pode não estar disponível. A inteligência artificial não é usada com dados do ensino superior nem de turmas de apoio, e não é usada na síntese de acompanhamento de um aluno nem para reescrever a descrição de uma ocorrência.',
            ] : [
                'Quando disponível, a IA é usada, sempre a pedido do professor, para: responder a perguntas sobre a utilização da aplicação a partir dos artigos do Centro de Ajuda; interpretar em palavras resultados que o Lapispro já calculou, como a estatística de uma turma, os resultados de um período ou o percurso de um aluno; propor estratégias pedagógicas; e aperfeiçoar a redação de textos que o professor está a escrever ou que a aplicação compôs, como uma secção de relatório ou a descrição de uma ocorrência. As funcionalidades concretas são as que a aplicação apresenta em cada momento, e o que cada uma devolve é apresentado como sugestão.',
            ]),
            'HÁ DUAS SITUAÇÕES DIFERENTES, e o Lapispro pode prometer coisas diferentes sobre cada uma. A primeira é o contexto que a aplicação monta sozinha a partir dos seus dados. A segunda é o texto que o professor escreve à mão num campo destinado à IA. O que se segue distingue-as, porque o grau de garantia não é o mesmo.',
            $texts
                ? 'A) NO CONTEXTO QUE O LAPISPRO MONTA, informação pedagógica pode ser enviada ao fornecedor de IA. Conforme a funcionalidade, isso pode incluir resultados já calculados pelo Lapispro, classificações e outros resultados estruturados quando são o objeto da análise, os domínios de avaliação — pelo nome, quando é uma designação curricular habitual, e como «Domínio 1», «Domínio 2» nos restantes casos —, indicadores de evolução e de tendência, a autoavaliação registada por um aluno em forma estruturada e a família genérica das estratégias já aplicadas, como «Apoio pedagógico». As medidas que revelam uma necessidade específica — por exemplo, as seletivas e adicionais, as de natureza psicológica ou psicopedagógica e as adaptações ao processo de avaliação — não são enviadas nem contadas, e o pedido não indica que existem. Sem esses dados, estas funcionalidades não teriam objeto.'
                : 'A) NO CONTEXTO QUE O LAPISPRO MONTA, informação pedagógica pode ser enviada ao fornecedor de IA. Conforme a funcionalidade, isso pode incluir resultados já calculados pelo Lapispro, classificações e outros resultados estruturados quando são o objeto da análise, os nomes dos domínios e critérios de avaliação, indicadores de evolução e de tendência, a autoavaliação registada por um aluno em forma estruturada, contagens de registos por tipo, e o tipo, o estado e outras características estruturadas das estratégias e intervenções, pela designação do catálogo. Sem esses dados, estas funcionalidades não teriam objeto.',
            // Só da análise da estatística da turma (`ClassAnalysisContext`): não descreve as outras funcionalidades.
            ...($texts ? [
                'Na análise da estatística da turma são enviados apenas valores agregados da turma, sem qualquer linha por aluno; quando uma contagem é pequena, o grupo a que pertence não é enviado ou segue apenas como «menos de 3».',
            ] : []),
            'Nesse contexto NÃO SÃO INCLUÍDOS nomes reais de alunos, endereços de correio eletrónico, números de aluno e números de processo, contactos telefónicos, moradas, dados de encarregados de educação, nem identificadores internos da aplicação como ULID ou UUID. A identidade da escola e o nome do professor também não são incluídos quando não são necessários ao caso de uso — e não são necessários em nenhum deles.',
            $texts
                ? 'TAMBÉM NÃO É INCLUÍDO NESSE CONTEXTO o texto livre que o professor escreveu sobre um aluno em registos já guardados: a descrição de um registo de acompanhamento, o título, o objetivo e a descrição de uma estratégia ou intervenção, e observações equivalentes. É nesses campos que, na prática, pode aparecer informação sensível — saúde, acompanhamento clínico, necessidades específicas, contexto familiar ou social — e por isso a sugestão de estratégias recebe em vez disso apenas a família genérica das estratégias já aplicadas. É uma limitação deliberada desta funcionalidade.'
                : 'TAMBÉM NÃO É INCLUÍDO NESSE CONTEXTO o texto livre que o professor escreveu sobre um aluno em registos já guardados: a descrição de um registo de acompanhamento, o título, o objetivo e a descrição de uma estratégia ou intervenção, e observações equivalentes. É nesses campos que, na prática, pode aparecer informação sensível — saúde, acompanhamento clínico, necessidades específicas, contexto familiar ou social — e por isso a síntese de acompanhamento e a sugestão de estratégias recebem em vez disso categorias, estados e contagens. É uma limitação deliberada destas funcionalidades.',
            'COMO É PREPARADO ESSE CONTEXTO. Cada funcionalidade declara, campo a campo, o que envia: nada é incluído por ser o conteúdo de um registo, apenas por ter sido nomeado. Os nomes de alunos que o Lapispro conhece são substituídos por designações genéricas — «Aluno A», «Aluno B» — no momento em que cada valor entra, e essa correspondência não é estável entre pedidos. Um nome próprio ou um apelido de um aluno que apareça sozinho noutro valor — por exemplo, no nome de um domínio — também é substituído, incluindo os curtos. Sobre o texto já montado corre depois uma limpeza que retira endereços de correio eletrónico, telefones, códigos postais, endereços de internet, números escritos na forma «n.º 12», identificadores internos e séries longas de algarismos. Só então o pedido é feito.',
            'Isto é pseudonimização e minimização, não anonimização: o professor, que tem a pauta à frente, reconhece a que aluno corresponde cada linha; quem recebe os dados do lado do fornecedor não o consegue.',
            $texts
                ? 'B) NO TEXTO QUE O PROFESSOR ESCREVE À MÃO — por exemplo, a pergunta ao assistente, o objetivo de uma sugestão de estratégia ou o corpo de uma secção de relatório — o Lapispro não pode garantir o mesmo, porque não controla o que lá é escrito. Nesses campos mostramos um aviso a pedir que não sejam introduzidos nomes, contactos nem outros dados pessoais dos alunos. Numa secção de relatório, os nomes que a aplicação conhece são substituídos antes do envio, como se descreve a seguir.'
                : 'B) NO TEXTO QUE O PROFESSOR ESCREVE À MÃO — por exemplo, a pergunta ao assistente, o objetivo de uma sugestão de estratégia, o corpo de uma secção de relatório ou o rascunho da descrição de uma ocorrência — o Lapispro não pode garantir o mesmo, porque não controla o que lá é escrito. Nesses campos mostramos um aviso a pedir que não sejam introduzidos nomes, contactos nem outros dados pessoais dos alunos.',
            'Antes de enviar, o Lapispro procura nesse texto padrões objetivamente identificáveis — endereços de correio eletrónico, contactos telefónicos, códigos postais, números escritos na forma «n.º 12», identificadores internos e séries longas de algarismos. Quando encontra algum, o pedido não segue: é apresentada uma confirmação, o texto não é alterado, e continuar passa a ser uma escolha explícita de quem escreveu. Essa verificação é feita no seu navegador e não recorre a nenhum serviço externo.',
            'Depois, já no servidor do Lapispro e antes de qualquer envio, esse texto passa por três proteções. Os nomes completos dos alunos que a aplicação conhece nesse contexto são substituídos por designações genéricas. Os nomes próprios e os apelidos desses alunos que apareçam sozinhos, incluindo os curtos, e os nomes próprios mais comuns que a aplicação não reconheça, são retirados ou, nas reescritas, substituídos por um marcador que volta ao seu lugar na sugestão. E o texto é confrontado com uma lista de termos que indicam informação de saúde ou de outra natureza sensível: quando encontra algum, o pedido não é enviado e é-lhe pedido que retire essa informação.',
            'ESSA DETEÇÃO REDUZ O RISCO E NÃO O ELIMINA. Reconhece formatos, não pessoas, e reconhece as palavras das suas listas, não as situações. Um nome próprio invulgar, uma alcunha ou uma referência indireta não tem um formato que o distinga de qualquer outra palavra, e por isso não é detetado — nem prometemos que seja. Do mesmo modo, informação sensível descrita por palavras que não constem da lista não é reconhecida. No Centro de Ajuda a aplicação não vai buscar dados de alunos para verificar o texto, porque isso seria pior do que o problema que resolve: aí aplicam-se apenas a lista de nomes próprios comuns e a de termos sensíveis.',
            $texts
                ? 'O aperfeiçoamento da redação de uma secção de relatório tem, além do descrito acima, uma proteção própria e mais restritiva, porque aí a IA não precisa de saber número nenhum: o que sai é apenas o texto da secção que está a ser reescrita, com os números, as datas e as horas desse texto substituídos por marcadores, e sem os restantes dados do relatório. O que volta é comparado com o que saiu e é recusado se algum valor tiver sido alterado. Esta proteção é desta funcionalidade e não descreve as restantes.'
                : 'O aperfeiçoamento da redação — de uma secção de relatório ou da descrição de uma ocorrência — tem, além do descrito acima, uma proteção própria e mais restritiva, porque aí a IA não precisa de saber número nenhum: o que sai é apenas o texto que está a ser reescrito, com os números, as datas e as horas desse texto substituídos por marcadores, e sem os restantes dados do relatório ou do registo. O que volta é comparado com o que saiu e é recusado se algum valor tiver sido alterado. No caso de uma ocorrência, o que é enviado é o rascunho que está a escrever, antes de ser guardado; as descrições de registos já guardados não são enviadas. Esta proteção é destas funcionalidades e não descreve as restantes.',
            'O assistente do Centro de Ajuda não recebe dados pedagógicos de espécie alguma: o que sai é a pergunta escrita e os artigos de documentação relevantes.',
            'Não existem decisões automatizadas com efeitos jurídicos ou significativos sobre uma pessoa: nenhum resultado de um modelo produz por si só um efeito na avaliação de um aluno.',
            'O QUE O LAPISPRO GUARDA SOBRE UM PEDIDO DE IA: que houve um pedido, de que funcionalidade, que motor respondeu, quanto custou em tokens, quanto tempo demorou e como terminou. Não guarda o texto da pergunta nem o da resposta — não existe sequer coluna onde isso coubesse. Não há memória entre pedidos nem histórico de conversa, e nenhum resultado de IA é gravado automaticamente como decisão pedagógica.',
            ...(self::describesAiUsageRecords() ? self::aiUsageRecordsParagraphs() : []),
            ...(self::describesTwoAiProviders() ? [
                'OS PRESTADORES. Os pedidos de IA são tratados por prestadores externos, na qualidade de subcontratantes, e cada pedido é enviado a um só deles. A sua identificação, o país onde estão constituídos e as condições em que tratam os dados constam da lista de subcontratantes, publicada em página própria, que é a lista em vigor.',
                'O que cada prestador faz com o conteúdo do seu lado é regulado pelas condições do respetivo serviço e pelo acordo de tratamento de dados que as integra. A lista de subcontratantes indica, para cada um, se o conteúdo é utilizado para outros fins e durante quanto tempo é conservado, incluindo os casos em que, por razões de segurança, pode ser conservado por mais tempo. Se um prestador ou essas condições mudarem de forma relevante, a lista é atualizada e a alteração é comunicada.',
            ] : [
                'O FORNECEDOR. Os pedidos de IA são tratados por um prestador externo, na qualidade de subcontratante. A sua identificação, o país onde está constituído e as condições em que trata os dados constam da lista de subcontratantes, publicada em página própria, que é a lista em vigor.',
                'O que esse prestador faz com o conteúdo do seu lado é regulado pelas condições do serviço e pelo acordo de tratamento de dados que as integra, e não por nós. A lista de subcontratantes indica, para o prestador em utilização, se o conteúdo é utilizado para outros fins e durante quanto tempo é conservado, tal como constam dessas condições. Se o prestador ou essas condições mudarem de forma relevante, a lista é atualizada e a alteração é comunicada.',
            ]),
            'Os dados não são usados pelo Lapispro para treinar modelos.',
            'As funcionalidades de IA podem estar desativadas. Quando não existe um motor configurado, a aplicação funciona na mesma e as opções de IA não ficam disponíveis.',
        ];
    }
}
