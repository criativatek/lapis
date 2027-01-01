import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import SubjectHomonymsDialog from './SubjectHomonymsDialog.vue';
import type { SubjectAmbiguityGroup } from './SubjectHomonymsDialog.vue';

const { forms } = vi.hoisted(() => ({
    forms: [] as Record<string, unknown>[],
}));

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({
            ...data,
            processing: false,
            errors: {},
            post: vi.fn(),
        });
        forms.push(form);

        return form;
    },
}));

const wrappers: VueWrapper[] = [];

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
    forms.splice(0);
    document.body.innerHTML = '';
});

function group(
    overrides: Partial<SubjectAmbiguityGroup> = {},
): SubjectAmbiguityGroup {
    return {
        key: 'subject-g1',
        name: 'Matemática',
        needs_decision: true,
        candidates: [
            {
                key: 'file:A',
                ulid: 'A',
                code: 'MAT7',
                origin: 'file',
                in_destination: false,
                destination_classes: [],
            },
            {
                key: 'file:B',
                ulid: 'B',
                code: 'MAT8',
                origin: 'file',
                in_destination: false,
                destination_classes: [],
            },
            {
                key: 'destination:C',
                ulid: 'C',
                code: 'MAT',
                origin: 'destination',
                in_destination: true,
                destination_classes: ['9.º X'],
            },
        ],
        components: [
            {
                key: 'elements-1',
                automatic: null,
                choice: null,
                classes: [
                    {
                        label: '7.º A',
                        academic_year: '2026/2027',
                        students: 2,
                        profile: 'Matemática 7.º ano',
                    },
                ],
                profiles: [],
                domains: [],
            },
            {
                key: 'elements-2',
                automatic: null,
                choice: null,
                classes: [
                    { label: '8.º C', academic_year: '2025/2026', students: 1 },
                ],
                profiles: [],
                domains: [],
            },
        ],
        ...overrides,
    };
}

async function mountDialog(groups: SubjectAmbiguityGroup[]) {
    const wrapper = mount(SubjectHomonymsDialog, {
        props: { importUlid: 'IMPORT', groups, open: true },
        attachTo: document.body,
    });
    wrappers.push(wrapper);
    await flushPromises();

    return wrapper;
}

const find = (selector: string) =>
    document.body.querySelector<HTMLElement>(selector);

describe('SubjectHomonymsDialog', () => {
    it('mostra, para cada turma, o que ajuda a decidir e as disciplinas possíveis', async () => {
        await mountDialog([group()]);
        const text =
            find('[data-test="subject-homonyms-dialog"]')?.textContent ?? '';

        expect(text).toContain('«Matemática»: 3 disciplinas possíveis');
        expect(text).toContain('ficam ambos nessa disciplina');
        expect(text).toContain('Matemática (código MAT7)');
        expect(text).toContain('Já existe nesta conta — turmas 9.º X.');
        expect(text).toContain('Turma 7.º A');
        expect(text).toContain('2026/2027, 2 alunos');
        expect(text).toContain('usa o perfil «Matemática 7.º ano»');
        expect(text).toContain(
            'Os alunos da turma continuam a ser restaurados',
        );
        expect(text).toContain('2025/2026, 1 aluno');
        expect(text).toContain('Não restaurar estes elementos');
        expect(text).toContain('Faltam 2 escolhas.');
    });

    it('só guarda quando tudo está indicado, e envia a escolha de cada conjunto', async () => {
        await mountDialog([group()]);
        const save = find(
            '[data-test="subject-homonyms-save"]',
        ) as HTMLButtonElement;
        expect(save.disabled).toBe(true);

        (
            find(
                '[data-test="subject-choice-elements-1-file:A"]',
            ) as HTMLInputElement
        ).click();
        (
            find(
                '[data-test="subject-choice-elements-2-skip"]',
            ) as HTMLInputElement
        ).click();
        await flushPromises();

        expect(
            find('[data-test="subject-homonyms-dialog"]')?.textContent,
        ).toContain('Tudo indicado.');
        expect(save.disabled).toBe(false);
        save.click();

        const form = forms[0] as {
            choices: unknown;
            post: ReturnType<typeof vi.fn>;
        };
        expect(form.post).toHaveBeenCalledWith(
            '/data-imports/IMPORT/subject-choices',
            expect.any(Object),
        );
        expect(form.choices).toEqual({
            'subject-g1': { 'elements-1': 'file:A', 'elements-2': 'skip' },
        });
    });

    it('um conjunto resolvido sem o professor aparece como resolvido, sem pergunta', async () => {
        const resolved = group();
        resolved.components[1] = {
            ...resolved.components[1],
            automatic: 'existing',
            choice: 'file:B',
        };
        await mountDialog([resolved]);

        expect(
            find('[data-test="subject-set-elements-2"]')?.textContent,
        ).toContain('estes elementos já existem nesta conta');
        expect(
            find('[data-test="subject-choice-elements-2-file:B"]'),
        ).toBeNull();
        expect(
            find('[data-test="subject-homonyms-dialog"]')?.textContent,
        ).toContain('Falta 1 escolha.');
    });

    it('um perfil é um conjunto próprio, com os seus domínios e as turmas que o usam', async () => {
        const withProfile = group();
        withProfile.components = [
            {
                key: 'elements-3',
                automatic: null,
                choice: null,
                classes: [],
                profiles: [
                    {
                        name: 'Matemática 7.º ano',
                        academic_year: '2026/2027',
                        classes: ['7.º A'],
                    },
                ],
                domains: ['Conhecimentos', 'Raciocínio'],
            },
        ];
        await mountDialog([withProfile]);
        const text =
            find('[data-test="subject-set-elements-3"]')?.textContent ?? '';

        expect(text).toContain('Perfil de avaliação «Matemática 7.º ano»');
        expect(text).toContain('usado por 7.º A');
        expect(text).toContain('Domínios: Conhecimentos, Raciocínio');
        expect(text).not.toContain('Os alunos da turma');
    });

    it('escolher a disciplina de um perfil sugere a mesma à turma que o usa', async () => {
        const linked = group();
        linked.components = [
            {
                key: 'elements-1',
                automatic: null,
                choice: null,
                classes: [
                    {
                        label: '7.º A',
                        academic_year: '2026/2027',
                        students: 2,
                        profile: 'Matemática 7.º ano',
                        profile_key: 'profile-7',
                    },
                ],
                profiles: [],
                domains: [],
            },
            {
                key: 'elements-3',
                automatic: null,
                choice: null,
                classes: [],
                profiles: [
                    {
                        key: 'profile-7',
                        name: 'Matemática 7.º ano',
                        academic_year: '2026/2027',
                        classes: ['7.º A'],
                    },
                ],
                domains: ['Conhecimentos'],
            },
        ];
        await mountDialog([linked]);

        (
            find(
                '[data-test="subject-choice-elements-3-file:B"]',
            ) as HTMLInputElement
        ).click();
        await flushPromises();

        expect(
            (
                find(
                    '[data-test="subject-choice-elements-1-file:B"]',
                ) as HTMLInputElement
            ).checked,
        ).toBe(true);
        expect(find('[data-test="subject-suggested"]')).not.toBeNull();

        // Mudar o perfil acompanha a sugestão enquanto a turma não for mexida.
        (
            find(
                '[data-test="subject-choice-elements-3-file:A"]',
            ) as HTMLInputElement
        ).click();
        await flushPromises();
        expect(
            (
                find(
                    '[data-test="subject-choice-elements-1-file:A"]',
                ) as HTMLInputElement
            ).checked,
        ).toBe(true);

        // «Não restaurar» na turma é uma escolha dela: mudar o perfil já não a altera.
        (
            find(
                '[data-test="subject-choice-elements-1-skip"]',
            ) as HTMLInputElement
        ).click();
        (
            find(
                '[data-test="subject-choice-elements-3-file:B"]',
            ) as HTMLInputElement
        ).click();
        await flushPromises();
        expect(
            (
                find(
                    '[data-test="subject-choice-elements-1-skip"]',
                ) as HTMLInputElement
            ).checked,
        ).toBe(true);
    });

    it('os domínios de uma versão anterior dizem de onde vêm e não podem ficar de fora', async () => {
        const legacy = group();
        legacy.components = [
            {
                key: 'elements-4',
                automatic: null,
                choice: null,
                classes: [],
                profiles: [],
                domains: ['Conhecimentos'],
                context: ['Perfil «Matemática 7.º ano», versão 1'],
                can_skip: false,
            },
        ];
        await mountDialog([legacy]);
        const text =
            find('[data-test="subject-set-elements-4"]')?.textContent ?? '';

        expect(text).toContain('Perfil «Matemática 7.º ano», versão 1');
        expect(text).toContain('não podem ficar de fora');
        expect(find('[data-test="subject-choice-elements-4-skip"]')).toBeNull();
    });

    it('depois de uma junção impossível, a escolha desfeita volta a aparecer marcada', async () => {
        const reopened = group();
        reopened.components[0] = {
            ...reopened.components[0],
            previous_choice: 'file:A',
        };
        await mountDialog([reopened]);

        expect(
            (
                find(
                    '[data-test="subject-choice-elements-1-file:A"]',
                ) as HTMLInputElement
            ).checked,
        ).toBe(true);
    });

    it('mostra o motivo de uma junção impossível', async () => {
        await mountDialog([
            group({
                problems: [
                    'Duas escolhas juntam na mesma disciplina elementos que não podem ficar juntos.',
                ],
            }),
        ]);

        expect(
            find('[data-test="subject-group-problems"]')?.textContent,
        ).toContain('não podem ficar juntos');
    });

    it('não mostra grupos que não precisam de decisão', async () => {
        await mountDialog([group({ needs_decision: false })]);

        expect(find('[data-test="subject-group-subject-g1"]')).toBeNull();
    });
});
