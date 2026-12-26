import { forgetClassroomBrowserData } from '@/classroom/browserData';
import { forgetCommentDrafts } from '@/composables/useCommentDraft';
import { forgetSummarySearch } from '@/composables/useSummarySearch';
import { resetConfirmedSummaries } from '@/lib/confirmedSummaries';
import { forgetProfileTasks } from '@/lib/profileRequirement';
import { forgetRosterImportDrafts } from '@/lib/rosterImportDraft';
import { forgetSupportSessionDrafts } from '@/lib/supportSessionDraft';

function forgetLessonReturn(): void {
    try {
        window.sessionStorage.removeItem('lapis.lessons.return');
    } catch {
        // Sem sessionStorage não há nada guardado.
    }
}

/**
 * Tudo o que o professor deixou neste separador e não pode ficar para quem vier a seguir (num
 * computador partilhado da escola). É a ÚNICA lista: todas as saídas de sessão e o fim do
 * acesso técnico chamam esta função. Uma chave nova com texto ou dados de alunos junta-se aqui.
 *
 * O rascunho da grelha de correção (`lapis:grid-draft:*`) fica de fora de propósito: é a rede
 * contra a perda de classificações.
 */
export function forgetTeacherWorkOnExit(): void {
    // Os últimos resultados da pesquisa nos sumários (texto completo).
    forgetSummarySearch();
    // O texto dos sumários confirmados.
    resetConfirmedSummaries();
    // Onde voltar nas aulas (turma, semana e aula em que se estava).
    forgetLessonReturn();
    // A tarefa em espera do perfil de avaliação, com o seu rascunho (F1).
    forgetProfileTasks();
    // A referência da atividade em curso da Sala de Aula.
    forgetClassroomBrowserData();
    // As correções de uma importação de alunos por confirmar (N7).
    forgetRosterImportDrafts();
    // Os comentários sobre alunos e as observações das sessões de apoio.
    forgetCommentDrafts();
    forgetSupportSessionDrafts();
}
