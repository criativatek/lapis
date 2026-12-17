<?php

namespace App\Support\Accompaniment;

/**
 * A TABELA DE LEITURA (E13, D6 e D7): o que cada relação com um aluno lê, por
 * tipo de informação. É a declaração explícita contra a qual se escrevem os
 * testes (um por tipo, permitido e negado) — não é o mecanismo, que são as
 * políticas e os leitores; é o que as revisões leem para saber o que se prometeu.
 *
 * Acompanhar um aluno NÃO abre o que os professores da turma escreveram sobre
 * ele. Quem acompanha lê a identificação necessária, as turmas, as medidas
 * ativas e as adaptações à avaliação, e o que ele próprio regista. O resto — e
 * é muito — só o lê quem leciona a turma, pelos caminhos de sempre.
 *
 * A «razão» de cada linha é o que um revisor precisa de ler quando discordar.
 */
final class StudentReadingTable
{
    public const IDENTIFICATION = 'identification';

    public const CLASSES = 'classes';

    public const ACTIVE_MEASURES = 'active_measures';

    public const MEASURE_DETAIL = 'measure_detail';

    public const OWN_ACCOMPANIMENT = 'own_accompaniment';

    public const OTHER_ASSIGNMENTS = 'other_assignments';

    public const SHARED_NOTES = 'shared_notes';

    public const PREVIOUS_ACCOMPANIMENTS = 'previous_accompaniments';

    public const OTHERS_PURPOSE = 'others_purpose';

    public const CLASSIFICATIONS = 'classifications';

    public const RESULTS = 'results';

    public const GRIDS = 'grids';

    public const COMMENTS = 'comments';

    public const REPORTS = 'reports';

    public const RECORDS = 'records';

    public const CHARACTERISATION = 'characterisation';

    public const NOTEBOOK = 'notebook';

    public const REMINDERS = 'reminders';

    public const PHOTO = 'photo';

    // Apoios e diário de intervenção (incremento D; D6, D7, D8).
    public const SUPPORTS_PLANNED = 'supports_planned';

    public const SUPPORT_OWN_SESSIONS = 'support_own_sessions';

    public const SUPPORT_STUDENT_SLICE = 'support_student_slice';

    public const SUPPORT_SHARED_NOTES = 'support_shared_notes';

    public const SUPPORT_UNSHARED_AND_OTHERS = 'support_unshared_and_others';

    // Objetivos individuais (EE10, EE11; D6, D7, D8) — StudentGoalReader.
    public const GOALS_ACTIVE = 'goals_active';

    public const GOALS_SHARED = 'goals_shared';

    public const GOALS_PRIVATE_DETAIL = 'goals_private_detail';

    public const GOALS_HISTORY = 'goals_history';

    public const GOALS_HISTORY_DETAIL = 'goals_history_detail';

    // Continuidade pedagógica (EE19; §10.19) — AccompanimentContinuity. Não abre nada de novo:
    // junta, para quem acompanha HOJE o aluno, o que as linhas acima já lhe deixam ler.
    public const CONTINUITY_PREVIOUS_GOALS = 'continuity_previous_goals';

    public const CONTINUITY_MEASURES_TO_REVIEW = 'continuity_measures_to_review';

    public const CONTINUITY_USEFUL_STRATEGIES = 'continuity_useful_strategies';

    public const CONTINUITY_TRANSITION_SYNTHESIS = 'continuity_transition_synthesis';

    public const CONTINUITY_NEVER_TRANSFERRED = 'continuity_never_transferred';

    public const CONTINUITY_GOALS_TO_REVIEW = 'continuity_goals_to_review';

    public const CONTINUITY_SUPPORT_HANDOVER = 'continuity_support_handover';

    // Diário com etiquetas (contributo 1, decisão 4) — SupportDiaryPresenter, SupportStudentSlice,
    // DiaryTagLibrary.
    public const DIARY_SESSION_TAGS = 'diary_session_tags';

    public const DIARY_APPRAISAL = 'diary_appraisal';

    public const DIARY_WORKED_GOALS = 'diary_worked_goals';

    public const DIARY_PERSONAL_TAGS = 'diary_personal_tags';

    public const DIARY_SYSTEM_TAGS = 'diary_system_tags';

    // Banco de recursos e estratégias (EE17; §10.24) — PedagogicalResourceLibrary,
    // PedagogicalResourceLinks. Um recurso não é sobre um aluno; estas linhas dizem o que se lê de
    // um recurso POR CAUSA de uma referência num objetivo ou numa sessão do aluno.
    public const RESOURCES_PRIVATE = 'resources_private';

    public const RESOURCES_GOAL_REFERENCES = 'resources_goal_references';

    public const RESOURCES_SESSION_REFERENCES = 'resources_session_references';

    // Medidas ancoradas no aluno, num acompanhamento (incremento F; D6, D7, D8).
    public const ANCHORED_MEASURES = 'anchored_measures';

    public const ANCHORED_MEASURE_DETAIL = 'anchored_measure_detail';

    public const ANCHORED_MEASURE_HISTORY = 'anchored_measure_history';

    public const ANCHORED_MEASURE_WRITE = 'anchored_measure_write';

    // Adaptações curriculares e ligação a objetivos (EE06; §10.14, §10.15) —
    // CurricularAdaptationContent, MeasureGoalLinks.
    public const CURRICULAR_ADAPTATION = 'curricular_adaptation';

    public const CURRICULAR_ADAPTATION_OF_CLASS = 'curricular_adaptation_of_class';

    public const MEASURE_GOALS = 'measure_goals';

    // Ficha individual e horário do aluno (contributo 1, decisão 5) — StudentWeekSchedule.
    public const CLASS_TIMETABLE = 'class_timetable';

    // Perfil pedagógico e atividades externas (contributo 1, decisão 5; §10.20) —
    // PedagogicalProfileReader, StudentWeekSchedule.
    public const PEDAGOGICAL_PROFILE = 'pedagogical_profile';

    public const EXTERNAL_ACTIVITIES = 'external_activities';

    // Caderneta pedagógica do aluno (§10.22) — StudentNotebookReader. O âmbito é a escolha do
    // autor, registo a registo; a relação de quem lê avalia-se no momento da leitura.
    public const STUDENT_NOTEBOOK_OWN = 'student_notebook_own';

    public const STUDENT_NOTEBOOK_ACCOMPANIMENT = 'student_notebook_accompaniment';

    public const STUDENT_NOTEBOOK_STUDENT_TEACHERS = 'student_notebook_student_teachers';

    public const STUDENT_NOTEBOOK_PRIVATE_OF_OTHERS = 'student_notebook_private_of_others';

    // Pedidos de colaboração (E14) — CollaborationRequestAccess, CollaborationRequestReader. Não
    // são uma leitura da relação com o aluno: lê-os quem é PARTE do pedido, e só isso.
    public const COLLABORATION_REQUESTS = 'collaboration_requests';

    public const COLLABORATION_NO_NEW_ACCESS = 'collaboration_no_new_access';

    /**
     * @var array<string, array{accompanying: bool, class_teacher: bool, reason: string}>
     */
    public const TABLE = [
        self::IDENTIFICATION => ['accompanying' => true, 'class_teacher' => true, 'reason' => 'Identificação necessária, como foi escolhida (pseudónimo, iniciais ou nome).'],
        self::CLASSES => ['accompanying' => true, 'class_teacher' => true, 'reason' => 'Turmas do aluno na organização: rótulo, ano, disciplina e nomes dos professores.'],
        self::ACTIVE_MEASURES => ['accompanying' => true, 'class_teacher' => true, 'reason' => 'Medidas e adaptações à avaliação ATIVAS: designação, nível, estado e datas — a razão de ser do acompanhamento.'],
        self::MEASURE_DETAIL => ['accompanying' => false, 'class_teacher' => true, 'reason' => 'Motivo e objetivo da medida: só quem leciona essa turma.'],
        self::OWN_ACCOMPANIMENT => ['accompanying' => true, 'class_teacher' => false, 'reason' => 'O que o próprio escreveu: finalidade e o que fazer na aula.'],
        self::OTHER_ASSIGNMENTS => ['accompanying' => true, 'class_teacher' => true, 'reason' => 'Quem acompanha, com que responsabilidade e desde quando.'],
        self::SHARED_NOTES => ['accompanying' => true, 'class_teacher' => true, 'reason' => '«O que fazer na aula com este aluno»: as indicações pedagógicas que quem acompanha escreveu para os professores da turma.'],
        self::PREVIOUS_ACCOMPANIMENTS => ['accompanying' => true, 'class_teacher' => true, 'reason' => 'Acompanhamentos já terminados (decisão de 2026-12-09): quem, com que responsabilidade, de quando a quando, a informação partilhada e as observações e próximos passos partilhados item a item enquanto vigorava. Nunca a finalidade, o diário nem o que não foi partilhado; consultar a história não dá o direito de agir.'],
        self::OTHERS_PURPOSE => ['accompanying' => false, 'class_teacher' => false, 'reason' => 'A finalidade escrita por outro profissional nunca se lê.'],
        self::CLASSIFICATIONS => ['accompanying' => false, 'class_teacher' => true, 'reason' => 'Classificações são da turma.'],
        self::RESULTS => ['accompanying' => false, 'class_teacher' => true, 'reason' => 'Resultados e pauta são da turma.'],
        self::GRIDS => ['accompanying' => false, 'class_teacher' => true, 'reason' => 'Grelhas de correção são da turma.'],
        self::COMMENTS => ['accompanying' => false, 'class_teacher' => true, 'reason' => 'Comentários por elemento são privados de quem os escreveu.'],
        self::REPORTS => ['accompanying' => false, 'class_teacher' => true, 'reason' => 'Relatórios são da turma.'],
        self::RECORDS => ['accompanying' => false, 'class_teacher' => true, 'reason' => 'Registos pedagógicos são da turma.'],
        self::CHARACTERISATION => ['accompanying' => false, 'class_teacher' => true, 'reason' => 'A caracterização escrita pelos professores da turma não se abre.'],
        self::NOTEBOOK => ['accompanying' => false, 'class_teacher' => false, 'reason' => 'O caderno da turma é privado do autor.'],
        self::REMINDERS => ['accompanying' => false, 'class_teacher' => false, 'reason' => 'Lembretes são privados do autor.'],
        self::PHOTO => ['accompanying' => false, 'class_teacher' => true, 'reason' => 'A fotografia não faz parte da identificação necessária.'],
        self::SUPPORTS_PLANNED => ['accompanying' => true, 'class_teacher' => true, 'reason' => 'Que o aluno tem um apoio, quando (dia e hora), em que modalidade e com que profissional: o que serve para organizar o trabalho.'],
        self::SUPPORT_OWN_SESSIONS => ['accompanying' => true, 'class_teacher' => false, 'reason' => 'O diário que o próprio escreveu: sumário, próximos passos, presenças e observações de todos os seus participantes.'],
        self::SUPPORT_STUDENT_SLICE => ['accompanying' => true, 'class_teacher' => false, 'reason' => 'Quem acompanha hoje o aluno lê, das sessões de OUTROS autores, só a fatia dele: data, modalidade, estado, a presença e a observação sobre ele — também a história de quem já saiu da organização.'],
        self::SUPPORT_SHARED_NOTES => ['accompanying' => true, 'class_teacher' => true, 'reason' => 'As observações individuais e os próximos passos que o autor MARCOU «partilhar com os professores da turma» — por registo, desligado por omissão.'],
        self::ANCHORED_MEASURES => ['accompanying' => true, 'class_teacher' => true, 'reason' => 'Medidas ancoradas no aluno, vivas e ativas, que se aplicam à turma (sem disciplinas indicadas, com a disciplina da turma, ou com quem lê nomeado responsável): primeiro as adaptações necessárias em aula, depois designação, nível, estado, datas, estratégia, contexto, disciplinas, responsáveis e adaptações à avaliação — o que serve para as implementar e para avaliar (D7). Só leitura na turma; observadores incluídos.'],
        self::ANCHORED_MEASURE_DETAIL => ['accompanying' => true, 'class_teacher' => false, 'reason' => 'Motivo, descrição, objetivo, frequência, indicador e as revisões (notas, implementação, adequação, decisões) de uma medida ancorada no aluno: só quem o acompanha hoje (o autor incluído, enquanto acompanha).'],
        self::ANCHORED_MEASURE_HISTORY => ['accompanying' => true, 'class_teacher' => false, 'reason' => 'As medidas de acompanhamentos já terminados ficam como história, com a autoria original: lê-as quem acompanha hoje o aluno (D8), e só um «Continuar esta medida» expresso as volta a aplicar.'],
        self::ANCHORED_MEASURE_WRITE => ['accompanying' => true, 'class_teacher' => false, 'reason' => 'Criar, editar, rever, mudar o estado ou eliminar uma medida ancorada no aluno: só quem o acompanha hoje, nas medidas vivas. Os professores das turmas mantêm as suas medidas da turma como sempre.'],
        self::CURRICULAR_ADAPTATION => ['accompanying' => true, 'class_teacher' => true, 'reason' => 'O bloco «Adaptação curricular» de uma medida ligada ao aluno — o que se adapta, o que se espera, estratégias e recursos, como se avalia: lê-o quem o acompanha hoje e, nas medidas que se aplicam à turma (ANCHORED_MEASURES), quem a leciona — é o que lhe serve para a implementar (D7). Nunca o motivo, a descrição, o objetivo escrito na medida nem as revisões, que continuam em ANCHORED_MEASURE_DETAIL. Fora do Mapa de Medidas, da Pauta, do pacote de reunião, da pesquisa e da IA.'],
        self::CURRICULAR_ADAPTATION_OF_CLASS => ['accompanying' => false, 'class_teacher' => true, 'reason' => 'O mesmo bloco numa medida DA TURMA: como o resto do pormenor dessa medida (MEASURE_DETAIL), só o lê quem leciona a turma. Quem acompanha o aluno sem a lecionar lê a designação.'],
        self::MEASURE_GOALS => ['accompanying' => true, 'class_teacher' => true, 'reason' => 'Os objetivos que uma medida serve. A ligação não abre nenhum objetivo: quem acompanha hoje o aluno lê os que já lia (GOALS_ACTIVE, GOALS_HISTORY); quem leciona a turma lê só os ativos partilhados com ela (GOALS_SHARED). O que não se pode ler não se mostra nem se conta.'],
        self::SUPPORT_UNSHARED_AND_OTHERS => ['accompanying' => false, 'class_teacher' => false, 'reason' => 'Sumário, próximos passos não partilhados e notas sobre outros alunos de um autor que não o próprio: nunca.'],
        self::GOALS_ACTIVE => ['accompanying' => true, 'class_teacher' => false, 'reason' => 'Os objetivos do aluno com a âncora em vigor, por inteiro, de qualquer autor: um só registo, lido e escrito por quem o acompanha hoje — nunca copiado.'],
        self::GOALS_SHARED => ['accompanying' => true, 'class_teacher' => true, 'reason' => 'Os objetivos ativos MARCADOS «partilhar com os professores da turma» (por objetivo, desligado por omissão): descrição, área, prazo, estado e estratégias — no bloco «Acompanhamento» da «Evolução do aluno».'],
        self::GOALS_PRIVATE_DETAIL => ['accompanying' => true, 'class_teacher' => false, 'reason' => 'Situação inicial, resultado pretendido, critérios, indicador, observações (valores, níveis e notas) e revisões (decisões e fundamentos): nunca saem com a partilha.'],
        self::GOALS_HISTORY => ['accompanying' => true, 'class_teacher' => false, 'reason' => 'Um objetivo cuja âncora terminou é história: quem acompanha hoje o aluno lê a existência, a área, o período, o estado, o autor e o que foi partilhado — como a história dos acompanhamentos.'],
        self::GOALS_HISTORY_DETAIL => ['accompanying' => false, 'class_teacher' => false, 'reason' => 'O conteúdo não partilhado de um objetivo que é história lê-o só quem o escreveu; nunca se escreve.'],
        self::CONTINUITY_PREVIOUS_GOALS => ['accompanying' => true, 'class_teacher' => false, 'reason' => 'Continuidade: os objetivos de acompanhamentos terminados, pelas regras GOALS_HISTORY e GOALS_HISTORY_DETAIL — de outro autor, a existência, a área, o período, o estado, o autor e o partilhado; do próprio, também o texto e a última observação. «Continuar» copia só o que quem continua pode ler, para um objetivo NOVO; o original não muda.'],
        self::CONTINUITY_MEASURES_TO_REVIEW => ['accompanying' => true, 'class_teacher' => false, 'reason' => 'Continuidade: as medidas ancoradas no aluno em acompanhamentos terminados, com a última revisão (ANCHORED_MEASURE_HISTORY). Uma medida ainda aberta, sem decisão depois do fim da sua âncora, está «por rever na transição»: decide-se (manter, ajustar, terminar) por um gesto expresso de quem acompanha hoje — nada se renova sozinho.'],
        self::CONTINUITY_USEFUL_STRATEGIES => ['accompanying' => true, 'class_teacher' => false, 'reason' => 'Continuidade: as estratégias das medidas anteriores cuja última revisão diz «continua adequada» ou «adequada em parte» (esta com o rótulo e as limitações escritas nessa revisão, depois das adequadas) e dos objetivos anteriores alcançados ou parcialmente alcançados — só texto que as linhas acima já deixam ler.'],
        self::CONTINUITY_TRANSITION_SYNTHESIS => ['accompanying' => true, 'class_teacher' => false, 'reason' => 'Continuidade: a última síntese de avaliação FINALIZADA do aluno que quem acompanha hoje pode abrir (ReportPolicy). Um rascunho de outro autor cuja âncora terminou não se transfere.'],
        self::CONTINUITY_NEVER_TRANSFERRED => ['accompanying' => false, 'class_teacher' => false, 'reason' => 'Numa transição ou reatribuição nunca passam para quem chega: lembretes pessoais, etiquetas pessoais, rascunhos de sínteses de outro autor cuja âncora terminou, o sumário das sessões e os próximos passos não partilhados, as notas sobre outros alunos, a finalidade escrita pelo profissional anterior. A fatia do aluno nas sessões (SUPPORT_STUDENT_SLICE) é história, não transferência.'],
        self::CONTINUITY_GOALS_TO_REVIEW => ['accompanying' => true, 'class_teacher' => false, 'reason' => 'Continuidade: um objetivo «Em curso» cuja âncora terminou e que ninguém continuou fica «Por rever» (GoalTransition) — derivado, nunca um estado guardado: terminar um acompanhamento não conclui nem dá por alcançado nenhum objetivo. Quem acompanha hoje o aluno vê a marca e o número, pelas regras GOALS_HISTORY; continuar o objetivo tira-lhe a marca. O responsável que termina uma atribuição lê só que os objetivos em curso ficam por rever, sem número.'],
        self::CONTINUITY_SUPPORT_HANDOVER => ['accompanying' => true, 'class_teacher' => false, 'reason' => 'Continuidade: numa reatribuição, o responsável vê os apoios do aluno com o profissional que sai — modalidade, dia e horas, como SUPPORTS_PLANNED; nunca a designação, o local, os outros alunos nem o diário — e escolhe os que passam. O novo profissional lê o aluno «por agendar» com a modalidade e a data (SupportHandover) e agenda-o no seu horário; nada do horário de quem saía se copia, e a participação antiga fica como história.'],
        self::DIARY_SESSION_TAGS => ['accompanying' => false, 'class_teacher' => false, 'reason' => 'As etiquetas de uma sessão são do autor, como o sumário: dizem o que se trabalhou com o grupo, não sobre um aluno — quem acompanha lê a fatia do aluno, não o registo da sessão.'],
        self::DIARY_APPRAISAL => ['accompanying' => true, 'class_teacher' => false, 'reason' => 'A apreciação da sessão sobre UM aluno é da fatia dele: lê-a quem o acompanha hoje (de qualquer autor). Não se partilha com os professores da turma — nem por omissão, nem com a observação partilhada.'],
        self::DIARY_WORKED_GOALS => ['accompanying' => true, 'class_teacher' => false, 'reason' => 'Os objetivos de UM aluno trabalhados numa sessão são da fatia dele: quem o acompanha hoje lê-os (a descrição segundo as regras GOALS_*). Os professores da turma leem só os objetivos partilhados, nunca as sessões em que foram trabalhados.'],
        self::DIARY_PERSONAL_TAGS => ['accompanying' => false, 'class_teacher' => false, 'reason' => 'As etiquetas pessoais são do seu dono — nem o responsável da organização nem os colegas as leem (404).'],
        self::DIARY_SYSTEM_TAGS => ['accompanying' => true, 'class_teacher' => true, 'reason' => 'As etiquetas do sistema são vocabulário global e só de leitura — não dizem nada sobre nenhum aluno; cada pessoa as pode marcar como favoritas ou esconder.'],
        self::CLASS_TIMETABLE => ['accompanying' => true, 'class_teacher' => true, 'reason' => 'Os tempos de aula (horário curricular) das turmas do aluno: lê-os quem leciona a turma (observadores incluídos) e quem acompanha HOJE o aluno (decisão de 2026-12-10). Quem acompanha lê só as turmas em que o aluno está inscrito hoje e só os tempos — dia da semana, horas, disciplina e rótulo da turma —, no horário do aluno. Nunca o conteúdo das aulas, os sumários, as presenças, ligações à turma nem nada mais da turma (que continua a responder-lhe como a qualquer não professor). Quem já acompanhou não lê.'],
        self::PEDAGOGICAL_PROFILE => ['accompanying' => true, 'class_teacher' => true, 'reason' => 'O perfil pedagógico do aluno na organização — interesses e potencialidades, com quem mudou cada parte e quando: lê-o e escreve-o quem tem HOJE uma relação com o aluno (leciona uma turma em que está inscrito hoje, sem ser como observador, ou acompanha-o hoje). Os observadores, quem já acompanhou e o responsável que não leciona não o leem. A caracterização de cada turma continua à parte, pela regra CHARACTERISATION. Nunca dados de saúde.'],
        self::EXTERNAL_ACTIVITIES => ['accompanying' => true, 'class_teacher' => true, 'reason' => 'As atividades extraescolares pedagogicamente relevantes do perfil (rótulo, dia, horas e nota curta): a mesma regra do perfil. Com dia e horas entram no horário do aluno como «Atividade externa» e nos avisos de sobreposição. Só o tipo «extraescolar»: terapias e intervenções técnicas não se registam.'],
        self::STUDENT_NOTEBOOK_OWN => ['accompanying' => true, 'class_teacher' => true, 'reason' => 'Os registos da caderneta pedagógica que o próprio escreveu: lê-os sempre, também depois de deixar de lecionar ou de acompanhar o aluno — e então só estreita a partilha ou elimina; escrever um registo novo exige uma relação de hoje (leciona uma turma atual do aluno sem ser observador, ou acompanha-o hoje).'],
        self::STUDENT_NOTEBOOK_ACCOMPANIMENT => ['accompanying' => true, 'class_teacher' => false, 'reason' => 'Um registo da caderneta partilhado com a «Equipa de acompanhamento»: lê-o quem acompanha HOJE o aluno (de qualquer autor). Os professores da turma que não o acompanham, quem já o acompanhou e o responsável que não acompanha não o leem.'],
        self::STUDENT_NOTEBOOK_STUDENT_TEACHERS => ['accompanying' => true, 'class_teacher' => true, 'reason' => 'Um registo da caderneta partilhado com os «Professores do aluno»: lê-o quem tem HOJE uma relação com o aluno — leciona uma turma em que está inscrito hoje (sem ser observador) ou acompanha-o hoje. Nunca todos os professores da escola; quem deixa de lecionar o aluno deixa de o ler no pedido seguinte.'],
        self::STUDENT_NOTEBOOK_PRIVATE_OF_OTHERS => ['accompanying' => false, 'class_teacher' => false, 'reason' => 'Um registo da caderneta marcado «Só eu» é do autor: ninguém mais o lê — nem quem acompanha, nem os professores da turma, nem o responsável da organização. Ninguém edita nem elimina o registo de outra pessoa.'],
        self::COLLABORATION_REQUESTS => ['accompanying' => false, 'class_teacher' => false, 'reason' => 'Um pedido de colaboração lê-o quem é PARTE dele — quem o fez, o membro nomeado, quem detém hoje a responsabilidade pedida enquanto está por assumir, e quem o assumiu —: o conteúdo do pedido (tipo, finalidade, observações, estratégias já tentadas, prazo), os eventos com as notas, a identificação do aluno e o rótulo do contexto. Lecionar a turma ou acompanhar o aluno sem ser parte do pedido não dá a sua leitura (404), e o responsável da organização também não o lê.'],
        self::COLLABORATION_NO_NEW_ACCESS => ['accompanying' => false, 'class_teacher' => false, 'reason' => 'Receber um pedido de colaboração não abre nada do aluno além da identificação e do rótulo do contexto: as medidas, os resultados, os registos, o diário, a ficha e o horário continuam a decidir-se em StudentAccess. A medida de onde o pedido partiu só a vê quem o fez. Deixar de lecionar a turma, terminar o acompanhamento ou sair da organização corta as ações novas no pedido seguinte; a história e a autoria ficam.'],
        self::RESOURCES_PRIVATE => ['accompanying' => false, 'class_teacher' => false, 'reason' => 'Um recurso do banco de recursos e estratégias é privado do seu dono: nem o responsável da organização nem os colegas o leem na biblioteca (404), salvo se o dono o partilhou com a escola — e então só leitura, com o nome do autor. Nada privado se partilha sozinho.'],
        self::RESOURCES_GOAL_REFERENCES => ['accompanying' => true, 'class_teacher' => false, 'reason' => 'Os recursos REFERIDOS num objetivo: quem lê o objetivo por inteiro (quem acompanha hoje o aluno; da história, só o autor) vê o título, o tipo e a ligação de cada um, por causa da referência — mesmo que o recurso seja privado de um colega. Nunca a descrição, a fonte nem as etiquetas. Retirar a referência acaba com isso no pedido seguinte; arquivar o recurso não. Os professores da turma não os leem, nem num objetivo partilhado.'],
        self::RESOURCES_SESSION_REFERENCES => ['accompanying' => false, 'class_teacher' => false, 'reason' => 'Os recursos referidos numa sessão do diário são do autor, como o sumário e as etiquetas: quem acompanha lê a fatia do aluno, não o registo da sessão.'],
    ];

    public static function accompanyingMayRead(string $type): bool
    {
        return self::TABLE[$type]['accompanying'] ?? false;
    }

    public static function classTeacherMayRead(string $type): bool
    {
        return self::TABLE[$type]['class_teacher'] ?? false;
    }
}
