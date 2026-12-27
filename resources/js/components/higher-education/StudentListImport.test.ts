import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import StudentListImport from './StudentListImport.vue';

function row(overrides: Record<string, unknown> = {}) {
    return {
        line_number: 2,
        name: 'Ana Fictícia',
        number: 'A001',
        category: 'new',
        reason: 'Nova inscrição.',
        action: 'create_student',
        needs_decision: false,
        related_lines: [],
        match: null,
        warnings: [],
        unambiguous_association: false,
        ...overrides,
    };
}

function preview(overrides: Record<string, unknown> = {}) {
    return {
        columns: {
            delimiter: 'tab',
            has_header: true,
            header_cells: ['Número', 'Nome'],
            count: 2,
            roles: ['number', 'name'],
            requires_confirmation: false,
            sample_rows: [['A001', 'Ana Fictícia']],
        },
        rows: [row()],
        counts_by_category: { new: 1 },
        to_enroll_count: 1,
        pending_decision_count: 0,
        can_confirm: true,
        fingerprint: 'f'.repeat(64),
        ...overrides,
    };
}

function response(status: number, body: unknown) {
    return {
        ok: status >= 200 && status < 300,
        status,
        json: () => Promise.resolve(body),
    };
}

async function paste(wrapper: ReturnType<typeof mount>) {
    await wrapper
        .find('[data-test="student-list-text"]')
        .setValue('Número\tNome\nA001\tAna Fictícia');
    await wrapper.find('[data-test="student-list-preview"]').trigger('click');
    await flushPromises();
}

describe('StudentListImport', () => {
    const fetchMock = vi.fn();

    beforeEach(() => {
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('previews on the server, shows the rows and labels the button with the count', async () => {
        fetchMock.mockResolvedValueOnce(response(200, preview()));
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
        });

        await paste(wrapper);

        expect(fetchMock.mock.calls[0][0]).toBe(
            '/superior/unidades/U1/estudantes/lista/pre-visualizar',
        );
        expect(wrapper.text()).toContain('Ana Fictícia');
        expect(wrapper.find('[data-test="student-list-confirm"]').text()).toBe(
            'Inscrever 1',
        );
    });

    it.each([
        [500, 'Server Error', 'Não foi possível concluir o pedido.'],
        [419, 'CSRF token mismatch.', 'A sessão expirou.'],
        [401, 'Unauthenticated.', 'A sessão terminou.'],
        [403, 'This action is unauthorized.', 'Não tem permissão'],
    ])(
        'never shows the raw server message on a %s',
        async (status, message, expected) => {
            fetchMock.mockResolvedValueOnce(response(status, { message }));
            const wrapper = mount(StudentListImport, {
                props: { classUlid: 'U1' },
            });

            await paste(wrapper);

            const failure = wrapper.find('[data-test="student-list-failure"]');
            expect(failure.text()).toContain(expected);
            expect(failure.text()).not.toContain(message);
        },
    );

    it('says when the list does not fit the experimental limit and does not offer to enrol', async () => {
        fetchMock.mockResolvedValueOnce(
            response(
                200,
                preview({
                    can_confirm: false,
                    limit_message: 'Só há lugar para 0.',
                }),
            ),
        );
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
        });

        await paste(wrapper);

        expect(wrapper.find('[data-test="student-list-limit"]').text()).toBe(
            'Só há lugar para 0.',
        );
        const confirm = wrapper.find('[data-test="student-list-confirm"]');
        expect(
            !confirm.exists() || confirm.attributes('disabled') !== undefined,
        ).toBe(true);
    });

    it('requires the columns to be confirmed before anything can be confirmed', async () => {
        fetchMock.mockResolvedValueOnce(
            response(
                200,
                preview({
                    can_confirm: false,
                    columns: {
                        ...preview().columns,
                        requires_confirmation: true,
                    },
                }),
            ),
        );
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
        });

        await paste(wrapper);

        expect(
            wrapper
                .find('[data-test="student-list-columns-required"]')
                .exists(),
        ).toBe(true);
        expect(wrapper.find('[data-test="student-list-rows"]').exists()).toBe(
            false,
        );
        expect(
            wrapper
                .find('[data-test="student-list-confirm"]')
                .attributes('disabled'),
        ).toBeDefined();

        fetchMock.mockResolvedValueOnce(response(200, preview()));
        await wrapper
            .find('[data-test="student-list-confirm-columns"]')
            .trigger('click');
        await flushPromises();

        const sent = JSON.parse(fetchMock.mock.calls[1][1].body);
        expect(sent.column_roles).toEqual(['number', 'name']);
    });

    it('sends the operation id and fingerprint on confirm and emits imported', async () => {
        fetchMock
            .mockResolvedValueOnce(response(200, preview()))
            .mockResolvedValueOnce(
                response(200, {
                    enrolled: 1,
                    created: 1,
                    associated: 0,
                    already_applied: false,
                }),
            );
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
        });

        await paste(wrapper);
        await wrapper
            .find('[data-test="student-list-confirm"]')
            .trigger('click');
        await flushPromises();

        const [url, init] = fetchMock.mock.calls[1];
        const sent = JSON.parse(init.body);
        expect(url).toBe('/superior/unidades/U1/estudantes/lista');
        expect(sent.operation).toMatch(/^[0-9A-HJKMNP-TV-Z]{26}$/);
        expect(sent.fingerprint).toBe('f'.repeat(64));
        expect(sent.text).toContain('Ana Fictícia');
        expect(wrapper.emitted('imported')?.[0]).toEqual([
            { enrolled: 1, created: 1, associated: 0, already_applied: false },
        ]);
        expect(
            wrapper.find('[data-test="student-list-success"]').exists(),
        ).toBe(true);
    });

    it('shows the refreshed preview when the server refuses a stale confirmation', async () => {
        fetchMock
            .mockResolvedValueOnce(response(200, preview()))
            .mockResolvedValueOnce(
                response(409, {
                    message: 'A situação mudou.',
                    preview: preview({
                        to_enroll_count: 0,
                        rows: [
                            row({
                                category: 'already_enrolled',
                                action: 'none',
                            }),
                        ],
                        fingerprint: 'e'.repeat(64),
                    }),
                }),
            );
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
        });

        await paste(wrapper);
        await wrapper
            .find('[data-test="student-list-confirm"]')
            .trigger('click');
        await flushPromises();

        expect(
            wrapper.find('[data-test="student-list-notice"]').text(),
        ).toContain('A situação mudou.');
        expect(wrapper.find('[data-test="student-list-confirm"]').text()).toBe(
            'Inscrever 0',
        );
        expect(wrapper.emitted('imported')).toBeUndefined();
    });

    /** Duas fichas existentes; `shared` diz se o número da linha 3 passou a ser de duas. */
    const associations = (
        decided: boolean,
        shared: boolean,
        keptDecision = decided,
    ) =>
        preview({
            rows: [2, 3].map((line) => {
                const isDecided = line === 2 ? keptDecision : decided;

                return row({
                    line_number: line,
                    category: 'association_pending',
                    action: isDecided
                        ? 'associate_existing'
                        : 'pending_decision',
                    needs_decision: !isDecided,
                    unambiguous_association: !(shared && line === 3),
                    match: {
                        source: 'record',
                        reference: `S${line}`,
                        name: 'Ana Fictícia',
                        number: `A${line}`,
                    },
                });
            }),
            to_enroll_count: [keptDecision, decided].filter(Boolean).length,
        });

    async function associateAll() {
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
        });
        await paste(wrapper);
        await wrapper
            .find('[data-test="student-list-associate-all"]')
            .trigger('click');
        await flushPromises();

        return wrapper;
    }

    const sentDecisions = (call: number) =>
        JSON.parse(fetchMock.mock.calls[call][1].body).decisions;
    const onlyLineTwo = { '2': { confirm_association: true } };

    it('drops a collective choice on the changed line only, when the confirmation is refused', async () => {
        fetchMock
            .mockResolvedValueOnce(response(200, associations(false, false)))
            .mockResolvedValueOnce(response(200, associations(true, false)))
            .mockResolvedValueOnce(
                response(409, {
                    message: 'A situação mudou.',
                    preview: associations(true, true),
                }),
            )
            .mockResolvedValueOnce(
                response(200, associations(false, true, true)),
            );
        const wrapper = await associateAll();

        await wrapper
            .find('[data-test="student-list-confirm"]')
            .trigger('click');
        await flushPromises();

        expect(sentDecisions(3)).toEqual(onlyLineTwo);
        expect(
            wrapper.find('[data-test="student-list-notice"]').text(),
        ).toContain('A situação mudou.');
        expect(
            wrapper.find('[data-test="student-list-redecide"]').text(),
        ).toContain('a linha 3');
        expect(wrapper.find('[data-test="student-list-confirm"]').text()).toBe(
            'Inscrever 1',
        );
    });

    it('drops a collective choice when the line changed before the collective preview came back', async () => {
        fetchMock
            .mockResolvedValueOnce(response(200, associations(false, false)))
            .mockResolvedValueOnce(response(200, associations(true, true)))
            .mockResolvedValueOnce(
                response(200, associations(false, true, true)),
            );
        const wrapper = await associateAll();

        expect(sentDecisions(2)).toEqual(onlyLineTwo);
        expect(
            wrapper.find('[data-test="student-list-redecide"]').text(),
        ).toContain('a linha 3');
        expect(wrapper.find('[data-test="student-list-confirm"]').text()).toBe(
            'Inscrever 1',
        );
    });

    it('does not allow confirming a preview computed with dropped choices if it cannot be read again', async () => {
        fetchMock
            .mockResolvedValueOnce(response(200, associations(false, false)))
            .mockResolvedValueOnce(response(200, associations(true, true)))
            .mockResolvedValueOnce(response(429, { message: 'Too Many' }));
        const wrapper = await associateAll();

        expect(
            wrapper
                .find('[data-test="student-list-confirm"]')
                .attributes('disabled'),
        ).toBeDefined();
        expect(
            wrapper.find('[data-test="student-list-failure"]').exists(),
        ).toBe(true);
    });

    const textOf = (wrapper: ReturnType<typeof mount>, test: string) =>
        wrapper.find(`[data-test="${test}"]`).text().replace(/\s+/g, ' ');

    it.each([
        ['throttled (429)', () => response(429, { message: 'Too Many' })],
        ['offline', () => Promise.reject(new Error('rede'))],
    ])(
        'stays coherent when the reread after a 409 is %s',
        async (_label, failed) => {
            fetchMock
                .mockResolvedValueOnce(
                    response(200, associations(false, false)),
                )
                .mockResolvedValueOnce(response(200, associations(true, false)))
                .mockResolvedValueOnce(
                    response(409, {
                        message: 'A situação mudou.',
                        preview: associations(true, true),
                    }),
                )
                .mockImplementationOnce(() => Promise.resolve(failed()));
            const wrapper = await associateAll();

            await wrapper
                .find('[data-test="student-list-confirm"]')
                .trigger('click');
            await flushPromises();

            expect(wrapper.text()).not.toContain('decisões mantêm-se');
            expect(textOf(wrapper, 'student-list-redecide')).toContain(
                'a linha 3',
            );
            expect(textOf(wrapper, 'student-list-outdated')).toContain(
                'volte a premir «Pré-visualizar»',
            );
            const button = wrapper.find('[data-test="student-list-confirm"]');
            expect(button.text()).toBe('Inscrever 1');
            expect(button.attributes('disabled')).toBeDefined();
            expect(textOf(wrapper, 'student-list-summary')).toContain(
                '1 a inscrever; 1 a aguardar a sua decisão',
            );
            expect(wrapper.find('tr[data-line="3"]').text()).toContain(
                'Aguarda a sua decisão',
            );

            // Ler outra vez resolve.
            fetchMock.mockResolvedValueOnce(
                response(200, associations(false, true, true)),
            );
            await wrapper
                .find('[data-test="student-list-preview"]')
                .trigger('click');
            await flushPromises();
            expect(
                wrapper.find('[data-test="student-list-outdated"]').exists(),
            ).toBe(false);
            expect(textOf(wrapper, 'student-list-redecide')).toContain(
                'a linha 3',
            );
            expect(
                wrapper
                    .find('[data-test="student-list-confirm"]')
                    .attributes('disabled'),
            ).toBeUndefined();
        },
    );

    /** Três fichas por decidir; `changed` são as linhas que passaram a ter outra ficha. */
    const three = (decided: number[], changed: number[] = []) =>
        preview({
            rows: [2, 3, 4].map((line) =>
                row({
                    line_number: line,
                    category: 'association_pending',
                    action: decided.includes(line)
                        ? 'associate_existing'
                        : 'pending_decision',
                    needs_decision: !decided.includes(line),
                    unambiguous_association: true,
                    match: {
                        source: 'record',
                        reference: changed.includes(line)
                            ? `N${line}`
                            : `S${line}`,
                        name: 'Ana Fictícia',
                        number: `A${line}`,
                    },
                }),
            ),
            to_enroll_count: decided.length,
        });

    async function confirmAfterChange(
        changed: number[],
        kept: number[],
        after = three(kept, changed),
    ) {
        fetchMock
            .mockResolvedValueOnce(response(200, three([])))
            .mockResolvedValueOnce(response(200, three([2, 3, 4])))
            .mockResolvedValueOnce(
                response(409, { message: 'A situação mudou.', preview: after }),
            )
            .mockResolvedValueOnce(response(200, after));
        const wrapper = await associateAll();
        await wrapper
            .find('[data-test="student-list-confirm"]')
            .trigger('click');
        await flushPromises();

        return wrapper;
    }

    it('lists the lines to decide again in plural, with «e» before the last', async () => {
        const two = await confirmAfterChange([2, 3], [4]);
        expect(textOf(two, 'student-list-redecide')).toBe(
            'As suas escolhas foram retiradas porque a informação mudou: decida de novo as linhas 2 e 3.',
        );

        fetchMock.mockReset();
        const all = await confirmAfterChange([2, 3, 4], []);
        expect(textOf(all, 'student-list-redecide')).toContain(
            'as linhas 2, 3 e 4.',
        );
    });

    it('keeps reminding the other lines after one of them is decided', async () => {
        const wrapper = await confirmAfterChange([2, 3], [4]);
        const radio = wrapper.find('tr[data-line="2"] input[type="radio"]');

        // Um pedido falhado não apaga o lembrete.
        fetchMock.mockResolvedValueOnce(response(429, { message: 'Too Many' }));
        await radio.setValue(true);
        await flushPromises();
        expect(textOf(wrapper, 'student-list-redecide')).toContain(
            'as linhas 2 e 3',
        );

        fetchMock.mockResolvedValueOnce(response(200, three([2, 4], [2, 3])));
        await radio.setValue(true);
        await flushPromises();
        expect(textOf(wrapper, 'student-list-redecide')).toBe(
            'A sua escolha foi retirada porque a informação mudou: decida de novo a linha 3.',
        );

        // «Limpar decisão» é escolha da docente: a linha 2 não volta ao lembrete.
        fetchMock.mockResolvedValueOnce(response(200, three([4], [2, 3])));
        await wrapper.find('tr[data-line="2"] button').trigger('click');
        await flushPromises();
        expect(textOf(wrapper, 'student-list-redecide')).toContain(
            'a linha 3.',
        );
        expect(textOf(wrapper, 'student-list-redecide')).not.toContain('2');
    });

    it('says why a choice disappeared when the line no longer has options, without a 409', async () => {
        const gone = preview({
            rows: [
                row({
                    line_number: 2,
                    category: 'already_enrolled',
                    action: 'none',
                }),
            ],
            to_enroll_count: 0,
        });
        const duplicate = (action: string) =>
            preview({
                rows: [
                    row({
                        category: 'possible_duplicate',
                        action,
                        match: {
                            source: 'enrolled',
                            reference: 'S1',
                            name: 'Ana Fictícia',
                            number: null,
                        },
                    }),
                ],
            });
        fetchMock
            .mockResolvedValueOnce(response(200, duplicate('pending_decision')))
            .mockResolvedValueOnce(response(200, duplicate('create_student')))
            .mockResolvedValueOnce(response(200, gone))
            .mockResolvedValueOnce(response(200, gone));
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
        });

        await paste(wrapper);
        await wrapper.findAll('input[type="radio"]')[1].trigger('change');
        await flushPromises();
        await wrapper
            .find('[data-test="student-list-preview"]')
            .trigger('click');
        await flushPromises();

        expect(textOf(wrapper, 'student-list-dropped')).toBe(
            'A sua escolha na linha 2 foi retirada porque a informação mudou: essa linha já não pede decisão (veja a situação na tabela).',
        );
        expect(
            wrapper.find('[data-test="student-list-redecide"]').exists(),
        ).toBe(false);
    });

    it('locks every control while the confirmation is running', async () => {
        fetchMock
            .mockResolvedValueOnce(response(200, associations(false, false)))
            .mockResolvedValueOnce(
                response(200, associations(false, false, true)),
            );
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
        });
        await paste(wrapper);
        // Uma linha decidida, para existir também «Limpar decisão».
        await wrapper.find('input[type="radio"]').setValue(true);
        await flushPromises();

        const controls = () => [
            ...wrapper.findAll('textarea, input, select, button'),
        ];
        // Caixa de texto, pré-visualizar, cancelar, cabeçalho, colunas, associar, rádios,
        // limpar decisão e inscrever: todos usáveis antes.
        const count = controls().length;
        expect(count).toBeGreaterThanOrEqual(11);
        expect(
            controls().filter((c) => c.attributes('disabled') !== undefined),
        ).toHaveLength(0);

        fetchMock.mockReturnValueOnce(new Promise(() => {}));
        await wrapper
            .find('[data-test="student-list-confirm"]')
            .trigger('click');

        expect(controls()).toHaveLength(count);

        for (const control of controls()) {
            expect(
                control.attributes('disabled'),
                control.html(),
            ).toBeDefined();
        }
    });

    it('does not let the text change while a preview is running', async () => {
        fetchMock.mockResolvedValueOnce(response(200, preview()));
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
        });
        await paste(wrapper);
        const area = () => wrapper.find('[data-test="student-list-text"]');

        let release: (value: unknown) => void = () => {};
        fetchMock.mockReturnValueOnce(
            new Promise((resolve) => {
                release = resolve;
            }),
        );
        await wrapper
            .find('[data-test="student-list-preview"]')
            .trigger('click');
        expect(area().attributes('readonly')).toBeDefined();
        // Colar numa caixa só de leitura dispara o evento na mesma: nada acontece.
        await area().trigger('paste');
        await new Promise((resolve) => setTimeout(resolve, 5));
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(wrapper.find('[data-test="student-list-rows"]').exists()).toBe(
            true,
        );

        release(response(200, preview()));
        await flushPromises();
        expect(area().attributes('readonly')).toBeUndefined();
    });

    describe('two lines pointing to the same record', () => {
        const match = {
            source: 'record',
            reference: 'R1',
            name: 'Ana Fictícia',
            number: 'F001',
        };
        const lines = (owner: number, second: string) =>
            preview({
                rows: [
                    row({
                        line_number: 2,
                        number: 'F001',
                        category: 'association_pending',
                        action: owner === 2 ? 'associate_existing' : 'none',
                        match,
                        warnings: [
                            'Há 2 fichas com o número F001: «Ana Fictícia», «Joana Outra».',
                        ],
                    }),
                    row({
                        line_number: 3,
                        number: null,
                        category: 'possible_duplicate',
                        action: second,
                        match,
                        same_record_as_line: owner,
                    }),
                ],
                to_enroll_count: 1,
            });

        it('never offers the record to the second line and sends «é o mesmo estudante»', async () => {
            fetchMock
                .mockResolvedValueOnce(
                    response(200, lines(2, 'pending_decision')),
                )
                .mockResolvedValueOnce(response(200, lines(2, 'none')));
            const wrapper = mount(StudentListImport, {
                props: { classUlid: 'U1' },
            });
            await paste(wrapper);

            const second = wrapper.find('tr[data-line="3"]');
            expect(second.findAll('input[type="radio"]')).toHaveLength(2);
            expect(second.text()).toContain(
                'É o mesmo estudante da linha 2: não inscrever outra vez',
            );
            expect(second.text()).not.toContain('usar a ficha existente');
            expect(wrapper.find('tr[data-line="2"]').text()).toContain(
                'Há 2 fichas com o número F001',
            );

            await second.findAll('input[type="radio"]')[0].trigger('change');
            await flushPromises();
            const sent = JSON.parse(fetchMock.mock.calls[1][1].body);
            expect(sent.decisions).toEqual({
                '3': { is_same_enrolled: true },
            });
        });

        /** Linhas só com o nome e uma ficha: `owner` representa o estudante; as outras referem-na. */
        const homonyms = (
            owner: number,
            actions: Record<number, string>,
            creates = false,
        ) =>
            preview({
                rows: Object.entries(actions).map(([line, action]) =>
                    row({
                        line_number: Number(line),
                        number: null,
                        category: 'possible_duplicate',
                        action,
                        match,
                        same_record_as_line:
                            Number(line) === owner ? null : owner,
                        may_use_record: Number(line) !== owner && creates,
                    }),
                ),
            });
        const choose = async (
            wrapper: ReturnType<typeof mount>,
            line: number,
            label: string,
        ) => {
            const option = wrapper
                .findAll(`tr[data-line="${line}"] label`)
                .find((candidate) => candidate.text().includes(label));
            await option!.find('input').trigger('change');
            await flushPromises();
        };
        const checked = (wrapper: ReturnType<typeof mount>, line: number) =>
            wrapper
                .findAll(`tr[data-line="${line}"] label`)
                .filter(
                    (label) =>
                        (label.find('input').element as HTMLInputElement)
                            .checked,
                )
                .map((label) => label.text());

        it('keeps «é o mesmo estudante da linha 2» when line 2 creates a new record', async () => {
            const pending = { 2: 'pending_decision', 3: 'pending_decision' };
            fetchMock
                .mockResolvedValueOnce(response(200, homonyms(2, pending)))
                .mockResolvedValueOnce(
                    response(
                        200,
                        homonyms(2, { 2: 'pending_decision', 3: 'none' }),
                    ),
                )
                .mockResolvedValueOnce(
                    response(
                        200,
                        homonyms(2, { 2: 'create_student', 3: 'none' }, true),
                    ),
                );
            const wrapper = mount(StudentListImport, {
                props: { classUlid: 'U1' },
            });
            await paste(wrapper);

            await choose(wrapper, 3, 'mesmo estudante da linha 2');
            await choose(wrapper, 2, 'outra pessoa');

            expect(fetchMock).toHaveBeenCalledTimes(3);
            expect(
                JSON.parse(fetchMock.mock.calls[2][1].body).decisions,
            ).toEqual({
                '2': { is_other_person: true },
                '3': { is_same_enrolled: true },
            });
            expect(checked(wrapper, 3)).toEqual([
                'É o mesmo estudante da linha 2: não inscrever outra vez',
            ]);
            // A ficha existente continua disponível para a linha 3, sem se confundir com «a mesma da linha 2».
            const third = wrapper.find('tr[data-line="3"]').text();
            expect(third).toContain(
                'É o estudante da ficha existente «Ana Fictícia»',
            );
            expect(third).not.toContain('É a mesma pessoa');
            expect(
                wrapper.find('[data-test="student-list-redecide"]').exists(),
            ).toBe(false);
        });

        it.each([
            ['her own choice', 'R1', 'mudou o que decidiu noutra linha'],
            ['the information', 'S9', 'a informação mudou'],
        ])(
            'flags «linha 2» becoming «linha 4» and blames %s',
            async (_cause, referenceAfter, why) => {
                const three = (
                    owner: number,
                    actions: Record<number, string>,
                ) => homonyms(owner, actions, true);
                const initial = three(2, {
                    2: 'create_student',
                    3: 'none',
                    4: 'pending_decision',
                });
                const draft = three(4, {
                    2: 'create_student',
                    3: 'none',
                    4: 'associate_existing',
                });
                // Na segunda variante, a ficha de OUTRA linha também mudou entretanto.
                const after = preview({
                    rows: draft.rows.map((candidate) => ({
                        ...candidate,
                        match:
                            candidate.line_number === 2
                                ? { ...match, reference: referenceAfter }
                                : match,
                    })),
                });
                const before = preview({
                    rows: initial.rows.map((candidate) => ({
                        ...candidate,
                        match,
                    })),
                });
                fetchMock
                    .mockResolvedValueOnce(response(200, before))
                    .mockResolvedValueOnce(response(200, before))
                    .mockResolvedValueOnce(response(200, after))
                    .mockResolvedValue(response(200, after));
                const wrapper = mount(StudentListImport, {
                    props: { classUlid: 'U1' },
                });
                await paste(wrapper);

                await choose(wrapper, 3, 'mesmo estudante da linha 2');
                await choose(wrapper, 4, 'da ficha existente');

                const sent = JSON.parse(
                    fetchMock.mock.calls.at(-1)![1].body,
                ).decisions;
                expect(sent['3']).toBeUndefined();
                const reminder = wrapper
                    .find('[data-test="student-list-redecide"]')
                    .text();
                expect(reminder).toContain(why);
                expect(reminder).toContain('a linha 3');
                expect(reminder).toContain('Também é válido não decidir agora');
                expect(checked(wrapper, 3)).toEqual([]);
            },
        );
    });

    it('never creates by default a line whose number belongs to a record that cannot be used', async () => {
        const flagged = (action: string) =>
            preview({
                rows: [
                    row({
                        action,
                        warnings: ['Existe outra ficha com o número A001.'],
                        requires_new_record_choice: true,
                    }),
                ],
                to_enroll_count: action === 'create_student' ? 1 : 0,
                pending_decision_count: action === 'create_student' ? 0 : 1,
            });
        fetchMock
            .mockResolvedValueOnce(response(200, flagged('pending_decision')))
            .mockResolvedValueOnce(response(200, flagged('create_student')));
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
        });
        await paste(wrapper);

        const radios = wrapper.findAll('input[type="radio"]');
        expect(radios).toHaveLength(1);
        expect((radios[0].element as HTMLInputElement).checked).toBe(false);
        expect(wrapper.text()).toContain('Criar ficha nova e inscrever');
        expect(
            wrapper
                .find('[data-test="student-list-confirm"]')
                .attributes('disabled'),
        ).toBeDefined();
        expect(
            wrapper.find('[data-test="student-list-associate-all"]').exists(),
        ).toBe(false);

        await radios[0].trigger('change');
        await flushPromises();
        expect(JSON.parse(fetchMock.mock.calls[1][1].body).decisions).toEqual({
            '2': { is_other_person: true },
        });
        expect(wrapper.find('[data-test="student-list-confirm"]').text()).toBe(
            'Inscrever 1',
        );
    });

    it('re-previews with the teacher decision on a possible duplicate', async () => {
        const duplicate = row({
            category: 'possible_duplicate',
            action: 'pending_decision',
            needs_decision: true,
            match: {
                source: 'enrolled',
                reference: 'S1',
                name: 'Ana Fictícia',
                number: null,
            },
        });
        fetchMock
            .mockResolvedValueOnce(
                response(
                    200,
                    preview({
                        rows: [duplicate],
                        to_enroll_count: 0,
                        pending_decision_count: 1,
                    }),
                ),
            )
            .mockResolvedValueOnce(response(200, preview()));
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
        });

        await paste(wrapper);
        await wrapper.findAll('input[type="radio"]')[1].trigger('change');
        await flushPromises();

        const sent = JSON.parse(fetchMock.mock.calls[1][1].body);
        expect(sent.decisions).toEqual({ '2': { is_other_person: true } });
    });

    it('a repetição de outra linha da lista não se diz «já inscrito»', async () => {
        const repeated = row({
            line_number: 3,
            number: null,
            category: 'possible_duplicate',
            action: 'pending_decision',
            needs_decision: true,
            related_lines: [2],
            match: null,
        });
        fetchMock.mockResolvedValueOnce(
            response(
                200,
                preview({
                    rows: [row(), repeated],
                    to_enroll_count: 1,
                    pending_decision_count: 1,
                }),
            ),
        );
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
        });

        await paste(wrapper);

        expect(wrapper.text()).toContain(
            'É o mesmo estudante da linha 2: não inscrever outra vez',
        );
        expect(wrapper.text()).not.toContain('É o mesmo estudante já inscrito');
    });

    it('várias linhas relacionadas dizem-se no plural', async () => {
        const repeated = row({
            line_number: 4,
            number: null,
            category: 'possible_duplicate',
            action: 'pending_decision',
            needs_decision: true,
            related_lines: [2, 3],
            match: null,
        });
        fetchMock.mockResolvedValueOnce(
            response(
                200,
                preview({
                    rows: [row(), row({ line_number: 3 }), repeated],
                    to_enroll_count: 2,
                    pending_decision_count: 1,
                }),
            ),
        );
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
        });

        await paste(wrapper);

        expect(wrapper.text()).toContain(
            'É o mesmo estudante das linhas 2 e 3: não inscrever outra vez',
        );
    });

    it('se a linha relacionada não pode ser inscrita (conflito), diz que esta também fica de fora', async () => {
        const conflicted = row({
            category: 'conflict',
            action: 'none',
            reason: 'Conflito: o número A001 aparece com nomes diferentes (linhas 2, 4).',
        });
        const repeated = row({
            line_number: 3,
            number: null,
            category: 'possible_duplicate',
            action: 'pending_decision',
            needs_decision: true,
            related_lines: [2],
            match: null,
        });
        fetchMock.mockResolvedValueOnce(
            response(
                200,
                preview({
                    rows: [conflicted, repeated],
                    to_enroll_count: 0,
                    pending_decision_count: 1,
                    can_confirm: false,
                }),
            ),
        );
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
        });

        await paste(wrapper);

        expect(wrapper.text()).toContain(
            'É o mesmo estudante da linha 2, que tem um problema e não é inscrita: esta linha também fica de fora',
        );
        expect(wrapper.text()).not.toContain('não inscrever outra vez');
    });

    it('o motivo que só repete o selo não se mostra; o que acrescenta, mostra-se', async () => {
        fetchMock.mockResolvedValueOnce(
            response(
                200,
                preview({
                    rows: [
                        row(),
                        row({
                            line_number: 3,
                            number: null,
                            reason: 'Nova inscrição, sem número.',
                        }),
                    ],
                    to_enroll_count: 2,
                }),
            ),
        );
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
        });

        await paste(wrapper);

        const rows = wrapper.get('[data-test="student-list-rows"]').text();
        expect(rows).not.toContain('Nova inscrição.');
        expect(rows).toContain('Nova inscrição, sem número.');
    });

    it('announces server validation errors', async () => {
        fetchMock.mockResolvedValueOnce(
            response(422, {
                errors: { text: ['A lista tem mais de 500 linhas de dados.'] },
            }),
        );
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
        });

        await paste(wrapper);

        const alert = wrapper.find('[role="alert"]');
        expect(alert.text()).toContain('500 linhas');
    });

    it('keeps the preview and the earlier decisions when a decision is throttled (429), in pt-PT', async () => {
        const pending = (line: number) =>
            row({
                line_number: line,
                name: `Estudante Fictício ${line}`,
                category: 'association_pending',
                needs_decision: true,
                action: 'associate_record',
            });
        fetchMock
            .mockResolvedValueOnce(
                response(
                    200,
                    preview({
                        rows: [pending(2), pending(3)],
                        to_enroll_count: 0,
                        pending_decision_count: 2,
                        can_confirm: false,
                    }),
                ),
            )
            .mockResolvedValueOnce(
                response(
                    200,
                    preview({
                        rows: [pending(2), pending(3)],
                        to_enroll_count: 1,
                        pending_decision_count: 1,
                        can_confirm: true,
                    }),
                ),
            )
            .mockResolvedValueOnce(
                response(429, { message: 'Too Many Attempts.' }),
            );
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
            attachTo: document.body,
        });

        await paste(wrapper);
        const radios = () => wrapper.findAll('input[type="radio"]');
        await radios()[0].setValue(true);
        await flushPromises();
        await radios()[1].setValue(true);
        await flushPromises();

        const alert = wrapper.find('[data-test="student-list-failure"]');
        expect(alert.text()).toContain('Demasiados pedidos seguidos');
        expect(wrapper.text()).not.toContain('Too Many Attempts');
        // A pré-visualização continua, com a decisão que o servidor aceitou; a recusada é desfeita.
        expect(wrapper.find('[data-test="student-list-rows"]').exists()).toBe(
            true,
        );
        expect((radios()[0].element as HTMLInputElement).checked).toBe(true);
        expect((radios()[1].element as HTMLInputElement).checked).toBe(false);
        expect(
            wrapper.find('[data-test="student-list-confirm"]').text(),
        ).toContain('1');
        wrapper.unmount();
    });

    it('keeps the preview when the confirmation is throttled (429), in pt-PT', async () => {
        fetchMock
            .mockResolvedValueOnce(response(200, preview()))
            .mockResolvedValueOnce(
                response(429, { message: 'Too Many Attempts.' }),
            );
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
        });

        await paste(wrapper);
        await wrapper
            .find('[data-test="student-list-confirm"]')
            .trigger('click');
        await flushPromises();

        expect(
            wrapper.find('[data-test="student-list-failure"]').text(),
        ).toContain('Demasiados pedidos seguidos');
        expect(wrapper.text()).not.toContain('Too Many Attempts');
        expect(wrapper.find('[data-test="student-list-rows"]').exists()).toBe(
            true,
        );
    });

    it('restores the header checkbox when its preview is throttled (429), and locks it while a preview runs', async () => {
        fetchMock
            .mockResolvedValueOnce(response(200, preview()))
            .mockResolvedValueOnce(
                response(429, { message: 'Too Many Attempts.' }),
            );
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
        });

        await paste(wrapper);
        const header = () =>
            wrapper.find('[data-test="student-list-header"]')
                .element as HTMLInputElement;
        expect(header().checked).toBe(true);

        let release: (value: unknown) => void = () => {};
        fetchMock.mockReset();
        fetchMock.mockReturnValueOnce(
            new Promise((resolve) => {
                release = resolve;
            }),
        );
        await wrapper.find('[data-test="student-list-header"]').setValue(false);
        // Com o pedido em curso, a caixa não se pode usar outra vez (nada de dois pedidos em paralelo).
        expect(header().disabled).toBe(true);

        release(response(429, { message: 'Too Many Attempts.' }));
        await flushPromises();

        expect(header().disabled).toBe(false);
        expect(header().checked).toBe(true);
        expect(
            wrapper.find('[data-test="student-list-failure"]').text(),
        ).toContain('Demasiados pedidos seguidos');
        expect(wrapper.find('[data-test="student-list-rows"]').exists()).toBe(
            true,
        );
    });
    describe('confirming the unambiguous associations at once', () => {
        const record = (line: number) => ({
            source: 'record',
            reference: `R${line}`,
            name: `Estudante Fictício ${line}`,
            number: `A00${line}`,
        });
        const pending = (line: number, unambiguous: boolean) =>
            row({
                line_number: line,
                name: `Estudante Fictício ${line}`,
                number: `A00${line}`,
                category: 'association_pending',
                action: 'pending_decision',
                needs_decision: true,
                match: record(line),
                unambiguous_association: unambiguous,
            });
        const rows = () => [
            pending(2, true),
            pending(3, true),
            pending(4, true),
            // Duas fichas com o mesmo número e nome: só linha a linha.
            pending(5, false),
            row({
                line_number: 6,
                name: 'Estudante Fictício 6',
                number: null,
                category: 'possible_duplicate',
                action: 'pending_decision',
                needs_decision: true,
                match: record(6),
            }),
            row({
                line_number: 7,
                name: 'Estudante Fictício 7',
                category: 'conflict',
                action: 'none',
            }),
        ];
        const pendingPreview = () =>
            preview({
                rows: rows(),
                to_enroll_count: 0,
                pending_decision_count: 5,
            });
        const radiosOf = (wrapper: ReturnType<typeof mount>, line: number) =>
            wrapper
                .findAll(`tr[data-line="${line}"] input[type="radio"]`)
                .map((radio) => radio.element as HTMLInputElement);
        const button = (wrapper: ReturnType<typeof mount>) =>
            wrapper.find('[data-test="student-list-associate-all"]');

        it('confirms only the undecided unambiguous rows in one preview request', async () => {
            fetchMock
                .mockResolvedValueOnce(response(200, pendingPreview()))
                .mockResolvedValueOnce(
                    response(
                        200,
                        preview({
                            rows: rows(),
                            to_enroll_count: 1,
                            pending_decision_count: 4,
                        }),
                    ),
                )
                .mockResolvedValueOnce(
                    response(
                        200,
                        preview({
                            rows: rows(),
                            to_enroll_count: 3,
                            pending_decision_count: 2,
                        }),
                    ),
                );
            const wrapper = mount(StudentListImport, {
                props: { classUlid: 'U1' },
            });

            await paste(wrapper);
            expect(button(wrapper).text()).toBe(
                'Confirmar as 3 associações com o mesmo número e nome',
            );
            expect(wrapper.text()).toContain(
                'As outras continuam a pedir decisão linha a linha.',
            );

            // Uma já decidida à mão: sai da contagem e o botão não lhe toca.
            await wrapper
                .find('tr[data-line="4"] input[type="radio"]')
                .setValue(true);
            await flushPromises();
            expect(button(wrapper).text()).toBe(
                'Confirmar as 2 associações com o mesmo número e nome',
            );

            await button(wrapper).trigger('click');
            await flushPromises();

            expect(fetchMock).toHaveBeenCalledTimes(3);
            const sent = JSON.parse(fetchMock.mock.calls[2][1].body);
            expect(sent.decisions).toEqual({
                '2': { confirm_association: true },
                '3': { confirm_association: true },
                '4': { confirm_association: true },
            });
            expect(radiosOf(wrapper, 2)[0].checked).toBe(true);
            expect(radiosOf(wrapper, 3)[0].checked).toBe(true);
            expect(radiosOf(wrapper, 5)[0].checked).toBe(false);
            expect(radiosOf(wrapper, 6).every((radio) => !radio.checked)).toBe(
                true,
            );
            // Já não há inequívocas por decidir; a inscrição continua a pedir o seu clique.
            expect(button(wrapper).exists()).toBe(false);
            expect(
                wrapper.find('[data-test="student-list-confirm"]').text(),
            ).toBe('Inscrever 3');
            expect(wrapper.emitted('imported')).toBeUndefined();

            // «Limpar decisão» continua a funcionar linha a linha.
            fetchMock.mockResolvedValueOnce(response(200, pendingPreview()));
            await wrapper.find('tr[data-line="2"] button').trigger('click');
            await flushPromises();
            const cleared = JSON.parse(fetchMock.mock.calls[3][1].body);
            expect(cleared.decisions).toEqual({
                '3': { confirm_association: true },
                '4': { confirm_association: true },
            });
            expect(button(wrapper).text()).toBe(
                'Confirmar a associação com o mesmo número e nome',
            );
        });

        it('rolls every one of them back when the request is throttled (429), in pt-PT', async () => {
            fetchMock
                .mockResolvedValueOnce(response(200, pendingPreview()))
                .mockResolvedValueOnce(
                    response(429, { message: 'Too Many Attempts.' }),
                );
            const wrapper = mount(StudentListImport, {
                props: { classUlid: 'U1' },
                attachTo: document.body,
            });

            await paste(wrapper);
            await button(wrapper).trigger('click');
            await flushPromises();

            expect(fetchMock).toHaveBeenCalledTimes(2);
            expect(
                wrapper.find('[data-test="student-list-failure"]').text(),
            ).toContain('Demasiados pedidos seguidos');
            expect(wrapper.text()).not.toContain('Too Many Attempts');

            for (const line of [2, 3, 4, 5]) {
                expect(radiosOf(wrapper, line)[0].checked).toBe(false);
            }

            expect(
                wrapper.find('[data-test="student-list-rows"]').exists(),
            ).toBe(true);
            expect(button(wrapper).text()).toBe(
                'Confirmar as 3 associações com o mesmo número e nome',
            );
            expect(button(wrapper).attributes('disabled')).toBeUndefined();
            wrapper.unmount();
        });

        it('is disabled while a preview runs', async () => {
            fetchMock.mockResolvedValueOnce(response(200, pendingPreview()));
            const wrapper = mount(StudentListImport, {
                props: { classUlid: 'U1' },
            });

            await paste(wrapper);
            let release: (value: unknown) => void = () => {};
            fetchMock.mockReturnValueOnce(
                new Promise((resolve) => {
                    release = resolve;
                }),
            );
            // Outra decisão em curso: o botão fica visível mas não se pode usar.
            await wrapper
                .find('tr[data-line="4"] input[type="radio"]')
                .setValue(true);
            expect(button(wrapper).attributes('disabled')).toBeDefined();
            await button(wrapper).trigger('click');
            expect(fetchMock).toHaveBeenCalledTimes(2);

            release(response(200, pendingPreview()));
            await flushPromises();
            expect(button(wrapper).attributes('disabled')).toBeUndefined();
        });

        it('is hidden when no row is an undecided unambiguous association', async () => {
            fetchMock.mockResolvedValueOnce(
                response(
                    200,
                    preview({
                        rows: rows().filter(
                            (candidate) =>
                                candidate.unambiguous_association !== true,
                        ),
                        to_enroll_count: 0,
                        pending_decision_count: 2,
                    }),
                ),
            );
            const wrapper = mount(StudentListImport, {
                props: { classUlid: 'U1' },
            });

            await paste(wrapper);

            expect(
                wrapper.find('[data-test="student-list-rows"]').exists(),
            ).toBe(true);
            expect(button(wrapper).exists()).toBe(false);
        });
    });
});

describe('StudentListImport depois de repor uma inscrição', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('volta a pré-visualizar o mesmo texto, sem o perder', async () => {
        const fetchMock = vi.fn().mockResolvedValue(response(200, preview()));
        vi.stubGlobal('fetch', fetchMock);
        const wrapper = mount(StudentListImport, {
            props: { classUlid: 'U1' },
        });
        await paste(wrapper);

        await (
            wrapper.vm as unknown as { refresh: () => Promise<void> }
        ).refresh();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(fetchMock.mock.calls[1][1].body).toBe(
            fetchMock.mock.calls[0][1].body,
        );
        expect(
            (
                wrapper.get('[data-test="student-list-text"]')
                    .element as HTMLTextAreaElement
            ).value,
        ).toContain('Ana Fictícia');
        expect(wrapper.find('[data-test="student-list-rows"]').exists()).toBe(
            true,
        );
    });
});
