<?php

namespace App\Support\Legal;

/**
 * Os textos legais do Ensino Superior, num só sítio. Publicam-se de duas formas (PrivacyVersion):
 *
 * - nas CONDIÇÕES ESPECÍFICAS DO ENSINO SUPERIOR (`/condicoes-ensino-superior`), que se aplicam a quem as
 *   aceitar expressamente, a partir de `lapis.legal.higher_education_conditions_published_on`;
 * - nos Termos, na Política e no Acordo para todos, a partir de
 *   `lapis.legal.higher_education_effective_from`, com o anúncio habitual.
 *
 * Cada frase descreve o que o código faz (auditoria em `docs/legal.md`). Mudar o texto obriga a mudar a
 * versão das condições em `config/higher_education_conditions.php`.
 */
class HigherEducationLegalTexts
{
    /**
     * Política de Privacidade: secção «Estudantes do ensino superior», a seguir a «Dados de menores».
     *
     * @return list<string>
     */
    public function privacySection(): array
    {
        return [
            'Um docente do ensino superior pode usar o Lapispro para registar a avaliação das unidades curriculares que leciona. Os estudantes não criam conta nem acedem à aplicação: os seus dados são introduzidos e geridos através da conta do docente. A maioria é maior de idade, mas alguns podem não o ser; o Lapispro aplica a todos as mesmas medidas de proteção que aplica aos alunos do ensino básico e secundário. Também aqui o tratamento não assenta em consentimento dado ao Lapispro.',
            'Na área do ensino superior são registados: o nome e, quando indicado, o número de estudante, guardados cifrados; a inscrição em cada unidade curricular, incluindo as inscrições anuladas por engano, que ficam guardadas e podem ser repostas; as classificações das componentes de avaliação e, se o docente corrigir uma prova numa grelha, as pontuações de cada questão; as faltas a provas; os acréscimos atribuídos e a respetiva justificação; as épocas e as classificações de exame, incluindo as tentativas anuladas; e o histórico das alterações e das retificações, com o autor, a data, o valor anterior e, quando é registado, o motivo. As justificações, os motivos e os valores anteriores das retificações são guardados cifrados. Esta área não pede o endereço de correio eletrónico, a data de nascimento nem a fotografia do estudante.',
            'Quanto a quem responde por estes dados, aplica-se o mesmo que aos restantes: na regra, o responsável pelo tratamento é a instituição de ensino superior, e o docente atua sob a sua autoridade; pode ser o próprio docente, quando trabalha por conta própria. Cabe ao responsável pelo tratamento assegurar o fundamento do tratamento e a informação aos estudantes, para o que pode usar o texto-modelo disponível no Centro de Ajuda. Os pedidos dos estudantes dirigem-se ao responsável pelo tratamento; o Lapispro presta a assistência descrita no Acordo de Tratamento de Dados.',
            'As pautas e os ficheiros gerados são documentos de trabalho do docente e não substituem os registos oficiais da instituição. Os dados do ensino superior não são usados em funcionalidades de inteligência artificial.',
        ];
    }

    /**
     * Política de Privacidade: parágrafos em «Durante quanto tempo».
     *
     * @return list<string>
     */
    public function privacyRetention(): array
    {
        return [
            'Ensino superior: se deixar de ter acesso a esta área — por exemplo, no fim da fase experimental, prevista para 31 de agosto de 2027 —, os dados que lá registou não são eliminados por esse facto. Continuam guardados na sua conta, com as mesmas medidas de proteção, e continuam incluídos na exportação dos seus dados, com uma folha de cálculo por unidade curricular. Não existe hoje eliminação automática por antiguidade; quando existir, o prazo será indicado antes de ser aplicado. No encerramento da conta, decorrido o período de recuperação de '.(int) config('retention.personal_account_closure_days').' dias, são eliminados o nome e o número dos estudantes da sua organização pessoal, o texto das justificações e dos motivos e os valores anteriores das retificações; as classificações e o histórico podem manter-se sem essa identificação.',
            'Antes do fim da fase experimental revemos estas regras, para separar o seu trabalho pedagógico (estrutura das unidades curriculares, grelhas, critérios), que se mantém enquanto tiver conta, dos dados pessoais dos estudantes, que passarão a ter um prazo próprio, sempre com aviso prévio e possibilidade de exportação.',
        ];
    }

    /**
     * Acordo: titulares e categorias de dados.
     *
     * @return list<string>
     */
    public function processingCategories(): array
    {
        return [
            'Objeto e finalidade do tratamento no ensino superior: registar, organizar, calcular, consultar e exportar a avaliação das unidades curriculares, exclusivamente para prestar o serviço, por conta do responsável pelo tratamento.',
            'Titulares dos dados no ensino superior: os estudantes cujos dados sejam registados através da conta.',
            'Categorias de dados no ensino superior: nome e, quando indicado, número de estudante; inscrições em unidades curriculares, incluindo as anuladas; componentes de avaliação e classificações e, se o docente corrigir uma prova numa grelha, as pontuações de cada questão; faltas a provas; acréscimos e respetiva justificação; épocas, tentativas e classificações de exame; e histórico das alterações e das retificações, com autor, data, valor anterior e, quando é registado, o motivo. As justificações e os motivos são texto escrito pelo docente; basta indicar o necessário (por exemplo, que uma falta está justificada), sem motivos de saúde ou outra informação de categoria especial.',
        ];
    }

    /**
     * Acordo: apoio ao responsável pelo tratamento, devolução e eliminação.
     *
     * @return list<string>
     */
    public function processingSupport(): array
    {
        return [
            'No ensino superior, pode corrigir diretamente na aplicação o nome e o número de um estudante e os dados de uma unidade curricular, e anular e repor inscrições e tentativas de exame registadas por engano, ficando registado o que foi alterado.',
            'A eliminação da identificação de um estudante faz-se com a nossa assistência, a pedido do titular da conta: o nome é substituído por uma designação neutra com um pseudónimo, e são eliminados o número, o texto das justificações e dos motivos e os valores anteriores das retificações. As classificações e o histórico mantêm-se associados a esse pseudónimo — continuam a ser dados pessoais, porque quem conhece a unidade curricular pode reconhecer o estudante. Se o responsável pelo tratamento precisar da eliminação total, contacte-nos e tratamos o pedido com a assistência descrita neste acordo.',
            'Quando o acesso à área tiver terminado, as correções que já não possa fazer por si fazem-se também com a nossa assistência. Os ficheiros já descarregados mantêm os dados anteriores, e as cópias de segurança mantêm-nos até serem substituídas pela rotação; se uma cópia de segurança vier a ser utilizada, reaplicamos, por procedimento nosso, as eliminações feitas entretanto antes de os dados voltarem a estar disponíveis.',
            'Devolução e eliminação no ensino superior: pode exportar os dados a partir da aplicação a qualquer momento. Quando encerra a conta, decorrido o período de recuperação de '.(int) config('retention.personal_account_closure_days').' dias, o nome e o número dos estudantes da sua organização pessoal, o texto das justificações e dos motivos e os valores anteriores das retificações são eliminados por uma rotina automática.',
        ];
    }

    /**
     * Termos: secção «Ensino superior em fase experimental».
     *
     * @return list<string>
     */
    public function termsSection(): array
    {
        return [
            'A área do ensino superior é disponibilizada a título experimental. A adesão é voluntária: ativa-se com a aceitação das condições apresentadas no momento da ativação, e pode deixar de a usar quando quiser. Por ser experimental, pode mudar, ter falhas ou deixar de estar disponível; confirme sempre os resultados antes de os usar — a pauta oficial é a da sua instituição.',
            'Durante a fase experimental, prevista até 31 de agosto de 2027 e que pode ser prolongada, a área é gratuita. Não há cobrança automática no seu fim nem em qualquer outro momento. A continuidade depois desse termo depende de uma subscrição que a inclua, se estiver disponível, nas condições comerciais então em vigor; comunicamo-las com pelo menos 30 dias de antecedência, e só se aplicam a quem as aceitar expressamente. Esta gratuitidade não constitui compromisso quanto a condições futuras.',
            'O fim da fase experimental, ou do seu acesso a esta área, não elimina os dados registados: continuam guardados na sua conta e incluídos na exportação dos seus dados, com uma folha de cálculo por unidade curricular, nos termos da Política de Privacidade.',
        ];
    }

    final public function available(): bool
    {
        return $this->privacySection() !== [] || $this->privacyRetention() !== []
            || $this->processingCategories() !== [] || $this->processingSupport() !== []
            || $this->termsSection() !== [];
    }
}
