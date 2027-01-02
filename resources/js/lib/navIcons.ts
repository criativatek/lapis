import {
    BarChart3,
    BookOpen,
    Building2,
    CalendarClock,
    CalendarDays,
    CalendarRange,
    CircleHelp,
    ClipboardList,
    Download,
    FilePenLine,
    FileText,
    Footprints,
    GraduationCap,
    HandHeart,
    Handshake,
    HeartHandshake,
    LayoutGrid,
    LifeBuoy,
    MonitorPlay,
    NotebookPen,
    PenLine,
    PieChart,
    Presentation,
    Projector,
    Settings,
    Share2,
    ShieldCheck,
    Shuffle,
    SlidersHorizontal,
    Table2,
    TrendingUp,
    University,
    UserCheck,
    Users,
} from '@lucide/vue';
import type { LucideIcon } from '@lucide/vue';

/**
 * Maps the icon name in config/navigation.php to its component. The backend
 * sends a name string, not a component, so the menu stays data-driven; this is
 * the one place that knows which names are real. A missing name falls back to a
 * neutral icon rather than crashing the shell.
 */
const icons: Record<string, LucideIcon> = {
    LayoutGrid,
    Users,
    GraduationCap,
    SlidersHorizontal,
    ClipboardList,
    Download,
    PenLine,
    BarChart3,
    UserCheck,
    NotebookPen,
    HeartHandshake,
    // «Acompanhamento» (E13): a hand that cares for one person, distinct from
    // the handshake of «Estratégias e Medidas» and the footprints of «Aluno».
    HandHeart,
    // «Colaboração» (E14): two professionals agreeing on something — an open handshake,
    // distinct from the heart-in-hands of «Estratégias e Medidas».
    Handshake,
    // A path one person walked. Deliberately not another chart: «Acompanhamento
    // do Aluno» sits directly under «Análise da Turma», and two graph icons
    // side by side would say the two pages do the same thing to different data
    // — which is exactly the confusion this menu is being fixed to remove.
    Footprints,
    TrendingUp,
    PieChart,
    FileText,
    // «Retificações»: a document being corrected, not the pencil of «Classificações».
    FilePenLine,
    CalendarDays,
    CalendarRange,
    // A clock inside the calendar: «Horário do Professor» is about the hours
    // of the week, next to a «Calendário» (its days) and an «Estrutura» (its
    // spans). The three sit together and must not read as the same thing.
    CalendarClock,
    BookOpen,
    // A board in front of a class: «Aulas e Sumários». Not the open book, which
    // the context bar already uses for «Disciplina».
    Presentation,
    Projector,
    Building2,
    // «Auditoria da organização» — the same shield the activity page uses.
    ShieldCheck,
    // «Turmas a Reatribuir»: turmas que mudam de mãos. Sem ele caía no ícone neutro.
    Shuffle,
    Settings,
    Share2,
    CircleHelp,
    // «Suporte»: a boia de salvação. Sem ela, a entrada caía no ícone neutro.
    LifeBuoy,
    // «Turma de demonstração»: um ecrã com «play», algo para explorar. Não o quadro
    // (Presentation) de «Aulas e Sumários», para as duas não se confundirem.
    MonitorPlay,
    Table2,
    // «Ensino Superior»: o edifício da universidade, distinto do capelo de «Alunos».
    University,
};

export function navIcon(name: string): LucideIcon {
    return icons[name] ?? LayoutGrid;
}
