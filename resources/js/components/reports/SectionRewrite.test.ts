import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import SectionRewrite from './SectionRewrite.vue';

describe('SectionRewrite — via pessoal de IA', () => {
    it.each([
        [
            'connection_invalid',
            'A sua ligação pessoal de IA não pode ser usada',
        ],
        [
            'personal_preference_unavailable',
            'A sua preferência é usar a sua conta OpenRouter',
        ],
    ])('mostra a frase própria de %s', (reason, sentence) => {
        const wrapper = mount(SectionRewrite, {
            props: {
                canRewrite: true,
                mayNameStudents: false,
                available: false,
                reason,
                modes: [],
                busy: false,
            },
        });

        expect(wrapper.text()).toContain(sentence);
    });
});
