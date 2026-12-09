import type { QualitativeTone } from '@/lib/qualitativeTone';
import { qualitativeToneClasses } from '@/lib/qualitativeTone';

/**
 * Cor semântica para pílulas de ESTADO — a resposta ao SUP-UEVAH4 («é tudo
 * muito neutro»), começada pelos ecrãs de instrumentos.
 *
 * A COR É REFORÇO, NUNCA A MENSAGEM. Cada pílula continua a mostrar o rótulo
 * por extenso; o tom só deixa distinguir «Concluído» de «Em correção» sem ler
 * — que era exactamente o que a captura daquele reporte mostrava a faltar:
 * três estados diferentes, três pílulas cinzentas iguais.
 *
 * MAPEADO PELO VALOR, NUNCA PELO RÓTULO. Os rótulos são pt-PT e mudam; os
 * valores são o contrato do enum. A mesma palavra tem a mesma semântica em
 * qualquer modelo («draft» é neutro em todo o lado, «completed» é verde em
 * todo o lado), por isso um mapa único serve a aplicação inteira e cresce uma
 * linha de cada vez.
 *
 * DESCONHECIDO → NEUTRO. Um estado novo aparece cinzento até alguém decidir o
 * tom — nunca inventa cor, e nada parte.
 */
const TONES: Record<string, QualitativeTone> = {
    // Instrumentos (InstrumentStatus)
    draft: 'neutral',
    prepared: 'blue',
    in_correction: 'amber',
    completed: 'green',
    published: 'green',
    cancelled: 'red',
    archived: 'neutral',

    // Turmas (ClassStatus) — `preparation` também é das aulas, com a mesma semântica.
    preparation: 'neutral',
    active: 'green',
    closed: 'neutral',

    // Aulas (LessonStatus) e resultado da ocorrência (LessonOutcome, 0.146.1).
    // Ausência do professor âmbar — não é erro, é «não aconteceu»; a turma
    // noutra atividade violeta, distinta de preparado, lecionada e ausência.
    taught: 'green',
    teacher_absent: 'amber',
    class_external_activity: 'violet',
    not_held: 'amber',

    // Relatórios (ReportStatus)
    finalized: 'green',

    // Suporte (SupportRequestStatus)
    open: 'blue',
    in_progress: 'amber',
    waiting_for_user: 'amber',
    resolved: 'green',

    // Intervenções (InterventionStatus) — 'cancelled' já mapeado acima
    new: 'blue',
    concluded: 'green',
    suspended: 'neutral',

    // Inscrições (EnrollmentStatus) — 'active' já mapeado acima
    transferred_out: 'neutral',
    left: 'neutral',

    // Classificações (ClassificationStatus) — A REGRA DA CASA, à letra:
    // «o sistema propõe (badge cinza), o professor atribui (badge azul)».
    // 'published' partilha o verde de cima.
    proposed: 'neutral',
    confirmed: 'blue',
    superseded: 'neutral',

    // Importações (Data/Roster/CorrectionImportStatus)
    uploaded: 'blue',
    validated: 'blue',
    imported: 'green',
    failed: 'red',

    // Autoavaliações (SelfAssessmentStatus)
    submitted: 'blue',
    reviewed: 'green',

    // Comercial (PaymentStatus/SubscriptionStatus) — backoffice
    pending: 'amber',
    paid: 'green',
    refunded: 'neutral',
    trial: 'blue',

    // Acompanhamento dos registos (0.164.0) — «Por tratar» partilha o âmbar
    // de «pending» acima; «Registado no Inovar» é verde, como o que já assentou.
    registered: 'green',

    // Sessões das «outras atividades» (0.170.0), chaveadas por
    // `presentation` — «Preparada» é um `planned` com texto. Não realizada é
    // âmbar, como a ausência do professor: não aconteceu, não é um erro.
    session_planned: 'neutral',
    session_prepared: 'blue',
    session_done: 'green',
    // «Parcialmente realizada» (E13): aconteceu em parte — violeta, distinta de realizada e de não realizada.
    session_partial: 'violet',
    session_not_held: 'amber',
};

export function statusTone(status: string): QualitativeTone {
    return TONES[status] ?? 'neutral';
}

/** As classes da paleta da casa (`qualitativeToneClasses`), prontas a pôr num Badge. */
export function statusToneClasses(status: string): string {
    return qualitativeToneClasses[statusTone(status)];
}
