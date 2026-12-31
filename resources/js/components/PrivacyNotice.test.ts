import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import PrivacyNotice from './PrivacyNotice.vue';

const mocks = vi.hoisted(() => ({
    auth: {} as Record<string, unknown>,
}));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { auth: mocks.auth } }),
    router: { post: vi.fn() },
}));

const wrappers: VueWrapper[] = [];

function mountWith(auth: Record<string, unknown>) {
    mocks.auth = auth;
    const wrapper = mount(PrivacyNotice, { attachTo: document.body });
    wrappers.push(wrapper);

    return wrapper;
}

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
});

describe('PrivacyNotice', () => {
    it('shows nothing when the server says so', () => {
        expect(mountWith({ should_see_privacy_notice: false }).text()).toBe('');
    });

    it('keeps the earlier text for an earlier version', () => {
        const text = mountWith({ should_see_privacy_notice: true, privacy_notice_topic: 'general' }).text();

        expect(text).toContain('novos canais de contacto e suporte');
        expect(text).not.toContain('métricas de utilização');
    });

    it('announces the usage metrics with the proposed objection notice and a way to the setting', () => {
        const wrapper = mountWith({ should_see_privacy_notice: true, privacy_notice_topic: 'usage_metrics' });
        const text = wrapper.text();

        expect(text).toContain(
            'Pode opor-se à recolha de métricas de utilização nas definições da sua conta. Ao fazê-lo, a recolha é interrompida e as métricas associadas à sua conta são eliminadas, sem afetar o acesso às funcionalidades do Lapispro.',
        );
        expect(text).not.toContain('novos canais de contacto');
        expect(wrapper.find('a[href="/settings/profile#metricas-de-utilizacao"]').exists()).toBe(true);
    });

    it('announces the version that names the AI provider with its own message', () => {
        const wrapper = mountWith({ should_see_privacy_notice: true, privacy_notice_topic: 'ai_provider' });
        const text = wrapper.text();

        expect(text).toContain('Atualizámos a Política de Privacidade e o Acordo de Tratamento de Dados');
        expect(text).toContain('funcionalidades de inteligência artificial');
        expect(text).toContain('lista de subcontratantes');
        // Tecnologicamente neutra: o fornecedor só é nomeado na lista.
        expect(text).not.toContain('Google');
        expect(text).not.toContain('Gemini');
        expect(wrapper.find('a[href="/subcontratantes"]').exists()).toBe(true);
        expect(text).not.toContain('novos canais de contacto');
        expect(text).not.toContain('aulas não realizadas');
        expect(wrapper.find('[data-test="privacy-notice-ai-provider"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/privacidade"]').exists()).toBe(true);
    });

    it('announces the second AI provider in advance, with the date and the coming text', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'ai_second_provider',
            privacy_notice_ai: { usage_records: false, second_provider: { effective_from: '2026-12-20', in_force: false } },
        });
        const text = wrapper.text().replace(/\s+/g, ' ');

        expect(text).toContain('A partir de 20 de dezembro de 2026, passa a haver mais um prestador de inteligência artificial');
        expect(text).not.toContain('Atualizámos');
        expect(text).not.toContain('Anthropic');
        expect(text).not.toContain('Claude');
        expect(wrapper.find('a[href="/subcontratantes?versao=proxima"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/privacidade?versao=proxima"]').text()).toBe('Ler a nova versão');
        expect(wrapper.find('a[href="/privacidade"]').exists()).toBe(false);
    });

    it('announces the second AI provider version in force', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'ai_second_provider',
            privacy_notice_ai: { usage_records: false, second_provider: { effective_from: '2026-12-20', in_force: true } },
        });
        const text = wrapper.text().replace(/\s+/g, ' ');

        expect(text).toContain('mais um prestador de inteligência artificial na lista de subcontratantes');
        expect(text).not.toContain('registos de utilização');
        expect(text).not.toContain('novos canais de contacto');
        expect(wrapper.find('a[href="/subcontratantes"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/privacidade"]').exists()).toBe(true);
    });

    it('announces the AI usage records without mentioning a new provider', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'ai_usage_records',
            privacy_notice_ai: { usage_records: true, second_provider: null },
        });
        const text = wrapper.text().replace(/\s+/g, ' ');

        expect(text).toContain('registos de utilização da inteligência artificial');
        expect(text).not.toContain('prestador');
        expect(text).not.toContain('novos canais de contacto');
        expect(wrapper.find('a[href="/privacidade"]').exists()).toBe(true);
    });

    it('keeps both AI notices when both are still unread', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'ai_usage_records',
            privacy_notice_ai: { usage_records: true, second_provider: { effective_from: '2026-12-20', in_force: false } },
        });

        expect(wrapper.find('[data-test="privacy-notice-ai-usage-records"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="privacy-notice-ai-second-provider-upcoming"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/privacidade"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/privacidade?versao=proxima"]').exists()).toBe(true);
    });

    it('announces the commercial terms version, linking the Terms and the Policy', () => {
        const wrapper = mountWith({ should_see_privacy_notice: true, privacy_notice_topic: 'commercial_terms' });
        const text = wrapper.text().replace(/\s+/g, ' ');

        expect(text).toContain(
            'Atualizámos os Termos de Utilização e a Política de Privacidade: os Termos descrevem agora as condições de subscrição, pagamento e faturação e os direitos dos consumidores, e a Política passa a indicar os dados de faturação.',
        );
        expect(text).not.toContain('novos canais de contacto');
        expect(wrapper.find('[data-test="privacy-notice-commercial-terms"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/termos"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/privacidade"]').exists()).toBe(true);
    });

    it('announces the lesson service version with its own message, linking both documents it changed', () => {
        const wrapper = mountWith({ should_see_privacy_notice: true, privacy_notice_topic: 'lesson_service' });
        const text = wrapper.text();

        expect(text).toContain('Atualizámos a Política de Privacidade e o Acordo de Tratamento de Dados');
        expect(text).toContain('aulas não realizadas');
        expect(text).not.toContain('novos canais de contacto');
        expect(text).not.toContain('métricas de utilização');
        expect(wrapper.find('[data-test="privacy-notice-lesson-service"]').exists()).toBe(true);
    });

    it('announces the lesson service version in advance, with the date and a way to read the coming text', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'lesson_service',
            privacy_notice_lesson_service: { effective_from: '2026-11-10', in_force: false },
        });
        const text = wrapper.text();

        expect(text).toContain('A partir de 10 de novembro de 2026');
        expect(text).not.toContain('Atualizámos');
        expect(wrapper.find('[data-test="privacy-notice-lesson-service-upcoming"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/privacidade?versao=proxima"]').text()).toBe('Ler a nova versão');

        const inForce = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'lesson_service',
            privacy_notice_lesson_service: { effective_from: '2026-11-10', in_force: true },
        });
        expect(inForce.text()).toContain('Atualizámos a Política de Privacidade e o Acordo');
        expect(inForce.find('a[href="/privacidade"]').exists()).toBe(true);
    });

    /** DESIGN.md: alvos tácteis ≥ 44 px. No telemóvel o botão cresce; a partir de `sm` volta ao tamanho de sempre. */
    it('gives «Fechar» a touch target of at least 44 px on a phone, and its usual size from sm up', () => {
        const button = mountWith({ should_see_privacy_notice: true, privacy_notice_topic: 'general' }).find('[data-test="privacy-notice-dismiss"]');
        const classes = button.classes();

        expect(button.text()).toBe('Fechar');
        expect(classes).toEqual(expect.arrayContaining(['min-h-11', 'min-w-11', 'sm:min-h-0', 'sm:min-w-0']));
    });

    it('announces the student self-assessment access version, linking the Policy and the Terms', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'self_assessment_access',
            privacy_notice_self_assessment_access: true,
        });
        const text = wrapper.text().replace(/\s+/g, ' ');

        expect(text).toContain('acesso temporário do aluno à sua autoavaliação');
        expect(text).not.toContain('novos canais de contacto');
        expect(wrapper.find('a[href="/privacidade"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/termos"]').exists()).toBe(true);
    });

    it('announces the material sharing version with its own message and both documents', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'material_sharing',
            privacy_notice_material_sharing: true,
        });
        const text = wrapper.text().replace(/\s+/g, ' ');

        expect(text).toContain('descrevem agora a partilha de materiais pedagógicos');
        expect(text).toContain('sem os dados registados sobre os alunos');
        expect(text).not.toContain('nunca dados de alunos');
        expect(text).not.toContain('novos canais de contacto');
        expect(wrapper.find('a[href="/privacidade"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/termos"]').exists()).toBe(true);
    });

    it('announces the material sharing invitations version beside the sharing one', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'material_sharing_invitations',
            privacy_notice_material_sharing: true,
            privacy_notice_material_sharing_invitations: true,
        });
        const text = wrapper.text().replace(/\s+/g, ' ');

        expect(text).toContain('convites de partilha de materiais a quem ainda não tem conta');
        expect(wrapper.find('[data-test="privacy-notice-material-sharing"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/termos"]').exists()).toBe(true);
        expect(text).not.toContain('novos canais de contacto');
    });

    it('keeps the material sharing notice beside the personal collaboration one', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'material_sharing',
            privacy_notice_material_sharing: true,
            privacy_notice_personal_collaboration: true,
        });

        expect(wrapper.find('[data-test="privacy-notice-material-sharing"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="privacy-notice-personal-collaboration"]').exists()).toBe(true);
    });

    it('announces the personal collaboration version with its own message and both documents', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'personal_collaboration',
            privacy_notice_personal_collaboration: true,
        });
        const text = wrapper.text();

        expect(text).toContain('descrevem agora a colaboração entre contas');
        expect(text).not.toContain('novos canais de contacto');
        expect(wrapper.find('a[href="/privacidade"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/termos"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="privacy-notice-dismiss"]').exists()).toBe(true);
    });

    it('keeps the AI notices beside the personal collaboration one, whichever is the latest', () => {
        const latestIsCollaboration = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'personal_collaboration',
            privacy_notice_personal_collaboration: true,
            privacy_notice_ai: { usage_records: true, second_provider: { effective_from: '2026-12-28', in_force: false } },
        });

        expect(latestIsCollaboration.find('[data-test="privacy-notice-personal-collaboration"]').exists()).toBe(true);
        expect(latestIsCollaboration.find('[data-test="privacy-notice-ai-usage-records"]').exists()).toBe(true);
        expect(latestIsCollaboration.find('[data-test="privacy-notice-ai-second-provider-upcoming"]').exists()).toBe(true);
        expect(latestIsCollaboration.find('a[href="/privacidade?versao=proxima"]').exists()).toBe(true);
        expect(latestIsCollaboration.find('a[href="/privacidade"]').exists()).toBe(true);

        const latestIsAi = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'ai_second_provider',
            privacy_notice_personal_collaboration: true,
            privacy_notice_ai: { usage_records: false, second_provider: { effective_from: '2026-12-28', in_force: false } },
        });

        expect(latestIsAi.find('[data-test="privacy-notice-personal-collaboration"]').exists()).toBe(true);
        expect(latestIsAi.find('[data-test="privacy-notice-ai-second-provider-upcoming"]').exists()).toBe(true);
        // Há uma versão em vigor para ler (a da colaboração): a ligação à Política atual também aparece.
        expect(latestIsAi.find('a[href="/privacidade"]').exists()).toBe(true);
        expect(latestIsAi.text()).not.toContain('novos canais de contacto');
    });

    it('announces the search for colleagues by name with its own message and both documents', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'colleague_search',
            privacy_notice_colleague_search: true,
        });

        expect(wrapper.text()).toContain('a pesquisa de colegas pelo nome');
        expect(wrapper.text()).toContain('sem que o permita');
        expect(wrapper.text()).not.toContain('novos canais de contacto');
        expect(wrapper.find('a[href="/privacidade"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/termos"]').exists()).toBe(true);
    });

    it.each([
        [false, false, 'a Google passa a prestadores anteriores.', '/subcontratantes?versao=proxima'],
        [false, true, 'a Google passa a prestadores anteriores e a lista passa a indicar a Anthropic como prestador de IA.', '/subcontratantes?versao=proxima'],
        [true, false, 'a Google passou a prestadores anteriores.', '/subcontratantes'],
    ])('says what the higher education version changes in the subprocessor list (in force %s, adds %s)', (inForce, adds, sentence, href) => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'higher_education',
            privacy_notice_higher_education: { effective_from: '2027-01-04', in_force: inForce, google_retired: true, adds_anthropic: adds },
        });

        expect(wrapper.text().replace(/\s+/g, ' ').replace(/ \./g, '.')).toContain(sentence);
        expect(wrapper.find(`a[href="${href}"]`).exists()).toBe(true);
    });

    it('keeps the higher education notice when the founder terms are the latest change', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'founder_renewal',
            privacy_notice_founder_renewal: true,
            privacy_notice_higher_education_pending: true,
            privacy_notice_higher_education: { effective_from: '2027-01-04', in_force: false },
        });

        expect(wrapper.find('[data-test="privacy-notice-higher-education"]').text()).toContain('passam a descrever o ensino superior');
        expect(wrapper.find('[data-test="privacy-notice-founder-renewal"]').text()).toContain('renovação dos Membros Fundadores');
        expect(wrapper.find('a[href="/termos"]').exists()).toBe(true);
    });

    it('says only what changed for the founder terms, without the policy', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'founder_renewal',
            privacy_notice_founder_renewal: true,
            privacy_notice_higher_education: { effective_from: '2027-01-04', in_force: true },
        });

        expect(wrapper.find('[data-test="privacy-notice-higher-education"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('canais de contacto');
        expect(wrapper.find('a[href="/privacidade"]').exists()).toBe(false);
        expect(wrapper.find('a[href="/termos"]').exists()).toBe(true);
    });

    it('says the special education version changed the policy and the agreement, without the terms', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'special_education',
            privacy_notice_special_education: true,
        });

        const notice = wrapper.find('[data-test="privacy-notice-special-education"]');

        expect(notice.exists()).toBe(true);
        expect(notice.text()).toContain('Educação Especial e Inclusão');
        expect(notice.text()).toContain('Acordo de Tratamento de Dados');
        expect(wrapper.text()).not.toContain('canais de contacto');
        expect(wrapper.find('a[href="/privacidade"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/termos"]').exists()).toBe(false);
    });

    it('says, in the special education notice, that technical access does not show the area', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'special_education',
            privacy_notice_special_education: true,
        });

        // O reforço da versão: o que o servidor faz numa sessão de suporte (EnforceSupportSessionReservedAreas).
        expect(wrapper.find('[data-test="privacy-notice-special-education-support"]').text()).toBe(
            'Durante um acesso técnico da nossa equipa, o conteúdo da área não é mostrado, exportado, impresso nem descarregado.',
        );
    });

    it('does not show the technical access note without the special education version', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'material_sharing',
            privacy_notice_material_sharing: true,
        });

        expect(wrapper.find('[data-test="privacy-notice-special-education-support"]').exists()).toBe(false);
    });

    it('keeps the special education notice when a later version is the latest change', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'founder_renewal',
            privacy_notice_founder_renewal: true,
            privacy_notice_special_education: true,
        });

        expect(wrapper.find('[data-test="privacy-notice-special-education"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="privacy-notice-founder-renewal"]').exists()).toBe(true);
        // A Política mudou com a Educação Especial: a ligação fica, mesmo sendo os Termos a alteração mais recente.
        expect(wrapper.find('a[href="/privacidade"]').exists()).toBe(true);
    });

    it('says the AI texts version changed the three documents, linking the policy and the terms', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'ai_texts',
            privacy_notice_ai_texts: true,
        });

        expect(wrapper.find('[data-test="privacy-notice-ai-texts"]').text()).toBe(
            'Atualizámos a Política de Privacidade, o Acordo de Tratamento de Dados, os Termos de Utilização e a lista de subcontratantes sobre a inteligência artificial: dizem com mais exatidão o que é enviado, que cada funcionalidade é ativada à parte e que a sua utilização tem limites.',
        );
        expect(wrapper.text()).not.toContain('canais de contacto');
        expect(wrapper.find('a[href="/privacidade"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/termos"]').exists()).toBe(true);
    });

    it('keeps the AI texts notice beside the special education one', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'ai_texts',
            privacy_notice_ai_texts: true,
            privacy_notice_special_education: true,
        });

        expect(wrapper.find('[data-test="privacy-notice-ai-texts"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="privacy-notice-special-education"]').exists()).toBe(true);
    });

    it('does not show the AI texts notice without the version', () => {
        const wrapper = mountWith({
            should_see_privacy_notice: true,
            privacy_notice_topic: 'special_education',
            privacy_notice_special_education: true,
        });

        expect(wrapper.find('[data-test="privacy-notice-ai-texts"]').exists()).toBe(false);
    });
});
