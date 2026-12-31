import type { Auth } from '@/types/auth';
import type { ClosureStatus, OrganizationClosureStatus } from '@/types/closure';
import type {
    ClassAccess,
    SelectableAcademicYear,
    SharedHigherEducation,
    SharedHigherExperiment,
    SharedNav,
    SharedTeachingLevels,
    WorkScope,
} from '@/types/navigation';
import type { TrialNotice } from '@/types/trialNotice';

// Extend ImportMeta interface for Vite...
declare module 'vite/client' {
    interface ImportMetaEnv {
        readonly VITE_APP_NAME: string;
        [key: string]: string | boolean | undefined;
    }

    interface ImportMeta {
        readonly env: ImportMetaEnv;
        readonly glob: <T>(pattern: string) => Record<string, () => Promise<T>>;
    }
}

declare global {
    /**
     * config('app.version'), baked in at build time by the `define` in
     * vite.config.ts — read directly from config/app.php so it never drifts
     * from the value the backend reports. Only used by resources/js/ssr.ts,
     * to label its structured error log without a second source of truth.
     */
    const __APP_VERSION__: string;

    interface Window {
        /** A student's card code, taken off the address bar by the head script of the entry page. */
        __selfAssessmentCode?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            appVersion: string;
            /** The entity behind the product, for the public footer. Null parts when unconfigured. */
            legalEntity: { name: string | null; address: string | null };
            auth: Auth;
            nav: SharedNav;
            /** Module keys in full use — writes included. */
            modules: string[];
            /** Module keys that may be consulted but not changed (suspended subscription). */
            readOnlyModules: string[];
            /** O que se pode fazer na turma em vista; `null` fora de uma turma. Só apresentação. */
            classAccess?: ClassAccess | null;
            workContext: WorkScope;
            selectableAcademicYears: SelectableAcademicYear[];
            /** Só com a capacidade do ensino superior; sem ela, a chave não existe. */
            higherEducation?: SharedHigherEducation;
            /** Só com a disponibilização do superior ligada. */
            teachingLevels?: SharedTeachingLevels;
            /** Só com uma ativação autónoma em curso. */
            higherExperiment?: SharedHigherExperiment;
            /**
             * Se as Configurações mostram «Ligação pessoal de IA». Só apresentação: o servidor
             * autoriza cada pedido. Falso em sessões de suporte técnico e fora das Configurações.
             */
            personalAiSettings?: boolean;
            /** Pedidos de suporte do próprio utilizador com resposta por ler (contagem). */
            supportAwaitingReply: number;
            /**
             * Pedidos de colaboração à espera de uma ação do próprio (E14): só a contagem, e só
             * com a área «Acompanhamento» concedida — sem ela, a chave não existe.
             */
            collaborationRequestsAwaiting?: number;
            /**
             * Colaboração direta entre contas pessoais: convites e pedidos diretos à espera de uma
             * ação do próprio. Só existe com a chave ligada, numa conta pessoal.
             */
            personalCollaborationAwaiting?: number;
            /**
             * Partilha de materiais entre contas: partilhas recebidas à espera de resposta. Só existe
             * com a funcionalidade ligada (é também o sinal, para os separadores, de que está ligada).
             */
            materialSharesAwaiting?: number;
            /**
             * A turma de demonstração está ligada (`lapis.demo_class_enabled`). Desligada, a chave não existe.
             * Não confundir com a prop `demoClass` das páginas da demonstração (a turma fictícia).
             */
            demoClassEnabled?: true;
            /**
             * O aviso de fim do período experimental Pro. A chave só existe para o responsável de
             * uma conta pessoal (fora de sessões de suporte técnico); null sem aviso em vigor.
             */
            trialNotice?: TrialNotice | null;
            sidebarOpen: boolean;
            accountClosure: ClosureStatus | null;
            organizationClosure: OrganizationClosureStatus | null;
            [key: string]: unknown;
        };
    }
}

declare module 'vue' {
    interface ComponentCustomProperties {
        $inertia: typeof Router;
        $page: Page;
        $headManager: ReturnType<typeof createHeadManager>;
    }
}
