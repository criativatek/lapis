import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import PersonalCollaborationDataNotice from './PersonalCollaborationDataNotice.vue';

describe('PersonalCollaborationDataNotice', () => {
    it('shows the sentence the server sends, as a note', () => {
        const wrapper = mount(PersonalCollaborationDataNotice, {
            props: { text: 'Comunique apenas os dados necessários.' },
        });

        const note = wrapper.get(
            '[data-testid="personal-collaboration-data-notice"]',
        );
        expect(note.text()).toBe('Comunique apenas os dados necessários.');
        expect(note.attributes('role')).toBe('note');
    });
});
