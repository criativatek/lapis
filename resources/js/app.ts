import { createInertiaApp, router } from '@inertiajs/vue3';
import { installWriteOrdering } from '@/composables/teacherWrites';
import { initializeTheme } from '@/composables/useAppearance';
import { formatTitle, resolveLayout } from '@/inertia';
import { applyAppShell } from '@/lib/appShell';
import { startDiagnostics } from '@/lib/diagnostics';
import { initializeFlashToast } from '@/lib/flashToast';
import { startHistoryRestorationTracking } from '@/lib/historyRestoration';
import { initializeHttpErrorDialog } from '@/lib/httpErrorDialog';
import { installPopstateGate } from '@/lib/popstateGate';
import { installWorkContextHeader } from '@/lib/workContext';

// ANTES do Inertia: quem trava o «voltar» do browser (a guarda de alterações por guardar) tem
// de ouvir o `popstate` primeiro, e no `window` a ordem é a do registo.
installPopstateGate();
// Nenhuma ação corta uma gravação a meio.
installWriteOrdering(router);

createInertiaApp({
    // Shared with ssr.ts — see resources/js/inertia.ts for the reasoning.
    title: formatTitle,
    layout: resolveLayout,
    progress: {
        color: '#4B5563',
    },
});

// A identidade visual segue a página (o servidor já a marcou no primeiro pedido).
router.on('navigate', (event) =>
    applyAppShell(event.detail.page.component, event.detail.page.props),
);

// This will set light / dark mode on page load...
initializeTheme();

// This will listen for flash toast data from the server...
initializeFlashToast();

// Um erro HTTP a meio da aplicação diz-se num diálogo em português, sem perder a página.
initializeHttpErrorDialog();

// Os aneis do reporte de problemas, ligados ANTES de qualquer pagina montar.
// Quando alguem carrega no botao, o erro ja aconteceu ha dez segundos: um anel
// ligado a partir do clique chega sempre tarde. Nada disto sai sozinho.
// Deliberadamente fora do ssr.ts, onde nao ha window.
startDiagnostics();

// Regista as reposições do histórico («Atrás», bfcache) desde o arranque, mesmo que o
// chunk da página só chegue depois: o painel usa-o para revalidar as pendências.
startHistoryRestorationTracking();

// O contexto de origem deste separador (escola ou superior) segue em todas as visitas, para
// que uma página comum (Configurações, Ajuda, Suporte) o preserve — ver lib/workContext.ts.
installWorkContextHeader();
