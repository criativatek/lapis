import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import InstrumentForm from './InstrumentForm.vue';

// Every mounted form listens on `window`; leaving one behind would answer another test's beforeunload.
enableAutoUnmount(afterEach);

type BeforeHandler = (event: { detail: { visit: Record<string, unknown> } }) => boolean | void;

const inertia = vi.hoisted(() => ({
    submit: vi.fn(),
    defaults: vi.fn(),
    payload: null as Record<string, unknown> | null,
    beforeHandlers: [] as unknown[],
    stopListening: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            transform(callback: (value: Record<string, unknown>) => Record<string, unknown>) {
                inertia.payload = callback(form);

                return form;
            },
            submit: inertia.submit,
            defaults: inertia.defaults,
        });

        return form;
    },
    router: {
        on: (_event: string, handler: unknown) => {
            inertia.beforeHandlers.push(handler);

            return inertia.stopListening;
        },
    },
    usePage: () => ({ props: { auth: { user: { id: 1 }, organization: { ulid: 'org' } } } }),
}));

function mountForm(extra: Record<string, unknown> = {}) {
    return mount(InstrumentForm, {
        props: {
            schoolClass: { ulid: 'class-a', label: '7.º A' },
            periods: [{ id: 3, label: '1.º período' }],
            types: [{ id: 5, label: 'Teste', default_purpose: 'summative' }],
            domains: [{ id: 7, label: 'Conhecimento' }],
            submitUrl: '/classes/class-a/instruments',
            method: 'post' as const,
            defaultAcademicPeriodId: 3,
            ...extra,
        },
    });
}

function modeButton(wrapper: ReturnType<typeof mountForm>, label: string) {
    return wrapper.findAll('button').find((button) => button.text().includes(label))!;
}

describe('InstrumentForm creation modes', () => {
    beforeEach(() => {
        inertia.submit.mockReset();
        inertia.defaults.mockReset();
        inertia.stopListening.mockReset();
        inertia.beforeHandlers.length = 0;
    });

    it('returns from simple to advanced and back when the structure remains compatible', async () => {
        const wrapper = mountForm();

        await wrapper.get('input[type="checkbox"]').setValue(true);
        await modeButton(wrapper, 'Criação avançada').trigger('click');

        expect(wrapper.find('#title').exists()).toBe(true);
        expect(modeButton(wrapper, 'Criação simples').attributes('disabled')).toBeUndefined();

        await modeButton(wrapper, 'Criação simples').trigger('click');

        expect(wrapper.find('#quick-title').exists()).toBe(true);
    });

    it('preserves common data throughout the mode cycle', async () => {
        const wrapper = mountForm();

        await wrapper.get('#quick-title').setValue('Teste de leitura');
        await wrapper.get('#quick-instrument-type').setValue('5');
        await wrapper.get('#quick-applied-on').setValue('2026-09-18');
        await wrapper.get('#quick-period').setValue('3');
        await wrapper.get('#quick-total-points').setValue('80');
        await wrapper.get('input[type="checkbox"]').setValue(true);
        await modeButton(wrapper, 'Criação avançada').trigger('click');

        expect((wrapper.get('#title').element as HTMLInputElement).value).toBe('Teste de leitura');
        expect((wrapper.get('#instrument_type_id').element as HTMLSelectElement).value).toBe('5');
        expect((wrapper.get('#applied_on').element as HTMLInputElement).value).toBe('2026-09-18');
        expect((wrapper.get('#academic_period_id').element as HTMLSelectElement).value).toBe('3');
        expect((wrapper.get('#total_points').element as HTMLInputElement).value).toBe('80');

        await wrapper.get('#purpose').setValue('formative');
        await modeButton(wrapper, 'Criação simples').trigger('click');
        await modeButton(wrapper, 'Criação avançada').trigger('click');

        expect((wrapper.get('#title').element as HTMLInputElement).value).toBe('Teste de leitura');
        expect((wrapper.get('#purpose').element as HTMLSelectElement).value).toBe('formative');
        expect((wrapper.get('#total_points').element as HTMLInputElement).value).toBe('80');
    });

    it('never submits merely by changing creation mode', async () => {
        const wrapper = mountForm();

        await wrapper.get('input[type="checkbox"]').setValue(true);
        await modeButton(wrapper, 'Criação avançada').trigger('click');
        await modeButton(wrapper, 'Criação simples').trigger('click');

        expect(inertia.submit).not.toHaveBeenCalled();
    });

    /**
     * The scenario the four tests above all happen to avoid: each of them ticks
     * a domain BEFORE leaving simple mode, which runs the quick-mode watcher
     * that fills `item.domains`. A brand-new instrument starts with no domain
     * ticked and `domains: []`, and nothing gates the mode switch on picking
     * one first — so the way back used to be closed before the teacher had
     * built anything at all.
     */
    it('returns to simple mode when no domain has been picked yet', async () => {
        const wrapper = mountForm();

        await modeButton(wrapper, 'Criação avançada').trigger('click');

        expect(wrapper.find('#title').exists()).toBe(true);

        const simpleButton = modeButton(wrapper, 'Criação simples');
        expect(simpleButton.attributes('disabled')).toBeUndefined();

        await simpleButton.trigger('click');

        expect(wrapper.find('#quick-title').exists()).toBe(true);
        expect(inertia.submit).not.toHaveBeenCalled();
    });

    it('offers the way back immediately, before advanced mode is even entered', () => {
        const wrapper = mountForm();

        expect(modeButton(wrapper, 'Criação simples').attributes('disabled')).toBeUndefined();
    });

    it('keeps the common fields through a mode round trip with no domain picked', async () => {
        const wrapper = mountForm();

        await wrapper.get('#quick-title').setValue('Ficha sem domínio');
        await wrapper.get('#quick-total-points').setValue('60');
        await modeButton(wrapper, 'Criação avançada').trigger('click');
        await modeButton(wrapper, 'Criação simples').trigger('click');

        expect((wrapper.get('#quick-title').element as HTMLInputElement).value).toBe('Ficha sem domínio');
        expect((wrapper.get('#quick-total-points').element as HTMLInputElement).value).toBe('60');
    });

    /**
     * Structural incompatibility must still block the return — the fix only
     * stopped an incomplete form from being mistaken for an incompatible one.
     */
    it('still blocks the return when a second group was created in advanced mode', async () => {
        const wrapper = mountForm();

        await modeButton(wrapper, 'Criação avançada').trigger('click');
        await modeButton(wrapper, 'Organizar por grupos/secções').trigger('click');
        await modeButton(wrapper, 'Adicionar grupo/secção').trigger('click');

        const simpleButton = modeButton(wrapper, 'Criação simples');

        expect(simpleButton.attributes('disabled')).toBeDefined();
        expect(simpleButton.attributes('title')).toBe(
            'A configuração avançada já contém dados que ficariam ocultos.',
        );

        await simpleButton.trigger('click');

        expect(wrapper.find('#title').exists()).toBe(true);
        expect(inertia.submit).not.toHaveBeenCalled();
    });

    it('still blocks the return when a question code was changed and no domain was picked either', async () => {
        const wrapper = mountForm();

        await modeButton(wrapper, 'Criação avançada').trigger('click');
        await wrapper.get('input[placeholder="Ex.: Q1"]').setValue('Parte A');

        expect(modeButton(wrapper, 'Criação simples').attributes('disabled')).toBeDefined();
    });

    it('keeps an incompatible advanced question intact and prevents returning to simple mode', async () => {
        const wrapper = mountForm();

        await wrapper.get('input[type="checkbox"]').setValue(true);
        await modeButton(wrapper, 'Criação avançada').trigger('click');

        const questionCode = wrapper.get('input[placeholder="Ex.: Q1"]');
        await questionCode.setValue('Parte A');

        const simpleButton = modeButton(wrapper, 'Criação simples');
        expect(simpleButton.attributes('disabled')).toBeDefined();
        expect(simpleButton.attributes('title')).toBe(
            'A configuração avançada já contém dados que ficariam ocultos.',
        );

        await simpleButton.trigger('click');

        expect(wrapper.find('#title').exists()).toBe(true);
        expect((questionCode.element as HTMLInputElement).value).toBe('Parte A');
        expect(inertia.submit).not.toHaveBeenCalled();
    });
});

describe('InstrumentForm diagnostic purpose never counts', () => {
    beforeEach(() => {
        inertia.submit.mockReset();
        inertia.defaults.mockReset();
        inertia.stopListening.mockReset();
        inertia.beforeHandlers.length = 0;
    });

    it('hides the "Conta para a classificação" checkbox and shows the message for a diagnostic purpose', async () => {
        const wrapper = mountForm();
        await modeButton(wrapper, 'Criação avançada').trigger('click');

        await wrapper.get('#purpose').setValue('diagnostic');

        expect(wrapper.text()).toContain(
            'Os instrumentos de avaliação diagnóstica não contribuem para as médias classificativas.',
        );
        expect(wrapper.text()).not.toContain('Conta para a classificação');
    });

    it('shows the checkbox for a non-diagnostic purpose', async () => {
        const wrapper = mountForm();
        await modeButton(wrapper, 'Criação avançada').trigger('click');

        await wrapper.get('#purpose').setValue('formative');

        expect(wrapper.text()).toContain('Conta para a classificação');
        expect(wrapper.text()).not.toContain(
            'Os instrumentos de avaliação diagnóstica não contribuem para as médias classificativas.',
        );
    });

    function countsCheckbox(wrapper: ReturnType<typeof mountForm>) {
        return wrapper
            .findAll('input[type="checkbox"]')
            .find((input) => input.element.closest('label')?.textContent?.includes('Conta para a classificação'));
    }

    it('unticks counts_toward_classification when purpose becomes diagnostic', async () => {
        const wrapper = mountForm();
        await modeButton(wrapper, 'Criação avançada').trigger('click');

        await wrapper.get('#purpose').setValue('formative');
        await countsCheckbox(wrapper)!.setValue(true);
        expect((countsCheckbox(wrapper)!.element as HTMLInputElement).checked).toBe(true);

        await wrapper.get('#purpose').setValue('diagnostic');

        // The checkbox is no longer rendered for a diagnostic purpose; going
        // back to a countable purpose must show it unticked, never restored.
        await wrapper.get('#purpose').setValue('formative');
        expect((countsCheckbox(wrapper)!.element as HTMLInputElement).checked).toBe(false);
    });

    it('does not restore counts_toward_classification to true when leaving diagnostic', async () => {
        const wrapper = mountForm();
        await modeButton(wrapper, 'Criação avançada').trigger('click');

        await wrapper.get('#purpose').setValue('diagnostic');
        expect(countsCheckbox(wrapper)).toBeUndefined();

        await wrapper.get('#purpose').setValue('summative');

        expect((countsCheckbox(wrapper)!.element as HTMLInputElement).checked).toBe(false);
    });
});

describe('InstrumentForm import in simple mode', () => {
    const domains = [
        { id: 7, label: 'Oralidade' },
        { id: 8, label: 'Leitura' },
    ];

    function source() {
        const item = (n: number, label: string, domainId: number | null = 7) => ({
            ulid: `src-q${n}`,
            has_criterion_note: false,
            group_index: 0,
            code: `Q${n}`,
            label,
            points_possible: 15,
            is_bonus: false,
            domains: domainId === null ? [] : [{ domain_id: domainId, allocation_percent: 100 }],
        });

        return {
            ulid: 'src-1',
            title: 'Apresentações orais - Tema',
            class_label: '7.º A',
            applied_on: '2026-10-01',
            total_points: 45,
            allow_bonus: false,
            items: [
                { ...item(1, 'Gestualidade'), points_possible: 10 },
                item(2, 'Postura'),
                { ...item(3, 'Voz'), points_possible: 20 },
            ],
        };
    }

    function mountWith(instrument: ReturnType<typeof source>) {
        return mountForm({ domains, importableInstruments: [instrument] });
    }

    async function importIt(wrapper: ReturnType<typeof mountForm>) {
        await wrapper.get('[data-testid="import-select"]').setValue('src-1');
        await modeButton(wrapper, 'Importar questões').trigger('click');
    }

    type FormState = { items: { label: string; points_possible: number }[] };

    function formState(wrapper: ReturnType<typeof mountForm>): FormState {
        return (wrapper.vm as unknown as { $: { setupState: { form: FormState } } }).$.setupState.form;
    }

    beforeEach(() => {
        inertia.submit.mockReset();
        inertia.defaults.mockReset();
        inertia.stopListening.mockReset();
        inertia.beforeHandlers.length = 0;
    });

    it('shows the import box in simple mode', () => {
        const wrapper = mountWith(source());

        expect(wrapper.find('#quick-title').exists()).toBe(true);
        expect(wrapper.find('[data-testid="import-box"]').exists()).toBe(true);
    });

    it('hides the import box when there is nothing to import', () => {
        const wrapper = mountForm({ domains });

        expect(wrapper.find('[data-testid="import-box"]').exists()).toBe(false);
    });

    it('keeps simple mode with the imported points and contents untouched', async () => {
        const wrapper = mountWith(source());
        await importIt(wrapper);

        expect(wrapper.find('#quick-title').exists()).toBe(true);
        expect((wrapper.get('#quick-title').element as HTMLInputElement).value).toBe('Apresentações orais - Tema');
        expect(wrapper.find('[data-testid="import-note"]').exists()).toBe(false);

        const domainBoxes = wrapper.findAll('input[type="checkbox"]');
        expect((domainBoxes[0].element as HTMLInputElement).checked).toBe(true);
        expect((domainBoxes[1].element as HTMLInputElement).checked).toBe(false);

        const contents = wrapper.findAll('input[placeholder="Conteúdo ou aprendizagem (opcional)"]');
        expect(contents.map((input) => (input.element as HTMLInputElement).value)).toEqual([
            'Gestualidade',
            'Postura',
            'Voz',
        ]);
        expect(contents[0].attributes('aria-label')).toBe('Conteúdo avaliado em Q1');
        expect(formState(wrapper).items.map((item) => Number(item.points_possible))).toEqual([10, 15, 20]);
        expect(wrapper.text()).toContain('45 / 45');
    });

    it('submits the content label of each question from simple mode', async () => {
        const wrapper = mountWith(source());
        await importIt(wrapper);
        await wrapper.get('form').trigger('submit');

        expect(inertia.submit).toHaveBeenCalledTimes(1);
        expect(formState(wrapper).items.map((item) => item.label)).toEqual(['Gestualidade', 'Postura', 'Voz']);
    });

    it('offers the contents already used as suggestions on every question (P8.1)', async () => {
        const wrapper = mountForm({ domains, importableInstruments: [source()], contentSuggestions: ['Frações', 'Texto narrativo'] });
        await importIt(wrapper);

        const list = wrapper.get('datalist[data-testid="instrument-content-suggestions"]');
        expect(list.findAll('option').map((option) => option.attributes('value'))).toEqual(['Frações', 'Texto narrativo']);

        const contents = wrapper.findAll('input[placeholder="Conteúdo ou aprendizagem (opcional)"]');
        expect(contents.length).toBeGreaterThan(0);
        contents.forEach((input) => expect(input.attributes('list')).toBe(list.attributes('id')));
    });

    it('offers no suggestion list when nothing was used yet', async () => {
        const wrapper = mountWith(source());
        await importIt(wrapper);

        expect(wrapper.find('datalist').exists()).toBe(false);
        expect(wrapper.get('input[placeholder="Conteúdo ou aprendizagem (opcional)"]').attributes('list')).toBeUndefined();
    });

    // The page only says which source questions have a note; the text is read on import.
    function withNoteOn(...positions: number[]) {
        const commented = source();
        positions.forEach((position) => {
            commented.items[position] = { ...commented.items[position], has_criterion_note: true };
        });

        return commented;
    }

    function replyWith(notes: Record<string, string>) {
        return vi.fn<(url: string, init?: RequestInit) => Promise<Response>>(async () => new Response(JSON.stringify({ notes }), { status: 200, headers: { 'Content-Type': 'application/json' } }));
    }

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('reads the notes on import from the source, and puts each in its question by ulid', async () => {
        const fetchMock = replyWith({ 'src-q2': 'Audibilidade 5 + dicção 10' });
        vi.stubGlobal('fetch', fetchMock);
        const wrapper = mountWith(withNoteOn(1));
        await importIt(wrapper);

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0][0]).toBe('/classes/class-a/instruments/create/sources/src-1/notes');
        expect(wrapper.get('[data-testid="import-note"]').text()).toBe('A copiar os critérios de correção das questões…');

        await flushPromises();

        expect(wrapper.find('[data-testid="import-note"]').exists()).toBe(false);
        const items = formState(wrapper).items as unknown as { criterion_note?: string }[];
        expect(items.map((item) => item.criterion_note)).toEqual(['', 'Audibilidade 5 + dicção 10', '']);
    });

    it('asks for nothing when no imported question has a note', async () => {
        const fetchMock = replyWith({});
        vi.stubGlobal('fetch', fetchMock);
        const wrapper = mountWith(source());
        await importIt(wrapper);
        await flushPromises();

        expect(fetchMock).not.toHaveBeenCalled();
        expect(wrapper.find('[data-testid="import-note"]').exists()).toBe(false);
    });

    it('keeps what the teacher wrote in a question before the notes arrived', async () => {
        // The reply is held until after the teacher writes: that is the race being tested.
        let release: (reply: Response) => void = () => undefined;
        vi.stubGlobal(
            'fetch',
            vi.fn(() => new Promise<Response>((resolve) => (release = resolve))),
        );
        const wrapper = mountWith(withNoteOn(0, 1));
        await importIt(wrapper);
        await wrapper.findAll('[data-testid="item-criterion-note"]')[0].setValue('Escrito agora');
        release(new Response(JSON.stringify({ notes: { 'src-q1': 'Da fonte', 'src-q2': 'Também da fonte' } }), { status: 200 }));
        await flushPromises();

        const items = formState(wrapper).items as unknown as { criterion_note?: string }[];
        expect(items.map((item) => item.criterion_note)).toEqual(['Escrito agora', 'Também da fonte', '']);
    });

    it('keeps a question the teacher wrote in and cleared on purpose before the notes arrived empty', async () => {
        let release: (reply: Response) => void = () => undefined;
        vi.stubGlobal(
            'fetch',
            vi.fn(() => new Promise<Response>((resolve) => (release = resolve))),
        );
        const wrapper = mountWith(withNoteOn(0, 1));
        await importIt(wrapper);
        const field = wrapper.findAll('[data-testid="item-criterion-note"]')[0];
        await field.setValue('Rascunho');
        await field.setValue('');
        release(new Response(JSON.stringify({ notes: { 'src-q1': 'Da fonte', 'src-q2': 'Também da fonte' } }), { status: 200 }));
        await flushPromises();

        const items = formState(wrapper).items as unknown as { criterion_note?: string }[];
        expect(items.map((item) => item.criterion_note)).toEqual(['', 'Também da fonte', '']);
    });

    it('does not save while the notes are still being copied, says why, and saves them once they arrive', async () => {
        let release: (reply: Response) => void = () => undefined;
        vi.stubGlobal(
            'fetch',
            vi.fn(() => new Promise<Response>((resolve) => (release = resolve))),
        );
        const wrapper = mountWith(withNoteOn(1));
        await importIt(wrapper);

        expect(wrapper.get('[data-testid="save-blockers"]').text()).toContain(
            'Os critérios de correção das questões importadas ainda estão a ser copiados; é possível guardar assim que terminar.',
        );
        const saveLater = wrapper.findAll('button').find((button) => button.text() === 'Guardar e continuar depois')!;
        expect(saveLater.attributes('disabled')).toBeDefined();
        await wrapper.get('form').trigger('submit');
        expect(inertia.submit).not.toHaveBeenCalled();

        release(new Response(JSON.stringify({ notes: { 'src-q2': 'Audibilidade 5' } }), { status: 200 }));
        await flushPromises();

        expect(wrapper.find('[data-testid="save-blockers"]').exists()).toBe(false);
        await wrapper.get('form').trigger('submit');
        expect(inertia.submit).toHaveBeenCalledTimes(1);
        const sent = inertia.payload as { items: { criterion_note: string }[] };
        expect(sent.items.map((item) => item.criterion_note)).toEqual(['', 'Audibilidade 5', '']);
    });

    it('a late reply of an abandoned import neither unblocks saving nor writes, while the newer one is still loading', async () => {
        // The first reply ignores the abort and arrives anyway, while the second import is pending:
        // only the request guard keeps it from clearing «a copiar» (and unblocking the save) or writing.
        const releases: Array<(reply: Response) => void> = [];
        vi.stubGlobal(
            'fetch',
            vi.fn(() => new Promise<Response>((resolve) => releases.push(resolve))),
        );
        const wrapper = mountWith(withNoteOn(1, 2));
        await importIt(wrapper);
        await importIt(wrapper);
        expect(releases).toHaveLength(2);

        releases[0](new Response(JSON.stringify({ notes: { 'src-q2': 'Da primeira', 'src-q3': 'Da primeira' } }), { status: 200 }));
        await flushPromises();

        expect(wrapper.get('[data-testid="save-blockers"]').text()).toContain('ainda estão a ser copiados');
        expect(wrapper.get('[data-testid="import-note"]').text()).toBe('A copiar os critérios de correção das questões…');
        let items = formState(wrapper).items as unknown as { criterion_note?: string }[];
        expect(items.map((item) => item.criterion_note)).toEqual(['', '', '']);

        releases[1](new Response(JSON.stringify({ notes: { 'src-q3': 'Da segunda' } }), { status: 200 }));
        await flushPromises();

        items = formState(wrapper).items as unknown as { criterion_note?: string }[];
        expect(items.map((item) => item.criterion_note)).toEqual(['', '', 'Da segunda']);
        expect(wrapper.find('[data-testid="save-blockers"]').exists()).toBe(false);
    });

    it('a late failure of an abandoned import does not announce a failure for the newer one', async () => {
        const settle: Array<{ resolve: (reply: Response) => void; reject: (error: Error) => void }> = [];
        vi.stubGlobal(
            'fetch',
            vi.fn(() => new Promise<Response>((resolve, reject) => settle.push({ resolve, reject }))),
        );
        const wrapper = mountWith(withNoteOn(1));
        await importIt(wrapper);
        await importIt(wrapper);

        settle[0].reject(new Error('rede'));
        await flushPromises();

        expect(wrapper.get('[data-testid="import-note"]').text()).toBe('A copiar os critérios de correção das questões…');
    });

    it('after a failed read, saving sends exactly what the teacher has, and no note from any source', async () => {
        vi.stubGlobal('fetch', vi.fn(async () => new Response('', { status: 500 })));
        const wrapper = mountWith(withNoteOn(0, 1));
        await importIt(wrapper);
        await flushPromises();
        await wrapper.findAll('[data-testid="item-criterion-note"]')[0].setValue('Escrito pelo professor');

        expect(wrapper.find('[data-testid="save-blockers"]').exists()).toBe(false);
        await wrapper.get('form').trigger('submit');

        expect(inertia.submit).toHaveBeenCalledTimes(1);
        const sent = inertia.payload as { items: { criterion_note: string }[] };
        expect(sent.items.map((item) => item.criterion_note)).toEqual(['Escrito pelo professor', '', '']);
    });

    it('does not keep a draft for the profile detour while the notes are still being copied', async () => {
        let release: (reply: Response) => void = () => undefined;
        vi.stubGlobal(
            'fetch',
            vi.fn(() => new Promise<Response>((resolve) => (release = resolve))),
        );
        const wrapper = mountWith(withNoteOn(1));
        const stashDraft = () => (wrapper.vm as unknown as { $: { setupState: { stashDraft: () => boolean } } }).$.setupState.stashDraft();
        await importIt(wrapper);

        expect(stashDraft()).toBe(false);

        release(new Response(JSON.stringify({ notes: { 'src-q2': 'Audibilidade 5' } }), { status: 200 }));
        await flushPromises();

        expect(stashDraft()).toBe(true);
    });

    it('gives up on notes that never arrive, says so, and lets the teacher save', async () => {
        vi.useFakeTimers();

        try {
            vi.stubGlobal(
                'fetch',
                vi.fn(
                    (_url: string, init: RequestInit) =>
                        new Promise<Response>((_resolve, reject) => {
                            init.signal?.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')));
                        }),
                ),
            );
            const wrapper = mountWith(withNoteOn(1));
            await importIt(wrapper);
            expect(wrapper.find('[data-testid="save-blockers"]').exists()).toBe(true);

            await vi.advanceTimersByTimeAsync(15_000);
            await flushPromises();

            expect(wrapper.get('[data-testid="import-note"]').text()).toBe(
                'Os critérios de correção das questões não foram copiados: não foi possível lê-los. O resto foi importado.',
            );
            expect(wrapper.find('[data-testid="save-blockers"]').exists()).toBe(false);
        } finally {
            vi.useRealTimers();
        }
    });

    it('says the notes were not copied when they cannot be read, and keeps the rest of the import', async () => {
        vi.stubGlobal('fetch', vi.fn(async () => new Response('', { status: 500 })));
        const wrapper = mountWith(withNoteOn(1));
        await importIt(wrapper);
        await flushPromises();

        expect(wrapper.get('[data-testid="import-note"]').text()).toBe(
            'Os critérios de correção das questões não foram copiados: não foi possível lê-los. O resto foi importado.',
        );
        expect(formState(wrapper).items.map((item) => item.label)).toEqual(['Gestualidade', 'Postura', 'Voz']);
    });

    it('never lets a previous import write its notes into a newer one', async () => {
        let releaseFirst: (reply: Response) => void = () => undefined;
        const fetchMock = vi
            .fn()
            .mockImplementationOnce(
                (_url: string, init: RequestInit) =>
                    new Promise<Response>((resolve, reject) => {
                        releaseFirst = resolve;
                        init.signal?.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')));
                    }),
            )
            .mockImplementationOnce(async () => new Response(JSON.stringify({ notes: { 'src-q3': 'Da segunda' } }), { status: 200 }));
        vi.stubGlobal('fetch', fetchMock);
        const wrapper = mountWith(withNoteOn(1, 2));
        await importIt(wrapper);
        await importIt(wrapper);
        releaseFirst(new Response(JSON.stringify({ notes: { 'src-q2': 'Da primeira' } }), { status: 200 }));
        await flushPromises();

        const items = formState(wrapper).items as unknown as { criterion_note?: string }[];
        expect(items.map((item) => item.criterion_note)).toEqual(['', '', 'Da segunda']);
        expect(wrapper.find('[data-testid="import-note"]').exists()).toBe(false);
    });

    it('fills the question comment field on import, in both modes, and sends it on create', async () => {
        vi.stubGlobal('fetch', replyWith({ 'src-q2': 'Audibilidade 5 + dicção 10' }));
        const wrapper = mountWith(withNoteOn(1));
        await importIt(wrapper);
        await flushPromises();

        const fields = wrapper.findAll('[data-testid="item-criterion-note"]');
        expect(fields).toHaveLength(3);
        expect(fields.map((field) => (field.element as HTMLTextAreaElement).value)).toEqual(['', 'Audibilidade 5 + dicção 10', '']);
        expect(fields[1].attributes('aria-label')).toBe('Critérios de correção de Q2');
        expect(fields[1].attributes('maxlength')).toBe('10000');

        const items = formState(wrapper).items as unknown as { criterion_note?: string }[];
        expect(items.map((item) => item.criterion_note)).toEqual(['', 'Audibilidade 5 + dicção 10', '']);

        await modeButton(wrapper, 'Criação avançada').trigger('click');
        const advanced = wrapper.findAll('[data-testid="item-criterion-note"]');
        expect(advanced).toHaveLength(3);
        expect((advanced[1].element as HTMLTextAreaElement).value).toBe('Audibilidade 5 + dicção 10');
        expect(advanced[1].attributes('aria-label')).toBe('Critérios de correção de Q2');
    });

    it('has the comment field in both modes when creating from scratch, and a comment keeps simple mode available', async () => {
        const wrapper = mountForm({ domains });

        await wrapper.get('input[type="checkbox"]').setValue(true);
        expect(wrapper.findAll('[data-testid="item-criterion-note"]').length).toBeGreaterThan(0);
        await wrapper.get('[data-testid="item-criterion-note"]').setValue('Nível 4 exige contacto visual');
        await modeButton(wrapper, 'Criação avançada').trigger('click');

        expect((wrapper.get('[data-testid="item-criterion-note"]').element as HTMLTextAreaElement).value).toBe('Nível 4 exige contacto visual');
        expect(modeButton(wrapper, 'Criação simples').attributes('disabled')).toBeUndefined();
    });

    it('moves to advanced mode with a note when the source has a bonus question', async () => {
        const bonus = source();
        bonus.items[2] = { ...bonus.items[2], is_bonus: true };
        const wrapper = mountWith(bonus);
        await importIt(wrapper);

        expect(wrapper.find('#title').exists()).toBe(true);
        expect(wrapper.get('[data-testid="import-note"]').text()).toContain('continua na criação avançada');
    });

    it('moves to advanced mode with a note when a question lost its domain', async () => {
        const orphan = source();
        orphan.items[1] = { ...orphan.items[1], domains: [] };
        const wrapper = mountWith(orphan);
        await importIt(wrapper);

        expect(wrapper.find('#title').exists()).toBe(true);
        expect(wrapper.get('[data-testid="import-note"]').text()).toContain('domínios que esta turma não tem');
    });

    it('syncs the ticked domains when importing in advanced mode', async () => {
        const mixed = source();
        mixed.items[1] = { ...mixed.items[1], domains: [{ domain_id: 8, allocation_percent: 100 }] };
        const wrapper = mountWith(mixed);
        await modeButton(wrapper, 'Criação avançada').trigger('click');
        await importIt(wrapper);

        expect(wrapper.find('#title').exists()).toBe(true);
        const ticked = wrapper
            .findAll('input[type="checkbox"]')
            .filter((input) => (input.element as HTMLInputElement).checked)
            .map((input) => (input.element as HTMLInputElement).value);
        // The «Conta para a classificação» checkbox has the default value 'on'.
        expect(ticked.filter((value) => value !== 'on')).toEqual(['7', '8']);
    });

    // The rule CHANGED on purpose (0.201.0): editing used to leave the key out so
    // the form could never erase a comment; now the field shows the stored note
    // and the key is ALWAYS sent (empty string = clear it).
    describe('editing an existing instrument: the comment is loaded and always sent', () => {
        function editWith(note: string | null | undefined) {
            return mountForm({
                domains,
                method: 'put',
                submitUrl: '/instruments/x',
                initial: {
                    title: 'Existente',
                    academic_period_id: 3,
                    instrument_type_id: 5,
                    applied_on: '2026-10-01',
                    purpose: 'summative',
                    counts_toward_classification: true,
                    total_points: 30,
                    allow_bonus: false,
                    groups: [{ ulid: 'g1', label: null }],
                    items: [
                        {
                            ulid: 'i1', group_index: 0, code: 'Q1', label: 'Voz', criterion_note: note, points_possible: 30, is_bonus: false, has_scores: false,
                            domains: [{ domain_id: 7, allocation_percent: 100 }],
                        },
                    ],
                },
            });
        }

        function sentItems(): Record<string, unknown>[] {
            return (inertia.payload as unknown as { items: Record<string, unknown>[] }).items;
        }

        it('loads the stored note into the field and sends it unchanged', async () => {
            const wrapper = editWith('Audibilidade 5');

            expect((wrapper.get('[data-testid="item-criterion-note"]').element as HTMLTextAreaElement).value).toBe('Audibilidade 5');
            await wrapper.get('form').trigger('submit');

            expect(sentItems()[0].criterion_note).toBe('Audibilidade 5');
        });

        it('sends the edited note', async () => {
            const wrapper = editWith('Audibilidade 5');
            await wrapper.get('[data-testid="item-criterion-note"]').setValue('Dicção 10');
            await wrapper.get('form').trigger('submit');

            expect(sentItems()[0].criterion_note).toBe('Dicção 10');
        });

        it('sends an empty string (clear) when the field is empty or the instrument had no note', async () => {
            const cleared = editWith('Audibilidade 5');
            await cleared.get('[data-testid="item-criterion-note"]').setValue('');
            await cleared.get('form').trigger('submit');
            expect(sentItems()[0].criterion_note).toBe('');

            const none = editWith(null);
            await none.get('form').trigger('submit');
            expect('criterion_note' in sentItems()[0]).toBe(true);
            expect(sentItems()[0].criterion_note).toBe('');
        });
    });

    it('opens an existing instrument with content labels in simple mode and keeps the labels', async () => {
        const wrapper = mountForm({
            domains,
            initial: {
                title: 'Existente',
                academic_period_id: 3,
                instrument_type_id: 5,
                applied_on: '2026-10-01',
                purpose: 'summative',
                counts_toward_classification: true,
                total_points: 30,
                allow_bonus: false,
                groups: [{ ulid: 'g1', label: null }],
                items: [
                    {
                        ulid: 'i1',
                        group_index: 0,
                        code: 'Q1',
                        label: 'Voz',
                        points_possible: 30,
                        is_bonus: false,
                        has_scores: false,
                        domains: [{ domain_id: 7, allocation_percent: 100 }],
                    },
                ],
            },
        });

        const content = wrapper.get('input[placeholder="Conteúdo ou aprendizagem (opcional)"]');
        expect((content.element as HTMLInputElement).value).toBe('Voz');
        await wrapper.get('form').trigger('submit');

        expect(formState(wrapper).items[0].label).toBe('Voz');
    });
});

type Wrapper = ReturnType<typeof mountForm>;

function formOf(wrapper: Wrapper) {
    return (wrapper.vm as unknown as { $: { setupState: { form: Record<string, any> } } }).$.setupState.form;
}

function submitOptions(call = 0): { onSuccess: () => void; onError: () => void; onFinish: () => void } {
    return inertia.submit.mock.calls[call][2];
}

function beforeHandler(): BeforeHandler {
    return inertia.beforeHandlers[inertia.beforeHandlers.length - 1] as BeforeHandler;
}

function visit(overrides: Record<string, unknown> = {}) {
    return { detail: { visit: { method: 'get', ...overrides } } };
}

function prepareButton(wrapper: Wrapper) {
    return wrapper.get('button[type="submit"]');
}

describe('InstrumentForm error feedback near the buttons', () => {
    beforeEach(() => {
        inertia.submit.mockReset();
        inertia.beforeHandlers.length = 0;
    });

    it('shows nothing while there are no errors', () => {
        const wrapper = mountForm();

        expect(wrapper.find('[data-testid="form-error-summary"]').exists()).toBe(false);
    });

    it('summarises the server refusal next to the buttons with role alert', async () => {
        const wrapper = mountForm();
        formOf(wrapper).errors = {
            items: 'A soma das cotações (80) tem de igualar a cotação total (100).',
            'items.0.points_possible': 'A cotação é obrigatória.',
            title: 'A designação é obrigatória.',
        };
        await wrapper.vm.$nextTick();

        const summary = wrapper.get('[data-testid="form-error-summary"]');
        expect(summary.attributes('role')).toBe('alert');
        expect(summary.text()).toContain('A soma das cotações (80) tem de igualar a cotação total (100).');
        expect(summary.text()).toContain('Há 2 campos por corrigir');
        expect(summary.text()).toContain('Designação: A designação é obrigatória.');
        expect(summary.text()).toContain('Questão Q1 — Cotação: A cotação é obrigatória.');
    });

    it('brings the summary into view when the server refuses', async () => {
        const scrollIntoView = vi.fn();
        Object.defineProperty(HTMLElement.prototype, 'scrollIntoView', { value: scrollIntoView, configurable: true });

        try {
            const wrapper = mountForm();
            await wrapper.get('form').trigger('submit');
            formOf(wrapper).errors = { items: 'Recusado.' };
            submitOptions().onError();
            await new Promise((resolve) => setTimeout(resolve, 0));

            expect(scrollIntoView).toHaveBeenCalled();
        } finally {
            delete (HTMLElement.prototype as unknown as Record<string, unknown>).scrollIntoView;
        }
    });

    it('does not break where scrollIntoView does not exist', async () => {
        const wrapper = mountForm();
        await wrapper.get('form').trigger('submit');
        formOf(wrapper).errors = { items: 'Recusado.' };

        expect(() => submitOptions().onError()).not.toThrow();
        await wrapper.vm.$nextTick();
    });

    it('shows each question error in advanced mode, using the index in form.items', async () => {
        const wrapper = mountForm();
        await modeButton(wrapper, 'Criação avançada').trigger('click');
        formOf(wrapper).errors = {
            'items.0.code': 'O código já existe.',
            'items.0.points_possible': 'A cotação deve ser múltipla de 0,25.',
            'items.0.label': 'O enunciado é demasiado longo.',
            'items.0.criterion_note': 'O comentário é demasiado longo.',
            'items.0.ulid': 'A questão não pertence a este elemento.',
            'items.0.domains': 'Os domínios têm de somar 100%.',
            'items.0.domains.0.allocation_percent': 'A percentagem é inválida.',
            'groups.0.ulid': 'O grupo não pertence a esta grelha.',
            'groups.0.label': 'O nome do grupo é demasiado longo.',
        };
        await wrapper.vm.$nextTick();

        const card = wrapper.get('[data-testid="form-error-summary"]').element.parentElement!;
        const text = card.textContent ?? '';

        for (const message of [
            'O código já existe.',
            'A cotação deve ser múltipla de 0,25.',
            'O enunciado é demasiado longo.',
            'O comentário é demasiado longo.',
            'A questão não pertence a este elemento.',
            'Os domínios têm de somar 100%.',
            'A percentagem é inválida.',
            'O grupo não pertence a esta grelha.',
            'O nome do grupo é demasiado longo.',
        ]) {
            expect(text).toContain(message);
        }

        const itemCard = wrapper.get('input[placeholder="Ex.: Q1"]').element.closest('.space-y-3')!;
        expect(itemCard.textContent).toContain('O código já existe.');
        expect(itemCard.textContent).toContain('A percentagem é inválida.');
        expect(itemCard.textContent).not.toContain('O nome do grupo é demasiado longo.');
    });

    it('shows a server code error on its question and in the summary', async () => {
        const wrapper = mountForm();
        await modeButton(wrapper, 'Criação avançada').trigger('click');
        await wrapper.get('button[aria-label="Adicionar questão"]').trigger('click');
        formOf(wrapper).errors = { 'items.1.code': 'O campo código é obrigatório.' };
        await wrapper.vm.$nextTick();

        const cards = wrapper.findAll('input[placeholder="Ex.: Q1"]').map((input) => input.element.closest('.space-y-3')!.textContent);
        expect(cards[0]).not.toContain('O campo código é obrigatório.');
        expect(cards[1]).toContain('O campo código é obrigatório.');
        expect(wrapper.get('[data-testid="form-error-summary"]').text()).toContain('Questão Q2 — Código: O campo código é obrigatório.');
    });

    it('does not mix up question 1 with question 10', async () => {
        const wrapper = mountForm();
        await modeButton(wrapper, 'Criação avançada').trigger('click');
        formOf(wrapper).errors = { 'items.10.code': 'Só da décima primeira.' };
        await wrapper.vm.$nextTick();

        const itemCard = wrapper.get('input[placeholder="Ex.: Q1"]').element.closest('.space-y-3')!;
        expect(itemCard.textContent).not.toContain('Só da décima primeira.');
    });

    it('still shows the domain error of a question in simple mode', async () => {
        const wrapper = mountForm();
        await wrapper.get('input[type="checkbox"]').setValue(true);
        formOf(wrapper).errors = { 'items.0.domains': 'Os domínios têm de somar 100%.' };
        await wrapper.vm.$nextTick();

        const itemCard = wrapper.get('input[aria-label="Conteúdo avaliado em Q1"]').element.closest('div.rounded-md')!;
        expect(itemCard.textContent).toContain('Os domínios têm de somar 100%.');
    });
});

describe('InstrumentForm says why the grid cannot be prepared', () => {
    beforeEach(() => {
        inertia.submit.mockReset();
        inertia.beforeHandlers.length = 0;
    });

    it('blocks both buttons, with an explanation, when a question has no code', async () => {
        const wrapper = mountForm();
        await modeButton(wrapper, 'Criação avançada').trigger('click');
        const code = wrapper.get('input[placeholder="Ex.: Q1"]');
        await code.setValue('');

        expect(code.attributes('aria-invalid')).toBe('true');
        expect(code.classes()).toContain('border-destructive');
        expect(wrapper.get('[data-testid="item-code-problem"]').text()).toContain(
            'A 1.ª questão não tem código. Cada questão precisa de um código, por exemplo Q1.',
        );
        expect(wrapper.get('[data-testid="save-blockers"]').text()).toContain('A 1.ª questão não tem código.');
        expect(prepareButton(wrapper).attributes('disabled')).toBeDefined();
        const save = wrapper.findAll('button').find((button) => button.text().includes('Guardar e continuar depois'))!;
        expect(save.attributes('disabled')).toBeDefined();
        expect(code.attributes('maxlength')).toBe('16');
    });

    it('blocks a code longer than 16 characters', async () => {
        const wrapper = mountForm();
        await modeButton(wrapper, 'Criação avançada').trigger('click');
        await wrapper.get('input[placeholder="Ex.: Q1"]').setValue('ABCDEFGHIJKLMNOPQ');

        expect(wrapper.get('[data-testid="save-blockers"]').text()).toContain('O código «ABCDEFGHIJKLMNOPQ» tem mais de 16 caracteres.');
        expect(prepareButton(wrapper).attributes('disabled')).toBeDefined();
    });

    it('separates what blocks saving from what only blocks preparing', async () => {
        const wrapper = mountForm();
        await modeButton(wrapper, 'Criação avançada').trigger('click');
        await wrapper.get('input[type="number"][step="0.25"]').setValue('80');

        expect(wrapper.find('[data-testid="save-blockers"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="prepare-blockers"]').text()).toContain('guardar continua possível');

        await wrapper.get('input[placeholder="Ex.: Q1"]').setValue('');
        expect(wrapper.get('[data-testid="prepare-blockers"]').text()).toContain('E, para preparar a grelha:');
    });

    it('stays quiet and enabled for a form that adds up', async () => {
        const wrapper = mountForm();
        await modeButton(wrapper, 'Criação avançada').trigger('click');

        expect(wrapper.find('[data-testid="prepare-blockers"]').exists()).toBe(false);
        expect(prepareButton(wrapper).attributes('disabled')).toBeUndefined();
    });

    it('explains a total mismatch, disables prepare and leaves save available', async () => {
        const wrapper = mountForm();
        await modeButton(wrapper, 'Criação avançada').trigger('click');
        await wrapper.get('input[type="number"][step="0.25"]').setValue('80');

        const note = wrapper.get('[data-testid="prepare-blockers"]');
        expect(note.text()).toContain('A soma das cotações é 80 e a cotação total é 100: faltam 20 pontos.');
        expect(prepareButton(wrapper).attributes('disabled')).toBeDefined();

        const save = wrapper.findAll('button').find((button) => button.text().includes('Guardar e continuar depois'))!;
        expect(save.attributes('disabled')).toBeUndefined();
        await save.trigger('click');
        expect(inertia.submit).toHaveBeenCalledTimes(1);
    });

    it('blocks saving too once the element has left draft, and says so', async () => {
        // Fora do rascunho o servidor aplica as regras de estrutura também ao «Guardar».
        const wrapper = mountForm({ alreadyPrepared: true });
        await modeButton(wrapper, 'Criação avançada').trigger('click');
        await wrapper.get('input[type="number"][step="0.25"]').setValue('80');

        const note = wrapper.get('[data-testid="prepare-blockers"]');
        expect(note.text()).toContain('Não é possível guardar as alterações:');
        expect(note.text()).not.toContain('guardar continua possível');
        expect(note.text()).toContain('faltam 20 pontos');

        const save = wrapper.findAll('button').find((button) => button.text().includes('Guardar e continuar depois'))!;
        expect(save.attributes('disabled')).toBeDefined();
        expect(prepareButton(wrapper).attributes('disabled')).toBeDefined();
    });

    it('says a surplus uses «sobram», with decimal comma', async () => {
        const wrapper = mountForm();
        await modeButton(wrapper, 'Criação avançada').trigger('click');
        await wrapper.get('input[type="number"][step="0.25"]').setValue('100.25');

        expect(wrapper.get('[data-testid="prepare-blockers"]').text()).toContain(
            'A soma das cotações é 100,25 e a cotação total é 100: sobram 0,25 pontos.',
        );
    });

    it('does not complain about the total when bonus is allowed', async () => {
        const wrapper = mountForm();
        await modeButton(wrapper, 'Criação avançada').trigger('click');
        await wrapper.get('input[type="number"][step="0.25"]').setValue('80');

        const bonus = wrapper
            .findAll('input[type="checkbox"]')
            .find((input) => input.element.closest('label')?.textContent?.includes('Permitir cotações de bónus'))!;
        await bonus.setValue(true);

        expect(wrapper.find('[data-testid="prepare-blockers"]').exists()).toBe(false);
    });

    function editWithZeroDomain(domains: { domain_id: number; allocation_percent: number }[]) {
        return mountForm({
            // Two domains in play: with a single one the form fills the allocation itself.
            domains: [{ id: 7, label: 'Conhecimento' }, { id: 8, label: 'Aplicação' }],
            method: 'put',
            submitUrl: '/instruments/x',
            initial: {
                title: 'Teste',
                academic_period_id: 3,
                instrument_type_id: 5,
                applied_on: '2026-10-01',
                purpose: 'summative',
                counts_toward_classification: true,
                total_points: 10,
                allow_bonus: false,
                groups: [{ ulid: 'g1', label: 'III' }],
                items: [
                    { ulid: 'i4', group_index: 0, code: '4', label: '', points_possible: 4, is_bonus: false, domains: [{ domain_id: 8, allocation_percent: 100 }] },
                    { ulid: 'i5', group_index: 0, code: '5', label: '', points_possible: 6, is_bonus: false, domains },
                ],
            },
        });
    }

    it('explains a question whose domain points are zero, and disables prepare', () => {
        const wrapper = editWithZeroDomain([{ domain_id: 7, allocation_percent: 0 }]);

        expect(wrapper.get('[data-testid="prepare-blockers"]').text()).toContain(
            'A questão III-5 tem domínios, mas os pontos distribuídos (0) não somam a cotação (6).',
        );
        expect(prepareButton(wrapper).attributes('disabled')).toBeDefined();
    });

    it('accepts a question with a full distribution and one with no domain at all', () => {
        const wrapper = editWithZeroDomain([{ domain_id: 7, allocation_percent: 100 }]);

        expect(wrapper.find('[data-testid="prepare-blockers"]').exists()).toBe(false);
        expect(prepareButton(wrapper).attributes('disabled')).toBeUndefined();
    });
});

describe('InstrumentForm warns before leaving with unsaved changes', () => {
    let confirm: ReturnType<typeof vi.spyOn>;

    beforeEach(() => {
        inertia.submit.mockReset();
        inertia.defaults.mockReset();
        inertia.stopListening.mockReset();
        inertia.beforeHandlers.length = 0;
        confirm = vi.spyOn(window, 'confirm');
    });

    afterEach(() => {
        confirm.mockRestore();
    });

    function unload(): Event {
        const event = new Event('beforeunload', { cancelable: true });
        window.dispatchEvent(event);

        return event;
    }

    it('is silent on a pristine form', () => {
        const wrapper = mountForm();

        expect(unload().defaultPrevented).toBe(false);
        expect(beforeHandler()(visit())).toBeUndefined();
        expect(confirm).not.toHaveBeenCalled();
        wrapper.unmount();
    });

    it('is silent on a pristine edit form too', () => {
        const wrapper = mountForm({
            method: 'put',
            submitUrl: '/instruments/x',
            initial: {
                title: 'Existente', academic_period_id: 3, instrument_type_id: 5, applied_on: '2026-10-01', purpose: 'summative',
                counts_toward_classification: true, total_points: 30, allow_bonus: false, groups: [{ ulid: 'g1', label: null }],
                items: [{ ulid: 'i1', group_index: 0, code: 'Q1', label: '', points_possible: 30, is_bonus: false, domains: [{ domain_id: 7, allocation_percent: 100 }] }],
            },
        });

        expect(unload().defaultPrevented).toBe(false);
        expect(beforeHandler()(visit())).toBeUndefined();
        wrapper.unmount();
    });

    it('asks, natively and through Inertia, once something was typed', async () => {
        const wrapper = mountForm();
        await wrapper.get('#quick-title').setValue('Ficha');

        expect(unload().defaultPrevented).toBe(true);

        confirm.mockReturnValueOnce(false);
        expect(beforeHandler()(visit())).toBe(false);
        expect(confirm).toHaveBeenCalledWith('Tem alterações por guardar neste elemento de avaliação. Sair sem guardar?');

        confirm.mockReturnValueOnce(true);
        expect(beforeHandler()(visit())).toBeUndefined();
        wrapper.unmount();
    });

    it('lets the form\'s own visit, other actions and partial reloads through', async () => {
        const wrapper = mountForm();
        await wrapper.get('#quick-title').setValue('Ficha');

        expect(beforeHandler()(visit({ method: 'put' }))).toBeUndefined();
        expect(beforeHandler()(visit({ prefetch: true }))).toBeUndefined();
        expect(beforeHandler()(visit({ only: ['instrument'] }))).toBeUndefined();

        await wrapper.get('form').trigger('submit');
        expect(unload().defaultPrevented).toBe(false);
        expect(beforeHandler()(visit())).toBeUndefined();
        expect(confirm).not.toHaveBeenCalled();
        wrapper.unmount();
    });

    it('does not ask after an accepted save', async () => {
        const wrapper = mountForm();
        await wrapper.get('#quick-title').setValue('Ficha');
        await wrapper.get('form').trigger('submit');
        submitOptions().onSuccess();
        submitOptions().onFinish();

        expect(unload().defaultPrevented).toBe(false);
        expect(beforeHandler()(visit())).toBeUndefined();
        expect(confirm).not.toHaveBeenCalled();
        wrapper.unmount();
    });

    it('still asks after a refused save', async () => {
        const wrapper = mountForm();
        await wrapper.get('#quick-title').setValue('Ficha');
        await wrapper.get('form').trigger('submit');
        submitOptions().onError();
        submitOptions().onFinish();

        expect(unload().defaultPrevented).toBe(true);
        wrapper.unmount();
    });

    it('removes its listeners when the form goes away', async () => {
        const wrapper = mountForm();
        await wrapper.get('#quick-title').setValue('Ficha');
        wrapper.unmount();

        expect(inertia.stopListening).toHaveBeenCalledTimes(1);
        expect(unload().defaultPrevented).toBe(false);
    });
});

describe('InstrumentForm re-aligns with the server after an accepted save', () => {
    function wireInitial(overrides: Record<string, unknown> = {}) {
        return {
            title: 'Existente',
            academic_period_id: 3,
            instrument_type_id: 5,
            applied_on: '2026-10-01',
            purpose: 'summative',
            counts_toward_classification: true,
            total_points: 20,
            allow_bonus: false,
            groups: [{ ulid: 'g1', label: 'Oralidade' }],
            items: [
                { ulid: 'i1', group_index: 0, code: 'A', label: '', points_possible: 10, is_bonus: false, has_scores: false, domains: [] },
            ],
            ...overrides,
        };
    }

    function serverAfterSave() {
        return wireInitial({
            groups: [
                { ulid: 'g1', label: 'Oralidade' },
                { ulid: 'g2', label: 'Escrita' },
            ],
            items: [
                { ulid: 'i1', group_index: 0, code: 'A', label: '', points_possible: 10, is_bonus: false, has_scores: false, domains: [] },
                { ulid: 'i2', group_index: 1, code: 'B', label: '', points_possible: 10, is_bonus: false, has_scores: false, domains: [] },
            ],
        });
    }

    async function editWithNewQuestion() {
        inertia.submit.mockReset();
        inertia.defaults.mockReset();
        inertia.beforeHandlers.length = 0;

        const wrapper = mountForm({ method: 'put', submitUrl: '/instruments/x', initial: wireInitial() });
        await modeButton(wrapper, 'Adicionar grupo/secção').trigger('click');
        const form = formOf(wrapper);
        form.groups[1].label = 'Escrita';
        await wrapper.vm.$nextTick();
        await wrapper.findAll('button[aria-label^="Adicionar questão ao grupo Escrita"]')[0].trigger('click');
        form.items[1].code = 'B';
        form.items[1].points_possible = 10;
        await wrapper.vm.$nextTick();

        return { wrapper, form };
    }

    it('gives new questions and groups the ulids the server created, and clears the dirty state', async () => {
        const { wrapper, form } = await editWithNewQuestion();

        expect(form.items[1].ulid).toBeUndefined();
        await wrapper.get('form').trigger('submit');
        submitOptions().onSuccess();
        submitOptions().onFinish();

        await wrapper.setProps({ initial: serverAfterSave() as never });

        expect(form.items.map((item: { ulid: string }) => item.ulid)).toEqual(['i1', 'i2']);
        expect(form.groups.map((group: { ulid: string }) => group.ulid)).toEqual(['g1', 'g2']);
        expect(inertia.defaults).toHaveBeenCalled();
        expect(wrapper.find('#title').exists()).toBe(true);

        const event = new Event('beforeunload', { cancelable: true });
        window.dispatchEvent(event);
        expect(event.defaultPrevented).toBe(false);

        // The next save carries the identities.
        await wrapper.get('form').trigger('submit');
        const sent = (inertia.payload as unknown as { items: { ulid: string }[]; groups: { ulid: string }[] });
        expect(sent.items.map((item) => item.ulid)).toEqual(['i1', 'i2']);
        expect(sent.groups.map((group) => group.ulid)).toEqual(['g1', 'g2']);
        wrapper.unmount();
    });

    it('syncs whichever of the save confirmation and the new props arrives first', async () => {
        const { wrapper, form } = await editWithNewQuestion();
        await wrapper.get('form').trigger('submit');

        await wrapper.setProps({ initial: serverAfterSave() as never });
        expect(form.items[1].ulid).toBeUndefined();

        submitOptions().onSuccess();
        expect(form.items[1].ulid).toBe('i2');
        wrapper.unmount();
    });

    it('never touches what was typed when the save was refused', async () => {
        const { wrapper, form } = await editWithNewQuestion();
        await wrapper.get('form').trigger('submit');
        form.errors = { items: 'Recusado.' };
        submitOptions().onError();
        submitOptions().onFinish();

        await wrapper.setProps({ initial: serverAfterSave() as never });

        expect(form.items[1].ulid).toBeUndefined();
        expect(form.groups[1].ulid).toBeUndefined();
        expect(form.items[1].code).toBe('B');
        wrapper.unmount();
    });

    it('keeps text typed while the save was in flight and only adopts the new identities', async () => {
        const { wrapper, form } = await editWithNewQuestion();
        await wrapper.get('form').trigger('submit');
        form.items[1].label = 'Escrevi isto entretanto';

        submitOptions().onSuccess();
        submitOptions().onFinish();
        await wrapper.setProps({ initial: serverAfterSave() as never });

        expect(form.items[1].ulid).toBe('i2');
        expect(form.items[1].label).toBe('Escrevi isto entretanto');
        const event = new Event('beforeunload', { cancelable: true });
        window.dispatchEvent(event);
        expect(event.defaultPrevented).toBe(true);
        wrapper.unmount();
    });
});

describe('InstrumentForm: o período deduzido da data (bc-10)', () => {
    const periods = [
        { id: 3, label: '1.º período', starts_on: '2026-09-01', ends_on: '2026-12-18' },
        { id: 4, label: '2.º período', starts_on: '2027-01-04', ends_on: '2027-03-26' },
        { id: 5, label: 'Intensivo', starts_on: '2027-03-01', ends_on: '2027-03-12' },
    ];

    function mountDated(extra: Record<string, unknown> = {}) {
        return mountForm({ periods, today: '2026-10-10', defaultAcademicPeriodId: null, ...extra });
    }

    const select = (wrapper: ReturnType<typeof mountForm>) => wrapper.get<HTMLSelectElement>('#quick-period').element;
    const hint = (wrapper: ReturnType<typeof mountForm>) => wrapper.find('[data-testid="period-hint"]');
    const chosen = (wrapper: ReturnType<typeof mountForm>) => select(wrapper).selectedOptions[0]?.textContent?.trim();

    it('opens on the period that contains today and follows the date, both limits included', async () => {
        const wrapper = mountDated();

        expect(chosen(wrapper)).toBe('1.º período');
        expect(hint(wrapper).exists()).toBe(false);

        await wrapper.get('#quick-applied-on').setValue('2027-01-04');
        expect(chosen(wrapper)).toBe('2.º período');
        expect(hint(wrapper).text()).toContain('determinado pela data');

        await wrapper.get('#quick-applied-on').setValue('2026-12-18');
        expect(chosen(wrapper)).toBe('1.º período');
    });

    it('chooses nothing and says why when the date is in no period or in two', async () => {
        const wrapper = mountDated();

        await wrapper.get('#quick-applied-on').setValue('2026-12-25');
        expect(chosen(wrapper)).toBe('Escolher…');
        expect(hint(wrapper).text()).toContain('fora de todos os períodos');

        await wrapper.get('#quick-applied-on').setValue('2027-03-05');
        expect(chosen(wrapper)).toBe('Escolher…');
        expect(hint(wrapper).text()).toContain('mais do que um período («2.º período» e «Intensivo»)');
    });

    it('keeps what the teacher chose when the date changes afterwards', async () => {
        const wrapper = mountDated();

        await wrapper.get('#quick-period').setValue(4);
        await wrapper.get('#quick-applied-on').setValue('2026-11-02');

        expect(chosen(wrapper)).toBe('2.º período');
        expect(hint(wrapper).text()).toBe('A data pertence a «1.º período».');
    });

    it('keeps the period already asked for by the list filter', async () => {
        const wrapper = mountDated({ defaultAcademicPeriodId: 4 });

        await wrapper.get('#quick-applied-on').setValue('2026-11-02');

        expect(chosen(wrapper)).toBe('2.º período');
    });

    it('never changes an element that is already saved', async () => {
        const wrapper = mountDated({
            method: 'put',
            initial: {
                title: 'Teste',
                academic_period_id: 4,
                instrument_type_id: 5,
                custom_instrument_type_name: '',
                applied_on: '2026-11-02',
                purpose: 'summative',
                counts_toward_classification: true,
                total_points: 100,
                allow_bonus: false,
                submission_intent: 'prepare',
                groups: [{ label: '' }],
                items: [{ ulid: 'i', group_index: 0, code: 'Q1', label: '', points_possible: 100, is_bonus: false, domains: [] }],
            },
        });
        const period = () => wrapper.get<HTMLSelectElement>('#academic_period_id, #quick-period').element.selectedOptions[0]?.textContent?.trim();

        expect(period()).toBe('2.º período');

        await wrapper.get('#applied_on, #quick-applied-on').setValue('2026-12-25');

        expect(period()).toBe('2.º período');
        expect(hint(wrapper).text()).toContain('fora de todos os períodos');
    });
});
