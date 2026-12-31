<?php

namespace App\Support\Legal;

use App\Support\Commercial\FounderStanding;
use App\Support\Usage\UsageCoverage;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * A versão da Política de Privacidade EM VIGOR — e o instante a partir do qual
 * vale.
 *
 * Normalmente é a data escrita à mão em `lapis.legal.privacy_effective_from`. Há
 * uma exceção, e é a razão desta classe: as métricas de utilização
 * (docs/usage-insights.md) só são descritas na Política quando a recolha foi
 * ATIVADA, e o instante dessa ativação é o mesmo registo que marca o início da
 * cobertura (`usage_collection_periods`, escrito por `lapis:usage-collection
 * start`). Quando é posterior à data escrita, é ele que passa a ser a versão em
 * vigor — por isso o aviso não bloqueante volta a aparecer a toda a gente no
 * momento em que a recolha começa, e não antes nem depois, sem que alguém tenha
 * de se lembrar de mudar uma data no deploy.
 *
 * Desligar a recolha NÃO tira a secção da Política: os períodos fechados
 * continuam a existir, e as métricas já recolhidas continuam conservadas pelos
 * prazos descritos.
 */
final class PrivacyVersion
{
    /**
     * Com quantos dias de antecedência uma versão anunciada (serviço letivo, segundo prestador de IA) aparece na
     * aplicação, antes de entrar em vigor. A Política promete «avisar através da aplicação ou por email antes de produzir efeitos»: a faixa
     * aparece a partir de (data − 7 dias), a dizer a data e a dar a ler a versão que vem, e só na data é que os
     * documentos passam a ser os novos. É uma prática interna: nenhum texto legal fixa este número de dias.
     */
    public const ADVANCE_NOTICE_DAYS = 7;

    /** O instante a partir do qual a versão atual vale, ou nulo sem data configurada. */
    public static function effectiveAt(): ?CarbonImmutable
    {
        $latest = null;

        foreach ([self::writtenAt(), self::usageMetricsActivatedAt(), self::lessonServiceAt(), self::aiProviderAt(), self::aiSecondProviderAt(), self::aiUsageRecordsAt(), self::commercialTermsAt(), self::personalCollaborationAt(), self::colleagueSearchAt(), self::selfAssessmentAccessAt(), self::higherEducationAt(), self::materialSharingAt(), self::materialSharingInvitationsAt(), self::specialEducationAt(), self::termsResponsibilityAt(), self::aiTextsAt()] as $instant) {
            if ($instant !== null && ($latest === null || $instant->greaterThan($latest))) {
                $latest = $instant;
            }
        }

        return $latest;
    }

    /**
     * O instante a partir do qual o AVISO não bloqueante é novo para quem o fechou antes. Igual a effectiveAt(),
     * excepto nas versões que se anunciam com antecedência (serviço letivo, segundo prestador de IA): aí é o
     * início do anúncio (data − 7 dias). Quem fechar a faixa durante o anúncio não a volta a ver quando a versão entra em vigor — já a viu.
     */
    public static function noticeAt(): ?CarbonImmutable
    {
        $latest = null;

        foreach ([self::writtenAt(), self::usageMetricsActivatedAt(), self::lessonServiceNoticeAt(), self::aiProviderAt(), self::aiSecondProviderNoticeAt(), self::aiUsageRecordsAt(), self::commercialTermsAt(), self::personalCollaborationAt(), self::colleagueSearchAt(), self::selfAssessmentAccessAt(), self::higherEducationNoticeAt(), self::founderRenewalAt(), self::materialSharingAt(), self::materialSharingInvitationsAt(), self::specialEducationNoticeAt(), self::termsResponsibilityAnnouncementAt(), self::aiTextsAt()] as $instant) {
            if ($instant !== null && ($latest === null || $instant->greaterThan($latest))) {
                $latest = $instant;
            }
        }

        return $latest;
    }

    /**
     * O QUE MUDOU na versão em vigor: `usage_metrics` (a ativação das métricas), `lesson_service` (a versão que
     * descreve as aulas não realizadas, anunciada ou já em vigor), `ai_provider` (a versão que identifica o
     * fornecedor de IA), `ai_usage_records` (a versão que descreve os registos de utilização da IA),
     * `ai_second_provider` (a versão que acrescenta o segundo prestador de IA, anunciada ou já em vigor),
     * `commercial_terms` (a versão das condições comerciais), `personal_collaboration` (a versão que descreve a
     * colaboração entre contas), `colleague_search` (a versão que descreve a pesquisa de colegas pelo nome), `self_assessment_access` (a versão que descreve o
     * acesso do aluno à autoavaliação), `higher_education` (a versão que descreve o ensino superior, anunciada ou já em vigor), `material_sharing` (a versão que descreve a partilha de materiais pedagógicos entre utilizadores), `material_sharing_invitations` (a versão que acrescenta os convites de partilha a quem não tem conta), `special_education` (a versão que descreve a área «Educação Especial e Inclusão») ou `general` (a data escrita à mão). Ganha a mais recente.
     *
     * `founder_renewal` (a versão dos Termos sobre a renovação dos Membros Fundadores) só muda os Termos: conta
     * para o aviso, não para a data da Política.
     *
     * `terms_responsibility` é a versão dos Termos com a Declaração de Responsabilidade do Utilizador, anunciada ou
     * já em vigor.
     *
     * `ai_texts` é a versão que acerta os textos da inteligência artificial com a ativação por funcionalidade.
     *
     * @return 'founder_renewal'|'general'|'usage_metrics'|'lesson_service'|'ai_provider'|'ai_usage_records'|'ai_second_provider'|'commercial_terms'|'personal_collaboration'|'colleague_search'|'self_assessment_access'|'higher_education'|'material_sharing'|'material_sharing_invitations'|'special_education'|'terms_responsibility'|'ai_texts'
     */
    public static function latestChange(): string
    {
        $topics = [
            'general' => self::writtenAt(),
            'usage_metrics' => self::usageMetricsActivatedAt(),
            'lesson_service' => self::lessonServiceNoticeAt(),
            'ai_provider' => self::aiProviderAt(),
            'ai_usage_records' => self::aiUsageRecordsAt(),
            'ai_second_provider' => self::aiSecondProviderNoticeAt(),
            'commercial_terms' => self::commercialTermsAt(),
            'personal_collaboration' => self::personalCollaborationAt(),
            'colleague_search' => self::colleagueSearchAt(),
            'self_assessment_access' => self::selfAssessmentAccessAt(),
            'higher_education' => self::higherEducationNoticeAt(),
            'founder_renewal' => self::founderRenewalAt(),
            'material_sharing' => self::materialSharingAt(),
            'material_sharing_invitations' => self::materialSharingInvitationsAt(),
            'special_education' => self::specialEducationNoticeAt(),
            'terms_responsibility' => self::termsResponsibilityAnnouncementAt(),
            'ai_texts' => self::aiTextsAt(),
        ];
        $winner = 'general';
        $latest = null;

        foreach ($topics as $topic => $instant) {
            if ($instant !== null && ($latest === null || $instant->greaterThan($latest))) {
                $winner = $topic;
                $latest = $instant;
            }
        }

        return $winner;
    }

    /**
     * A versão que descreve o serviço letivo JÁ ESTÁ EM VIGOR: há uma data (`lapis.legal.lesson_service_effective_from`)
     * e já chegou. Antes disso — ou sem data — nada do texto novo aparece, e a data em vigor é a anterior.
     */
    public static function describesLessonService(): bool
    {
        return self::lessonServiceAt() !== null;
    }

    /** O instante em que a versão do serviço letivo entra em vigor, ou nulo se não há data válida ou ainda não chegou. */
    public static function lessonServiceAt(): ?CarbonImmutable
    {
        $at = self::lessonServiceDate();

        return $at !== null && $at->lessThanOrEqualTo(self::now()) ? $at : null;
    }

    /**
     * A versão do serviço letivo está ANUNCIADA: há uma data válida, ainda não chegou, e já estamos dentro dos
     * 7 dias de antecedência. É quando a faixa diz «a partir de …» e a página pública dá a ler a versão que vem.
     */
    public static function announcesLessonService(): bool
    {
        return self::lessonServiceNoticeAt() !== null && self::lessonServiceAt() === null;
    }

    /** O início do anúncio (data − 7 dias), ou nulo sem data válida ou se ainda não começou. */
    public static function lessonServiceNoticeAt(): ?CarbonImmutable
    {
        $at = self::lessonServiceDate()?->subDays(self::ADVANCE_NOTICE_DAYS);

        return $at !== null && $at->lessThanOrEqualTo(self::now()) ? $at : null;
    }

    /** A data configurada (`lapis.legal.lesson_service_effective_from`), válida e exacta, independentemente de já ter chegado. */
    public static function lessonServiceDate(): ?CarbonImmutable
    {
        return self::configuredDate('lapis.legal.lesson_service_effective_from');
    }

    /**
     * A VERSÃO QUE IDENTIFICA O FORNECEDOR DE IA JÁ ESTÁ EM VIGOR: há uma data
     * (`lapis.legal.ai_provider_effective_from`) e já chegou. Antes disso — ou sem data — a Política, o Acordo e
     * a faixa ficam exatamente como estavam.
     *
     * SEM ANÚNCIO COM ANTECEDÊNCIA, ao contrário do serviço letivo, e de propósito: esta versão não introduz um
     * tratamento novo que convenha anunciar antes de começar — corrige a descrição de um que já existe. Adiar sete
     * dias um texto que diz a verdade, para mostrar entretanto um que não a diz, seria o contrário do que o aviso
     * serve. A faixa aparece no dia em que a versão vale.
     */
    public static function describesAiProvider(): bool
    {
        return self::aiProviderAt() !== null;
    }

    /** O instante em que a versão que identifica o fornecedor de IA entra em vigor, ou nulo sem data válida ou se ainda não chegou. */
    public static function aiProviderAt(): ?CarbonImmutable
    {
        $at = self::configuredDate('lapis.legal.ai_provider_effective_from');

        return $at !== null && $at->lessThanOrEqualTo(self::now()) ? $at : null;
    }

    /**
     * A VERSÃO QUE ACRESCENTA O SEGUNDO PRESTADOR DE IA JÁ ESTÁ EM VIGOR: há uma data
     * (`lapis.legal.ai_second_provider_effective_from`), já chegou, e a versão que identifica o fornecedor também
     * está em vigor — esta parte do texto daquela e não faz sentido sem ela.
     *
     * É ANUNCIADA com antecedência (ADVANCE_NOTICE_DAYS), como a do serviço letivo. O motor desse prestador não
     * deve ser ativado antes da data (docs/legal.md, «Subcontratantes: procedimento»).
     */
    public static function describesAiSecondProvider(): bool
    {
        return self::aiSecondProviderAt() !== null;
    }

    /** O instante em que a versão do segundo prestador de IA entra em vigor, ou nulo enquanto não vale. */
    public static function aiSecondProviderAt(): ?CarbonImmutable
    {
        if (! self::describesAiProvider()) {
            return null;
        }

        $at = self::aiSecondProviderDate();

        return $at !== null && $at->lessThanOrEqualTo(self::now()) ? $at : null;
    }

    /** O segundo prestador está ANUNCIADO: dentro dos dias de antecedência e ainda sem estar em vigor. */
    public static function announcesAiSecondProvider(): bool
    {
        return self::aiSecondProviderNoticeAt() !== null && self::aiSecondProviderAt() === null;
    }

    /** O início do anúncio (data − 7 dias), ou nulo sem data válida ou se ainda não começou. */
    public static function aiSecondProviderNoticeAt(): ?CarbonImmutable
    {
        if (! self::describesAiProvider()) {
            return null;
        }

        $at = self::aiSecondProviderDate()?->subDays(self::ADVANCE_NOTICE_DAYS);

        return $at !== null && $at->lessThanOrEqualTo(self::now()) ? $at : null;
    }

    /** A data configurada (`lapis.legal.ai_second_provider_effective_from`), válida e exacta, já chegada ou não. */
    public static function aiSecondProviderDate(): ?CarbonImmutable
    {
        return self::configuredDate('lapis.legal.ai_second_provider_effective_from');
    }

    /**
     * A VERSÃO QUE DESCREVE OS REGISTOS DE UTILIZAÇÃO DA IA JÁ ESTÁ EM VIGOR: há uma data
     * (`lapis.legal.ai_usage_records_effective_from`) e já chegou. Não depende de nenhum prestador nem das outras
     * datas. Sem anúncio com antecedência.
     */
    public static function describesAiUsageRecords(): bool
    {
        return self::aiUsageRecordsAt() !== null;
    }

    /** O instante em que a versão dos registos de utilização entra em vigor, ou nulo enquanto não vale. */
    public static function aiUsageRecordsAt(): ?CarbonImmutable
    {
        $at = self::aiUsageRecordsDate();

        return $at !== null && $at->lessThanOrEqualTo(self::now()) ? $at : null;
    }

    /** A data configurada (`lapis.legal.ai_usage_records_effective_from`), válida e exacta, já chegada ou não. */
    public static function aiUsageRecordsDate(): ?CarbonImmutable
    {
        return self::configuredDate('lapis.legal.ai_usage_records_effective_from');
    }

    /**
     * O que sobre a IA ainda é novo para quem fechou a faixa em `$dismissedAt`. A faixa diz um assunto de cada vez
     * (`latestChange`), e estas duas versões têm datas independentes: sem isto, uma calaria o aviso da outra.
     * Nulo quando não há nada a dizer.
     *
     * @return array{usage_records: bool, second_provider: array{effective_from: string, in_force: bool}|null}|null
     */
    public static function pendingAiNotice(?CarbonInterface $dismissedAt): ?array
    {
        $pending = fn (?CarbonImmutable $since): bool => $since !== null && ($dismissedAt === null || $dismissedAt->lt($since));

        $usageRecords = $pending(self::aiUsageRecordsAt());
        $secondProvider = $pending(self::aiSecondProviderNoticeAt()) ? [
            'effective_from' => (string) self::aiSecondProviderDate()?->toDateString(),
            'in_force' => self::describesAiSecondProvider(),
        ] : null;

        return $usageRecords || $secondProvider !== null
            ? ['usage_records' => $usageRecords, 'second_provider' => $secondProvider]
            : null;
    }

    /**
     * A VERSÃO DAS CONDIÇÕES COMERCIAIS JÁ ESTÁ EM VIGOR (0.216.0): há uma data
     * (`lapis.legal.commercial_effective_from`) e já chegou. Antes disso — ou sem data — os Termos e a Política
     * ficam exatamente como estavam, com as datas que tinham.
     *
     * Sem anúncio com antecedência, como a do fornecedor de IA: não introduz um tratamento novo, descreve a
     * relação comercial que já existe (subscrição, pagamento, faturação).
     */
    public static function describesCommercialTerms(): bool
    {
        return self::commercialTermsAt() !== null;
    }

    /** O instante em que a versão das condições comerciais entra em vigor, ou nulo sem data válida ou se ainda não chegou. */
    public static function commercialTermsAt(): ?CarbonImmutable
    {
        $at = self::configuredDate('lapis.legal.commercial_effective_from');

        return $at !== null && $at->lessThanOrEqualTo(self::now()) ? $at : null;
    }

    /**
     * A VERSÃO QUE DESCREVE A COLABORAÇÃO ENTRE CONTAS JÁ ESTÁ EM VIGOR (0.259.0): há uma data
     * (`lapis.legal.personal_collaboration_effective_from`) e já chegou. Antes disso — ou sem data — os Termos, a
     * Política e o Acordo ficam exatamente como estavam. Independente de todas as outras datas.
     *
     * SEM ANÚNCIO COM ANTECEDÊNCIA, e de propósito: a versão descreve uma funcionalidade NOVA E FACULTATIVA, que só
     * trata dados quando um utilizador a usa por iniciativa própria. Nada muda, na data, para quem
     * não a usa, e quem a usa encontra os textos já em vigor desde o primeiro momento em que a pode usar
     * — o aviso chega antes de qualquer tratamento que lhe diga respeito. A data define-se no mesmo momento em que
     * se liga a funcionalidade (docs/colaboracao-entre-contas-pessoais.md, secção 13).
     */
    public static function describesPersonalCollaboration(): bool
    {
        return self::personalCollaborationAt() !== null;
    }

    /** O instante em que a versão da colaboração entre contas entra em vigor, ou nulo enquanto não vale. */
    public static function personalCollaborationAt(): ?CarbonImmutable
    {
        $at = self::configuredDate('lapis.legal.personal_collaboration_effective_from');

        return $at !== null && $at->lessThanOrEqualTo(self::now()) ? $at : null;
    }

    /**
     * A versão da colaboração entre contas ainda é nova para quem fechou a faixa em `$dismissedAt`. Tem aviso
     * próprio, ao lado dos da IA, para que nenhum cale o outro: a faixa diz um assunto de cada vez
     * (`latestChange`), e estas versões têm datas independentes.
     */
    public static function pendingPersonalCollaborationNotice(?CarbonInterface $dismissedAt): bool
    {
        $since = self::personalCollaborationAt();

        return $since !== null && ($dismissedAt === null || $dismissedAt->lt($since));
    }

    /**
     * A VERSÃO QUE DESCREVE A PESQUISA DE COLEGAS PELO NOME JÁ ESTÁ EM VIGOR: há uma data
     * (`lapis.legal.colleague_search_effective_from`), já chegou, e a versão da colaboração entre contas também
     * está em vigor — esta acrescenta-lhe texto. Antes disso os Termos e a Política ficam exatamente como
     * estavam, e a pesquisa e a preferência não existem (`ColleagueSearch::available`).
     *
     * SEM ANÚNCIO COM ANTECEDÊNCIA, pela mesma razão da colaboração entre contas: descreve uma opção nova e
     * desligada por omissão. Na data nada muda para quem não a ligue.
     */
    public static function describesColleagueSearch(): bool
    {
        return self::colleagueSearchAt() !== null;
    }

    /** O instante em que a versão da pesquisa de colegas entra em vigor, ou nulo enquanto não vale. */
    public static function colleagueSearchAt(): ?CarbonImmutable
    {
        if (! self::describesPersonalCollaboration()) {
            return null;
        }

        $at = self::configuredDate('lapis.legal.colleague_search_effective_from');

        return $at !== null && $at->lessThanOrEqualTo(self::now()) ? $at : null;
    }

    /** Como pendingPersonalCollaborationNotice(): aviso próprio, para que nenhum cale o outro. */
    public static function pendingColleagueSearchNotice(?CarbonInterface $dismissedAt): bool
    {
        $since = self::colleagueSearchAt();

        return $since !== null && ($dismissedAt === null || $dismissedAt->lt($since));
    }

    /**
     * A VERSÃO QUE DESCREVE O ACESSO DO ALUNO À AUTOAVALIAÇÃO JÁ ESTÁ EM VIGOR (0.285.0): há uma data
     * (`lapis.legal.self_assessment_access_effective_from`) e já chegou. Independente de todas as outras datas.
     *
     * SEM ANÚNCIO COM ANTECEDÊNCIA, por decisão: vale no dia em que é publicada, com a faixa uma vez.
     */
    public static function describesSelfAssessmentAccess(): bool
    {
        return self::selfAssessmentAccessAt() !== null;
    }

    /** O instante em que a versão do acesso do aluno à autoavaliação entra em vigor, ou nulo enquanto não vale. */
    public static function selfAssessmentAccessAt(): ?CarbonImmutable
    {
        $at = self::configuredDate('lapis.legal.self_assessment_access_effective_from');

        return $at !== null && $at->lessThanOrEqualTo(self::now()) ? $at : null;
    }

    /** Como pendingPersonalCollaborationNotice(): aviso próprio, para que nenhum cale o outro. */
    public static function pendingSelfAssessmentAccessNotice(?CarbonInterface $dismissedAt): bool
    {
        $since = self::selfAssessmentAccessAt();

        return $since !== null && ($dismissedAt === null || $dismissedAt->lt($since));
    }

    /**
     * A VERSÃO QUE DESCREVE A PARTILHA DE MATERIAIS PEDAGÓGICOS ENTRE UTILIZADORES JÁ ESTÁ EM VIGOR: há uma data
     * (`lapis.legal.material_sharing_effective_from`) e já chegou. Antes disso — ou sem data — os Termos, a Política
     * e o Acordo ficam exatamente como estavam. Independente de todas as outras datas.
     *
     * SEM ANÚNCIO COM ANTECEDÊNCIA, pela razão da colaboração entre contas: a versão descreve uma funcionalidade NOVA
     * E FACULTATIVA, que só trata dados quando um utilizador a usa por iniciativa própria. Na data nada muda para quem
     * não a usa, e quem a usa — ou recebe um convite — encontra os textos já em vigor. A data define-se no mesmo
     * momento em que se liga a funcionalidade, nunca depois.
     */
    public static function describesMaterialSharing(): bool
    {
        return self::materialSharingAt() !== null;
    }

    /** O instante em que a versão da partilha de materiais entra em vigor, ou nulo enquanto não vale. */
    public static function materialSharingAt(): ?CarbonImmutable
    {
        $at = self::configuredDate('lapis.legal.material_sharing_effective_from');

        return $at !== null && $at->lessThanOrEqualTo(self::now()) ? $at : null;
    }

    /** Como pendingPersonalCollaborationNotice(): aviso próprio, para que nenhum cale o outro. */
    public static function pendingMaterialSharingNotice(?CarbonInterface $dismissedAt): bool
    {
        $since = self::materialSharingAt();

        return $since !== null && ($dismissedAt === null || $dismissedAt->lt($since));
    }

    /**
     * A VERSÃO QUE ACRESCENTA OS CONVITES DE PARTILHA A QUEM NÃO TEM CONTA JÁ ESTÁ EM VIGOR: há uma data
     * (`lapis.legal.material_sharing_invitations_effective_from`), já chegou, e a versão da partilha de materiais
     * também está em vigor — esta acrescenta-lhe texto e não faz sentido sem ela. Vale a mais tardia das duas datas:
     * uma data dos convites anterior à da partilha não faz a versão dos convites começar antes. Antes disso os Termos e a Política
     * descrevem só a partilha entre contas existentes. Sem anúncio prévio, pela mesma razão.
     */
    public static function describesMaterialSharingInvitations(): bool
    {
        return self::materialSharingInvitationsAt() !== null;
    }

    /** O instante em que a versão dos convites de partilha entra em vigor, ou nulo enquanto não vale. */
    public static function materialSharingInvitationsAt(): ?CarbonImmutable
    {
        if (! self::describesMaterialSharing()) {
            return null;
        }

        $at = self::configuredDate('lapis.legal.material_sharing_invitations_effective_from');

        if ($at === null || $at->greaterThan(self::now())) {
            return null;
        }

        // Uma data dos convites anterior à da partilha não antecipa nada: os convites valem com a partilha.
        $sharing = self::materialSharingAt();

        return $sharing !== null && $sharing->greaterThan($at) ? $sharing : $at;
    }

    /** Como pendingPersonalCollaborationNotice(): aviso próprio, para que nenhum cale o outro. */
    public static function pendingMaterialSharingInvitationsNotice(?CarbonInterface $dismissedAt): bool
    {
        $since = self::materialSharingInvitationsAt();

        return $since !== null && ($dismissedAt === null || $dismissedAt->lt($since));
    }

    /**
     * A primeira data que a versão da área «Educação Especial e Inclusão» pode ter. Estes textos foram escritos a
     * 2026-12-30 e só podem ser publicados depois de integrados: uma data anterior só pode ser uma data retroativa, e
     * uma data retroativa mudaria o texto de versões já publicadas sem mudar a sua data — sem faixa para quem já a
     * fechou e sem nova aceitação no Ensino Superior. Por isso é ignorada, com um aviso no registo.
     */
    public const SPECIAL_EDUCATION_FIRST_DATE = '2026-12-31';

    /**
     * A VERSÃO QUE DESCREVE A ÁREA «EDUCAÇÃO ESPECIAL E INCLUSÃO» JÁ ESTÁ EM VIGOR: há uma data
     * (`lapis.legal.special_education_effective_from`), posterior à última versão publicada antes destes textos
     * (SPECIAL_EDUCATION_FIRST_DATE), e já chegou. Antes disso — ou sem data, ou com uma data recusada — a Política e
     * o Acordo ficam exatamente como estavam. Independente de todas as outras datas. Os Termos não mudam.
     *
     * SEM ANÚNCIO COM ANTECEDÊNCIA, pela razão da versão que identifica o fornecedor de IA: não introduz um tratamento
     * novo, corrige a descrição de um que já existe (a área está disponível por concessão). Adiar sete dias um texto
     * que diz a verdade, para mostrar entretanto um que não a diz, seria o contrário do que o aviso serve. A faixa
     * aparece no dia em que a versão vale (e outra vez no dia seguinte, ver specialEducationNoticeAt).
     *
     * O que o código não consegue ver: uma data posterior a SPECIAL_EDUCATION_FIRST_DATE mas já passada no momento
     * em que é definida. O procedimento (docs/legal.md) exige que seja definida antes de chegar.
     */
    public static function describesSpecialEducation(): bool
    {
        return self::specialEducationAt() !== null;
    }

    /** O instante em que a versão da área «Educação Especial e Inclusão» entra em vigor, ou nulo enquanto não vale. */
    public static function specialEducationAt(): ?CarbonImmutable
    {
        $at = self::configuredDate('lapis.legal.special_education_effective_from');

        if ($at === null || $at->greaterThan(self::now())) {
            return null;
        }

        if ($at->toDateString() < self::SPECIAL_EDUCATION_FIRST_DATE) {
            // Uma vez por pedido ou job, e não por cada leitura: a página da Política pergunta-o várias vezes.
            $memo = app(PrivacyVersionMemo::class);

            if (! $memo->specialEducationRefusalLogged) {
                $memo->specialEducationRefusalLogged = true;
                Log::warning('lapis.legal.special_education_effective_from ignorada: a data tem de ser posterior à última versão publicada antes destes textos.', [
                    'configured' => $at->toDateString(),
                    'first_valid' => self::SPECIAL_EDUCATION_FIRST_DATE,
                ]);
            }

            return null;
        }

        return $at;
    }

    /**
     * O instante a partir do qual o AVISO da Educação Especial é novo. No dia da data é esse dia (às 00:00); a partir
     * do dia seguinte passa a ser o início desse dia seguinte. Assim, quem fechou a faixa durante o próprio dia — por
     * exemplo a de outra versão, antes de a data ter sido aplicada no servidor — volta a vê-la uma vez no dia seguinte.
     * O custo é que quem a leu e fechou no próprio dia a vê mais uma vez. Só a faixa muda: a versão dos documentos
     * (`effectiveAt`, `documentVersions`) continua a ser a da data.
     */
    public static function specialEducationNoticeAt(): ?CarbonImmutable
    {
        $at = self::specialEducationAt();

        if ($at === null) {
            return null;
        }

        $nextDay = $at->addDay();

        return $nextDay->lessThanOrEqualTo(self::now()) ? $nextDay : $at;
    }

    /** Como pendingPersonalCollaborationNotice(): aviso próprio, para que nenhum cale o outro. */
    public static function pendingSpecialEducationNotice(?CarbonInterface $dismissedAt): bool
    {
        $since = self::specialEducationNoticeAt();

        return $since !== null && ($dismissedAt === null || $dismissedAt->lt($since));
    }

    /**
     * A VERSÃO DOS TERMOS QUE DESCREVE A RENOVAÇÃO DOS MEMBROS FUNDADORES (ADR-0023). A data é a mesma que separa
     * os dois regimes (`billing.founder.legacy_until`): uma só, para o texto nunca dizer outra coisa que o preço.
     * Vale no próprio dia, sem anúncio prévio: acrescenta direitos que já eram oferecidos.
     */
    public static function founderRenewalAt(): ?CarbonImmutable
    {
        $at = FounderStanding::legacyUntil();

        return $at !== null && $at->lessThanOrEqualTo(self::now()) ? $at : null;
    }

    /**
     * A VERSÃO QUE DESCREVE O ENSINO SUPERIOR JÁ ESTÁ EM VIGOR: há textos (`HigherEducationLegalTexts`), há uma data
     * (`lapis.legal.higher_education_effective_from`) e já chegou. ANUNCIADA com antecedência
     * (ADVANCE_NOTICE_DAYS), como a do serviço letivo. Independente das outras datas.
     */
    public static function describesHigherEducation(): bool
    {
        return self::higherEducationAt() !== null;
    }

    /** O instante em que a versão do ensino superior entra em vigor, ou nulo enquanto não vale. */
    public static function higherEducationAt(): ?CarbonImmutable
    {
        $at = self::higherEducationDate();

        return $at !== null && $at->lessThanOrEqualTo(self::now()) ? $at : null;
    }

    /** Como pendingPersonalCollaborationNotice(): aviso próprio, para que nenhum cale o outro. */
    public static function pendingFounderRenewalNotice(?CarbonInterface $dismissedAt): bool
    {
        $since = self::founderRenewalAt();

        return $since !== null && ($dismissedAt === null || $dismissedAt->lt($since));
    }

    /** Como pendingPersonalCollaborationNotice(): aviso próprio, desde o anúncio. */
    public static function pendingHigherEducationNotice(?CarbonInterface $dismissedAt): bool
    {
        $since = self::higherEducationNoticeAt();

        return $since !== null && ($dismissedAt === null || $dismissedAt->lt($since));
    }

    /** Anunciada: dentro dos dias de antecedência e ainda sem estar em vigor. */
    public static function announcesHigherEducation(): bool
    {
        return self::higherEducationNoticeAt() !== null && self::higherEducationAt() === null;
    }

    /** O início do anúncio (data − 7 dias), ou nulo sem data válida ou se ainda não começou. */
    public static function higherEducationNoticeAt(): ?CarbonImmutable
    {
        $at = self::higherEducationDate()?->subDays(self::ADVANCE_NOTICE_DAYS);

        return $at !== null && $at->lessThanOrEqualTo(self::now()) ? $at : null;
    }

    /** A data configurada, válida e exacta — nula enquanto não houver textos, mesmo com data no ambiente. */
    public static function higherEducationDate(): ?CarbonImmutable
    {
        return app(HigherEducationLegalTexts::class)->available()
            ? self::configuredDate('lapis.legal.higher_education_effective_from')
            : null;
    }

    /**
     * AS CONDIÇÕES ESPECÍFICAS DO ENSINO SUPERIOR ESTÃO PUBLICADAS: consultáveis por qualquer pessoa e
     * aplicáveis a quem as aceitar expressamente. Data própria
     * (`lapis.legal.higher_education_conditions_published_on`), SEM antecedência: não mudam nada a quem não
     * adere, e por isso não dependem de ADVANCE_NOTICE_DAYS nem mudam a versão dos documentos gerais. Com os
     * documentos gerais já a descrever o ensino superior, contam como publicadas.
     */
    public static function higherEducationConditionsDate(): ?CarbonImmutable
    {
        if (! app(HigherEducationLegalTexts::class)->available()) {
            return null;
        }

        $at = self::configuredDate('lapis.legal.higher_education_conditions_published_on');

        return $at !== null && $at->lessThanOrEqualTo(self::now()) ? $at : self::higherEducationAt();
    }

    /**
     * A primeira data admissível da versão dos Termos com a Declaração de Responsabilidade do Utilizador: a partir dela,
     * essa versão pode entrar em vigor. Uma data anterior é ignorada, com um aviso no registo, como a da Educação
     * Especial.
     */
    public const TERMS_RESPONSIBILITY_FIRST_DATE = '2027-01-01';

    /**
     * Enquanto verdadeiro, a versão dos Termos com a declaração conta como se não existisse (withoutTermsResponsibility):
     * é assim que se sabe que versões dos documentos vigorariam sem ela, para não voltar a pedir a adesão às condições do
     * Ensino Superior só por causa dela (LegalDocuments::acceptableDocumentVersions).
     */
    private static bool $ignoringTermsResponsibility = false;

    /**
     * A VERSÃO DOS TERMOS COM A DECLARAÇÃO DE RESPONSABILIDADE DO UTILIZADOR JÁ ESTÁ EM VIGOR: há uma data
     * (`lapis.legal.terms_responsibility_effective_from`), não anterior a TERMS_RESPONSIBILITY_FIRST_DATE, e já chegou.
     * A partir dela os Termos têm a secção da declaração, o registo tem uma caixa única e quem já tem conta aceita uma
     * vez (`LegalAcceptance`). A Política muda uma frase (o que se regista da aceitação). Independente das outras datas.
     *
     * ANUNCIADA com antecedência (ADVANCE_NOTICE_DAYS, prática interna; o texto dos Termos não fixa um prazo), como a
     * do ensino superior: o anúncio começa ADVANCE_NOTICE_DAYS antes da data, ou logo que a data é definida, se já
     * estiver mais perto.
     */
    public static function describesTermsResponsibility(): bool
    {
        return self::termsResponsibilityAt() !== null;
    }

    /** O instante em que a versão com a declaração entra em vigor, ou nulo enquanto não vale. */
    public static function termsResponsibilityAt(): ?CarbonImmutable
    {
        $at = self::termsResponsibilityDate();

        return $at !== null && $at->lessThanOrEqualTo(self::now()) ? $at : null;
    }

    /** Anunciada: dentro dos dias de antecedência e ainda sem estar em vigor. */
    public static function announcesTermsResponsibility(): bool
    {
        return self::termsResponsibilityNoticeAt() !== null && self::termsResponsibilityAt() === null;
    }

    /** O início do anúncio (data − 7 dias), ou nulo sem data válida ou se ainda não começou. */
    public static function termsResponsibilityNoticeAt(): ?CarbonImmutable
    {
        $at = self::termsResponsibilityDate()?->subDays(self::ADVANCE_NOTICE_DAYS);

        return $at !== null && $at->lessThanOrEqualTo(self::now()) ? $at : null;
    }

    /**
     * O início do anúncio, só ENQUANTO a versão está anunciada. Na data, a faixa deixa de falar desta versão: quem já
     * tem conta vê o ecrã de reconfirmação (e, se adiar, a faixa própria da aceitação pendente), e aceitar não cala os
     * avisos de outras versões.
     */
    public static function termsResponsibilityAnnouncementAt(): ?CarbonImmutable
    {
        return self::announcesTermsResponsibility() ? self::termsResponsibilityNoticeAt() : null;
    }

    /** Como pendingPersonalCollaborationNotice(): aviso próprio, durante o anúncio, para que nenhum cale o outro. */
    public static function pendingTermsResponsibilityNotice(?CarbonInterface $dismissedAt): bool
    {
        $since = self::termsResponsibilityAnnouncementAt();

        return $since !== null && ($dismissedAt === null || $dismissedAt->lt($since));
    }

    /**
     * A data configurada, válida, exata e não anterior a TERMS_RESPONSIBILITY_FIRST_DATE, já chegada ou não. Uma data
     * anterior é recusada com um aviso no registo (uma vez por pedido ou job).
     */
    public static function termsResponsibilityDate(): ?CarbonImmutable
    {
        if (self::$ignoringTermsResponsibility) {
            return null;
        }

        $at = self::configuredDate('lapis.legal.terms_responsibility_effective_from');

        if ($at === null || $at->toDateString() >= self::TERMS_RESPONSIBILITY_FIRST_DATE) {
            return $at;
        }

        $memo = app(PrivacyVersionMemo::class);

        if (! $memo->termsResponsibilityRefusalLogged) {
            $memo->termsResponsibilityRefusalLogged = true;
            Log::warning('lapis.legal.terms_responsibility_effective_from ignorada: é anterior à primeira data admissível.', [
                'configured' => $at->toDateString(),
                'first_valid' => self::TERMS_RESPONSIBILITY_FIRST_DATE,
            ]);
        }

        return null;
    }

    /**
     * Corre `$callback` como se a versão com a declaração não existisse: as datas e as versões dos documentos são as que
     * vigorariam sem ela. Só para comparar aceitações; nunca para mostrar um documento.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $callback
     * @return TResult
     */
    public static function withoutTermsResponsibility(\Closure $callback): mixed
    {
        $previous = self::$ignoringTermsResponsibility;
        self::$ignoringTermsResponsibility = true;

        try {
            return $callback();
        } finally {
            self::$ignoringTermsResponsibility = $previous;
        }
    }

    /**
     * A primeira data que a versão dos textos da inteligência artificial pode ter: o dia seguinte ao da versão geral do
     * ensino superior (2027-01-04), que estes textos completam (a Google em prestadores anteriores, o mecanismo das
     * transferências na Política). Uma data anterior mudaria versões já publicadas ou anunciadas sem mudar a sua data, ou
     * juntaria textos que se contradizem. Por isso é ignorada, com um aviso no registo.
     */
    public const AI_TEXTS_FIRST_DATE = '2027-01-05';

    /**
     * A VERSÃO QUE ACERTA OS TEXTOS DA INTELIGÊNCIA ARTIFICIAL JÁ ESTÁ EM VIGOR: há uma data
     * (`lapis.legal.ai_texts_effective_from`), não anterior a AI_TEXTS_FIRST_DATE, que já chegou, e as versões que
     * identificam o fornecedor de IA e que descrevem o ensino superior também estão em vigor — esta corrige a secção que
     * a primeira escreveu e parte do que a segunda mudou. Vale a mais tardia das datas, como os convites de partilha. A partir dela a
     * Política descreve só as funcionalidades que podem ser ligadas e o que fica de fora, o Acordo diz que se ativam uma
     * a uma e como se pede que fiquem desligadas numa organização, os Termos dizem que a IA tem limites de utilização, e
     * a lista de subcontratantes completa a entrada da Anthropic. Independente das outras datas.
     *
     * SEM ANÚNCIO COM ANTECEDÊNCIA, pela razão da versão que identifica o fornecedor: não introduz um tratamento novo,
     * corrige a descrição dos que existem (descreve menos do que a versão anterior) e não pede nova aceitação. A faixa
     * aparece no dia em que a versão vale.
     */
    public static function describesAiTexts(): bool
    {
        return self::aiTextsAt() !== null;
    }

    /** O instante em que a versão dos textos da inteligência artificial entra em vigor, ou nulo enquanto não vale. */
    public static function aiTextsAt(): ?CarbonImmutable
    {
        if (! self::describesAiProvider() || ! self::describesHigherEducation()) {
            return null;
        }

        $at = self::configuredDate('lapis.legal.ai_texts_effective_from');

        if ($at === null || $at->greaterThan(self::now())) {
            return null;
        }

        if ($at->toDateString() < self::AI_TEXTS_FIRST_DATE) {
            // Uma vez por pedido ou job, e não por cada leitura: a página da Política pergunta-o várias vezes.
            $memo = app(PrivacyVersionMemo::class);

            if (! $memo->aiTextsRefusalLogged) {
                $memo->aiTextsRefusalLogged = true;
                Log::warning('lapis.legal.ai_texts_effective_from ignorada: é anterior à primeira data admissível.', [
                    'configured' => $at->toDateString(),
                    'first_valid' => self::AI_TEXTS_FIRST_DATE,
                ]);
            }

            return null;
        }

        // Uma data anterior à do ensino superior não antecipa nada: estes textos valem com essa versão.
        $higherEducation = self::higherEducationAt();

        return $higherEducation !== null && $higherEducation->greaterThan($at) ? $higherEducation : $at;
    }

    /** Como pendingPersonalCollaborationNotice(): aviso próprio, para que nenhum cale o outro. */
    public static function pendingAiTextsNotice(?CarbonInterface $dismissedAt): bool
    {
        $since = self::aiTextsAt();

        return $since !== null && ($dismissedAt === null || $dismissedAt->lt($since));
    }

    /** Uma data de configuração (AAAA-MM-DD), válida e exacta, ou nulo. */
    private static function configuredDate(string $key): ?CarbonImmutable
    {
        $configured = config($key);

        return is_string($configured) ? self::dayStart($configured) : null;
    }

    /**
     * O instante em que se lê, enquanto se constrói uma versão por data (asOf). Nulo fora disso: vale o relógio.
     */
    private static ?CarbonImmutable $asOf = null;

    /**
     * Corre `$callback` como se fosse `$instant`: as datas configuradas e a ativação das métricas contam só se já tiverem
     * chegado nesse instante, com o código e a configuração de agora. É assim que se lê uma versão por data
     * (`LegalVersions`) e a versão anunciada (`?versao=proxima`). EXCEÇÃO: as datas escritas à mão (`terms_`, `privacy_`
     * e `processing_effective_from`) não dependem do relógio — são a base de cada documento —, e por isso
     * `LegalVersions` não reconstrói nada anterior a elas. Só para construir documentos; nunca para decidir o que vale
     * agora.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $callback
     * @return TResult
     */
    public static function asOf(CarbonImmutable $instant, \Closure $callback): mixed
    {
        $previous = self::$asOf;
        self::$asOf = $instant->setTimezone((string) config('app.timezone'));

        try {
            return $callback();
        } finally {
            self::$asOf = $previous;
        }
    }

    /** O início de um dia (AAAA-MM-DD) em Lisboa, ou nulo se não for uma data válida e exata. */
    public static function dayStart(string $date): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return null;
        }

        try {
            $at = CarbonImmutable::createFromFormat('Y-m-d', $date, (string) config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }

        if ($at->toDateString() !== $date) {
            return null;
        }

        return $at->startOfDay();
    }

    private static function now(): CarbonImmutable
    {
        return self::$asOf ?? CarbonImmutable::now((string) config('app.timezone'));
    }

    /** A data (AAAA-MM-DD) que a página mostra como «em vigor desde». */
    public static function effectiveDate(): string
    {
        return self::effectiveAt()?->toDateString() ?? '';
    }

    /** As métricas de utilização já estiveram ativas alguma vez (e por isso a Política descreve-as). */
    public static function describesUsageMetrics(): bool
    {
        return self::usageMetricsActivatedAt() !== null;
    }

    /**
     * A versão em vigor é a que a ativação das métricas criou — o aviso não
     * bloqueante diz isso mesmo, e não a novidade de uma versão anterior.
     */
    public static function latestChangeIsUsageMetrics(): bool
    {
        return self::latestChange() === 'usage_metrics';
    }

    private static function writtenAt(): ?CarbonImmutable
    {
        $configured = config('lapis.legal.privacy_effective_from');

        return is_string($configured) && $configured !== ''
            ? CarbonImmutable::parse($configured, (string) config('app.timezone'))->startOfDay()
            : null;
    }

    /**
     * Lida UMA vez por pedido (ou por job): o aviso não bloqueante pergunta-o em
     * cada resposta Inertia, e a página da Política fá-lo meia dúzia de vezes.
     * A memória é `scoped` — nunca do processo —, por isso uma ativação a meio
     * da vida de um worker conta no job seguinte.
     */
    private static function usageMetricsActivatedAt(): ?CarbonImmutable
    {
        $at = self::usageMetricsActivation();

        // A ativação é sempre passada no relógio real; numa versão lida por data (asOf) anterior a ela, ainda não existia.
        return $at !== null && $at->lessThanOrEqualTo(self::now()) ? $at : null;
    }

    /**
     * O instante da primeira ativação das métricas, qualquer que seja o relógio: também ele começa uma versão da Política
     * (LegalVersions conta-o entre os dias em que uma versão pode começar).
     */
    public static function usageMetricsActivation(): ?CarbonImmutable
    {
        $memo = app(PrivacyVersionMemo::class);

        if (! $memo->resolved) {
            $memo->activatedAt = UsageCoverage::firstActivation();
            $memo->resolved = true;
        }

        return $memo->activatedAt;
    }
}
