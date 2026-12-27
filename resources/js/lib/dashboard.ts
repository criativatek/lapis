/**
 * O Painel do Professor — as regras de apresentação que não são da base de
 * dados: a saudação pela hora de Lisboa, os três cartões do cabeçalho, a lista
 * de pendências construída a partir do que o servidor prova,
 * e a condição única em que a frase de fecho aparece.
 *
 * Tudo puro: recebe a prop `dashboard` (DashboardComposer) e devolve dados
 * para os blocos. Nada aqui inventa uma pendência — só ordena as que vêm.
 */

import type { SurfaceTone } from '@/lib/surfaces';

export type TurmaRef = { ulid: string; label: string; subject: string | null; tone: string | null };

export type DayItem = {
    kind: 'lesson' | 'activity';
    key: string;
    starts_at: string;
    ends_at: string | null;
    start_time: string;
    end_time: string | null;
    title: string;
    subtitle: string | null;
    class: TurmaRef | null;
    lesson: {
        ulid: string;
        number: string | null;
        status: string;
        outcome: string | null;
        outcome_label: string | null;
        has_summary: boolean;
        attendance_recorded: boolean;
        absent_count: number | null;
        summary_registered_at: string | null;
    } | null;
    session: {
        ulid: string | null;
        activity_ulid: string | null;
        status: string;
        presentation: string;
        presentation_label: string;
        has_summary: boolean;
    } | null;
    state: 'done' | 'pending' | 'current' | 'upcoming' | 'unopened';
    href: string;
};

export type DayAgenda = {
    available: boolean;
    date: string;
    bounds: { start: string; end: string } | null;
    items: DayItem[];
    totals: { lessons: number; summaries_registered: number; sessions: number; sessions_done: number; absences_recorded: number };
};

export type WeekLesson = { start_time: string; end_time: string | null; class: TurmaRef; label: string; state: DayItem['state']; lesson_ulid: string | null; href: string };

export type WeekEvent = { kind: 'calendar' | 'instrument' | 'activity' | 'collaboration'; type: string; type_label: string; title: string; start_time: string | null; class_label: string | null; href: string; state?: string };

export type WeekDay = { date: string; day: number; weekday: string; is_today: boolean; is_past: boolean; non_teaching: string | null; lessons: WeekLesson[]; events: WeekEvent[] };

export type WeekAgenda = { week: { start: string; end: string; is_current: boolean }; has_timetable: boolean; days: WeekDay[]; href: string };

export type UpcomingItem = { date: string; days_away: number; kind: 'calendar' | 'instrument' | 'period_end' | 'collaboration'; title: string; subtitle: string; class: TurmaRef | null; href: string;
    /** Só num elemento de avaliação com adaptações em vigor nessa data: o número, e a folha de preparação. */
    adaptations?: { students: number; class_wide: boolean; href: string };
};

export type PendingSummary = { ulid: string; starts_at: string; date: string; start_time: string; label: string; number: string | null; class: TurmaRef; attendance_recorded: boolean; href: string };

export type PendingWork = {
    summaries: { available: boolean; recent: PendingSummary[]; recent_count: number; older_count: number; older_href: string | null };
    classifications: { class: TurmaRef; proposed: number; confirmed: number; href: string }[];
    corrections: { items: { ulid: string; title: string; applied_on: string | null; pending_students: number; applicable_students: number; class: TurmaRef; href: string }[]; applied_without_correction: number };
    record_alerts: { count: number; href: string } | null;
    /** `target_type` (D-7): só `student` traz um nome; falta num payload antigo ⇒ tratado como aluno (oculto). */
    reviews: { ulid: string; title: string; target_label: string; target_type?: 'student' | 'group' | 'class'; review_on: string | null; support_measure_level: string | null; class: TurmaRef; href: string; validity_ended?: boolean; expected_end_on?: string | null }[];
    per_class: Record<string, { summaries_missing: number; classifications_proposed: number; classifications_confirmed: number; corrections: number; alerts: number; reviews: number }>;
    counts: { summaries_missing: number; classifications_proposed: number; classifications_confirmed: number; corrections: number; record_alerts: number; reviews: number };
};

export type DoneItem = { at: string; time: string; kind: string; title: string; class: TurmaRef | null; href: string; count: number };

export type ClassRole = 'owner' | 'co_teacher' | 'observer';

export type ClassCard = {
    class: TurmaRef;
    label: string;
    subject: string | null;
    students: number;
    /** O papel do professor na turma: titular, cotitular ou observador. */
    role: ClassRole;
    /** Um grupo de apoio não tem perfil, progresso da correção nem indicador. */
    is_support_class: boolean;
    has_profile: boolean;
    /** O titular pode escolher o perfil de avaliação (a página da turma). */
    can_choose_profile: boolean;
    next_lesson: { starts_at: string; date: string; start_time: string; is_today: boolean } | null;
    instruments: { period_label: string; total: number; corrected: number; in_correction: number; applied: number; to_apply: number; drafts: number } | null;
    records_in_period: number | null;
    last_record_at: string | null;
    self_assessments: { submitted: number; total: number } | null;
    hrefs: { class: string; assessments: string | null; corrections: string | null; classifications: string | null; records: string | null; reviews: string | null; summaries: string | null };
    pending: PendingWork['per_class'][string] | null;
};

export type PeriodRuler = {
    period: { ulid: string; label: string; starts_on: string; ends_on: string; day: number; days: number; progress: number; days_left: number };
    marks: { ulid: string; date: string; title: string; class: TurmaRef; state: 'corrected' | 'in_correction' | 'applied' | 'scheduled'; position: number; href: string }[];
} | null;

export type DashboardContext = {
    date: string;
    weekday: string;
    now: string;
    academic_year: { ulid: string; label: string } | null;
    /** O ano escolhido na barra superior não é o ano em curso da organização. */
    viewing_other_year: boolean;
    /** O ano em curso, para o regresso — só quando se está a ver outro. */
    current_academic_year: { ulid: string; label: string } | null;
    /** Hoje cai neste ano: a régua do dia e as aulas da semana só se mostram então. */
    applies_to_today: boolean;
    period: { ulid: string; label: string } | null;
    week_number: number | null;
    has_classes: boolean;
    class_count: number;
    modules: { lessons: boolean; calendar: boolean; assessments: boolean; records: boolean; interventions: boolean; self_assessments: boolean; accompaniment?: boolean };
};

/**
 * A ligação do Painel à «Visão geral» do Acompanhamento (E13, incremento E): só
 * existe com o módulo. Dois números do dia — apoios de hoje e sessões por
 * registar —, nunca uma medida de volume.
 */
export type AccompanimentGlance = { has_work: boolean; today: number; pending: number; href: string };

/** As linhas de «Atenção pedagógica» (só as maiores que zero), sem tipos de pedido nem alunos. */
export type AttentionItem = { key: 'requests_awaiting' | 'commitments' | 'overdue_sent' | 'measures_to_review'; count: number; href: string };
export type AttentionData = { items: AttentionItem[] };

export type DashboardData = {
    context: DashboardContext;
    day: DayAgenda;
    week: WeekAgenda;
    upcoming: UpcomingItem[];
    pending: PendingWork;
    done: DoneItem[];
    classes: ClassCard[];
    period: PeriodRuler;
    /** Só nas organizações com o módulo do acompanhamento. */
    accompaniment?: AccompanimentGlance | null;
    /** «Atenção pedagógica»: só com o acompanhamento ou a colaboração. */
    attention?: AttentionData | null;
};

/**
 * Uma linha de uma lista de pendências que NÃO é a fila do Painel (a «Visão
 * geral» do Acompanhamento reutiliza `PendingList`): `href: null` é informação
 * sem ação — uma linha que não se abre, para nunca oferecer um botão que acabe
 * numa recusa.
 */
export type PendingRow = {
    key: string;
    kind: QueueItem['kind'] | 'support' | 'measure' | 'deadline' | 'event';
    title: string;
    detail: string;
    action: string;
    href: string | null;
    class: TurmaRef | null;
};

/** Uma linha da fila: o que fazer, onde, e com que ação. */
export type QueueItem = {
    key: string;
    kind: 'summary' | 'summaries_older' | 'classifications' | 'alerts' | 'review' | 'correction';
    title: string;
    detail: string;
    action: string;
    href: string;
    class: TurmaRef | null;
    /** «âmbar» = alerta de acumulação, o único que leva a cor do cuidado no ícone. */
    emphasis: 'ink' | 'amber' | 'neutral';
    count: number;
    /** D-7: a linha nomeia um aluno (oculto até «Mostrar nomes»). */
    names_student?: boolean;
};

const HOUR = (now: string): number => {
    const value = Number(new Intl.DateTimeFormat('pt-PT', { hour: 'numeric', hour12: false, timeZone: 'Europe/Lisbon' }).format(new Date(now)));

    return Number.isNaN(value) ? 12 : value;
};

/** Saudação pela hora de Lisboa — a app vive em Europe/Lisbon. */
export function greetingFor(now: string): string {
    const hour = HOUR(now);

    if (hour < 6 || hour >= 20) {
        return 'Boa noite';
    }

    return hour < 13 ? 'Bom dia' : 'Boa tarde';
}

const WEEKDAY_LABEL: Record<string, string> = {
    'segunda-feira': 'Segunda-feira',
    'terça-feira': 'Terça-feira',
    'quarta-feira': 'Quarta-feira',
    'quinta-feira': 'Quinta-feira',
    'sexta-feira': 'Sexta-feira',
    'sábado': 'Sábado',
    'domingo': 'Domingo',
};

/** Abreviaturas próprias, e não as do `Intl`: o ICU do Node escreve «quinta», o do browser «qui.». */
const WEEKDAY_SHORT = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];

function weekdayShort(date: string): string {
    return WEEKDAY_SHORT[new Date(`${date}T12:00:00`).getDay()] ?? '';
}

const MONTHS = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

/** «Segunda-feira, 26 de outubro · 1.º Período · 9.ª semana» */
export function eyebrowFor(context: DashboardContext): string {
    const [, month, day] = context.date.split('-').map(Number);
    const parts = [`${WEEKDAY_LABEL[context.weekday] ?? context.weekday}, ${day} de ${MONTHS[(month ?? 1) - 1]}`];

    if (context.period) {
        parts.push(context.period.label);
    }

    if (context.week_number) {
        parts.push(`${context.week_number}.ª semana`);
    }

    return parts.join(' · ');
}

function plural(count: number, one: string, many: string): string {
    return `${count} ${count === 1 ? one : many}`;
}

/** «ter, 10:20» a partir de um ISO e do dia de hoje. */
export function whenLabel(startsAt: string, today: string): string {
    const date = startsAt.slice(0, 10);
    const time = startsAt.slice(11, 16);

    if (date === today) {
        return `hoje, ${time}`;
    }

    return `${weekdayShort(date).toLowerCase()}, ${time}`;
}

/** «Seg 3», «17 dez» — o rótulo curto de uma data do calendário. */
export function dateLabel(date: string, today: string): string {
    const target = new Date(`${date}T12:00:00`);
    const [, month, day] = date.split('-').map(Number);
    const days = Math.round((target.getTime() - new Date(`${today}T12:00:00`).getTime()) / 86_400_000);

    // Uma semana para cada lado fala-se pelo dia da semana; mais longe, pela data.
    if (days > -7 && days < 7) {
        return `${weekdayShort(date)} ${day}`;
    }

    return `${day} ${MONTHS[(month ?? 1) - 1].slice(0, 3)}`;
}

/**
 * A lista de pendências, por esta ordem de peso: sumários por registar (o mais antigo
 * primeiro), classificações propostas, alertas de acumulação, medidas em
 * atraso, elementos em correção, e por fim a contagem dos sumários antigos.
 * O painel mostra-a toda, na ordem em que vem.
 *
 * `revealNames` (D-7): o Painel pode estar projetado na aula, por isso a medida
 * a rever não diz a quem se aplica enquanto o professor não carregar em
 * «Mostrar nomes». Por omissão fica oculto — quem se esquecer da opção nunca
 * expõe um nome. Só a medida de UM aluno (`target_type = student`) se oculta: a
 * da turma inteira e a de um grupo («N alunos») não nomeiam ninguém e dizem-se
 * sempre como eram. Sem `target_type` (payload antigo), oculta-se por prudência.
 */
/** D-7: a medida a rever nomeia um aluno (e por isso oculta-se até «Mostrar nomes»)? */
export function reviewNamesStudent(review: PendingWork['reviews'][number]): boolean {
    return review.target_type === undefined || review.target_type === 'student';
}

export function buildQueue(pending: PendingWork, today: string, { revealNames = false }: { revealNames?: boolean } = {}): QueueItem[] {
    const queue: QueueItem[] = [];

    for (const lesson of pending.summaries.recent) {
        queue.push({
            key: `summary-${lesson.ulid}`,
            kind: 'summary',
            title: `Registar o sumário — ${lesson.label}`,
            detail: `${lesson.date === today ? 'Hoje' : dateLabel(lesson.date, today)}, ${lesson.start_time}${lesson.number ? ` · aula n.º ${lesson.number}` : ''}${lesson.attendance_recorded ? '' : ' · sem assiduidade'}`,
            action: 'Registar',
            href: lesson.href,
            class: lesson.class,
            emphasis: 'ink',
            count: 1,
        });
    }

    for (const item of pending.classifications) {
        if (item.proposed > 0) {
            queue.push({
                key: `confirm-${item.class.ulid}`,
                kind: 'classifications',
                title: `Confirmar ${plural(item.proposed, 'classificação', 'classificações')} — ${item.class.label}`,
                detail: 'Propostas do Lapispro à espera de decisão',
                action: 'Continuar',
                href: item.href,
                class: item.class,
                emphasis: 'ink',
                count: item.proposed,
            });
        }
    }

    if (pending.record_alerts && pending.record_alerts.count > 0) {
        queue.push({
            key: 'alerts',
            kind: 'alerts',
            title: pending.record_alerts.count === 1 ? 'Tratar um alerta de registos' : `Tratar ${pending.record_alerts.count} alertas de registos`,
            detail: 'TPC, atrasos ou faltas de material à 3.ª ocorrência · registar no Inovar ou dispensar',
            action: 'Abrir',
            href: pending.record_alerts.href,
            class: null,
            emphasis: 'amber',
            count: pending.record_alerts.count,
        });
    }

    for (const review of pending.reviews) {
        queue.push({
            key: `review-${review.ulid}`,
            kind: 'review',
            title: revealNames || !reviewNamesStudent(review)
                ? `Rever a medida de ${review.target_label} — ${review.class.label}`
                : `Rever uma medida — ${review.class.label}`,
            detail: review.validity_ended && review.expected_end_on
                ? `${review.title} · vigência terminada em ${dateLabel(review.expected_end_on, today)} — rever`
                : `${review.title}${review.review_on ? ` · revisão prevista para ${dateLabel(review.review_on, today)}` : ''} · em atraso`,
            action: 'Rever',
            href: review.href,
            class: review.class,
            emphasis: 'ink',
            count: 1,
            names_student: reviewNamesStudent(review),
        });
    }

    for (const item of pending.corrections.items) {
        queue.push({
            key: `correction-${item.ulid}`,
            kind: 'correction',
            title: `Corrigir «${item.title}» — ${item.class.label}`,
            detail: `${item.pending_students} de ${item.applicable_students} alunos por corrigir`,
            action: 'Corrigir',
            href: item.href,
            class: item.class,
            emphasis: 'ink',
            count: item.pending_students,
        });
    }

    for (const item of pending.classifications) {
        if (item.confirmed > 0) {
            queue.push({
                key: `publish-${item.class.ulid}`,
                kind: 'classifications',
                title: `Publicar ${plural(item.confirmed, 'classificação confirmada', 'classificações confirmadas')} — ${item.class.label}`,
                detail: 'Sem pressa: confirmadas, ainda não publicadas',
                action: 'Publicar',
                href: item.href,
                class: item.class,
                emphasis: 'neutral',
                count: item.confirmed,
            });
        }
    }

    if (pending.summaries.older_count > 0 && pending.summaries.older_href) {
        queue.push({
            key: 'summaries-older',
            kind: 'summaries_older',
            title: `${plural(pending.summaries.older_count, 'sumário anterior por registar', 'sumários anteriores por registar')}`,
            detail: 'Há mais de catorze dias · abre a semana mais antiga em falta',
            action: 'Consultar',
            href: pending.summaries.older_href,
            class: null,
            emphasis: 'neutral',
            count: pending.summaries.older_count,
        });
    }

    return queue;
}

/** Os três números do cabeçalho: o tom é o da superfície (`lib/surfaces.ts`), nunca uma cor nova. */
export type HeroCard = {
    key: 'today' | 'summaries' | 'pending';
    tone: SurfaceTone;
    title: string;
    value: string | number;
    label: string;
    /** Uma segunda linha pequena sobre HOJE, só quando acrescenta um facto («1 de hoje em falta»). */
    hint: string | null;
    /** Aviso (relógio + texto âmbar) numa linha própria («2 sumários anteriores em falta»); nunca altera o tom nem a linha principal. */
    warning: string | null;
    /** Verdadeiro só quando há pendências: o cartão fica neutro e o âmbar reduz-se a um pequeno indicador junto ao título. */
    attention: boolean;
};

/** Linhas extra (nota, aviso) que um cartão pode ter além do título e do número. */
export type ExtraLines = 0 | 1 | 2;

/** O máximo de linhas extra entre os cartões: todos recebem a MESMA altura mínima. */
export function heroExtraLines(cards: Pick<HeroCard, 'hint' | 'warning'>[]): ExtraLines {
    const most = Math.max(0, ...cards.map((item) => (item.hint ? 1 : 0) + (item.warning ? 1 : 0)));

    return Math.min(most, 2) as ExtraLines;
}

/**
 * Altura mínima só quando os cartões estão em colunas (aí têm de igualar-se);
 * empilhados cada um tem a altura do seu conteúdo, sem espaço desperdiçado.
 * Classes literais (o Tailwind só gera as que lê): 0, 1 ou 2 linhas extra.
 */
const HERO_MIN_HEIGHT: Record<'three' | 'two', Record<ExtraLines, string>> = {
    three: { 0: '@min-[40.5rem]:min-h-[76px]', 1: '@min-[40.5rem]:min-h-[94px]', 2: '@min-[40.5rem]:min-h-[112px]' },
    two: { 0: '@min-[26.5rem]:min-h-[76px]', 1: '@min-[26.5rem]:min-h-[94px]', 2: '@min-[26.5rem]:min-h-[112px]' },
};

export function heroMinHeightClass(extra: ExtraLines, count = 3): string {
    return HERO_MIN_HEIGHT[count === 2 ? 'two' : 'three'][extra];
}

/**
 * A grelha dos cartões responde à largura do INVÓLUCRO (`@container`), não à do
 * ecrã: com a barra lateral aberta o conteúdo é muito mais estreito. Só passa a
 * colunas quando cada cartão fica com largura para o texto mais comprido sem
 * cortar; abaixo disso empilham. `auto-rows-fr` iguala as alturas em colunas.
 */
export function heroGridClass(count: number): string {
    return count === 2
        ? 'grid grid-cols-1 gap-2 @min-[26.5rem]:auto-rows-fr @min-[26.5rem]:grid-cols-2 @min-[26.5rem]:gap-3'
        : 'grid grid-cols-1 gap-2 @min-[26.5rem]:gap-3 @min-[40.5rem]:auto-rows-fr @min-[40.5rem]:grid-cols-3';
}

/** O rótulo do cartão «Pendentes»: o tipo, quando todas as linhas são do mesmo; senão «pendências». */
export function pendingLabel(queue: QueueItem[]): string {
    const count = queue.length;
    const kinds = new Set(queue.map((item) => item.kind));

    if (kinds.size === 1) {
        switch (queue[0]?.kind) {
            case 'correction':
                return count === 1 ? 'correção' : 'correções';
            case 'summary':
                return count === 1 ? 'sumário' : 'sumários';
            case 'review':
                return count === 1 ? 'medida em atraso' : 'medidas em atraso';
            case 'alerts':
                return count === 1 ? 'alerta' : 'alertas';
        }
    }

    return count === 1 ? 'pendência' : 'pendências';
}

/**
 * Os cartões do cabeçalho. `null` sem turmas (só saudação e botões). O número
 * de «Pendentes» é o comprimento da lista que o painel abre: coincidem sempre.
 */
export function heroCards(data: DashboardData, queue: QueueItem[]): HeroCard[] | null {
    if (!data.context.has_classes) {
        return null;
    }

    const cards: HeroCard[] = [];
    const day = data.day;

    if (day.available) {
        cards.push({ key: 'today', tone: 'sky', title: 'Hoje', value: day.totals.lessons, label: day.totals.lessons === 1 ? 'aula' : 'aulas', hint: null, warning: null, attention: false });
    } else {
        const events = data.week.days.find((item) => item.is_today)?.events.length ?? 0;

        cards.push({ key: 'today', tone: 'sky', title: 'Hoje', value: events, label: events === 1 ? 'acontecimento' : 'acontecimentos', hint: null, warning: null, attention: false });
    }

    if (data.context.modules.lessons) {
        const today = data.context.date;
        const summaries = data.pending.summaries;
        // Atrasos ANTERIORES a hoje: um aviso à parte, que nunca mexe no estado de hoje.
        const previous = summaries.recent.filter((lesson) => lesson.date < today).length + summaries.older_count;
        const warning = previous > 0 ? `${previous} ${previous === 1 ? 'sumário anterior' : 'sumários anteriores'} em falta` : null;
        const lessons = day.totals.lessons;
        const base = { key: 'summaries', title: 'Sumários', warning, attention: false } as const;

        if (!day.available) {
            cards.push({ ...base, tone: 'mint', value: '—', label: 'sem horário', hint: null });
        } else if (lessons === 0) {
            cards.push({ ...base, tone: 'mint', value: '—', label: 'sem aulas hoje', hint: null });
        } else {
            // Em falta HOJE: aulas já passadas sem sumário. As que ainda vão acontecer não contam.
            const missingToday = day.items.filter((item) => item.kind === 'lesson' && item.state === 'pending').length;

            cards.push({
                ...base,
                // Sempre verde muito suave; o que falta diz-se por extenso e com o indicador.
                tone: 'mint',
                attention: missingToday > 0,
                value: `${day.totals.summaries_registered}/${lessons}`,
                label: 'concluídos',
                hint: missingToday > 0 ? `${missingToday} de hoje em falta` : null,
            });
        }
    }

    cards.push(
        queue.length === 0
            ? { key: 'pending', tone: 'mint', title: 'Pendentes', value: 0, label: 'Tudo em dia', hint: null, warning: null, attention: false }
            : { key: 'pending', tone: 'amber', title: 'Pendentes', value: queue.length, label: pendingLabel(queue), hint: null, warning: null, attention: true },
    );

    return cards;
}

/**
 * A frase-assinatura só quando é verdade: há turmas, a fila está vazia e
 * nenhuma aula de hoje ficou por registar (uma ocorrência por abrir não
 * conta — não há aula).
 */
export function allDone(data: DashboardData, queue: QueueItem[]): boolean {
    return data.context.has_classes
        && queue.length === 0
        && !data.day.items.some((item) => item.state === 'pending');
}

/** Minutos desde a meia-noite de um «HH:MM». */
export function minutesOf(time: string): number {
    const [hours, minutes] = time.split(':').map(Number);

    return (hours ?? 0) * 60 + (minutes ?? 0);
}

/**
 * A turma de uma linha de «Arrumado hoje», só quando o título ainda não a diz.
 * O servidor (`DoneToday::item`) escreve a turma no título das aulas
 * («Sumário — 8.º F · T1»), das classificações, dos alertas e das medidas; só
 * as sessões das outras atividades («Realizada — Clube de Leitura») trazem a
 * turma à parte, em `class`. Repetir a turma onde já está seria ruído.
 */
export function doneClassHint(item: Pick<DoneItem, 'title' | 'class'>): string | null {
    if (item.class === null || item.title.includes(item.class.label)) {
        return null;
    }

    return item.class.label;
}
