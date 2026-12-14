import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import PreviousClassStudentsPicker from './PreviousClassStudentsPicker.vue';

const mocks = vi.hoisted(() => ({ router: { post: vi.fn() } }));

vi.mock('@inertiajs/vue3', () => ({ router: mocks.router }));

const classes = [{ ulid: 'SRC1', label: '7.º A', academic_year: '2025/2026', students_count: 3 }];

const students = [
    { ulid: 'S1', name: 'Ana Costa', class_number: 3, process_number: null, photo_url: null, already_in_class: false },
    { ulid: 'S2', name: 'Rui Dias', class_number: 4, process_number: '0044', photo_url: null, already_in_class: false },
    { ulid: 'S3', name: 'Eva Lopes', class_number: 5, process_number: null, photo_url: null, already_in_class: true },
];

async function chooseSource() {
    const wrapper = mount(PreviousClassStudentsPicker, { props: { classUlid: 'NEW1', classes } });
    await wrapper.find('select').setValue('SRC1');
    await flushPromises();

    return wrapper;
}

describe('PreviousClassStudentsPicker', () => {
    beforeEach(() => {
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue({ ok: true, json: () => Promise.resolve({ data: students }) }),
        );
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        mocks.router.post.mockReset();
    });

    it('lists the active students of the chosen class with nobody selected', async () => {
        const wrapper = await chooseSource();

        expect(fetch).toHaveBeenCalledWith(
            '/classes/NEW1/previous-classes/SRC1/students',
            expect.objectContaining({ credentials: 'same-origin' }),
        );
        expect(wrapper.text()).toContain('Ana Costa');
        expect(wrapper.text()).toContain('Já na turma');
        expect(wrapper.find('[data-test="previous-add"]').attributes('disabled')).toBeDefined();
        expect(wrapper.find('[data-student="S1"]').element).toHaveProperty('checked', false);
    });

    it('selects one student and posts only that one', async () => {
        const wrapper = await chooseSource();

        await wrapper.find('[data-student="S1"]').setValue(true);
        await wrapper.find('[data-test="previous-add"]').trigger('click');

        expect(mocks.router.post).toHaveBeenCalledWith(
            '/classes/NEW1/previous-students',
            { source_class: 'SRC1', student_ulids: ['S1'] },
            expect.any(Object),
        );
    });

    it('selects everyone who can be added, never the ones already in the class', async () => {
        const wrapper = await chooseSource();

        await wrapper.find('[data-test="previous-select-all"]').setValue(true);
        await wrapper.find('[data-test="previous-add"]').trigger('click');

        expect(mocks.router.post).toHaveBeenCalledWith(
            '/classes/NEW1/previous-students',
            { source_class: 'SRC1', student_ulids: ['S1', 'S2'] },
            expect.any(Object),
        );
        expect(wrapper.find('[data-student="S3"]').attributes('disabled')).toBeDefined();
    });
});
