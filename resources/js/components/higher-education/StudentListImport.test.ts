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
});
