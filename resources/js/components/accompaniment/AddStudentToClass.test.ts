import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick, reactive } from 'vue';
import AddStudentToClass from './AddStudentToClass.vue';

const mocks = vi.hoisted(() => ({ forms: [] as Record<string, unknown>[] }));

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => {
        const form: Record<string, unknown> = reactive({
            ...data,
            errors: {},
            processing: false,
        });
        form.transform = vi.fn(() => form);
        form.clearErrors = vi.fn();
        form.post = vi.fn((_url: string, options: { onSuccess?: () => void }) =>
            options.onSuccess?.(),
        );
        mocks.forms.push(form);

        return form;
    },
}));

const classes = [
    {
        ulid: 'T1',
        label: '7.º A',
        subject: 'Português',
        academic_year: '2026/2027',
        entry_date: '2026-12-16',
    },
    {
        ulid: 'T2',
        label: '8.º B',
        subject: 'Matemática',
        academic_year: '2026/2027',
        entry_date: '2026-12-16',
    },
];

describe('AddStudentToClass', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
    });

    it('says so when there is no class to add the student to', () => {
        const wrapper = mount(AddStudentToClass, {
            props: { studentUlid: 'S1', classes: [] },
        });

        expect(wrapper.find('[data-testid="add-to-class-none"]').exists()).toBe(
            true,
        );
        expect(
            wrapper.find('[data-testid="add-to-class-submit"]').exists(),
        ).toBe(false);
    });

    it('posts the student to the existing-students route of the chosen class', async () => {
        const wrapper = mount(AddStudentToClass, {
            props: { studentUlid: 'S1', classes },
        });

        expect(
            wrapper
                .get('[data-testid="add-to-class-submit"]')
                .attributes('disabled'),
        ).toBeDefined();

        await wrapper.get('[data-testid="add-to-class-select"]').setValue('T2');
        await wrapper.get('form').trigger('submit');
        await nextTick();

        const form = mocks.forms.at(-1)!;
        expect(form.post).toHaveBeenCalledWith(
            '/classes/T2/existing-students',
            expect.any(Object),
        );
        expect(form.student_ulid).toBe('S1');
        expect(wrapper.find('[data-testid="add-to-class-done"]').exists()).toBe(
            true,
        );
    });
});
